<?php
require_once dirname(__DIR__) . '/acceptance_lib.php';

test('AT03 withdrawing more than the balance is rejected', function () {
    [$c, , $no, $id] = new_customer('a03');
    staff_deposit($no, '500.00');
    customer_txn($c, 'withdrawal', ['account' => $id, 'amount' => '500.01', 'pin' => '1234']);
    see('Insufficient balance', $c);
    assert_eq('500.00', balance_of($c, $id));
});
