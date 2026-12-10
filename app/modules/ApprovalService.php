<?php
declare(strict_types=1);

/**
 * Manager approval workflow (Module 5). Kept separate from fraud detection:
 * a Blocked transaction is terminal and is refused here no matter who approves (CLAUDE.md rule 5).
 */
final class ApprovalService
{
    private static function guard(array $manager, array $t): void
    {
        if (!Rbac::roleCan($manager['role'], 'txn.approve')) {
            Audit::log('approval.denied', 'transaction', $t['id'], "Role {$manager['role']} attempted to decide an approval", $manager['id']);
            throw new AccessDenied('txn.approve'); // employees can never approve (rule 7)
        }
        if ($t['status'] === 'Blocked') {
            throw new DomainError('This transaction was blocked by a mandatory security rule and cannot be approved or processed.');
        }
        if ($t['status'] !== 'Pending') throw new DomainError("Only pending transactions can be decided (this one is {$t['status']}).");
        $owners = array_map('intval', array_filter([$t['from_owner'], $t['to_owner']]));
        if ((int)$t['initiated_by'] === $manager['id'] || in_array($manager['id'], $owners, true)) {
            throw new DomainError('You cannot approve or reject your own transaction.');
        }
    }

    private static function load(int $txnId): array
    {
        $t = Db::one('SELECT t.*, fc.user_id AS from_owner, tc.user_id AS to_owner FROM transactions t
                      LEFT JOIN bank_accounts fa ON fa.id = t.from_account_id LEFT JOIN customers fc ON fc.id = fa.customer_id
                      LEFT JOIN bank_accounts ta ON ta.id = t.to_account_id LEFT JOIN customers tc ON tc.id = ta.customer_id
                      WHERE t.id = ? FOR UPDATE', [$txnId]);
        if (!$t) throw new DomainError('Transaction not found.');
        return $t;
    }

    private static function record(int $txnId, int $managerId, string $decision, string $remarks): string
    {
        $at = Clock::sql();
        Db::run('INSERT INTO transaction_approvals (transaction_id, manager_id, decision, remarks, decided_at) VALUES (?,?,?,?,?)',
            [$txnId, $managerId, $decision, $remarks === '' ? null : $remarks, $at]);
        return $at;
    }

    /** Approve: re-validates under lock, then completes. Insufficient funds/inactive at this point → Failed. */
    public static function approve(int $txnId, array $manager, string $remarks = ''): array
    {
        $remarks = mb_substr(trim($remarks), 0, 255);
        try {
            return Db::tx(function () use ($txnId, $manager, $remarks) {
                $t = self::load($txnId);
                self::guard($manager, $t);
                $acc = TransactionService::lockAccounts([$t['from_account_id'], $t['to_account_id']]);
                $at = self::record($txnId, $manager['id'], 'approved', $remarks);
                Audit::log('txn.approved', 'transaction', $txnId,
                    "Manager {$manager['full_name']} (#{$manager['id']}) approved {$t['reference_no']} at $at" . ($remarks ? ": $remarks" : ''), $manager['id']);
                $problem = null;
                foreach ($acc as $a) if ($a['status'] !== 'Active') $problem = "Account {$a['account_number']} is {$a['status']}.";
                $from = $t['from_account_id'] ? $acc[(int)$t['from_account_id']] : null;
                if (!$problem && $from && Money::cmp($from['balance'], Money::add($t['amount'], $t['fee'])) < 0) $problem = 'Insufficient balance at processing time.';
                if ($problem) {
                    Db::run("UPDATE transactions SET status = 'Failed', status_reason = ?, processed_at = ? WHERE id = ?", ["Approved but failed: $problem", Clock::sql(), $txnId]);
                    Audit::log('txn.failed', 'transaction', $txnId, "{$t['reference_no']} failed after approval: $problem", $manager['id']);
                    foreach (array_unique(array_map(fn($a) => (int)$a['owner_user_id'], $acc)) as $o) {
                        Notify::user($o, 'transaction', 'Transaction failed', "Transaction {$t['reference_no']} was approved but could not be processed: $problem");
                    }
                } else {
                    Db::run("UPDATE transactions SET status = 'Approved' WHERE id = ?", [$txnId]);
                    TransactionService::applyBalances($txnId, $manager['id']);
                    foreach (array_unique(array_map(fn($a) => (int)$a['owner_user_id'], $acc)) as $o) {
                        Notify::user($o, 'transaction', 'Transaction approved', "Transaction {$t['reference_no']} was approved by a manager and processed.");
                    }
                }
                return TransactionService::find($txnId);
            });
        } catch (DomainError $e) {
            Audit::log('approval.refused', 'transaction', $txnId, 'Approval refused: ' . $e->getMessage(), $manager['id']);
            throw $e;
        }
    }

    public static function reject(int $txnId, array $manager, string $remarks): array
    {
        $remarks = Validator::required($remarks, 'Rejection reason', 255);
        try {
            return Db::tx(function () use ($txnId, $manager, $remarks) {
                $t = self::load($txnId);
                self::guard($manager, $t);
                $at = self::record($txnId, $manager['id'], 'rejected', $remarks);
                Db::run("UPDATE transactions SET status = 'Rejected', status_reason = ?, processed_at = ? WHERE id = ?", ["Rejected by manager: $remarks", $at, $txnId]);
                Audit::log('txn.rejected', 'transaction', $txnId, "Manager {$manager['full_name']} (#{$manager['id']}) rejected {$t['reference_no']} at $at: $remarks", $manager['id']);
                foreach (array_unique(array_filter([(int)$t['from_owner'], (int)$t['to_owner']])) as $o) {
                    Notify::user($o, 'transaction', 'Transaction rejected', "Transaction {$t['reference_no']} was rejected by a manager. Reason: $remarks");
                }
                return TransactionService::find($txnId);
            });
        } catch (DomainError $e) {
            Audit::log('approval.refused', 'transaction', $txnId, 'Rejection refused: ' . $e->getMessage(), $manager['id']);
            throw $e;
        }
    }

    public static function pending(): array
    {
        return Db::all("SELECT t.*, fa.account_number AS from_number, ta.account_number AS to_number, u.full_name AS initiated_by_name,
                               COALESCE(fc.full_name, tc.full_name) AS customer_name, fc.user_id AS from_owner, tc.user_id AS to_owner, fat.name AS from_type, tat.name AS to_type,
                               (SELECT GROUP_CONCAT(DISTINCT f.rule_code) FROM fraud_alerts f WHERE f.transaction_id = t.id) AS fraud_rules
                        FROM transactions t LEFT JOIN bank_accounts fa ON fa.id = t.from_account_id
                        LEFT JOIN bank_accounts ta ON ta.id = t.to_account_id JOIN users u ON u.id = t.initiated_by
                        LEFT JOIN customers fc ON fc.id = fa.customer_id LEFT JOIN customers tc ON tc.id = ta.customer_id
                        LEFT JOIN account_types fat ON fat.id = fa.account_type_id LEFT JOIN account_types tat ON tat.id = ta.account_type_id
                        WHERE t.status = 'Pending' ORDER BY t.created_at");
    }
}
