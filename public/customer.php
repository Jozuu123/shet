<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';

$u = Rbac::require('customers.view');
$id = Request::int('id');
$c = CustomerService::find($id);
if (!$c) { Session::flash('warning', 'Customer not found.'); View::redirect('customers.php'); }
CustomerService::assertAssigned($u, $c['assigned_employee_id'], 'customer', $id); // employees: assigned customers only

if (Request::isPost()) {
    try {
        if (Request::post('action') === 'update') {
            CustomerService::update($id, $_POST, $u);
            Session::flash('success', 'Customer information updated.');
        } elseif (Request::post('action') === 'open') {
            Rbac::require('accounts.maintain');
            $a = AccountService::open($id, Request::post('account_type') === '2' ? 2 : 1, $u['id']);
            Session::flash('success', "Account {$a['account_number']} opened with a zero balance.");
        } elseif (Request::post('action') === 'assign') {
            Rbac::require('employees.monitor');
            CustomerService::assign($id, Request::int('employee_id'), $u);
            Session::flash('success', 'Customer reassigned.');
        }
    } catch (DomainError $e) {
        Session::flash('danger', $e->getMessage());
    }
    View::redirect('customer.php?id=' . $id);
}

$accounts = AccountService::forCustomerUser((int)$c['user_id']);
View::header($c['full_name'], 'Customer ' . $c['customer_no']);
?>
<div class="grid grid-main">
  <?= Ui::panel('Accounts', count($accounts) . ' on file', Rbac::can('accounts.maintain')
      ? '<form method="post" class="d-flex gap-2">' . Csrf::field() . '<input type="hidden" name="action" value="open"><select class="form-select form-select-sm" name="account_type" aria-label="Account type">' . View::options(['1' => 'Savings', '2' => 'Checking'], '1') . '</select>' . Ui::submit('Open account', 'plus', 'btn-secondary btn-sm text-nowrap') . '</form>' : '') ?>
    <div class="panel-body">
      <?php if ($accounts): ?><div class="acct-list"><?php foreach ($accounts as $a) echo Ui::accountCard($a); ?></div>
      <?php else: ?><?= Ui::empty('wallet', 'No accounts') ?><?php endif; ?>
    </div>
  <?= Ui::panelEnd() ?>

  <?= Ui::panel('Customer information', Rbac::can('customers.update') ? 'Changes are recorded under your name.' : '') ?>
    <div class="panel-body">
    <dl class="kv mb-3">
      <dt>Username</dt><dd><?= View::e($c['username']) ?></dd>
      <dt>Sign-in</dt><dd><?= Ui::status($c['user_status']) ?></dd>
      <dt>Assigned to</dt><dd><?= View::e($c['employee_name'] ?? 'Unassigned') ?></dd>
    </dl>
  <?php if (Rbac::can('employees.monitor')): $emps = CustomerService::employees(); ?>
    <form method="post" class="d-flex gap-2 mb-3"><?= Csrf::field() ?><input type="hidden" name="action" value="assign">
      <select class="form-select form-select-sm" name="employee_id" aria-label="Assign to employee">
        <?php foreach ($emps as $e): ?><option value="<?= (int)$e['id'] ?>"<?= (int)$e['id'] === (int)$c['assigned_employee_id'] ? ' selected' : '' ?>><?= View::e($e['full_name'] . ' (' . $e['username'] . ')') ?></option><?php endforeach; ?>
      </select>
      <?= Ui::submit('Reassign', 'users', 'btn-secondary btn-sm text-nowrap') ?>
    </form>
  <?php endif; ?>
  <?php if (Rbac::can('customers.update')): ?>
    <form method="post" class="needs-validation row g-2" novalidate><?= Csrf::field() ?><input type="hidden" name="action" value="update">
      <div class="col-12"><label class="form-label" for="full_name">Full name</label><input class="form-control" id="full_name" name="full_name" required maxlength="120" value="<?= View::e($c['full_name']) ?>"></div>
      <div class="col-12"><label class="form-label" for="email">Email</label><input class="form-control" id="email" name="email" type="email" required value="<?= View::e($c['email']) ?>"></div>
      <div class="col-6"><label class="form-label" for="phone">Phone</label><input class="form-control" id="phone" name="phone" pattern="[0-9+\-() ]{7,30}" value="<?= View::e($c['phone']) ?>"></div>
      <div class="col-6"><label class="form-label" for="birth_date">Birth date</label><input class="form-control" id="birth_date" name="birth_date" type="date" value="<?= View::e($c['birth_date']) ?>"></div>
      <div class="col-12"><label class="form-label" for="address">Address</label><input class="form-control" id="address" name="address" maxlength="255" value="<?= View::e($c['address']) ?>"></div>
      <div class="col-12"><?= Ui::submit('Save changes', 'check', 'btn-primary btn-sm') ?></div>
    </form>
  <?php else: ?>
    <dl class="kv">
      <dt>Email</dt><dd><?= View::e($c['email']) ?></dd>
      <dt>Phone</dt><dd><?= View::e($c['phone'] ?? '—') ?></dd>
      <dt>Address</dt><dd><?= View::e($c['address'] ?? '—') ?></dd>
    </dl>
  <?php endif; ?>
    </div>
  <?= Ui::panelEnd() ?>
</div>
<?php View::footer();
