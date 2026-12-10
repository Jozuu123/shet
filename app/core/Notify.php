<?php
declare(strict_types=1);

/** Internal notification center (no email/SMS). */
final class Notify
{
    public static function user(int $userId, string $category, string $title, string $message): void
    {
        Db::run('INSERT INTO notifications (user_id, category, title, message, created_at) VALUES (?,?,?,?,?)',
            [$userId, $category, mb_substr($title, 0, 120), mb_substr($message, 0, 500), Clock::sql()]);
    }

    /** Notify every active user holding one of the given roles. */
    public static function roles(array $roles, string $category, string $title, string $message, ?int $exceptUserId = null): void
    {
        $in = implode(',', array_fill(0, count($roles), '?'));
        $ids = Db::all("SELECT u.id FROM users u JOIN roles r ON r.id = u.role_id WHERE u.status = 'active' AND r.name IN ($in)", $roles);
        foreach ($ids as $row) {
            if ((int)$row['id'] !== $exceptUserId) self::user((int)$row['id'], $category, $title, $message);
        }
    }

    public static function unreadCount(int $userId): int
    {
        return (int)Db::value('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0', [$userId]);
    }
}
