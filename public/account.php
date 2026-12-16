<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';

$u = Rbac::requireLogin();
Rbac::require($u['role'] === 'customer' ? 'accounts.own' : 'accounts.view_all');
$id = Request::int('id');
$a = AccountService::authorize($id, $u); // ownership guard (acceptance #1)

if (Request::isPost()) {
    try {
        $action = Request::post('action');
        if ($action === 'close' && $u['role'] === 'customer') {
            $r = AccountService::requestClosure($id, $u);
            Session::flash($r['closed'] ? 'success' : 'warning', ($r['closed'] ? 'Account closed. ' : 'Closure not possible. ') . $r['explanation']);
        } elseif ($action === 'status' && Rbac::can('accounts.maintain')) {
            AccountService::setStatus($id, Request::post('status'), Request::post('reason'), $u['id']);
            Session::flash('success', 'Account status updated.');
        } else {
            throw new AccessDenied('account action');
        }
    } catch (DomainError $e) {
        Session::flash('danger', $e->getMessage());
    }
    View::redirect('account.php?id=' . $id);
}

$blockers = AccountService::closureCheck($id);
$requests = Db::all('SELECT * FROM account_closure_requests WHERE account_id = ? ORDER BY id DESC LIMIT 5', [$id]);
$recent = ReportService::history(['account_ids' => [$id]], 10);
$mine = $u['role'] === 'customer' ? [(int)$a['id']] : null;
View::header('Account ' . Ui::mask($a['account_number']), $a['type_name'] . ' account owned by ' . $a['customer_name']);
?>
<div class="grid grid-hero mb-section">
  <section class="balance-card" aria-label="Account balance">
    <div class="d-flex flex-wrap justify-content-between gap-2 align-items-start">
      <div class="greeting"><?= View::e($a['type_name']) ?> account<strong class="fig"><?= View::e($a['account_number']) ?></strong></div>
      <?= Ui::status($a['status']) ?>
    </div>
    <div>
      <div class="balance-label">Available balance</div>
      <div class="balance-amount fig" data-balance="<?= View::e($a['balance']) ?>"><?= View::e(Money::format($a['balance'])) ?></div>
    </div>
    <div class="balance-actions">
      <?php if ($u['role'] === 'customer' && $a['status'] === 'Active'): ?>
        <a class="btn btn-on-card" href="<?= View::e(View::url('transact.php?type=deposit')) ?>"><?= Icon::svg('deposit', 'icon-sm') ?>Deposit</a>
        <a class="btn btn-ghost-light" href="<?= View::e(View::url('transact.php?type=transfer')) ?>"><?= Icon::svg('send', 'icon-sm') ?>Transfer</a>
      <?php elseif (Rbac::can('txn.deposit_any') && $a['status'] === 'Active'): ?>
        <a class="btn btn-on-card" href="<?= View::e(View::url('transact.php?account=' . $a['account_number'])) ?>"><?= Icon::svg('deposit', 'icon-sm') ?>Record deposit</a>
        <?php if (Rbac::can('txn.withdraw_any')): ?><a class="btn btn-ghost-light" href="<?= View::e(View::url('transact.php?type=withdrawal&account=' . $a['account_number'])) ?>"><?= Icon::svg('withdraw', 'icon-sm') ?>Withdraw</a><?php endif; ?>
        <?php if (Rbac::can('txn.transfer_any')): ?><a class="btn btn-ghost-light" href="<?= View::e(View::url('transact.php?type=transfer&account=' . $a['account_number'])) ?>"><?= Icon::svg('send', 'icon-sm') ?>Transfer</a><?php endif; ?>
      <?php endif; ?>
      <a class="btn btn-ghost-light" href="<?= View::e(View::url('statement.php?account=' . $id)) ?>"><?= Icon::svg('file', 'icon-sm') ?>Statement</a>
      <a class="btn btn-ghost-light" href="<?= View::e(View::url('transactions.php?account=' . $id)) ?>"><?= Icon::svg('history', 'icon-sm') ?>History</a>
    </div>
  </section>

  <?= Ui::panel('Account details') ?>
    <div class="panel-body">
      <dl class="kv">
        <dt>Account number</dt><dd class="fig"><?= View::e($a['account_number']) ?></dd>
        <dt>Type</dt><dd><?= View::e($a['type_name']) ?></dd>
        <dt>Owner</dt><dd><?php if ($u['role'] !== 'customer'): ?><a href="<?= View::e(View::url('customer.php?id=' . (int)$a['customer_id'])) ?>"><?= View::e($a['customer_name']) ?></a><?php else: ?><?= View::e($a['customer_name']) ?><?php endif; ?> <span class="text-muted fig small"><?= View::e($a['customer_no']) ?></span></dd>
        <dt>Opened</dt><dd><?= View::e((new DateTimeImmutable($a['opened_at']))->format('j M Y')) ?></dd>
        <?php if ($a['closed_at']): ?><dt>Closed</dt><dd><?= View::e((new DateTimeImmutable($a['closed_at']))->format('j M Y')) ?></dd><?php endif; ?>
        <dt>Status</dt><dd><?= Ui::status($a['status']) ?></dd>
      </dl>
    </div>
  <?= Ui::panelEnd() ?>
