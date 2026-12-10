<?php
require_once dirname(__DIR__) . '/support.php';

test('parse accepts 2dp and canonicalises', function () {
    assert_eq('10.00', Money::parse('10'));
    assert_eq('1234.50', Money::parse('1,234.5'));
    assert_eq('0.01', Money::parse('0.01'));
});
test('parse rejects zero, negatives, 3dp, junk', function () {
    foreach (['0', '-5', '1.234', 'abc', '', '1e5', '12345678901234'] as $bad) {
        assert_throws(fn() => Money::parse($bad), DomainError::class);
    }
});
test('add/sub/cmp are exact (no float drift)', function () {
    assert_eq('0.30', Money::add('0.10', '0.20'));
    assert_eq('9999999999999.98', Money::sub('9999999999999.99', '0.01'));
    assert_eq(0, Money::cmp('100.00', '100'));
});
test('percent rounds half up to cents', function () {
    assert_eq('0.10', Money::percent('100.00', '0.10'));
    assert_eq('0.01', Money::percent('5.00', '0.10'));   // 0.005 -> 0.01
    assert_eq('0.00', Money::percent('4.00', '0.10'));   // 0.004 -> 0.00
});
test('format groups thousands', function () {
    assert_eq('PHP 1,234,567.89', Money::format('1234567.89'));
    assert_eq('PHP 0.00', Money::format(null));
});
