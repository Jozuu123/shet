<?php
require_once dirname(__DIR__) . '/acceptance_lib.php';

test('AT13 exceeding the daily transaction limit is rejected', function () {
    // Savings withdrawal: per-transaction 200,000 / daily 300,000 (seed). Pending counts toward the limit.
    [$c, , $no, $id] = new_customer('a13');
    staff_deposit($no, '250000.00');
    staff_deposit($no, '250000.00');
    customer_txn($c, 'withdrawal', ['account' => $id, 'amount' => '200000.00', 'pin' => '1234']);
    see('pending manager review', $c);
    customer_txn($c, 'withdrawal', ['account' => $id, 'amount' => '100000.01', 'pin' => '1234']);
    see('Daily withdrawal limit', $c);
    assert_eq('500000.00', balance_of($c, $id));
});
