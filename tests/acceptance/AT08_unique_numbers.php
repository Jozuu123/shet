<?php
require_once dirname(__DIR__) . '/acceptance_lib.php';

test('AT08 a customer\'s multiple accounts receive unique numbers', function () {
    [$c] = new_customer('a08');
    $c->post('accounts.php', ['account_type' => '2'], 'accounts.php');
    $c->post('accounts.php', ['account_type' => '1'], 'accounts.php');
    $nums = array_keys(my_accounts($c));
    assert_eq(3, count($nums));
    assert_eq(3, count(array_unique($nums)));
    foreach ($nums as $n) assert_true((bool)preg_match('/^\d{10}$/', (string)$n));
});
