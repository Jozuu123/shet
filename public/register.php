<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';

if (Auth::user()) View::redirect('dashboard.php');

$in = ['username' => '', 'email' => '', 'full_name' => '', 'phone' => '', 'address' => '', 'birth_date' => '', 'account_type' => '1'];
if (Request::isPost()) {
    foreach ($in as $k => $_) $in[$k] = Request::post($k);
    try {
        $type = in_array($in['account_type'], ['1', '2'], true) ? (int)$in['account_type'] : 1;
        $r = CustomerService::create($in + ['password' => (string)($_POST['password'] ?? ''), 'password_confirm' => (string)($_POST['password_confirm'] ?? '')], null, $type);
        Session::flash('success', 'Registration received. A bank employee will review it, and you can sign in once it is approved. Your account number will be ' . $r['account']['account_number'] . '.');
        View::redirect('login.php');
    } catch (DomainError $e) {
        Session::flash('danger', $e->getMessage());
    }
}

View::authHeader('Open an account', true);
?>
<h1>Open an account</h1>
<p class="lede">Creates your sign-in and a first bank account at a zero balance. A bank employee reviews every registration; you can sign in once it is approved.</p>
<form method="post" class="needs-validation row g-3" novalidate>
  <?= Csrf::field() ?>
  <div class="col-md-6"><label class="form-label" for="full_name">Full name</label>
    <input class="form-control" id="full_name" name="full_name" required maxlength="120" autocomplete="name" value="<?= View::e($in['full_name']) ?>">
    <div class="invalid-feedback">Enter your full name.</div></div>
  <div class="col-md-6"><label class="form-label" for="email">Email</label>
    <input class="form-control" id="email" name="email" type="email" required maxlength="120" autocomplete="email" value="<?= View::e($in['email']) ?>">
    <div class="invalid-feedback">Enter a valid email address.</div></div>
  <div class="col-md-6"><label class="form-label" for="username">Username</label>
    <input class="form-control" id="username" name="username" required pattern="[A-Za-z0-9_.]{3,50}" autocomplete="username" value="<?= View::e($in['username']) ?>">
    <div class="form-text">3–50 letters, digits, dots or underscores.</div></div>
  <div class="col-md-6"><label class="form-label" for="phone">Phone</label>
    <input class="form-control" id="phone" name="phone" pattern="[0-9+\-() ]{7,30}" autocomplete="tel" value="<?= View::e($in['phone']) ?>">
    <div class="invalid-feedback">Use 7–30 digits, spaces or + - ( ).</div></div>
  <div class="col-md-8"><label class="form-label" for="address">Address</label>
    <input class="form-control" id="address" name="address" maxlength="255" autocomplete="street-address" value="<?= View::e($in['address']) ?>"></div>
  <div class="col-md-4"><label class="form-label" for="birth_date">Birth date</label>
    <input class="form-control" id="birth_date" name="birth_date" type="date" value="<?= View::e($in['birth_date']) ?>"></div>
  <div class="col-md-6"><?= Ui::password('password', 'password', 'Password', 'required minlength="8" maxlength="72" pattern="(?=.*[A-Za-z])(?=.*\d).{8,72}" autocomplete="new-password"', 'At least 8 characters with letters and digits.') ?></div>
  <div class="col-md-6"><?= Ui::password('password_confirm', 'password_confirm', 'Confirm password', 'required data-match="#password" autocomplete="new-password"', 'Passwords must match.') ?></div>
  <div class="col-md-6"><label class="form-label" for="account_type">First account type</label>
    <select class="form-select" id="account_type" name="account_type"><?= View::options(['1' => 'Savings', '2' => 'Checking'], $in['account_type']) ?></select></div>
  <div class="col-12 d-flex flex-wrap gap-3 align-items-center"><?= Ui::submit('Create account', 'plus') ?>
    <a href="<?= View::e(View::url('login.php')) ?>">I already have an account</a></div>
</form>
<?php View::footer();
