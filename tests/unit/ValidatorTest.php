<?php
require_once dirname(__DIR__) . '/support.php';

test('password policy', function () {
    assert_eq('abcdefg1', Validator::password('abcdefg1'));
    foreach (['short1', 'allletters', '12345678'] as $bad) assert_throws(fn() => Validator::password($bad), DomainError::class);
});
test('pin is 4-6 digits', function () {
    assert_eq('1234', Validator::pin('1234'));
    foreach (['123', '1234567', '12a4'] as $bad) assert_throws(fn() => Validator::pin($bad), DomainError::class);
});
test('username, email, date', function () {
    assert_throws(fn() => Validator::username("x'; DROP"), DomainError::class);
    assert_eq('a@b.co', Validator::email('A@B.co'));
    assert_throws(fn() => Validator::date('2026-02-30', 'd'), DomainError::class);
    assert_eq('2026-02-28', Validator::date('2026-02-28', 'd'));
});
test('output escaping neutralises markup', function () {
    assert_eq('&lt;script&gt;alert(&#039;x&#039;)&lt;/script&gt;', View::e("<script>alert('x')</script>"));
});
