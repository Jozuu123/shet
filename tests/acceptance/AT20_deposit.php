<?php
require_once dirname(__DIR__) . '/acceptance_lib.php';

test('AT20 a customer deposit increases the balance and is recorded', function () {
    [$c, , , $id] = new_customer('a20');
    customer_txn($c, 'deposit', ['account' => $id, 'amount' => '1234.56', 'pin' => '1234']);
    see('Transaction completed', $c);
    preg_match('/(TXN\w{17})/', $c->last, $m);
    assert_eq('1234.56', balance_of($c, $id));
    $c->get('transactions.php?type=deposit');
    see($m[1], $c);
});
