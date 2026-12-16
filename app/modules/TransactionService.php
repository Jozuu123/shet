<?php
declare(strict_types=1);

/**
 * Deposits, withdrawals, transfers, cancellation and reversal (Module 3).
 * Balance-changing work follows CLAUDE.md rule 4: begin → lock accounts (ascending id) FOR UPDATE →
 * validate → write → commit; any exception rolls everything back.
 */
final class TransactionService
{
    /** Test seam for acceptance #7: called between the debit and the credit of a transfer. */
    public static ?Closure $faultInjector = null;

    public static function reference(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $s = '';
        for ($i = 0; $i < 9; $i++) $s .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        return 'TXN' . Clock::now()->format('Ymd') . $s;
    }

    public static function feeFor(int $accountTypeId, string $type, string $amount): string
    {
        $f = Db::one('SELECT flat_fee, percent_fee FROM transaction_fees WHERE account_type_id = ? AND txn_type = ?', [$accountTypeId, $type]);
        if (!$f) return '0.00';
        return Money::add($f['flat_fee'], Money::percent($amount, $f['percent_fee']));
    }

    public static function deposit(array $actor, int $accountId, string $amount, ?string $pin = null, string $desc = ''): array
    {
        return self::process('deposit', $actor, null, $accountId, $amount, $pin, $desc);
    }

    public static function withdraw(array $actor, int $accountId, string $amount, ?string $pin, string $desc = ''): array
    {
        return self::process('withdrawal', $actor, $accountId, null, $amount, $pin, $desc);
    }

    public static function transfer(array $actor, int $fromId, string $toNumber, string $amount, ?string $pin, string $desc = ''): array
    {
        $to = AccountService::findByNumber(trim($toNumber));
        if (!$to) throw new DomainError('Recipient account number not found.');
        if ((int)$to['id'] === $fromId) throw new DomainError('Sender and recipient accounts must be different.');
        return self::process('transfer', $actor, $fromId, (int)$to['id'], $amount, $pin, $desc);
    }

    /** Read-only preview used for the transfer confirmation step. */
    public static function quote(array $actor, string $type, int $fromId, ?string $toNumber, string $amountIn): array
    {
        $amount = Money::parse($amountIn);
        $from = AccountService::authorize($fromId, $actor);
        $to = null;
        if ($type === 'transfer') {
            $to = AccountService::findByNumber(trim((string)$toNumber));
            if (!$to) throw new DomainError('Recipient account number not found.');
            if ((int)$to['id'] === $fromId) throw new DomainError('Sender and recipient accounts must be different.');
        }
        $fee = self::feeFor((int)$from['account_type_id'], $type, $amount);
        return ['amount' => $amount, 'fee' => $fee, 'total' => Money::add($amount, $fee), 'from' => $from,
                'to_number' => $to['account_number'] ?? null, 'to_name' => $to ? self::maskName($to['customer_name']) : null,
                'needs_approval' => Money::cmp($amount, Settings::money('approval_threshold', '50000.00')) >= 0];
    }

    public static function maskName(string $name): string
    {
        return implode(' ', array_map(fn($p) => mb_substr($p, 0, 1) . str_repeat('*', max(1, mb_strlen($p) - 1)), preg_split('/\s+/', trim($name))));
    }

    private static function authorizeActor(string $type, array $actor, ?int $fromId, ?int $toId): string
    {
        if ($actor['role'] === 'customer' && Rbac::roleCan('customer', 'txn.own')) {
            $own = $type === 'deposit' ? $toId : $fromId;
            AccountService::authorize($own, $actor); // throws AccessDenied if not the owner (#1)
            return 'customer';
        }
        $staffPerm = ['deposit' => 'txn.deposit_any', 'withdrawal' => 'txn.withdraw_any', 'transfer' => 'txn.transfer_any'][$type] ?? null;
        if ($staffPerm && Rbac::roleCan($actor['role'], $staffPerm)) {
            // Employees: only on accounts of customers assigned to them (a transfer may go to any account).
            AccountService::authorize((int)($type === 'deposit' ? $toId : $fromId), $actor);
            return $actor['role'];
        }
        Audit::log('access.denied', 'transaction', null, "Role {$actor['role']} attempted a $type", $actor['id']);
        throw new AccessDenied("cannot perform $type");
    }

