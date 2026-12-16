<?php
require_once dirname(__DIR__) . '/acceptance_lib.php';

test('AT30 online registration needs employee approval; the approver is assigned', function () {
    $user = 'at30' . bin2hex(random_bytes(3));
    $c = new Http();
    $c->post('register.php', ['full_name' => 'AT30 Applicant', 'email' => "$user@test.local", 'username' => $user, 'password' => 'Passw0rd1',
        'password_confirm' => 'Passw0rd1', 'phone' => '0917-000-3030', 'address' => '', 'birth_date' => '', 'account_type' => '1'], 'register.php');
    see('Registration received', $c);

    // Sign-in is refused until an employee approves.
    $c->post('login.php', ['username' => $user, 'password' => 'Passw0rd1'], 'login.php');
    assert_true(!str_contains($c->url, 'otp.php'), 'pending registration must not reach OTP');
    see('waiting for approval', $c);

    // The employee finds it in Registrations and approves it.
    $e = new Http(); $e->login('employee');
    $e->get('registrations.php');
    assert_eq(200, $e->code);
    if (!preg_match('/' . preg_quote($user, '/') . '.*?name="id" value="(\d+)"/s', $e->last, $m)) throw new AssertionError('registration not listed');
    $e->post('registrations.php', ['id' => $m[1], 'decision' => 'approve'], 'registrations.php');
    see('Registration approved', $e);
    $e->get('customer.php?id=' . $m[1]);
    assert_eq(200, $e->code);
    see('Assigned to', $e);
    see('James Paculba', $e);

    // Now the customer can sign in; a manager cannot open the Registrations page.
    $c->login($user, 'Passw0rd1');
    $mgr = new Http(); $mgr->login('manager');
    $mgr->get('registrations.php');
    assert_eq(403, $mgr->code);
});
