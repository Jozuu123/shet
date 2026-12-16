<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';

$u = Rbac::requireLogin();
$isCustomer = $u['role'] === 'customer';
Rbac::require($isCustomer ? 'txn.own' : 'txn.deposit_any');
// Counter transactions an employee may record; withdrawals and transfers also need the customer's PIN.
$staffTypes = $isCustomer ? [] : array_values(array_filter(['deposit', 'withdrawal', 'transfer'],
    fn($t) => Rbac::can(['deposit' => 'txn.deposit_any', 'withdrawal' => 'txn.withdraw_any', 'transfer' => 'txn.transfer_any'][$t])));
$actor = $u + ['new_device' => !empty($_SESSION['new_device'])];

$type = Request::get('type', 'deposit');
if (!in_array($type, $isCustomer ? ['deposit', 'withdrawal', 'transfer'] : $staffTypes, true)) $type = 'deposit';
$accounts = $isCustomer ? array_values(array_filter(AccountService::forCustomerUser($u['id']), fn($a) => $a['status'] !== 'Closed')) : [];

function finish(array $t): void
{
    $msg = [
        'Completed' => ['success', 'Transaction completed. Reference ' . $t['reference_no'] . '.'],
        'Pending'   => ['warning', 'Transaction ' . $t['reference_no'] . ' is pending manager review: ' . $t['status_reason']],
        'Blocked'   => ['danger', 'Transaction ' . $t['reference_no'] . ' was blocked by a security rule: ' . $t['status_reason']],
    ][$t['status']] ?? ['info', 'Transaction ' . $t['reference_no'] . ': ' . $t['status']];
    Session::flash($msg[0], $msg[1]);
    View::redirect('transaction.php?id=' . (int)$t['id']);
}

$quote = null;
$post = ['account' => '', 'to' => '', 'amount' => '', 'description' => ''];
if (Request::isPost()) {
    foreach ($post as $k => $_) $post[$k] = Request::post($k);
    $ptype = Request::post('type');
    try {
        if (!$isCustomer) {
            $type = in_array($ptype, $staffTypes, true) ? $ptype : 'deposit';
            $acct = AccountService::findByNumber($post['account']);
            if (!$acct) throw new DomainError('Account number not found.');
            if (Request::post('step') === 'confirm') {
                $pin = (string)($_POST['pin'] ?? ''); // the customer's own PIN, typed by the customer at the counter
                if ($type === 'deposit') finish(TransactionService::deposit($actor, (int)$acct['id'], $post['amount'], null, $post['description']));
                if ($type === 'withdrawal') finish(TransactionService::withdraw($actor, (int)$acct['id'], $post['amount'], $pin, $post['description']));
                if ($type === 'transfer') finish(TransactionService::transfer($actor, (int)$acct['id'], $post['to'], $post['amount'], $pin, $post['description']));
            }
            // Step 2: read-only preview; nothing is written until the employee confirms.
            $quote = TransactionService::quote($actor, $type, (int)$acct['id'], $type === 'transfer' ? $post['to'] : null, $post['amount']);
        } else {
            // Customer channel only: the staff branch above never reaches this code.
            $from = (int)$post['account'];
            $pin = (string)($_POST['pin'] ?? '');
            if ($ptype === 'deposit') finish(TransactionService::deposit($actor, $from, $post['amount'], $pin, $post['description']));
            if ($ptype === 'withdrawal') finish(TransactionService::withdraw($actor, $from, $post['amount'], $pin, $post['description']));
            if ($ptype === 'transfer') {
                $type = 'transfer';
                if (Request::post('step') === 'confirm') {
                    finish(TransactionService::transfer($actor, $from, $post['to'], $post['amount'], $pin, $post['description']));
                }
                $quote = TransactionService::quote($actor, 'transfer', $from, $post['to'], $post['amount']); // confirmation step
            }
        }
    } catch (DomainError $e) {
        Session::flash('danger', $e->getMessage());
        if ($ptype && $isCustomer) View::redirect('transact.php?type=' . urlencode($ptype));
        View::redirect('transact.php?' . http_build_query(['type' => $type] + (preg_match('/^\d{10}$/', $post['account']) ? ['account' => $post['account']] : [])));
    }
}

$labels = ['deposit' => 'Deposit', 'withdrawal' => 'Withdraw', 'transfer' => 'Transfer'];
$icons = ['deposit' => 'deposit', 'withdrawal' => 'withdraw', 'transfer' => 'send'];
$threshold = Settings::money('approval_threshold', '50000.00');

