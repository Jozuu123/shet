<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';

$u = Rbac::require('fraud.review');

if (Request::isPost()) {
    try {
        FraudService::review(Request::int('id', 0, 'post'), Request::post('decision'), Request::post('note'), $u);
        Session::flash('success', 'Alert reviewed.');
    } catch (DomainError $e) {
        Session::flash('danger', $e->getMessage());
    }
    View::redirect('fraud.php?status=' . urlencode(Request::get('status', 'open')));
}

$status = Request::get('status', 'open');
if (!in_array($status, ['open', 'confirmed', 'dismissed', 'all'], true)) $status = 'open';
$sql = 'SELECT f.*, t.reference_no, t.status AS txn_status, a.account_number, us.username, r.full_name AS reviewer
        FROM fraud_alerts f LEFT JOIN transactions t ON t.id = f.transaction_id LEFT JOIN bank_accounts a ON a.id = f.account_id
        LEFT JOIN users us ON us.id = f.user_id LEFT JOIN users r ON r.id = f.reviewed_by';
$rows = $status === 'all' ? Db::all("$sql ORDER BY f.id DESC LIMIT 300") : Db::all("$sql WHERE f.review_status = ? ORDER BY f.id DESC LIMIT 300", [$status]);
$counts = Db::all('SELECT rule_code, severity, COUNT(*) c FROM fraud_alerts GROUP BY rule_code, severity ORDER BY c DESC');
$open = (int)Db::value("SELECT COUNT(*) FROM fraud_alerts WHERE review_status = 'open'");
View::header('Fraud monitor', 'Review suspicious activity. Blocked transactions stay blocked.');
?>
<div class="grid grid-main mb-section">
  <?= Ui::panel('Alerts by rule', 'All time') ?>
    <div class="panel-body d-flex flex-wrap gap-2">
      <?php foreach ($counts as $c): ?><span class="chip"><?= Ui::status($c['severity']) ?> <?= View::e($c['rule_code']) ?> <b class="fig"><?= (int)$c['c'] ?></b></span><?php endforeach; ?>
      <?php if (!$counts): ?><?= Ui::empty('radar', 'No alerts recorded') ?><?php endif; ?>
    </div>
  <?= Ui::panelEnd() ?>
  <?= Ui::panel('Detection rules', 'Fixed in code; not editable from the app') ?>
    <div class="panel-body small">
      <p class="mb-2"><?= Ui::status('block') ?> Amount of <?= View::e(Money::format(Settings::money('fraud_block_amount', '300000.00'))) ?> or more; locked or inactive accounts; <?= Settings::int('fraud_velocity_block_count', 6) ?>+ transactions in <?= Settings::int('fraud_velocity_window_minutes', 10) ?> minutes.</p>
      <p class="mb-0"><?= Ui::status('flag') ?> Rapid transactions; draining <?= Settings::int('fraud_drain_ratio_percent', 90) ?>%+ of a balance; large debits after failed sign-ins or from a new device; repeated failed sign-ins; unusual sign-in IP or browser.</p>
    </div>
  <?= Ui::panelEnd() ?>
</div>
<nav class="seg" aria-label="Filter by review status">
  <?php foreach (['open' => 'Open (' . $open . ')', 'confirmed' => 'Confirmed', 'dismissed' => 'Dismissed', 'all' => 'All'] as $k => $l): ?>
    <a class="<?= $status === $k ? 'active' : '' ?>" href="<?= View::e(View::url('fraud.php?status=' . $k)) ?>"<?= $status === $k ? ' aria-current="page"' : '' ?>><?= View::e($l) ?></a>
  <?php endforeach; ?>
</nav>
<?php if (!$rows): ?><section class="card"><?= Ui::empty('shield', 'No alerts here', $status === 'open' ? 'Nothing is waiting for review.' : 'Try another filter.') ?></section><?php endif; ?>
<div class="review-list">
<?php foreach ($rows as $f): ?>
  <article class="card review<?= $f['review_status'] === 'open' ? ' flagged' : '' ?>">
    <div>
      <div class="review-top"><strong class="text-body"><?= View::e($f['rule_code']) ?></strong> <?= Ui::status($f['severity']) ?> <?= Ui::status($f['review_status']) ?></div>
      <div class="review-meta">
        <div><span>Detected</span><b><?= View::e(Ui::when($f['created_at'])) ?></b></div>
        <div><span>Transaction</span><?php if ($f['transaction_id']): ?><a class="ref" href="<?= View::e(View::url('transaction.php?id=' . (int)$f['transaction_id'])) ?>"><?= View::e($f['reference_no']) ?></a> <?= Ui::status($f['txn_status']) ?><?php else: ?><b>—</b><?php endif; ?></div>
        <div><span>Account</span><b class="fig"><?= View::e($f['account_number'] ?? '—') ?></b></div>
        <div><span>User</span><b><?= View::e($f['username'] ?? '—') ?></b></div>
      </div>
      <p class="review-reason"><?= View::e($f['reason']) ?></p>
      <?php if ($f['review_status'] !== 'open'): ?><p class="small text-muted mb-0">Reviewed by <?= View::e($f['reviewer'] ?? '—') ?><?= $f['review_note'] ? ': ' . View::e($f['review_note']) : '' ?></p><?php endif; ?>
    </div>
    <?php if ($f['review_status'] === 'open'): ?>
    <form method="post" class="needs-validation review-actions review-form" novalidate><?= Csrf::field() ?><input type="hidden" name="id" value="<?= (int)$f['id'] ?>">
      <label class="visually-hidden" for="note-<?= (int)$f['id'] ?>">Review note</label>
      <input class="form-control form-control-sm" id="note-<?= (int)$f['id'] ?>" name="note" required maxlength="255" placeholder="Review note (required)">
      <button class="btn btn-sm btn-danger-soft" name="decision" value="confirmed" type="submit"><?= Icon::svg('alert', 'icon-sm') ?>Confirm fraud</button>
      <button class="btn btn-sm btn-secondary" name="decision" value="dismissed" type="submit"><?= Icon::svg('check', 'icon-sm') ?>Dismiss</button>
    </form>
    <?php endif; ?>
  </article>
<?php endforeach; ?>
</div>
<p class="small text-muted mt-3">Reviewing an alert never releases a blocked transaction. Blocked is final.</p>
<?php View::footer();
