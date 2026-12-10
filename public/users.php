<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';

$u = Rbac::require('users.manage');

if (Request::isPost()) {
    try {
        switch (Request::post('action')) {
            case 'create':
                $id = UserService::createStaff($_POST, $u);
                Session::flash('success', 'Staff account created with the ' . Request::post('role') . ' role permissions.');
                break;
            case 'status':
                UserService::setStatus(Request::int('id', 0, 'post'), Request::post('status'), $u);
                Session::flash('success', 'User status updated.');
                break;
            case 'role':
                UserService::assignRole(Request::int('id', 0, 'post'), Request::post('role'), $u);
                Session::flash('success', 'Role updated.');
                break;
            case 'perm':
                UserService::setPermission(Request::post('role'), Request::post('perm'), Request::post('grant') === '1', $u);
                Session::flash('success', 'Permission updated.');
                break;
            default:
                throw new DomainError('Unknown action.');
        }
    } catch (DomainError $e) {
        Session::flash('danger', $e->getMessage());
    }
    View::redirect('users.php');
}

$users = UserService::list();
$perms = Rbac::allPermissions();
$rp = [];
foreach (Db::all('SELECT r.name, rp.permission FROM role_permissions rp JOIN roles r ON r.id = rp.role_id') as $r) $rp[$r['name']][$r['permission']] = true;
View::header('Users & roles', 'Staff accounts, sign-in status and role permissions.');
?>
<div class="grid grid-main mb-section">
  <?= Ui::panel(count($users) . ' users') ?>
  <div class="table-responsive"><table class="table table-hover table-cards">
    <thead><tr><th>User</th><th>Role</th><th>Status</th><th>Last sign-in</th><th class="text-end">Actions</th></tr></thead><tbody>
    <?php foreach ($users as $x): $isSelf = (int)$x['id'] === $u['id']; ?>
      <tr><td><span class="d-inline-flex align-items-center gap-2"><span class="avatar avatar-sm" aria-hidden="true"><?= View::e(Ui::initials($x['full_name'])) ?></span><span><?= View::e($x['full_name']) ?><span class="cell-sub"><?= View::e($x['username']) ?></span></span></span></td>
        <td class="small"><?= View::e($x['role_label']) ?></td>
        <td><?= Ui::status($x['status']) ?><?php if ($x['locked_until'] && $x['locked_until'] > Clock::sql()): ?> <?= Ui::status('Locked') ?><?php endif; ?></td>
        <td class="small c-hide"><?= View::e(Ui::when($x['last_login_at'])) ?></td>
        <td class="text-end"><?php if (!$isSelf): ?><div class="d-inline-flex flex-wrap gap-1 justify-content-end">
          <?php if ($x['role'] !== 'customer'): ?>
          <form method="post" class="d-inline-flex gap-1"><?= Csrf::field() ?><input type="hidden" name="action" value="role"><input type="hidden" name="id" value="<?= (int)$x['id'] ?>">
            <select class="form-select form-select-sm" name="role" aria-label="Role for <?= View::e($x['username']) ?>"><?= View::options(['employee' => 'Employee', 'manager' => 'Manager', 'admin' => 'Administrator'], $x['role']) ?></select>
            <button class="btn btn-sm btn-secondary" type="submit">Set</button></form>
          <?php endif; ?>
          <form method="post" class="d-inline"><?= Csrf::field() ?><input type="hidden" name="action" value="status"><input type="hidden" name="id" value="<?= (int)$x['id'] ?>">
            <input type="hidden" name="status" value="<?= $x['status'] === 'active' ? 'inactive' : 'active' ?>">
            <button class="btn btn-sm <?= $x['status'] === 'active' ? 'btn-danger-soft' : 'btn-secondary' ?>" type="submit"<?= $x['status'] === 'active' ? ' data-confirm="' . View::e($x['full_name']) . ' will not be able to sign in until reactivated." data-confirm-title="Deactivate this user?"' : '' ?>><?= $x['status'] === 'active' ? 'Deactivate' : 'Activate' ?></button></form>
        </div><?php else: ?><span class="chip">You</span><?php endif; ?></td></tr>
    <?php endforeach; ?>
  </tbody></table></div>
  <?= Ui::panelEnd() ?>
  <?= Ui::panel('Create a staff account', 'Employees and managers only. Customers register themselves or via an employee.') ?>
    <div class="panel-body">
    <form method="post" class="needs-validation" novalidate><?= Csrf::field() ?><input type="hidden" name="action" value="create">
      <div class="mb-3"><label class="form-label" for="full_name">Full name</label><input class="form-control" id="full_name" name="full_name" required maxlength="120"><div class="invalid-feedback">Enter a full name.</div></div>
      <div class="mb-3"><label class="form-label" for="username">Username</label><input class="form-control" id="username" name="username" required pattern="[A-Za-z0-9_.]{3,50}"><div class="invalid-feedback">3–50 letters, digits, dots or underscores.</div></div>
      <div class="mb-3"><label class="form-label" for="email">Email</label><input class="form-control" id="email" name="email" type="email" required><div class="invalid-feedback">Enter a valid email.</div></div>
      <?= Ui::password('password', 'password', 'Temporary password', 'required minlength="8" pattern="(?=.*[A-Za-z])(?=.*\d).{8,72}" autocomplete="new-password"', 'At least 8 characters with letters and digits.') ?>
      <div class="mb-3"><label class="form-label" for="role">Role</label><select class="form-select" id="role" name="role"><?= View::options(['employee' => 'Bank Employee', 'manager' => 'Bank Manager'], 'employee') ?></select></div>
      <?= Ui::submit('Create staff account', 'plus', 'btn-primary w-100') ?>
    </form>
    </div>
  <?= Ui::panelEnd() ?>