</div>

<div class="grid grid-main">
  <?= Ui::panel('Recent transactions', 'Latest ten on this account', '<a class="btn btn-link btn-sm" href="' . View::e(View::url('transactions.php?account=' . $id)) . '">Full history</a>') ?>
    <?= Ui::txnTable($recent, $mine, $u['role'] !== 'customer', 'No transactions on this account yet.') ?>
  <?= Ui::panelEnd() ?>

  <div class="stack">
  <?php if ($u['role'] === 'customer' && $a['status'] !== 'Closed'): ?>
    <?= Ui::panel('Close this account', 'Closing is permanent.') ?>
      <div class="panel-body">
      <?php if ($blockers): ?>
        <p class="small mb-2">This account can't be closed yet:</p>
        <ul class="small ps-3"><?php foreach ($blockers as $b): ?><li><?= View::e($b) ?></li><?php endforeach; ?></ul>
      <?php else: ?>
        <p class="small"><?= Ui::status('Verified') ?> Eligible: zero balance, nothing pending and no open investigation.</p>
      <?php endif; ?>
      <form method="post"><?= Csrf::field() ?><input type="hidden" name="action" value="close">
        <button class="btn btn-danger-soft btn-sm" type="submit" data-confirm="If the account is eligible it closes immediately and can't be reopened." data-confirm-title="Close account <?= View::e(Ui::mask($a['account_number'])) ?>?" data-confirm-ok="Close account"><?= Icon::svg('lock', 'icon-sm') ?>Request closure</button></form>
      </div>
    <?= Ui::panelEnd() ?>
  <?php endif; ?>

  <?php if ($requests): ?>
    <?= Ui::panel('Closure requests') ?>
      <div class="panel-body"><ul class="feed">
      <?php foreach ($requests as $r): ?><li><span class="feed-ico"><?= Icon::svg('file', 'icon-sm') ?></span><div><strong><?= Ui::status($r['status']) ?></strong><span><?= View::e($r['explanation']) ?></span><small><?= View::e(Ui::when($r['created_at'])) ?></small></div></li><?php endforeach; ?>
      </ul></div>
    <?= Ui::panelEnd() ?>
  <?php endif; ?>

  <?php if (Rbac::can('accounts.maintain') && $a['status'] !== 'Closed'): ?>
    <?= Ui::panel('Account maintenance', 'Status changes are recorded with your name and reason.') ?>
      <div class="panel-body">
      <form method="post" class="needs-validation row g-2" novalidate><?= Csrf::field() ?><input type="hidden" name="action" value="status">
        <div class="col-12"><label class="form-label" for="st">New status</label><select class="form-select" id="st" name="status"><?= View::options(['Active' => 'Activate', 'Inactive' => 'Deactivate', 'Locked' => 'Lock temporarily'], $a['status']) ?></select></div>
        <div class="col-12"><label class="form-label" for="reason">Reason</label><input class="form-control" id="reason" name="reason" required maxlength="255"><div class="invalid-feedback">A reason is required.</div></div>
        <div class="col-12"><?= Ui::submit('Update status', 'sliders', 'btn-secondary btn-sm') ?></div>
      </form>
      </div>
    <?= Ui::panelEnd() ?>
  <?php endif; ?>
  </div>
</div>
<?php View::footer();
