<?php
declare(strict_types=1);

/** Money as 2-decimal strings using bcmath. Never floats (CLAUDE.md rule 3). */
final class Money
{
    public const MAX = '9999999999999.99';

    /** Validates user input; returns canonical "123.45" or throws DomainError. */
    public static function parse($input): string
    {
        $s = trim((string)$input);
        $s = str_replace(',', '', $s);
        if (!preg_match('/^\d{1,13}(\.\d{1,2})?$/', $s)) {
            throw new DomainError('Enter a valid amount (up to 2 decimal places).');
        }
        $v = bcadd($s, '0', 2);
        if (bccomp($v, '0', 2) <= 0) throw new DomainError('Amount must be greater than zero.');
        return $v;
    }

    public static function add(string $a, string $b): string { return bcadd($a, $b, 2); }
    public static function sub(string $a, string $b): string { return bcsub($a, $b, 2); }
    public static function cmp(string $a, string $b): int { return bccomp($a, $b, 2); }

    /** $amount * $percent / 100, rounded half-up to cents. */
    public static function percent(string $amount, string $percent): string
    {
        $raw = bcdiv(bcmul($amount, $percent, 6), '100', 6);
        return self::round($raw);
    }

    public static function round(string $v): string
    {
        $half = (bccomp($v, '0', 6) >= 0) ? '0.005' : '-0.005';
        return bcadd(bcadd($v, $half, 6), '0', 2);
    }

    public static function format(?string $v): string
    {
        $v = $v ?? '0.00';
        $neg = str_starts_with($v, '-');
        $v = ltrim($v, '-');
        [$int, $dec] = array_pad(explode('.', $v), 2, '00');
        $int = number_format((int)$int, 0, '.', ','); // integer part only; no float math on cents
        return ($neg ? '-' : '') . 'PHP ' . $int . '.' . str_pad(substr($dec, 0, 2), 2, '0');
    }
}
