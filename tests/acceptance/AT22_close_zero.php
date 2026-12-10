<?php
require_once dirname(__DIR__) . '/acceptance_lib.php';

test('AT22 closing an account with zero balance and nothing pending closes it automatically', function () {
    [$c, , $no, $id] = new_customer('a22');
    staff_deposit($no, '40.00');
    customer_txn($c, 'withdrawal', ['account' => $id, 'amount' => '40.00', 'pin' => '1234']);
    $c->post('account.php?id=' . $id, ['action' => 'close'], 'account.php?id=' . $id);
    see('Account closed', $c);
    $c->get('transactions.php?account=' . $id);
    see('Withdrawal', $c, 'history must be retained');
});
