<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';

$u = Rbac::require('txn.approve'); // managers only; employees get 403 (rule 7)

if (Request::isPost()) {
    $id = Request::int('id', 0, 'post');
    try {
        $decision = Request::post('decision');
        if (!in_array($decision, ['approve', 'reject'], true)) throw new DomainError('Choose Approve or Reject.');
        if ($decision === 'approve') {
            $t = ApprovalService::approve($id, $u, Request::post('remarks'));
            Session::flash($t['status'] === 'Completed' ? 'success' : 'warning', "{$t['reference_no']}: {$t['status']}" . ($t['status'] !== 'Completed' ? ' — ' . $t['status_reason'] : ''));
        } else {
            $t = ApprovalService::reject($id, $u, Request::post('remarks'));
            Session::flash('info', "{$t['reference_no']} rejected.");
        }
    } catch (DomainError $e) {
        Session::flash('danger', $e->getMessage());
    }
    View::redirect('approvals.php');
}

$rows = ApprovalService::pending();
$filter = Request::get('show');
if ($filter === 'flagged') $rows = array_values(array_filter($rows, fn($t) => $t['fraud_rules']));
$decided = Db::all('SELECT a.*, t.id AS txn_id, t.reference_no, t.amount, t.txn_type, u.full_name FROM transaction_approvals a JOIN transactions t ON t.id = a.transaction_id
                    JOIN users u ON u.id = a.manager_id ORDER BY a.id DESC LIMIT 15');
$total = '0.00';
foreach ($rows as $t) $total = Money::add($total, $t['amount']);
View::header('Approval center', 'Review high-value and flagged transactions before funds move.');
?>
<div class="toolbar">
  <nav class="seg mb-0" aria-label="Filter">
    <a class="<?= $filter !== 'flagged' ? 'active' : '' ?>" href="<?= View::e(View::url('approvals.php')) ?>">All pending</a>
    <a class="<?= $filter === 'flagged' ? 'active' : '' ?>" href="<?= View::e(View::url('approvals.php?show=flagged')) ?>"><?= Icon::svg('flag', 'icon-sm') ?>Flagged by fraud rules</a>
  </nav>
  <div class="small text-muted"><?= count($rows) ?> waiting, <?= View::e(Money::format($total)) ?> in total</div>
</div>

<?php if (!$rows): ?>
  <section class="card mb-section"><?= Ui::empty('approve', 'No pending transactions', 'High-value and flagged transactions appear here for review.') ?></section>
<?php endif; ?>

<div class="review-list mb-section">
<?php foreach ($rows as $t):
    // Mirrors ApprovalService::guard so the page never offers a decision the server will refuse.
    $self = in_array($u['id'], array_map('intval', array_filter([$t['initiated_by'], $t['from_owner'], $t['to_owner']])), true);
    $acct = $t['txn_type'] === 'deposit' ? [$t['to_number'], $t['to_type']] : [$t['from_number'], $t['from_type']]; ?>
  <article class="card review<?= $t['fraud_rules'] ? ' flagged' : '' ?>" aria-labelledby="ref-<?= (int)$t['id'] ?>">
    <div>
      <div class="review-top">
        <span class="review-amt"><?= View::e(Money::format($t['amount'])) ?></span>
        <?= Ui::status('Pending') ?>
        <?php if ($t['fraud_rules']): ?><span class="status status--warn"><?= Icon::svg('flag', 'icon-sm') ?>Fraud rule: <?= View::e($t['fraud_rules']) ?></span><?php endif; ?>
      </div>
      <div class="review-meta">
        <div><span>Reference</span><a class="ref" id="ref-<?= (int)$t['id'] ?>" href="<?= View::e(View::url('transaction.php?id=' . (int)$t['id'])) ?>"><?= View::e($t['reference_no']) ?></a></div>
        <div><span>Customer</span><b><?= View::e($t['customer_name'] ?? '—') ?></b></div>
        <div><span>Account</span><b class="fig"><?= View::e($acct[0] ?? '—') ?></b> <?= View::e($acct[1] ?? '') ?></div>
        <div><span>Type</span><b><?= View::e(ucfirst($t['txn_type'])) ?></b><?= $t['txn_type'] === 'transfer' ? ' to <b class="fig">' . View::e($t['to_number']) . '</b>' : '' ?></div>
        <div><span>Submitted</span><b><?= View::e(Ui::when($t['created_at'])) ?></b> by <?= View::e($t['initiated_by_name']) ?></div>
      </div>
      <p class="review-reason"><?= Icon::svg('info', 'icon-sm') ?> <?= View::e($t['status_reason']) ?></p>
    </div>
    <template class="review-detail">
      <div class="confirm-sum"><div class="small"><?= View::e(ucfirst($t['txn_type'])) ?> <?= View::e($t['reference_no']) ?></div><div class="confirm-amount fig"><?= View::e(Money::format($t['amount'])) ?></div></div>
      <dl class="kv">
        <dt>Customer</dt><dd><?= View::e($t['customer_name'] ?? '—') ?></dd>
        <dt>From</dt><dd class="fig"><?= View::e($t['from_number'] ?? '—') ?></dd>
        <dt>To</dt><dd class="fig"><?= View::e($t['to_number'] ?? '—') ?></dd>
        <dt>Fee</dt><dd><?= View::e(Money::format($t['fee'])) ?></dd>
        <dt>Submitted</dt><dd><?= View::e($t['created_at']) ?> by <?= View::e($t['initiated_by_name']) ?></dd>
        <dt>Review reason</dt><dd><?= View::e($t['status_reason']) ?></dd>
        <?php if ($t['fraud_rules']): ?><dt>Fraud rules</dt><dd><?= View::e($t['fraud_rules']) ?></dd><?php endif; ?>
        <?php if ($t['description']): ?><dt>Note</dt><dd><?= View::e($t['description']) ?></dd><?php endif; ?>
      </dl>
    </template>
    <?php if ($self): ?>
      <div class="review-actions"><span class="status status--neutral"><?= Icon::svg('lock', 'icon-sm') ?>This is your own transaction, so another manager must decide it</span></div>
    <?php else: ?>
    <form method="post" class="review-actions"><?= Csrf::field() ?>
      <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
      <input class="form-control form-control-sm nojs-only" name="remarks" maxlength="255" placeholder="Remarks (required to reject)" aria-label="Remarks">
      <button class="btn btn-danger-soft" name="decision" value="reject" type="submit" data-approval="reject"><?= Icon::svg('xCircle', 'icon-sm') ?>Reject</button>
      <button class="btn btn-success" name="decision" value="approve" type="submit" data-approval="approve"><?= Icon::svg('check', 'icon-sm') ?>Approve</button>
    </form>
    <?php endif; ?>
  </article>
<?php endforeach; ?>
</div>

<?= Ui::panel('Recent decisions', 'The latest fifteen approvals and rejections') ?>
<?php if ($decided): ?>
<div class="table-responsive"><table class="table table-hover table-cards"><thead><tr><th>Reference</th><th>Type</th><th class="text-end">Amount</th><th>Decision</th><th>Manager</th><th>Remarks</th><th>Decided</th></tr></thead><tbody>
  <?php foreach ($decided as $d): ?><tr><td class="c-right"><a class="ref" href="<?= View::e(View::url('transaction.php?id=' . (int)$d['txn_id'])) ?>"><?= View::e($d['reference_no']) ?></a></td><td><?= View::e(ucfirst($d['txn_type'])) ?></td>
    <td class="text-end c-right"><?= View::money($d['amount']) ?></td><td><?= Ui::status($d['decision']) ?></td><td class="small"><?= View::e($d['full_name']) ?></td><td class="small c-hide"><?= View::e($d['remarks'] ?? '') ?></td><td class="small"><?= View::e(Ui::when($d['decided_at'])) ?></td></tr><?php endforeach; ?>
</tbody></table></div>
<?php else: ?><div class="panel-body"><?= Ui::empty('history', 'No decisions yet') ?></div><?php endif; ?>
<?= Ui::panelEnd() ?>
<?php View::footer();
