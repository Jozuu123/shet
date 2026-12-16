<?php
require_once dirname(__DIR__) . '/acceptance_lib.php';

test('AT31 employee records a withdrawal and a transfer; the customer confirms with their PIN', function () {
    [, , $no] = new_customer('a31');
    [, , $no2] = new_customer('b31');
    staff_deposit($no, '1000.00');
    $e = new Http(); $e->login('employee');

    // Review step shows the confirmation and asks for the customer's PIN.
    $e->post('transact.php', ['type' => 'withdrawal', 'account' => $no, 'amount' => '200.00', 'description' => 'AT31'], 'transact.php?type=withdrawal');
    see('Confirm the withdrawal', $e);
    see("Customer's transaction PIN", $e);

    // Wrong PIN: refused, nothing recorded.
    $e->post('transact.php', ['type' => 'withdrawal', 'step' => 'confirm', 'account' => $no, 'amount' => '200.00', 'description' => 'AT31', 'pin' => '0000'], 'transact.php?type=withdrawal');
    see('Incorrect transaction PIN', $e);

    // Correct PIN: completed.
    $e->post('transact.php', ['type' => 'withdrawal', 'step' => 'confirm', 'account' => $no, 'amount' => '200.00', 'description' => 'AT31', 'pin' => '1234'], 'transact.php?type=withdrawal');
    see('Transaction completed', $e);

    // Transfer to another customer's account.
    $e->post('transact.php', ['type' => 'transfer', 'account' => $no, 'to' => $no2, 'amount' => '100.00', 'description' => 'AT31'], 'transact.php?type=transfer');
    see('Confirm the transfer', $e);
    $e->post('transact.php', ['type' => 'transfer', 'step' => 'confirm', 'account' => $no, 'to' => $no2, 'amount' => '100.00', 'description' => 'AT31', 'pin' => '1234'], 'transact.php?type=transfer');
    see('Transaction completed', $e);
});
