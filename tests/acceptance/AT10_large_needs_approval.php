<?php
require_once dirname(__DIR__) . '/acceptance_lib.php';

test('AT10 a large transaction requires manager approval', function () {
    [$c, , $no, $id] = new_customer('a10');
    staff_deposit($no, '120000.00');
    customer_txn($c, 'withdrawal', ['account' => $id, 'amount' => '50000.00', 'pin' => '1234']);
    see('pending manager review', $c);
    see('requires manager approval', $c);
    preg_match('/(TXN\w{17})/', $c->last, $m);
    assert_eq('120000.00', balance_of($c, $id));
    $mgr = new Http(); $mgr->login('manager');
    $mgr->get('approvals.php');
    see($m[1], $mgr);
});
