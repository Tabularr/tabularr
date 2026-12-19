<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Database\SqliteConnection;
use App\Library\Owed\OwedWorkLedger;
use PHPUnit\Framework\Assert;

/**
 * Gives a test the owed work V363OwedTablesIntoTheLedger moved into the owed work ledger as rows of
 * their own, with the columns they had, so a test that writes or reads one debt keeps reading as the
 * domain speaks: `owed_title_merges`, `owed_connection_title_merges`, `owed_file_dates`,
 * `owed_media_manager_paths`, and `owed_trash_records`.
 *
 * Each view is temporary to the connection, and its triggers write each insert and delete through to
 * the ledger rows of its reason, where the code under test reads them, with the number 0 of the
 * ledger's sequence, which any write of the code under test passes. A title merge's generation is the
 * number of its last write.
 */
final class OwedWorkViews
{
    /** The views this class creates, which a test that takes the ledger away drops first. */
    public const array VIEWS = ['owed_title_merges', 'owed_connection_title_merges', 'owed_file_dates', 'owed_media_manager_paths', 'owed_trash_records'];

    /** Drops these views and those of {@see RuntimeOwedWorkViews}, which {@see create()} makes too. */
    public static function drop(SqliteConnection $db): void
    {
        foreach ([...self::VIEWS, ...RuntimeOwedWorkViews::VIEWS] as $view) {
            Assert::assertTrue($db->exec('DROP VIEW IF EXISTS temp.' . $view), $db->lastErrorMsg());
        }
    }

