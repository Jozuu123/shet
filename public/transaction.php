<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';

$u = Rbac::requireLogin();
Rbac::require($u['role'] === 'customer' ? 'accounts.own' : 'txn.view_all');
$id = Request::int('id');
$t = TransactionService::authorizeView($id, $u);

if (Request::isPost()) {
    try {
        $action = Request::post('action');
        if ($action === 'cancel') {
            TransactionService::cancel($id, $u);
            Session::flash('success', 'Transaction cancelled.');
        } elseif ($action === 'reverse') {
            Rbac::require('txn.reverse');
            $r = TransactionService::reverse($id, Request::post('reason'), $u);
            Session::flash('success', 'Reversal recorded as ' . $r['reference_no'] . '.');
        } else {
            throw new AccessDenied('transaction action');
        }
    } catch (DomainError $e) {
        Session::flash('danger', $e->getMessage());
    }
    View::redirect('transaction.php?id=' . $id);
}

$approvals = Db::all('SELECT a.*, u.full_name FROM transaction_approvals a JOIN users u ON u.id = a.manager_id WHERE a.transaction_id = ? ORDER BY a.id', [$id]);
$alerts = Db::all('SELECT * FROM fraud_alerts WHERE transaction_id = ? ORDER BY id', [$id]);
$rev = Db::one('SELECT r.*, o.reference_no AS orig_ref, n.reference_no AS rev_ref FROM transaction_reversals r JOIN transactions o ON o.id = r.original_transaction_id
                JOIN transactions n ON n.id = r.reversal_transaction_id WHERE r.original_transaction_id = ? OR r.reversal_transaction_id = ?', [$id, $id]);
View::header('Transaction details', $t['reference_no']);
$steps = [['Submitted', $t['created_at'], 'ok']];
if ($approvals) foreach ($approvals as $a) $steps[] = [ucfirst($a['decision']) . ' by ' . $a['full_name'], $a['decided_at'], $a['decision'] === 'approved' ? 'ok' : 'bad'];
elseif ($t['status'] === 'Pending') $steps[] = ['Waiting for a manager', null, 'warn'];
if ($t['processed_at'] && in_array($t['status'], ['Completed', 'Reversed'], true)) $steps[] = ['Completed', $t['processed_at'], 'ok'];
if (in_array($t['status'], ['Blocked', 'Failed', 'Cancelled', 'Rejected'], true) && !$approvals) $steps[] = [$t['status'], $t['processed_at'], 'bad'];
?>
<div class="grid grid-main">
  <div class="stack">
    <section class="card txn-hero">
      <div class="d-flex flex-wrap justify-content-between gap-2 align-items-start">
        <div><div class="small text-muted"><?= View::e(ucfirst($t['txn_type'])) ?></div><div class="confirm-amount fig"><?= View::e(Money::format($t['amount'])) ?></div></div>
        <?= Ui::status($t['status']) ?>
      </div>
      <?php if ($t['status_reason']): ?><p class="review-reason mb-0"><?= Icon::svg('info', 'icon-sm') ?> <?= View::e($t['status_reason']) ?></p><?php endif; ?>
    </section>
    <?= Ui::panel('Details') ?>
      <div class="panel-body"><dl class="kv">
        <dt>Reference</dt><dd class="fig"><?= View::e($t['reference_no']) ?></dd>
        <dt>Fee</dt><dd><?= View::money($t['fee']) ?></dd>
        <dt>From</dt><dd class="fig"><?= View::e($t['from_number'] ?? '—') ?></dd>
        <dt>To</dt><dd class="fig"><?= View::e($t['to_number'] ?? '—') ?></dd>
        <dt>Initiated by</dt><dd><?= View::e($t['initiated_by_name']) ?> <span class="text-muted">(<?= View::e($t['channel']) ?>)</span></dd>
        <dt>Created</dt><dd><?= View::e($t['created_at']) ?></dd>
        <dt>Processed</dt><dd><?= View::e($t['processed_at'] ?? '—') ?></dd>
        <?php if ($t['description']): ?><dt>Note</dt><dd><?= View::e($t['description']) ?></dd><?php endif; ?>
      </dl></div>
    <?= Ui::panelEnd() ?>
    <?php if ($rev): ?><div class="alert alert-info"><?= Icon::svg('undo') ?><span><?= View::e($rev['orig_ref']) ?> was reversed by <?= View::e($rev['rev_ref']) ?>: <?= View::e($rev['reason']) ?></span></div><?php endif; ?>
  </div>
  <div class="stack">
    <?= Ui::panel('Timeline') ?>
      <div class="panel-body"><ol class="timeline">
        <?php foreach ($steps as [$label, $at, $tone]): ?><li class="tl-<?= $tone ?>"><strong><?= View::e($label) ?></strong><small><?= View::e($at ? Ui::when($at) : 'Not yet') ?></small></li><?php endforeach; ?>
      </ol>
      <?php foreach ($approvals as $a): if ($a['remarks']): ?><p class="small mb-0">Remarks: <?= View::e($a['remarks']) ?></p><?php endif; endforeach; ?>
      </div>
    <?= Ui::panelEnd() ?>
    <?php if ($u['role'] === 'customer' && (int)$t['initiated_by'] === $u['id'] && in_array($t['status'], ['Pending', 'Completed'], true)): ?>
    <?= Ui::panel('Cancel this transaction', 'Only pending transactions can be cancelled. Completed ones can only be corrected by the bank.') ?>
      <div class="panel-body"><form method="post"><?= Csrf::field() ?><input type="hidden" name="action" value="cancel">
        <button class="btn btn-danger-soft btn-sm" type="submit" data-confirm="If it is still pending it will be cancelled and no money moves." data-confirm-title="Cancel <?= View::e($t['reference_no']) ?>?" data-confirm-ok="Request cancellation"><?= Icon::svg('xCircle', 'icon-sm') ?>Request cancellation</button></form></div>
    <?= Ui::panelEnd() ?>
    <?php endif; ?>
    <?php if (Rbac::can('txn.reverse') && $t['status'] === 'Completed' && $t['txn_type'] !== 'reversal'): ?>
    <?= Ui::panel('Reverse transaction', 'Creates a linked correcting entry. The original stays on record.') ?>
      <div class="panel-body"><form method="post" class="needs-validation" novalidate><?= Csrf::field() ?><input type="hidden" name="action" value="reverse">
        <label class="form-label" for="reason">Reason for correction</label>
        <input class="form-control mb-2" id="reason" name="reason" required maxlength="255"><div class="invalid-feedback">A reason is required.</div>
        <button class="btn btn-secondary btn-sm" type="submit" data-confirm="A reversal moves the money back and is recorded in the audit trail." data-confirm-title="Reverse <?= View::e($t['reference_no']) ?>?" data-confirm-ok="Record reversal"><?= Icon::svg('undo', 'icon-sm') ?>Record reversal</button></form></div>
    <?= Ui::panelEnd() ?>
    <?php endif; ?>
    <?php if ($alerts): ?>
    <?= Ui::panel('Fraud detection') ?>
      <div class="panel-body"><ul class="feed">
      <?php foreach ($alerts as $a): ?><li><span class="feed-ico"><?= Icon::svg('flag', 'icon-sm') ?></span><div><strong><?= View::e($a['rule_code']) ?> <?= Ui::status($a['severity']) ?> <?= Ui::status($a['review_status']) ?></strong><span><?= View::e($a['reason']) ?></span></div></li><?php endforeach; ?>
      </ul></div>
    <?= Ui::panelEnd() ?>
    <?php endif; ?>
  </div>
</div>
<?php View::footer();
