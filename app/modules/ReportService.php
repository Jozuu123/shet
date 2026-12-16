<?php
declare(strict_types=1);

/** Dashboards, history search, statements and management reports (Modules 8 & 10). */
final class ReportService
{
    public const TXN_STATUSES = ['Pending', 'Approved', 'Completed', 'Rejected', 'Cancelled', 'Blocked', 'Failed', 'Reversed'];

    public const RANGES = [7, 30, 90];
    public const TYPE_COLORS = ['deposit' => '#4F5BFF', 'withdrawal' => '#B2B5CA', 'transfer' => '#C08A78'];

    /** Validated chart range from a query value (7, 30 or 90 days). */
    public static function range($v, int $default = 30): int
    {
        $d = is_string($v) && ctype_digit($v) ? (int)$v : $default;
        return in_array($d, self::RANGES, true) ? $d : $default;
    }

    public static function customerSummary(int $userId, int $days = 30): array
    {
        $accounts = AccountService::forCustomerUser($userId);
        $total = '0.00';
        foreach ($accounts as $a) if ($a['status'] !== 'Closed') $total = Money::add($total, $a['balance']);
        $ids = array_map(fn($a) => (int)$a['id'], $accounts);
        $recent = $ids ? self::history(['account_ids' => $ids], 8) : [];
        $stats = ['deposit' => '0.00', 'withdrawal' => '0.00', 'transfer' => '0.00', 'count' => 0];
        $byDay = [];
        $since = self::since($days);
        if ($ids) {
            $in = implode(',', array_fill(0, count($ids), '?'));
            $rows = Db::all("SELECT txn_type, DATE(processed_at) d, SUM(amount) s, COUNT(*) c FROM transactions
                             WHERE status = 'Completed' AND (from_account_id IN ($in) OR to_account_id IN ($in)) AND processed_at >= ?
                             GROUP BY txn_type, DATE(processed_at)", array_merge($ids, $ids, [$since]));
            foreach ($rows as $r) {
                $stats['count'] += (int)$r['c'];
                if (isset($stats[$r['txn_type']])) $stats[$r['txn_type']] = Money::add($stats[$r['txn_type']], bcadd($r['s'], '0', 2));
                $byDay[$r['d']][$r['txn_type']] = bcadd($r['s'], '0', 2);
            }
        }
        $notes = Db::all("SELECT * FROM notifications WHERE user_id = ? AND category IN ('security','fraud','login') ORDER BY id DESC LIMIT 5", [$userId]);
        $pending = $ids ? (int)Db::value('SELECT COUNT(*) FROM transactions WHERE status = \'Pending\' AND (from_account_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') OR to_account_id IN (' . implode(',', array_fill(0, count($ids), '?')) . '))', array_merge($ids, $ids)) : 0;
        return ['accounts' => $accounts, 'total' => $total, 'recent' => $recent, 'stats' => $stats, 'pending' => $pending,
                'series' => self::fillSeries($byDay, $days), 'balance' => self::balanceSeries($accounts, $days), 'security' => $notes, 'days' => $days];
    }

    private static function since(int $days): string
    {
        return Clock::now()->modify('-' . ($days - 1) . ' days')->format('Y-m-d') . ' 00:00:00';
    }

    private static function dayLabel(string $ymd): string { return (new DateTimeImmutable($ymd))->format('j M'); }

    /**
     * End-of-day combined balance for each of the last $days days, derived backwards from the
     * current balances and the processed transactions (same method as statement opening balances).
     */
    public static function balanceSeries(array $accounts, int $days): array
    {
        $current = '0.00';
        $delta = [];
        $since = self::since($days);
        foreach ($accounts as $a) {
            $current = Money::add($current, $a['balance']);
            foreach (self::moved((int)$a['id'], $since) as $r) {
                [$cr, $dr] = self::effect($r, (int)$a['id']);
                $d = substr($r['processed_at'], 0, 10);
                $delta[$d] = Money::sub(Money::add($delta[$d] ?? '0.00', $cr), $dr);
            }
        }
        $labels = []; $values = [];
        $bal = $current;
        for ($i = 0; $i < $days; $i++) {
            $d = Clock::now()->modify("-$i days")->format('Y-m-d');
            array_unshift($labels, self::dayLabel($d));
            array_unshift($values, $bal);
            $bal = Money::sub($bal, $delta[$d] ?? '0.00');
        }
        return ['labels' => $labels, 'series' => [['name' => 'Balance', 'color' => '#7C86FF', 'values' => $values]], 'unit' => 'money'];
    }

