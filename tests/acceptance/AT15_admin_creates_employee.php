<?php
require_once dirname(__DIR__) . '/acceptance_lib.php';

test('AT15 administrator creates an employee who receives the role permissions', function () {
    $adm = new Http(); $adm->login('admin');
    $u = 'atemp' . bin2hex(random_bytes(3));
    $adm->post('users.php', ['action' => 'create', 'full_name' => 'AT Employee', 'username' => $u, 'email' => "$u@test.local", 'password' => 'Passw0rd1', 'role' => 'employee'], 'users.php');
    see('Staff account created', $adm);
    see($u, $adm);
    $e = new Http(); $e->login($u, 'Passw0rd1');
    $e->get('customers.php'); assert_eq(200, $e->code);
    $e->get('transact.php'); assert_eq(200, $e->code);
    $e->get('users.php'); assert_eq(403, $e->code);
    $e->get('approvals.php'); assert_eq(403, $e->code);
});
