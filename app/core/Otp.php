<?php
declare(strict_types=1);

/**
 * Simulated OTP: random_int code, stored hashed, with expiry, single use and attempt cap.
 * The plaintext code is delivered to the simulated SMS outbox (SimSms) and returned to the caller;
 * pages show it only when Config 'otp_onscreen' is on (spec §6 Module 1 / §12-C).
 */
final class Otp
{
    public const PURPOSES = ['login', 'password_reset', 'pin_reset'];

    public static function generateCode(): string
    {
        return str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    public static function issue(int $userId, string $purpose): string
    {
        if (!in_array($purpose, self::PURPOSES, true)) throw new InvalidArgumentException('bad purpose');
        $now = Clock::now();
        // Invalidate earlier unused codes for the same purpose.
        Db::run('UPDATE otp_verifications SET used_at = ? WHERE user_id = ? AND purpose = ? AND used_at IS NULL',
            [Clock::sql($now), $userId, $purpose]);
        $code = self::generateCode();
        $ttl = Settings::int('otp_ttl_seconds', 300);
        Db::run('INSERT INTO otp_verifications (user_id, purpose, code_hash, expires_at, ip_address, created_at) VALUES (?,?,?,?,?,?)',
            [$userId, $purpose, password_hash($code, PASSWORD_DEFAULT), Clock::sql($now->modify("+$ttl seconds")), Request::ip(), Clock::sql($now)]);
        SimSms::deliver($userId, $purpose, $code);
        return $code;
    }

    /** Whether pages may display the code (classroom demo switch; off by default). */
    public static function onScreen(): bool
    {
        return (bool)Config::get('otp_onscreen', false);
    }

    /**
     * Caps how many codes a user can request per purpose in a rolling window, so resend and recovery
     * can't be used to mint unlimited fresh codes (each with its own attempt allowance).
     */
    public static function throttle(int $userId, string $purpose): void
    {
        $window = Settings::int('otp_issue_window_seconds', 900);
        $limit = Settings::int('otp_issue_limit', 5);
        $since = Clock::sql(Clock::now()->modify("-$window seconds"));
        $n = (int)Db::value('SELECT COUNT(*) FROM otp_verifications WHERE user_id = ? AND purpose = ? AND created_at >= ?', [$userId, $purpose, $since]);
        if ($n >= $limit) {
            Audit::log('otp.throttled', 'otp', $purpose, "OTP request refused ($purpose): $n codes in the last $window seconds", $userId);
            throw new DomainError('Too many codes were requested. Wait a few minutes before asking for another one.');
        }
    }

    /**
     * Pure decision used by verify() and unit tests.
     * Returns 'ok' | 'expired' | 'used' | 'invalid' | 'locked'.
     */
    public static function check(array $row, string $code, DateTimeImmutable $now, int $maxAttempts): string
    {
        if ($row['used_at'] !== null) return 'used';
        if ((int)$row['attempts'] >= $maxAttempts) return 'locked';
        if ($now > new DateTimeImmutable($row['expires_at'])) return 'expired';
        if (!preg_match('/^\d{6}$/', $code) || !password_verify($code, $row['code_hash'])) return 'invalid';
        return 'ok';
    }

    /** Seconds until the latest unused code for this user/purpose expires (0 if none or expired). Display only. */
    public static function secondsLeft(int $userId, string $purpose): int
    {
        $exp = Db::value('SELECT expires_at FROM otp_verifications WHERE user_id = ? AND purpose = ? AND used_at IS NULL ORDER BY id DESC LIMIT 1',
            [$userId, $purpose]);
        if (!$exp) return 0;
        return max(0, (new DateTimeImmutable((string)$exp))->getTimestamp() - Clock::now()->getTimestamp());
    }

    /** Verifies and consumes the latest OTP for this user/purpose. Throws DomainError on failure. */
    public static function verify(int $userId, string $purpose, string $code): void
    {
        $result = Db::tx(function () use ($userId, $purpose, $code) {
            $row = Db::one('SELECT * FROM otp_verifications WHERE user_id = ? AND purpose = ? ORDER BY id DESC LIMIT 1 FOR UPDATE',
                [$userId, $purpose]);
            if ($row === null) return 'missing';
            $now = Clock::now();
            $r = self::check($row, $code, $now, Settings::int('otp_max_attempts', 5));
            if ($r === 'ok') {
                Db::run('UPDATE otp_verifications SET used_at = ? WHERE id = ?', [Clock::sql($now), $row['id']]);
            } elseif ($r === 'invalid') {
                Db::run('UPDATE otp_verifications SET attempts = attempts + 1 WHERE id = ?', [$row['id']]);
            }
            return $r;
        });
        Audit::log('otp.verify', 'otp', $purpose, "OTP verification ($purpose): $result", $userId);
        $messages = [
            'missing' => 'No verification code was requested. Please request a new code.',
            'expired' => 'This verification code has expired. Please request a new code.',
            'used'    => 'This verification code has already been used. Please request a new code.',
            'locked'  => 'Too many wrong attempts for this code. Please request a new code.',
            'invalid' => 'The verification code is incorrect.',
        ];
        if ($result !== 'ok') throw new DomainError($messages[$result]);
    }
}
