<?php
require_once dirname(__DIR__) . '/acceptance_lib.php';

test('AT05 repeated incorrect passwords lock the login temporarily', function () {
    [$c, $u] = new_customer('a05');
    $c->logout();
    for ($i = 0; $i < 5; $i++) $c->post('login.php', ['username' => $u, 'password' => 'WrongPass9'], 'login.php');
    see('temporarily locked', $c);
    $c->post('login.php', ['username' => $u, 'password' => 'Passw0rd1'], 'login.php');
    see('temporarily locked', $c, 'correct password must not bypass the lock');
    assert_true(!str_contains($c->url, 'otp.php'));
});