    /** Contiguous daily series (chart-ready) of completed amounts by type for the last $days days. */
    private static function fillSeries(array $byDay, int $days): array
    {
        $labels = []; $vals = ['deposit' => [], 'withdrawal' => [], 'transfer' => []];
        for ($i = $days - 1; $i >= 0; $i--) {
            $d = Clock::now()->modify("-$i days")->format('Y-m-d');
            $labels[] = self::dayLabel($d);
            foreach ($vals as $t => $_) $vals[$t][] = $byDay[$d][$t] ?? '0.00';
        }
        $series = [];
        foreach ($vals as $t => $v) $series[] = ['name' => ucfirst($t) . 's', 'color' => self::TYPE_COLORS[$t], 'values' => $v];
        return ['labels' => $labels, 'series' => $series, 'unit' => 'money'];
    }

    /** Donut items of completed amounts by type from a [type => amount] map. */
    public static function typeDonut(array $amounts): array
    {
        $items = [];
        foreach (self::TYPE_COLORS as $t => $c) $items[] = ['name' => ucfirst($t) . 's', 'color' => $c, 'value' => $amounts[$t] ?? '0.00'];
        return ['items' => $items, 'unit' => 'money', 'centerLabel' => 'PHP total'];
    }

    /** Transaction search. Filters: account_ids, q, type, status, from, to, min, max, initiated_by. All bound. */
    public static function history(array $f, int $limit = 200): array
    {
        $sql = 'SELECT t.*, fa.account_number AS from_number, ta.account_number AS to_number, u.full_name AS initiated_by_name
                FROM transactions t LEFT JOIN bank_accounts fa ON fa.id = t.from_account_id
                LEFT JOIN bank_accounts ta ON ta.id = t.to_account_id JOIN users u ON u.id = t.initiated_by WHERE 1=1';
        $p = [];
        if (array_key_exists('account_ids', $f)) {
            if (!$f['account_ids']) return [];
            $in = implode(',', array_fill(0, count($f['account_ids']), '?'));
            $sql .= " AND (t.from_account_id IN ($in) OR t.to_account_id IN ($in))";
            $p = array_merge($p, $f['account_ids'], $f['account_ids']);
        }
        if (!empty($f['q'])) {
            $sql .= ' AND (t.reference_no LIKE ? OR t.description LIKE ? OR fa.account_number LIKE ? OR ta.account_number LIKE ?)';
            $l = '%' . $f['q'] . '%';
            array_push($p, $l, $l, $l, $l);
        }
        if (!empty($f['type']))   { $sql .= ' AND t.txn_type = ?'; $p[] = $f['type']; }
        if (!empty($f['status'])) { $sql .= ' AND t.status = ?'; $p[] = $f['status']; }
        if (!empty($f['from']))   { $sql .= ' AND t.created_at >= ?'; $p[] = $f['from'] . ' 00:00:00'; }
        if (!empty($f['to']))     { $sql .= ' AND t.created_at < ?'; $p[] = (new DateTimeImmutable($f['to']))->modify('+1 day')->format('Y-m-d') . ' 00:00:00'; }
        if (!empty($f['min']))    { $sql .= ' AND t.amount >= ?'; $p[] = $f['min']; }
        if (!empty($f['max']))    { $sql .= ' AND t.amount <= ?'; $p[] = $f['max']; }
        if (!empty($f['initiated_by'])) { $sql .= ' AND t.initiated_by = ?'; $p[] = $f['initiated_by']; }
        return Db::all($sql . ' ORDER BY t.created_at DESC, t.id DESC LIMIT ' . max(1, min(1000, $limit)), $p);
    }

    /** Validates/normalises the history filter form; invalid values are dropped. */
    public static function parseFilters(array $g): array
    {
        $s = fn(string $k) => is_string($g[$k] ?? null) ? trim($g[$k]) : '';
        $f = ['q' => mb_substr($s('q'), 0, 40)];
        $f['type'] = in_array($s('type'), ['deposit', 'withdrawal', 'transfer', 'reversal'], true) ? $s('type') : '';
        $f['status'] = in_array($s('status'), self::TXN_STATUSES, true) ? $s('status') : '';
        foreach (['from', 'to'] as $k) {
            try { $f[$k] = Validator::date($s($k), $k) ?? ''; } catch (DomainError $e) { $f[$k] = ''; }
        }
        foreach (['min', 'max'] as $k) $f[$k] = preg_match('/^\d{1,13}(\.\d{1,2})?$/', $s($k)) ? $s($k) : '';
        return $f;
    }

