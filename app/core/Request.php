<?php
declare(strict_types=1);

final class Request
{
    public static function ip(): string
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '0.0.0.0';
    }

    public static function userAgent(): string
    {
        $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? 'unknown');
        return mb_substr($ua === '' ? 'unknown' : $ua, 0, 255);
    }

    public static function isPost(): bool { return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'; }
    public static function post(string $k, string $d = ''): string { $v = $_POST[$k] ?? $d; return is_string($v) ? trim($v) : $d; }
    public static function get(string $k, string $d = ''): string { $v = $_GET[$k] ?? $d; return is_string($v) ? trim($v) : $d; }
    public static function int(string $k, int $d = 0, string $src = 'get'): int
    {
        $v = ($src === 'post' ? $_POST : $_GET)[$k] ?? null;
        return (is_string($v) && ctype_digit($v)) ? (int)$v : $d;
    }
}
