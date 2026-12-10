<?php
require_once dirname(__DIR__) . '/acceptance_lib.php';

test('AT01 customer opening another customer\'s account gets 403', function () {
    [$a] = new_customer('a01');
    [$b, , , $bId] = new_customer('b01');
    $a->get('account.php?id=' . $bId);
    assert_eq(403, $a->code);
    see('Access denied', $a);
    $a->get('statement.php?account=' . $bId);
    assert_eq(403, $a->code);
    $a->get('transactions.php?account=' . $bId);
    assert_eq(403, $a->code);
    $b->get('account.php?id=' . $bId);
    assert_eq(200, $b->code);
});
