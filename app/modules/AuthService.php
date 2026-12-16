<?php
declare(strict_types=1);

/** Login (password + simulated OTP), lockout, login monitoring, logout, password change/recovery (Module 1). */
final class AuthService
{
    private const DUMMY_HASH = '$2y$12$arfgOmU4SZ9DONTosegz1OczighPgUWG8ojMlFEvg5B9bFyoZLqEe';

    public static function recordAttempt(?int $userId, string $username, bool $success, string $reason): void
    {
        Db::run('INSERT INTO login_attempts (user_id, username, success, reason, ip_address, user_agent, attempted_at) VALUES (?,?,?,?,?,?,?)',
            [$userId, mb_substr($username, 0, 50), $success ? 1 : 0, $reason, Request::ip(), Request::userAgent(), Clock::sql()]);
    }

    /**
     * Step 1: password. Returns ['user_id'=>int, 'otp'=>?string]; otp is null when the
     * login OTP is disabled (caller then calls completeLogin directly).
     */
    public static function attemptPassword(string $username, string $password): array
    {
        $username = trim($username);
        $u = Db::one('SELECT u.*, r.name AS role FROM users u JOIN roles r ON r.id = u.role_id WHERE u.username = ?', [$username]);
        $generic = 'Invalid username or password.';
        if (!$u) {
            password_verify($password, self::DUMMY_HASH); // equalise timing
            self::recordAttempt(null, $username, false, 'unknown_user');
            throw new DomainError($generic);
        }
        $uid = (int)$u['id'];
        $now = Clock::now();
        if ($u['locked_until'] && new DateTimeImmutable($u['locked_until']) > $now) {
            self::recordAttempt($uid, $username, false, 'locked');
            $mins = (int)ceil(((new DateTimeImmutable($u['locked_until']))->getTimestamp() - $now->getTimestamp()) / 60);
            throw new DomainError("This account is temporarily locked after repeated failed logins. Try again in about $mins minute(s).");
        }
        if ($u['status'] === 'inactive') {
            self::recordAttempt($uid, $username, false, 'inactive');
            throw new DomainError('This user account is deactivated. Contact the administrator.');
        }
        if (!password_verify($password, $u['password_hash'])) {
            self::registerFailure($u, 'bad_password');
            throw new DomainError(self::lockedNow($uid) ? 'Too many failed attempts. This account is temporarily locked.' : $generic);
        }
        // Registration state is only revealed to someone who knows the password.
        if ($u['status'] === 'pending') {
            self::recordAttempt($uid, $username, false, 'pending_approval');
            throw new DomainError('Your registration is waiting for approval by bank staff. You can sign in once an employee approves it.');
        }
        if ($u['status'] !== 'active') {
            self::recordAttempt($uid, $username, false, 'registration_rejected');
            throw new DomainError('Your registration was not approved. Contact the bank for details.');
        }
        if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
            Db::run('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $uid]);
        }
        $otp = Settings::int('login_otp_enabled', 1) ? Otp::issue($uid, 'login') : null;
        return ['user_id' => $uid, 'otp' => $otp];
    }

    private static function lockedNow(int $uid): bool
    {
        $lu = Db::value('SELECT locked_until FROM users WHERE id = ?', [$uid]);
        return $lu !== null && new DateTimeImmutable($lu) > Clock::now();
    }

    /** Counts a failure; at the threshold applies a temporary lockout (#5) with alerts. */
    public static function registerFailure(array $u, string $reason): void
    {
        $uid = (int)$u['id'];
        self::recordAttempt($uid, $u['username'], false, $reason);
        $max = Settings::int('max_login_attempts', 5);
        Db::run('UPDATE users SET failed_attempts = failed_attempts + 1 WHERE id = ?', [$uid]);
        $fails = (int)Db::value('SELECT failed_attempts FROM users WHERE id = ?', [$uid]);
        if ($fails >= $max) {
            $mins = Settings::int('lockout_minutes', 15);
            Db::run('UPDATE users SET failed_attempts = 0, locked_until = ? WHERE id = ?', [Clock::sql(Clock::now()->modify("+$mins minutes")), $uid]);
            Audit::log('auth.lockout', 'user', $uid, "User {$u['username']} locked for $mins minutes after $fails failed attempts from " . Request::ip(), $uid);
            Db::run('INSERT INTO fraud_alerts (user_id, rule_code, severity, reason, created_at) VALUES (?,?,?,?,?)',
                [$uid, 'REPEATED_FAILED_LOGIN', 'flag', "$fails consecutive failed logins for {$u['username']} (last from " . Request::ip() . ')', Clock::sql()]);
            Notify::user($uid, 'security', 'Account temporarily locked', "Your login was locked for $mins minutes after $fails failed attempts. If this was not you, change your password.");
            Notify::roles(['admin', 'manager'], 'security', 'Repeated failed logins', "User {$u['username']} was locked after $fails failed login attempts from " . Request::ip() . '.');
        } else {
            Audit::log('auth.failed', 'user', $uid, "Failed login ($reason) for {$u['username']} ($fails/$max)", $uid);
        }
    }

    /** Step 2: OTP. On success completes the login. */
    public static function verifyLoginOtp(int $userId, string $code): void
    {
        try {
            Otp::verify($userId, 'login', $code);
        } catch (DomainError $e) {
            $u = Db::one('SELECT * FROM users WHERE id = ?', [$userId]);
            if ($u) self::registerFailure($u, 'bad_otp');
            throw $e;
        }
        self::completeLogin($userId);
    }

