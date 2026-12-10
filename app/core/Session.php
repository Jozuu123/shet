<?php
declare(strict_types=1);

final class Session
{
    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) return;
        session_name('BANKSIMSID');
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => Config::get('base_path', '/'),
            'httponly' => true,
            'samesite' => 'Strict',
            'secure'   => !empty($_SERVER['HTTPS']),
        ]);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        session_start();
        self::enforceTimeout();
    }

    /** Idle timeout from system_settings (session_timeout_minutes). */
    private static function enforceTimeout(): void
    {
        if (empty($_SESSION['uid'])) return;
        $limit = 60 * Settings::int('session_timeout_minutes', 15);
        $last = $_SESSION['last_activity'] ?? time();
        if (time() - $last > $limit) {
            $uid = (int)$_SESSION['uid'];
            Audit::log('auth.session_timeout', 'user', $uid, 'Session expired after inactivity', $uid);
            self::destroy();
            session_start();
            $_SESSION['flash'][] = ['warning', 'Your session expired due to inactivity. Please log in again.'];
            return;
        }
        $_SESSION['last_activity'] = time();
    }

    public static function regenerate(): void { session_regenerate_id(true); }

    public static function destroy(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', ['expires' => time() - 42000, 'path' => $p['path'], 'httponly' => true, 'samesite' => 'Strict']);
        }
        session_destroy();
    }

    public static function flash(string $type, string $msg): void { $_SESSION['flash'][] = [$type, $msg]; }

    public static function takeFlash(): array
    {
        $f = $_SESSION['flash'] ?? [];
        unset($_SESSION['flash']);
        return $f;
    }
}
