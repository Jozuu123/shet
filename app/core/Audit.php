<?php
declare(strict_types=1);

/** Append-only audit trail (CLAUDE.md rule 6). There is intentionally no update/delete method. */
final class Audit
{
    public static function log(string $action, ?string $entityType, $entityId, string $description, ?int $actorId = null): void
    {
        $actorId ??= Auth::id();
        $role = null;
        if ($actorId !== null) {
            $role = Db::value('SELECT r.name FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ?', [$actorId]);
        }
        Db::run(
            'INSERT INTO audit_logs (actor_user_id, actor_role, action, entity_type, entity_id, description, ip_address, user_agent, created_at)
             VALUES (?,?,?,?,?,?,?,?,?)',
            [$actorId, $role, $action, $entityType, $entityId === null ? null : (string)$entityId,
             mb_substr($description, 0, 500), Request::ip(), Request::userAgent(), Clock::sql()]
        );
    }
}
