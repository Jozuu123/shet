<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';

$u = Rbac::require('reports.view');
$from = Request::get('from', Clock::now()->modify('-29 days')->format('Y-m-d'));
$to = Request::get('to', Clock::today());
try {
    $from = Validator::date($from, 'From') ?? Clock::today();
    $to = Validator::date($to, 'To') ?? Clock::today();
} catch (DomainError $e) {
    $from = Clock::now()->modify('-29 days')->format('Y-m-d'); $to = Clock::today();
}
$start = $from . ' 00:00:00';
$end = (new DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d') . ' 00:00:00';
$byType = Db::all('SELECT txn_type, status, COUNT(*) c, COALESCE(SUM(amount),0) s, COALESCE(SUM(fee),0) fees FROM transactions WHERE created_at >= ? AND created_at < ? GROUP BY txn_type, status ORDER BY txn_type, status', [$start, $end]);
$daily = Db::all("SELECT DATE(created_at) d, COUNT(*) c, COALESCE(SUM(CASE WHEN status='Completed' THEN amount END),0) s FROM transactions WHERE created_at >= ? AND created_at < ? GROUP BY DATE(created_at) ORDER BY d", [$start, $end]);
$fraud = Db::all('SELECT rule_code, severity, review_status, COUNT(*) c FROM fraud_alerts WHERE created_at >= ? AND created_at < ? GROUP BY rule_code, severity, review_status ORDER BY c DESC', [$start, $end]);
$approvals = Db::all('SELECT u.full_name, a.decision, COUNT(*) c FROM transaction_approvals a JOIN users u ON u.id = a.manager_id WHERE a.decided_at >= ? AND a.decided_at < ? GROUP BY u.full_name, a.decision', [$start, $end]);
$top = Db::all("SELECT a.account_number, c.full_name, a.balance FROM bank_accounts a JOIN customers c ON c.id = a.customer_id WHERE a.status <> 'Closed' ORDER BY a.balance DESC LIMIT 10");
$emp = ReportService::employeeActivity(max(1, (int)((new DateTimeImmutable($to))->diff(new DateTimeImmutable($from))->days) + 1));
$totals = Db::one("SELECT COUNT(*) c, COALESCE(SUM(balance),0) s FROM bank_accounts WHERE status <> 'Closed'");

// Daily bar chart over the selected period (capped at 92 days for legibility), from the same query as the table.
$byDay = array_column($daily, null, 'd');
$labels = []; $vols = []; $counts = [];
$cur = new DateTimeImmutable($from); $last = new DateTimeImmutable($to);
if ($last->diff($cur)->days > 91) $cur = $last->modify('-91 days');
for (; $cur <= $last; $cur = $cur->modify('+1 day')) {
    $d = $cur->format('Y-m-d');
    $labels[] = $cur->format('j M');
    $vols[] = isset($byDay[$d]) ? bcadd($byDay[$d]['s'], '0', 2) : '0.00';
}
$typeAmt = [];
foreach ($byType as $r) if ($r['status'] === 'Completed') $typeAmt[$r['txn_type']] = bcadd($typeAmt[$r['txn_type']] ?? '0', $r['s'], 2);
View::header('Reports', 'Activity, risk and staff performance for a chosen period.');
?>
<form class="card filters-card mb-section d-print-none" method="get" aria-label="Report period">
  <div class="filters">
    <div><label class="form-label" for="from">From</label><input class="form-control" type="date" id="from" name="from" value="<?= View::e($from) ?>"></div>
    <div><label class="form-label" for="to">To</label><input class="form-control" type="date" id="to" name="to" value="<?= View::e($to) ?>"></div>
    <div><button class="btn btn-primary w-100" type="submit"><?= Icon::svg('chart', 'icon-sm') ?>Run report</button></div>
    <div><button class="btn btn-secondary w-100" type="button" data-print><?= Icon::svg('printer', 'icon-sm') ?>Print</button></div>
  </div>
</form>
<div class="grid grid-stats mb-section">
  <?= Ui::statCard('Open accounts', number_format((int)$totals['c']), 'bank') ?>
  <?= Ui::statCard('Held in open accounts', Money::format(bcadd($totals['s'], '0', 2)), 'wallet') ?>
  <?= Ui::statCard('Transactions in period', number_format(array_sum(array_map(fn($r) => (int)$r['c'], $daily))), 'receipt', '', View::e((new DateTimeImmutable($from))->format('j M Y') . ' to ' . (new DateTimeImmutable($to))->format('j M Y'))) ?>
  <?= Ui::statCard('Fraud alerts in period', number_format(array_sum(array_map(fn($r) => (int)$r['c'], $fraud))), 'flag', $fraud ? 'warn' : '') ?>
</div>
<div class="grid grid-main mb-section">
  <?= Ui::panel('Completed volume by day', 'Sum of completed transaction amounts') ?>
    <div class="panel-body"><?= Ui::chart('rep-daily', 'bar', ['labels' => $labels, 'series' => [['name' => 'Completed volume', 'color' => '#4F5BFF', 'values' => $vols]], 'unit' => 'money'], 'Bar chart of completed volume per day for the selected period') ?></div>
  <?= Ui::panelEnd() ?>
  <?= Ui::panel('Completed amounts by type') ?>
    <div class="panel-body"><?= Ui::chart('rep-type', 'donut', ReportService::typeDonut($typeAmt), 'Donut chart of completed amounts by type', 'chart-sm') ?></div>
  <?= Ui::panelEnd() ?>
</div>
<?= Ui::panel('Transactions by type and status', '', '', 'mb-section') ?>
  <?php if ($byType): ?>
  <div class="table-responsive"><table class="table table-hover table-cards"><thead><tr><th>Type</th><th>Status</th><th class="text-end">Count</th><th class="text-end">Amount</th><th class="text-end">Fees</th></tr></thead><tbody>
  <?php foreach ($byType as $r): ?><tr><td><?= View::e(ucfirst($r['txn_type'])) ?></td><td><?= Ui::status($r['status']) ?></td><td class="text-end fig"><?= (int)$r['c'] ?></td><td class="text-end c-right"><?= View::money(bcadd($r['s'], '0', 2)) ?></td><td class="text-end c-hide"><?= View::money(bcadd($r['fees'], '0', 2)) ?></td></tr><?php endforeach; ?>
  </tbody></table></div>
  <?php else: ?><div class="panel-body"><?= Ui::empty('receipt', 'No transactions in this period') ?></div><?php endif; ?>
<?= Ui::panelEnd() ?>
<div class="grid grid-2">
  <?= Ui::panel('Suspicious activity') ?>
    <div class="panel-body"><?php if ($fraud): ?><dl class="kv kv-rows"><?php foreach ($fraud as $r): ?><dt><?= View::e($r['rule_code']) ?> <?= Ui::status($r['severity']) ?> <?= Ui::status($r['review_status']) ?></dt><dd><?= (int)$r['c'] ?></dd><?php endforeach; ?></dl>
    <?php else: ?><?= Ui::empty('shield', 'No alerts in this period') ?><?php endif; ?></div>
  <?= Ui::panelEnd() ?>
  <?= Ui::panel('Approval decisions by manager') ?>
    <div class="panel-body"><?php if ($approvals): ?><dl class="kv kv-rows"><?php foreach ($approvals as $r): ?><dt><?= View::e($r['full_name']) ?> <?= Ui::status($r['decision']) ?></dt><dd><?= (int)$r['c'] ?></dd><?php endforeach; ?></dl>
    <?php else: ?><?= Ui::empty('approve', 'No decisions in this period') ?><?php endif; ?></div>
  <?= Ui::panelEnd() ?>
  <?= Ui::panel('Staff activity', 'Audited actions in the period') ?>
    <div class="panel-body"><dl class="kv kv-rows"><?php foreach ($emp as $r): ?><dt><?= View::e($r['full_name']) ?> <span class="text-muted small"><?= View::e(ucfirst($r['role'])) ?></span></dt><dd><?= (int)$r['actions'] ?></dd><?php endforeach; ?></dl></div>
  <?= Ui::panelEnd() ?>
  <?= Ui::panel('Largest balances', 'Top ten open accounts') ?>
    <div class="panel-body"><dl class="kv kv-rows"><?php foreach ($top as $r): ?><dt><span class="fig"><?= View::e($r['account_number']) ?></span> <span class="text-muted small"><?= View::e($r['full_name']) ?></span></dt><dd><?= View::e(Money::format($r['balance'])) ?></dd><?php endforeach; ?></dl></div>
  <?= Ui::panelEnd() ?>
</div>
<?php View::footer();
