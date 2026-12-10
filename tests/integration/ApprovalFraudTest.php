<?php
require_once dirname(__DIR__) . '/support.php';

test('AT10 large transaction waits for manager approval', function () {
    fresh_db();
    fund(1, '100000');
    $t = TransactionService::withdraw(user('customer'), 1, '50000', '1234');
    assert_eq('Pending', $t['status']);
    assert_eq('1', (string)$t['requires_approval']);
    assert_eq('100000.00', balance(1));
    assert_true((int)Db::value("SELECT COUNT(*) FROM notifications WHERE user_id = 2 AND category = 'approval'") >= 1);
});
test('AT11 manager approval is processed and recorded in the audit log', function () {
    fresh_db();
    fund(1, '100000');
    $t = TransactionService::withdraw(user('customer'), 1, '50000', '1234');
    $done = ApprovalService::approve((int)$t['id'], user('manager'), 'Verified by phone');
    assert_eq('Completed', $done['status']);
    assert_eq('50000.00', balance(1));
    $a = Db::one('SELECT * FROM transaction_approvals WHERE transaction_id = ?', [$t['id']]);
    assert_eq('2', (string)$a['manager_id']);
    assert_true($a['decided_at'] !== null);
    $log = Db::one("SELECT * FROM audit_logs WHERE action = 'txn.approved' AND entity_id = ?", [$t['id']]);
    assert_eq('2', (string)$log['actor_user_id']);
    assert_true(str_contains($log['description'], $a['decided_at']));
    assert_eq(1, (int)Db::value("SELECT COUNT(*) FROM notifications WHERE user_id = 4 AND title = 'Transaction approved' AND message LIKE ?", ['%' . $t['reference_no'] . '%']));
});
test('rule 7: employees cannot approve', function () {
    fresh_db();
    $t = TransactionService::deposit(user('employee'), 1, '60000');
    assert_throws(fn() => ApprovalService::approve((int)$t['id'], user('employee')), AccessDenied::class);
    assert_eq('Pending', TransactionService::find((int)$t['id'])['status']);
});
test('rule 7: nobody approves their own transaction', function () {
    fresh_db();
    // Simulate a pending transaction initiated by the manager.
    Db::run("INSERT INTO transactions (reference_no, txn_type, to_account_id, amount, status, requires_approval, initiated_by, channel, created_at)
             VALUES ('TXN20260101SELFAPPRV', 'deposit', 1, 60000, 'Pending', 1, 2, 'manager', NOW())");
    $id = (int)Db::value("SELECT id FROM transactions WHERE reference_no = 'TXN20260101SELFAPPRV'");
    expect_domain(fn() => ApprovalService::approve($id, user('manager')), 'own transaction');
    assert_eq('Pending', TransactionService::find($id)['status']);
});
test('manager rejection is recorded and customer notified', function () {
    fresh_db();
    $t = TransactionService::deposit(user('customer'), 1, '60000', '1234');
    ApprovalService::reject((int)$t['id'], user('manager'), 'Source of funds unclear');
    assert_eq('Rejected', TransactionService::find((int)$t['id'])['status']);
    assert_eq('0.00', balance(1));
    assert_eq(1, audit_count('txn.rejected'));
    assert_eq(1, (int)Db::value("SELECT COUNT(*) FROM notifications WHERE user_id = 4 AND title = 'Transaction rejected'"));
});
test('AT6 suspicious draining withdrawal is flagged for review (pending + alert)', function () {
    fresh_db();
    fund(1, '20000');
    $t = TransactionService::withdraw(user('customer'), 1, '19000', '1234');
    assert_eq('Pending', $t['status']);
    assert_eq('DRAIN_PATTERN', (string)Db::value('SELECT rule_code FROM fraud_alerts WHERE transaction_id = ?', [$t['id']]));
    assert_eq('flag', (string)Db::value('SELECT severity FROM fraud_alerts WHERE transaction_id = ?', [$t['id']]));
});
test('AT6 + AT17 high-risk transaction is blocked and notifications generated', function () {
    fresh_db();
    $t = TransactionService::deposit(user('customer'), 1, '300000', '1234');
    assert_eq('Blocked', $t['status']);
    assert_eq('0.00', balance(1));
    $alert = Db::one('SELECT * FROM fraud_alerts WHERE transaction_id = ?', [$t['id']]);
    assert_eq('block', $alert['severity']);
    assert_true($alert['reason'] !== '');
    assert_eq(1, (int)Db::value("SELECT COUNT(*) FROM notifications WHERE user_id = 4 AND title = 'Transaction blocked'"));
    assert_eq(1, (int)Db::value("SELECT COUNT(*) FROM notifications WHERE user_id = 2 AND category = 'fraud'"));
    assert_eq(1, (int)Db::value("SELECT COUNT(*) FROM notifications WHERE user_id = 1 AND category = 'fraud'"));
    assert_eq(1, audit_count('txn.blocked'));
});
test('rule 5: blocked transaction stays blocked when a manager approves', function () {
    fresh_db();
    $t = TransactionService::deposit(user('customer'), 1, '300000', '1234');
    expect_domain(fn() => ApprovalService::approve((int)$t['id'], user('manager')), 'blocked');
    expect_domain(fn() => ApprovalService::reject((int)$t['id'], user('manager'), 'x'), 'blocked');
    // even if someone forces requires_approval, it is still refused
    assert_eq('Blocked', TransactionService::find((int)$t['id'])['status']);
    assert_eq('0.00', balance(1));
    assert_eq(0, (int)Db::value('SELECT COUNT(*) FROM transaction_approvals'));
});
test('transaction on a locked account is blocked with reason', function () {
    fresh_db();
    fund(1, '500');
    AccountService::setStatus(1, 'Locked', 'Investigation', 3);
    $t = TransactionService::withdraw(user('customer'), 1, '10', '1234');
    assert_eq('Blocked', $t['status']);
    assert_true(str_contains($t['status_reason'], 'Locked'));
    assert_eq('500.00', balance(1));
});
test('rapid transactions get flagged then blocked', function () {
    fresh_db();
    fund(1, '1000');
    $statuses = [];
    for ($i = 0; $i < 8; $i++) $statuses[] = TransactionService::deposit(user('customer'), 1, '1', '1234')['status'];
    assert_eq('Completed', $statuses[0]);
    assert_true(in_array('Pending', $statuses, true), 'no flag');
    assert_eq('Blocked', end($statuses));
});
test('approval re-validates: insufficient funds at processing time -> Failed', function () {
    fresh_db();
    fund(1, '60000');
    $t = TransactionService::withdraw(user('customer'), 1, '50000', '1234'); // pending (large)
    Db::run('UPDATE bank_accounts SET balance = 100 WHERE id = 1');
    $r = ApprovalService::approve((int)$t['id'], user('manager'));
    assert_eq('Failed', $r['status']);
    assert_eq('100.00', balance(1));
});
test('fraud alert review by manager; rules not editable', function () {
    fresh_db();
    fund(1, '20000');
    $t = TransactionService::withdraw(user('customer'), 1, '19000', '1234');
    $aid = (int)Db::value('SELECT id FROM fraud_alerts WHERE transaction_id = ?', [$t['id']]);
    assert_throws(fn() => FraudService::review($aid, 'dismissed', 'ok', user('employee')), AccessDenied::class);
    FraudService::review($aid, 'dismissed', 'Customer confirmed', user('manager'));
    assert_eq('dismissed', (string)Db::value('SELECT review_status FROM fraud_alerts WHERE id = ?', [$aid]));
    assert_true(!method_exists('FraudService', 'updateRule'));
});
