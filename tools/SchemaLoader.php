<?php
declare(strict_types=1);

/** Loads database/schema.sql + seed.sql into a PDO connection (used by setup and tests). */
final class SchemaLoader
{
    public static function statements(string $file): array
    {
        $sql = file_get_contents($file);
        $sql = preg_replace('/^\s*--.*$/m', '', $sql);
        $parts = preg_split('/;\s*(\r?\n|$)/', $sql);
        return array_values(array_filter(array_map('trim', $parts), fn($s) => $s !== ''));
    }

    public static function load(PDO $pdo, string $root, bool $seed = true): void
    {
        foreach (self::statements("$root/database/schema.sql") as $s) $pdo->exec($s);
        if ($seed) foreach (self::statements("$root/database/seed.sql") as $s) $pdo->exec($s);
        foreach (glob("$root/database/migrations/*.sql") ?: [] as $m) {
            foreach (self::statements($m) as $s) $pdo->exec($s);
        }
    }
}
