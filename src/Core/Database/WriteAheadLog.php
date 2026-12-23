<?php

declare(strict_types=1);

namespace App\Core\Database;

/**
 * Gives the room of a database's write-ahead log back to the disk.
 *
 * A `VACUUM` writes every page of the database to the log before it can commit. On a disk without
 * room for that it fails, and SQLite then keeps the log at the size it reached, because the next
 * writes use the same bytes again. The disk stays full for as long as the log stands, so no webhook
 * leaves a receipt and no log line is written until somebody makes room by hand.
 *
 * The log can be emptied only while the database itself needs no new page, so it is emptied before the
 * work that can fill the disk, and once more when that work failed.
 */
final class WriteAheadLog
{
    private function __construct() {}

    /**
     * Compacts the database `$schema` with a `VACUUM`, and gives back the room it took when it fails.
     *
     * @return string|null why it failed, as SQLite says it, or null
     */
    public static function vacuum(SqliteConnection $db, string $schema): ?string
    {
        self::empty($db, $schema);
        if ($db->exec($schema === RuntimeDatabase::SCHEMA_ALIAS ? 'VACUUM "runtime"' : 'VACUUM') !== false) {
            return null;
        }
        $reason = $db->lastErrorMsg();
        self::empty($db, $schema);

        return $reason;
    }

    /**
     * Writes what the log holds into the database and cuts the log to nothing. It is best effort, because a
     * reader of an older state keeps the log, and the next commit then goes on in it as it would have.
     */
    public static function empty(SqliteConnection $db, string $schema): void
    {
        $db->exec($schema === RuntimeDatabase::SCHEMA_ALIAS ? 'PRAGMA "runtime".wal_checkpoint(TRUNCATE)' : 'PRAGMA main.wal_checkpoint(TRUNCATE)');
    }
}
