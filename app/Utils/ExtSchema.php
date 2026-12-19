<?php

namespace App\Utils;

use Illuminate\Support\Facades\DB;

/**
 * Applies the per-feature schema files in database/ext/*.sql (sorted by name).
 *
 * Every file must be idempotent: it runs on install AND on every
 * `php artisan v2board:update`. Use CREATE TABLE IF NOT EXISTS for tables;
 * for new columns on existing tables write a plain ALTER TABLE ... ADD ...
 * (the "Duplicate column" error on re-run is ignored, as in update.sql).
 * Statements are separated by ";" at end of line. Lines starting with "--"
 * are comments.
 */
class ExtSchema
{
    public static function files(): array
    {
        $files = glob(base_path('database/ext/*.sql')) ?: [];
        sort($files);
        return $files;
    }

    public static function statements(string $sql): array
    {
        $lines = array_filter(preg_split('/\r?\n/', $sql), function ($line) {
            return !preg_match('/^\s*--/', $line);
        });
        $parts = preg_split('/;\s*(\r?\n|$)/', implode("\n", $lines));
        return array_values(array_filter(array_map('trim', $parts), 'strlen'));
    }

    /**
     * @param bool $strict throw on errors other than "already exists" style ones (used by tests)
     * @return array list of error messages that were ignored
     */
    public static function apply(bool $strict = false): array
    {
        $ignored = [];
        foreach (self::files() as $file) {
            foreach (self::statements(file_get_contents($file)) as $statement) {
                try {
                    DB::unprepared($statement);
                } catch (\Throwable $e) {
                    $message = $e->getMessage();
                    $benign = preg_match('/Duplicate (column|key)|already exists|check that (column\/key|it) exists|Can\'t DROP/i', $message);
                    if ($strict && !$benign) {
                        throw new \RuntimeException(basename($file) . ': ' . $message, 0, $e);
                    }
                    $ignored[] = basename($file) . ': ' . $message;
                }
            }
        }
        return $ignored;
    }
}
