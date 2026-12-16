<?php
require_once dirname(__DIR__) . '/acceptance_lib.php';

test('AT11 a manager approval is recorded in the audit log', function () {
    [$c, , $no, $id] = new_customer('a11');
    staff_deposit($no, '120000.00');
    customer_txn($c, 'withdrawal', ['account' => $id, 'amount' => '60000.00', 'pin' => '1234']);
    $txnId = (int)preg_replace('/\D/', '', (string)parse_url($c->url, PHP_URL_QUERY));
    preg_match('/(TXN\w{17})/', $c->last, $m);
    $mgr = new Http(); $mgr->login('manager');
    $mgr->post('approvals.php', ['id' => $txnId, 'decision' => 'approve', 'remarks' => 'AT11 verified'], 'approvals.php');
    see('Completed', $mgr);
    $mgr->get('audit.php?action=txn.approved');
    see("approved {$m[1]} at", $mgr);
    see('Camille Mendoza', $mgr);
    assert_eq('60000.00', balance_of($c, $id));
});
