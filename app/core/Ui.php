<?php
declare(strict_types=1);

/**
 * Reusable presentation components. Every method returns escaped HTML built from
 * real data passed in by the page; nothing here queries or invents figures.
 */
final class Ui
{
    /** status => [tone, icon, label]. Color is always paired with an icon and a text label. */
    private const STATUS = [
        'Completed' => ['ok', 'check', 'Completed'],
        'Approved'  => ['info', 'activity', 'Approved, processing'],
        'Pending'   => ['warn', 'clock', 'Pending approval'],
        'Rejected'  => ['bad', 'xCircle', 'Rejected'],
        'Blocked'   => ['bad', 'shield', 'Blocked'],
        'Failed'    => ['bad', 'alert', 'Failed'],
        'Cancelled' => ['neutral', 'minus', 'Cancelled'],
        'Reversed'  => ['neutral', 'undo', 'Reversed'],
        'Active'    => ['ok', 'check', 'Active'],
        'active'    => ['ok', 'check', 'Active'],
        'Inactive'  => ['neutral', 'minus', 'Inactive'],
        'inactive'  => ['neutral', 'minus', 'Inactive'],
        'Locked'    => ['bad', 'lock', 'Locked'],
        'Closed'    => ['neutral', 'minus', 'Closed'],
        'Verified'  => ['ok', 'check', 'Verified'],
        'open'      => ['warn', 'flag', 'Open'],
        'confirmed' => ['bad', 'alert', 'Confirmed'],
        'dismissed' => ['neutral', 'check', 'Dismissed'],
        'flag'      => ['warn', 'flag', 'Review'],
        'block'     => ['bad', 'shield', 'Block'],
        'approved'  => ['ok', 'check', 'Approved'],
        'rejected'  => ['bad', 'xCircle', 'Rejected'],
    ];

    public static function status(string $s): string
    {
        [$tone, $icon, $label] = self::STATUS[$s] ?? ['neutral', 'info', ucfirst($s)];
        return '<span class="status status--' . $tone . '">' . Icon::svg($icon, 'icon-sm') . View::e($label) . '</span>';
    }

    public static function initials(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $first = $parts[0] ?? '';
        $last = count($parts) > 1 ? end($parts) : '';
        return mb_strtoupper(mb_substr($first, 0, 1) . mb_substr((string)$last, 0, 1));
    }

    /** Friendly timestamp: "Today, 14:05", "Yesterday, 09:12" or "3 Dec 2026, 14:05". */
    public static function when(?string $ts): string
    {
        if (!$ts) return '—';
        $d = new DateTimeImmutable($ts);
        $today = Clock::today();
        $day = $d->format('Y-m-d');
        if ($day === $today) return 'Today, ' . $d->format('H:i');
        if ($day === Clock::now()->modify('-1 day')->format('Y-m-d')) return 'Yesterday, ' . $d->format('H:i');
        return $d->format('j M Y, H:i');
    }

    public static function mask(string $accountNo): string { return '•••• ' . substr($accountNo, -4); }

    public static function statCard(string $label, string $value, string $icon, string $tone = '', string $noteHtml = ''): string
    {
        return '<div class="card stat"><div class="stat-top"><span>' . View::e($label) . '</span><span class="stat-ico ' . View::e($tone) . '">'
            . Icon::svg($icon) . '</span></div><div class="stat-value' . (mb_strlen($value) > 13 ? ' long' : '') . '">' . View::e($value) . '</div>'
            . ($noteHtml !== '' ? '<div class="stat-note">' . $noteHtml . '</div>' : '') . '</div>';
    }

    /** Card section with a heading, optional description and optional header actions (HTML). */
    public static function panel(string $title, string $desc = '', string $actionsHtml = '', string $class = ''): string
    {
        return '<section class="card ' . View::e($class) . '"><div class="panel-head"><div><h2>' . View::e($title) . '</h2>'
            . ($desc !== '' ? '<p>' . View::e($desc) . '</p>' : '') . '</div>' . $actionsHtml . '</div>';
    }

    public static function panelEnd(): string { return '</section>'; }

    public static function empty(string $icon, string $title, string $text = '', string $actionHtml = ''): string
    {
        return '<div class="empty"><span class="e-ico">' . Icon::svg($icon) . '</span><strong>' . View::e($title) . '</strong>'
            . ($text !== '' ? '<span>' . View::e($text) . '</span>' : '') . $actionHtml . '</div>';
    }

