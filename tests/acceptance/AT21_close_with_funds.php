<?php
require_once dirname(__DIR__) . '/acceptance_lib.php';

test('AT21 closing an account with remaining funds is prevented', function () {
    [$c, , $no, $id] = new_customer('a21');
    staff_deposit($no, '10.00');
    $c->post('account.php?id=' . $id, ['action' => 'close'], 'account.php?id=' . $id);
    see('Closure not possible', $c);
    see('still has a balance', $c);
    see('Active', $c);
});
