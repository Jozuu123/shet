# Banking System Simulation

Educational banking simulation in native PHP 8 + MariaDB/MySQL on XAMPP, three-tier:
`public/` (presentation: Bootstrap 5 vendored locally, vanilla JS) → `app/` (application: services, guards) → MySQL (data).
No frameworks, no CDNs, no external services. Scope: `docs/REQUIREMENTS.md`.

## Setup (XAMPP, Windows)
1. Start Apache and MySQL in the XAMPP control panel.
2. Create the databases, schema, seed and least-privilege app user:
   ```powershell
   C:\xampp\php\php.exe tools\setup.php
   ```
   (`--reset` reloads `banking_sim` from scratch.) This writes `app/config/local.php` (machine-local DB password, git-ignored).
   Re-running it without `--reset` keeps your data and applies any schema upgrades (run it after `git pull`).
3. Expose the project to Apache (one time):
   ```powershell
   New-Item -ItemType Junction -Path C:\xampp\htdocs\banking-sim -Target "C:\banking-sim"
   ```
4. Open http://localhost/banking-sim/public

Everything outside `public/` is denied over HTTP by `.htaccess` (`app/`, `database/`, `storage/`, `tools/`, `tests/`).

## Demo logins (seed)
| Username | Role | Password |
|---|---|---|
| admin | System Administrator | `Passw0rd!` |
| manager | Bank Manager | `Passw0rd!` |
| employee | Bank Employee | `Passw0rd!` |
| customer, customer2 | Bank Customer (transaction PIN `1234`) | `Passw0rd!` |

Login is two-step: after the password, a 6-digit **simulated OTP** is "texted" to the user. There is no real SMS: every code
(sign-in, password reset, PIN reset) is appended to the server-side outbox `storage/sim_sms/outbox.log` (denied to the web).
Read it from a terminal on the XAMPP machine:

```
C:\xampp\php\php.exe tools\outbox.php customer
```

Classroom demo mode: set `'otp_onscreen' => true` in `app/config/local.php` to also show codes on the page (spec §12-C).
Leave it off otherwise: with it on, anyone at the screen can pass 2FA and password recovery.

Password recovery asks for the username **and** the registered email, answers the same way whether or not they match,
caps code requests (5 per user per purpose per 15 minutes, settings `otp_issue_limit` / `otp_issue_window_seconds`),
and counts wrong recovery codes toward the login lockout.

## Interface
Dark fintech UI (redesign 2026-12-03): persistent sidebar + top header (title, search, notifications, profile), card layout,
one design system in `public/assets/css/app.css`, reusable PHP components in `app/core/Ui.php` (status badges with icon + text,
summary/balance/account cards, transaction table that stacks into cards on phones, chart cards, empty states, password field
with show/hide) and the shell in `app/core/View.php`. `public/assets/js/app.js` adds progressive enhancement only: validation,
loading states, styled confirmation and approval dialogs, OTP countdown, mobile menu, popovers and canvas charts (line, bar,
donut with tooltips). Every form still works without JS; the server re-validates and re-authorises everything.
Charts and stats are computed from real rows (`ReportService`); nothing is hard-coded. Fonts are local Windows faces
(Bahnschrift, Segoe UI Variable) because CDNs are prohibited; other systems fall back to `system-ui`.

Flows with an explicit confirmation step: customer deposit/withdrawal (dialog showing amount and account), customer transfer
(server-side review page, then PIN), **employee deposit** (find customer → amount → server-side confirmation page; nothing is
written until `step=confirm`), manager approve/reject (dialog with full transaction details; rejection reason required, also
enforced by `ApprovalService::reject`).

Employees only see and serve customers assigned to them (`CustomerService::assertAssigned`); managers and admins are bank-wide.
Online registrations stay `pending` (no sign-in, account Inactive) until an employee approves them; that employee becomes the assigned employee.