    /** [credit, debit] effect of one processed transaction on the given account. */
    public static function effect(array $t, int $accountId): array
    {
        $cr = '0.00'; $dr = '0.00';
        $isFrom = (int)$t['from_account_id'] === $accountId;
        $isTo = (int)$t['to_account_id'] === $accountId;
        switch ($t['txn_type']) {
            case 'deposit':
                if ($isTo) $cr = Money::sub($t['amount'], $t['fee']);
                break;
            case 'withdrawal':
                if ($isFrom) $dr = Money::add($t['amount'], $t['fee']);
                break;
            case 'transfer':
                if ($isFrom) $dr = Money::add($t['amount'], $t['fee']);
                if ($isTo) $cr = $t['amount'];
                break;
            case 'reversal':
                $orig = Db::one('SELECT o.* FROM transaction_reversals r JOIN transactions o ON o.id = r.original_transaction_id WHERE r.reversal_transaction_id = ?', [$t['id']]);
                if ($orig) { [$ocr, $odr] = self::effect($orig, $accountId); $cr = $odr; $dr = $ocr; }
                break;
        }
        return [$cr, $dr];
    }

    /** Completed-activity rows that moved money on the account, processed at/after $since. */
    private static function moved(int $accountId, string $since, ?string $until = null): array
    {
        // 'Reversed' originals did move money when they completed; their reversal row moves it back.
        $sql = "SELECT * FROM transactions WHERE (from_account_id = ? OR to_account_id = ?) AND status IN ('Completed','Reversed')
                AND processed_at IS NOT NULL AND processed_at >= ?";
        $p = [$accountId, $accountId, $since];
        if ($until) { $sql .= ' AND processed_at < ?'; $p[] = $until; }
        return Db::all($sql . ' ORDER BY processed_at, id', $p);
    }

