<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';

$uid = (int)($_SESSION['pending_uid'] ?? 0);
if (!$uid) View::redirect('login.php');

if (Request::isPost()) {
    if (Request::post('action') === 'resend') {
        try {
            Otp::throttle($uid, 'login');
            $code = Otp::issue($uid, 'login');
            $_SESSION['pending_otp'] = Otp::onScreen() ? $code : null;
            Session::flash('info', 'A new verification code was sent.');
        } catch (DomainError $e) {
            Session::flash('danger', $e->getMessage());
        }
        View::redirect('otp.php');
    }
    try {
        AuthService::verifyLoginOtp($uid, Request::post('code'));
        Session::flash('success', 'Welcome back!');
        View::redirect('dashboard.php');
    } catch (DomainError $e) {
        // A lockout triggered by bad OTPs ends the pending login.
        $locked = Db::value('SELECT locked_until FROM users WHERE id = ?', [$uid]);
        if ($locked && new DateTimeImmutable($locked) > Clock::now()) {
            unset($_SESSION['pending_uid'], $_SESSION['pending_otp']);
            Session::flash('danger', 'Too many failed attempts. This account is temporarily locked.');
            View::redirect('login.php');
        }
        Session::flash('danger', $e->getMessage());
        View::redirect('otp.php');
    }
}

$code = $_SESSION['pending_otp'] ?? null;
$left = Otp::secondsLeft($uid, 'login');
View::authHeader('Verify sign-in');
?>
<div class="steps" aria-label="Step 2 of 2"><span class="on"></span><span class="on"></span></div>
<h1>Enter your code</h1>
<p class="lede">Type the 6-digit verification code. Each code works once and expires after <?= (int)ceil(Settings::int('otp_ttl_seconds', 300) / 60) ?> minutes.</p>
<?= Ui::otpNotice($code) ?>
<form method="post" class="needs-validation" novalidate>
  <?= Csrf::field() ?>
  <label for="code" class="form-label">Verification code</label>
  <input id="code" name="code" class="form-control otp-input" required pattern="\d{6}" maxlength="6" inputmode="numeric" autocomplete="one-time-code" autofocus>
  <div class="invalid-feedback">Enter the 6 digits.</div>
  <div class="otp-timer<?= $left ? '' : ' expired' ?>" data-expires-in="<?= (int)$left ?>" aria-live="polite"><?= Icon::svg('clock', 'icon-sm') ?><span class="t"><?= $left ? 'Code expires in ' . intdiv($left, 60) . ':' . str_pad((string)($left % 60), 2, '0', STR_PAD_LEFT) : 'Code expired. Generate a new code below.' ?></span></div>
  <?= Ui::submit('Verify and sign in', 'check', 'btn-primary w-100 btn-lg') ?>
</form>
<div class="auth-links">
  <form method="post"><?= Csrf::field() ?><input type="hidden" name="action" value="resend">
    <button class="btn btn-link p-0" type="submit">Generate a new code</button></form>
  <a href="<?= View::e(View::url('login.php')) ?>">Use a different account</a>
</div>
<?php View::footer();
