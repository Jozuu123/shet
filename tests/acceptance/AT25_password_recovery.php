<?php
require_once dirname(__DIR__) . '/acceptance_lib.php';

test('AT25 password recovery requires OTP verification', function () {
    [$c, $u] = new_customer('a25');
    $c->logout();
    $c->post('forgot_password.php', ['step' => 'request', 'username' => $u, 'email' => "$u@test.local"], 'forgot_password.php');
    $code = $c->simOtp();
    $wrong = $code === '000000' ? '111111' : '000000';
    $c->post('forgot_password.php', ['step' => 'reset', 'code' => $wrong, 'password' => 'Recovered9', 'password_confirm' => 'Recovered9']);
    see('incorrect', $c);
    $c->post('forgot_password.php', ['step' => 'reset', 'code' => $code, 'password' => 'Recovered9', 'password_confirm' => 'Recovered9']);
    see('Password updated', $c);
    $c->login($u, 'Recovered9');
});
