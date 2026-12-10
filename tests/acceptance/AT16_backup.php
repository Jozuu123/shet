<?php
require_once dirname(__DIR__) . '/acceptance_lib.php';

test('AT16 administrator backup generates a verified file', function () {
    $adm = new Http(); $adm->login('admin');
    $adm->post('backup.php', ['action' => 'create'], 'backup.php');
    see('created and verified', $adm);
    preg_match('/Backup (banking_sim_\w+\.sql) created/', $adm->last, $m);
    $path = dirname(__DIR__, 2) . '/storage/backups/' . $m[1];
    assert_true(is_file($path), 'file missing');
    assert_true(filesize($path) > 1024);
    $adm->get(dirname(Http::base()) . '/storage/backups/' . $m[1]);
    assert_eq(403, $adm->code, 'backup must not be downloadable over HTTP');
});
