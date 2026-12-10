<?php
declare(strict_types=1);

/**
 * Local database backup/restore via XAMPP's mysqldump/mysql (spec §12-E).
 * A backup is "Verified" only after the file is checked for completeness and checksummed.
 * Commands are launched with proc_open argument arrays (no shell interpolation).
 */
final class BackupService
{
    private static function guard(array $admin): void
    {
        if (!Rbac::roleCan($admin['role'], 'backup.manage')) throw new AccessDenied('backup.manage');
    }

    public static function dir(): string
    {
        $d = Config::get('backup_dir');
        if (!is_dir($d) && !mkdir($d, 0700, true)) throw new RuntimeException('backup dir missing');
        return $d;
    }

    private static function run(array $cmd, ?string $stdinFile = null, ?string $stdoutFile = null): array
    {
        $spec = [0 => $stdinFile ? ['file', $stdinFile, 'r'] : ['pipe', 'r'],
                 1 => $stdoutFile ? ['file', $stdoutFile, 'w'] : ['pipe', 'w'],
                 2 => ['pipe', 'w']];
        $p = proc_open($cmd, $spec, $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($p)) throw new RuntimeException('could not start ' . $cmd[0]);
        if (!$stdinFile) fclose($pipes[0]);
        if (!$stdoutFile) { stream_get_contents($pipes[1]); fclose($pipes[1]); }
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        return [proc_close($p), $err];
    }

    private static function creds(): array
    {
        $m = Config::get('maint');
        $args = ['--host=' . $m['host'], '--user=' . $m['user']];
        if ($m['pass'] !== '') $args[] = '--password=' . $m['pass'];
        return $args;
    }

    /** Pure verification of a dump file. Returns null when valid, else the problem. */
    public static function verifyFile(string $path): ?string
    {
        if (!is_file($path)) return 'Backup file was not created.';
        if (filesize($path) < 1024) return 'Backup file is too small.';
        $head = (string)file_get_contents($path, false, null, 0, 4096);
        $fh = fopen($path, 'rb');
        fseek($fh, -512, SEEK_END);
        $tail = (string)fread($fh, 512);
        fclose($fh);
        if (!str_contains($head, 'MariaDB dump') && !str_contains($head, 'MySQL dump')) return 'File does not look like a database dump.';
        if (!str_contains($tail, 'Dump completed')) return 'Dump did not complete.';
        $body = (string)file_get_contents($path);
        foreach (['users', 'bank_accounts', 'transactions', 'audit_logs'] as $t) {
            if (!str_contains($body, "CREATE TABLE `$t`")) return "Table $t missing from dump.";
        }
        return null;
    }

    /** #16: creates a backup file and records it only after verification. */
    public static function create(array $admin): array
    {
        self::guard($admin);
        $db = Config::get('db.name');
        $name = $db . '_' . Clock::now()->format('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.sql';
        $path = self::dir() . '/' . $name;
        $cmd = array_merge([Config::get('maint.mysqldump')], self::creds(),
            ['--single-transaction', '--routines', '--triggers', '--add-drop-table', '--default-character-set=utf8mb4', $db]);
        [$code, $err] = self::run($cmd, null, $path);
        $problem = $code !== 0 ? 'mysqldump exited with code ' . $code : self::verifyFile($path);
        if ($problem) ErrorHandler::log("backup failed: $problem $err");
        $size = is_file($path) ? filesize($path) : 0;
        $sha = (!$problem && is_file($path)) ? hash_file('sha256', $path) : null;
        $status = $problem ? 'Failed' : 'Verified';
        $id = Db::insert('INSERT INTO database_backups (filename, file_size, sha256, status, note, created_by, created_at) VALUES (?,?,?,?,?,?,?)',
            [$name, $size, $sha, $status, $problem, $admin['id'], Clock::sql()]);
        if ($problem && is_file($path)) @unlink($path);
        Audit::log('backup.create', 'database_backup', $id, "Backup $name: $status" . ($problem ? " ($problem)" : " ($size bytes, sha256 $sha)"), $admin['id']);
        if ($problem) {
            Notify::roles(['admin'], 'security', 'Backup failed', "Backup $name failed verification: $problem");
            throw new DomainError("Backup failed: $problem");
        }
        return Db::one('SELECT * FROM database_backups WHERE id = ?', [$id]);
    }

    public static function list(): array
    {
        $rows = Db::all('SELECT b.*, u.username FROM database_backups b LEFT JOIN users u ON u.id = b.created_by ORDER BY b.id DESC');
        foreach ($rows as &$r) $r['file_present'] = is_file(self::dir() . '/' . $r['filename']);
        return $rows;
    }

    /** Restores a verified backup after re-checking its checksum. */
    public static function restore(int $backupId, array $admin): void
    {
        self::guard($admin);
        $b = Db::one("SELECT * FROM database_backups WHERE id = ? AND status = 'Verified'", [$backupId]);
        if (!$b) throw new DomainError('Only verified backups can be restored.');
        if (!preg_match('/^[A-Za-z0-9_]+\.sql$/', $b['filename'])) throw new DomainError('Invalid backup file name.');
        $path = self::dir() . '/' . $b['filename'];
        if (!is_file($path) || hash_file('sha256', $path) !== $b['sha256']) throw new DomainError('Backup file is missing or its checksum does not match; refusing to restore.');
        $catalogue = Db::all('SELECT * FROM database_backups');
        $cmd = array_merge([Config::get('maint.mysql')], self::creds(), ['--default-character-set=utf8mb4', Config::get('db.name')]);
        [$code, $err] = self::run($cmd, $path);
        if ($code !== 0) {
            ErrorHandler::log("restore failed: $err");
            throw new DomainError('Restore failed; see server log.');
        }
        // Keep the backup catalogue: it describes files on disk, not restored business data.
        foreach ($catalogue as $h) {
            Db::run('INSERT IGNORE INTO database_backups (id, filename, file_size, sha256, status, note, created_by, created_at) VALUES (?,?,?,?,?,?,?,?)',
                [$h['id'], $h['filename'], $h['file_size'], $h['sha256'], $h['status'], $h['note'], $h['created_by'], $h['created_at']]);
        }
        Settings::clear();
        Rbac::clearCache();
        Audit::log('backup.restore', 'database_backup', $backupId, "Database restored from {$b['filename']}", $admin['id']);
        Notify::roles(['admin'], 'security', 'Database restored', "The database was restored from {$b['filename']} by {$admin['username']}.");
    }
}
