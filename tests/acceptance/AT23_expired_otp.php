<?php
require_once dirname(__DIR__) . '/acceptance_lib.php';

test('AT23 an expired OTP is rejected', function () {
    $adm = new Http(); $adm->login('admin');
    $adm->get('settings.php');
    preg_match('/name="otp_ttl_seconds" value="(\d+)"/', $adm->last, $orig);
    $adm->post('settings.php', ['action' => 'settings', 'otp_ttl_seconds' => '30']);
    try {
        [$c, $u] = new_customer('a23');
        $c->logout();
        $c->post('login.php', ['username' => $u, 'password' => 'Passw0rd1'], 'login.php');
        $code = $c->simOtp();
        sleep(32);
        $c->post('otp.php', ['code' => $code]);
        see('expired', $c);
        assert_true(!str_contains($c->url, 'dashboard.php'));
    } finally {
        $adm->post('settings.php', ['action' => 'settings', 'otp_ttl_seconds' => $orig[1] ?? '300'], 'settings.php');
    }
});
