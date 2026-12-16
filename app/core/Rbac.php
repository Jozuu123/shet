<?php
declare(strict_types=1);

/**
 * Server-side role/permission guard (CLAUDE.md rule 2).
 * Runtime source of truth is role_permissions; DEFAULT_MATRIX mirrors seed.sql and
 * defines which permissions may never be granted outside their role.
 */
final class Rbac
{
    public const DEFAULT_MATRIX = [
        'admin' => ['dashboard.admin','users.manage','roles.manage','settings.manage','limits.manage','backup.manage',
                    'security.monitor','audit.view','customers.view','accounts.view_all','txn.view_all','fraud.review',
                    'reports.view','notifications.view','profile.password'],
        'manager' => ['dashboard.manager','txn.approve','txn.reverse','fraud.review','employees.monitor','audit.view',
                      'customers.view','accounts.view_all','txn.view_all','reports.view','notifications.view','profile.password'],
        'employee' => ['dashboard.employee','customers.create','customers.update','customers.view','accounts.view_all',
                       'accounts.maintain','txn.deposit_any','txn.withdraw_any','txn.transfer_any','txn.view_all','notifications.view','profile.password'],
        'customer' => ['dashboard.customer','accounts.own','txn.own','notifications.view','profile.password'],
    ];

    /** Permissions that may only ever belong to the given roles, whatever an admin configures. */
    public const RESTRICTED = [
        'users.manage' => ['admin'], 'roles.manage' => ['admin'], 'settings.manage' => ['admin'],
        'limits.manage' => ['admin'], 'backup.manage' => ['admin'], 'security.monitor' => ['admin'],
        'dashboard.admin' => ['admin'],
        'txn.approve' => ['manager'], 'txn.reverse' => ['manager'], 'dashboard.manager' => ['manager'],
        'txn.own' => ['customer'],
        // Counter withdrawals/transfers stay with employees so managers only ever approve, never initiate.
        'txn.withdraw_any' => ['employee'], 'txn.transfer_any' => ['employee'], 'accounts.own' => ['customer'], 'dashboard.customer' => ['customer'],
    ];

    private static array $cache = [];

    public static function allPermissions(): array
    {
        $all = [];
        foreach (self::DEFAULT_MATRIX as $perms) $all = array_merge($all, $perms);
        $all = array_values(array_unique($all));
        sort($all);
        return $all;
    }

    /** Pure check used by the unit tests and by RoleService before granting. */
    public static function grantAllowed(string $role, string $perm): bool
    {
        if (!in_array($perm, self::allPermissions(), true)) return false;
        return !isset(self::RESTRICTED[$perm]) || in_array($role, self::RESTRICTED[$perm], true);
    }

    public static function permissionsFor(string $role): array
    {
        if (!isset(self::$cache[$role])) {
            $rows = Db::all('SELECT rp.permission FROM role_permissions rp JOIN roles r ON r.id = rp.role_id WHERE r.name = ?', [$role]);
            // Defence in depth: drop anything the restriction table forbids for this role.
            self::$cache[$role] = array_values(array_filter(array_column($rows, 'permission'),
                fn($p) => self::grantAllowed($role, $p)));
        }
        return self::$cache[$role];
    }

    public static function roleCan(string $role, string $perm): bool
    {
        return in_array($perm, self::permissionsFor($role), true);
    }

    public static function can(string $perm): bool
    {
        $u = Auth::user();
        return $u !== null && self::roleCan($u['role'], $perm);
    }

    /** Page guard: must be logged in and hold $perm, else redirect to login / 403. */
    public static function require(string $perm): array
    {
        $u = Auth::user();
        if ($u === null) {
            Session::flash('warning', 'Please log in to continue.');
            View::redirect('login.php');
        }
        if (!self::roleCan($u['role'], $perm)) {
            Audit::log('access.denied', 'permission', $perm, 'Access denied to ' . ($_SERVER['SCRIPT_NAME'] ?? 'resource'), $u['id']);
            throw new AccessDenied($perm);
        }
        return $u;
    }

    /** Page guard for pages open to any authenticated user. */
    public static function requireLogin(): array
    {
        $u = Auth::user();
        if ($u === null) { Session::flash('warning', 'Please log in to continue.'); View::redirect('login.php'); }
        return $u;
    }

    public static function clearCache(): void { self::$cache = []; }
}
