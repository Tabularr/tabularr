<?php

declare(strict_types=1);

namespace Tests\Support\Database;

use App\Core\Database\SqliteFileSwap;

/** Writes what is parked with a waiting restore, or removes it for ''. */
final class ParkedCompanions
{
    private function __construct() {}

    public static function config(string $dbPath, string $contents): bool
    {
        return self::write(SqliteFileSwap::pendingConfigPath($dbPath), $contents);
    }

    public static function serving(string $dbPath, string $contents): bool
    {
        return self::write(SqliteFileSwap::pendingServingPath($dbPath), $contents);
    }

    public static function report(string $dbPath, string $contents): bool
    {
        return self::write(SqliteFileSwap::pendingReportPath($dbPath), $contents);
    }

    private static function write(string $path, string $contents): bool
    {
        if ($contents !== '') {
            return file_put_contents($path, $contents) !== false;
        }

        return !is_file($path) || unlink($path);
    }
}
