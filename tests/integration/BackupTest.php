<?php
require_once dirname(__DIR__) . '/support.php';

test('AT16 admin backup generates a verified file', function () {
    fresh_db();
    $b = BackupService::create(user('admin'));
    assert_eq('Verified', $b['status']);
    $path = BackupService::dir() . '/' . $b['filename'];
    assert_true(is_file($path));
    assert_eq(null, BackupService::verifyFile($path));
    assert_eq(hash_file('sha256', $path), $b['sha256']);
    assert_eq(1, audit_count('backup.create'));
});
test('restore brings back data from the backup', function () {
    fresh_db();
    $b = BackupService::create(user('admin'));
    fund(1, '777');
    assert_eq('777.00', balance(1));
    BackupService::restore((int)$b['id'], user('admin'));
    assert_eq('0.00', balance(1));
    assert_eq(1, (int)Db::value('SELECT COUNT(*) FROM database_backups WHERE id = ?', [$b['id']]));
    assert_eq(1, audit_count('backup.restore'));
});
test('tampered backup file is refused', function () {
    fresh_db();
    $b = BackupService::create(user('admin'));
    file_put_contents(BackupService::dir() . '/' . $b['filename'], "\n-- tamper", FILE_APPEND);
    expect_domain(fn() => BackupService::restore((int)$b['id'], user('admin')), 'checksum');
});
test('verifyFile rejects a truncated dump', function () {
    $p = sys_get_temp_dir() . '/banksim_bad.sql';
    file_put_contents($p, str_repeat("-- MariaDB dump\n", 200));
    assert_true(BackupService::verifyFile($p) !== null);
    @unlink($p);
});