    public static function quick(string $href, string $icon, string $title, string $sub, bool $alt = false): string
    {
        return '<a class="quick' . ($alt ? ' alt' : '') . '" href="' . View::e(View::url($href)) . '"><span class="q-ico">' . Icon::svg($icon)
            . '</span><span>' . View::e($title) . '<small>' . View::e($sub) . '</small></span></a>';
    }

    public static function accountCard(array $a, bool $mask = false): string
    {
        $no = $mask ? self::mask($a['account_number']) : $a['account_number'];
        return '<a class="acct" href="' . View::e(View::url('account.php?id=' . (int)$a['id'])) . '" aria-label="Account ' . View::e($a['account_number']) . '">'
            . '<span class="acct-ico">' . Icon::svg($a['type_name'] === 'Checking' ? 'card' : 'wallet') . '</span>'
            . '<span><span class="acct-no">' . View::e($no) . '</span><span class="acct-sub">' . View::e($a['type_name']) . ' ' . self::status($a['status']) . '</span></span>'
            . '<span class="acct-bal">' . View::e(Money::format($a['balance'])) . '</span></a>';
    }

    /** Direction of a transaction from the viewer's accounts: 'in', 'out' or 'xfer' (staff view). */
    public static function direction(array $t, ?array $mine): string
    {
        if ($t['txn_type'] === 'deposit') return 'in';
        if ($t['txn_type'] === 'withdrawal') return 'out';
        if ($mine === null) return 'xfer';
        $toMine = in_array((int)$t['to_account_id'], $mine, true);
        $fromMine = in_array((int)$t['from_account_id'], $mine, true);
        if ($toMine && !$fromMine) return 'in';
        if ($fromMine && !$toMine) return 'out';
        return 'xfer';
    }

    /**
     * Transaction table. $mine = viewer's account ids (customer perspective: signed amounts),
     * or null for staff. Becomes stacked cards on phones (.table-cards).
     */
    public static function txnTable(array $rows, ?array $mine = null, bool $showBy = false, string $emptyText = 'Transactions will appear here once money moves.'): string
    {
        if (!$rows) return self::empty('receipt', 'No transactions yet', $emptyText);
        $icons = ['in' => 'deposit', 'out' => 'withdraw', 'xfer' => 'swap'];
        $h = '<div class="table-responsive"><table class="table table-hover table-cards"><thead><tr><th>Type</th><th>Reference</th><th>Accounts</th><th>Date</th>'
            . ($showBy ? '<th>Initiated by</th>' : '') . '<th class="text-end">Amount</th><th>Status</th></tr></thead><tbody>';
        foreach ($rows as $t) {
            $dir = self::direction($t, $mine);
            $sign = $mine === null ? '' : ($dir === 'in' ? '+' : ($dir === 'out' ? '−' : ''));
            $route = trim(($t['from_number'] ?? '') . ($t['from_number'] && $t['to_number'] ? ' to ' : '') . ($t['to_number'] ?? ''));
            $h .= '<tr><td><span class="txn-type"><span class="t-ico ' . $dir . '">' . Icon::svg($icons[$dir], 'icon-sm') . '</span>' . View::e(ucfirst($t['txn_type'])) . '</span></td>'
                . '<td class="c-right"><a class="ref" href="' . View::e(View::url('transaction.php?id=' . (int)$t['id'])) . '">' . View::e($t['reference_no']) . '</a></td>'
                . '<td class="c-hide fig small">' . View::e($route ?: '—') . '</td>'
                . '<td data-k="" class="small">' . View::e(self::when($t['created_at'])) . '</td>'
                . ($showBy ? '<td class="c-hide small">' . View::e($t['initiated_by_name']) . '</td>' : '')
                . '<td class="text-end c-right"><span class="amt ' . ($sign === '+' ? 'in' : '') . '">' . $sign . View::e(Money::format($t['amount'])) . '</span>'
                . ($t['fee'] !== '0.00' ? '<span class="cell-sub">fee ' . View::e(Money::format($t['fee'])) . '</span>' : '') . '</td>'
                . '<td>' . self::status($t['status']) . '</td></tr>';
        }
        return $h . '</tbody></table></div>';
    }

