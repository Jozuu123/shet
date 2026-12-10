<?php
declare(strict_types=1);

/** Current-user accessor backed by the session. Login flows live in AuthService. */
final class Auth
{
    private static ?array $user = null;
    private static bool $loaded = false;

    public static function user(): ?array
    {
        if (!self::$loaded) {
            self::$loaded = true;
            $uid = $_SESSION['uid'] ?? null;
            if ($uid) {
                $u = Db::one('SELECT u.id, u.username, u.full_name, u.email, u.status, r.name AS role, r.label AS role_label
                              FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ?', [(int)$uid]);
                if ($u && $u['status'] === 'active') {
                    $u['id'] = (int)$u['id'];
                    self::$user = $u;
                } else {
                    // Deactivated while logged in: end the session.
                    Session::destroy();
                }
            }
        }
        return self::$user;
    }

    public static function id(): ?int { return self::user()['id'] ?? null; }

    /** Test/CLI hook: act as a user without a session. */
    public static function actAs(?int $userId): void
    {
        self::$loaded = true;
        self::$user = null;
        if ($userId !== null) {
            $u = Db::one('SELECT u.id, u.username, u.full_name, u.email, u.status, r.name AS role, r.label AS role_label
                          FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ?', [$userId]);
            if ($u) { $u['id'] = (int)$u['id']; self::$user = $u; }
        }
    }

    public static function reset(): void { self::$user = null; self::$loaded = false; }
}
