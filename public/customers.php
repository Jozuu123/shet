<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';

$u = Rbac::require('customers.view');

$form = ['username' => '', 'email' => '', 'full_name' => '', 'phone' => '', 'address' => '', 'birth_date' => '', 'account_type' => '1'];
if (Request::isPost()) {
    Rbac::require('customers.create');
    foreach ($form as $k => $_) $form[$k] = Request::post($k);
    try {
        $type = Request::post('account_type') === '2' ? 2 : 1;
        $r = CustomerService::create($form + ['password' => (string)($_POST['password'] ?? '')], $u['id'], $type);
        Session::flash('success', 'Customer created with account ' . $r['account']['account_number'] . ' (zero balance).');
        View::redirect('customer.php?id=' . $r['customer_id']);
    } catch (DomainError $e) {
        Session::flash('danger', $e->getMessage());
    }
}

$q = mb_substr(Request::get('q'), 0, 60);
$mine = Request::get('mine') === '1' && $u['role'] === 'employee';
$rows = CustomerService::directory($q, $mine ? $u['id'] : null, 300);
$customers = count(array_unique(array_column($rows, 'customer_id')));
View::header('Customers', 'One row per account. Search by name, customer ID, username or account number.');
?>
<form class="card filters-card mb-section" method="get" role="search">
  <div class="filters">
    <div class="wide"><label class="form-label" for="q">Search</label><input class="form-control" type="search" id="q" name="q" placeholder="Name, customer ID, email, username or account number" value="<?= View::e($q) ?>" maxlength="60"></div>
    <?php if ($u['role'] === 'employee'): ?><div class="form-check align-self-center mt-4"><input class="form-check-input" type="checkbox" id="mine" name="mine" value="1"<?= $mine ? ' checked' : '' ?>><label class="form-check-label" for="mine">Assigned to me</label></div><?php endif; ?>
    <div><button class="btn btn-primary w-100" type="submit"><?= Icon::svg('search', 'icon-sm') ?>Search</button></div>
  </div>
</form>

<?= Ui::panel($customers . ' customer' . ($customers === 1 ? '' : 's') . ', ' . count($rows) . ' account' . (count($rows) === 1 ? '' : 's'), '', Rbac::can('customers.create') ? '<a class="btn btn-primary btn-sm" href="#new">' . Icon::svg('plus', 'icon-sm') . 'New customer</a>' : '', 'mb-section') ?>
<?php if ($rows): ?>
<div class="table-responsive"><table class="table table-hover table-cards">
  <thead><tr><th>Customer</th><th>Customer ID</th><th>Account number</th><th>Status</th><th class="text-end">Balance</th><th class="text-end">Actions</th></tr></thead><tbody>
  <?php foreach ($rows as $c): ?>
    <tr><td><a href="<?= View::e(View::url('customer.php?id=' . (int)$c['customer_id'])) ?>"><?= View::e($c['full_name']) ?></a><span class="cell-sub"><?= View::e($c['username']) ?></span></td>
      <td class="fig small c-hide"><?= View::e($c['customer_no']) ?></td>
      <td class="fig c-right"><?= View::e($c['account_number']) ?><span class="cell-sub"><?= View::e($c['type_name']) ?></span></td>
      <td><?= Ui::status($c['status']) ?></td>
      <td class="text-end c-right"><?= View::money($c['balance']) ?></td>
      <td class="text-end"><?php if ($c['status'] === 'Active' && Rbac::can('txn.deposit_any')): ?><a class="btn btn-secondary btn-sm" href="<?= View::e(View::url('transact.php?account=' . $c['account_number'])) ?>"><?= Icon::svg('deposit', 'icon-sm') ?>Deposit</a><?php endif; ?>
        <a class="btn btn-link btn-sm" href="<?= View::e(View::url('account.php?id=' . (int)$c['account_id'])) ?>">View</a></td></tr>
  <?php endforeach; ?>
</tbody></table></div>
<?php else: ?><div class="panel-body"><?= Ui::empty('users', 'No customers found', $q !== '' ? 'Check the spelling, or search by account number.' : 'Create the first customer below.') ?></div><?php endif; ?>
<?= Ui::panelEnd() ?>

<?php if (Rbac::can('customers.create')): ?>
<div id="new" class="anchor"></div>
<?= Ui::panel('Create a customer', 'Creates the sign-in and a first account with a zero balance.') ?>
  <div class="panel-body">
  <form method="post" class="needs-validation row g-3" novalidate>
    <?= Csrf::field() ?>
    <div class="col-md-6"><label class="form-label" for="full_name">Full name</label><input class="form-control" id="full_name" name="full_name" required maxlength="120" value="<?= View::e($form['full_name']) ?>"><div class="invalid-feedback">Enter the customer's full name.</div></div>
    <div class="col-md-6"><label class="form-label" for="email">Email</label><input class="form-control" id="email" name="email" type="email" required value="<?= View::e($form['email']) ?>"><div class="invalid-feedback">Enter a valid email.</div></div>
    <div class="col-md-4"><label class="form-label" for="username">Username</label><input class="form-control" id="username" name="username" required pattern="[A-Za-z0-9_.]{3,50}" value="<?= View::e($form['username']) ?>"><div class="invalid-feedback">3–50 letters, digits, dots or underscores.</div></div>
    <div class="col-md-4"><?= Ui::password('password', 'password', 'Temporary password', 'required minlength="8" pattern="(?=.*[A-Za-z])(?=.*\d).{8,72}" autocomplete="new-password"', 'At least 8 characters with letters and digits.') ?></div>
    <div class="col-md-4"><label class="form-label" for="phone">Phone</label><input class="form-control" id="phone" name="phone" pattern="[0-9+\-() ]{7,30}" value="<?= View::e($form['phone']) ?>"></div>
    <div class="col-md-6"><label class="form-label" for="address">Address</label><input class="form-control" id="address" name="address" maxlength="255" value="<?= View::e($form['address']) ?>"></div>
    <div class="col-md-3"><label class="form-label" for="birth_date">Birth date</label><input class="form-control" id="birth_date" name="birth_date" type="date" value="<?= View::e($form['birth_date']) ?>"></div>
    <div class="col-md-3"><label class="form-label" for="account_type">First account</label><select class="form-select" id="account_type" name="account_type"><?= View::options(['1' => 'Savings', '2' => 'Checking'], $form['account_type']) ?></select></div>
    <div class="col-12"><?= Ui::submit('Create customer', 'plus') ?></div>
  </form>
  </div>
<?= Ui::panelEnd() ?>
<?php endif;
View::footer();