## Pages
Login/Registration · OTP · Forgot password · Dashboards (admin, manager, employee, customer) · Accounts / Account detail (closure, maintenance) ·
Customers / Customer detail (manager reassignment) · Registrations (employee approves online sign-ups and becomes the assigned employee) · Transact (deposit, withdraw, transfer with confirmation + PIN) · Transaction history (search/filter) ·
Transaction detail (cancel / reverse) · Approvals · Fraud Monitor · Reports · Audit Trail · Users & Roles · Configuration · Backups ·
Notifications · Statement (printable) · Transaction PIN · Change password.

## Business rules (where they live)
| Rule | Code |
|---|---|
| Atomic money movement, row locks in ascending account id, rollback | `TransactionService::processLocked / applyBalances / lockAccounts` |
| Fees, per-transaction + daily limits (pending counts toward limit) | `TransactionService::processLocked`, tables `transaction_fees`, `transaction_limits` |
| Approval ≥ `approval_threshold` (default PHP 50,000) | `TransactionService` → `Pending`; `ApprovalService::approve/reject` |
| Fraud rules (fixed in code): block ≥ PHP 300,000, locked/inactive accounts, ≥6 txns/10 min; flag rapid txns, ≥90% balance drain, large debit after failed logins or from new device; login lockout & unusual-login alerts | `FraudService::evaluate`, `AuthService` |
| Blocked is terminal; no self-approval; employees never approve | `ApprovalService::guard`, `Rbac::RESTRICTED` |
| Completed transactions never edited; corrections via reversal | `TransactionService::cancel`, `TransactionService::reverse` |
| Closure eligibility (zero balance, nothing pending, no open fraud alert) | `AccountService::closureBlockers / requestClosure` |
| Lockout after `max_login_attempts` (5) for `lockout_minutes` (15); idle timeout 15 min | `AuthService::registerFailure`, `Session` |
| OTP: `random_int`, hashed, expiry, single use, attempt cap | `Otp` |
| CSRF on every POST; RBAC guard on every page | `app/bootstrap.php`, `Rbac::require` (enforced by gate T1) |
| Append-only audit | `Audit` (insert only), DB triggers + grants |
| Verified backups (completeness check + SHA-256), checksum-checked restore | `BackupService` |

## Tests / gates
```powershell
C:\xampp\php\php.exe tools\gates.php 4
```
No setup needed on a standard XAMPP install: tiers 3-4 default to `banking_sim_test` on 127.0.0.1 as `root` (no password)
and `http://localhost/banking-sim/public`. Override any of them with `BANKSIM_TEST_DSN`, `BANKSIM_TEST_USER`,
`BANKSIM_TEST_PASS` or `BANKSIM_BASE_URL` (e.g. `$env:BANKSIM_TEST_PASS='...'` when MySQL root has a password).
| Tier | Content |
|---|---|
| 1 | `php -l`, forbidden patterns, every page has bootstrap + `Rbac::require` |
| 2 | 30 unit tests (money, OTP expiry/reuse, fraud rules, RBAC matrix, account numbers, closure rules, validation) |
| 3 | 61 integration tests on `banking_sim_test` (schema reloaded per test) incl. injected mid-transfer failure |
| 4 | 25 spec acceptance scenarios + AT26 (employee deposit confirmation) + AT27 (statement recording is a CSRF-checked POST) + AT28 (OTP off the page; recovery doesn't reveal accounts) + 5 security checks over HTTP (creates its own uniquely named customers in `banking_sim`) |

Note: tier 4 adds test customers/transactions to the dev database `banking_sim`; run `tools\setup.php --reset` for a clean demo.

## Brief items not backed by an endpoint (identified, not invented)
- Header search searches customers (staff) or the customer's own transactions; there is no global cross-entity search.
- "Transactions processed" on the employee dashboard counts completed transactions the employee recorded; there is no
  per-employee processing queue in the data model.
- Notification popover shows the latest five; there is no live push (no websockets; the page must reload).

## Known simulation limits
- The OTP is simulated: whoever can read `storage/sim_sms/outbox.log` on the server holds every user's "phone".
- Registered email is the second recovery fact; it is not secret in the way a real out-of-band channel would be.
- Fees are deducted from the customer; there is no bank revenue ledger.
