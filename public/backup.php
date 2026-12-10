<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';

$u = Rbac::require('backup.manage');

if (Request::isPost()) {
    try {
        if (Request::post('action') === 'create') {
            $b = BackupService::create($u);
            Session::flash('success', "Backup {$b['filename']} created and verified ({$b['file_size']} bytes).");
        } elseif (Request::post('action') === 'restore') {
            BackupService::restore(Request::int('id', 0, 'post'), $u);
            Session::flash('success', 'Database restored from backup.');
        }
    } catch (DomainError $e) {
        Session::flash('danger', $e->getMessage());
    }
    View::redirect('backup.php');
}

$rows = BackupService::list();
View::header('Backups', 'Create verified database backups and restore from them.');
?>
<div class="grid grid-main">
  <?= Ui::panel(count($rows) . ' backup' . (count($rows) === 1 ? '' : 's'), 'Newest first') ?>
  <?php if ($rows): ?>
  <div class="table-responsive"><table class="table table-hover table-cards">
    <thead><tr><th>File</th><th>Status</th><th class="text-end">Size</th><th>SHA-256</th><th>Created</th><th></th></tr></thead><tbody>
    <?php foreach ($rows as $b): ?>
      <tr><td class="fig small"><?= View::e($b['filename']) ?><?= $b['file_present'] ? '' : ' ' . Ui::status('Failed') ?><span class="cell-sub">by <?= View::e($b['username'] ?? '—') ?></span></td>
        <td><?= Ui::status($b['status']) ?><?php if ($b['note']): ?><span class="cell-sub"><?= View::e($b['note']) ?></span><?php endif; ?></td>
        <td class="text-end small fig c-right"><?= number_format((int)$b['file_size']) ?> B</td>
        <td class="fig small c-hide"><?= View::e(substr((string)$b['sha256'], 0, 16)) ?>…</td>
        <td class="small"><?= View::e(Ui::when($b['created_at'])) ?></td>
        <td class="text-end"><?php if ($b['status'] === 'Verified' && $b['file_present']): ?>
          <form method="post"><?= Csrf::field() ?><input type="hidden" name="action" value="restore"><input type="hidden" name="id" value="<?= (int)$b['id'] ?>">
            <button class="btn btn-sm btn-danger-soft" type="submit" data-confirm="The whole database will be replaced with this backup. Anything newer is lost." data-confirm-title="Restore <?= View::e($b['filename']) ?>?" data-confirm-ok="Restore database"><?= Icon::svg('undo', 'icon-sm') ?>Restore</button></form>
        <?php endif; ?></td></tr>
    <?php endforeach; ?>
  </tbody></table></div>
  <?php else: ?><div class="panel-body"><?= Ui::empty('database', 'No backups yet', 'Create the first one to enable restore.') ?></div><?php endif; ?>
  <?= Ui::panelEnd() ?>
  <?= Ui::panel('Create a backup') ?>
    <div class="panel-body">
      <p class="small">Backups are written to <code>storage/backups/</code>, outside the web root, and are marked Verified only after the dump is checked for completeness and checksummed.</p>
      <form method="post"><?= Csrf::field() ?><input type="hidden" name="action" value="create"><?= Ui::submit('Create backup now', 'database', 'btn-primary w-100') ?></form>
    </div>
  <?= Ui::panelEnd() ?>
</div>
<?php View::footer();
