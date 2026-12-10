<?php
// HTTP helpers for tier-4 acceptance tests (BANKSIM_BASE_URL). Creates its own uniquely named
// customers each run so it never depends on (or damages) existing demo data.
declare(strict_types=1);

final class Http
{
    public string $last = '';
    public int $code = 0;
    public string $url = '';
    public ?string $user = null;
    private string $jar;

    public function __construct(private string $ua = 'BankSim-Acceptance/1.0')
    {
        $this->jar = tempnam(sys_get_temp_dir(), 'bsjar');
    }

    public static function base(): string { return rtrim((string)getenv('BANKSIM_BASE_URL'), '/'); }

    private function req(string $path, ?array $post): string
    {
        $ch = curl_init(str_starts_with($path, 'http') ? $path : self::base() . '/' . ltrim($path, '/'));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5,
            CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_USERAGENT => $this->ua, CURLOPT_TIMEOUT => 60]);
        if ($post !== null) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post)); }
        $body = (string)curl_exec($ch);
        $this->code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $this->url = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        curl_close($ch);
        return $this->last = $body;
    }

    public function get(string $path): string { return $this->req($path, null); }

    /** POST with the CSRF token from the current page (or $from, fetched first). */
    public function post(string $path, array $fields, ?string $from = null, bool $csrf = true): string
    {
        if ($from !== null) $this->get($from);
        if ($csrf) $fields['_csrf'] = $this->csrf();
        return $this->req($path, $fields);
    }

    public function csrf(): string
    {
        if (!preg_match('/name="_csrf" value="([a-f0-9]{64})"/', $this->last, $m)) throw new AssertionError('no CSRF token on page ' . $this->url);
        return $m[1];
    }

    /**
     * The latest one-time code for this client's user: from the page in classroom-demo mode, otherwise
     * from the simulated SMS outbox on the server (the simulation's "phone"), as a real user would.
     */
    public function simOtp(?string $user = null): string
    {
        if (preg_match('/id="sim-otp">(\d{6})</', $this->last, $m)) return $m[1];
        $user ??= $this->user;
        $cfg = require dirname(__DIR__) . '/app/config/config.php';
        $file = $cfg['sms_outbox'];
        clearstatcache();
        foreach (array_reverse(is_file($file) ? file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : []) as $line) {
            $msg = json_decode($line, true);
            if (($msg['user'] ?? null) === $user) return (string)$msg['code'];
        }
        throw new AssertionError("no simulated OTP for $user (page {$this->url})");
    }

    public function login(string $user, string $pass = 'Passw0rd!'): void
    {
        $this->user = $user;
        $this->post('login.php', ['username' => $user, 'password' => $pass], 'login.php');
        if (!str_contains($this->url, 'otp.php')) throw new AssertionError("login for $user did not reach OTP step: " . strip_tags(flash($this->last)));
        $this->post('otp.php', ['code' => $this->simOtp()]);
        if (!str_contains($this->url, 'dashboard.php')) throw new AssertionError("OTP for $user failed: " . strip_tags(flash($this->last)));
    }

    public function logout(): void { $this->post('logout.php', [], 'dashboard.php'); }
}

function flash(string $html): string
{
    preg_match_all('/<div class="alert alert-(\w+)[^"]*" role="alert">(.*?)<\/div>/s', $html, $m);
    return implode(' | ', $m[2] ?? []);
}

function see(string $needle, Http $h, string $msg = ''): void
{
    if (!str_contains(html_entity_decode($h->last, ENT_QUOTES), $needle)) {
        throw new AssertionError(($msg ? "$msg: " : '') . "expected to see '$needle' on {$h->url} (HTTP {$h->code}); flash: " . strip_tags(flash($h->last)));
    }
}

function dont_see(string $needle, Http $h): void
{
    if (str_contains(html_entity_decode($h->last, ENT_QUOTES), $needle)) throw new AssertionError("did not expect '$needle' on {$h->url}");
}

/** Accounts visible on a customer's accounts.php: [number => id]. */
function my_accounts(Http $c): array
{
    $c->get('accounts.php');
    preg_match_all('/data-account="(\d{10})" data-account-id="(\d+)"/', $c->last, $m, PREG_SET_ORDER);
    $out = [];
    foreach ($m as $r) $out[$r[1]] = (int)$r[2];
    return $out;
}

/** Employee creates a fresh customer; customer logs in and sets PIN 1234. Returns [Http, username, accountNumber, accountId]. */
function new_customer(string $tag): array
{
    static $emp = null;
    if ($emp === null) { $emp = new Http(); $emp->login('employee'); }
    $u = 'at' . strtolower($tag) . bin2hex(random_bytes(3));
    $emp->post('customers.php', ['full_name' => "AT $tag Customer", 'email' => "$u@test.local", 'username' => $u, 'password' => 'Passw0rd1',
        'phone' => '0917-000-1234', 'address' => '', 'birth_date' => '', 'account_type' => '1'], 'customers.php');
    if (!str_contains($emp->url, 'customer.php?id=')) throw new AssertionError('customer creation failed: ' . strip_tags(flash($emp->last)));
    $c = new Http();
    $c->login($u, 'Passw0rd1');
    $c->post('pin.php', ['action' => 'set', 'pin' => '1234', 'pin_confirm' => '1234'], 'pin.php');
    $accts = my_accounts($c);
    $no = array_key_first($accts);
    return [$c, $u, $no, $accts[$no]];
}

/** Records an employee deposit and, if it needs approval, approves it as manager. */
function staff_deposit(string $accountNo, string $amount): string
{
    static $emp = null, $mgr = null;
    if ($emp === null) { $emp = new Http('BankSim-Acceptance-Emp'); $emp->login('employee'); }
    $emp->post('transact.php', ['type' => 'deposit', 'step' => 'confirm', 'account' => $accountNo, 'amount' => $amount, 'description' => 'AT funding'], 'transact.php');
    if (!preg_match('/Transaction (?:completed\. Reference )?(TXN\w{17})/', html_entity_decode(flash($emp->last)), $m)) throw new AssertionError('deposit failed: ' . strip_tags(flash($emp->last)));
    $id = (int)preg_replace('/\D/', '', parse_url($emp->url, PHP_URL_QUERY) ?? '');
    if (str_contains(flash($emp->last), 'pending')) {
        if ($mgr === null) { $mgr = new Http('BankSim-Acceptance-Mgr'); $mgr->login('manager'); }
        $mgr->post('approvals.php', ['id' => $id, 'decision' => 'approve', 'remarks' => 'AT funding'], 'approvals.php');
    }
    return $m[1];
}

function customer_txn(Http $c, string $type, array $fields): void
{
    $c->post('transact.php', ['type' => $type] + $fields, 'transact.php?type=' . $type);
}

function balance_of(Http $c, int $accountId): string
{
    $c->get('account.php?id=' . $accountId);
    if (!preg_match('/data-balance="(-?\d+\.\d{2})"/', $c->last, $m)) throw new AssertionError('balance not found');
    return $m[1];
}
