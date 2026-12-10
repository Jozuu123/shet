<?php
require_once dirname(__DIR__) . '/support.php';

function fcfg(): array
{
    return ['block_amount' => '300000.00', 'velocity_flag' => 3, 'velocity_block' => 6, 'drain_percent' => '90',
            'review_min' => '10000.00', 'failed_login_count' => 3];
}
function fctx(array $o = []): array
{
    return $o + ['type' => 'withdrawal', 'amount' => '100.00', 'from_status' => 'Active', 'from_balance' => '50000.00',
                 'velocity' => 0, 'failed_logins' => 0, 'new_device' => false];
}

test('normal transaction allowed', function () {
    assert_eq('allow', FraudService::evaluate(fctx(), fcfg())['action']);
});
test('AT6 huge amount is blocked', function () {
    $r = FraudService::evaluate(fctx(['type' => 'deposit', 'amount' => '300000.00', 'to_status' => 'Active']), fcfg());
    assert_eq('block', $r['action']);
    assert_eq('AMOUNT_BLOCK', $r['hits'][0]['code']);
});
test('AT6 locked/inactive account blocked', function () {
    assert_eq('block', FraudService::evaluate(fctx(['from_status' => 'Locked']), fcfg())['action']);
    assert_eq('block', FraudService::evaluate(fctx(['type' => 'deposit', 'to_status' => 'Inactive']), fcfg())['action']);
});
test('AT6 rapid transactions: flag then block', function () {
    assert_eq('flag', FraudService::evaluate(fctx(['velocity' => 3]), fcfg())['action']);
    assert_eq('block', FraudService::evaluate(fctx(['velocity' => 6]), fcfg())['action']);
});
test('AT6 draining withdrawal is flagged, small one is not', function () {
    assert_eq('flag', FraudService::evaluate(fctx(['amount' => '45000.00']), fcfg())['action']);
    assert_eq('allow', FraudService::evaluate(fctx(['amount' => '9000.00', 'from_balance' => '9000.00']), fcfg())['action']);
});
test('failed logins and new device flag large debits only', function () {
    assert_eq('flag', FraudService::evaluate(fctx(['amount' => '20000.00', 'failed_logins' => 3]), fcfg())['action']);
    assert_eq('flag', FraudService::evaluate(fctx(['amount' => '20000.00', 'new_device' => true]), fcfg())['action']);
    assert_eq('allow', FraudService::evaluate(fctx(['amount' => '500.00', 'new_device' => true]), fcfg())['action']);
});
test('every hit has a reason', function () {
    $r = FraudService::evaluate(fctx(['amount' => '300000.00', 'from_status' => 'Locked', 'velocity' => 7]), fcfg());
    foreach ($r['hits'] as $h) assert_true($h['reason'] !== '');
    assert_true(count($r['hits']) >= 3);
});
