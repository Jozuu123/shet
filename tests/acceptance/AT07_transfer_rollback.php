<?php
require_once dirname(__DIR__) . '/acceptance_lib.php';

// Mid-transfer crash rollback is proven with an injected fault at tier 3
// (tests/integration/TransactionTest.php "AT7 failure mid-transfer..."). Over HTTP we check that a
// transfer which fails leaves both balances untouched and creates no transaction.
test('AT07 failed transfer leaves both balances unchanged', function () {
    [$a, , $aNo, $aId] = new_customer('a07');
    [$b, , $bNo, $bId] = new_customer('b07');
    staff_deposit($aNo, '1000.00');
    $b->post('account.php?id=' . $bId, ['action' => 'close'], 'account.php?id=' . $bId);
    see('Account closed', $b);
    customer_txn($a, 'transfer', ['account' => $aId, 'to' => $bNo, 'amount' => '100.00', 'description' => '']);
    $a->post('transact.php', ['type' => 'transfer', 'step' => 'confirm', 'account' => $aId, 'to' => $bNo, 'amount' => '100.00', 'description' => '', 'pin' => '1234']);
    see('is closed', $a);
    assert_eq('1000.00', balance_of($a, $aId));
    assert_eq('0.00', balance_of($b, $bId));
});
