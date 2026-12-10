<?php
require_once dirname(__DIR__) . '/acceptance_lib.php';

test('AT06 suspicious transactions are flagged or blocked by risk class', function () {
    [$c, , $no, $id] = new_customer('a06');
    staff_deposit($no, '20000.00');
    customer_txn($c, 'withdrawal', ['account' => $id, 'amount' => '19000.00', 'pin' => '1234']);
    see('pending manager review', $c);
    see('Suspicious withdrawal pattern', $c);
    customer_txn($c, 'deposit', ['account' => $id, 'amount' => '300000.00', 'pin' => '1234']);
    see('blocked by a security rule', $c);
    see('Unusually large amount', $c);
    assert_eq('20000.00', balance_of($c, $id));
});
