<?php
require_once dirname(__DIR__) . '/acceptance_lib.php';

test('AT04 a completed transaction generates an audit record', function () {
    [, , $no] = new_customer('a04');
    $ref = staff_deposit($no, '250.00');
    $m = new Http(); $m->login('manager');
    $m->get('audit.php?action=txn.completed');
    see($ref, $m);
});