</div>

<?= Ui::panel('Role permissions', 'Select a cell to grant or revoke. Admin and customer permissions are fixed; approval and admin permissions can never go to employees.') ?>
<div class="table-responsive"><table class="table table-hover perm-table">
  <thead><tr><th>Permission</th><?php foreach (['admin', 'manager', 'employee', 'customer'] as $r): ?><th class="text-center"><?= View::e(ucfirst($r)) ?></th><?php endforeach; ?></tr></thead><tbody>
  <?php foreach ($perms as $p): ?><tr><td class="fig small"><?= View::e($p) ?></td>
    <?php foreach (['admin', 'manager', 'employee', 'customer'] as $r): $has = !empty($rp[$r][$p]); $editable = in_array($r, ['manager', 'employee'], true) && ($has || Rbac::grantAllowed($r, $p)); ?>
      <td class="text-center"><?php if ($editable): ?>
        <form method="post"><?= Csrf::field() ?><input type="hidden" name="action" value="perm"><input type="hidden" name="role" value="<?= $r ?>"><input type="hidden" name="perm" value="<?= View::e($p) ?>"><input type="hidden" name="grant" value="<?= $has ? '0' : '1' ?>">
          <button class="perm-toggle<?= $has ? ' on' : '' ?>" type="submit" aria-pressed="<?= $has ? 'true' : 'false' ?>" aria-label="<?= $has ? 'Revoke' : 'Grant' ?> <?= View::e($p) ?> for <?= $r ?>"><?= Icon::svg($has ? 'check' : 'minus', 'icon-sm') ?></button></form>
      <?php else: ?><span class="perm-fixed<?= $has ? ' on' : '' ?>" aria-label="<?= $has ? 'Granted' : 'Not granted' ?> (fixed)"><?= Icon::svg($has ? 'check' : 'minus', 'icon-sm') ?></span><?php endif; ?></td>
    <?php endforeach; ?></tr>
  <?php endforeach; ?>
</tbody></table></div>
<?= Ui::panelEnd() ?>
<?php View::footer();
