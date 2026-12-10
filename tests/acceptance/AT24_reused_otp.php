<?php
require_once dirname(__DIR__) . '/acceptance_lib.php';

test('AT24 reusing an OTP is rejected', function () {
    [$c] = new_customer('a24');
    $c->post('pin.php', ['action' => 'recover'], 'pin.php');
    $code = $c->simOtp();
    $c->post('pin.php', ['action' => 'reset', 'code' => $code, 'pin' => '4321', 'pin_confirm' => '4321']);
    see('Transaction PIN reset', $c);
    $c->post('pin.php', ['action' => 'reset', 'code' => $code, 'pin' => '5555', 'pin_confirm' => '5555']);
    see('already been used', $c);
});
