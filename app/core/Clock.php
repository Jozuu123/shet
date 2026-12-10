<?php
declare(strict_types=1);

/** Injectable clock so OTP expiry, limits and lockouts are testable. */
final class Clock
{
    private static ?DateTimeImmutable $fixed = null;

    public static function now(): DateTimeImmutable
    {
        return self::$fixed ?? new DateTimeImmutable('now');
    }

    public static function set(?DateTimeImmutable $t): void { self::$fixed = $t; }

    public static function sql(?DateTimeImmutable $t = null): string
    {
        return ($t ?? self::now())->format('Y-m-d H:i:s');
    }

    public static function today(): string { return self::now()->format('Y-m-d'); }
}
