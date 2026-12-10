<?php
require_once dirname(__DIR__) . '/acceptance_lib.php';

test('AT02 employee opening administrator functions is denied', function () {
    $e = new Http(); $e->login('employee');
    foreach (['users.php', 'settings.php', 'backup.php', 'approvals.php', 'audit.php'] as $p) {
        $e->get($p);
        assert_eq(403, $e->code, $p);
    }
    $e->get('customers.php');
    assert_eq(200, $e->code);
});
