<?php

declare(strict_types=1);

namespace Tests\Support\Database;

use App\Core\Database\SqliteConnection;
use PHPUnit\Framework\Assert;

/**
 * Builds SQLite files in the states {@see \App\Core\Database\DatabaseFileInspector} tells apart.
 *
 * Each writes a rollback-journal database, so the damage lands in the main file and no
 * write-ahead log replays over it. Each returns the path it wrote.
 */
final class DatabaseFileFixtures
{
    /** A sound database with one table and one row. */
    public static function usable(string $path): string
    {
        $db = new SqliteConnection($path);
        $db->exec('PRAGMA journal_mode=DELETE');
        $db->exec('CREATE TABLE t(id INTEGER PRIMARY KEY, v TEXT)');
        $db->exec("INSERT INTO t(v) VALUES ('kept')");
        $db->close();

        return $path;
    }

    /** A database with a header and no tables, as an open that ends before the schema is built leaves it. */
    public static function headerOnly(string $path): string
    {
        $db = new SqliteConnection($path);
        $db->exec('PRAGMA journal_mode=WAL');
        $db->close();

        return $path;
    }

    /** Text with no SQLite header, which SQLite reports as "not a database". */
    public static function garbage(string $path): string
    {
        file_put_contents($path, str_repeat('This is not a database. ', 400));

        return $path;
    }

    /** A sound database whose first page past the header is overwritten, so reading the schema fails as malformed. */
    public static function schemaDamaged(string $path): string
    {
        self::usable($path);
        self::overwrite($path, 100, 4096 - 100);

        return $path;
    }

    /**
     * A database whose schema reads fine and whose 20th page is overwritten.
     *
     * Opening it passes, and `PRAGMA quick_check` reports the damage as rows.
     */
    public static function dataDamaged(string $path): string
    {
        $db = new SqliteConnection($path);
        $db->exec('PRAGMA page_size=1024');
        $db->exec('PRAGMA journal_mode=DELETE');
        $db->exec('CREATE TABLE t(id INTEGER PRIMARY KEY, v TEXT)');
        $db->exec('CREATE INDEX t_v ON t(v)');
        $db->exec('BEGIN');
        for ($i = 0; $i < 2000; $i++) {
            $db->exec("INSERT INTO t(v) VALUES ('" . str_repeat(chr(65 + $i % 26), 40) . "')");
        }
        $db->exec('COMMIT');
        $db->close();
        self::overwrite($path, 19 * 1024, 1024);

        return $path;
    }

    /**
     * A database whose table has a NOT NULL column and whose 20th page, a leaf of that table,
     * is overwritten.
     *
     * `PRAGMA quick_check` reads every row of a table with a NOT NULL column, and the read
     * that reaches the overwritten leaf stops the check with "database disk image is
     * malformed", so the check fails instead of returning rows, as it does on the events
     * table of a damaged runtime.db.
     */
    public static function leafDamaged(string $path): string
    {
        $db = new SqliteConnection($path);
        $db->exec('PRAGMA page_size=1024');
        $db->exec('PRAGMA journal_mode=DELETE');
        $db->exec('CREATE TABLE events(id INTEGER PRIMARY KEY, message TEXT NOT NULL)');
        $db->exec('BEGIN');
        for ($i = 0; $i < 2000; $i++) {
            $db->exec("INSERT INTO events(message) VALUES ('" . str_repeat(chr(65 + $i % 26), 40) . "')");
        }
        $db->exec('COMMIT');
        $db->close();
        self::overwrite($path, 19 * 1024, 1024);

        return $path;
    }

    private static function overwrite(string $path, int $offset, int $length): void
    {
        $handle = fopen($path, 'r+b');
        Assert::assertIsResource($handle, 'Could not open ' . $path . ' to damage it.');
        fseek($handle, $offset);
        fwrite($handle, str_repeat("\xFF", $length));
        fclose($handle);
    }
}
