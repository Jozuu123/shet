<?php
require_once dirname(__DIR__) . '/acceptance_lib.php';

test('AT12 cancelling a completed transaction is denied', function () {
    [$c, , $no, $id] = new_customer('a12');
    customer_txn($c, 'deposit', ['account' => $id, 'amount' => '75.00', 'pin' => '1234']);
    see('Transaction completed', $c);
    $txnId = (int)preg_replace('/\D/', '', (string)parse_url($c->url, PHP_URL_QUERY));
    $c->post('transaction.php?id=' . $txnId, ['action' => 'cancel']);
    see('Completed transactions cannot be cancelled', $c);
    assert_eq('75.00', balance_of($c, $id));
});
