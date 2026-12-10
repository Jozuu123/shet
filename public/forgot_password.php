<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';

if (Request::isPost()) {
    $step = Request::post('step');
    try {
        if ($step === 'request') {
            // Same answer whether or not the details match, so this page can't be used to discover accounts.
            $r = AuthService::startRecovery(Request::post('username'), Request::post('email'));
            $_SESSION['reset_uid'] = $r[0] ?? 0;
            $_SESSION['reset_otp'] = $r && Otp::onScreen() ? $r[1] : null;
            $_SESSION['reset_exp'] = time() + Settings::int('otp_ttl_seconds', 300);
            Session::flash('info', 'If those details match an active account, we sent a code to its registered phone.');
            View::redirect('forgot_password.php');
        }
        if ($step === 'restart') {
            unset($_SESSION['reset_uid'], $_SESSION['reset_otp'], $_SESSION['reset_exp']);
            View::redirect('forgot_password.php');
        }
        if ($step === 'reset' && isset($_SESSION['reset_uid'])) {
            $uid = (int)$_SESSION['reset_uid'];
            if ($uid === 0) {
                // No matching account: fail exactly like a wrong code, after the same validation.
                if ((string)($_POST['password'] ?? '') !== (string)($_POST['password_confirm'] ?? '')) throw new DomainError('New passwords do not match.');
                Validator::password((string)($_POST['password'] ?? ''));
                throw new DomainError('The verification code is incorrect.');
            }
            AuthService::completeRecovery($uid, Request::post('code'), (string)($_POST['password'] ?? ''), (string)($_POST['password_confirm'] ?? ''));
            unset($_SESSION['reset_uid'], $_SESSION['reset_otp'], $_SESSION['reset_exp']);
            Session::flash('success', 'Password updated. You can now sign in.');
            View::redirect('login.php');
        }
    } catch (DomainError $e) {
        Session::flash('danger', $e->getMessage());
        View::redirect('forgot_password.php');
    }
}

$pending = isset($_SESSION['reset_uid']);
// Timer comes from the session, not the DB, so it looks the same whether or not an account matched.
$left = $pending ? max(0, (int)($_SESSION['reset_exp'] ?? 0) - time()) : 0;
View::authHeader('Recover password');
?>
<div class="steps" aria-label="Step <?= $pending ? 2 : 1 ?> of 2"><span class="on"></span><span class="<?= $pending ? 'on' : '' ?>"></span></div>
<h1>Reset your password</h1>
<?php if (!$pending): ?>
  <p class="lede">Enter your username and the email address registered to it. We'll send a one-time code to your phone before the password can change.</p>
  <form method="post" class="needs-validation" novalidate>
    <?= Csrf::field() ?><input type="hidden" name="step" value="request">
    <div class="mb-3"><label class="form-label" for="username">Username</label>
      <input class="form-control" id="username" name="username" required maxlength="50" autocomplete="username" autofocus>
      <div class="invalid-feedback">Enter your username.</div></div>
    <div class="mb-3"><label class="form-label" for="email">Registered email</label>
      <input class="form-control" id="email" name="email" type="email" required maxlength="120" autocomplete="email">
      <div class="invalid-feedback">Enter the email address on your account.</div></div>
    <?= Ui::submit('Send verification code', 'send', 'btn-primary w-100 btn-lg') ?>
  </form>
<?php else: ?>
  <p class="lede">Enter the code and choose a new password.</p>
  <?= Ui::otpNotice($_SESSION['reset_otp'] ?? null) ?>
  <form method="post" class="needs-validation" novalidate>
    <?= Csrf::field() ?><input type="hidden" name="step" value="reset">
    <label class="form-label" for="code">Verification code</label>
    <input class="form-control otp-input" id="code" name="code" required pattern="\d{6}" maxlength="6" inputmode="numeric" autocomplete="one-time-code">
    <div class="otp-timer<?= $left ? '' : ' expired' ?>" data-expires-in="<?= (int)$left ?>" aria-live="polite"><?= Icon::svg('clock', 'icon-sm') ?><span class="t"><?= $left ? 'Code expires soon' : 'Code expired. Start again below.' ?></span></div>
    <?= Ui::password('password', 'password', 'New password', 'required minlength="8" maxlength="72" pattern="(?=.*[A-Za-z])(?=.*\d).{8,72}" autocomplete="new-password"', 'At least 8 characters with letters and digits.') ?>
    <?= Ui::password('password_confirm', 'password_confirm', 'Confirm new password', 'required data-match="#password" autocomplete="new-password"', 'Passwords must match.') ?>
    <?= Ui::submit('Reset password', 'key', 'btn-primary w-100 btn-lg') ?>
  </form>
<?php endif; ?>
<div class="auth-links">
  <?php if ($pending): ?><form method="post"><?= Csrf::field() ?><input type="hidden" name="step" value="restart"><button class="btn btn-link p-0" type="submit">Start again</button></form><?php endif; ?>
  <a href="<?= View::e(View::url('login.php')) ?>">Back to sign in</a>
</div>
<?php View::footer();