    /**
     * Statement for a period. Opening balance = current balance minus the net effect of everything
     * processed since the period start, so it is exact without storing daily snapshots.
     */
    public static function statement(int $accountId, string $from, string $to, ?int $recordFor = null): array
    {
        if ($to < $from) throw new DomainError('The end date must be on or after the start date.');
        $a = AccountService::find($accountId);
        $start = $from . ' 00:00:00';
        $end = (new DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d') . ' 00:00:00';
        $netSince = '0.00';
        foreach (self::moved($accountId, $start) as $r) { [$cr, $dr] = self::effect($r, $accountId); $netSince = Money::sub(Money::add($netSince, $cr), $dr); }
        $opening = Money::sub($a['balance'], $netSince);
        $running = $opening; $credits = '0.00'; $debits = '0.00'; $lines = [];
        foreach (self::moved($accountId, $start, $end) as $r) {
            [$cr, $dr] = self::effect($r, $accountId);
            $credits = Money::add($credits, $cr);
            $debits = Money::add($debits, $dr);
            $running = Money::sub(Money::add($running, $cr), $dr);
            $lines[] = $r + ['credit' => $cr, 'debit' => $dr, 'running' => $running];
        }
        if ($recordFor !== null) {
            Db::run('INSERT INTO account_statements (account_id, period_start, period_end, opening_balance, closing_balance, total_credits, total_debits, generated_by, generated_at)
                     VALUES (?,?,?,?,?,?,?,?,?)', [$accountId, $from, $to, $opening, $running, $credits, $debits, $recordFor, Clock::sql()]);
            Audit::log('statement.generate', 'bank_account', $accountId, "Statement $from to $to generated for {$a['account_number']}", $recordFor);
        }
        return ['account' => $a, 'from' => $from, 'to' => $to, 'opening' => $opening, 'closing' => $running,
                'credits' => $credits, 'debits' => $debits, 'lines' => $lines];
    }

    public static function managerSummary(int $days = 14): array
    {
        $today = Clock::today() . ' 00:00:00';
        $tomorrow = Clock::now()->modify('+1 day')->format('Y-m-d') . ' 00:00:00';
        $sum = fn(string $type) => bcadd((string)Db::value("SELECT COALESCE(SUM(amount),0) FROM transactions WHERE txn_type = ? AND status = 'Completed' AND processed_at >= ? AND processed_at < ?", [$type, $today, $tomorrow]), '0', 2);
        return [
            'customers' => (int)Db::value('SELECT COUNT(*) FROM customers WHERE assigned_employee_id = ?', [$employeeId]),
            'active_accounts' => (int)Db::value("SELECT COUNT(*) FROM bank_accounts WHERE status = 'Active'"),
            'deposits_today' => $sum('deposit'),
            'withdrawals_today' => $sum('withdrawal'),
            'transfers_today' => $sum('transfer'),
            'pending' => (int)Db::value("SELECT COUNT(*) FROM transactions WHERE status = 'Pending'"),
            'open_alerts' => (int)Db::value("SELECT COUNT(*) FROM fraud_alerts WHERE review_status = 'open'"),
            'by_status' => Db::all('SELECT status, COUNT(*) c, COALESCE(SUM(amount),0) s FROM transactions GROUP BY status ORDER BY status'),
            'by_type' => Db::all("SELECT txn_type, COUNT(*) c, COALESCE(SUM(amount),0) s FROM transactions WHERE status = 'Completed' GROUP BY txn_type ORDER BY txn_type"),
            'suspicious' => Db::all('SELECT f.*, t.reference_no FROM fraud_alerts f LEFT JOIN transactions t ON t.id = f.transaction_id ORDER BY f.id DESC LIMIT 10'),
            'employee_activity' => self::employeeActivity(7),
            'series' => self::globalSeries($days),
            'processed_today' => (int)Db::value("SELECT COUNT(*) FROM transactions WHERE status = 'Completed' AND processed_at >= ? AND processed_at < ?", [$today, $tomorrow]),
            'total_accounts' => (int)Db::value('SELECT COUNT(*) FROM bank_accounts'),
            'recent_audit' => Db::all('SELECT a.*, u.full_name FROM audit_logs a LEFT JOIN users u ON u.id = a.actor_user_id ORDER BY a.id DESC LIMIT 8'),
        ];
    }

    public static function employeeActivity(int $days): array
    {
        return Db::all("SELECT u.id, u.full_name, u.username, r.name AS role, COUNT(a.id) actions, MAX(a.created_at) last_action
                        FROM users u JOIN roles r ON r.id = u.role_id LEFT JOIN audit_logs a ON a.actor_user_id = u.id AND a.created_at >= ?
                        WHERE r.name IN ('employee','manager') GROUP BY u.id, u.full_name, u.username, r.name ORDER BY actions DESC",
            [Clock::sql(Clock::now()->modify("-$days days"))]);
    }

    private static function globalSeries(int $days): array
    {
        $rows = Db::all("SELECT txn_type, DATE(processed_at) d, SUM(amount) s FROM transactions WHERE status = 'Completed' AND processed_at >= ? GROUP BY txn_type, DATE(processed_at)",
            [self::since($days)]);
        $by = [];
        foreach ($rows as $r) $by[$r['d']][$r['txn_type']] = bcadd($r['s'], '0', 2);
        return self::fillSeries($by, $days);
    }

    public static function adminSummary(): array
    {
        $since = Clock::sql(Clock::now()->modify('-24 hours'));
        return [
            'users' => (int)Db::value('SELECT COUNT(*) FROM users'),
            'roles' => Db::all('SELECT r.label, COUNT(u.id) c FROM roles r LEFT JOIN users u ON u.role_id = r.id GROUP BY r.id, r.label ORDER BY r.id'),
            'accounts' => Db::all('SELECT status, COUNT(*) c FROM bank_accounts GROUP BY status ORDER BY status'),
            'txn_stats' => Db::all('SELECT status, COUNT(*) c FROM transactions GROUP BY status ORDER BY status'),
            'failed_logins_24h' => (int)Db::value('SELECT COUNT(*) FROM login_attempts WHERE success = 0 AND attempted_at >= ?', [$since]),
            'locked_users' => (int)Db::value('SELECT COUNT(*) FROM users WHERE locked_until > ?', [Clock::sql()]),
            'recent_failed' => Db::all('SELECT * FROM login_attempts WHERE success = 0 ORDER BY id DESC LIMIT 10'),
            'alerts' => Db::all("SELECT * FROM fraud_alerts WHERE review_status = 'open' ORDER BY id DESC LIMIT 10"),
            'activity' => Db::all('SELECT action, COUNT(*) c FROM audit_logs WHERE created_at >= ? GROUP BY action ORDER BY c DESC LIMIT 12', [$since]),
            'last_backup' => Db::one('SELECT * FROM database_backups ORDER BY id DESC LIMIT 1'),
        ];
    }

    public static function employeeSummary(int $employeeId): array
    {
        return [
            'assigned' => CustomerService::search('', $employeeId),
            'my_actions' => Db::all('SELECT * FROM audit_logs WHERE actor_user_id = ? ORDER BY id DESC LIMIT 10', [$employeeId]),
            'deposits_today' => (int)Db::value("SELECT COUNT(*) FROM transactions WHERE initiated_by = ? AND created_at >= ?", [$employeeId, Clock::today() . ' 00:00:00']),
            'customers' => (int)Db::value('SELECT COUNT(*) FROM customers'),
            'recent' => self::history(['initiated_by' => $employeeId], 8),
            'accounts' => count(AccountService::idsForEmployee($employeeId)),
            'processed' => (int)Db::value("SELECT COUNT(*) FROM transactions WHERE initiated_by = ? AND status = 'Completed'", [$employeeId]),
            'attention' => self::attention(8, AccountService::idsForEmployee($employeeId)),
        ];
    }

    /**
     * Transactions that need follow-up: awaiting manager approval, or blocked/failed in the last 7 days.
     * $accountIds limits it to those accounts (an employee's assigned customers); null = bank-wide.
     */
    public static function attention(int $limit = 8, ?array $accountIds = null): array
    {
        $since = Clock::sql(Clock::now()->modify('-7 days'));
        $where = "(t.status = 'Pending' OR (t.status IN ('Blocked','Failed') AND t.created_at >= ?))";
        $p = [$since];
        if ($accountIds !== null) {
            if (!$accountIds) return ['count' => 0, 'rows' => []];
            $in = implode(',', array_fill(0, count($accountIds), '?'));
            $where .= " AND (t.from_account_id IN ($in) OR t.to_account_id IN ($in))";
            $p = array_merge($p, $accountIds, $accountIds);
        }
        $sql = "SELECT t.*, fa.account_number AS from_number, ta.account_number AS to_number, u.full_name AS initiated_by_name
                FROM transactions t LEFT JOIN bank_accounts fa ON fa.id = t.from_account_id
                LEFT JOIN bank_accounts ta ON ta.id = t.to_account_id JOIN users u ON u.id = t.initiated_by
                WHERE $where ORDER BY t.status = 'Pending' DESC, t.id DESC LIMIT " . max(1, min(50, $limit));
        $count = (int)Db::value("SELECT COUNT(*) FROM transactions t WHERE $where", $p);
        return ['count' => $count, 'rows' => Db::all($sql, $p)];
    }

    public static function audit(array $f, int $limit = 300): array
    {
        $sql = 'SELECT a.*, u.username, u.full_name FROM audit_logs a LEFT JOIN users u ON u.id = a.actor_user_id WHERE 1=1';
        $p = [];
        if (!empty($f['actor']))  { $sql .= ' AND u.username = ?'; $p[] = $f['actor']; }
        if (!empty($f['action'])) { $sql .= ' AND a.action LIKE ?'; $p[] = $f['action'] . '%'; }
        if (!empty($f['role']))   { $sql .= ' AND a.actor_role = ?'; $p[] = $f['role']; }
        if (!empty($f['q']))      { $sql .= ' AND (a.description LIKE ? OR a.action LIKE ? OR a.entity_id LIKE ? OR u.username LIKE ?)'; $l = '%' . $f['q'] . '%'; array_push($p, $l, $l, $l, $l); }
        if (!empty($f['from']))   { $sql .= ' AND a.created_at >= ?'; $p[] = $f['from'] . ' 00:00:00'; }
        if (!empty($f['to']))     { $sql .= ' AND a.created_at < ?'; $p[] = (new DateTimeImmutable($f['to']))->modify('+1 day')->format('Y-m-d') . ' 00:00:00'; }
        return Db::all($sql . ' ORDER BY a.id DESC LIMIT ' . max(1, min(2000, $limit)), $p);
    }
}
