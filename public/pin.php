<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';

$u = Rbac::require('txn.own');

if (Request::isPost()) {
    try {
        switch (Request::post('action')) {
            case 'set':
                if ((string)($_POST['pin'] ?? '') !== (string)($_POST['pin_confirm'] ?? '')) throw new DomainError('PINs do not match.');
                PinService::set($u['id'], (string)($_POST['pin'] ?? ''), (string)($_POST['current_pin'] ?? ''));
                Session::flash('success', 'Transaction PIN saved.');
                break;
            case 'recover':
                Otp::throttle($u['id'], 'pin_reset');
                $code = Otp::issue($u['id'], 'pin_reset');
                $_SESSION['pin_otp_sent'] = true;
                $_SESSION['pin_otp'] = Otp::onScreen() ? $code : null;
                Audit::log('pin.recovery_start', 'user', $u['id'], 'PIN recovery OTP issued', $u['id']);
                break;
            case 'reset':
                if ((string)($_POST['pin'] ?? '') !== (string)($_POST['pin_confirm'] ?? '')) throw new DomainError('PINs do not match.');
                PinService::resetWithOtp($u['id'], Request::post('code'), (string)($_POST['pin'] ?? ''));
                unset($_SESSION['pin_otp'], $_SESSION['pin_otp_sent']);
                Session::flash('success', 'Transaction PIN reset.');
                break;
        }
    } catch (DomainError $e) {
        Session::flash('danger', $e->getMessage());
    }
    View::redirect('pin.php');
}

$has = PinService::has($u['id']);
$otp = $_SESSION['pin_otp'] ?? null;
$sent = !empty($_SESSION['pin_otp_sent']);
$left = $sent ? Otp::secondsLeft($u['id'], 'pin_reset') : 0;
View::header('Transaction PIN', 'Your PIN authorises deposits, withdrawals and transfers.');
$pinInput = fn(string $id, string $name, string $extra = '') => '<input class="form-control otp-input" id="' . $id . '" name="' . $name . '" type="password" inputmode="numeric" required pattern="\d{4,6}" maxlength="6" autocomplete="off"' . $extra . '>';
?>
<div class="grid grid-2">
  <?= Ui::panel($has ? 'Change your PIN' : 'Set up your PIN', $has ? 'Enter your current PIN, then the new one twice.' : 'Choose 4 to 6 digits. Avoid birthdays and repeated digits.') ?>
    <div class="panel-body">
    <form method="post" class="needs-validation" novalidate><?= Csrf::field() ?><input type="hidden" name="action" value="set">
      <?php if ($has): ?><div class="mb-3"><label class="form-label" for="current_pin">Current PIN</label><?= $pinInput('current_pin', 'current_pin') ?><div class="invalid-feedback">Enter your current PIN.</div></div><?php endif; ?>
      <div class="mb-3"><label class="form-label" for="pin">New PIN</label><?= $pinInput('pin', 'pin') ?><div class="invalid-feedback">Use 4 to 6 digits.</div></div>
      <div class="mb-3"><label class="form-label" for="pin_confirm">Confirm new PIN</label><?= $pinInput('pin_confirm', 'pin_confirm', ' data-match="#pin"') ?><div class="invalid-feedback">PINs must match.</div></div>
      <?= Ui::submit('Save PIN', 'key') ?>
    </form>
    </div>
  <?= Ui::panelEnd() ?>
  <?php if ($has): ?>
  <?= Ui::panel('Forgot your PIN?', 'Reset it with a one-time verification code.') ?>
    <div class="panel-body">
    <?php if (!$sent): ?>
      <form method="post"><?= Csrf::field() ?><input type="hidden" name="action" value="recover"><?= Ui::submit('Send verification code', 'send', 'btn-secondary') ?></form>
    <?php else: ?>
      <?= Ui::otpNotice($otp) ?>
      <form method="post" class="needs-validation" novalidate><?= Csrf::field() ?><input type="hidden" name="action" value="reset">
        <label class="form-label" for="code">Verification code</label><input class="form-control otp-input" id="code" name="code" required pattern="\d{6}" maxlength="6" inputmode="numeric" autocomplete="one-time-code">
        <div class="otp-timer<?= $left ? '' : ' expired' ?>" data-expires-in="<?= (int)$left ?>" aria-live="polite"><?= Icon::svg('clock', 'icon-sm') ?><span class="t"><?= $left ? 'Code expires soon' : 'Code expired. Request a new one.' ?></span></div>
        <div class="mb-3"><label class="form-label" for="pin2">New PIN</label><?= $pinInput('pin2', 'pin') ?></div>
        <div class="mb-3"><label class="form-label" for="pin2c">Confirm new PIN</label><?= $pinInput('pin2c', 'pin_confirm', ' data-match="#pin2"') ?><div class="invalid-feedback">PINs must match.</div></div>
        <?= Ui::submit('Reset PIN', 'key') ?>
      </form>
    <?php endif; ?>
    </div>
  <?= Ui::panelEnd() ?>
  <?php endif; ?>
</div>
<?php View::footer();
