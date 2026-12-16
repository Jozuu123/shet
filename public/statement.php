<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';

$u = Rbac::requireLogin();
Rbac::require($u['role'] === 'customer' ? 'accounts.own' : 'accounts.view_all');
$accountId = Request::int('account');
$a = AccountService::authorize($accountId, $u);

// Viewing is a GET; recording a generated statement (DB row + audit entry) is a CSRF-checked POST.
$save = Request::isPost();
$read = fn(string $k, string $d): string => $save ? Request::post($k, $d) : Request::get($k, $d);
$from = $read('from', Clock::now()->modify('first day of this month')->format('Y-m-d'));
$to = $read('to', Clock::today());
try {
    $from = Validator::date($from, 'Start date') ?? Clock::today();
    $to = Validator::date($to, 'End date') ?? Clock::today();
    $s = ReportService::statement($accountId, $from, $to, $save ? $u['id'] : null);
    if ($save) View::redirect('statement.php?' . http_build_query(['account' => $accountId, 'from' => $from, 'to' => $to]));
} catch (DomainError $e) {
    Session::flash('danger', $e->getMessage());
    View::redirect('statement.php?account=' . $accountId);
}

View::header('Statement', $a['account_number'] . ', ' . $a['type_name']);
?>
<form class="card filters-card mb-section d-print-none" method="post" action="<?= View::e(View::url('statement.php?account=' . (int)$accountId)) ?>" aria-label="Statement period">
  <?= Csrf::field() ?>
  <div class="filters">
    <div><label class="form-label" for="from">From</label><input class="form-control" type="date" id="from" name="from" value="<?= View::e($from) ?>"></div>
    <div><label class="form-label" for="to">To</label><input class="form-control" type="date" id="to" name="to" value="<?= View::e($to) ?>"></div>
    <div><button class="btn btn-primary w-100" type="submit"><?= Icon::svg('file', 'icon-sm') ?>Generate</button></div>
    <div><button class="btn btn-secondary w-100" type="button" data-print><?= Icon::svg('printer', 'icon-sm') ?>Print</button></div>
  </div>
</form>
<section class="card statement">
  <div class="panel-body">
  <div class="d-flex flex-wrap justify-content-between gap-3 mb-4">
    <div><h2 class="h4 mb-1">Account statement</h2><div class="text-muted small">SECUREBANK, a simulated banking institution</div></div>
    <div class="text-end small"><div><strong><?= View::e($s['account']['customer_name']) ?></strong></div>
      <div class="fig"><?= View::e($s['account']['account_number']) ?>, <?= View::e($s['account']['type_name']) ?></div>
      <div><?= View::e((new DateTimeImmutable($from))->format('j M Y')) ?> to <?= View::e((new DateTimeImmutable($to))->format('j M Y')) ?></div></div>
  </div>
  <div class="grid grid-stats mb-4 stmt-sum">
    <div><div class="small text-muted">Opening balance</div><div class="stat-value"><?= View::e(Money::format($s['opening'])) ?></div></div>
    <div><div class="small text-muted">Total credits</div><div class="stat-value text-ok">+<?= View::e(Money::format($s['credits'])) ?></div></div>
    <div><div class="small text-muted">Total debits</div><div class="stat-value">−<?= View::e(Money::format($s['debits'])) ?></div></div>
    <div><div class="small text-muted">Closing balance</div><div class="stat-value"><?= View::e(Money::format($s['closing'])) ?></div></div>
  </div>
  </div>
  <?php if ($s['lines']): ?>
  <div class="table-responsive"><table class="table table-cards">
    <thead><tr><th>Date</th><th>Reference</th><th>Description</th><th class="text-end">Debit</th><th class="text-end">Credit</th><th class="text-end">Balance</th></tr></thead><tbody>
    <?php foreach ($s['lines'] as $l): ?>
      <tr><td class="small"><?= View::e($l['processed_at']) ?></td><td class="fig small c-right"><?= View::e($l['reference_no']) ?></td>
        <td class="small"><?= View::e(ucfirst($l['txn_type']) . ($l['description'] ? ': ' . $l['description'] : '') . ($l['status'] === 'Reversed' ? ' (later reversed)' : '')) ?></td>
        <td class="text-end"><?= $l['debit'] !== '0.00' ? View::money($l['debit']) : '' ?></td><td class="text-end"><?= $l['credit'] !== '0.00' ? '<span class="amt in">' . View::e(Money::format($l['credit'])) . '</span>' : '' ?></td>
        <td class="text-end c-right"><?= View::money($l['running']) ?></td></tr>
    <?php endforeach; ?>
  </tbody></table></div>
  <?php else: ?><div class="panel-body"><?= Ui::empty('file', 'No processed transactions in this period', 'Pick a wider date range.') ?></div><?php endif; ?>
  <div class="panel-body small text-muted">Generated <?= View::e(Clock::sql()) ?>. Simulation only; no real funds.</div>
</section>
<?php View::footer();
