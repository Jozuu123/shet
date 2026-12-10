<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';

$u = Rbac::require('profile.password');

if (Request::isPost()) {
    try {
        AuthService::changePassword($u['id'], (string)($_POST['current'] ?? ''), (string)($_POST['password'] ?? ''), (string)($_POST['password_confirm'] ?? ''));
        Session::flash('success', 'Password changed.');
        View::redirect('dashboard.php');
    } catch (DomainError $e) {
        Session::flash('danger', $e->getMessage());
        View::redirect('change_password.php');
    }
}

View::header('Change password', 'Use at least 8 characters with letters and digits.');
?>
<div class="narrow">
<?= Ui::panel('Update your password') ?>
  <div class="panel-body">
  <form method="post" class="needs-validation" novalidate><?= Csrf::field() ?>
    <?= Ui::password('current', 'current', 'Current password', 'required autocomplete="current-password"', 'Enter your current password.') ?>
    <?= Ui::password('password', 'password', 'New password', 'required minlength="8" maxlength="72" pattern="(?=.*[A-Za-z])(?=.*\d).{8,72}" autocomplete="new-password"', 'At least 8 characters with letters and digits.') ?>
    <?= Ui::password('password_confirm', 'password_confirm', 'Confirm new password', 'required data-match="#password" autocomplete="new-password"', 'Passwords must match.') ?>
    <?= Ui::submit('Update password', 'lock', 'btn-primary w-100') ?>
  </form>
  </div>
<?= Ui::panelEnd() ?>
</div>
<?php View::footer();
