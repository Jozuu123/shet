<?php
require_once dirname(__DIR__) . '/support.php';

test('AT1 customer cannot access another customer\'s account', function () {
    fresh_db();
    assert_throws(fn() => AccountService::authorize(2, user('customer')), AccessDenied::class);
    assert_eq('1000000016', AccountService::authorize(1, user('customer'))['account_number']);
    assert_true(audit_count('access.denied') >= 1);
});
test('AT1 customer cannot transact on another customer\'s account', function () {
    fresh_db();
    fund(2, '1000.00');
    assert_throws(fn() => TransactionService::withdraw(user('customer'), 2, '10', '1234'), AccessDenied::class);
    assert_throws(fn() => TransactionService::authorizeView((int)Db::value('SELECT id FROM transactions LIMIT 1'), user('customer')), AccessDenied::class);
    assert_eq('1000.00', balance(2));
});
test('AT8 + AT19 customer opens multiple accounts: unique numbers, zero balance', function () {
    fresh_db();
    $nums = ['1000000016'];
    for ($i = 0; $i < 5; $i++) {
        $a = AccountService::open(1, ($i % 2) + 1, 4);
        assert_eq('0.00', $a['balance']);
        assert_true(AccountService::isValidNumber($a['account_number']));
        $nums[] = $a['account_number'];
    }
    assert_eq(count($nums), count(array_unique($nums)));
    assert_eq(6, count(AccountService::forCustomerUser(4)));
});
test('employee creates a customer with a first account', function () {
    fresh_db();
    $r = CustomerService::create(['username' => 'newcust', 'email' => 'n@x.io', 'full_name' => 'New Cust', 'password' => 'Passw0rd1'], 3, 2);
    assert_eq('0.00', $r['account']['balance']);
    assert_eq('3', (string)Db::value('SELECT assigned_employee_id FROM customers WHERE id = ?', [$r['customer_id']]));
    assert_eq(1, audit_count('customer.create'));
});
test('AT18 employee account maintenance is recorded with the employee', function () {
    fresh_db();
    AccountService::setStatus(1, 'Locked', 'Customer reported lost card', 3);
    $row = Db::one("SELECT * FROM audit_logs WHERE action = 'account.status' ORDER BY id DESC LIMIT 1");
    assert_eq('3', (string)$row['actor_user_id']);
    assert_eq('employee', $row['actor_role']);
    assert_eq('Locked', (string)Db::value('SELECT status FROM bank_accounts WHERE id = 1'));
    assert_eq('3', (string)Db::value('SELECT updated_by FROM bank_accounts WHERE id = 1'));
    CustomerService::update(1, ['full_name' => 'Joshua R. Relos', 'email' => 'relos@banksim.local', 'phone' => '0917-555-0101', 'address' => 'QC'], user('employee'));
    assert_true(str_contains((string)Db::value("SELECT description FROM audit_logs WHERE action = 'customer.update'"), '#3'));
});
test('customers cannot update customer profiles', function () {
    fresh_db();
    assert_throws(fn() => CustomerService::update(1, ['full_name' => 'Hacker', 'email' => 'relos@banksim.local'], user('customer')), AccessDenied::class);
});
test('AT21 closure with remaining funds is prevented with explanation', function () {
    fresh_db();
    fund(1, '50.00');
    $r = AccountService::requestClosure(1, user('customer'));
    assert_true(!$r['closed']);
    assert_true(str_contains($r['explanation'], 'balance'));
    assert_eq('Active', (string)Db::value('SELECT status FROM bank_accounts WHERE id = 1'));
    assert_eq('Rejected', (string)Db::value('SELECT status FROM account_closure_requests ORDER BY id DESC LIMIT 1'));
});
test('AT22 closure at zero with nothing pending auto-closes and keeps history', function () {
    fresh_db();
    fund(1, '50.00');
    TransactionService::withdraw(user('customer'), 1, '50.00', '1234');
    assert_eq('0.00', balance(1));
    $r = AccountService::requestClosure(1, user('customer'));
    assert_true($r['closed']);
    assert_eq('Closed', (string)Db::value('SELECT status FROM bank_accounts WHERE id = 1'));
    assert_eq(2, (int)Db::value('SELECT COUNT(*) FROM transactions WHERE from_account_id = 1 OR to_account_id = 1'));
    expect_domain(fn() => TransactionService::deposit(user('employee'), 1, '5'), 'closed');
});
test('closure blocked while a transaction is pending', function () {
    fresh_db();
    TransactionService::deposit(user('employee'), 1, '60000.00'); // pending approval
    $r = AccountService::requestClosure(1, user('customer'));
    assert_true(!$r['closed']);
    assert_true(str_contains($r['explanation'], 'pending'));
});
test('AT15 admin creates employee; it receives the role permissions', function () {
    fresh_db();
    $id = UserService::createStaff(['role' => 'employee', 'username' => 'emp2', 'email' => 'e2@x.io', 'full_name' => 'Emp Two', 'password' => 'Passw0rd1'], user('admin'));
    $u = user('emp2');
    assert_eq('employee', $u['role']);
    assert_true(Rbac::roleCan('employee', 'customers.create'));
    assert_true(!Rbac::roleCan('employee', 'users.manage'));
    assert_true(str_contains((string)Db::value("SELECT description FROM audit_logs WHERE action = 'user.create' AND entity_id = ?", [$id]), 'customers.create'));
});
test('AT2 employee cannot use admin services; restricted grants refused', function () {
    fresh_db();
    assert_true(!Rbac::roleCan('employee', 'users.manage'));
    assert_throws(fn() => UserService::createStaff(['role' => 'admin'], user('employee')), AccessDenied::class);
    assert_throws(fn() => SettingsService::update(['lockout_minutes' => '1'], user('employee')), AccessDenied::class);
    assert_throws(fn() => BackupService::create(user('employee')), AccessDenied::class);
    expect_domain(fn() => UserService::setPermission('employee', 'users.manage', true, user('admin')), 'cannot be granted');
    expect_domain(fn() => UserService::setPermission('employee', 'txn.approve', true, user('admin')), 'cannot be granted');
});
test('tampered role_permissions row still cannot give employee admin power', function () {
    fresh_db();
    Db::run("INSERT INTO role_permissions (role_id, permission) VALUES (3, 'users.manage')");
    Rbac::clearCache();
    assert_true(!Rbac::roleCan('employee', 'users.manage'));
});
test('employees only reach customers assigned to them', function () {
    fresh_db();
    UserService::createStaff(['role' => 'employee', 'username' => 'emp2', 'email' => 'e2@x.io', 'full_name' => 'Emp Two', 'password' => 'Passw0rd1'], user('admin'));
    $emp2 = user('emp2');
    fund(1, '500.00');
    $txn = (int)Db::value('SELECT id FROM transactions ORDER BY id DESC LIMIT 1');
    // Seed customers belong to employee #3: emp2 is refused everywhere, and every refusal is audited.
    $before = audit_count('access.denied');
    assert_throws(fn() => AccountService::authorize(1, $emp2), AccessDenied::class);
    assert_throws(fn() => TransactionService::deposit($emp2, 1, '10.00'), AccessDenied::class);
    assert_throws(fn() => TransactionService::quote($emp2, 'deposit', 1, null, '10.00'), AccessDenied::class);
    assert_throws(fn() => TransactionService::authorizeView($txn, $emp2), AccessDenied::class);
    assert_throws(fn() => CustomerService::update(1, ['full_name' => 'X Y', 'email' => 'relos@banksim.local'], $emp2), AccessDenied::class);
    assert_eq($before + 5, audit_count('access.denied'));
    assert_eq('500.00', balance(1));
    assert_eq([], CustomerService::directory('', CustomerService::scopeFor($emp2)));
    assert_eq([], AccountService::idsForEmployee($emp2['id']));
    // The assigned employee keeps full access; managers stay bank-wide.
    assert_eq('1000000016', AccountService::authorize(1, user('employee'))['account_number']);
    assert_eq('1000000016', AccountService::authorize(1, user('manager'))['account_number']);
    assert_eq(null, CustomerService::scopeFor(user('manager')));
});
test('manager reassigns a customer; access moves with it', function () {
    fresh_db();
    UserService::createStaff(['role' => 'employee', 'username' => 'emp2', 'email' => 'e2@x.io', 'full_name' => 'Emp Two', 'password' => 'Passw0rd1'], user('admin'));
    $emp2 = user('emp2');
    assert_throws(fn() => CustomerService::assign(1, $emp2['id'], user('employee')), AccessDenied::class);
    expect_domain(fn() => CustomerService::assign(1, user('manager')['id'], user('manager')), 'active employee');
    CustomerService::assign(1, $emp2['id'], user('manager'));
    assert_eq(1, audit_count('customer.assign'));
    assert_eq('1000000016', AccountService::authorize(1, $emp2)['account_number']);
    assert_throws(fn() => AccountService::authorize(1, user('employee')), AccessDenied::class);
    expect_domain(fn() => CustomerService::assign(1, $emp2['id'], user('manager')), 'already assigned');
});
test('self-registration waits for an employee; the approver becomes the assigned employee', function () {
    fresh_db();
    UserService::createStaff(['role' => 'employee', 'username' => 'emp2', 'email' => 'e2@x.io', 'full_name' => 'Emp Two', 'password' => 'Passw0rd1'], user('admin'));
    $r = CustomerService::create(['username' => 'selfreg', 'email' => 's@x.io', 'full_name' => 'Self Reg', 'password' => 'Passw0rd1'], null, 1);
    $cid = $r['customer_id'];
    // Pending: no sign-in, account inactive, nobody assigned, invisible to every employee.
    assert_eq('pending', (string)Db::value('SELECT status FROM users WHERE id = ?', [$r['user_id']]));
    assert_eq('Inactive', $r['account']['status']);
    assert_eq(null, Db::value('SELECT assigned_employee_id FROM customers WHERE id = ?', [$cid]));
    expect_domain(fn() => AuthService::attemptPassword('selfreg', 'Passw0rd1'), 'waiting for approval');
    expect_domain(fn() => AuthService::attemptPassword('selfreg', 'wrong-pass'), 'invalid');
    assert_throws(fn() => AccountService::authorize((int)$r['account']['id'], user('emp2')), AccessDenied::class);
    assert_eq(1, CustomerService::pendingCount());
    assert_true((int)Db::value("SELECT COUNT(*) FROM notifications n JOIN users u ON u.id = n.user_id WHERE u.username IN ('employee','emp2') AND n.title = 'New registration to review'") === 2);
    // Only employees decide; a manager can neither approve nor reassign a pending registration.
    assert_throws(fn() => CustomerService::approveRegistration($cid, user('manager')), AccessDenied::class);
    expect_domain(fn() => CustomerService::assign($cid, user('emp2')['id'], user('manager')), 'waiting for an employee');
    // emp2 approves: sign-in and account become active, and the customer is assigned to emp2.
    CustomerService::approveRegistration($cid, user('emp2'));
    assert_eq('active', (string)Db::value('SELECT status FROM users WHERE id = ?', [$r['user_id']]));
    assert_eq('Active', (string)Db::value('SELECT status FROM bank_accounts WHERE customer_id = ?', [$cid]));
    assert_eq((string)user('emp2')['id'], (string)Db::value('SELECT assigned_employee_id FROM customers WHERE id = ?', [$cid]));
    assert_eq(1, audit_count('customer.approve'));
    assert_true(isset(AuthService::attemptPassword('selfreg', 'Passw0rd1')['user_id']));
    assert_throws(fn() => AccountService::authorize((int)$r['account']['id'], user('employee')), AccessDenied::class);
    // A second decision on the same registration is refused.
    expect_domain(fn() => CustomerService::approveRegistration($cid, user('employee')), 'already handled');
    assert_eq(0, CustomerService::pendingCount());
});
test('rejected registration cannot sign in; reason is required', function () {
    fresh_db();
    $r = CustomerService::create(['username' => 'selfrej', 'email' => 'r@x.io', 'full_name' => 'Self Rej', 'password' => 'Passw0rd1'], null, 1);
    expect_domain(fn() => CustomerService::rejectRegistration($r['customer_id'], '  ', user('employee')), 'reason');
    CustomerService::rejectRegistration($r['customer_id'], 'Could not verify identity', user('employee'));
    assert_eq('rejected', (string)Db::value('SELECT status FROM users WHERE id = ?', [$r['user_id']]));
    assert_eq(null, Db::value('SELECT assigned_employee_id FROM customers WHERE id = ?', [$r['customer_id']]));
    expect_domain(fn() => AuthService::attemptPassword('selfrej', 'Passw0rd1'), 'not approved');
    assert_eq(1, audit_count('customer.reject'));
});
