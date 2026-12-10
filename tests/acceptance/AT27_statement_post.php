<?php
require_once dirname(__DIR__) . '/acceptance_lib.php';

test('AT27 statement is viewed by GET and recorded only by a CSRF-checked POST', function () {
    [$c, , , $id] = new_customer('a27');

    $c->get("statement.php?account=$id");
    assert_eq(200, $c->code);
    see('Account statement', $c);
    see('method="post"', $c);
    see('name="_csrf"', $c);

    // Recording a statement goes through POST and lands back on the GET view of the chosen period.
    $c->post("statement.php?account=$id", ['from' => '2026-01-01', 'to' => '2026-01-31'], "statement.php?account=$id");
    assert_eq(200, $c->code);
    see('1 Jan 2026 to 31 Jan 2026', $c);
});