    /** Establishes the session, records IP/UA (#14) and raises unusual-login alerts. */
    public static function completeLogin(int $userId): void
    {
        $u = Db::one('SELECT u.*, r.name AS role FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ?', [$userId]);
        $ip = Request::ip(); $ua = Request::userAgent();
        $prior = (int)Db::value('SELECT COUNT(*) FROM login_attempts WHERE user_id = ? AND success = 1', [$userId]);
        $known = (int)Db::value('SELECT COUNT(*) FROM login_attempts WHERE user_id = ? AND success = 1 AND ip_address = ? AND user_agent = ?', [$userId, $ip, $ua]);
        $newDevice = $prior > 0 && $known === 0;

        self::recordAttempt($userId, $u['username'], true, 'login');
        Db::run('UPDATE users SET failed_attempts = 0, locked_until = NULL, last_login_at = ? WHERE id = ?', [Clock::sql(), $userId]);

        if (PHP_SAPI !== 'cli' || session_status() === PHP_SESSION_ACTIVE) {
            Session::regenerate();
            $_SESSION['uid'] = $userId;
            $_SESSION['last_activity'] = time();
            $_SESSION['new_device'] = $newDevice;
            unset($_SESSION['pending_uid'], $_SESSION['pending_otp']);
        }
        Auth::reset();
        Audit::log('auth.login', 'user', $userId, "Login from IP $ip, device: $ua", $userId);
        if ($newDevice) {
            Db::run('INSERT INTO fraud_alerts (user_id, rule_code, severity, reason, created_at) VALUES (?,?,?,?,?)',
                [$userId, 'UNUSUAL_LOGIN', 'flag', "Login from an unrecognised IP/browser: $ip / " . mb_substr($ua, 0, 120), Clock::sql()]);
            Notify::user($userId, 'security', 'New device login', "Your account was accessed from a new device or location (IP $ip). If this was not you, change your password immediately.");
            Notify::roles(['admin'], 'security', 'Unusual login activity', "{$u['username']} logged in from an unrecognised IP/browser ($ip).");
        } else {
            Notify::user($userId, 'login', 'Login alert', "Successful login from IP $ip.");
        }
    }

    public static function logout(): void
    {
        $uid = Auth::id();
        if ($uid) Audit::log('auth.logout', 'user', $uid, 'User logged out', $uid);
        Session::destroy();
    }

    public static function changePassword(int $userId, string $current, string $new, string $confirm): void
    {
        $hash = Db::value('SELECT password_hash FROM users WHERE id = ?', [$userId]);
        if (!$hash || !password_verify($current, $hash)) throw new DomainError('Current password is incorrect.');
        if ($new !== $confirm) throw new DomainError('New passwords do not match.');
        Validator::password($new);
        if (password_verify($new, $hash)) throw new DomainError('New password must differ from the current one.');
        Db::run('UPDATE users SET password_hash = ?, password_changed_at = ? WHERE id = ?', [password_hash($new, PASSWORD_DEFAULT), Clock::sql(), $userId]);
        if (session_status() === PHP_SESSION_ACTIVE) Session::regenerate();
        Audit::log('auth.password_change', 'user', $userId, 'Password changed', $userId);
        Notify::user($userId, 'security', 'Password changed', 'Your password was changed. If this was not you, contact the bank immediately.');
    }

    /**
     * Recovery step 1 (#25): issues a password_reset OTP to the simulated SMS outbox once the username AND
     * the registered email match an active user. Returns [userId, code], or null when the details don't match
     * or too many codes were requested. Callers must answer both cases the same way (no account enumeration).
     */
    public static function startRecovery(string $username, string $email): ?array
    {
        $u = Db::one("SELECT id FROM users WHERE username = ? AND status = 'active'", [trim($username)]);
        $email = mb_strtolower(trim($email));
        if (!$u || $email === '' || !hash_equals(mb_strtolower((string)Db::value('SELECT email FROM users WHERE id = ?', [$u['id']])), $email)) {
            Audit::log('auth.recovery_refused', 'user', $u['id'] ?? null, 'Password recovery requested with details that do not match an active user', $u ? (int)$u['id'] : null);
            return null;
        }
        try {
            Otp::throttle((int)$u['id'], 'password_reset');
        } catch (DomainError) {
            return null;
        }
        $code = Otp::issue((int)$u['id'], 'password_reset');
        Audit::log('auth.recovery_start', 'user', $u['id'], 'Password recovery OTP issued', (int)$u['id']);
        return [(int)$u['id'], $code];
    }

    /** Recovery step 2: OTP must verify before the password changes. */
    public static function completeRecovery(int $userId, string $code, string $new, string $confirm): void
    {
        if ($new !== $confirm) throw new DomainError('New passwords do not match.');
        Validator::password($new);
        $u = Db::one('SELECT * FROM users WHERE id = ?', [$userId]);
        if (!$u) throw new DomainError('The verification code is incorrect.');
        if ($u['locked_until'] && new DateTimeImmutable($u['locked_until']) > Clock::now()) {
            throw new DomainError('Too many failed attempts. Password recovery is paused for this account; try again later.');
        }
        try {
            Otp::verify($userId, 'password_reset', $code);
        } catch (DomainError $e) {
            self::registerFailure($u, 'bad_recovery_otp'); // wrong recovery codes count toward lockout
            throw $e;
        }
        Db::run('UPDATE users SET password_hash = ?, password_changed_at = ?, failed_attempts = 0, locked_until = NULL WHERE id = ?',
            [password_hash($new, PASSWORD_DEFAULT), Clock::sql(), $userId]);
        Audit::log('auth.password_reset', 'user', $userId, 'Password reset via OTP', $userId);
        Notify::user($userId, 'security', 'Password changed', 'Your password was reset using a verification code.');
    }
}
