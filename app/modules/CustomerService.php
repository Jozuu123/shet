<?php
declare(strict_types=1);

/** Customer records: self-registration, employee creation and authorised updates (Module 2). */
final class CustomerService
{
    public static function nextCustomerNo(): string
    {
        $n = (int)Db::value('SELECT COALESCE(MAX(id),0) FROM customers') + 1;
        return 'C' . str_pad((string)$n, 7, '0', STR_PAD_LEFT);
    }

    /**
     * Creates login user + customer record (+ optional first account).
     * $actorId null = self-registration.
     */
    public static function create(array $in, ?int $actorId, ?int $firstAccountType = null): array
    {
        $username = Validator::username($in['username'] ?? '');
        $email = Validator::email($in['email'] ?? '');
        $name = Validator::required($in['full_name'] ?? '', 'Full name');
        $phone = Validator::phone($in['phone'] ?? '');
        $address = Validator::optional($in['address'] ?? '', 'Address');
        $birth = Validator::date($in['birth_date'] ?? '', 'Birth date');
        $password = Validator::password($in['password'] ?? '');
        if (isset($in['password_confirm']) && $in['password_confirm'] !== $password) throw new DomainError('Passwords do not match.');
        if (Db::value('SELECT 1 FROM users WHERE username = ?', [$username])) throw new DomainError('That username is already taken.');
        if (Db::value('SELECT 1 FROM users WHERE email = ?', [$email])) throw new DomainError('That email is already registered.');

        $result = Db::tx(function () use ($username, $email, $name, $phone, $address, $birth, $password, $actorId, $firstAccountType) {
            $now = Clock::sql();
            $uid = Db::insert("INSERT INTO users (username, email, full_name, password_hash, role_id, created_by, created_at) VALUES (?,?,?,?,4,?,?)",
                [$username, $email, $name, password_hash($password, PASSWORD_DEFAULT), $actorId, $now]);
            $assigned = ($actorId && Db::value("SELECT 1 FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id = ? AND r.name='employee'", [$actorId])) ? $actorId : null;
            $cid = Db::insert('INSERT INTO customers (user_id, customer_no, full_name, email, phone, address, birth_date, assigned_employee_id, created_by, created_at)
                               VALUES (?,?,?,?,?,?,?,?,?,?)', [$uid, self::nextCustomerNo(), $name, $email, $phone, $address, $birth, $assigned, $actorId, $now]);
            Audit::log($actorId ? 'customer.create' : 'customer.register', 'customer', $cid,
                ($actorId ? "Employee #$actorId created" : 'Self-registered') . " customer $name ($username)", $actorId ?? $uid);
            $account = $firstAccountType ? AccountService::open($cid, $firstAccountType, $actorId ?? $uid) : null;
            return ['user_id' => $uid, 'customer_id' => $cid, 'account' => $account];
        });
        Notify::user($result['user_id'], 'account', 'Welcome to BankSim', 'Your customer profile was created. Set up your transaction PIN before making transactions.');
        return $result;
    }

    /** Authorised-personnel update (customers cannot edit their own profile). #18 records the employee. */
    public static function update(int $customerId, array $in, array $actor): void
    {
        if (!Rbac::roleCan($actor['role'], 'customers.update')) throw new AccessDenied('customers.update');
        $name = Validator::required($in['full_name'] ?? '', 'Full name');
        $email = Validator::email($in['email'] ?? '');
        $phone = Validator::phone($in['phone'] ?? '');
        $address = Validator::optional($in['address'] ?? '', 'Address');
        $birth = Validator::date($in['birth_date'] ?? '', 'Birth date');
        Db::tx(function () use ($customerId, $name, $email, $phone, $address, $birth, $actor) {
            $c = Db::one('SELECT * FROM customers WHERE id = ? FOR UPDATE', [$customerId]);
            if (!$c) throw new DomainError('Customer not found.');
            if (Db::value('SELECT 1 FROM users WHERE email = ? AND id <> ?', [$email, $c['user_id']])) throw new DomainError('That email belongs to another user.');
            $changes = [];
            foreach (['full_name' => $name, 'email' => $email, 'phone' => $phone, 'address' => $address, 'birth_date' => $birth] as $k => $v) {
                if ((string)$c[$k] !== (string)$v) $changes[] = $k;
            }
            if (!$changes) throw new DomainError('No changes to save.');
            Db::run('UPDATE customers SET full_name=?, email=?, phone=?, address=?, birth_date=?, updated_by=?, updated_at=? WHERE id=?',
                [$name, $email, $phone, $address, $birth, $actor['id'], Clock::sql(), $customerId]);
            Db::run('UPDATE users SET full_name = ?, email = ?, updated_at = ? WHERE id = ?', [$name, $email, Clock::sql(), $c['user_id']]);
            Audit::log('customer.update', 'customer', $customerId, "Employee {$actor['full_name']} (#{$actor['id']}) updated customer {$c['customer_no']}: " . implode(', ', $changes), $actor['id']);
            Notify::user((int)$c['user_id'], 'account', 'Profile updated', 'Your customer information was updated by bank staff (' . implode(', ', $changes) . ').');
        });
    }

    public static function find(int $id): ?array
    {
        return Db::one('SELECT c.*, u.username, u.status AS user_status, e.full_name AS employee_name FROM customers c JOIN users u ON u.id = c.user_id
                        LEFT JOIN users e ON e.id = c.assigned_employee_id WHERE c.id = ?', [$id]);
    }

    public static function search(string $q, ?int $assignedTo = null): array
    {
        $sql = 'SELECT c.*, u.username, (SELECT COUNT(*) FROM bank_accounts a WHERE a.customer_id = c.id) AS accounts,
                       (SELECT COALESCE(SUM(balance),0) FROM bank_accounts a WHERE a.customer_id = c.id) AS total_balance
                FROM customers c JOIN users u ON u.id = c.user_id WHERE 1=1';
        $p = [];
        if ($q !== '') { $sql .= ' AND (c.full_name LIKE ? OR c.customer_no LIKE ? OR c.email LIKE ? OR u.username LIKE ?)'; $like = '%' . $q . '%'; array_push($p, $like, $like, $like, $like); }
        if ($assignedTo) { $sql .= ' AND c.assigned_employee_id = ?'; $p[] = $assignedTo; }
        return Db::all($sql . ' ORDER BY c.id DESC LIMIT 200', $p);
    }

    /** Account-level directory for staff: one row per bank account with its owner. */
    public static function directory(string $q, ?int $assignedTo = null, int $limit = 200): array
    {
        $sql = 'SELECT c.id AS customer_id, c.customer_no, c.full_name, c.email, u.username, a.id AS account_id, a.account_number,
                       a.status, a.balance, a.opened_at, t.name AS type_name
                FROM customers c JOIN users u ON u.id = c.user_id JOIN bank_accounts a ON a.customer_id = c.id
                JOIN account_types t ON t.id = a.account_type_id WHERE 1=1';
        $p = [];
        if ($q !== '') {
            $sql .= ' AND (c.full_name LIKE ? OR c.customer_no LIKE ? OR c.email LIKE ? OR u.username LIKE ? OR a.account_number LIKE ?)';
            $like = '%' . $q . '%'; array_push($p, $like, $like, $like, $like, $like);
        }
        if ($assignedTo) { $sql .= ' AND c.assigned_employee_id = ?'; $p[] = $assignedTo; }
        return Db::all($sql . ' ORDER BY c.full_name, a.id LIMIT ' . max(1, min(500, $limit)), $p);
    }
}
