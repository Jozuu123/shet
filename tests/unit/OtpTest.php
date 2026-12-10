<?php
require_once dirname(__DIR__) . '/support.php';

function otp_row(string $code, string $expires, ?string $used = null, int $attempts = 0): array
{
    return ['code_hash' => password_hash($code, PASSWORD_DEFAULT), 'expires_at' => $expires, 'used_at' => $used, 'attempts' => $attempts];
}

test('generated codes are 6 digits', function () {
    for ($i = 0; $i < 50; $i++) assert_true((bool)preg_match('/^\d{6}$/', Otp::generateCode()));
});
test('valid unexpired code passes', function () {
    $now = new DateTimeImmutable('2026-01-01 10:00:00');
    assert_eq('ok', Otp::check(otp_row('123456', '2026-01-01 10:05:00'), '123456', $now, 5));
});
test('AT23 expired OTP rejected (clock-injected)', function () {
    $now = new DateTimeImmutable('2026-01-01 10:05:01');
    assert_eq('expired', Otp::check(otp_row('123456', '2026-01-01 10:05:00'), '123456', $now, 5));
});
test('AT24 used OTP rejected', function () {
    $now = new DateTimeImmutable('2026-01-01 10:00:00');
    assert_eq('used', Otp::check(otp_row('123456', '2026-01-01 10:05:00', '2026-01-01 09:59:00'), '123456', $now, 5));
});
test('wrong code invalid, attempts cap locks', function () {
    $now = new DateTimeImmutable('2026-01-01 10:00:00');
    assert_eq('invalid', Otp::check(otp_row('123456', '2026-01-01 10:05:00'), '654321', $now, 5));
    assert_eq('locked', Otp::check(otp_row('123456', '2026-01-01 10:05:00', null, 5), '123456', $now, 5));
});
