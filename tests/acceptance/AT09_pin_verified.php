<?php
require_once dirname(__DIR__) . '/acceptance_lib.php';

test('AT09 customer transactions require the transaction PIN', function () {
    [$c, , $no, $id] = new_customer('a09');
    staff_deposit($no, '300.00');
    customer_txn($c, 'withdrawal', ['account' => $id, 'amount' => '50.00', 'pin' => '9999']);
    see('Incorrect transaction PIN', $c);
    assert_eq('300.00', balance_of($c, $id));
    customer_txn($c, 'withdrawal', ['account' => $id, 'amount' => '50.00', 'pin' => '1234']);
    see('Transaction completed', $c);
    assert_eq('250.00', balance_of($c, $id));
});
