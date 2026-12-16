-- Banking System Simulation — schema (21 tables). MariaDB 10.4+/MySQL 8.0.16+ (CHECK enforced).
-- Money columns are DECIMAL(15,2). Load with: tools/setup.php (or mysql < schema.sql after USE <db>).
-- Statements are separated by ";" at end of line; no DELIMITER blocks (PDO-loadable).

SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS database_backups, account_statements, account_closure_requests, system_settings,
  notifications, audit_logs, fraud_alerts, login_attempts, otp_verifications, transaction_pins,
  transaction_reversals, transaction_fees, transaction_limits, transaction_approvals, transactions,
  bank_accounts, account_types, customers, users, role_permissions, roles;
SET FOREIGN_KEY_CHECKS = 1;

-- 1
CREATE TABLE roles (
  id TINYINT UNSIGNED PRIMARY KEY,
  name VARCHAR(20) NOT NULL UNIQUE,
  label VARCHAR(50) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2
CREATE TABLE role_permissions (
  role_id TINYINT UNSIGNED NOT NULL,
  permission VARCHAR(50) NOT NULL,
  PRIMARY KEY (role_id, permission),
  CONSTRAINT fk_rp_role FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3
CREATE TABLE users (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(50) NOT NULL UNIQUE,
  email VARCHAR(120) NOT NULL UNIQUE,
  full_name VARCHAR(120) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  role_id TINYINT UNSIGNED NOT NULL,
  status ENUM('active','inactive','pending','rejected') NOT NULL DEFAULT 'active', -- pending/rejected: self-registrations awaiting or refused employee approval
  failed_attempts INT UNSIGNED NOT NULL DEFAULT 0,
  locked_until DATETIME NULL,
  last_login_at DATETIME NULL,
  password_changed_at DATETIME NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL,
  CONSTRAINT fk_users_role FOREIGN KEY (role_id) REFERENCES roles(id),
  CONSTRAINT fk_users_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4
CREATE TABLE customers (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL UNIQUE,
  customer_no CHAR(8) NOT NULL UNIQUE,
  full_name VARCHAR(120) NOT NULL,
  email VARCHAR(120) NOT NULL,
  phone VARCHAR(30) NULL,
  address VARCHAR(255) NULL,
  birth_date DATE NULL,
  assigned_employee_id INT UNSIGNED NULL,
  created_by INT UNSIGNED NULL,
  updated_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL,
  CONSTRAINT fk_cust_user FOREIGN KEY (user_id) REFERENCES users(id),
  CONSTRAINT fk_cust_emp FOREIGN KEY (assigned_employee_id) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_cust_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_cust_updater FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5
CREATE TABLE account_types (
  id TINYINT UNSIGNED PRIMARY KEY,
  code CHAR(3) NOT NULL UNIQUE,
  name VARCHAR(30) NOT NULL,
  description VARCHAR(255) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6
CREATE TABLE bank_accounts (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  account_number CHAR(10) NOT NULL,
  customer_id INT UNSIGNED NOT NULL,
  account_type_id TINYINT UNSIGNED NOT NULL,
  balance DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  status ENUM('Active','Inactive','Locked','Closed') NOT NULL DEFAULT 'Active',
  opened_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  closed_at DATETIME NULL,
  created_by INT UNSIGNED NULL,
  updated_by INT UNSIGNED NULL,
  updated_at DATETIME NULL,
  CONSTRAINT uq_account_number UNIQUE (account_number),
  CONSTRAINT chk_balance_nonneg CHECK (balance >= 0),
  CONSTRAINT chk_acct_no_digits CHECK (account_number REGEXP '^[0-9]{10}$'),
  CONSTRAINT fk_acct_cust FOREIGN KEY (customer_id) REFERENCES customers(id),
  CONSTRAINT fk_acct_type FOREIGN KEY (account_type_id) REFERENCES account_types(id),
  CONSTRAINT fk_acct_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_acct_updater FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_acct_customer (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7
CREATE TABLE transactions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  reference_no CHAR(20) NOT NULL,
  txn_type ENUM('deposit','withdrawal','transfer','reversal') NOT NULL,
  from_account_id INT UNSIGNED NULL,
  to_account_id INT UNSIGNED NULL,
  amount DECIMAL(15,2) NOT NULL,
  fee DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  status ENUM('Pending','Approved','Completed','Rejected','Cancelled','Blocked','Failed','Reversed') NOT NULL,
  requires_approval TINYINT(1) NOT NULL DEFAULT 0,
  status_reason VARCHAR(255) NULL,
  description VARCHAR(255) NULL,
  initiated_by INT UNSIGNED NOT NULL,
  channel ENUM('customer','employee','manager','system') NOT NULL,
  from_balance_after DECIMAL(15,2) NULL,
  to_balance_after DECIMAL(15,2) NULL,
  created_at DATETIME NOT NULL,
  processed_at DATETIME NULL,
  CONSTRAINT uq_reference UNIQUE (reference_no),
  CONSTRAINT chk_amount_pos CHECK (amount > 0),
  CONSTRAINT chk_fee_nonneg CHECK (fee >= 0),
  CONSTRAINT chk_txn_shape CHECK (
    (txn_type = 'deposit'    AND to_account_id IS NOT NULL AND from_account_id IS NULL) OR
    (txn_type = 'withdrawal' AND from_account_id IS NOT NULL AND to_account_id IS NULL) OR
    (txn_type = 'transfer'   AND from_account_id IS NOT NULL AND to_account_id IS NOT NULL AND from_account_id <> to_account_id) OR
    (txn_type = 'reversal'   AND (from_account_id IS NOT NULL OR to_account_id IS NOT NULL))
  ),
  CONSTRAINT fk_txn_from FOREIGN KEY (from_account_id) REFERENCES bank_accounts(id),
  CONSTRAINT fk_txn_to FOREIGN KEY (to_account_id) REFERENCES bank_accounts(id),
  CONSTRAINT fk_txn_user FOREIGN KEY (initiated_by) REFERENCES users(id),
  INDEX idx_txn_from (from_account_id, created_at),
  INDEX idx_txn_to (to_account_id, created_at),
  INDEX idx_txn_status (status),
  INDEX idx_txn_user_time (initiated_by, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8
CREATE TABLE transaction_approvals (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  transaction_id INT UNSIGNED NOT NULL,
  manager_id INT UNSIGNED NOT NULL,
  decision ENUM('approved','rejected') NOT NULL,
  remarks VARCHAR(255) NULL,
  decided_at DATETIME NOT NULL,
  CONSTRAINT fk_appr_txn FOREIGN KEY (transaction_id) REFERENCES transactions(id),
  CONSTRAINT fk_appr_mgr FOREIGN KEY (manager_id) REFERENCES users(id),
  INDEX idx_appr_txn (transaction_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9
CREATE TABLE transaction_limits (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  account_type_id TINYINT UNSIGNED NOT NULL,
  txn_type ENUM('deposit','withdrawal','transfer') NOT NULL,
  per_txn_limit DECIMAL(15,2) NOT NULL,
  daily_limit DECIMAL(15,2) NOT NULL,
  updated_by INT UNSIGNED NULL,
  updated_at DATETIME NULL,
  CONSTRAINT uq_limit UNIQUE (account_type_id, txn_type),
  CONSTRAINT chk_limits_pos CHECK (per_txn_limit > 0 AND daily_limit > 0 AND per_txn_limit <= daily_limit),
  CONSTRAINT fk_lim_type FOREIGN KEY (account_type_id) REFERENCES account_types(id),
  CONSTRAINT fk_lim_user FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 10
CREATE TABLE transaction_fees (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  account_type_id TINYINT UNSIGNED NOT NULL,
  txn_type ENUM('deposit','withdrawal','transfer') NOT NULL,
  flat_fee DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  percent_fee DECIMAL(5,2) NOT NULL DEFAULT 0.00,
  updated_by INT UNSIGNED NULL,
  updated_at DATETIME NULL,
  CONSTRAINT uq_fee UNIQUE (account_type_id, txn_type),
  CONSTRAINT chk_fee_vals CHECK (flat_fee >= 0 AND percent_fee >= 0 AND percent_fee <= 100),
  CONSTRAINT fk_fee_type FOREIGN KEY (account_type_id) REFERENCES account_types(id),
  CONSTRAINT fk_fee_user FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 11
CREATE TABLE transaction_reversals (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  original_transaction_id INT UNSIGNED NOT NULL UNIQUE,
  reversal_transaction_id INT UNSIGNED NOT NULL UNIQUE,
  reason VARCHAR(255) NOT NULL,
  reversed_by INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL,
  CONSTRAINT fk_rev_orig FOREIGN KEY (original_transaction_id) REFERENCES transactions(id),
  CONSTRAINT fk_rev_new FOREIGN KEY (reversal_transaction_id) REFERENCES transactions(id),
  CONSTRAINT fk_rev_user FOREIGN KEY (reversed_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 12
CREATE TABLE transaction_pins (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL UNIQUE,
  pin_hash VARCHAR(255) NOT NULL,
  failed_attempts INT UNSIGNED NOT NULL DEFAULT 0,
  locked_until DATETIME NULL,
  updated_at DATETIME NOT NULL,
  CONSTRAINT fk_pin_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 13
CREATE TABLE otp_verifications (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  purpose ENUM('login','password_reset','pin_reset') NOT NULL,
  code_hash VARCHAR(255) NOT NULL,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  attempts INT UNSIGNED NOT NULL DEFAULT 0,
  ip_address VARCHAR(45) NULL,
  created_at DATETIME NOT NULL,
  CONSTRAINT fk_otp_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_otp_user_purpose (user_id, purpose, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 14
CREATE TABLE login_attempts (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NULL,
  username VARCHAR(50) NOT NULL,
  success TINYINT(1) NOT NULL,
  reason VARCHAR(60) NULL,
  ip_address VARCHAR(45) NOT NULL,
  user_agent VARCHAR(255) NOT NULL,
  attempted_at DATETIME NOT NULL,
  CONSTRAINT fk_la_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_la_user_time (user_id, attempted_at),
  INDEX idx_la_time (attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 15
CREATE TABLE fraud_alerts (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  transaction_id INT UNSIGNED NULL,
  user_id INT UNSIGNED NULL,
  account_id INT UNSIGNED NULL,
  rule_code VARCHAR(40) NOT NULL,
  severity ENUM('flag','block') NOT NULL,
  reason VARCHAR(255) NOT NULL,
  review_status ENUM('open','confirmed','dismissed') NOT NULL DEFAULT 'open',
  reviewed_by INT UNSIGNED NULL,
  reviewed_at DATETIME NULL,
  review_note VARCHAR(255) NULL,
  created_at DATETIME NOT NULL,
  CONSTRAINT fk_fa_txn FOREIGN KEY (transaction_id) REFERENCES transactions(id),
  CONSTRAINT fk_fa_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_fa_acct FOREIGN KEY (account_id) REFERENCES bank_accounts(id),
  CONSTRAINT fk_fa_reviewer FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_fa_status (review_status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 16
CREATE TABLE audit_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  actor_user_id INT UNSIGNED NULL,
  actor_role VARCHAR(20) NULL,
  action VARCHAR(60) NOT NULL,
  entity_type VARCHAR(40) NULL,
  entity_id VARCHAR(40) NULL,
  description VARCHAR(500) NOT NULL,
  ip_address VARCHAR(45) NULL,
  user_agent VARCHAR(255) NULL,
  created_at DATETIME NOT NULL,
  CONSTRAINT fk_audit_actor FOREIGN KEY (actor_user_id) REFERENCES users(id),
  INDEX idx_audit_actor (actor_user_id, created_at),
  INDEX idx_audit_action (action, created_at),
  INDEX idx_audit_entity (entity_type, entity_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Append-only enforcement for every DB user, including root (CLAUDE.md rule 6).
CREATE TRIGGER trg_audit_no_update BEFORE UPDATE ON audit_logs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_logs is append-only';
CREATE TRIGGER trg_audit_no_delete BEFORE DELETE ON audit_logs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_logs is append-only';

-- 17
CREATE TABLE notifications (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  category VARCHAR(30) NOT NULL,
  title VARCHAR(120) NOT NULL,
  message VARCHAR(500) NOT NULL,
  is_read TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  CONSTRAINT fk_notif_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_notif_user (user_id, is_read, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 18
CREATE TABLE system_settings (
  setting_key VARCHAR(50) PRIMARY KEY,
  setting_value VARCHAR(255) NOT NULL,
  description VARCHAR(255) NULL,
  updated_by INT UNSIGNED NULL,
  updated_at DATETIME NULL,
  CONSTRAINT fk_set_user FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 19
CREATE TABLE account_closure_requests (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  account_id INT UNSIGNED NOT NULL,
  requested_by INT UNSIGNED NOT NULL,
  status ENUM('Closed','Rejected') NOT NULL,
  explanation VARCHAR(500) NOT NULL,
  created_at DATETIME NOT NULL,
  CONSTRAINT fk_close_acct FOREIGN KEY (account_id) REFERENCES bank_accounts(id),
  CONSTRAINT fk_close_user FOREIGN KEY (requested_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 20
CREATE TABLE account_statements (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  account_id INT UNSIGNED NOT NULL,
  period_start DATE NOT NULL,
  period_end DATE NOT NULL,
  opening_balance DECIMAL(15,2) NOT NULL,
  closing_balance DECIMAL(15,2) NOT NULL,
  total_credits DECIMAL(15,2) NOT NULL,
  total_debits DECIMAL(15,2) NOT NULL,
  generated_by INT UNSIGNED NOT NULL,
  generated_at DATETIME NOT NULL,
  CONSTRAINT chk_period CHECK (period_end >= period_start),
  CONSTRAINT fk_stmt_acct FOREIGN KEY (account_id) REFERENCES bank_accounts(id),
  CONSTRAINT fk_stmt_user FOREIGN KEY (generated_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 21
CREATE TABLE database_backups (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  filename VARCHAR(120) NOT NULL UNIQUE,
  file_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
  sha256 CHAR(64) NULL,
  status ENUM('Verified','Failed') NOT NULL,
  note VARCHAR(255) NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  CONSTRAINT fk_bk_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