    private static function process(string $type, array $actor, ?int $fromId, ?int $toId, string $amountIn, ?string $pin, string $desc): array
    {
        $amount = Money::parse($amountIn);
        $desc = mb_substr(trim($desc), 0, 255);
        $channel = self::authorizeActor($type, $actor, $fromId, $toId);
        if ($channel === 'customer') PinService::verify($actor['id'], (string)$pin); // #9
        // Counter withdrawal/transfer: money leaves the customer's account, so the customer authorises it with their own PIN.
        elseif ($type !== 'deposit') PinService::verify((int)AccountService::find((int)$fromId)['owner_user_id'], (string)$pin);

        try {
            return Db::tx(fn() => self::processLocked($type, $actor, $channel, $fromId, $toId, $amount, $desc));
        } catch (DomainError $e) {
            Audit::log('txn.denied', 'bank_account', $fromId ?? $toId, ucfirst($type) . ' of ' . Money::format($amount) . ' rejected: ' . $e->getMessage(), $actor['id']);
            throw $e;
        }
    }

    /** @return array<int,array> accounts keyed by id, locked in ascending id order */
    public static function lockAccounts(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));
        sort($ids);
        $out = [];
        foreach ($ids as $id) {
            $row = Db::one('SELECT a.*, c.user_id AS owner_user_id FROM bank_accounts a JOIN customers c ON c.id = a.customer_id WHERE a.id = ? FOR UPDATE', [$id]);
            if (!$row) throw new DomainError('Account not found.');
            $out[$id] = $row;
        }
        return $out;
    }

    private static function processLocked(string $type, array $actor, string $channel, ?int $fromId, ?int $toId, string $amount, string $desc): array
    {
        $acc = self::lockAccounts([$fromId, $toId]);
        $from = $fromId ? $acc[$fromId] : null;
        $to = $toId ? $acc[$toId] : null;
        foreach (array_filter([$from, $to]) as $a) {
            if ($a['status'] === 'Closed') throw new DomainError("Account {$a['account_number']} is closed.");
        }
        $limitAcct = $from ?? $to;

        // Per-transaction and daily limits (#13).
        $lim = Db::one('SELECT per_txn_limit, daily_limit FROM transaction_limits WHERE account_type_id = ? AND txn_type = ?', [$limitAcct['account_type_id'], $type]);
        if ($lim) {
            if (Money::cmp($amount, $lim['per_txn_limit']) > 0) {
                throw new DomainError('Amount exceeds the per-transaction limit of ' . Money::format($lim['per_txn_limit']) . " for this account type.");
            }
            $col = $type === 'deposit' ? 'to_account_id' : 'from_account_id';
            $used = (string)Db::value("SELECT COALESCE(SUM(amount),0) FROM transactions WHERE $col = ? AND txn_type = ?
                                       AND status IN ('Pending','Approved','Completed') AND created_at >= ? AND created_at < ?",
                [$limitAcct['id'], $type, Clock::today() . ' 00:00:00', Clock::now()->modify('+1 day')->format('Y-m-d') . ' 00:00:00']);
            $used = bcadd($used, '0', 2);
            if (Money::cmp(Money::add($used, $amount), $lim['daily_limit']) > 0) {
                throw new DomainError('Daily ' . $type . ' limit of ' . Money::format($lim['daily_limit']) . ' would be exceeded (already used ' . Money::format($used) . ' today).');
            }
        }

        $fee = self::feeFor((int)$limitAcct['account_type_id'], $type, $amount);
        if ($type === 'deposit' && Money::cmp($fee, $amount) >= 0) throw new DomainError('Deposit amount must exceed the deposit fee.');
        $debitTotal = Money::add($amount, $fee);
        if ($from && Money::cmp($from['balance'], $debitTotal) < 0) {
            // #3: withdrawals/transfers can never exceed the available balance.
            throw new DomainError('Insufficient balance. Available ' . Money::format($from['balance']) . ', required ' . Money::format($debitTotal) . ' (including fee ' . Money::format($fee) . ').');
        }

        // Fraud detection (separate from approval, spec §12-D).
        $now = Clock::now();
        $window = Settings::int('fraud_velocity_window_minutes', 10);
        $velocity = (int)Db::value('SELECT COUNT(*) FROM transactions WHERE (from_account_id = ? OR to_account_id = ?) AND initiated_by = ? AND created_at >= ?',
            [$limitAcct['id'], $limitAcct['id'], $actor['id'], Clock::sql($now->modify("-$window minutes"))]);
        $ownerUserId = (int)$limitAcct['owner_user_id'];
        $failedLogins = (int)Db::value('SELECT COUNT(*) FROM login_attempts WHERE user_id = ? AND success = 0 AND attempted_at >= ?',
            [$ownerUserId, Clock::sql($now->modify('-24 hours'))]);
        $ctx = ['type' => $type, 'amount' => $amount, 'velocity' => $velocity, 'failed_logins' => $failedLogins,
                'new_device' => $channel === 'customer' && !empty($actor['new_device'])];
        if ($from) { $ctx['from_status'] = $from['status']; $ctx['from_balance'] = $from['balance']; }
        if ($to)   { $ctx['to_status'] = $to['status']; }
        $fraud = FraudService::evaluate($ctx, FraudService::config());

        $ref = self::reference();
        $base = [$ref, $type, $fromId, $toId, $amount, $fee, $desc ?: null, $actor['id'], $channel, Clock::sql($now)];
        $label = ucfirst($type) . ' ' . Money::format($amount) . " ($ref)";
        $owners = array_values(array_unique(array_map(fn($a) => (int)$a['owner_user_id'], array_filter([$from, $to]))));

        if ($fraud['action'] === 'block') {
            $reason = implode(' ', array_column($fraud['hits'], 'reason'));
            $id = self::insertTxn($base, 'Blocked', 0, $reason);
            FraudService::record($fraud['hits'], $id, $ownerUserId, (int)$limitAcct['id']);
            Audit::log('txn.blocked', 'transaction', $id, "$label BLOCKED by mandatory security rule: $reason", $actor['id']);
            foreach ($owners as $o) Notify::user($o, 'fraud', 'Transaction blocked', "$label was blocked for your protection: $reason");
            Notify::roles(['manager', 'admin'], 'fraud', 'Suspicious transaction blocked', "$label on account {$limitAcct['account_number']} was blocked: $reason");
            return self::find($id);
        }

        $threshold = Settings::money('approval_threshold', '50000.00');
        $large = Money::cmp($amount, $threshold) >= 0;
        if ($fraud['action'] === 'flag' || $large) {
            $reasons = [];
            if ($large) $reasons[] = 'Large transaction at or above ' . Money::format($threshold) . ' requires manager approval.';
            foreach ($fraud['hits'] as $h) $reasons[] = $h['reason'];
            $reason = implode(' ', $reasons);
            $id = self::insertTxn($base, 'Pending', 1, $reason);
            if ($fraud['hits']) FraudService::record($fraud['hits'], $id, $ownerUserId, (int)$limitAcct['id']);
            Audit::log('txn.pending', 'transaction', $id, "$label pending manager approval: $reason", $actor['id']);
            foreach ($owners as $o) Notify::user($o, $fraud['hits'] ? 'fraud' : 'transaction', 'Transaction awaiting approval', "$label is pending manager review. $reason");
            Notify::roles(['manager'], $fraud['hits'] ? 'fraud' : 'approval', $fraud['hits'] ? 'Suspicious transaction needs review' : 'Transaction requires approval', "$label: $reason");
            return self::find($id);
        }

        $id = self::insertTxn($base, 'Completed', 0, null);
        self::applyBalances($id);
        return self::find($id);
    }

    private static function insertTxn(array $base, string $status, int $needsApproval, ?string $reason): int
    {
        [$ref, $type, $fromId, $toId, $amount, $fee, $desc, $by, $channel, $at] = $base;
        return Db::insert('INSERT INTO transactions (reference_no, txn_type, from_account_id, to_account_id, amount, fee, status, requires_approval,
                                                     status_reason, description, initiated_by, channel, created_at)
                           VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$ref, $type, $fromId, $toId, $amount, $fee, $status, $needsApproval, $reason === null ? null : mb_substr($reason, 0, 255), $desc, $by, $channel, $at]);
    }

    /**
     * Moves money for a transaction whose accounts are already locked by the caller's DB transaction.
     * Marks it Completed, writes balances-after, audit (#4) and notifications.
     */
    public static function applyBalances(int $txnId, ?int $actorId = null): void
    {
        $t = Db::one('SELECT * FROM transactions WHERE id = ? FOR UPDATE', [$txnId]);
        $acc = self::lockAccounts([$t['from_account_id'], $t['to_account_id']]);
        $from = $t['from_account_id'] ? $acc[(int)$t['from_account_id']] : null;
        $to = $t['to_account_id'] ? $acc[(int)$t['to_account_id']] : null;
        $fromAfter = null; $toAfter = null;
        if ($from) {
            $debit = Money::add($t['amount'], $t['fee']);
            if (Money::cmp($from['balance'], $debit) < 0) throw new DomainError('Insufficient balance.');
            $fromAfter = Money::sub($from['balance'], $debit);
            Db::run('UPDATE bank_accounts SET balance = ? WHERE id = ?', [$fromAfter, $from['id']]);
        }
        if (self::$faultInjector && $from && $to) (self::$faultInjector)();
        if ($to) {
            $credit = $t['txn_type'] === 'deposit' ? Money::sub($t['amount'], $t['fee']) : $t['amount'];
            $toAfter = Money::add($to['balance'], $credit);
            Db::run('UPDATE bank_accounts SET balance = ? WHERE id = ?', [$toAfter, $to['id']]);
        }
        Db::run("UPDATE transactions SET status = 'Completed', processed_at = ?, from_balance_after = ?, to_balance_after = ? WHERE id = ?",
            [Clock::sql(), $fromAfter, $toAfter, $txnId]);

        $label = ucfirst($t['txn_type']) . ' ' . Money::format($t['amount']) . " ({$t['reference_no']})";
        $who = $actorId ?? (int)$t['initiated_by'];
        $staff = $t['channel'] === 'employee' ? ' by employee #' . $t['initiated_by'] : '';
        Audit::log('txn.completed', 'transaction', $txnId, "$label completed$staff", $who);
        if ($t['txn_type'] === 'deposit') {
            Notify::user((int)$to['owner_user_id'], 'transaction', 'Deposit successful', "$label credited to {$to['account_number']}. New balance " . Money::format($toAfter) . '.');
        } elseif ($t['txn_type'] === 'withdrawal') {
            Notify::user((int)$from['owner_user_id'], 'transaction', 'Withdrawal successful', "$label from {$from['account_number']}. Fee " . Money::format($t['fee']) . '. New balance ' . Money::format($fromAfter) . '.');
        } elseif ($t['txn_type'] === 'transfer') {
            Notify::user((int)$from['owner_user_id'], 'transaction', 'Transfer completed', "$label sent to {$to['account_number']}. Fee " . Money::format($t['fee']) . '. New balance ' . Money::format($fromAfter) . '.');
            Notify::user((int)$to['owner_user_id'], 'transaction', 'Funds received', "$label received from {$from['account_number']}.");
        }
    }

    public static function find(int $id): ?array
    {
        return Db::one('SELECT t.*, fa.account_number AS from_number, ta.account_number AS to_number, u.full_name AS initiated_by_name,
                               fc.user_id AS from_owner, tc.user_id AS to_owner,
                               fc.assigned_employee_id AS from_assigned, tc.assigned_employee_id AS to_assigned
                        FROM transactions t
                        LEFT JOIN bank_accounts fa ON fa.id = t.from_account_id LEFT JOIN customers fc ON fc.id = fa.customer_id
                        LEFT JOIN bank_accounts ta ON ta.id = t.to_account_id LEFT JOIN customers tc ON tc.id = ta.customer_id
                        JOIN users u ON u.id = t.initiated_by WHERE t.id = ?', [$id]);
    }

    /** Customers: only if they own one of its accounts. Employees: assigned customers' accounts or their own entries. */
    public static function authorizeView(int $id, array $user): array
    {
        $t = self::find($id);
        if ($user['role'] === 'customer') {
            if (!$t || ((int)$t['from_owner'] !== $user['id'] && (int)$t['to_owner'] !== $user['id'])) {
                Audit::log('access.denied', 'transaction', $id, 'Customer attempted to view a transaction on another customer\'s account', $user['id']);
                throw new AccessDenied('not your transaction');
            }
            return $t;
        }
        if (!Rbac::roleCan($user['role'], 'txn.view_all')) throw new AccessDenied('txn.view_all');
        if (!$t) throw new DomainError('Transaction not found.');
        // Employees: transactions on their assigned customers' accounts, or ones they recorded themselves.
        if ($user['role'] === 'employee' && (int)$t['initiated_by'] !== $user['id']) {
            $mine = (int)$t['from_assigned'] === $user['id'] ? $t['from_assigned'] : $t['to_assigned'];
            CustomerService::assertAssigned($user, $mine, 'transaction', $id);
        }
        return $t;
    }

    /** Cancellation: only the initiator, only while Pending (#12: Completed is refused). */
    public static function cancel(int $txnId, array $user): void
    {
        try {
            Db::tx(function () use ($txnId, $user) {
                $t = Db::one('SELECT * FROM transactions WHERE id = ? FOR UPDATE', [$txnId]);
                if (!$t || (int)$t['initiated_by'] !== $user['id']) throw new AccessDenied('not initiator');
                if ($t['status'] === 'Completed') {
                    throw new DomainError('Completed transactions cannot be cancelled. A correction can only be made by the bank through a reversal.');
                }
                if ($t['status'] !== 'Pending') throw new DomainError("A {$t['status']} transaction cannot be cancelled.");
                Db::run("UPDATE transactions SET status = 'Cancelled', status_reason = ?, processed_at = ? WHERE id = ?",
                    ['Cancelled by customer before processing', Clock::sql(), $txnId]);
                Audit::log('txn.cancelled', 'transaction', $txnId, "Transaction {$t['reference_no']} cancelled by initiator", $user['id']);
                Notify::user($user['id'], 'transaction', 'Transaction cancelled', "Transaction {$t['reference_no']} was cancelled.");
            });
        } catch (DomainError $e) {
            Audit::log('txn.cancel_denied', 'transaction', $txnId, 'Cancellation denied: ' . $e->getMessage(), $user['id']);
            throw $e;
        }
    }

    /**
     * Manager reversal of a Completed transaction: never edits amounts; records a compensating
     * 'reversal' transaction and a transaction_reversals row (CLAUDE.md rule 9).
     */
    public static function reverse(int $txnId, string $reason, array $manager): array
    {
        if (!Rbac::roleCan($manager['role'], 'txn.reverse')) throw new AccessDenied('txn.reverse');
        $reason = Validator::required($reason, 'Reason', 255);
        return Db::tx(function () use ($txnId, $reason, $manager) {
            $t = Db::one('SELECT * FROM transactions WHERE id = ? FOR UPDATE', [$txnId]);
            if (!$t) throw new DomainError('Transaction not found.');
            if ($t['status'] !== 'Completed' || $t['txn_type'] === 'reversal') throw new DomainError('Only completed deposits, withdrawals and transfers can be reversed.');
            $acc = self::lockAccounts([$t['from_account_id'], $t['to_account_id']]);
            // Inverse effects: undo credit on the original destination, refund debit (incl. fee) to the original source.
            $undoCredit = $t['to_account_id'] ? ($t['txn_type'] === 'deposit' ? Money::sub($t['amount'], $t['fee']) : $t['amount']) : null;
            $refund = $t['from_account_id'] ? Money::add($t['amount'], $t['fee']) : null;
            $fromAfter = null; $toAfter = null;
            if ($undoCredit !== null) {
                $a = $acc[(int)$t['to_account_id']];
                if (Money::cmp($a['balance'], $undoCredit) < 0) throw new DomainError('Cannot reverse: the receiving account no longer holds enough funds.');
                $fromAfter = Money::sub($a['balance'], $undoCredit);
                Db::run('UPDATE bank_accounts SET balance = ? WHERE id = ?', [$fromAfter, $a['id']]);
            }
            if ($refund !== null) {
                $a = $acc[(int)$t['from_account_id']];
                $toAfter = Money::add($a['balance'], $refund);
                Db::run('UPDATE bank_accounts SET balance = ? WHERE id = ?', [$toAfter, $a['id']]);
            }
            $now = Clock::sql();
            $ref = self::reference();
            $revId = Db::insert("INSERT INTO transactions (reference_no, txn_type, from_account_id, to_account_id, amount, fee, status, status_reason,
                                   description, initiated_by, channel, from_balance_after, to_balance_after, created_at, processed_at)
                                 VALUES (?, 'reversal', ?, ?, ?, 0.00, 'Completed', ?, ?, ?, 'manager', ?, ?, ?, ?)",
                [$ref, $t['to_account_id'], $t['from_account_id'], $t['amount'], "Reversal of {$t['reference_no']}", $reason, $manager['id'], $fromAfter, $toAfter, $now, $now]);
            Db::run("UPDATE transactions SET status = 'Reversed', status_reason = ? WHERE id = ?", ["Reversed by $ref: $reason", $txnId]);
            Db::run('INSERT INTO transaction_reversals (original_transaction_id, reversal_transaction_id, reason, reversed_by, created_at) VALUES (?,?,?,?,?)',
                [$txnId, $revId, $reason, $manager['id'], $now]);
            Audit::log('txn.reversed', 'transaction', $txnId, "Transaction {$t['reference_no']} reversed by $ref. Reason: $reason", $manager['id']);
            foreach ($acc as $a) Notify::user((int)$a['owner_user_id'], 'transaction', 'Transaction reversed', "Transaction {$t['reference_no']} was reversed by the bank ($ref). Reason: $reason");
            return self::find($revId);
        });
    }
}
