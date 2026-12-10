<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';

if (Auth::user()) View::redirect('dashboard.php');

$username = '';
if (Request::isPost()) {
    $username = Request::post('username');
    try {
        $r = AuthService::attemptPassword($username, (string)($_POST['password'] ?? ''));
        if ($r['otp'] === null) {
            AuthService::completeLogin($r['user_id']);
            View::redirect('dashboard.php');
        }
        Session::regenerate();
        $_SESSION['pending_uid'] = $r['user_id'];
        // The code went to the simulated SMS outbox; keep it in the session only for classroom-demo display.
        $_SESSION['pending_otp'] = Otp::onScreen() ? $r['otp'] : null;
        View::redirect('otp.php');
    } catch (DomainError $e) {
        Session::flash('danger', $e->getMessage());
        View::redirect('login.php');
    }
}

View::authHeader('Sign in');
?>
<h1>Welcome back</h1>
<p class="lede">Sign in with your username and password. We'll then ask for a one-time code.</p>
<form method="post" class="needs-validation" novalidate>
  <?= Csrf::field() ?>
  <div class="mb-3">
    <label for="username" class="form-label">Username</label>
    <input id="username" name="username" class="form-control" required maxlength="50" autocomplete="username" autofocus value="<?= View::e($username) ?>">
    <div class="invalid-feedback">Enter your username.</div>
  </div>
  <?= Ui::password('password', 'password', 'Password', 'required maxlength="72" autocomplete="current-password"', 'Enter your password.') ?>
  <?= Ui::submit('Continue', 'lock', 'btn-primary w-100 btn-lg') ?>
</form>
<div class="auth-links">
  <a href="<?= View::e(View::url('register.php')) ?>">Open an account</a>
  <a href="<?= View::e(View::url('forgot_password.php')) ?>">Forgot password?</a>
</div>
<?php View::footer();
