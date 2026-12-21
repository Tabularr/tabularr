<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\SqliteConnection;
use App\Library\Owed\OwedWorkLedger;
use PHPUnit\Framework\Assert;

/**
 * Gives a test the owed work R125OwedWorkFromRuntimeIntoTheLedger moved from runtime.db into the owed
 * work ledger as views of their own, with the columns the runtime tables had, so a test that writes or
 * reads one owed piece of work keeps reading as the domain speaks: `owed_speech_profiles`,
 * `owed_sidecar_moves`, `owed_media_manager_reads`, and `owed_media_server_reads`.
 *
 * Each view is temporary to the connection, and its triggers write each insert, update, and delete
 * through to the ledger rows of its reason, where the code under test reads them, with the number 0 of
 * the ledger's sequence, which any write of the code under test passes.
 */
final class RuntimeOwedWorkViews
{
    /** The views this class creates. */
    public const array VIEWS = ['owed_speech_profiles', 'owed_sidecar_moves', 'owed_media_manager_reads', 'owed_media_server_reads'];

    /**
     * Creates the owed work ledger with the indexes of the reasons it took from runtime.db, then the
     * views, for a test that builds its main database by hand.
     */
    public static function createWithLedger(SqliteConnection $db): void
    {
        // The indexes the ledger was given when other tables moved into it, such as the one a read of one
        // path seeks by name, come with it. Their triggers name tables this connection does not hold.
        $ledgerIndexes = array_filter(
            CurrentSchema::movedOwedWorkStatements(),
            static fn(string $sql): bool => str_starts_with($sql, 'CREATE INDEX') && str_contains($sql, ' ON scan_owed_work_items('),
        );
        foreach ([...CurrentSchema::owedWorkStatements(), ...CurrentSchema::runtimeOwedWorkStatements(), ...$ledgerIndexes] as $sql) {
            Assert::assertTrue($db->exec($sql), $db->lastErrorMsg());
        }
        self::create($db);
    }

