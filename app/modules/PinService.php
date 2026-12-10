<?php
declare(strict_types=1);

/** Transaction PIN: hashed, attempt-limited, recoverable via simulated OTP. */
final class PinService
{
    public static function has(int $userId): bool
    {
        return (bool)Db::value('SELECT 1 FROM transaction_pins WHERE user_id = ?', [$userId]);
    }

    public static function verify(int $userId, string $pin): void
    {
        $row = Db::one('SELECT * FROM transaction_pins WHERE user_id = ?', [$userId]);
        if (!$row) throw new DomainError('Set up your transaction PIN before making transactions.');
        $now = Clock::now();
        if ($row['locked_until'] && new DateTimeImmutable($row['locked_until']) > $now) {
            throw new DomainError('Your transaction PIN is temporarily locked after too many wrong attempts. Try later or recover it via OTP.');
        }
        if (!preg_match('/^\d{4,6}$/', $pin) || !password_verify($pin, $row['pin_hash'])) {
            $max = Settings::int('pin_max_attempts', 3);
            $fails = (int)$row['failed_attempts'] + 1;
            if ($fails >= $max) {
                $until = Clock::sql($now->modify('+' . Settings::int('pin_lock_minutes', 30) . ' minutes'));
                Db::run('UPDATE transaction_pins SET failed_attempts = 0, locked_until = ? WHERE user_id = ?', [$until, $userId]);
                Audit::log('pin.locked', 'user', $userId, 'Transaction PIN locked after repeated wrong entries', $userId);
                Notify::user($userId, 'security', 'Transaction PIN locked', 'Your transaction PIN was locked after repeated wrong entries.');
                throw new DomainError('Incorrect PIN. Your PIN is now temporarily locked.');
            }
            Db::run('UPDATE transaction_pins SET failed_attempts = ? WHERE user_id = ?', [$fails, $userId]);
            Audit::log('pin.failed', 'user', $userId, "Wrong transaction PIN ($fails/$max)", $userId);
            throw new DomainError('Incorrect transaction PIN.');
        }
        Db::run('UPDATE transaction_pins SET failed_attempts = 0, locked_until = NULL WHERE user_id = ?', [$userId]);
        Audit::log('pin.verified', 'user', $userId, 'Transaction PIN verified', $userId);
    }

    /** First-time setup, or change with the current PIN. */
    public static function set(int $userId, string $newPin, ?string $currentPin): void
    {
        $newPin = Validator::pin($newPin);
        if (self::has($userId)) {
            if ($currentPin === null || $currentPin === '') throw new DomainError('Enter your current PIN.');
            self::verify($userId, $currentPin);
        }
        self::store($userId, $newPin);
        Audit::log('pin.set', 'user', $userId, 'Transaction PIN set/changed', $userId);
        Notify::user($userId, 'security', 'Transaction PIN updated', 'Your transaction PIN was changed. If this was not you, contact the bank.');
    }

    /** Recovery after a verified pin_reset OTP. */
    public static function resetWithOtp(int $userId, string $code, string $newPin): void
    {
        $newPin = Validator::pin($newPin);
        Otp::verify($userId, 'pin_reset', $code);
        self::store($userId, $newPin);
        Audit::log('pin.recovered', 'user', $userId, 'Transaction PIN reset via OTP', $userId);
        Notify::user($userId, 'security', 'Transaction PIN recovered', 'Your transaction PIN was reset using a verification code.');
    }

    private static function store(int $userId, string $pin): void
    {
        Db::run('INSERT INTO transaction_pins (user_id, pin_hash, failed_attempts, locked_until, updated_at) VALUES (?,?,0,NULL,?)
                 ON DUPLICATE KEY UPDATE pin_hash = VALUES(pin_hash), failed_attempts = 0, locked_until = NULL, updated_at = VALUES(updated_at)',
            [$userId, password_hash($pin, PASSWORD_DEFAULT), Clock::sql()]);
    }
}
