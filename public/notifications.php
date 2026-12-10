<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';

$u = Rbac::require('notifications.view');

if (Request::isPost()) {
    if (Request::post('action') === 'all') {
        Db::run('UPDATE notifications SET is_read = 1 WHERE user_id = ?', [$u['id']]);
    } else {
        Db::run('UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?', [Request::int('id', 0, 'post'), $u['id']]);
    }
    View::redirect('notifications.php');
}

$cat = Request::get('category');
$rows = $cat !== '' && preg_match('/^[a-z_]{1,30}$/', $cat)
    ? Db::all('SELECT * FROM notifications WHERE user_id = ? AND category = ? ORDER BY id DESC LIMIT 200', [$u['id'], $cat])
    : Db::all('SELECT * FROM notifications WHERE user_id = ? ORDER BY id DESC LIMIT 200', [$u['id']]);
$cats = array_column(Db::all('SELECT DISTINCT category FROM notifications WHERE user_id = ? ORDER BY category', [$u['id']]), 'category');
$unread = count(array_filter($rows, fn($n) => !$n['is_read']));
View::header('Notifications', 'Transaction, approval and security messages for your profile.');
?>
<div class="toolbar">
  <nav class="seg mb-0" aria-label="Filter by category">
    <a class="<?= $cat === '' ? 'active' : '' ?>" href="<?= View::e(View::url('notifications.php')) ?>">All</a>
    <?php foreach ($cats as $c): ?><a class="<?= $cat === $c ? 'active' : '' ?>" href="<?= View::e(View::url('notifications.php?category=' . urlencode($c))) ?>"><?= View::e(ucfirst(str_replace('_', ' ', $c))) ?></a><?php endforeach; ?>
  </nav>
  <?php if ($unread): ?><form method="post"><?= Csrf::field() ?><input type="hidden" name="action" value="all"><?= Ui::submit('Mark all as read', 'check', 'btn-secondary btn-sm') ?></form><?php endif; ?>
</div>
<section class="card">
<?php if ($rows): ?>
  <ul class="notif-list">
  <?php foreach ($rows as $n): ?>
    <li class="<?= $n['is_read'] ? '' : 'unread' ?>">
      <span class="feed-ico"><?= Icon::svg(['security' => 'shield', 'login' => 'lock', 'fraud' => 'flag', 'approval' => 'approve', 'transaction' => 'receipt'][$n['category']] ?? 'bell', 'icon-sm') ?></span>
      <div>
        <div class="d-flex flex-wrap justify-content-between gap-2"><strong><?= $n['is_read'] ? '' : '<span class="visually-hidden">Unread: </span>' ?><?= View::e($n['title']) ?></strong><small><?= View::e(Ui::when($n['created_at'])) ?></small></div>
        <p><?= View::e($n['message']) ?></p>
        <div class="d-flex align-items-center gap-3"><span class="chip"><?= View::e(ucfirst(str_replace('_', ' ', $n['category']))) ?></span>
          <?php if (!$n['is_read']): ?><form method="post"><?= Csrf::field() ?><input type="hidden" name="id" value="<?= (int)$n['id'] ?>"><button class="btn btn-sm btn-link p-0" type="submit">Mark as read</button></form><?php endif; ?></div>
      </div>
    </li>
  <?php endforeach; ?>
  </ul>
<?php else: ?><?= Ui::empty('bell', "You're all caught up", 'New messages about your transactions and security appear here.') ?><?php endif; ?>
</section>
<?php View::footer();
