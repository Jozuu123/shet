<?php
declare(strict_types=1);

final class Csrf
{
    public static function token(): string
    {
        if (empty($_SESSION['_csrf'])) $_SESSION['_csrf'] = bin2hex(random_bytes(32));
        return $_SESSION['_csrf'];
    }

    public static function field(): string
    {
        return '<input type="hidden" name="_csrf" value="' . View::e(self::token()) . '">';
    }

    public static function valid(?string $t): bool
    {
        return is_string($t) && !empty($_SESSION['_csrf']) && hash_equals($_SESSION['_csrf'], $t);
    }

    public static function verifyOrDie(): void
    {
        if (!self::valid($_POST['_csrf'] ?? null)) {
            http_response_code(403);
            View::errorPage(403, 'Invalid request', 'Your form session expired or the request was not trusted. Please go back, reload and try again.');
            exit;
        }
    }
}
