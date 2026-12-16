<?php
declare(strict_types=1);

/** Bank accounts: numbering, opening, status maintenance, ownership guard and closure (Module 2). */
final class AccountService
{
    public const STATUSES = ['Active', 'Inactive', 'Locked'];

    /** Luhn check digit for a digit string. */
    public static function luhnDigit(string $digits): int
    {
        $sum = 0; $alt = true;
        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            $n = (int)$digits[$i];
            if ($alt) { $n *= 2; if ($n > 9) $n -= 9; }
            $sum += $n; $alt = !$alt;
        }
        return (10 - $sum % 10) % 10;
    }

    public static function isValidNumber(string $no): bool
    {
        return (bool)preg_match('/^[1-9]\d{9}$/', $no) && self::luhnDigit(substr($no, 0, 9)) === (int)$no[9];
    }

    /** 9 random digits (leading non-zero) + Luhn check digit. */
    public static function generateNumber(): string
    {
        $body = (string)random_int(1, 9);
        for ($i = 0; $i < 8; $i++) $body .= (string)random_int(0, 9);
        return $body . self::luhnDigit($body);
    }

    /**
     * Opens a zero-balance account; retries on the (rare) unique-number collision.
     * $pendingApproval: self-registration — the account starts Inactive until an employee approves the customer.
     */
    public static function open(int $customerId, int $typeId, int $actorId, bool $pendingApproval = false): array
    {
        if (!Db::value('SELECT 1 FROM account_types WHERE id = ?', [$typeId])) throw new DomainError('Unknown account type.');
        $cust = Db::one('SELECT c.id, c.user_id, u.status FROM customers c JOIN users u ON u.id = c.user_id WHERE c.id = ?', [$customerId]);
        if (!$cust) throw new DomainError('Customer not found.');
        if ($cust['status'] !== ($pendingApproval ? 'pending' : 'active')) throw new DomainError('Customer login is deactivated.');
        $status = $pendingApproval ? 'Inactive' : 'Active';
        for ($try = 0; $try < 10; $try++) {
            $no = self::generateNumber();
            try {
                $id = Db::insert('INSERT INTO bank_accounts (account_number, customer_id, account_type_id, balance, status, created_by, opened_at)
                                  VALUES (?,?,?,0.00,?,?,?)', [$no, $customerId, $typeId, $status, $actorId, Clock::sql()]);
            } catch (PDOException $e) {
                if ($e->getCode() === '23000' && str_contains($e->getMessage(), 'uq_account_number')) continue;
                throw $e;
            }
            $type = Db::value('SELECT name FROM account_types WHERE id = ?', [$typeId]);
            Audit::log('account.open', 'bank_account', $id, "Opened $type account $no for customer #$customerId with zero balance", $actorId);
            Notify::user((int)$cust['user_id'], 'account', 'New account opened', "Your $type account $no is now open with a balance of PHP 0.00.");
            return self::find($id);
        }
        throw new RuntimeException('Could not allocate a unique account number.');
    }

    public static function find(int $id): ?array
    {
        return Db::one('SELECT a.*, t.name AS type_name, t.code AS type_code, c.full_name AS customer_name, c.user_id AS owner_user_id,
                               c.customer_no, c.id AS customer_id, c.assigned_employee_id
                        FROM bank_accounts a JOIN account_types t ON t.id = a.account_type_id JOIN customers c ON c.id = a.customer_id
                        WHERE a.id = ?', [$id]);
    }

    public static function findByNumber(string $no): ?array
    {
        $id = Db::value('SELECT id FROM bank_accounts WHERE account_number = ?', [$no]);
        return $id ? self::find((int)$id) : null;
    }

    public static function forCustomerUser(int $userId): array
    {
        return Db::all('SELECT a.*, t.name AS type_name FROM bank_accounts a JOIN account_types t ON t.id = a.account_type_id
                        JOIN customers c ON c.id = a.customer_id WHERE c.user_id = ? ORDER BY a.id', [$userId]);
    }

    public static function customerIdForUser(int $userId): ?int
    {
        $id = Db::value('SELECT id FROM customers WHERE user_id = ?', [$userId]);
        return $id === null ? null : (int)$id;
    }

    /**
     * Ownership guard (acceptance #1): customers may only see their own accounts;
     * staff need accounts.view_all, and employees only reach customers assigned to them.
     * Throws AccessDenied otherwise.
     */
    public static function authorize(int $accountId, array $user): array
    {
        $a = self::find($accountId);
        if ($user['role'] === 'customer') {
            if (!$a || (int)$a['owner_user_id'] !== $user['id']) {
                Audit::log('access.denied', 'bank_account', $accountId, 'Customer attempted to access an account they do not own', $user['id']);
                throw new AccessDenied('not your account');
            }
            return $a;
        }
        if (!Rbac::roleCan($user['role'], 'accounts.view_all')) throw new AccessDenied('accounts.view_all');
        if (!$a) throw new DomainError('Account not found.');
        CustomerService::assertAssigned($user, $a['assigned_employee_id'], 'bank_account', $accountId);
        return $a;
    }

    /** Ids of every account whose customer is assigned to the given employee. */
    public static function idsForEmployee(int $employeeId): array
    {
        return array_map('intval', array_column(Db::all('SELECT a.id FROM bank_accounts a JOIN customers c ON c.id = a.customer_id
                                                         WHERE c.assigned_employee_id = ?', [$employeeId]), 'id'));
    }

    /** Employee maintenance: activate / deactivate / lock (acceptance #18 — actor recorded). */
    public static function setStatus(int $accountId, string $status, string $reason, int $actorId): void
    {
        Validator::oneOf($status, self::STATUSES, 'status');
        $reason = Validator::required($reason, 'Reason', 255);
        Db::tx(function () use ($accountId, $status, $reason, $actorId) {
            $a = Db::one('SELECT a.*, c.user_id FROM bank_accounts a JOIN customers c ON c.id = a.customer_id WHERE a.id = ? FOR UPDATE', [$accountId]);
            if (!$a) throw new DomainError('Account not found.');
            if ($a['status'] === 'Closed') throw new DomainError('Closed accounts cannot be changed.');
            if ($a['status'] === $status) throw new DomainError("Account is already $status.");
            Db::run('UPDATE bank_accounts SET status = ?, updated_by = ?, updated_at = ? WHERE id = ?', [$status, $actorId, Clock::sql(), $accountId]);
            Audit::log('account.status', 'bank_account', $accountId, "Account {$a['account_number']} status {$a['status']} -> $status. Reason: $reason", $actorId);
            Notify::user((int)$a['user_id'], 'account', "Account $status", "Your account {$a['account_number']} is now $status. Reason: $reason");
            if ($status === 'Locked') {
                Notify::roles(['manager'], 'employee_activity', 'Account locked by staff', "Account {$a['account_number']} was locked. Reason: $reason", $actorId);
            }
        });
    }

    /** Pure eligibility decision (spec §12-B). Returns list of blocking reasons; empty = eligible. */
    public static function closureBlockers(string $balance, int $pendingTxns, int $openFraud, string $status): array
    {
        $r = [];
        if ($status === 'Closed') $r[] = 'The account is already closed.';
        if ($status === 'Locked') $r[] = 'The account is locked; contact the bank to resolve the lock first.';
        if (Money::cmp($balance, '0.00') !== 0) $r[] = 'The account still has a balance of ' . Money::format($balance) . '. Withdraw or transfer the remaining funds first.';
        if ($pendingTxns > 0) $r[] = "There are $pendingTxns pending transaction(s) on this account.";
        if ($openFraud > 0) $r[] = 'There is an unresolved fraud investigation on this account.';
        return $r;
    }

    public static function closureCheck(int $accountId): array
    {
        $a = Db::one('SELECT balance, status FROM bank_accounts WHERE id = ?', [$accountId]);
        if (!$a) throw new DomainError('Account not found.');
        $pending = (int)Db::value("SELECT COUNT(*) FROM transactions WHERE status IN ('Pending','Approved') AND (from_account_id = ? OR to_account_id = ?)", [$accountId, $accountId]);
        $fraud = (int)Db::value("SELECT COUNT(*) FROM fraud_alerts WHERE account_id = ? AND review_status = 'open'", [$accountId]);
        return self::closureBlockers($a['balance'], $pending, $fraud, $a['status']);
    }

    /**
     * Customer closure request: auto-close when eligible, otherwise record a rejection with explanation
     * (acceptance #21, #22). History is retained — only the status changes.
     */
    public static function requestClosure(int $accountId, array $user): array
    {
        self::authorize($accountId, $user);
        if ($user['role'] !== 'customer') throw new AccessDenied('only the owner can request closure');
        return Db::tx(function () use ($accountId, $user) {
            $a = Db::one('SELECT * FROM bank_accounts WHERE id = ? FOR UPDATE', [$accountId]);
            $blockers = self::closureCheck($accountId);
            $now = Clock::sql();
            if ($blockers) {
                $msg = implode(' ', $blockers);
                Db::run('INSERT INTO account_closure_requests (account_id, requested_by, status, explanation, created_at) VALUES (?,?,?,?,?)',
                    [$accountId, $user['id'], 'Rejected', $msg, $now]);
                Audit::log('account.closure_rejected', 'bank_account', $accountId, "Closure of {$a['account_number']} rejected: $msg", $user['id']);
                Notify::user($user['id'], 'account', 'Closure request not approved', "Account {$a['account_number']}: $msg");
                return ['closed' => false, 'explanation' => $msg];
            }
            Db::run("UPDATE bank_accounts SET status = 'Closed', closed_at = ?, updated_by = ?, updated_at = ? WHERE id = ?", [$now, $user['id'], $now, $accountId]);
            $msg = 'All closure conditions met: zero balance, no pending transactions, no open fraud investigation. Account closed automatically; history retained.';
            Db::run('INSERT INTO account_closure_requests (account_id, requested_by, status, explanation, created_at) VALUES (?,?,?,?,?)',
                [$accountId, $user['id'], 'Closed', $msg, $now]);
            Audit::log('account.closed', 'bank_account', $accountId, "Account {$a['account_number']} closed automatically on customer request", $user['id']);
            Notify::user($user['id'], 'account', 'Account closed', "Your account {$a['account_number']} has been closed. Its transaction history remains available.");
            return ['closed' => true, 'explanation' => $msg];
        });
    }
}
