<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';

$u = Rbac::requireLogin();
$isCustomer = $u['role'] === 'customer';
Rbac::require($isCustomer ? 'accounts.own' : 'accounts.view_all');

if (Request::isPost() && $isCustomer) {
    try {
        $type = Request::post('account_type') === '2' ? 2 : 1;
        $a = AccountService::open(AccountService::customerIdForUser($u['id']), $type, $u['id']);
        Session::flash('success', "Account {$a['account_number']} opened with a zero balance.");
    } catch (DomainError $e) {
        Session::flash('danger', $e->getMessage());
    }
    View::redirect('accounts.php');
}

if ($isCustomer):
    $accounts = AccountService::forCustomerUser($u['id']);
    View::header('My accounts', 'Every account you hold, with its balance and status.'); ?>
  <div class="grid grid-accts mb-section">
    <?php foreach ($accounts as $a): ?>
      <a class="card acct-tile" href="<?= View::e(View::url('account.php?id=' . (int)$a['id'])) ?>" data-account="<?= View::e($a['account_number']) ?>" data-account-id="<?= (int)$a['id'] ?>">
        <div class="d-flex justify-content-between align-items-center"><span class="acct-ico"><?= Icon::svg($a['type_name'] === 'Checking' ? 'card' : 'wallet') ?></span><?= Ui::status($a['status']) ?></div>
        <div><div class="small text-muted"><?= View::e($a['type_name']) ?></div><div class="acct-no"><?= View::e($a['account_number']) ?></div></div>
        <div class="tile-bal fig"><?= View::e(Money::format($a['balance'])) ?></div>
        <div class="small text-muted">Opened <?= View::e((new DateTimeImmutable($a['opened_at']))->format('j M Y')) ?></div>
      </a>
    <?php endforeach; ?>
    <section class="card acct-tile acct-new">
      <span class="acct-ico"><?= Icon::svg('plus') ?></span>
      <div><strong>Open another account</strong><div class="small text-muted">Starts at a zero balance.</div></div>
      <form method="post" class="d-flex gap-2"><?= Csrf::field() ?>
        <select name="account_type" class="form-select form-select-sm" aria-label="Account type"><?= View::options(['1' => 'Savings', '2' => 'Checking'], '1') ?></select>
        <?= Ui::submit('Open', '', 'btn-primary btn-sm') ?>
      </form>
    </section>
  </div>
<?php else:
    $q = mb_substr(Request::get('q'), 0, 60);
    $status = Request::get('status');
    $sql = 'SELECT a.*, t.name AS type_name, c.full_name, c.customer_no, c.id AS customer_id FROM bank_accounts a
            JOIN account_types t ON t.id = a.account_type_id JOIN customers c ON c.id = a.customer_id WHERE 1=1';
    $p = [];
    if ($q !== '') { $sql .= ' AND (a.account_number LIKE ? OR c.full_name LIKE ? OR c.customer_no LIKE ?)'; array_push($p, "%$q%", "%$q%", "%$q%"); }
    if (in_array($status, ['Active', 'Inactive', 'Locked', 'Closed'], true)) { $sql .= ' AND a.status = ?'; $p[] = $status; }
    if ($scope = CustomerService::scopeFor($u)) { $sql .= ' AND c.assigned_employee_id = ?'; $p[] = $scope; } // employees: assigned customers only
    $rows = Db::all($sql . ' ORDER BY a.id DESC LIMIT 300', $p);
    View::header('Accounts', $scope ? 'Accounts of customers assigned to you.' : 'All bank accounts. Search by number or customer.'); ?>
  <form class="card filters-card mb-section" method="get" role="search">
    <div class="filters">
      <div class="wide"><label class="form-label" for="q">Search</label><input class="form-control" id="q" type="search" name="q" placeholder="Account number, customer name or ID" value="<?= View::e($q) ?>"></div>
      <div><label class="form-label" for="status">Status</label><select class="form-select" id="status" name="status"><?= View::options(['' => 'Any status', 'Active' => 'Active', 'Inactive' => 'Inactive', 'Locked' => 'Locked', 'Closed' => 'Closed'], $status) ?></select></div>
      <div><button class="btn btn-primary w-100" type="submit"><?= Icon::svg('filter', 'icon-sm') ?>Apply</button></div>
    </div>
  </form>
  <?= Ui::panel(count($rows) . ' account' . (count($rows) === 1 ? '' : 's')) ?>
  <?php if ($rows): ?>
  <div class="table-responsive"><table class="table table-hover table-cards">
    <thead><tr><th>Account</th><th>Customer</th><th>Type</th><th>Status</th><th class="text-end">Balance</th><th></th></tr></thead><tbody>
    <?php foreach ($rows as $a): ?>
      <tr><td class="fig c-right"><?= View::e($a['account_number']) ?></td>
        <td><a href="<?= View::e(View::url('customer.php?id=' . (int)$a['customer_id'])) ?>"><?= View::e($a['full_name']) ?></a> <span class="cell-sub fig"><?= View::e($a['customer_no']) ?></span></td>
        <td class="c-hide"><?= View::e($a['type_name']) ?></td><td><?= Ui::status($a['status']) ?></td><td class="text-end c-right"><?= View::money($a['balance']) ?></td>
        <td class="text-end"><a class="btn btn-sm btn-secondary" href="<?= View::e(View::url('account.php?id=' . (int)$a['id'])) ?>">Open</a></td></tr>
    <?php endforeach; ?>
  </tbody></table></div>
  <?php else: ?><div class="panel-body"><?= Ui::empty('bank', 'No matching accounts', 'Try a different number or clear the status filter.') ?></div><?php endif; ?>
  <?= Ui::panelEnd() ?>
<?php endif;
View::footer();
