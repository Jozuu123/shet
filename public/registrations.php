<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';

// Employees review self-registrations; whoever approves one becomes the customer's assigned employee.
$u = Rbac::require('customers.create');

if (Request::isPost()) {
    $id = Request::int('id', 0, 'post');
    try {
        $decision = Request::post('decision');
        if ($decision === 'approve') {
            CustomerService::approveRegistration($id, $u);
            Session::flash('success', 'Registration approved. The customer is now assigned to you and can sign in.');
        } elseif ($decision === 'reject') {
            CustomerService::rejectRegistration($id, Request::post('reason'), $u);
            Session::flash('info', 'Registration rejected. The customer cannot sign in.');
        } else {
            throw new DomainError('Choose Approve or Reject.');
        }
    } catch (DomainError $e) {
        Session::flash('danger', $e->getMessage());
    }
    View::redirect('registrations.php');
}

$rows = CustomerService::pendingRegistrations();
$decided = Db::all("SELECT a.action, a.description, a.created_at, u.full_name FROM audit_logs a LEFT JOIN users u ON u.id = a.actor_user_id
                    WHERE a.action IN ('customer.approve','customer.reject') ORDER BY a.id DESC LIMIT 15");
View::header('Registrations', 'People who opened an account online. Approving one assigns the customer to you.');
?>
<?php if (!$rows): ?>
  <section class="card mb-section"><?= Ui::empty('users', 'No registrations waiting', 'New online registrations appear here for review.') ?></section>
<?php endif; ?>

<div class="review-list mb-section">
<?php foreach ($rows as $r): ?>
  <article class="card review" aria-labelledby="reg-<?= (int)$r['id'] ?>">
    <div>
      <div class="review-top">
        <span class="review-amt" id="reg-<?= (int)$r['id'] ?>"><?= View::e($r['full_name']) ?></span>
        <?= Ui::status('Pending') ?>
      </div>
      <div class="review-meta">
        <div><span>Customer ID</span><b class="fig"><?= View::e($r['customer_no']) ?></b></div>
        <div><span>Username</span><b><?= View::e($r['username']) ?></b></div>
        <div><span>Email</span><b><?= View::e($r['email']) ?></b></div>
        <div><span>Phone</span><b><?= View::e($r['phone'] ?? '—') ?></b></div>
        <div><span>Birth date</span><b><?= View::e($r['birth_date'] ?? '—') ?></b></div>
        <div><span>Address</span><b><?= View::e($r['address'] ?? '—') ?></b></div>
        <div><span>Account</span><b class="fig"><?= View::e($r['account_number'] ?? '—') ?></b> <?= View::e($r['type_name'] ?? '') ?></div>
        <div><span>Registered</span><b><?= View::e(Ui::when($r['created_at'])) ?></b></div>
      </div>
    </div>
    <form method="post" class="review-actions"><?= Csrf::field() ?>
      <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
      <input class="form-control form-control-sm" name="reason" maxlength="255" placeholder="Reason (required to reject)" aria-label="Reason for rejecting <?= View::e($r['full_name']) ?>">
      <button class="btn btn-danger-soft" name="decision" value="reject" type="submit" data-confirm="They won't be able to sign in. Enter a reason first; it is sent to the customer." data-confirm-title="Reject this registration?" data-confirm-ok="Reject"><?= Icon::svg('xCircle', 'icon-sm') ?>Reject</button>
      <button class="btn btn-success" name="decision" value="approve" type="submit" data-confirm="<?= View::e($r['full_name']) ?> will be assigned to you and can sign in right away." data-confirm-title="Approve this registration?" data-confirm-ok="Approve"><?= Icon::svg('check', 'icon-sm') ?>Approve</button>
    </form>
  </article>
<?php endforeach; ?>
</div>

<?= Ui::panel('Recent decisions', 'The latest fifteen approvals and rejections by any employee') ?>
<?php if ($decided): ?>
<div class="table-responsive"><table class="table table-hover table-cards"><thead><tr><th>Decision</th><th>Employee</th><th>Details</th><th>Decided</th></tr></thead><tbody>
  <?php foreach ($decided as $d): ?><tr><td><?= Ui::status($d['action'] === 'customer.approve' ? 'approved' : 'rejected') ?></td><td class="small"><?= View::e($d['full_name'] ?? '—') ?></td>
    <td class="small c-hide"><?= View::e($d['description']) ?></td><td class="small"><?= View::e(Ui::when($d['created_at'])) ?></td></tr><?php endforeach; ?>
</tbody></table></div>
<?php else: ?><div class="panel-body"><?= Ui::empty('history', 'No decisions yet') ?></div><?php endif; ?>
<?= Ui::panelEnd() ?>
<?php View::footer();