/** Confirmation summary shared by the customer transfer and the employee deposit. */
function confirm_summary(array $q, string $title, array $rows): string
{
    $h = '<div class="confirm-sum"><div class="small">' . View::e($title) . '</div><div class="confirm-amount fig">' . View::e(Money::format($q['amount'])) . '</div></div><dl class="kv mb-3">';
    foreach ($rows as $k => $v) $h .= '<dt>' . View::e($k) . '</dt><dd>' . $v . '</dd>';
    $h .= '<dt>Fee</dt><dd>' . View::money($q['fee']) . '</dd></dl>';
    if ($q['needs_approval']) $h .= '<div class="alert alert-warning">' . Icon::svg('clock') . '<span>This amount needs manager approval. Funds move only after a manager approves it.</span></div>';
    return $h;
}

if ($isCustomer) {
    View::header('Move money', 'Deposit, withdraw or transfer between accounts.');
    if (!PinService::has($u['id'])): ?>
      <div class="alert alert-info" role="note"><?= Icon::svg('key') ?><span>You need a <a href="<?= View::e(View::url('pin.php')) ?>">transaction PIN</a> before you can move money.</span></div>
    <?php endif; ?>
    <nav class="seg" aria-label="Transaction type">
      <?php foreach ($labels as $k => $label): ?>
        <a class="<?= $type === $k ? 'active' : '' ?>" href="<?= View::e(View::url('transact.php?type=' . $k)) ?>"<?= $type === $k ? ' aria-current="page"' : '' ?>><?= Icon::svg($icons[$k], 'icon-sm') ?><?= View::e($label) ?></a>
      <?php endforeach; ?>
    </nav>
    <div class="grid grid-main">
    <?php if ($quote): ?>
      <?= Ui::panel('Confirm transfer', 'Check the details, then enter your PIN to send.') ?>
        <div class="panel-body">
          <?= confirm_summary($quote, 'You are sending', [
              'From' => '<span class="fig">' . View::e($quote['from']['account_number']) . '</span>',
              'To' => '<span class="fig">' . View::e($quote['to_number']) . '</span> <span class="text-muted">' . View::e($quote['to_name']) . '</span>',
              'Total debit' => '<strong>' . View::money($quote['total']) . '</strong>',
          ]) ?>
          <form method="post" class="needs-validation" novalidate><?= Csrf::field() ?>
            <input type="hidden" name="type" value="transfer"><input type="hidden" name="step" value="confirm">
            <?php foreach (['account', 'to', 'amount', 'description'] as $k): ?><input type="hidden" name="<?= $k ?>" value="<?= View::e($post[$k]) ?>"><?php endforeach; ?>
            <div class="mb-3 col-sm-6 px-0"><label class="form-label" for="pin">Transaction PIN</label>
              <input class="form-control" id="pin" name="pin" type="password" inputmode="numeric" required pattern="\d{4,6}" maxlength="6" autocomplete="off">
              <div class="invalid-feedback">Enter your 4–6 digit PIN.</div></div>
            <div class="d-flex flex-wrap gap-2"><?= Ui::submit('Confirm transfer', 'send') ?>
              <a class="btn btn-secondary" href="<?= View::e(View::url('transact.php?type=transfer')) ?>">Edit details</a></div>
          </form>
        </div>
      <?= Ui::panelEnd() ?>
    <?php elseif (!$accounts): ?>
      <?= Ui::panel($labels[$type]) ?><div class="panel-body"><?= Ui::empty('wallet', 'No open account', 'Open an account first.', '<a class="btn btn-primary btn-sm mt-2" href="' . View::e(View::url('accounts.php')) . '">Open an account</a>') ?></div><?= Ui::panelEnd() ?>
    <?php else: ?>
      <?= Ui::panel(['deposit' => 'Deposit money', 'withdrawal' => 'Withdraw cash', 'transfer' => 'Send a transfer'][$type],
          ['deposit' => 'Adds funds to one of your accounts.', 'withdrawal' => 'Takes funds out of one of your accounts.', 'transfer' => 'You will review the details before anything is sent.'][$type]) ?>
        <div class="panel-body">
        <form method="post" class="needs-validation row g-3" novalidate><?= Csrf::field() ?>
          <input type="hidden" name="type" value="<?= View::e($type) ?>">
          <div class="col-12"><label class="form-label" for="account"><?= $type === 'deposit' ? 'Deposit to' : 'From account' ?></label>
            <select class="form-select" id="account" name="account" required>
              <?php foreach ($accounts as $a): ?><option value="<?= (int)$a['id'] ?>"><?= View::e($a['account_number'] . ' (' . $a['type_name'] . '), ' . Money::format($a['balance']) . ($a['status'] !== 'Active' ? ', ' . $a['status'] : '')) ?></option><?php endforeach; ?>
            </select></div>
          <?php if ($type === 'transfer'): ?>
          <div class="col-12"><label class="form-label" for="to">Recipient account number</label>
            <input class="form-control fig" id="to" name="to" required pattern="\d{10}" maxlength="10" inputmode="numeric" placeholder="10 digits"><div class="invalid-feedback">Enter a 10-digit account number.</div></div>
          <?php endif; ?>
          <div class="col-md-6"><label class="form-label" for="amount">Amount (PHP)</label>
            <input class="form-control fig" id="amount" name="amount" required data-amount inputmode="decimal" maxlength="17" placeholder="0.00"><div class="invalid-feedback">Enter a positive amount with up to 2 decimals.</div></div>
          <div class="col-md-6"><label class="form-label" for="description">Note (optional)</label><input class="form-control" id="description" name="description" maxlength="255"></div>
          <?php if ($type !== 'transfer'): ?>
          <div class="col-md-6"><label class="form-label" for="pin">Transaction PIN</label>
            <input class="form-control" id="pin" name="pin" type="password" inputmode="numeric" required pattern="\d{4,6}" maxlength="6" autocomplete="off"><div class="invalid-feedback">Enter your 4–6 digit PIN.</div></div>
          <?php endif; ?>
          <div class="col-12"><?= $type === 'transfer' ? Ui::submit('Review transfer', 'chevron') : Ui::submit($labels[$type], $icons[$type], 'btn-primary', ' data-confirm-amount data-confirm="' . View::e(($type === 'deposit' ? 'Amounts' : 'Withdrawals') . ' below ' . Money::format($threshold) . ' are processed as soon as you confirm. Any fee is applied by the bank.') . '" data-confirm-title="' . View::e(($type === 'deposit' ? 'Deposit' : 'Withdraw') . ' this amount?') . '"') ?></div>
        </form>
        </div>
      <?= Ui::panelEnd() ?>
    <?php endif; ?>
      <?= Ui::panel('Good to know') ?>
        <div class="panel-body">
          <ul class="feed">
            <li><span class="feed-ico"><?= Icon::svg('approve', 'icon-sm') ?></span><div><strong>Manager approval</strong><span>Amounts of <?= View::e(Money::format($threshold)) ?> or more wait for a manager before funds move.</span></div></li>
            <li><span class="feed-ico"><?= Icon::svg('receipt', 'icon-sm') ?></span><div><strong>Fees and limits</strong><span>Fees and daily limits depend on the account type. Any fee is shown before you confirm a transfer.</span></div></li>
            <li><span class="feed-ico"><?= Icon::svg('shield', 'icon-sm') ?></span><div><strong>Security checks</strong><span>Unusual activity can be held for review or blocked by fraud rules.</span></div></li>
          </ul>
        </div>
      <?= Ui::panelEnd() ?>
    </div>
    <?php
} else {
    $q = mb_substr(Request::get('q'), 0, 60);
    $pick = $post['account'] !== '' ? $post['account'] : (preg_match('/^\d{10}$/', Request::get('account')) ? Request::get('account') : '');
    $picked = $pick !== '' ? AccountService::findByNumber($pick) : null;
    if ($picked) AccountService::authorize((int)$picked['id'], $u); // employees: assigned customers only
    $matches = $q !== '' ? CustomerService::directory($q, CustomerService::scopeFor($u), 20) : [];
    $staffLabels = ['deposit' => 'Record a deposit', 'withdrawal' => 'Record a withdrawal', 'transfer' => 'Transfer for a customer'];
    View::header($staffLabels[$type], $type === 'deposit' ? 'Find the customer, enter the cash amount, then confirm.'
        : 'Find the customer, enter the details, then the customer confirms with their transaction PIN.');
    $step = $quote ? 3 : ($picked ? 2 : 1);
    $keep = $pick !== '' ? ['account' => $pick] : [];
    if (count($staffTypes) > 1): ?>
    <nav class="seg" aria-label="Transaction type">
      <?php foreach ($staffTypes as $k): ?>
        <a class="<?= $type === $k ? 'active' : '' ?>" href="<?= View::e(View::url('transact.php?' . http_build_query(['type' => $k] + $keep))) ?>"<?= $type === $k ? ' aria-current="page"' : '' ?>><?= Icon::svg($icons[$k], 'icon-sm') ?><?= View::e($labels[$k]) ?></a>
      <?php endforeach; ?>
    </nav>
    <?php endif; ?>
    <ol class="stepper" aria-label="<?= View::e($labels[$type]) ?> steps">
      <?php foreach (['Find customer', $type === 'transfer' ? 'Enter recipient and amount' : 'Enter amount', 'Confirm'] as $i => $label): $n = $i + 1; ?>
        <li class="<?= $n < $step ? 'done' : ($n === $step ? 'on' : '') ?>"<?= $n === $step ? ' aria-current="step"' : '' ?>><span class="n"><?= $n < $step ? Icon::svg('check', 'icon-sm') : $n ?></span><?= View::e($label) ?></li>
      <?php endforeach; ?>
    </ol>
    <?php if ($quote): $a = $quote['from']; $out = $type !== 'deposit'; ?>
      <div class="grid grid-main">
      <?= Ui::panel(['deposit' => 'Confirm the deposit', 'withdrawal' => 'Confirm the withdrawal', 'transfer' => 'Confirm the transfer'][$type],
          $out ? 'Hand the screen to the customer to enter their PIN. Nothing is recorded until they do.' : 'Nothing is recorded until you confirm.') ?>
        <div class="panel-body">
          <?= confirm_summary($quote, ['deposit' => 'Cash deposit', 'withdrawal' => 'Cash withdrawal', 'transfer' => 'Transfer'][$type], array_filter([
              'Customer' => View::e($a['customer_name']) . ' <span class="text-muted fig">' . View::e($a['customer_no']) . '</span>',
              $out ? 'From' : 'Account' => '<span class="fig">' . View::e($a['account_number']) . '</span> ' . View::e($a['type_name']) . ' ' . Ui::status($a['status']),
              'To' => $type === 'transfer' ? '<span class="fig">' . View::e($quote['to_number']) . '</span> <span class="text-muted">' . View::e($quote['to_name']) . '</span>' : null,
              'Current balance' => View::money($a['balance']),
              'Total debit' => $out ? '<strong>' . View::money($quote['total']) . '</strong>' : null,
              'Note' => View::e($post['description'] !== '' ? $post['description'] : '—'),
          ], fn($v) => $v !== null)) ?>
          <form method="post" class="needs-validation" novalidate><?= Csrf::field() ?>
            <input type="hidden" name="type" value="<?= View::e($type) ?>"><input type="hidden" name="step" value="confirm">
            <?php foreach (['account', 'to', 'amount', 'description'] as $k): ?><input type="hidden" name="<?= $k ?>" value="<?= View::e($post[$k]) ?>"><?php endforeach; ?>
            <?php if ($out): ?>
            <div class="mb-3 col-sm-6 px-0"><label class="form-label" for="pin">Customer's transaction PIN</label>
              <input class="form-control" id="pin" name="pin" type="password" inputmode="numeric" required pattern="\d{4,6}" maxlength="6" autocomplete="off">
              <div class="form-text">The customer types this themselves. Wrong entries count toward their PIN lock.</div>
              <div class="invalid-feedback">Enter the customer's 4–6 digit PIN.</div></div>
            <?php endif; ?>
            <div class="d-flex flex-wrap gap-2"><?= Ui::submit(['deposit' => 'Confirm deposit', 'withdrawal' => 'Confirm withdrawal', 'transfer' => 'Confirm transfer'][$type], $out ? $icons[$type] : 'check') ?>
              <a class="btn btn-secondary" href="<?= View::e(View::url('transact.php?' . http_build_query(['type' => $type, 'account' => $a['account_number']]))) ?>">Edit details</a></div>
          </form>
        </div>
      <?= Ui::panelEnd() ?>
      <?= Ui::panel('What happens next') ?>
        <div class="panel-body"><ul class="feed">
          <li><span class="feed-ico"><?= Icon::svg('check', 'icon-sm') ?></span><div><strong>Completed</strong><span>Below <?= View::e(Money::format($threshold)) ?>, the balance updates immediately.</span></div></li>
          <li><span class="feed-ico"><?= Icon::svg('clock', 'icon-sm') ?></span><div><strong>Pending approval</strong><span>Larger amounts wait for a manager. You can't approve them.</span></div></li>
          <li><span class="feed-ico"><?= Icon::svg('shield', 'icon-sm') ?></span><div><strong>Blocked</strong><span>Fraud rules can stop a transaction. Blocked transactions never post.</span></div></li>
        </ul></div>
      <?= Ui::panelEnd() ?>
      </div>
    <?php else: ?>
      <div class="grid grid-2">
      <?= Ui::panel('Find the customer', 'Search by name, customer number or account number') ?>
        <div class="panel-body">
          <form method="get" role="search" class="d-flex gap-2 mb-3"><input type="hidden" name="type" value="<?= View::e($type) ?>">
            <input class="form-control" type="search" name="q" value="<?= View::e($q) ?>" placeholder="e.g. Cora or 1000000016" aria-label="Search customers" maxlength="60">
            <button class="btn btn-secondary" type="submit"><?= Icon::svg('search', 'icon-sm') ?>Search</button>
          </form>
          <?php if ($q !== '' && !$matches): ?><?= Ui::empty('users', 'No customers found', 'Check the spelling or search by account number.') ?><?php endif; ?>
          <?php if ($matches): ?><div class="acct-list">
            <?php foreach ($matches as $r): $sel = $picked && $picked['account_number'] === $r['account_number']; ?>
              <a class="acct<?= $sel ? ' selected' : '' ?>" href="<?= View::e(View::url('transact.php?' . http_build_query(['type' => $type, 'q' => $q, 'account' => $r['account_number']]))) ?>"<?= $sel ? ' aria-current="true"' : '' ?>>
                <span class="acct-ico"><?= Icon::svg('users') ?></span>
                <span><span class="acct-no"><?= View::e($r['full_name']) ?></span><span class="acct-sub"><span class="fig"><?= View::e($r['account_number']) ?></span> <?= View::e($r['type_name']) ?> <?= Ui::status($r['status']) ?></span></span>
                <span class="acct-bal"><?= View::e(Money::format($r['balance'])) ?></span></a>
            <?php endforeach; ?></div>
          <?php elseif ($q === ''): ?><p class="text-muted small mb-0">Search to list matching accounts, or type the account number directly.</p><?php endif; ?>
        </div>
      <?= Ui::panelEnd() ?>
      <?= Ui::panel(['deposit' => 'Deposit details', 'withdrawal' => 'Withdrawal details', 'transfer' => 'Transfer details'][$type], $picked ? 'For ' . $picked['customer_name'] : 'Choose an account first, or type its number') ?>
        <div class="panel-body">
          <?php if ($picked): ?>
            <div class="acct mb-3"><span class="acct-ico"><?= Icon::svg('wallet') ?></span>
              <span><span class="acct-no"><?= View::e($picked['account_number']) ?></span><span class="acct-sub"><?= View::e($picked['type_name']) ?> <?= Ui::status($picked['status']) ?></span></span>
              <span class="acct-bal"><?= View::e(Money::format($picked['balance'])) ?></span></div>
          <?php endif; ?>
          <form method="post" class="needs-validation row g-3" novalidate><?= Csrf::field() ?><input type="hidden" name="type" value="<?= View::e($type) ?>">
            <div class="col-md-6"><label class="form-label" for="account"><?= $type === 'deposit' ? 'Account number' : 'From account number' ?></label>
              <input class="form-control fig" id="account" name="account" required pattern="\d{10}" maxlength="10" inputmode="numeric" value="<?= View::e($pick) ?>"><div class="invalid-feedback">Enter a 10-digit account number.</div></div>
            <?php if ($type === 'transfer'): ?>
            <div class="col-md-6"><label class="form-label" for="to">Recipient account number</label>
              <input class="form-control fig" id="to" name="to" required pattern="\d{10}" maxlength="10" inputmode="numeric" placeholder="10 digits"><div class="invalid-feedback">Enter a 10-digit account number.</div></div>
            <?php endif; ?>
            <div class="col-md-6"><label class="form-label" for="amount"><?= $type === 'transfer' ? 'Amount (PHP)' : 'Cash amount (PHP)' ?></label>
              <input class="form-control fig" id="amount" name="amount" required data-amount inputmode="decimal" maxlength="17" placeholder="0.00"><div class="invalid-feedback">Enter a positive amount with up to 2 decimals.</div></div>
            <div class="col-12"><label class="form-label" for="description">Note</label><input class="form-control" id="description" name="description" maxlength="255" placeholder="<?= View::e(['deposit' => 'e.g. Over-the-counter cash deposit', 'withdrawal' => 'e.g. Over-the-counter cash withdrawal', 'transfer' => 'e.g. Rent for March'][$type]) ?>"></div>
            <div class="col-12 d-flex flex-wrap align-items-center gap-3"><?= Ui::submit('Review ' . ['deposit' => 'deposit', 'withdrawal' => 'withdrawal', 'transfer' => 'transfer'][$type], 'chevron') ?><span class="small text-muted"><?= $type === 'deposit' ? 'Recorded under your employee ID.' : 'Recorded under your employee ID; the customer confirms with their PIN.' ?></span></div>
          </form>
        </div>
      <?= Ui::panelEnd() ?>
      </div>
    <?php endif;
}
View::footer();
