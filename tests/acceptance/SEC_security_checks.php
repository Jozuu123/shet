<?php
require_once dirname(__DIR__) . '/acceptance_lib.php';

test('SEC missing CSRF token on a POST is refused with 403', function () {
    [$c, , , $id] = new_customer('s1');
    $c->post('transact.php', ['type' => 'deposit', 'account' => $id, 'amount' => '10', 'pin' => '1234'], 'transact.php', false);
    assert_eq(403, $c->code);
    $c->post('transact.php', ['type' => 'deposit', 'account' => $id, 'amount' => '10', 'pin' => '1234', '_csrf' => str_repeat('a', 64)], null, false);
    assert_eq(403, $c->code);
    assert_eq('0.00', balance_of($c, $id));
});
test('SEC XSS payload in a customer name is rendered escaped', function () {
    $e = new Http(); $e->login('employee');
    $u = 'atxss' . bin2hex(random_bytes(3));
    $e->post('customers.php', ['full_name' => '<script>alert(1)</script>', 'email' => "$u@test.local", 'username' => $u, 'password' => 'Passw0rd1', 'account_type' => '1'], 'customers.php');
    assert_true(!str_contains($e->last, '<script>alert(1)</script>'), 'raw script tag rendered');
    assert_true(str_contains($e->last, '&lt;script&gt;alert(1)&lt;/script&gt;'));
});
test('SEC SQL injection in search causes no error or leak', function () {
    $e = new Http(); $e->login('employee');
    $e->get('customers.php?q=' . urlencode("' OR 1=1 -- "));
    assert_eq(200, $e->code);
    dont_see('SQLSTATE', $e);
    see('No customers found', $e);
    $e->get('transactions.php?q=' . urlencode("x' UNION SELECT password_hash FROM users -- ") . '&min=' . urlencode('1 OR 1=1'));
    assert_eq(200, $e->code);
    dont_see('$2y$', $e);
    dont_see('SQLSTATE', $e);
});
test('SEC blocked transaction stays blocked when a manager tries to approve it', function () {
    [$c, , , $id] = new_customer('s4');
    customer_txn($c, 'deposit', ['account' => $id, 'amount' => '400000.00', 'pin' => '1234']);
    $txnId = (int)preg_replace('/\D/', '', (string)parse_url($c->url, PHP_URL_QUERY));
    $mgr = new Http(); $mgr->login('manager');
    $mgr->post('approvals.php', ['id' => $txnId, 'decision' => 'approve', 'remarks' => 'force'], 'approvals.php');
    see('blocked by a mandatory security rule', $mgr);
    $mgr->get('transaction.php?id=' . $txnId);
    see('Blocked', $mgr);
    assert_eq('0.00', balance_of($c, $id));
});
test('SEC unauthenticated access redirects to login; logout requires POST', function () {
    $h = new Http();
    $h->get('dashboard.php');
    assert_true(str_contains($h->url, 'login.php'));
    $h->login('customer');
    $h->get('logout.php');
    $h->get('dashboard.php');
    assert_true(str_contains($h->url, 'dashboard.php'), 'GET logout must not log out');
});
