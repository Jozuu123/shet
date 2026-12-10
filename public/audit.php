<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';

// Read-only by design: no edit/delete UI exists for audit records (rule 6).
$u = Rbac::require('audit.view');
$f = [
    'actor' => preg_match('/^[A-Za-z0-9_.]{1,50}$/', Request::get('actor')) ? Request::get('actor') : '',
    'action' => preg_match('/^[a-z_.]{1,60}$/', Request::get('action')) ? Request::get('action') : '',
    'role' => in_array(Request::get('role'), ['admin', 'manager', 'employee', 'customer'], true) ? Request::get('role') : '',
    'q' => mb_substr(trim(Request::get('q')), 0, 60),
];
foreach (['from', 'to'] as $k) { try { $f[$k] = Validator::date(Request::get($k), $k) ?? ''; } catch (DomainError $e) { $f[$k] = ''; } }
$rows = ReportService::audit($f, 500);
$actions = array_column(Db::all('SELECT DISTINCT action FROM audit_logs ORDER BY action'), 'action');

View::header('Audit trail', 'Every sign-in, transaction, approval and change, in order. Read-only.');
$active = count(array_filter($f, fn($v) => $v !== ''));
?>
<form class="card filters-card mb-section" method="get" role="search" aria-label="Filter audit records">
  <div class="filters">
    <div class="wide"><label class="form-label" for="q">Search</label><input class="form-control" type="search" id="q" name="q" value="<?= View::e($f['q']) ?>" placeholder="Description, reference or record ID" maxlength="60"></div>
    <div><label class="form-label" for="actor">Username</label><input class="form-control" id="actor" name="actor" value="<?= View::e($f['actor']) ?>"></div>
    <div><label class="form-label" for="role">Actor role</label><select class="form-select" id="role" name="role"><?= View::options(['' => 'Any role', 'employee' => 'Employee', 'manager' => 'Manager', 'admin' => 'Administrator', 'customer' => 'Customer'], $f['role']) ?></select></div>
    <div><label class="form-label" for="action">Action</label><select class="form-select" id="action" name="action"><?= View::options(['' => 'Any action'] + ($actions ? array_combine($actions, $actions) : []), $f['action']) ?></select></div>
    <div><label class="form-label" for="from">From</label><input class="form-control" type="date" id="from" name="from" value="<?= View::e($f['from']) ?>"></div>
    <div><label class="form-label" for="to">To</label><input class="form-control" type="date" id="to" name="to" value="<?= View::e($f['to']) ?>"></div>
    <div class="d-flex gap-2"><button class="btn btn-primary flex-fill" type="submit"><?= Icon::svg('filter', 'icon-sm') ?>Apply</button>
      <?php if ($active): ?><a class="btn btn-secondary" href="<?= View::e(View::url('audit.php')) ?>">Clear</a><?php endif; ?></div>
  </div>
</form>
<?= Ui::panel(count($rows) . ' record' . (count($rows) === 1 ? '' : 's'), 'Append-only: the database rejects updates and deletes on this table.') ?>
<?php if ($rows): ?>
<div class="table-responsive"><table class="table table-hover table-cards">
  <thead><tr><th>Time</th><th>Actor</th><th>Action</th><th>Description</th><th>Entity</th><th>IP address</th></tr></thead><tbody>
  <?php foreach ($rows as $r): ?>
    <tr><td class="small text-nowrap"><?= View::e($r['created_at']) ?><span class="cell-sub">#<?= (int)$r['id'] ?></span></td>
      <td class="small"><?= View::e($r['full_name'] ?? 'System') ?><span class="cell-sub"><?= View::e(trim(($r['username'] ?? '') . ' ' . ($r['actor_role'] ? '(' . $r['actor_role'] . ')' : ''))) ?></span></td>
      <td><span class="chip"><?= View::e($r['action']) ?></span></td>
      <td class="small small-desc"><?= View::e($r['description']) ?></td>
      <td class="small c-hide"><?= View::e(($r['entity_type'] ?? '') . ($r['entity_id'] !== null ? ' #' . $r['entity_id'] : '')) ?></td>
      <td class="small fig c-hide"><?= View::e($r['ip_address']) ?></td></tr>
  <?php endforeach; ?>
</tbody></table></div>
<?php else: ?><div class="panel-body"><?= Ui::empty('audit', 'No audit records match', 'Clear a filter or widen the date range.') ?></div><?php endif; ?>
<?= Ui::panelEnd() ?>
<?php View::footer();
