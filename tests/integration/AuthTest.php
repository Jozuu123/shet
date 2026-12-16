<?php
require_once dirname(__DIR__) . '/support.php';

function as_client(string $ip, string $ua): void { $_SERVER['REMOTE_ADDR'] = $ip; $_SERVER['HTTP_USER_AGENT'] = $ua; }

test('password + OTP login succeeds and records success', function () {
    fresh_db();
    as_client('10.0.0.1', 'UA-A');
    $r = AuthService::attemptPassword('customer', 'Passw0rd!');
    assert_true(is_string($r['otp']));
    AuthService::verifyLoginOtp($r['user_id'], $r['otp']);
    assert_eq(1, (int)Db::value("SELECT COUNT(*) FROM login_attempts WHERE user_id = 4 AND success = 1"));
    assert_eq(1, audit_count('auth.login'));
});
test('AT5 repeated wrong passwords lock the account temporarily', function () {
    fresh_db();
    for ($i = 0; $i < 5; $i++) expect_domain(fn() => AuthService::attemptPassword('customer', 'wrong-pass1'));
    $locked = Db::value('SELECT locked_until FROM users WHERE id = 4');
    assert_true($locked !== null, 'not locked');
    expect_domain(fn() => AuthService::attemptPassword('customer', 'Passw0rd!'), 'locked');
    assert_eq(1, audit_count('auth.lockout'));
    assert_true((int)Db::value("SELECT COUNT(*) FROM notifications WHERE user_id = 4 AND title LIKE '%locked%'") >= 1, 'no lockout notice');
    assert_true((int)Db::value("SELECT COUNT(*) FROM notifications WHERE user_id = 1 AND category = 'security'") >= 1, 'admin not told');
    // lockout expires
    Clock::set(Clock::now()->modify('+16 minutes'));
    $r = AuthService::attemptPassword('customer', 'Passw0rd!');
    assert_true($r['user_id'] === 4);
});
test('AT14 login from another device records IP + UA and raises alert', function () {
    fresh_db();
    as_client('10.0.0.1', 'UA-Desktop');
    $r = AuthService::attemptPassword('customer', 'Passw0rd!');
    AuthService::verifyLoginOtp($r['user_id'], $r['otp']);
    as_client('203.0.113.9', 'UA-Phone');
    $r = AuthService::attemptPassword('customer', 'Passw0rd!');
    AuthService::verifyLoginOtp($r['user_id'], $r['otp']);
    $row = Db::one('SELECT ip_address, user_agent FROM login_attempts WHERE user_id = 4 AND success = 1 ORDER BY id DESC LIMIT 1');
    assert_eq('203.0.113.9', $row['ip_address']);
    assert_eq('UA-Phone', $row['user_agent']);
    assert_eq(1, (int)Db::value("SELECT COUNT(*) FROM fraud_alerts WHERE rule_code = 'UNUSUAL_LOGIN' AND user_id = 4"));
    assert_eq(1, (int)Db::value("SELECT COUNT(*) FROM notifications WHERE user_id = 4 AND title = 'New device login'"));
});
test('AT24 reused OTP is rejected', function () {
    fresh_db();
    $code = Otp::issue(4, 'login');
    Otp::verify(4, 'login', $code);
    expect_domain(fn() => Otp::verify(4, 'login', $code), 'already been used');
});
test('AT23 expired OTP is rejected', function () {
    fresh_db();
    $code = Otp::issue(4, 'password_reset');
    Clock::set(Clock::now()->modify('+301 seconds'));
    expect_domain(fn() => Otp::verify(4, 'password_reset', $code), 'expired');
});
test('OTP stored hashed, never plaintext', function () {
    fresh_db();
    $code = Otp::issue(4, 'login');
    $hash = Db::value('SELECT code_hash FROM otp_verifications ORDER BY id DESC LIMIT 1');
    assert_true($hash !== $code && password_verify($code, $hash));
});
test('AT25 password recovery requires a valid OTP', function () {
    fresh_db();
    [$uid, $code] = AuthService::startRecovery('customer', 'relos@banksim.local');
    $before = Db::value('SELECT password_hash FROM users WHERE id = ?', [$uid]);
    $wrong = $code === '000000' ? '111111' : '000000';
    expect_domain(fn() => AuthService::completeRecovery($uid, $wrong, 'NewPass123', 'NewPass123'), 'incorrect');
    assert_eq($before, Db::value('SELECT password_hash FROM users WHERE id = ?', [$uid]));
    AuthService::completeRecovery($uid, $code, 'NewPass123', 'NewPass123');
    assert_true(password_verify('NewPass123', Db::value('SELECT password_hash FROM users WHERE id = ?', [$uid])));
});
test('inactive user cannot log in', function () {
    fresh_db();
    UserService::setStatus(3, 'inactive', user('admin'));
    expect_domain(fn() => AuthService::attemptPassword('employee', 'Passw0rd!'), 'deactivated');
});
test('password change requires the current password and notifies', function () {
    fresh_db();
    expect_domain(fn() => AuthService::changePassword(4, 'nope', 'NewPass123', 'NewPass123'), 'incorrect');
    AuthService::changePassword(4, 'Passw0rd!', 'NewPass123', 'NewPass123');
    assert_eq(1, (int)Db::value("SELECT COUNT(*) FROM notifications WHERE user_id = 4 AND title = 'Password changed'"));
});

test('recovery needs the registered email; a mismatch issues nothing', function () {
    fresh_db();
    assert_eq(null, AuthService::startRecovery('customer', 'someone@else.test'));
    assert_eq(null, AuthService::startRecovery('nobody', 'relos@banksim.local'));
    assert_eq(0, (int)Db::value("SELECT COUNT(*) FROM otp_verifications WHERE purpose = 'password_reset'"));
    assert_true(AuthService::startRecovery('customer', ' RELOS@banksim.local ') !== null);
});
test('OTP codes go to the simulated SMS outbox', function () {
    fresh_db();
    $file = Config::get('sms_outbox');
    @unlink($file);
    $code = Otp::issue(4, 'pin_reset');
    $last = json_decode(trim((string)file_get_contents($file)), true);
    assert_eq(['customer', 'pin_reset', $code], [$last['user'], $last['purpose'], $last['code']]);
});
test('OTP requests are capped per user and purpose', function () {
    fresh_db();
    for ($i = 0; $i < 5; $i++) { Otp::throttle(4, 'pin_reset'); Otp::issue(4, 'pin_reset'); }
    expect_domain(fn() => Otp::throttle(4, 'pin_reset'), 'Too many codes');
    Otp::throttle(4, 'login'); // other purposes have their own allowance
    Clock::set(Clock::now()->modify('+901 seconds'));
    Otp::throttle(4, 'pin_reset');
});
test('wrong recovery codes count toward lockout, and a locked account cannot reset', function () {
    fresh_db();
    [$uid, $code] = AuthService::startRecovery('customer', 'relos@banksim.local');
    $wrong = $code === '000000' ? '111111' : '000000';
    for ($i = 0; $i < 5; $i++) {
        try { AuthService::completeRecovery($uid, $wrong, 'NewPass123', 'NewPass123'); } catch (DomainError) {}
    }
    assert_true(Db::value('SELECT locked_until FROM users WHERE id = ?', [$uid]) !== null);
    expect_domain(fn() => AuthService::completeRecovery($uid, $code, 'NewPass123', 'NewPass123'), 'paused');
});
