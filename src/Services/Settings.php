<?php
declare(strict_types=1);

class Settings
{
    public static function get(string $key, string $default = ''): string
    {
        static $cache = null;
        if ($cache === null) {
            $cache = [];
            foreach (Database::conn()->query('SELECT key, value FROM settings') as $row) {
                $cache[$row['key']] = $row['value'];
            }
        }
        return $cache[$key] ?? $default;
    }

    public static function set(string $key, string $value): void
    {
        $stmt = Database::conn()->prepare(
            'INSERT INTO settings (key, value) VALUES (?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value'
        );
        $stmt->execute([$key, $value]);
    }
}