    /**
     * Chart card body. $type: line | bar | donut. $data is real, server-computed data:
     *   line/bar: ['labels'=>[...], 'series'=>[['name'=>..,'color'=>..,'values'=>[...]], ...]]
     *   donut:    ['items'=>[['name'=>..,'color'=>..,'value'=>..], ...], 'unit'=>'count'|'money']
     */
    public static function chart(string $id, string $type, array $data, string $aria, string $size = ''): string
    {
        $json = json_encode(['type' => $type] + $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $canvas = '<script type="application/json" id="' . View::e($id) . '">' . $json . '</script>'
            . '<div class="chart-wrap ' . View::e($size) . '"><canvas data-chart="' . View::e($id) . '" role="img" aria-label="' . View::e($aria) . '"></canvas><div class="chart-tip" hidden></div></div>';
        if ($type === 'donut') {
            $total = '0';
            foreach ($data['items'] as $it) $total = bcadd($total, (string)$it['value'], 2);
            $leg = '<div class="donut-legend">';
            foreach ($data['items'] as $it) {
                $v = ($data['unit'] ?? 'count') === 'money' ? Money::format((string)$it['value']) : number_format((int)$it['value']);
                $pct = bccomp($total, '0', 2) > 0 ? (int)bcdiv(bcadd(bcmul((string)$it['value'], '100', 4), bcdiv($total, '2', 4), 4), $total, 0) : 0;
                $leg .= '<div class="row-l"><span><span class="sw legend-sw" data-color="' . View::e($it['color']) . '"></span>' . View::e($it['name']) . '</span><span class="v">' . View::e($v) . ' <span class="text-muted">' . $pct . '%</span></span></div>';
            }
            return '<div class="donut-wrap">' . $canvas . $leg . '</div></div>';
        }
        $leg = '<div class="legend mt-2">';
        foreach ($data['series'] as $s) $leg .= '<span><span class="sw legend-sw" data-color="' . View::e($s['color']) . '"></span>' . View::e($s['name']) . '</span>';
        return $canvas . $leg . '</div>';
    }

    /** Segmented range filter (7/30/90 days) that keeps other query params. */
    public static function rangeFilter(int $current, array $choices = [7, 30, 90]): string
    {
        $h = '<nav class="seg mb-0" aria-label="Chart range">';
        foreach ($choices as $d) {
            $q = array_merge(array_filter($_GET, 'is_string'), ['range' => (string)$d]);
            $h .= '<a class="' . ($d === $current ? 'active' : '') . '" href="?' . View::e(http_build_query($q)) . '"' . ($d === $current ? ' aria-current="true"' : '') . '>' . $d . ' days</a>';
        }
        return $h . '</nav>';
    }

    /** Password input with a show/hide control (FormInput). $attrs is trusted, page-authored attribute HTML. */
    public static function password(string $id, string $name, string $label, string $attrs = '', string $help = ''): string
    {
        return '<div class="mb-3"><label class="form-label" for="' . View::e($id) . '">' . View::e($label) . '</label><div class="pw-field">'
            . '<input class="form-control" id="' . View::e($id) . '" name="' . View::e($name) . '" type="password" ' . $attrs . '>'
            . '<button class="pw-toggle" type="button" data-reveal="' . View::e($id) . '" aria-label="Show password" aria-pressed="false">'
            . '<span class="when-hidden">' . Icon::svg('eye', 'icon-sm') . '</span><span class="when-shown" hidden>' . Icon::svg('eyeOff', 'icon-sm') . '</span></button>'
            . ($help !== '' ? '<div class="invalid-feedback">' . View::e($help) . '</div>' : '') . '</div></div>';
    }

    /** Primary submit button with a loading spinner (shown by app.js on submit). */
    /**
     * Where the one-time code went. Shows the code itself only in classroom-demo mode (Otp::onScreen);
     * otherwise tells the user it was sent to their registered phone (the simulated SMS outbox).
     */
    public static function otpNotice(?string $code): string
    {
        if ($code !== null && $code !== '' && Otp::onScreen()) {
            return '<div class="otp-demo" role="note"><div class="lbl">' . Icon::svg('info', 'icon-sm')
                . 'Simulated SMS shown on screen (classroom demo mode)</div><div class="otp-box" id="sim-otp">' . View::e($code) . '</div></div>';
        }
        return '<div class="otp-sent" role="note">' . Icon::svg('send', 'icon-sm') . '<div><b>We sent a 6-digit code to your registered phone.</b>'
            . '<div class="small text-muted">Simulation: phone messages go to the SMS outbox on the server. The operator reads it with <code>php tools/outbox.php</code>.</div></div></div>';
    }

    public static function submit(string $label, string $icon = '', string $class = 'btn-primary', string $extra = ''): string
    {
        return '<button class="btn ' . View::e($class) . '" type="submit"' . $extra . '>' . ($icon ? Icon::svg($icon, 'icon-sm') : '')
            . '<span>' . View::e($label) . '</span>' . Icon::svg('spinner', 'icon-sm spin') . '</button>';
    }
}
