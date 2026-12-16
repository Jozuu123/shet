<?php
declare(strict_types=1);

/**
 * Presentation shell: sidebar, top header, flash messages, auth layout, error page.
 * All untrusted output goes through View::e() (CLAUDE.md rule 1). Components live in Ui.
 */
final class View
{
    private static bool $auth = false;

    public static function e($v): string
    {
        return htmlspecialchars((string)($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function money(?string $v): string { return '<span class="amt">' . self::e(Money::format($v)) . '</span>'; }

    public static function url(string $path): string { return Config::get('base_path', '') . '/' . ltrim($path, '/'); }

    /** Local asset URL with a modification-time version so browsers pick up new CSS/JS. */
    public static function asset(string $path): string
    {
        $file = dirname(__DIR__, 2) . '/public/' . $path;
        return self::url($path) . (is_file($file) ? '?v=' . filemtime($file) : '');
    }

    public static function redirect(string $path): void
    {
        header('Location: ' . self::url($path));
        exit;
    }

    public static function statusBadge(string $status): string { return Ui::status($status); }

    /** Sidebar entries: [href, label, icon, permission|null, group]. Visibility is permission-driven. */
    private static function navItems(): array
    {
        return [
            ['dashboard.php', 'Dashboard', 'home', null, 'main'],
            ['accounts.php', 'My accounts', 'wallet', 'accounts.own', 'main'],
            ['transact.php', 'Move money', 'swap', 'txn.own', 'main'],
            ['transactions.php', 'History', 'history', 'accounts.own', 'main'],
            ['pin.php', 'Transaction PIN', 'key', 'txn.own', 'main'],
            ['approvals.php', 'Approval center', 'approve', 'txn.approve', 'oversight'],
            ['fraud.php', 'Fraud monitor', 'radar', 'fraud.review', 'oversight'],
            ['customers.php', 'Customers', 'users', 'customers.view', 'banking'],
            ['registrations.php', 'Registrations', 'approve', 'customers.create', 'banking'],
            ['accounts.php', 'Accounts', 'bank', 'accounts.view_all', 'banking'],
            ['transact.php', 'Move money', 'swap', 'txn.deposit_any', 'banking'],
            ['transactions.php', 'Transactions', 'receipt', 'txn.view_all', 'banking'],
            ['reports.php', 'Reports', 'chart', 'reports.view', 'oversight'],
            ['audit.php', 'Audit trail', 'audit', 'audit.view', 'oversight'],
            ['users.php', 'Users & roles', 'userCog', 'users.manage', 'admin'],
            ['settings.php', 'Configuration', 'sliders', 'settings.manage', 'admin'],
            ['backup.php', 'Backups', 'database', 'backup.manage', 'admin'],
        ];
    }

    /** Detail pages highlight their parent section. */
    private static function activeFor(string $self): string
    {
        return ['account.php' => 'accounts.php', 'statement.php' => 'accounts.php', 'customer.php' => 'customers.php',
                'transaction.php' => 'transactions.php'][$self] ?? $self;
    }

    public static function nav(): array
    {
        $out = [];
        foreach (self::navItems() as $item) {
            if ($item[3] === null || Rbac::can($item[3])) $out[] = $item;
        }
        return $out;
    }

    private static function head(string $title): void
    {
        ?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="dark">
<title><?= self::e($title) ?> | SECUREBANK</title>
<link rel="stylesheet" href="<?= self::e(self::asset('assets/css/bootstrap.min.css')) ?>">
<link rel="stylesheet" href="<?= self::e(self::asset('assets/css/app.css')) ?>">
</head>
<?php
    }

    private static function flashes(): void
    {
        $f = Session::takeFlash();
        if (!$f) return;
        $ico = ['success' => 'check', 'danger' => 'xCircle', 'warning' => 'alert', 'info' => 'info'];
        echo '<div class="flash-stack d-print-none">';
        foreach ($f as [$type, $msg]) {
            echo '<div class="alert alert-' . self::e($type) . '" role="alert">' . Icon::svg($ico[$type] ?? 'info', 'icon') . '<span>' . self::e($msg) . '</span></div>';
        }
        echo '</div>';
    }

    /** Opens the application shell. $lede is a one-line description under the page title. */
    public static function header(string $title, string $lede = ''): void
    {
        $u = Auth::user();
        if ($u === null) { self::authHeader($title); return; }
        $self = self::activeFor(basename($_SERVER['SCRIPT_NAME'] ?? ''));
        $unread = Notify::unreadCount($u['id']);
        $counts = [];
        if (Rbac::can('txn.approve')) $counts['approvals.php'] = (int)Db::value("SELECT COUNT(*) FROM transactions WHERE status = 'Pending'");
        if (Rbac::can('fraud.review')) $counts['fraud.php'] = (int)Db::value("SELECT COUNT(*) FROM fraud_alerts WHERE review_status = 'open'");
        $latest = Db::all('SELECT id, title, message, created_at, is_read FROM notifications WHERE user_id = ? ORDER BY id DESC LIMIT 5', [$u['id']]);
        $groups = ['main' => null, 'banking' => 'Banking', 'oversight' => 'Oversight', 'admin' => 'Administration'];
        $search = $u['role'] === 'customer'
            ? ['transactions.php', 'Search your transactions']
            : (Rbac::can('customers.view') ? ['customers.php', 'Search customers'] : null);
        self::head($title);
        ?>
<body>
<a class="visually-hidden-focusable btn btn-primary position-absolute m-2" href="#content">Skip to content</a>
<div class="shell" id="shell">
  <aside class="sidebar" id="sidebar" aria-label="Main navigation">
    <a class="brand" href="<?= self::e(self::url('dashboard.php')) ?>">
      <span class="brand-mark"><?= Icon::svg('bank') ?></span>
      <span class="brand-name">SECUREBANK<span class="brand-sub">Banking simulation</span></span>
    </a>
    <?php foreach ($groups as $g => $label):
        $items = array_filter(self::nav(), fn($i) => $i[4] === $g);
        if (!$items) continue; ?>
      <nav>
        <?php if ($label): ?><div class="nav-group-label"><?= self::e($label) ?></div><?php endif; ?>
        <ul class="side-nav">
        <?php foreach ($items as [$href, $label2, $icon]): $on = $self === $href; ?>
          <li><a class="side-link<?= $on ? ' active' : '' ?>" href="<?= self::e(self::url($href)) ?>"<?= $on ? ' aria-current="page"' : '' ?>>
            <?= Icon::svg($icon) ?><span><?= self::e($label2) ?></span>
            <?php if (!empty($counts[$href])): ?><span class="count" aria-label="<?= (int)$counts[$href] ?> waiting"><?= (int)$counts[$href] ?></span><?php endif; ?>
          </a></li>
        <?php endforeach; ?>
        </ul>
      </nav>
    <?php endforeach; ?>
    <div class="side-user">
      <span class="avatar" aria-hidden="true"><?= self::e(Ui::initials($u['full_name'])) ?></span>
      <div class="who"><div class="name"><?= self::e($u['full_name']) ?></div><div class="role"><?= self::e($u['role_label']) ?></div></div>
      <form method="post" action="<?= self::e(self::url('logout.php')) ?>"><?= Csrf::field() ?>
        <button class="btn btn-secondary btn-sm w-100" type="submit" data-confirm="You'll need your password and a new verification code to sign back in." data-confirm-title="Log out of SECUREBANK?" data-confirm-ok="Log out"><?= Icon::svg('logout', 'icon-sm') ?>Log out</button></form>
    </div>
  </aside>
  <div class="scrim" id="scrim" hidden></div>
  <div class="main">
    <header class="topbar">
      <button class="icon-btn menu-toggle" type="button" id="menu-toggle" aria-controls="sidebar" aria-expanded="false" aria-label="Open navigation"><?= Icon::svg('menu') ?></button>
      <div class="page-heading"><h1><?= self::e($title) ?></h1><?php if ($lede !== ''): ?><p><?= self::e($lede) ?></p><?php endif; ?></div>
      <?php if ($search): ?>
      <form class="top-search" method="get" action="<?= self::e(self::url($search[0])) ?>" role="search">
        <?= Icon::svg('search') ?><input class="form-control" type="search" name="q" placeholder="<?= self::e($search[1]) ?>" aria-label="<?= self::e($search[1]) ?>" value="<?= self::e($self === $search[0] && is_string($_GET['q'] ?? null) ? $_GET['q'] : '') ?>" maxlength="60">
      </form>
      <?php endif; ?>
      <div class="pop">
        <button class="icon-btn" type="button" data-pop="notif-panel" aria-expanded="false" aria-label="Notifications, <?= (int)$unread ?> unread">
          <?= Icon::svg('bell') ?><?php if ($unread): ?><span class="dot"><?= $unread > 9 ? '9+' : (int)$unread ?></span><?php endif; ?>
        </button>
        <div class="pop-panel" id="notif-panel" hidden>
          <div class="pop-head"><span>Notifications</span><a class="small" href="<?= self::e(self::url('notifications.php')) ?>">View all</a></div>
          <?php foreach ($latest as $n): ?>
            <a class="pop-item" href="<?= self::e(self::url('notifications.php')) ?>">
              <div class="t"><?= $n['is_read'] ? '' : '<span class="status status--info me-1">New</span>' ?><?= self::e($n['title']) ?></div>
              <div class="m"><?= self::e($n['message']) ?></div><div class="d"><?= self::e(Ui::when($n['created_at'])) ?></div></a>
          <?php endforeach; ?>
          <?php if (!$latest): ?><div class="empty"><strong>You're all caught up</strong>New alerts appear here.</div><?php endif; ?>
        </div>
      </div>
      <div class="pop">
        <button class="profile-btn" type="button" data-pop="profile-panel" aria-expanded="false" aria-label="Account menu">
          <span class="avatar"><?= self::e(Ui::initials($u['full_name'])) ?></span>
          <span class="who"><?= self::e($u['full_name']) ?><small><?= self::e($u['role_label']) ?></small></span>
        </button>
        <div class="pop-panel" id="profile-panel" hidden>
          <div class="pop-head"><span><?= self::e($u['username']) ?></span></div>
          <?php if ($u['role'] === 'customer'): ?><a class="pop-item" href="<?= self::e(self::url('pin.php')) ?>">Transaction PIN</a><?php endif; ?>
          <a class="pop-item" href="<?= self::e(self::url('change_password.php')) ?>">Change password</a>
          <a class="pop-item" href="<?= self::e(self::url('notifications.php')) ?>">Notification center</a>
        </div>
      </div>
    </header>
    <main class="content" id="content">
<?php
        self::flashes();
    }

    /** Split-screen layout for sign-in, OTP, registration and recovery. */
    public static function authHeader(string $title, bool $wide = false): void
    {
        self::$auth = true;
        self::head($title);
        ?>
<body>
<div class="auth<?= $wide ? ' auth-wide' : '' ?>">
  <section class="auth-art d-print-none" aria-hidden="true">
    <span class="brand"><span class="brand-mark"><?= Icon::svg('bank') ?></span><span class="brand-name">SECUREBANK</span></span>
    <div>
      <h2>Banking operations, safely simulated.</h2>
      <p>Accounts, transfers, approvals and fraud monitoring on a local training bank. No real money moves.</p>
    </div>
    <div class="auth-facts"><span class="chip"><?= Icon::svg('lock', 'icon-sm') ?>Hashed passwords and PINs</span><span class="chip"><?= Icon::svg('approve', 'icon-sm') ?>Manager approvals</span><span class="chip"><?= Icon::svg('radar', 'icon-sm') ?>Fraud rules</span></div>
  </section>
  <main class="auth-pane" id="content">
    <a class="brand d-lg-none" href="<?= self::e(self::url('login.php')) ?>"><span class="brand-mark"><?= Icon::svg('bank') ?></span><span class="brand-name">SECUREBANK</span></a>
<?php
        self::flashes();
    }

    public static function footer(): void
    {
        if (self::$auth) {
            ?>
  </main>
</div>
<script src="<?= self::e(self::asset('assets/js/app.js')) ?>"></script>
</body>
</html><?php
            return;
        }
        ?>
    </main>
    <footer class="app-footer d-print-none">Banking System Simulation for training use. No real money is processed.</footer>
  </div>
</div>
<script src="<?= self::e(self::asset('assets/js/app.js')) ?>"></script>
</body>
</html><?php
    }

    public static function errorPage(int $code, string $title, string $msg): void
    {
        if (headers_sent()) { echo '<div class="alert alert-danger" role="alert">' . self::e($msg) . '</div>'; return; }
        try { self::header($title); } catch (Throwable $e) { echo '<!doctype html><title>' . self::e($title) . '</title><main>'; }
        echo '<div class="card error-card"><div class="error-code">' . (int)$code . '</div><h2 class="h4 mt-3">' . self::e($title)
            . '</h2><p>' . self::e($msg) . '</p><a class="btn btn-primary" href="' . self::e(self::url(Auth::user() ? 'dashboard.php' : 'login.php')) . '">'
            . (Auth::user() ? 'Back to dashboard' : 'Go to sign in') . '</a></div>';
        try { self::footer(); } catch (Throwable $e) { echo '</main>'; }
    }

    public static function options(array $opts, ?string $selected): string
    {
        $h = '';
        foreach ($opts as $v => $label) {
            $h .= '<option value="' . self::e($v) . '"' . ((string)$v === (string)$selected ? ' selected' : '') . '>' . self::e($label) . '</option>';
        }
        return $h;
    }
}
