<?php
require_once dirname(__DIR__) . '/acceptance_lib.php';

test('AT19 a new bank account starts with a zero balance', function () {
    [$c] = new_customer('a19');
    $c->post('accounts.php', ['account_type' => '2'], 'accounts.php');
    see('opened with a zero balance', $c);
    foreach (my_accounts($c) as $id) assert_eq('0.00', balance_of($c, $id));
});
