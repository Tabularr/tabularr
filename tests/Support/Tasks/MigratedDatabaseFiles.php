<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\Core\Database\SqliteConnection;

/**
 * The database files that the application's migrations made for the first test of a process, handed
 * to each test after it as files of its own.
 *
 * Every step of the migrations takes about half a second on a new database, which a class of two
 * thousand tests waited for two thousand times. The migrations still run for each test. On these
 * files they find every step done, so a test gets the database it got before, only sooner.
 */
final class MigratedDatabaseFiles
{
    /** @var array<string, array<string, string>> the content of each file by its name, for each kind of set-up */
    private static array $files = [];

    /**
     * Writes the kept files into a test's own empty folder, or nothing for the first test.
     *
     * @param string $kind Set-ups that migrate the same databases share a kind.
     */
    public static function putInto(string $directory, string $kind): void
    {
        foreach (self::$files[$kind] ?? [] as $name => $content) {
            file_put_contents($directory . '/' . $name, $content);
        }
    }

    /** Whether the files of a kind are kept, so what a set-up seeds beside the migrations is in them already. */
    public static function holds(string $kind): bool
    {
        return isset(self::$files[$kind]);
    }

    /** Keeps the files of a folder whose databases were just migrated, once in a process. */
    public static function keep(string $directory, SqliteConnection $main, string $kind): void
    {
        if (isset(self::$files[$kind])) {
            return;
        }
        // The rows stand in the write-ahead log until a checkpoint writes them into the file.
        $main->exec('PRAGMA wal_checkpoint(TRUNCATE)');
        foreach (glob($directory . '/*.db') ?: [] as $path) {
            self::$files[$kind][basename($path)] = (string) file_get_contents($path);
        }
    }
}
