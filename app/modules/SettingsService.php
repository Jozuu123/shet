<?php
declare(strict_types=1);

/** System configuration, transaction limits, fees and lockout settings (Module 9). Admin only. */
final class SettingsService
{
    /** key => [label, validator kind, min, max] */
    public const EDITABLE = [
        'max_login_attempts'      => ['Failed logins before lockout', 'int', 1, 20],
        'lockout_minutes'         => ['Lockout duration (minutes)', 'int', 1, 1440],
        'session_timeout_minutes' => ['Idle session timeout (minutes)', 'int', 1, 240],
        'login_otp_enabled'       => ['Login OTP (1 = on, 0 = off)', 'int', 0, 1],
        'otp_ttl_seconds'         => ['OTP validity (seconds)', 'int', 30, 1800],
        'otp_max_attempts'        => ['Wrong codes allowed per OTP', 'int', 1, 10],
        'pin_max_attempts'        => ['Wrong PINs before PIN lock', 'int', 1, 10],
        'pin_lock_minutes'        => ['PIN lock duration (minutes)', 'int', 1, 1440],
        'approval_threshold'      => ['Manager approval threshold (PHP)', 'money', null, null],
    ];

    private static function guard(array $admin, string $perm = 'settings.manage'): void
    {
        if (!Rbac::roleCan($admin['role'], $perm)) throw new AccessDenied($perm);
    }

    public static function update(array $in, array $admin): array
    {
        self::guard($admin);
        $changed = [];
        Db::tx(function () use ($in, $admin, &$changed) {
            foreach (self::EDITABLE as $key => [$label, $kind, $min, $max]) {
                if (!array_key_exists($key, $in)) continue;
                $raw = trim((string)$in[$key]);
                if ($kind === 'int') {
                    if (!preg_match('/^\d+$/', $raw) || (int)$raw < $min || (int)$raw > $max) throw new DomainError("$label must be between $min and $max.");
                    $val = (string)(int)$raw;
                } else {
                    $val = Money::parse($raw);
                }
                $old = Settings::get($key);
                if ($old !== $val) {
                    Db::run('UPDATE system_settings SET setting_value = ?, updated_by = ?, updated_at = ? WHERE setting_key = ?', [$val, $admin['id'], Clock::sql(), $key]);
                    Audit::log('settings.update', 'system_setting', $key, "$key changed from $old to $val", $admin['id']);
                    $changed[] = $key;
                }
            }
        });
        Settings::clear();
        return $changed;
    }

    public static function updateLimit(int $id, string $perTxn, string $daily, array $admin): void
    {
        self::guard($admin, 'limits.manage');
        $perTxn = Money::parse($perTxn);
        $daily = Money::parse($daily);
        if (Money::cmp($perTxn, $daily) > 0) throw new DomainError('Per-transaction limit cannot exceed the daily limit.');
        $old = Db::one('SELECT l.*, t.name FROM transaction_limits l JOIN account_types t ON t.id = l.account_type_id WHERE l.id = ?', [$id]);
        if (!$old) throw new DomainError('Limit not found.');
        Db::run('UPDATE transaction_limits SET per_txn_limit = ?, daily_limit = ?, updated_by = ?, updated_at = ? WHERE id = ?', [$perTxn, $daily, $admin['id'], Clock::sql(), $id]);
        Audit::log('limits.update', 'transaction_limit', $id, "{$old['name']} {$old['txn_type']} limits: per-txn {$old['per_txn_limit']} -> $perTxn, daily {$old['daily_limit']} -> $daily", $admin['id']);
    }

    public static function updateFee(int $id, string $flat, string $percent, array $admin): void
    {
        self::guard($admin, 'limits.manage');
        $flat = trim($flat);
        if (!preg_match('/^\d{1,13}(\.\d{1,2})?$/', $flat)) throw new DomainError('Flat fee must be a valid amount (0 allowed).');
        $flat = bcadd($flat, '0', 2);
        $percent = trim($percent);
        if (!preg_match('/^\d{1,3}(\.\d{1,2})?$/', $percent) || bccomp($percent, '100', 2) > 0) throw new DomainError('Percent fee must be between 0 and 100.');
        $percent = bcadd($percent, '0', 2);
        $old = Db::one('SELECT f.*, t.name FROM transaction_fees f JOIN account_types t ON t.id = f.account_type_id WHERE f.id = ?', [$id]);
        if (!$old) throw new DomainError('Fee not found.');
        Db::run('UPDATE transaction_fees SET flat_fee = ?, percent_fee = ?, updated_by = ?, updated_at = ? WHERE id = ?', [$flat, $percent, $admin['id'], Clock::sql(), $id]);
        Audit::log('fees.update', 'transaction_fee', $id, "{$old['name']} {$old['txn_type']} fee: flat {$old['flat_fee']} -> $flat, percent {$old['percent_fee']} -> $percent", $admin['id']);
    }

    public static function limits(): array
    {
        return Db::all('SELECT l.*, t.name AS type_name FROM transaction_limits l JOIN account_types t ON t.id = l.account_type_id ORDER BY t.id, l.txn_type');
    }

    public static function fees(): array
    {
        return Db::all('SELECT f.*, t.name AS type_name FROM transaction_fees f JOIN account_types t ON t.id = f.account_type_id ORDER BY t.id, f.txn_type');
    }
}
