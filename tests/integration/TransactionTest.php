<?php
require_once dirname(__DIR__) . '/support.php';

test('AT20 customer deposit raises balance and is recorded', function () {
    fresh_db();
    $t = TransactionService::deposit(user('customer'), 1, '1500.50', '1234');
    assert_eq('Completed', $t['status']);
    assert_eq('1500.50', balance(1));
    assert_true((bool)preg_match('/^TXN\d{8}[A-Z2-9]{9}$/', $t['reference_no']));
    assert_eq('1500.50', $t['to_balance_after']);
    assert_eq('customer', $t['channel']);
});
test('employee deposit identifies the employee in the audit trail', function () {
    fresh_db();
    $t = TransactionService::deposit(user('employee'), 1, '100');
    $row = Db::one("SELECT * FROM audit_logs WHERE action = 'txn.completed' AND entity_id = ?", [$t['id']]);
    assert_eq('3', (string)$row['actor_user_id']);
    assert_true(str_contains($row['description'], 'employee #3'));
});
test('AT4 every completed transaction has an audit record', function () {
    fresh_db();
    fund(1, '5000');
    TransactionService::withdraw(user('customer'), 1, '100', '1234');
    TransactionService::transfer(user('customer'), 1, '1000000024', '200', '1234');
    $completed = (int)Db::value("SELECT COUNT(*) FROM transactions WHERE status = 'Completed'");
    $audited = (int)Db::value("SELECT COUNT(DISTINCT t.id) FROM transactions t JOIN audit_logs a ON a.entity_type = 'transaction' AND a.entity_id = t.id AND a.action = 'txn.completed' WHERE t.status = 'Completed'");
    assert_eq(3, $completed);
    assert_eq($completed, $audited);
});
test('AT3 withdrawal above balance is rejected and balance unchanged', function () {
    fresh_db();
    fund(1, '100.00');
    expect_domain(fn() => TransactionService::withdraw(user('customer'), 1, '100.01', '1234'), 'Insufficient');
    assert_eq('100.00', balance(1));
    assert_eq(1, (int)Db::value('SELECT COUNT(*) FROM transactions'));
    assert_eq(1, audit_count('txn.denied'));
});
test('transfer with fee: sender pays amount + fee, recipient gets amount', function () {
    fresh_db();
    fund(1, '1000.00');
    $t = TransactionService::transfer(user('customer'), 1, '1000000024', '300.00', '1234');
    assert_eq('Completed', $t['status']);
    assert_eq('10.00', $t['fee']);
    assert_eq('690.00', balance(1));
    assert_eq('300.00', balance(2));
    expect_domain(fn() => TransactionService::transfer(user('customer'), 1, '1000000024', '690.00', '1234'), 'Insufficient');
});
test('AT9 transactions require the correct transaction PIN', function () {
    fresh_db();
    fund(1, '1000.00');
    expect_domain(fn() => TransactionService::withdraw(user('customer'), 1, '10', '9999'), 'Incorrect');
    assert_eq('1000.00', balance(1));
    TransactionService::withdraw(user('customer'), 1, '10', '1234');
    assert_true(audit_count('pin.verified') >= 1);
    // three wrong PINs lock it
    expect_domain(fn() => TransactionService::withdraw(user('customer'), 1, '10', '0000'));
    expect_domain(fn() => TransactionService::withdraw(user('customer'), 1, '10', '0000'));
    expect_domain(fn() => TransactionService::withdraw(user('customer'), 1, '10', '0000'), 'locked');
    expect_domain(fn() => TransactionService::withdraw(user('customer'), 1, '10', '1234'), 'locked');
});
test('PIN recovery via OTP', function () {
    fresh_db();
    $code = Otp::issue(4, 'pin_reset');
    PinService::resetWithOtp(4, $code, '5678');
    fund(1, '100');
    TransactionService::withdraw(user('customer'), 1, '10', '5678');
    assert_eq('90.00', balance(1));
});
test('AT13 exceeding the daily limit is rejected', function () {
    fresh_db();
    fund(1, '40000.00'); fund(1, '40000.00'); fund(1, '40000.00'); fund(1, '40000.00');
    Db::run("UPDATE transaction_limits SET per_txn_limit = 30000, daily_limit = 50000 WHERE account_type_id = 1 AND txn_type = 'withdrawal'");
    Db::run("UPDATE system_settings SET setting_value = '99' WHERE setting_key IN ('fraud_velocity_flag_count','fraud_velocity_block_count')");
    Settings::clear();
    TransactionService::withdraw(user('customer'), 1, '30000', '1234');
    expect_domain(fn() => TransactionService::withdraw(user('customer'), 1, '30000', '1234'), 'Daily withdrawal limit');
    expect_domain(fn() => TransactionService::withdraw(user('customer'), 1, '30000.01', '1234'), 'per-transaction');
    assert_eq('130000.00', balance(1));
    // next day the limit resets
    Clock::set(Clock::now()->modify('+1 day'));
    TransactionService::withdraw(user('customer'), 1, '30000', '1234');
});
test('AT7 failure mid-transfer rolls back both balances', function () {
    fresh_db();
    fund(1, '1000.00');
    $countBefore = (int)Db::value('SELECT COUNT(*) FROM transactions');
    TransactionService::$faultInjector = function () { throw new RuntimeException('simulated crash between debit and credit'); };
    assert_throws(fn() => TransactionService::transfer(user('customer'), 1, '1000000024', '250.00', '1234'), RuntimeException::class);
    TransactionService::$faultInjector = null;
    assert_eq('1000.00', balance(1));
    assert_eq('0.00', balance(2));
    assert_eq($countBefore, (int)Db::value('SELECT COUNT(*) FROM transactions'));
    assert_true(!Db::pdo()->inTransaction());
});
test('employees cannot withdraw or transfer; managers cannot deposit', function () {
    fresh_db();
    fund(1, '100');
    assert_throws(fn() => TransactionService::withdraw(user('employee'), 1, '10', null), AccessDenied::class);
    assert_throws(fn() => TransactionService::deposit(user('manager'), 1, '10'), AccessDenied::class);
});
test('AT12 cancelling a completed transaction is denied; pending can be cancelled', function () {
    fresh_db();
    $t = TransactionService::deposit(user('customer'), 1, '100', '1234');
    expect_domain(fn() => TransactionService::cancel((int)$t['id'], user('customer')), 'cannot be cancelled');
    assert_eq('Completed', TransactionService::find((int)$t['id'])['status']);
    assert_eq(1, audit_count('txn.cancel_denied'));
    $p = TransactionService::deposit(user('customer'), 1, '60000', '1234');
    assert_eq('Pending', $p['status']);
    TransactionService::cancel((int)$p['id'], user('customer'));
    assert_eq('Cancelled', TransactionService::find((int)$p['id'])['status']);
    assert_eq('100.00', balance(1));
});
test('rule 9: reversal adds a compensating record instead of editing', function () {
    fresh_db();
    fund(1, '1000');
    $t = TransactionService::transfer(user('customer'), 1, '1000000024', '100', '1234');
    $r = TransactionService::reverse((int)$t['id'], 'Customer dispute upheld', user('manager'));
    assert_eq('reversal', $r['txn_type']);
    assert_eq('Reversed', TransactionService::find((int)$t['id'])['status']);
    assert_eq('100.00', TransactionService::find((int)$t['id'])['amount']);
    assert_eq('1000.00', balance(1));
    assert_eq('0.00', balance(2));
    assert_eq(1, (int)Db::value('SELECT COUNT(*) FROM transaction_reversals'));
    assert_throws(fn() => TransactionService::reverse((int)$t['id'], 'x', user('employee')), AccessDenied::class);
});
test('statement opening/closing balances reconcile', function () {
    fresh_db();
    fund(1, '1000');
    TransactionService::withdraw(user('customer'), 1, '200', '1234');
    TransactionService::transfer(user('customer'), 1, '1000000024', '100', '1234');
    $s = ReportService::statement(1, Clock::today(), Clock::today(), 4);
    assert_eq('0.00', $s['opening']);
    assert_eq('690.00', $s['closing']);
    assert_eq(balance(1), $s['closing']);
    assert_eq('1000.00', $s['credits']);
    assert_eq('310.00', $s['debits']);
    assert_eq(1, (int)Db::value('SELECT COUNT(*) FROM account_statements'));
});
