<?php
declare(strict_types=1);

/** Reads system_settings (admin-configurable). Cached per request. */
final class Settings
{
    private static ?array $cache = null;

    public static function all(): array
    {
        if (self::$cache === null) {
            self::$cache = [];
            foreach (Db::all('SELECT setting_key, setting_value FROM system_settings') as $r) {
                self::$cache[$r['setting_key']] = $r['setting_value'];
            }
        }
        return self::$cache;
    }

    public static function get(string $k, ?string $default = null): ?string { return self::all()[$k] ?? $default; }
    public static function int(string $k, int $default): int { $v = self::get($k); return $v === null ? $default : (int)$v; }
    public static function money(string $k, string $default): string { $v = self::get($k); return $v === null ? $default : bcadd($v, '0', 2); }
    public static function clear(): void { self::$cache = null; }
}
