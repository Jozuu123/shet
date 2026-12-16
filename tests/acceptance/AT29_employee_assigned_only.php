<?php
require_once dirname(__DIR__) . '/acceptance_lib.php';

test('AT29 employee cannot open another employee\'s customer', function () {
    // Customer created by the seed employee, so it is assigned to them.
    [, , $no, $acctId] = new_customer('a29');
    $own = new Http(); $own->login('employee');
    $own->get('customers.php?q=' . $no);
    if (!preg_match('/customer\.php\?id=(\d+)/', $own->last, $m)) throw new AssertionError('customer not listed for its own employee');
    $custId = (int)$m[1];

    // A second employee, created by the admin through the UI.
    $user = 'emp29' . bin2hex(random_bytes(3));
    $adm = new Http(); $adm->login('admin');
    $adm->post('users.php', ['action' => 'create', 'role' => 'employee', 'username' => $user, 'email' => "$user@test.local",
        'full_name' => 'AT29 Employee', 'password' => 'Passw0rd1'], 'users.php');
    $other = new Http(); $other->login($user, 'Passw0rd1');

    foreach (['customer.php?id=' . $custId, 'account.php?id=' . $acctId, 'statement.php?account=' . $acctId,
              'transactions.php?account=' . $acctId, 'transact.php?account=' . $no] as $p) {
        $other->get($p);
        assert_eq(403, $other->code, $p);
    }
    $other->get('customers.php?q=' . $no);
    assert_eq(200, $other->code);
    see('No customers found', $other); // the number is only echoed in the search box

    $own->get('customer.php?id=' . $custId);
    assert_eq(200, $own->code);
});
