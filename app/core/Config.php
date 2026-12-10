<?php
declare(strict_types=1);

final class Config
{
    private static array $c = [];

    public static function load(array $c): void { self::$c = $c; }

    /** Dot-path lookup, e.g. Config::get('db.dsn'). */
    public static function get(string $key, $default = null)
    {
        $v = self::$c;
        foreach (explode('.', $key) as $k) {
            if (!is_array($v) || !array_key_exists($k, $v)) return $default;
            $v = $v[$k];
        }
        return $v;
    }

    public static function set(string $key, $value): void
    {
        $ref = &self::$c;
        foreach (explode('.', $key) as $k) {
            if (!isset($ref[$k]) || !is_array($ref[$k])) $ref[$k] = $ref[$k] ?? [];
            $ref = &$ref[$k];
        }
        $ref = $value;
    }
}
