<?php
require_once dirname(__DIR__) . '/acceptance_lib.php';

test('AT28 one-time codes stay off the page and recovery does not reveal accounts', function () {
    $cfg = require dirname(__DIR__, 2) . '/app/config/config.php';
    if (!empty($cfg['otp_onscreen'])) { echo "    (skipped: otp_onscreen is on in this install)\n"; return; }

    [$c, $u] = new_customer('a28');
    $c->logout();
    $c->post('login.php', ['username' => $u, 'password' => 'Passw0rd1'], 'login.php');
    assert_true(str_contains($c->url, 'otp.php'));
    see('sent a 6-digit code to your registered phone', $c);
    dont_see('sim-otp', $c);
    assert_true(!str_contains($c->last, $c->simOtp()), 'login code must not appear in the page');

    // Unknown username and wrong email get the same reply as a real match, and no code reaches the page.
    $x = new Http();
    $x->post('forgot_password.php', ['step' => 'request', 'username' => 'no-such-user-' . bin2hex(random_bytes(3)), 'email' => 'x@test.local'], 'forgot_password.php');
    see('If those details match an active account', $x);
    dont_see('sim-otp', $x);
    $x->post('forgot_password.php', ['step' => 'reset', 'code' => '123456', 'password' => 'Recovered9', 'password_confirm' => 'Recovered9']);
    see('The verification code is incorrect', $x);

    $y = new Http();
    $y->post('forgot_password.php', ['step' => 'request', 'username' => $u, 'email' => 'wrong@test.local'], 'forgot_password.php');
    see('If those details match an active account', $y);
    dont_see('sim-otp', $y);
});
