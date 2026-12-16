<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';

$u = Rbac::requireLogin();
$isCustomer = $u['role'] === 'customer';
Rbac::require($isCustomer ? 'accounts.own' : 'txn.view_all');

$f = ReportService::parseFilters($_GET);
$accountId = Request::int('account');
if ($isCustomer) {
    $mine = array_map(fn($a) => (int)$a['id'], AccountService::forCustomerUser($u['id']));
    if ($accountId) {
        AccountService::authorize($accountId, $u); // #1
        $f['account_ids'] = [$accountId];
    } else {
        $f['account_ids'] = $mine;
    }
} elseif ($accountId) {
    AccountService::authorize($accountId, $u); // employees: assigned customers only
    $f['account_ids'] = [$accountId];
} elseif ($u['role'] === 'employee') {
    $f['account_ids'] = AccountService::idsForEmployee($u['id']);
}
$rows = ReportService::history($f, 500);

$active = count(array_filter([$f['q'], $f['type'], $f['status'], $f['from'], $f['to'], $f['min'], $f['max']], fn($v) => $v !== ''));
View::header($isCustomer ? 'Transaction history' : 'Transactions', $isCustomer ? 'Everything that moved through your accounts.' : 'Search and filter all transactions. Approvals happen in the approval center.');
?>
<form class="card filters-card mb-section" method="get" role="search" aria-label="Filter transactions">
  <?php if ($accountId): ?><input type="hidden" name="account" value="<?= (int)$accountId ?>"><?php endif; ?>
  <div class="filters">
    <div class="wide"><label class="form-label" for="q">Search</label><input class="form-control" type="search" id="q" name="q" value="<?= View::e($f['q']) ?>" placeholder="Reference, account number or note"></div>
    <div><label class="form-label" for="type">Type</label><select class="form-select" id="type" name="type"><?= View::options(['' => 'Any type', 'deposit' => 'Deposit', 'withdrawal' => 'Withdrawal', 'transfer' => 'Transfer', 'reversal' => 'Reversal'], $f['type']) ?></select></div>
    <div><label class="form-label" for="status">Status</label><select class="form-select" id="status" name="status"><?= View::options(['' => 'Any status'] + array_combine(ReportService::TXN_STATUSES, ReportService::TXN_STATUSES), $f['status']) ?></select></div>
    <div><label class="form-label" for="from">From</label><input class="form-control" type="date" id="from" name="from" value="<?= View::e($f['from']) ?>"></div>
    <div><label class="form-label" for="to">To</label><input class="form-control" type="date" id="to" name="to" value="<?= View::e($f['to']) ?>"></div>
    <div><label class="form-label" for="min">Min amount</label><input class="form-control" id="min" name="min" value="<?= View::e($f['min']) ?>" inputmode="decimal" placeholder="0.00"></div>
    <div><label class="form-label" for="max">Max amount</label><input class="form-control" id="max" name="max" value="<?= View::e($f['max']) ?>" inputmode="decimal" placeholder="0.00"></div>
    <div class="d-flex gap-2"><button class="btn btn-primary flex-fill" type="submit"><?= Icon::svg('filter', 'icon-sm') ?>Apply</button>
      <?php if ($active): ?><a class="btn btn-secondary" href="<?= View::e(View::url('transactions.php' . ($accountId ? '?account=' . $accountId : ''))) ?>">Clear</a><?php endif; ?></div>
  </div>
</form>
<?= Ui::panel(count($rows) . ' transaction' . (count($rows) === 1 ? '' : 's'), $active ? $active . ' filter' . ($active === 1 ? '' : 's') . ' applied' : 'Newest first') ?>
  <?= Ui::txnTable($rows, $isCustomer ? $mine : null, !$isCustomer, $active ? 'No transactions match these filters. Try widening the dates or clearing a filter.' : 'Transactions appear here once money moves.') ?>
<?= Ui::panelEnd() ?>
<?php View::footer();
