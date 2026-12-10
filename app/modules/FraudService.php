<?php
declare(strict_types=1);

/**
 * Predefined fraud rules (Module 4). Rules are fixed in code: admins/managers can review
 * alerts but cannot change the rules. evaluate() is pure so it is unit-testable.
 *
 * Severity "block" is a mandatory security rule: the transaction is stored as Blocked,
 * which is terminal — approval can never move it forward (spec §12-D).
 */
final class FraudService
{
    public static function config(): array
    {
        return [
            'block_amount'      => Settings::money('fraud_block_amount', '300000.00'),
            'velocity_flag'     => Settings::int('fraud_velocity_flag_count', 3),
            'velocity_block'    => Settings::int('fraud_velocity_block_count', 6),
            'drain_percent'     => (string)Settings::int('fraud_drain_ratio_percent', 90),
            'review_min'        => Settings::money('fraud_review_min_amount', '10000.00'),
            'failed_login_count'=> Settings::int('fraud_failed_login_count', 3),
        ];
    }

    /**
     * @param array $ctx type, amount, from_status?, to_status?, from_balance?, velocity, failed_logins, new_device
     * @return array{action:string, hits:array<int,array{code:string,severity:string,reason:string}>}
     */
    public static function evaluate(array $ctx, array $cfg): array
    {
        $hits = [];
        $amt = $ctx['amount'];
        $type = $ctx['type'];
        $debit = in_array($type, ['withdrawal', 'transfer'], true);

        // ---- mandatory blocks ----
        if (Money::cmp($amt, $cfg['block_amount']) >= 0) {
            $hits[] = ['code' => 'AMOUNT_BLOCK', 'severity' => 'block',
                       'reason' => 'Unusually large amount ' . Money::format($amt) . ' at or above the automatic block limit of ' . Money::format($cfg['block_amount']) . '.'];
        }
        foreach (['from_status' => 'Source', 'to_status' => 'Destination'] as $k => $label) {
            if (isset($ctx[$k]) && $ctx[$k] !== 'Active') {
                $hits[] = ['code' => 'INACTIVE_ACCOUNT', 'severity' => 'block',
                           'reason' => "$label account is {$ctx[$k]}; transactions on locked or inactive accounts are blocked."];
            }
        }
        if ($ctx['velocity'] >= $cfg['velocity_block']) {
            $hits[] = ['code' => 'VELOCITY_BLOCK', 'severity' => 'block',
                       'reason' => "{$ctx['velocity']} transactions on this account within the monitoring window (block limit {$cfg['velocity_block']})."];
        }

        // ---- flags for manager review ----
        if ($ctx['velocity'] >= $cfg['velocity_flag'] && $ctx['velocity'] < $cfg['velocity_block']) {
            $hits[] = ['code' => 'VELOCITY_FLAG', 'severity' => 'flag',
                       'reason' => "Multiple transactions in a short period ({$ctx['velocity']} prior in window)."];
        }
        $reviewable = Money::cmp($amt, $cfg['review_min']) >= 0;
        if ($debit && $reviewable && isset($ctx['from_balance']) && Money::cmp($ctx['from_balance'], '0.00') > 0) {
            $threshold = Money::percent($ctx['from_balance'], $cfg['drain_percent']);
            if (Money::cmp($amt, $threshold) >= 0) {
                $hits[] = ['code' => 'DRAIN_PATTERN', 'severity' => 'flag',
                           'reason' => "Suspicious withdrawal pattern: {$cfg['drain_percent']}% or more of the available balance in one transaction."];
            }
        }
        if ($reviewable && $ctx['failed_logins'] >= $cfg['failed_login_count']) {
            $hits[] = ['code' => 'FAILED_LOGINS', 'severity' => 'flag',
                       'reason' => "{$ctx['failed_logins']} failed login attempts on this user in the last 24 hours."];
        }
        if ($reviewable && $debit && !empty($ctx['new_device'])) {
            $hits[] = ['code' => 'NEW_DEVICE', 'severity' => 'flag',
                       'reason' => 'Large debit from a session that logged in from an unrecognised IP/browser.'];
        }

        $action = 'allow';
        foreach ($hits as $h) {
            if ($h['severity'] === 'block') { $action = 'block'; break; }
            $action = 'flag';
        }
        return ['action' => $action, 'hits' => $hits];
    }

    public static function record(array $hits, ?int $txnId, ?int $userId, ?int $accountId): void
    {
        foreach ($hits as $h) {
            Db::run('INSERT INTO fraud_alerts (transaction_id, user_id, account_id, rule_code, severity, reason, created_at) VALUES (?,?,?,?,?,?,?)',
                [$txnId, $userId, $accountId, $h['code'], $h['severity'], $h['reason'], Clock::sql()]);
        }
    }

    /** Manager/admin review of an alert. Rules themselves are not editable. */
    public static function review(int $alertId, string $decision, string $note, array $reviewer): void
    {
        if (!Rbac::roleCan($reviewer['role'], 'fraud.review')) throw new AccessDenied('fraud.review');
        Validator::oneOf($decision, ['confirmed', 'dismissed'], 'decision');
        $note = Validator::required($note, 'Review note', 255);
        Db::tx(function () use ($alertId, $decision, $note, $reviewer) {
            $a = Db::one('SELECT * FROM fraud_alerts WHERE id = ? FOR UPDATE', [$alertId]);
            if (!$a) throw new DomainError('Alert not found.');
            if ($a['review_status'] !== 'open') throw new DomainError('This alert has already been reviewed.');
            Db::run('UPDATE fraud_alerts SET review_status = ?, reviewed_by = ?, reviewed_at = ?, review_note = ? WHERE id = ?',
                [$decision, $reviewer['id'], Clock::sql(), $note, $alertId]);
            Audit::log('fraud.review', 'fraud_alert', $alertId, "Alert {$a['rule_code']} marked $decision: $note", $reviewer['id']);
        });
    }
}