    public static function create(SqliteConnection $db): void
    {
        $merge = "'" . OwedWorkLedger::TITLE_MERGE . "'";
        $connection = "'" . OwedWorkLedger::CONNECTION_TITLE_MERGES . "'";
        $dates = "'" . OwedWorkLedger::FILE_ADDED_DATES . "'";
        $paths = "'" . OwedWorkLedger::MEDIA_MANAGER_PATH . "'";
        $trash = "'" . OwedWorkLedger::TRASH_RECORD . "'";
        $statements = [
            "CREATE TEMP VIEW owed_title_merges AS
             SELECT subject_id AS media_title_id, written_at AS owed_at, written_seq AS generation, CAST(detail AS INTEGER) AS data_went
               FROM main.scan_owed_work_items WHERE reason = {$merge}",
            "CREATE TEMP TRIGGER owed_title_merges_insert INSTEAD OF INSERT ON owed_title_merges BEGIN
                 INSERT OR REPLACE INTO main.scan_owed_work_items (reason, source, subject_id, subject_path, detail, written_at, written_seq)
                 VALUES ({$merge}, '', NEW.media_title_id, '', CAST(COALESCE(NEW.data_went, 1) AS TEXT), COALESCE(NEW.owed_at, '2026-01-01 00:00:00'), COALESCE(NEW.generation, 0));
             END",
            "CREATE TEMP TRIGGER owed_title_merges_delete INSTEAD OF DELETE ON owed_title_merges BEGIN
                 DELETE FROM main.scan_owed_work_items WHERE reason = {$merge} AND subject_id = OLD.media_title_id;
             END",
            "CREATE TEMP VIEW owed_connection_title_merges AS
             SELECT written_seq AS id, subject_id AS connection_id FROM main.scan_owed_work_items WHERE reason = {$connection}",
            "CREATE TEMP TRIGGER owed_connection_title_merges_insert INSTEAD OF INSERT ON owed_connection_title_merges BEGIN
                 INSERT OR REPLACE INTO main.scan_owed_work_items (reason, source, subject_id, subject_path, written_at, written_seq)
                 VALUES ({$connection}, '', NEW.connection_id, '', '2026-01-01 00:00:00', 0);
             END",
            "CREATE TEMP TRIGGER owed_connection_title_merges_delete INSTEAD OF DELETE ON owed_connection_title_merges BEGIN
                 DELETE FROM main.scan_owed_work_items WHERE reason = {$connection} AND subject_id = OLD.connection_id;
             END",
            "CREATE TEMP VIEW owed_file_dates AS
             SELECT subject_id AS connection_id, CAST(detail AS INTEGER) AS after_file_id FROM main.scan_owed_work_items WHERE reason = {$dates}",
            "CREATE TEMP TRIGGER owed_file_dates_insert INSTEAD OF INSERT ON owed_file_dates BEGIN
                 INSERT OR REPLACE INTO main.scan_owed_work_items (reason, source, subject_id, subject_path, detail, written_at, written_seq)
                 VALUES ({$dates}, '', NEW.connection_id, '', CAST(COALESCE(NEW.after_file_id, 0) AS TEXT), '2026-01-01 00:00:00', 0);
             END",
            "CREATE TEMP TRIGGER owed_file_dates_delete INSTEAD OF DELETE ON owed_file_dates BEGIN
                 DELETE FROM main.scan_owed_work_items WHERE reason = {$dates} AND subject_id = OLD.connection_id;
             END",
            "CREATE TEMP VIEW owed_media_manager_paths AS
             SELECT subject_id AS media_title_id, CAST(source AS INTEGER) AS connection_id, json_extract(detail, '$.remote_id') AS remote_id,
                    json_extract(detail, '$.from_path') AS from_path, written_at AS owed_at, json_extract(detail, '$.attempted_at') AS attempted_at,
                    json_extract(detail, '$.last_error') AS last_error
               FROM main.scan_owed_work_items WHERE reason = {$paths}",
            "CREATE TEMP TRIGGER owed_media_manager_paths_insert INSTEAD OF INSERT ON owed_media_manager_paths BEGIN
                 INSERT OR REPLACE INTO main.scan_owed_work_items (reason, source, subject_id, subject_path, detail, written_at, written_seq)
                 VALUES ({$paths}, CAST(NEW.connection_id AS TEXT), NEW.media_title_id, '',
                         json_object('remote_id', CAST(NEW.remote_id AS TEXT), 'from_path', NEW.from_path, 'attempted_at', NEW.attempted_at, 'last_error', NEW.last_error),
                         NEW.owed_at, 0);
             END",
            "CREATE TEMP TRIGGER owed_media_manager_paths_delete INSTEAD OF DELETE ON owed_media_manager_paths BEGIN
                 DELETE FROM main.scan_owed_work_items WHERE reason = {$paths} AND source = CAST(OLD.connection_id AS TEXT) AND subject_id = OLD.media_title_id;
             END",
            "CREATE TEMP VIEW owed_trash_records AS
             SELECT id, subject_path AS trash_path, json_extract(detail, '$.source_path') AS source_path, json_extract(detail, '$.anchor_path') AS anchor_path,
                    json_extract(detail, '$.role') AS role, subject_id AS media_file_id, json_extract(detail, '$.original_path') AS original_path,
                    json_extract(detail, '$.held_title_path') AS held_title_path, CAST(source AS INTEGER) AS job_id, json_extract(detail, '$.task_key') AS task_key,
                    json_extract(detail, '$.owner_pid') AS owner_pid, json_extract(detail, '$.owner_start') AS owner_start, written_at AS created_at
               FROM main.scan_owed_work_items WHERE reason = {$trash}",
            "CREATE TEMP TRIGGER owed_trash_records_update INSTEAD OF UPDATE ON owed_trash_records BEGIN
                 UPDATE main.scan_owed_work_items SET subject_path = NEW.trash_path,
                        detail = json_set(detail, '$.source_path', NEW.source_path, '$.held_title_path', NEW.held_title_path, '$.owner_pid', NEW.owner_pid, '$.owner_start', NEW.owner_start)
                  WHERE id = OLD.id;
             END",
            "CREATE TEMP TRIGGER owed_trash_records_delete INSTEAD OF DELETE ON owed_trash_records BEGIN
                 DELETE FROM main.scan_owed_work_items WHERE id = OLD.id;
             END",
        ];
        foreach ($statements as $sql) {
            Assert::assertTrue($db->exec($sql), $db->lastErrorMsg());
        }
        RuntimeOwedWorkViews::create($db);
    }
}