    /** Creates the views, or keeps them when the connection has them already. */
    public static function create(SqliteConnection $db): void
    {
        $speech = "'" . OwedWorkLedger::SPEECH_PROFILE . "'";
        $sidecar = "'" . OwedWorkLedger::SIDECAR_MOVE . "'";
        $manager = "'" . OwedWorkLedger::MEDIA_MANAGER_READ . "'";
        $server = "'" . OwedWorkLedger::MEDIA_SERVER_READ . "'";
        $statements = [
            "CREATE TEMP VIEW IF NOT EXISTS owed_speech_profiles AS
             SELECT subject_id AS media_file_id, json_extract(detail, '$.subtitle_language') AS subtitle_language,
                    json_extract(detail, '$.audio_stream') AS audio_stream, written_at AS asked_at,
                    json_extract(detail, '$.refused_kind') AS refused_kind, json_extract(detail, '$.refused_at') AS refused_at
               FROM main.scan_owed_work_items WHERE reason = {$speech}",
            "CREATE TEMP TRIGGER IF NOT EXISTS owed_speech_profiles_insert INSTEAD OF INSERT ON owed_speech_profiles BEGIN
                 INSERT OR REPLACE INTO main.scan_owed_work_items (reason, source, subject_id, subject_path, detail, attempts, written_at, written_seq)
                 VALUES ({$speech}, '', NEW.media_file_id, '',
                         json_object('subtitle_language', NEW.subtitle_language, 'audio_stream', NEW.audio_stream, 'refused_kind', NEW.refused_kind, 'refused_at', NEW.refused_at),
                         CASE WHEN NEW.refused_kind IS NULL THEN 0 ELSE 1 END, NEW.asked_at, 0);
             END",
            "CREATE TEMP TRIGGER IF NOT EXISTS owed_speech_profiles_update INSTEAD OF UPDATE ON owed_speech_profiles BEGIN
                 UPDATE main.scan_owed_work_items SET written_at = NEW.asked_at, attempts = CASE WHEN NEW.refused_kind IS NULL THEN 0 ELSE 1 END,
                        detail = json_set(detail, '$.subtitle_language', NEW.subtitle_language, '$.audio_stream', NEW.audio_stream,
                                          '$.refused_kind', NEW.refused_kind, '$.refused_at', NEW.refused_at)
                  WHERE reason = {$speech} AND subject_id = OLD.media_file_id;
             END",
            "CREATE TEMP TRIGGER IF NOT EXISTS owed_speech_profiles_delete INSTEAD OF DELETE ON owed_speech_profiles BEGIN
                 DELETE FROM main.scan_owed_work_items WHERE reason = {$speech} AND subject_id = OLD.media_file_id;
             END",
            "CREATE TEMP VIEW IF NOT EXISTS owed_sidecar_moves AS
             SELECT subject_id AS id, subject_path AS video_path, json_extract(detail, '$.new_video_path') AS new_video_path,
                    json_extract(detail, '$.moves') AS moves_json, json_extract(detail, '$.worker_pid') AS worker_pid,
                    json_extract(detail, '$.worker_start_mark') AS worker_start_mark, json_extract(detail, '$.written_at') AS written_at,
                    json_extract(detail, '$.unfinished_since') AS unfinished_since
               FROM main.scan_owed_work_items WHERE reason = {$sidecar}",
            "CREATE TEMP TRIGGER IF NOT EXISTS owed_sidecar_moves_update INSTEAD OF UPDATE ON owed_sidecar_moves BEGIN
                 UPDATE main.scan_owed_work_items SET subject_path = NEW.video_path,
                        detail = json_set(detail, '$.new_video_path', NEW.new_video_path, '$.moves', NEW.moves_json, '$.worker_pid', NEW.worker_pid,
                                          '$.worker_start_mark', NEW.worker_start_mark, '$.written_at', NEW.written_at, '$.unfinished_since', NEW.unfinished_since)
                  WHERE reason = {$sidecar} AND subject_id = OLD.id;
             END",
            "CREATE TEMP TRIGGER IF NOT EXISTS owed_sidecar_moves_delete INSTEAD OF DELETE ON owed_sidecar_moves BEGIN
                 DELETE FROM main.scan_owed_work_items WHERE reason = {$sidecar} AND subject_id = OLD.id;
             END",
            "CREATE TEMP VIEW IF NOT EXISTS owed_media_manager_reads AS
             SELECT subject_path AS title_path, written_at AS owed_at, attempts AS reads, json_extract(detail, '$.read_at') AS read_at,
                    due_at AS next_read_at, json_extract(detail, '$.rescan_asked_at') AS rescan_asked_at,
                    json_extract(detail, '$.rescanned_at') AS rescanned_at
               FROM main.scan_owed_work_items WHERE reason = {$manager}",
            "CREATE TEMP TRIGGER IF NOT EXISTS owed_media_manager_reads_insert INSTEAD OF INSERT ON owed_media_manager_reads BEGIN
                 INSERT OR REPLACE INTO main.scan_owed_work_items (reason, source, subject_id, subject_path, detail, attempts, due_at, written_at, written_seq)
                 VALUES ({$manager}, '', 0, NEW.title_path,
                         json_object('read_at', NEW.read_at, 'rescan_asked_at', NEW.rescan_asked_at, 'rescanned_at', NEW.rescanned_at),
                         COALESCE(NEW.reads, 0), NEW.next_read_at, COALESCE(NEW.owed_at, '2026-01-01 00:00:00'), 0);
             END",
            "CREATE TEMP TRIGGER IF NOT EXISTS owed_media_manager_reads_update INSTEAD OF UPDATE ON owed_media_manager_reads BEGIN
                 UPDATE main.scan_owed_work_items SET subject_path = NEW.title_path, written_at = NEW.owed_at, attempts = NEW.reads, due_at = NEW.next_read_at,
                        detail = json_object('read_at', NEW.read_at, 'rescan_asked_at', NEW.rescan_asked_at, 'rescanned_at', NEW.rescanned_at)
                  WHERE reason = {$manager} AND subject_path = OLD.title_path;
             END",
            "CREATE TEMP TRIGGER IF NOT EXISTS owed_media_manager_reads_delete INSTEAD OF DELETE ON owed_media_manager_reads BEGIN
                 DELETE FROM main.scan_owed_work_items WHERE reason = {$manager} AND subject_path = OLD.title_path;
             END",
            "CREATE TEMP VIEW IF NOT EXISTS owed_media_server_reads AS
             SELECT CAST(source AS INTEGER) AS connection_id, subject_id AS media_file_id, subject_path AS title_path, written_at AS owed_at,
                    attempts AS reads, due_at AS next_read_at, json_extract(detail, '$.rescan_asked_at') AS rescan_asked_at,
                    json_extract(detail, '$.app_change') AS app_change, json_extract(detail, '$.remote_library_id') AS remote_library_id,
                    json_extract(detail, '$.library_mark') AS library_mark, json_extract(detail, '$.scan_mark') AS scan_mark,
                    json_extract(detail, '$.first_fill') AS first_fill
               FROM main.scan_owed_work_items WHERE reason = {$server}",
            "CREATE TEMP TRIGGER IF NOT EXISTS owed_media_server_reads_insert INSTEAD OF INSERT ON owed_media_server_reads BEGIN
                 INSERT OR REPLACE INTO main.scan_owed_work_items (reason, source, subject_id, subject_path, detail, attempts, due_at, written_at, written_seq)
                 VALUES ({$server}, CAST(NEW.connection_id AS TEXT), NEW.media_file_id, NEW.title_path,
                         json_object('rescan_asked_at', NEW.rescan_asked_at, 'app_change', COALESCE(NEW.app_change, 0), 'remote_library_id', NEW.remote_library_id,
                                     'library_mark', NEW.library_mark, 'scan_mark', NEW.scan_mark, 'first_fill', COALESCE(NEW.first_fill, 0)),
                         COALESCE(NEW.reads, 0), NEW.next_read_at, NEW.owed_at, 0);
             END",
            "CREATE TEMP TRIGGER IF NOT EXISTS owed_media_server_reads_update INSTEAD OF UPDATE ON owed_media_server_reads BEGIN
                 UPDATE main.scan_owed_work_items SET source = CAST(NEW.connection_id AS TEXT), subject_id = NEW.media_file_id, subject_path = NEW.title_path,
                        written_at = NEW.owed_at, attempts = NEW.reads, due_at = NEW.next_read_at,
                        detail = json_object('rescan_asked_at', NEW.rescan_asked_at, 'app_change', NEW.app_change, 'remote_library_id', NEW.remote_library_id,
                                             'library_mark', NEW.library_mark, 'scan_mark', NEW.scan_mark, 'first_fill', NEW.first_fill)
                  WHERE reason = {$server} AND source = CAST(OLD.connection_id AS TEXT) AND subject_id = OLD.media_file_id;
             END",
            "CREATE TEMP TRIGGER IF NOT EXISTS owed_media_server_reads_delete INSTEAD OF DELETE ON owed_media_server_reads BEGIN
                 DELETE FROM main.scan_owed_work_items WHERE reason = {$server} AND source = CAST(OLD.connection_id AS TEXT) AND subject_id = OLD.media_file_id;
             END",
        ];
        foreach ($statements as $sql) {
            Assert::assertTrue($db->exec($sql), $db->lastErrorMsg());
        }
    }
}
