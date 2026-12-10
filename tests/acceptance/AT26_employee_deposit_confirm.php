<?php
require_once dirname(__DIR__) . '/acceptance_lib.php';

test('AT26 employee deposit shows a confirmation step and writes nothing until confirmed', function () {
    [$c, , $no, $id] = new_customer('a26');
    $e = new Http('BankSim-Acceptance-Emp26'); $e->login('employee');

    // Step 2: review. Must render the confirmation screen and must not move money.
    $e->post('transact.php', ['type' => 'deposit', 'account' => $no, 'amount' => '777.00', 'description' => 'AT26'], 'transact.php');
    assert_eq(200, $e->code);
    see('Confirm the deposit', $e);
    see('PHP 777.00', $e);
    see('name="step" value="confirm"', $e);
    assert_eq('0.00', balance_of($c, $id));

    // Step 3: confirm. Posts exactly once.
    $e->post('transact.php', ['type' => 'deposit', 'step' => 'confirm', 'account' => $no, 'amount' => '777.00', 'description' => 'AT26'], 'transact.php');
    see('Transaction completed', $e);
    assert_eq('777.00', balance_of($c, $id));
});
