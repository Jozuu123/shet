<?php
require_once dirname(__DIR__) . '/support.php';

test('schema has the 21 tables', function () {
    $pdo = fresh_db();
    $n = (int)Db::value('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()');
    assert_eq(21, $n);
});
test('seed role_permissions match Rbac::DEFAULT_MATRIX', function () {
    fresh_db();
    foreach (Rbac::DEFAULT_MATRIX as $role => $perms) {
        $db = array_column(Db::all('SELECT permission FROM role_permissions rp JOIN roles r ON r.id = rp.role_id WHERE r.name = ? ORDER BY permission', [$role]), 'permission');
        sort($perms);
        assert_eq($perms, $db, $role);
    }
});
test('rule 6: audit_logs rejects UPDATE and DELETE even for root', function () {
    fresh_db();
    Audit::log('test.event', null, null, 'x', 1);
    assert_throws(fn() => Db::run("UPDATE audit_logs SET description = 'tampered'"), PDOException::class);
    assert_throws(fn() => Db::run('DELETE FROM audit_logs'), PDOException::class);
    assert_eq(1, audit_count('test.event'));
});
test('CHECK: balance can never go negative at the DB level', function () {
    fresh_db();
    assert_throws(fn() => Db::run('UPDATE bank_accounts SET balance = -1 WHERE id = 1'), PDOException::class);
});
test('AT8 schema: duplicate account number refused by UNIQUE', function () {
    fresh_db();
    assert_throws(fn() => Db::run("INSERT INTO bank_accounts (account_number, customer_id, account_type_id) VALUES ('1000000016', 1, 1)"), PDOException::class);
});
test('AT19 schema: new account defaults to 0.00', function () {
    fresh_db();
    Db::run("INSERT INTO bank_accounts (account_number, customer_id, account_type_id) VALUES ('1000000032', 1, 2)");
    assert_eq('0.00', (string)Db::value("SELECT balance FROM bank_accounts WHERE account_number = '1000000032'"));
});
test('CHECK: transaction shape (deposit needs only a destination)', function () {
    fresh_db();
    assert_throws(fn() => Db::run("INSERT INTO transactions (reference_no, txn_type, from_account_id, to_account_id, amount, status, initiated_by, channel, created_at)
        VALUES ('TXNX', 'deposit', 1, 2, 10, 'Completed', 3, 'employee', NOW())"), PDOException::class);
});
