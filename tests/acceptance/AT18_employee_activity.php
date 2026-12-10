<?php
require_once dirname(__DIR__) . '/acceptance_lib.php';

test('AT18 an employee modifying an account is recorded', function () {
    [, , $no, $id] = new_customer('a18');
    $e = new Http(); $e->login('employee');
    $e->post('account.php?id=' . $id, ['action' => 'status', 'status' => 'Locked', 'reason' => "AT18 lock $no"], 'account.php?id=' . $id);
    see('Account status updated', $e);
    $mgr = new Http(); $mgr->login('manager');
    $mgr->get('audit.php?actor=employee&action=account.status');
    see("AT18 lock $no", $mgr);
    see('Elena Employee', $mgr);
});
