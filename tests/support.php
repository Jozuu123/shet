<?php
// Shared helpers for unit/integration tests (not itself a test file).
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/tools/SchemaLoader.php';

/** Fresh banking_sim_test DB with schema + seed; app code pointed at it. */
function fresh_db(): PDO
{
    $dsn = getenv('BANKSIM_TEST_DSN');
    $pdo = Db::connect($dsn, getenv('BANKSIM_TEST_USER') ?: 'root', getenv('BANKSIM_TEST_PASS') ?: '');
    if (!preg_match('/dbname=([A-Za-z0-9_]*test[A-Za-z0-9_]*)/', $dsn)) throw new RuntimeException('refusing to reset a non-test database');
    SchemaLoader::load($pdo, dirname(__DIR__));
    Db::setPdo($pdo);
    Settings::clear();
    Rbac::clearCache();
    Clock::set(null);
    Auth::reset();
    TransactionService::$faultInjector = null;
    preg_match('/dbname=([A-Za-z0-9_]+)/', $dsn, $m);
    Config::set('db.name', $m[1]);
    Config::set('backup_dir', sys_get_temp_dir() . '/banksim_test_backups');
    Config::set('sms_outbox', sys_get_temp_dir() . '/banksim_test_sms/outbox.log'); // keep test codes out of the real outbox
    Config::set('otp_onscreen', false);
    return $pdo;
}

function user(string $username): array
{
    $u = Db::one('SELECT u.id, u.username, u.full_name, u.email, u.status, r.name AS role, r.label AS role_label FROM users u JOIN roles r ON r.id = u.role_id WHERE u.username = ?', [$username]);
    $u['id'] = (int)$u['id'];
    return $u;
}

function balance(int $accountId): string { return (string)Db::value('SELECT balance FROM bank_accounts WHERE id = ?', [$accountId]); }

function audit_count(string $action, ?string $entityId = null): int
{
    return $entityId === null
        ? (int)Db::value('SELECT COUNT(*) FROM audit_logs WHERE action = ?', [$action])
        : (int)Db::value('SELECT COUNT(*) FROM audit_logs WHERE action = ? AND entity_id = ?', [$action, $entityId]);
}

/** Funds an account through a real, recorded employee deposit. */
function fund(int $accountId, string $amount): void
{
    $t = TransactionService::deposit(user('employee'), $accountId, $amount);
    if ($t['status'] === 'Pending') $t = ApprovalService::approve((int)$t['id'], user('manager'), 'test funding');
    if ($t['status'] !== 'Completed') throw new RuntimeException('funding deposit not completed: ' . $t['status']);
}

function expect_domain(callable $fn, string $contains = ''): string
{
    try { $fn(); } catch (DomainError $e) {
        if ($contains !== '' && stripos($e->getMessage(), $contains) === false) throw new AssertionError("DomainError message '{$e->getMessage()}' lacks '$contains'");
        return $e->getMessage();
    }
    throw new AssertionError('expected DomainError');
}
