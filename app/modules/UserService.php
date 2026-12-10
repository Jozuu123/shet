<?php
declare(strict_types=1);

/** Staff user administration and role permissions (Module 9). Admin only. */
final class UserService
{
    private static function guard(array $admin): void
    {
        if (!Rbac::roleCan($admin['role'], 'users.manage')) throw new AccessDenied('users.manage');
    }

    public static function roles(): array { return Db::all('SELECT * FROM roles ORDER BY id'); }

    /** #15: creates an employee/manager; permissions come from the assigned role. */
    public static function createStaff(array $in, array $admin): int
    {
        self::guard($admin);
        $role = Validator::oneOf($in['role'] ?? '', ['employee', 'manager', 'admin'], 'role');
        $username = Validator::username($in['username'] ?? '');
        $email = Validator::email($in['email'] ?? '');
        $name = Validator::required($in['full_name'] ?? '', 'Full name');
        $password = Validator::password($in['password'] ?? '');
        if (Db::value('SELECT 1 FROM users WHERE username = ?', [$username])) throw new DomainError('That username is already taken.');
        if (Db::value('SELECT 1 FROM users WHERE email = ?', [$email])) throw new DomainError('That email is already registered.');
        $roleId = (int)Db::value('SELECT id FROM roles WHERE name = ?', [$role]);
        $id = Db::insert('INSERT INTO users (username, email, full_name, password_hash, role_id, created_by, created_at) VALUES (?,?,?,?,?,?,?)',
            [$username, $email, $name, password_hash($password, PASSWORD_DEFAULT), $roleId, $admin['id'], Clock::sql()]);
        $perms = implode(', ', Rbac::permissionsFor($role));
        Audit::log('user.create', 'user', $id, "Admin created $role account $username with permissions: $perms", $admin['id']);
        Notify::user($id, 'account', 'Welcome', "Your $role account was created. Please change your password after first login.");
        return $id;
    }

    public static function setStatus(int $userId, string $status, array $admin): void
    {
        self::guard($admin);
        Validator::oneOf($status, ['active', 'inactive'], 'status');
        if ($userId === $admin['id']) throw new DomainError('You cannot deactivate your own account.');
        $u = Db::one('SELECT u.username, r.name AS role FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ?', [$userId]);
        if (!$u) throw new DomainError('User not found.');
        Db::run('UPDATE users SET status = ?, updated_at = ?, failed_attempts = 0, locked_until = NULL WHERE id = ?', [$status, Clock::sql(), $userId]);
        Audit::log('user.status', 'user', $userId, "User {$u['username']} ({$u['role']}) set to $status", $admin['id']);
    }

    public static function assignRole(int $userId, string $role, array $admin): void
    {
        self::guard($admin);
        Validator::oneOf($role, ['employee', 'manager', 'admin'], 'role');
        if ($userId === $admin['id']) throw new DomainError('You cannot change your own role.');
        $u = Db::one('SELECT u.username, r.name AS role FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ?', [$userId]);
        if (!$u) throw new DomainError('User not found.');
        if ($u['role'] === 'customer') throw new DomainError('Customer logins cannot be converted to staff roles.');
        if ($u['role'] === $role) throw new DomainError("User is already $role.");
        Db::run('UPDATE users SET role_id = (SELECT id FROM roles WHERE name = ?), updated_at = ? WHERE id = ?', [$role, Clock::sql(), $userId]);
        Audit::log('user.role', 'user', $userId, "User {$u['username']} role {$u['role']} -> $role", $admin['id']);
        Notify::user($userId, 'account', 'Role changed', "Your role was changed to $role.");
    }

    /** Grant/revoke a permission on a staff role; restricted permissions cannot leave their role. */
    public static function setPermission(string $role, string $perm, bool $grant, array $admin): void
    {
        if (!Rbac::roleCan($admin['role'], 'roles.manage')) throw new AccessDenied('roles.manage');
        Validator::oneOf($role, ['manager', 'employee'], 'role');
        if (!in_array($perm, Rbac::allPermissions(), true)) throw new DomainError('Unknown permission.');
        if ($grant && !Rbac::grantAllowed($role, $perm)) throw new DomainError("'$perm' cannot be granted to the $role role.");
        $roleId = (int)Db::value('SELECT id FROM roles WHERE name = ?', [$role]);
        if ($grant) Db::run('INSERT IGNORE INTO role_permissions (role_id, permission) VALUES (?,?)', [$roleId, $perm]);
        else Db::run('DELETE FROM role_permissions WHERE role_id = ? AND permission = ?', [$roleId, $perm]);
        Rbac::clearCache();
        Audit::log('role.permission', 'role', $role, ($grant ? 'Granted ' : 'Revoked ') . "$perm " . ($grant ? 'to' : 'from') . " $role", $admin['id']);
    }

    public static function list(): array
    {
        return Db::all('SELECT u.id, u.username, u.full_name, u.email, u.status, u.locked_until, u.last_login_at, u.created_at, r.name AS role, r.label AS role_label
                        FROM users u JOIN roles r ON r.id = u.role_id ORDER BY r.id, u.username');
    }
}
