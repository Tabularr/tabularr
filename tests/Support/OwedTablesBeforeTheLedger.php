<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\SqliteConnection;
use PHPUnit\Framework\Assert;

/**
 * Gives a freshly built database the owed tables it held before V363OwedTablesIntoTheLedger moved
 * them into the owed work ledger, so a test of an older step meets the tables that step was written
 * against: `media_title_owed_merges`, `connection_owed_title_merges`, `connection_owed_file_dates`,
 * `mediamanager_owed_paths`, and `media_owed_trash_records`, with the triggers that wrote or settled
 * them, while the ledger has none of the indexes and triggers V363 gives it.
 */
final class OwedTablesBeforeTheLedger
{
    public static function create(SqliteConnection $db): void
    {
        $statements = [
            'DROP INDEX IF EXISTS idx_scan_owed_work_items_path',
            'DROP INDEX IF EXISTS idx_scan_owed_work_items_remote',
            'DROP TRIGGER IF EXISTS connections_file_added_in_use',
            'DROP TRIGGER IF EXISTS scan_owed_work_items_settle_trash_entry',
            'DROP TRIGGER IF EXISTS scan_owed_work_items_settle_trash_entry_path',
            'DROP TRIGGER IF EXISTS scan_owed_work_items_settle_trash_copy',
            'CREATE TABLE media_title_owed_merges (media_title_id INTEGER PRIMARY KEY, owed_at TEXT NOT NULL, generation INTEGER NOT NULL DEFAULT 1,
                data_went INTEGER NOT NULL DEFAULT 1, FOREIGN KEY (media_title_id) REFERENCES media_titles(id))',
            'CREATE TABLE connection_owed_title_merges (id INTEGER PRIMARY KEY AUTOINCREMENT, connection_id INTEGER NOT NULL UNIQUE)',
            'CREATE TABLE connection_owed_file_dates (connection_id INTEGER PRIMARY KEY, after_file_id INTEGER NOT NULL DEFAULT 0)',
            "CREATE TRIGGER connections_file_added_in_use AFTER UPDATE OF enabled, deleted_at ON connections
                WHEN EXISTS (SELECT 1 FROM mediaserver_files WHERE connection_id = NEW.id)
                BEGIN INSERT INTO connection_owed_file_dates (connection_id, after_file_id) VALUES (NEW.id, 0)
                      ON CONFLICT(connection_id) DO UPDATE SET after_file_id = 0; END",
            CurrentSchema::mediaManagerOwedPathsDdl(),
            CurrentSchema::mediaOwedTrashRecordsDdl(),
        ];
        foreach ($statements as $sql) {
            Assert::assertTrue($db->exec($sql), $sql . ' ' . $db->lastErrorMsg());
        }
    }
}
