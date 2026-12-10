<?php
require_once dirname(__DIR__) . '/acceptance_lib.php';

test('AT17 a blocked transaction generates customer and staff notifications', function () {
    [$c, , $no, $id] = new_customer('a17');
    customer_txn($c, 'deposit', ['account' => $id, 'amount' => '350000.00', 'pin' => '1234']);
    see('blocked', $c);
    preg_match('/(TXN\w{17})/', $c->last, $m);
    $c->get('notifications.php');
    see('Transaction blocked', $c);
    $mgr = new Http(); $mgr->login('manager');
    $mgr->get('notifications.php?category=fraud');
    see($m[1], $mgr);
    $adm = new Http(); $adm->login('admin');
    $adm->get('notifications.php?category=fraud');
    see($m[1], $adm);
});
