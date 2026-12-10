<?php
require_once dirname(__DIR__) . '/support.php';

test('generated account numbers are 10 digits and Luhn-valid', function () {
    $seen = [];
    for ($i = 0; $i < 500; $i++) {
        $n = AccountService::generateNumber();
        assert_true(AccountService::isValidNumber($n), "invalid $n");
        $seen[$n] = true;
    }
    assert_true(count($seen) > 495, 'too many collisions');
});
test('Luhn detects a single-digit typo', function () {
    assert_true(AccountService::isValidNumber('1000000016'));
    assert_true(!AccountService::isValidNumber('1000000017'));
});
test('AT21 closure blocked with remaining funds', function () {
    $b = AccountService::closureBlockers('10.00', 0, 0, 'Active');
    assert_eq(1, count($b));
    assert_true(str_contains($b[0], 'balance'));
});
test('AT22 closure allowed at zero with nothing pending', function () {
    assert_eq([], AccountService::closureBlockers('0.00', 0, 0, 'Active'));
});
test('closure blocked by pending txns, open fraud, lock', function () {
    assert_eq(3, count(AccountService::closureBlockers('0.00', 1, 1, 'Locked')));
});
