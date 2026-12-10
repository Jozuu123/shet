<?php
/**
 * Application configuration. Defaults are XAMPP defaults only.
 * Machine-specific values (the generated app DB password) live in
 * app/config/local.php, which tools/setup.php writes and which must not be committed.
 */
declare(strict_types=1);

$config = [
    'app_name'  => 'Banking System Simulation',
    'db' => [
        'dsn'  => getenv('BANKSIM_DSN')  ?: 'mysql:host=127.0.0.1;dbname=banking_sim;charset=utf8mb4',
        'user' => getenv('BANKSIM_USER') ?: 'banksim_app',
        'pass' => getenv('BANKSIM_PASS') ?: '',
        'name' => 'banking_sim',
    ],
    // Maintenance credentials for backup/restore only (mysqldump / mysql CLI). XAMPP default root.
    'maint' => [
        'host' => '127.0.0.1',
        'user' => 'root',
        'pass' => '',
        'mysqldump' => 'C:/xampp/mysql/bin/mysqldump.exe',
        'mysql'     => 'C:/xampp/mysql/bin/mysql.exe',
    ],
    'backup_dir' => dirname(__DIR__, 2) . '/storage/backups',
    'log_dir'    => dirname(__DIR__, 2) . '/storage/logs',
    'base_path'  => '/banking-sim/public',
    'debug'      => false,
    // Simulated OTP delivery. Every code is written to the server-side SMS outbox (read it with
    // `php tools/outbox.php <username>`). Set to true in app/config/local.php only for a classroom
    // demo: codes then also appear on the page, so anyone at the screen can complete 2FA or recovery.
    'otp_onscreen' => false,
    'sms_outbox'   => dirname(__DIR__, 2) . '/storage/sim_sms/outbox.log',
];

$local = __DIR__ . '/local.php';
if (is_file($local)) {
    $config = array_replace_recursive($config, require $local);
}
return $config;
