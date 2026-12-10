<?php
require_once dirname(__DIR__) . '/acceptance_lib.php';

test('AT14 login from another device records IP and browser information', function () {
    [, $u] = new_customer('a14');
    $other = new Http('AT14-OtherDevice/2.0 (Phone)');
    $other->login($u, 'Passw0rd1');
    $mgr = new Http(); $mgr->login('manager');
    $mgr->get('audit.php?action=auth.login&actor=' . $u);
    see('AT14-OtherDevice/2.0 (Phone)', $mgr);
    see('Login from IP', $mgr);
    $other->get('notifications.php');
    see('New device login', $other);
});
