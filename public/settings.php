<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';

$u = Rbac::require('settings.manage');

if (Request::isPost()) {
    try {
        switch (Request::post('action')) {
            case 'settings':
                $changed = SettingsService::update($_POST, $u);
                Session::flash('success', $changed ? 'Updated: ' . implode(', ', $changed) : 'No changes.');
                break;
            case 'limit':
                SettingsService::updateLimit(Request::int('id', 0, 'post'), Request::post('per_txn_limit'), Request::post('daily_limit'), $u);
                Session::flash('success', 'Transaction limit updated.');
                break;
            case 'fee':
                SettingsService::updateFee(Request::int('id', 0, 'post'), Request::post('flat_fee'), Request::post('percent_fee'), $u);
                Session::flash('success', 'Fee updated.');
                break;
        }
    } catch (DomainError $e) {
        Session::flash('danger', $e->getMessage());
    }
    View::redirect('settings.php');
}

View::header('Configuration', 'Security thresholds, transaction limits and fees. Changes are audited.');
?>
<div class="grid grid-main">
  <div class="stack">
    <?= Ui::panel('Transaction limits', 'Per transaction and per day, by account type') ?>
    <div class="table-responsive"><table class="table table-cards">
      <thead><tr><th>Account</th><th>Type</th><th>Per transaction / daily (PHP)</th></tr></thead><tbody>
      <?php foreach (SettingsService::limits() as $l): ?><tr><td><?= View::e($l['type_name']) ?></td><td><?= View::e(ucfirst($l['txn_type'])) ?></td>
        <td><form method="post" class="d-flex gap-2"><?= Csrf::field() ?><input type="hidden" name="action" value="limit"><input type="hidden" name="id" value="<?= (int)$l['id'] ?>">
          <input class="form-control form-control-sm fig" name="per_txn_limit" value="<?= View::e($l['per_txn_limit']) ?>" aria-label="<?= View::e($l['type_name'] . ' ' . $l['txn_type']) ?> per transaction limit" inputmode="decimal">
          <input class="form-control form-control-sm fig" name="daily_limit" value="<?= View::e($l['daily_limit']) ?>" aria-label="<?= View::e($l['type_name'] . ' ' . $l['txn_type']) ?> daily limit" inputmode="decimal">
          <button class="btn btn-sm btn-secondary" type="submit">Save</button></form></td></tr><?php endforeach; ?>
    </tbody></table></div>
    <?= Ui::panelEnd() ?>
    <?= Ui::panel('Transaction fees', 'Flat fee plus percent of the amount') ?>
    <div class="table-responsive"><table class="table table-cards">
      <thead><tr><th>Account</th><th>Type</th><th>Flat fee / percent</th></tr></thead><tbody>
      <?php foreach (SettingsService::fees() as $f): ?><tr><td><?= View::e($f['type_name']) ?></td><td><?= View::e(ucfirst($f['txn_type'])) ?></td>
        <td><form method="post" class="d-flex gap-2"><?= Csrf::field() ?><input type="hidden" name="action" value="fee"><input type="hidden" name="id" value="<?= (int)$f['id'] ?>">
          <input class="form-control form-control-sm fig" name="flat_fee" value="<?= View::e($f['flat_fee']) ?>" aria-label="<?= View::e($f['type_name'] . ' ' . $f['txn_type']) ?> flat fee" inputmode="decimal">
          <input class="form-control form-control-sm fig" name="percent_fee" value="<?= View::e($f['percent_fee']) ?>" aria-label="<?= View::e($f['type_name'] . ' ' . $f['txn_type']) ?> percent fee" inputmode="decimal">
          <button class="btn btn-sm btn-secondary" type="submit">Save</button></form></td></tr><?php endforeach; ?>
    </tbody></table></div>
    <?= Ui::panelEnd() ?>
  </div>
  <?= Ui::panel('Security and lockout', 'Fraud rules themselves are fixed in code.') ?>
    <div class="panel-body">
    <form method="post" class="needs-validation" novalidate><?= Csrf::field() ?><input type="hidden" name="action" value="settings">
      <?php foreach (SettingsService::EDITABLE as $key => [$label, $kind, $min, $max]): ?>
        <div class="mb-3"><label class="form-label" for="<?= $key ?>"><?= View::e($label) ?></label>
        <input class="form-control fig" id="<?= $key ?>" name="<?= $key ?>" value="<?= View::e(Settings::get($key)) ?>" required
          <?= $kind === 'int' ? 'type="number" min="' . (int)$min . '" max="' . (int)$max . '"' : 'data-amount inputmode="decimal"' ?>>
        <div class="invalid-feedback"><?= $kind === 'int' ? 'Enter a whole number from ' . (int)$min . ' to ' . (int)$max . '.' : 'Enter a positive amount.' ?></div></div>
      <?php endforeach; ?>
      <?= Ui::submit('Save settings', 'check') ?>
    </form>
    </div>
  <?= Ui::panelEnd() ?>
</div>
<?php View::footer();
