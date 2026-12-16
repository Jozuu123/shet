-- Banking System Simulation — seed data (local XAMPP demo only).
-- Demo logins (all roles): password  Passw0rd!   | customer transaction PIN: 1234
--   admin / manager / employee / customer / customer2
-- Accounts start at 0.00; money only enters through recorded deposits.

INSERT INTO roles (id, name, label) VALUES
 (1,'admin','System Administrator'),(2,'manager','Bank Manager'),(3,'employee','Bank Employee'),(4,'customer','Bank Customer');

-- Must match Rbac::DEFAULT_MATRIX (checked by tests/integration/SchemaTest.php).
INSERT INTO role_permissions (role_id, permission) VALUES
 (1,'dashboard.admin'),(1,'users.manage'),(1,'roles.manage'),(1,'settings.manage'),(1,'limits.manage'),
 (1,'backup.manage'),(1,'security.monitor'),(1,'audit.view'),(1,'customers.view'),(1,'accounts.view_all'),
 (1,'txn.view_all'),(1,'fraud.review'),(1,'reports.view'),(1,'notifications.view'),(1,'profile.password'),
 (2,'dashboard.manager'),(2,'txn.approve'),(2,'txn.reverse'),(2,'fraud.review'),(2,'employees.monitor'),
 (2,'audit.view'),(2,'customers.view'),(2,'accounts.view_all'),(2,'txn.view_all'),(2,'reports.view'),
 (2,'notifications.view'),(2,'profile.password'),
 (3,'dashboard.employee'),(3,'customers.create'),(3,'customers.update'),(3,'customers.view'),(3,'accounts.view_all'),
 (3,'accounts.maintain'),(3,'txn.deposit_any'),(3,'txn.withdraw_any'),(3,'txn.transfer_any'),(3,'txn.view_all'),(3,'notifications.view'),(3,'profile.password'),
 (4,'dashboard.customer'),(4,'accounts.own'),(4,'txn.own'),(4,'notifications.view'),(4,'profile.password');

INSERT INTO users (id, username, email, full_name, password_hash, role_id, created_at) VALUES
 (1,'admin','admin@banksim.local','John Ray Pepito','$2y$12$arfgOmU4SZ9DONTosegz1OczighPgUWG8ojMlFEvg5B9bFyoZLqEe',1,NOW()),
 (2,'manager','manager@banksim.local','Camille Mendoza','$2y$12$arfgOmU4SZ9DONTosegz1OczighPgUWG8ojMlFEvg5B9bFyoZLqEe',2,NOW()),
 (3,'employee','employee@banksim.local','James Paculba','$2y$12$arfgOmU4SZ9DONTosegz1OczighPgUWG8ojMlFEvg5B9bFyoZLqEe',3,NOW()),
 (4,'customer','Relos@banksim.local','Joshua Relos','$2y$12$arfgOmU4SZ9DONTosegz1OczighPgUWG8ojMlFEvg5B9bFyoZLqEe',4,NOW()),
 (5,'customer2','Kurt@banksim.local','Kurt Punzalan','$2y$12$arfgOmU4SZ9DONTosegz1OczighPgUWG8ojMlFEvg5B9bFyoZLqEe',4,NOW());

INSERT INTO customers (id, user_id, customer_no, full_name, email, phone, address, assigned_employee_id, created_by, created_at) VALUES
 (1,4,'C0000001','Joshua Relos','Relos@banksim.local','0917-000-0001','Quezon City',3,3,NOW()),
 (2,5,'C0000002','Kurt Punzalan','Kurt@banksim.local','0917-000-0002','Makati City',3,3,NOW());

INSERT INTO account_types (id, code, name, description) VALUES
 (1,'SAV','Savings','Interest-bearing savings account'),
 (2,'CHK','Checking','Transactional checking account');

INSERT INTO bank_accounts (id, account_number, customer_id, account_type_id, balance, status, created_by, opened_at) VALUES
 (1,'1000000016',1,1,0.00,'Active',3,NOW()),
 (2,'1000000024',2,1,0.00,'Active',3,NOW());

INSERT INTO transaction_pins (user_id, pin_hash, updated_at) VALUES
 (4,'$2y$12$Y3WcmmYaYu9bywNN0GJT7ey00mz/hTBzraYDr2ckIOzkxNUCHc8ki',NOW()),
 (5,'$2y$12$Y3WcmmYaYu9bywNN0GJT7ey00mz/hTBzraYDr2ckIOzkxNUCHc8ki',NOW());

INSERT INTO transaction_limits (account_type_id, txn_type, per_txn_limit, daily_limit) VALUES
 (1,'deposit',1000000.00,2000000.00),(1,'withdrawal',200000.00,300000.00),(1,'transfer',500000.00,1000000.00),
 (2,'deposit',1000000.00,2000000.00),(2,'withdrawal',300000.00,500000.00),(2,'transfer',1000000.00,2000000.00);

INSERT INTO transaction_fees (account_type_id, txn_type, flat_fee, percent_fee) VALUES
 (1,'deposit',0.00,0.00),(1,'withdrawal',0.00,0.00),(1,'transfer',10.00,0.00),
 (2,'deposit',0.00,0.00),(2,'withdrawal',15.00,0.00),(2,'transfer',0.00,0.10);

INSERT INTO system_settings (setting_key, setting_value, description) VALUES
 ('max_login_attempts','5','Failed logins before temporary lockout'),
 ('lockout_minutes','15','Temporary lockout duration (minutes)'),
 ('session_timeout_minutes','15','Idle session timeout (minutes)'),
 ('login_otp_enabled','1','Require simulated OTP as second login step (1/0)'),
 ('otp_ttl_seconds','300','OTP validity (seconds)'),
 ('otp_max_attempts','5','Wrong codes allowed per OTP'),
 ('pin_max_attempts','3','Wrong PINs before PIN lock'),
 ('pin_lock_minutes','30','PIN lock duration (minutes)'),
 ('approval_threshold','50000.00','Transactions at or above this amount need manager approval'),
 ('fraud_block_amount','300000.00','Transactions at or above this amount are automatically blocked'),
 ('fraud_velocity_window_minutes','10','Window for the rapid-transactions rule'),
 ('fraud_velocity_flag_count','3','Prior transactions in window that flag a new one'),
 ('fraud_velocity_block_count','6','Prior transactions in window that block a new one'),
 ('fraud_drain_ratio_percent','90','Withdrawal/transfer at or above this % of balance is suspicious'),
 ('fraud_review_min_amount','10000.00','Minimum amount for pattern-based flags (drain, new device, failed logins)'),
 ('fraud_failed_login_count','3','Recent failed logins that make a transaction suspicious');
