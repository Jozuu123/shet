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

        $selfRegistered = $actorId === null; // needs an employee's approval before the customer can sign in
        $result = Db::tx(function () use ($username, $email, $name, $phone, $address, $birth, $password, $actorId, $firstAccountType, $selfRegistered) {
            $now = Clock::sql();
            $uid = Db::insert("INSERT INTO users (username, email, full_name, password_hash, role_id, status, created_by, created_at) VALUES (?,?,?,?,4,?,?,?)",
                [$username, $email, $name, password_hash($password, PASSWORD_DEFAULT), $selfRegistered ? 'pending' : 'active', $actorId, $now]);
            // Employees keep the customers they create; self-registrations are assigned to whoever approves them.
            $assigned = ($actorId && Db::value("SELECT 1 FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id = ? AND r.name='employee'", [$actorId])) ? $actorId : null;
            $cid = Db::insert('INSERT INTO customers (user_id, customer_no, full_name, email, phone, address, birth_date, assigned_employee_id, created_by, created_at)
                               VALUES (?,?,?,?,?,?,?,?,?,?)', [$uid, self::nextCustomerNo(), $name, $email, $phone, $address, $birth, $assigned, $actorId, $now]);
            Audit::log($actorId ? 'customer.create' : 'customer.register', 'customer', $cid,
                ($actorId ? "Employee #$actorId created" : 'Self-registered (awaiting employee approval)') . " customer $name ($username)", $actorId ?? $uid);
            $account = $firstAccountType ? AccountService::open($cid, $firstAccountType, $actorId ?? $uid, $selfRegistered) : null;
            return ['user_id' => $uid, 'customer_id' => $cid, 'account' => $account];
        });
        if ($selfRegistered) {
            Notify::user($result['user_id'], 'account', 'Registration received', 'Bank staff will review your registration. You can sign in once an employee approves it.');
            Notify::roles(['employee'], 'employee_activity', 'New registration to review', "$name ($username) registered and is waiting for approval.");
        } else {
            Notify::user($result['user_id'], 'account', 'Welcome to SECUREBANK', 'Your customer profile was created. Set up your transaction PIN before making transactions.');
        }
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
        // Checked (and audited) outside the transaction so the denial record is not rolled back.
        self::assertAssigned($actor, Db::value('SELECT assigned_employee_id FROM customers WHERE id = ?', [$customerId]), 'customer', $customerId);
        Db::tx(function () use ($customerId, $name, $email, $phone, $address, $birth, $actor) {
            $c = Db::one('SELECT * FROM customers WHERE id = ? FOR UPDATE', [$customerId]);
            if (!$c) throw new DomainError('Customer not found.');
            if ($actor['role'] === 'employee' && (int)$c['assigned_employee_id'] !== $actor['id']) throw new AccessDenied('customer not assigned to you');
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

    /**
     * Assignment guard: an employee may only work with customers assigned to them.
     * Managers and admins are bank-wide. Denials are audited, then AccessDenied (403).
     */
    public static function assertAssigned(array $user, mixed $assignedEmployeeId, string $entity, int|string|null $entityId): void
    {
        if ($user['role'] !== 'employee') return;
        if ($assignedEmployeeId !== null && (int)$assignedEmployeeId === (int)$user['id']) return;
        Audit::log('access.denied', $entity, $entityId, 'Employee attempted to access a customer assigned to another employee', $user['id']);
        throw new AccessDenied('customer not assigned to you');
    }

    /** Employee id the directory/lists must be limited to, or null when the viewer is bank-wide. */
    public static function scopeFor(array $user): ?int
    {
        return $user['role'] === 'employee' ? (int)$user['id'] : null;
    }

    /** Active employees, for the manager's reassignment picker. */
    public static function employees(): array
    {
        return Db::all("SELECT u.id, u.full_name, u.username FROM users u JOIN roles r ON r.id = u.role_id
                        WHERE r.name = 'employee' AND u.status = 'active' ORDER BY u.full_name");
    }

    /** Manager reassigns a customer to another active employee (e.g. when an employee leaves). */
    public static function assign(int $customerId, int $employeeId, array $actor): void
    {
        if (!Rbac::roleCan($actor['role'], 'employees.monitor')) throw new AccessDenied('employees.monitor');
        $emp = Db::one("SELECT u.id, u.full_name FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ? AND r.name = 'employee' AND u.status = 'active'", [$employeeId]);
        if (!$emp) throw new DomainError('Choose an active employee.');
        Db::tx(function () use ($customerId, $emp, $actor) {
            $c = Db::one('SELECT c.id, c.customer_no, c.full_name, c.assigned_employee_id, u.status FROM customers c JOIN users u ON u.id = c.user_id WHERE c.id = ? FOR UPDATE', [$customerId]);
            if (!$c) throw new DomainError('Customer not found.');
            if ($c['status'] === 'pending') throw new DomainError('This registration is still waiting for an employee to approve it.');
            if ($c['status'] === 'rejected') throw new DomainError('This registration was rejected.');
            if ((int)$c['assigned_employee_id'] === (int)$emp['id']) throw new DomainError('The customer is already assigned to ' . $emp['full_name'] . '.');
            Db::run('UPDATE customers SET assigned_employee_id = ?, updated_by = ?, updated_at = ? WHERE id = ?', [$emp['id'], $actor['id'], Clock::sql(), $customerId]);
            Audit::log('customer.assign', 'customer', $customerId, "Customer {$c['customer_no']} assigned from employee #" . ($c['assigned_employee_id'] ?? 'none') . " to #{$emp['id']}", $actor['id']);
            Notify::user((int)$emp['id'], 'employee_activity', 'Customer assigned to you', "{$c['full_name']} ({$c['customer_no']}) is now assigned to you.");
        });
    }

    /** Self-registrations waiting for an employee, oldest first. */
    public static function pendingRegistrations(): array
    {
        return Db::all("SELECT c.*, u.username, a.account_number, t.name AS type_name
                        FROM customers c JOIN users u ON u.id = c.user_id
                        LEFT JOIN bank_accounts a ON a.customer_id = c.id LEFT JOIN account_types t ON t.id = a.account_type_id
                        WHERE u.status = 'pending' ORDER BY c.created_at, c.id LIMIT 200");
    }

    public static function pendingCount(): int
    {
        return (int)Db::value("SELECT COUNT(*) FROM users u JOIN roles r ON r.id = u.role_id WHERE r.name = 'customer' AND u.status = 'pending'");
    }

    /**
     * An employee approves a self-registration: the sign-in and accounts become active,
     * and the customer is assigned to that employee.
     */
    public static function approveRegistration(int $customerId, array $actor): void
    {
        self::assertCanReview($actor);
        Db::tx(function () use ($customerId, $actor) {
            $c = self::lockPending($customerId);
            $now = Clock::sql();
            Db::run("UPDATE users SET status = 'active', updated_at = ? WHERE id = ?", [$now, $c['user_id']]);
            Db::run('UPDATE customers SET assigned_employee_id = ?, updated_by = ?, updated_at = ? WHERE id = ?', [$actor['id'], $actor['id'], $now, $customerId]);
            Db::run("UPDATE bank_accounts SET status = 'Active', updated_by = ?, updated_at = ? WHERE customer_id = ? AND status = 'Inactive'", [$actor['id'], $now, $customerId]);
            Audit::log('customer.approve', 'customer', $customerId, "Employee {$actor['full_name']} (#{$actor['id']}) approved registration of {$c['customer_no']} ({$c['username']}) and is now assigned to it", $actor['id']);
            Notify::user((int)$c['user_id'], 'account', 'Registration approved', "Your registration was approved. {$actor['full_name']} is your assigned bank employee. You can now sign in.");
        });
    }

    public static function rejectRegistration(int $customerId, string $reason, array $actor): void
    {
        self::assertCanReview($actor);
        $reason = Validator::required($reason, 'Reason', 255);
        Db::tx(function () use ($customerId, $reason, $actor) {
            $c = self::lockPending($customerId);
            Db::run("UPDATE users SET status = 'rejected', updated_at = ? WHERE id = ?", [Clock::sql(), $c['user_id']]);
            Audit::log('customer.reject', 'customer', $customerId, "Employee {$actor['full_name']} (#{$actor['id']}) rejected registration of {$c['customer_no']} ({$c['username']}). Reason: $reason", $actor['id']);
            Notify::user((int)$c['user_id'], 'account', 'Registration not approved', "Your registration was not approved. Reason: $reason");
        });
    }

    /** Only employees review registrations, because the approver becomes the assigned employee. */
    private static function assertCanReview(array $actor): void
    {
        if ($actor['role'] !== 'employee' || !Rbac::roleCan($actor['role'], 'customers.create')) {
            Audit::log('access.denied', 'customer', null, "Role {$actor['role']} attempted to review a registration", $actor['id']);
            throw new AccessDenied('only employees review registrations');
        }
    }

    private static function lockPending(int $customerId): array
    {
        $c = Db::one('SELECT c.id, c.user_id, c.customer_no, u.username, u.status FROM customers c JOIN users u ON u.id = c.user_id WHERE c.id = ? FOR UPDATE', [$customerId]);
        if (!$c) throw new DomainError('Registration not found.');
        if ($c['status'] !== 'pending') throw new DomainError('This registration was already handled by another employee.');
        return $c;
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
