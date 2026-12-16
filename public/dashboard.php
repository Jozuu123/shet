<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';

$u = Rbac::requireLogin();
$role = $u['role'];
Rbac::require('dashboard.' . $role);
$days = ReportService::range(Request::get('range'), $role === 'manager' ? 30 : 30);
$first = explode(' ', trim($u['full_name']))[0];

/** Splits a formatted money string into currency, whole part and cents for the balance card. */
function balance_html(string $amount): string
{
    $f = Money::format($amount);                       // "PHP 12,345.67"
    [$cur, $num] = explode(' ', $f, 2) + [1 => ''];
    [$whole, $cents] = explode('.', $num, 2) + [1 => '00'];
    return '<span class="cur">' . View::e($cur) . '</span>' . View::e($whole) . '<span class="cents">.' . View::e($cents) . '</span>';
}

function link_btn(string $href, string $label, string $class = 'btn-link btn-sm'): string
{
    return '<a class="btn ' . View::e($class) . '" href="' . View::e(View::url($href)) . '">' . View::e($label) . '</a>';
}

if ($role === 'customer') {
    $s = ReportService::customerSummary($u['id'], $days);
    $open = array_values(array_filter($s['accounts'], fn($a) => $a['status'] !== 'Closed'));
    $primary = $open[0] ?? null;
    View::header('Dashboard', 'Your balances, recent activity and security notices.');
    ?>
    <?php if (!PinService::has($u['id'])): ?>
      <div class="alert alert-info" role="note"><?= Icon::svg('key') ?><span>Set up your <a href="<?= View::e(View::url('pin.php')) ?>">transaction PIN</a> before making deposits, withdrawals or transfers.</span></div>
    <?php endif; ?>

    <div class="grid grid-hero mb-section">
      <section class="balance-card" aria-label="Total balance">
        <div class="greeting">Welcome back, <strong><?= View::e($u['full_name']) ?></strong></div>
        <div>
          <div class="balance-label">Total balance across open accounts</div>
          <div class="balance-amount fig"><?= balance_html($s['total']) ?></div>
        </div>
        <div class="balance-meta">
          <?php if ($primary): ?>
            <span>Primary account <span class="fig"><?= View::e(Ui::mask($primary['account_number'])) ?></span></span>
            <span><?= View::e($primary['type_name']) ?> <?= Ui::status($primary['status']) ?></span>
          <?php else: ?>
            <span>No open account yet</span>
          <?php endif; ?>
          <?php if ($s['pending']): ?><span><?= Ui::status('Pending') ?> <?= (int)$s['pending'] ?> awaiting review</span><?php endif; ?>
        </div>
        <div class="balance-actions">
          <a class="btn btn-on-card" href="<?= View::e(View::url('transact.php?type=deposit')) ?>"><?= Icon::svg('deposit', 'icon-sm') ?>Deposit</a>
          <a class="btn btn-ghost-light" href="<?= View::e(View::url('transact.php?type=withdrawal')) ?>"><?= Icon::svg('withdraw', 'icon-sm') ?>Withdraw</a>
          <a class="btn btn-ghost-light" href="<?= View::e(View::url('transact.php?type=transfer')) ?>"><?= Icon::svg('send', 'icon-sm') ?>Transfer</a>
        </div>
      </section>

      <?= Ui::panel('Your accounts', count($open) . ' open', link_btn('accounts.php', 'Manage')) ?>
        <div class="panel-body">
          <?php if ($s['accounts']): ?>
            <div class="acct-list"><?php foreach ($s['accounts'] as $a) echo Ui::accountCard($a, true); ?></div>
          <?php else: ?>
            <?= Ui::empty('wallet', 'No accounts yet', 'Open an account to start banking.', link_btn('accounts.php', 'Open an account', 'btn-primary btn-sm mt-2')) ?>
          <?php endif; ?>
        </div>
      <?= Ui::panelEnd() ?>
    </div>

    <div class="grid grid-stats mb-section">
      <?= Ui::statCard('Deposits, last ' . $days . ' days', Money::format($s['stats']['deposit']), 'deposit', 'ok') ?>
      <?= Ui::statCard('Withdrawals, last ' . $days . ' days', Money::format($s['stats']['withdrawal']), 'withdraw') ?>
      <?= Ui::statCard('Transfers, last ' . $days . ' days', Money::format($s['stats']['transfer']), 'swap') ?>
      <?= Ui::statCard('Completed transactions', number_format($s['stats']['count']), 'check', '', 'In the last ' . $days . ' days') ?>
    </div>

    <div class="grid grid-main mb-section">
      <?= Ui::panel('Balance over time', 'End-of-day balance from completed transactions', Ui::rangeFilter($days)) ?>
        <div class="panel-body"><?= Ui::chart('bal-series', 'line', $s['balance'], 'Line chart of total balance over the last ' . $days . ' days') ?></div>
      <?= Ui::panelEnd() ?>
      <?= Ui::panel('Where money went', 'Completed amounts by type, last ' . $days . ' days') ?>
        <div class="panel-body"><?= Ui::chart('type-donut', 'donut', ReportService::typeDonut($s['stats']), 'Donut chart of completed amounts by transaction type', 'chart-sm') ?></div>
      <?= Ui::panelEnd() ?>
    </div>

    <div class="grid grid-main">
      <?= Ui::panel('Recent transactions', 'Your latest eight', link_btn('transactions.php', 'Full history'), 'panel-flush-table') ?>
        <?php if ($s['recent']): ?>
          <?= Ui::txnTable($s['recent'], array_map(fn($a) => (int)$a['id'], $s['accounts'])) ?>
        <?php else: ?>
          <?= Ui::empty('receipt', 'No transactions yet', 'Your balance stays at zero until money is deposited.', link_btn('transact.php?type=deposit', 'Make a deposit', 'btn-primary btn-sm mt-2')) ?>
        <?php endif; ?>
      <?= Ui::panelEnd() ?>
      <?= Ui::panel('Security notices', 'Sign-ins and alerts on your profile', link_btn('notifications.php', 'All notices')) ?>
        <div class="panel-body">
        <?php if ($s['security']): ?>
          <ul class="feed">
          <?php foreach ($s['security'] as $n): ?>
            <li><span class="feed-ico"><?= Icon::svg($n['category'] === 'login' ? 'lock' : 'shield', 'icon-sm') ?></span>
              <div><strong><?= View::e($n['title']) ?></strong><span><?= View::e($n['message']) ?></span><small><?= View::e(Ui::when($n['created_at'])) ?></small></div></li>
          <?php endforeach; ?>
          </ul>
        <?php else: ?>
          <?= Ui::empty('shield', 'No security events', 'New sign-ins and alerts appear here.') ?>
        <?php endif; ?>
        </div>
      <?= Ui::panelEnd() ?>
    </div>
    <?php
} elseif ($role === 'manager') {
    $s = ReportService::managerSummary($days);
    $byStatus = [];
    $statusColors = ['Completed' => '#3DD68C', 'Pending' => '#F5B83D', 'Approved' => '#6E8BFF', 'Rejected' => '#FF5C7A', 'Blocked' => '#B8344F', 'Failed' => '#936A5D', 'Cancelled' => '#53505C', 'Reversed' => '#646BA2'];
    foreach ($s['by_status'] as $r) $byStatus[] = ['name' => $r['status'], 'color' => $statusColors[$r['status']] ?? '#646BA2', 'value' => (int)$r['c']];
    View::header('Dashboard', 'Approvals, risk and activity across the bank.');
    ?>
    <div class="grid grid-stats mb-section">
      <?= Ui::statCard('Pending approvals', (string)$s['pending'], 'clock', $s['pending'] ? 'warn' : '', '<a href="' . View::e(View::url('approvals.php')) . '">Open approval center</a>') ?>
      <?= Ui::statCard('Flagged for review', (string)$s['open_alerts'], 'flag', $s['open_alerts'] ? 'bad' : '', '<a href="' . View::e(View::url('fraud.php')) . '">Review alerts</a>') ?>
      <?= Ui::statCard('Processed today', (string)$s['processed_today'], 'check', 'ok', 'Completed transactions') ?>
      <?= Ui::statCard('Total accounts', number_format($s['total_accounts']), 'bank', '', number_format($s['active_accounts']) . ' active, ' . number_format($s['customers']) . ' customers') ?>
    </div>

    <div class="grid grid-main mb-section">
      <?= Ui::panel('Completed volume', 'Daily amounts by type', Ui::rangeFilter($days)) ?>
        <div class="panel-body"><?= Ui::chart('mgr-series', 'bar', $s['series'], 'Bar chart of completed deposits, withdrawals and transfers per day') ?></div>
      <?= Ui::panelEnd() ?>
      <?= Ui::panel('Transactions by status', 'All time') ?>
        <div class="panel-body"><?= Ui::chart('status-donut', 'donut', ['items' => $byStatus, 'unit' => 'count', 'centerLabel' => 'transactions'], 'Donut chart of transactions by status', 'chart-sm') ?></div>
      <?= Ui::panelEnd() ?>
    </div>

    <div class="grid grid-stats mb-section">
      <?= Ui::statCard('Deposits today', Money::format($s['deposits_today']), 'deposit') ?>
      <?= Ui::statCard('Withdrawals today', Money::format($s['withdrawals_today']), 'withdraw') ?>
      <?= Ui::statCard('Transfers today', Money::format($s['transfers_today']), 'swap') ?>
    </div>

    <div class="grid grid-2 mb-section">
      <?= Ui::panel('Suspicious activity', 'Latest fraud rule hits', link_btn('fraud.php', 'Fraud monitor')) ?>
        <?php if ($s['suspicious']): ?>
        <div class="table-responsive"><table class="table table-hover table-cards"><thead><tr><th>Rule</th><th>Reference</th><th>When</th><th>Severity</th><th>Review</th></tr></thead><tbody>
        <?php foreach ($s['suspicious'] as $f): ?>
          <tr><td class="small"><?= View::e($f['rule_code']) ?></td>
            <td class="c-right"><?= $f['transaction_id'] ? '<a class="ref" href="' . View::e(View::url('transaction.php?id=' . (int)$f['transaction_id'])) . '">' . View::e($f['reference_no']) . '</a>' : '—' ?></td>
            <td class="small"><?= View::e(Ui::when($f['created_at'])) ?></td><td><?= Ui::status($f['severity']) ?></td><td><?= Ui::status($f['review_status']) ?></td></tr>
        <?php endforeach; ?>
        </tbody></table></div>
        <?php else: ?><div class="panel-body"><?= Ui::empty('radar', 'Nothing flagged', 'Rule hits appear here as they happen.') ?></div><?php endif; ?>
      <?= Ui::panelEnd() ?>

      <?= Ui::panel('Recent activity', 'Latest entries in the audit trail', link_btn('audit.php', 'Audit trail')) ?>
        <div class="panel-body">
          <ul class="feed">
          <?php foreach ($s['recent_audit'] as $a): ?>
            <li><span class="feed-ico"><?= Icon::svg(str_starts_with($a['action'], 'txn') ? 'receipt' : (str_starts_with($a['action'], 'auth') ? 'lock' : 'activity'), 'icon-sm') ?></span>
              <div><strong><?= View::e($a['full_name'] ?? 'System') ?></strong><span><?= View::e($a['description']) ?></span><small><?= View::e(Ui::when($a['created_at'])) ?></small></div></li>
          <?php endforeach; ?>
          </ul>
        </div>
      <?= Ui::panelEnd() ?>
    </div>

    <?= Ui::panel('Staff activity', 'Audited actions per employee and manager, last 7 days') ?>
      <div class="table-responsive"><table class="table table-hover table-cards"><thead><tr><th>Staff member</th><th>Role</th><th class="text-end">Actions</th><th>Last action</th></tr></thead><tbody>
      <?php foreach ($s['employee_activity'] as $e): ?>
        <tr><td><a href="<?= View::e(View::url('audit.php?actor=' . urlencode($e['username']))) ?>"><?= View::e($e['full_name']) ?></a></td><td class="small"><?= View::e(ucfirst($e['role'])) ?></td>
          <td class="text-end fig c-right"><?= (int)$e['actions'] ?></td><td class="small"><?= View::e(Ui::when($e['last_action'])) ?></td></tr>
      <?php endforeach; ?>
      </tbody></table></div>
    <?= Ui::panelEnd() ?>
    <?php
} elseif ($role === 'employee') {
    $s = ReportService::employeeSummary($u['id']);
    $q = mb_substr(Request::get('q'), 0, 60);
    $dir = CustomerService::directory($q, $u['id'], 12);
    View::header('Dashboard', 'Customers, deposits and items that need follow-up.');
    $regs = CustomerService::pendingCount();
    ?>
    <?php if ($regs): ?>
    <div class="alert alert-info mb-section" role="status"><?= Icon::svg('users') ?><span><?= $regs === 1 ? '1 online registration is' : $regs . ' online registrations are' ?> waiting for approval. <a href="<?= View::e(View::url('registrations.php')) ?>">Review registrations</a></span></div>
    <?php endif; ?>
    <div class="grid grid-stats mb-section">
      <?= Ui::statCard('Your customers', number_format($s['customers']), 'users', '', 'Assigned to you') ?>
      <?= Ui::statCard('Their accounts', number_format($s['accounts']), 'bank') ?>
      <?= Ui::statCard('Transactions you processed', number_format($s['processed']), 'check', 'ok', (int)$s['deposits_today'] . ' recorded today') ?>
      <?= Ui::statCard('Needs attention', number_format($s['attention']['count']), 'alert', $s['attention']['count'] ? 'warn' : '', 'Pending approval, or blocked in the last 7 days') ?>
    </div>

    <div class="quick-grid mb-section">
      <?= Ui::quick('transact.php', 'deposit', 'Record a deposit', 'Find a customer and confirm the amount') ?>
      <?= Ui::quick('customers.php#new', 'plus', 'Create customer', 'New profile with a zero-balance account', true) ?>
      <?= Ui::quick('transactions.php', 'receipt', 'Search transactions', 'Filter by reference, status or date', true) ?>
      <?= Ui::quick('customers.php', 'users', 'My customers', 'Profiles assigned to you', true) ?>
    </div>

    <?= Ui::panel('Customer directory', 'Search by name, customer number or account number',
        '<form class="toolbar-search" method="get" role="search"><input class="form-control form-control-sm" type="search" name="q" value="' . View::e($q) . '" placeholder="Search customers" aria-label="Search customers" maxlength="60"></form>', 'mb-section') ?>
      <?php if ($dir): ?>
      <div class="table-responsive"><table class="table table-hover table-cards"><thead><tr><th>Customer</th><th>Customer ID</th><th>Account</th><th>Status</th><th class="text-end">Balance</th><th class="text-end">Actions</th></tr></thead><tbody>
      <?php foreach ($dir as $r): ?>
        <tr><td><a href="<?= View::e(View::url('customer.php?id=' . (int)$r['customer_id'])) ?>"><?= View::e($r['full_name']) ?></a></td>
          <td class="fig small c-hide"><?= View::e($r['customer_no']) ?></td>
          <td class="fig c-right"><?= View::e($r['account_number']) ?> <span class="cell-sub"><?= View::e($r['type_name']) ?></span></td>
          <td><?= Ui::status($r['status']) ?></td>
          <td class="text-end c-right"><?= View::money($r['balance']) ?></td>
          <td class="text-end"><?php if ($r['status'] === 'Active'): ?><a class="btn btn-secondary btn-sm" href="<?= View::e(View::url('transact.php?account=' . $r['account_number'])) ?>"><?= Icon::svg('deposit', 'icon-sm') ?>Deposit</a><?php endif; ?>
            <a class="btn btn-link btn-sm" href="<?= View::e(View::url('account.php?id=' . (int)$r['account_id'])) ?>">View</a></td></tr>
      <?php endforeach; ?>
      </tbody></table></div>
      <?php else: ?><div class="panel-body"><?= Ui::empty('users', 'No customers found', $q !== '' ? 'Try a different name or account number.' : 'Create the first customer profile.') ?></div><?php endif; ?>
    <?= Ui::panelEnd() ?>

    <div class="grid grid-2">
      <?= Ui::panel('Needs attention', 'Read-only: approvals are handled by managers', link_btn('transactions.php?status=Pending', 'View pending')) ?>
        <?= Ui::txnTable($s['attention']['rows'], null, true, 'Nothing is waiting on review.') ?>
      <?= Ui::panelEnd() ?>
      <?= Ui::panel('Transactions you recorded', 'Your latest eight', link_btn('transactions.php', 'All transactions')) ?>
        <?= Ui::txnTable($s['recent'], null, false, 'Deposits you record appear here.') ?>
      <?= Ui::panelEnd() ?>
    </div>
    <?php
} else { // admin
    $s = ReportService::adminSummary();
    $roleColors = ['#4F5BFF', '#7C86FF', '#C08A78', '#B2B5CA', '#646BA2'];
    $roleItems = [];
    foreach ($s['roles'] as $i => $r) $roleItems[] = ['name' => $r['label'], 'color' => $roleColors[$i % 5], 'value' => (int)$r['c']];
    View::header('Dashboard', 'Users, security events and system health.');
    ?>
    <div class="grid grid-stats mb-section">
      <?= Ui::statCard('Registered users', number_format($s['users']), 'users') ?>
      <?= Ui::statCard('Failed sign-ins, 24 hours', (string)$s['failed_logins_24h'], 'alert', $s['failed_logins_24h'] ? 'warn' : '') ?>
      <?= Ui::statCard('Locked sign-ins', (string)$s['locked_users'], 'lock', $s['locked_users'] ? 'bad' : '') ?>
      <?= Ui::statCard('Last backup', $s['last_backup'] ? $s['last_backup']['status'] : 'None yet', 'database', $s['last_backup'] ? 'ok' : 'warn',
          $s['last_backup'] ? View::e(Ui::when($s['last_backup']['created_at'])) : '<a href="' . View::e(View::url('backup.php')) . '">Create a backup</a>') ?>
    </div>

    <div class="grid grid-main mb-section">
      <?= Ui::panel('Recent failed sign-ins', 'Latest ten attempts') ?>
        <?php if ($s['recent_failed']): ?>
        <div class="table-responsive"><table class="table table-hover table-cards"><thead><tr><th>Username</th><th>Reason</th><th>When</th><th>IP address</th></tr></thead><tbody>
        <?php foreach ($s['recent_failed'] as $r): ?><tr><td><?= View::e($r['username']) ?></td><td class="small"><?= View::e($r['reason']) ?></td><td class="small"><?= View::e(Ui::when($r['attempted_at'])) ?></td><td class="fig small c-hide"><?= View::e($r['ip_address']) ?></td></tr><?php endforeach; ?>
        </tbody></table></div>
        <?php else: ?><div class="panel-body"><?= Ui::empty('lock', 'No failed sign-ins') ?></div><?php endif; ?>
      <?= Ui::panelEnd() ?>
      <?= Ui::panel('Users by role') ?>
        <div class="panel-body"><?= Ui::chart('role-donut', 'donut', ['items' => $roleItems, 'unit' => 'count', 'centerLabel' => 'users'], 'Donut chart of users by role', 'chart-sm') ?></div>
      <?= Ui::panelEnd() ?>
    </div>

    <div class="grid grid-2 mb-section">
      <?= Ui::panel('Accounts by status') ?>
        <div class="panel-body"><dl class="kv kv-rows"><?php foreach ($s['accounts'] as $r): ?><dt><?= Ui::status($r['status']) ?></dt><dd><?= number_format((int)$r['c']) ?></dd><?php endforeach; ?></dl></div>
      <?= Ui::panelEnd() ?>
      <?= Ui::panel('Transactions by status') ?>
        <div class="panel-body"><dl class="kv kv-rows"><?php foreach ($s['txn_stats'] as $r): ?><dt><?= Ui::status($r['status']) ?></dt><dd><?= number_format((int)$r['c']) ?></dd><?php endforeach; ?></dl></div>
      <?= Ui::panelEnd() ?>
    </div>

    <div class="grid grid-2">
      <?= Ui::panel('Open security alerts') ?>
        <div class="panel-body">
        <?php if ($s['alerts']): ?><ul class="feed"><?php foreach ($s['alerts'] as $a): ?>
          <li><span class="feed-ico"><?= Icon::svg('flag', 'icon-sm') ?></span><div><strong><?= View::e($a['rule_code']) ?> <?= Ui::status($a['severity']) ?></strong><span><?= View::e($a['reason']) ?></span><small><?= View::e(Ui::when($a['created_at'])) ?></small></div></li>
        <?php endforeach; ?></ul>
        <?php else: ?><?= Ui::empty('shield', 'No open alerts') ?><?php endif; ?>
        </div>
      <?= Ui::panelEnd() ?>
      <?= Ui::panel('System activity', 'Audited actions in the last 24 hours') ?>
        <div class="panel-body d-flex flex-wrap gap-2">
          <?php foreach ($s['activity'] as $r): ?><span class="chip"><?= View::e($r['action']) ?> <b class="fig"><?= (int)$r['c'] ?></b></span><?php endforeach; ?>
          <?php if (!$s['activity']): ?><?= Ui::empty('activity', 'No activity in the last 24 hours') ?><?php endif; ?>
        </div>
      <?= Ui::panelEnd() ?>
    </div>
    <?php
}
View::footer();
