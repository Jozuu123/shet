<?php
declare(strict_types=1);

/** Server-side validation helpers. Each returns the clean value or throws DomainError. */
final class Validator
{
    public static function required(string $v, string $label, int $max = 120): string
    {
        $v = trim($v);
        if ($v === '') throw new DomainError("$label is required.");
        if (mb_strlen($v) > $max) throw new DomainError("$label must be at most $max characters.");
        return $v;
    }

    public static function optional(string $v, string $label, int $max = 255): ?string
    {
        $v = trim($v);
        if ($v === '') return null;
        if (mb_strlen($v) > $max) throw new DomainError("$label must be at most $max characters.");
        return $v;
    }

    public static function username(string $v): string
    {
        if (!preg_match('/^[A-Za-z0-9_.]{3,50}$/', $v)) throw new DomainError('Username must be 3-50 letters, digits, dots or underscores.');
        return $v;
    }

    public static function email(string $v): string
    {
        $v = trim($v);
        if (!filter_var($v, FILTER_VALIDATE_EMAIL) || strlen($v) > 120) throw new DomainError('Enter a valid email address.');
        return strtolower($v);
    }

    public static function password(string $v): string
    {
        if (strlen($v) < 8 || strlen($v) > 72 || !preg_match('/[A-Za-z]/', $v) || !preg_match('/\d/', $v)) {
            throw new DomainError('Password must be 8-72 characters and contain letters and digits.');
        }
        return $v;
    }

    public static function pin(string $v): string
    {
        if (!preg_match('/^\d{4,6}$/', $v)) throw new DomainError('Transaction PIN must be 4 to 6 digits.');
        return $v;
    }

    public static function phone(string $v): ?string
    {
        $v = trim($v);
        if ($v === '') return null;
        if (!preg_match('/^[0-9+\-() ]{7,30}$/', $v)) throw new DomainError('Enter a valid phone number.');
        return $v;
    }

    public static function date(string $v, string $label): ?string
    {
        $v = trim($v);
        if ($v === '') return null;
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
        if (!$d || $d->format('Y-m-d') !== $v) throw new DomainError("$label must be a valid date (YYYY-MM-DD).");
        return $v;
    }

    public static function oneOf(string $v, array $allowed, string $label): string
    {
        if (!in_array($v, $allowed, true)) throw new DomainError("Invalid $label.");
        return $v;
    }
}
