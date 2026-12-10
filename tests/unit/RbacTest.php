<?php
require_once dirname(__DIR__) . '/support.php';

test('AT2 employee matrix has no admin-only permission', function () {
    foreach (['users.manage', 'roles.manage', 'settings.manage', 'limits.manage', 'backup.manage', 'security.monitor', 'dashboard.admin'] as $p) {
        assert_true(!in_array($p, Rbac::DEFAULT_MATRIX['employee'], true), "employee has $p");
        assert_true(!Rbac::grantAllowed('employee', $p), "$p grantable to employee");
    }
});
test('rule 7: approval can never be granted to employee or customer', function () {
    foreach (['employee', 'customer', 'admin'] as $r) {
        assert_true(!Rbac::grantAllowed($r, 'txn.approve'), "txn.approve grantable to $r");
    }
    assert_true(Rbac::grantAllowed('manager', 'txn.approve'));
});
test('default matrix respects restrictions', function () {
    foreach (Rbac::DEFAULT_MATRIX as $role => $perms) {
        foreach ($perms as $p) assert_true(Rbac::grantAllowed($role, $p), "$role/$p");
    }
});
test('unknown permission is not grantable', function () {
    assert_true(!Rbac::grantAllowed('manager', 'root.everything'));
});
