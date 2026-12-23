<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeMigrationStep;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Moves the rest of the owed work runtime.db kept into the main database's ledger
 * `scan_owed_work_items`, each table a reason of its own, and drops the tables it came from with
 * their indexes. Main step V366 gave the ledger the indexes these rows are read by.
 *
 * The pairs of items a scan's relinks moved files between, `scan_owed_handovers`, become
 * `title-handover` rows whose source is the start of the scan, whose subject is the title of the
 * first item, which the files left, whose subject path is the second item's ID, and whose detail is
 * the count of files. The title folders a media manager owes a read, `mediamanager_owed_reads`, become
 * `media-manager-read` rows of the title folder, and the files a media server owes a read,
 * `mediaserver_owed_reads`, `media-server-read` rows whose source is the connection, whose subject is
 * the file, and whose subject path is the title folder. The reads of both are the attempts, the next
 * read the due time, and the other columns the detail. The sidecars a stopped task owes a move, `media_file_owed_sidecar_moves`, become
 * `sidecar-move` rows whose subject is the row's ID, and the ledger's sequence moves past the highest
 * ID, because a new row takes the number of its write as its ID. The videos whose speech profile
 * something asked for, `media_file_owed_speech_profiles`, become `speech-profile` rows of the file,
 * with one attempt when the ask was refused. {@see \App\Library\Owed\OwedWorkLedger} names each reason.
 *
 * Every row moves with one number of the ledger's sequence, and the step drops the count runtime.db
 * kept of the media manager reads, because the main database counts the ledger's writes.
 */
final class R125OwedWorkFromRuntimeIntoTheLedger implements RuntimeMigrationStep
{
    /** The runtime tables this step empties into the main database and drops. */
    private const array MOVED_TABLES = ['scan_owed_handovers', 'mediamanager_owed_reads', 'mediaserver_owed_reads', 'media_file_owed_sidecar_moves', 'media_file_owed_speech_profiles'];

    /** Each moved table's rows as ledger rows, with `%seq` for the number of the move. */
    private const array MOVES = [
        'scan_owed_handovers' => "INSERT OR IGNORE INTO main.scan_owed_work_items (reason, source, subject_id, subject_path, detail, written_at, written_seq)
            SELECT 'title-handover', h.scan_started_at, i.media_title_id, CAST(h.to_item_id AS TEXT), CAST(SUM(h.files) AS TEXT), h.scan_started_at, %seq
              FROM \"runtime\".\"scan_owed_handovers\" h JOIN main.media_items i ON i.id = h.from_item_id
             GROUP BY h.scan_started_at, i.media_title_id, h.to_item_id",
        'mediamanager_owed_reads' => "INSERT OR IGNORE INTO main.scan_owed_work_items (reason, source, subject_id, subject_path, detail, attempts, due_at, written_at, written_seq)
            SELECT 'media-manager-read', '', 0, title_path,
                   json_object('read_at', read_at, 'rescan_asked_at', rescan_asked_at, 'rescanned_at', rescanned_at),
                   reads, next_read_at, owed_at, %seq
              FROM \"runtime\".\"mediamanager_owed_reads\"",
        'mediaserver_owed_reads' => "INSERT OR IGNORE INTO main.scan_owed_work_items (reason, source, subject_id, subject_path, detail, attempts, due_at, written_at, written_seq)
            SELECT 'media-server-read', CAST(connection_id AS TEXT), media_file_id, title_path,
                   json_object('rescan_asked_at', rescan_asked_at, 'app_change', app_change, 'remote_library_id', remote_library_id,
                               'library_mark', library_mark, 'scan_mark', scan_mark, 'first_fill', first_fill),
                   reads, next_read_at, owed_at, %seq
              FROM \"runtime\".\"mediaserver_owed_reads\"",
        'media_file_owed_sidecar_moves' => "INSERT OR IGNORE INTO main.scan_owed_work_items (reason, source, subject_id, subject_path, detail, written_at, written_seq)
            SELECT 'sidecar-move', '', id, video_path,
                   json_object('new_video_path', new_video_path, 'moves', moves_json, 'worker_pid', worker_pid,
                               'worker_start_mark', worker_start_mark, 'written_at', written_at, 'unfinished_since', unfinished_since),
                   datetime(written_at, 'unixepoch'), %seq
              FROM \"runtime\".\"media_file_owed_sidecar_moves\"",
        'media_file_owed_speech_profiles' => "INSERT OR IGNORE INTO main.scan_owed_work_items (reason, source, subject_id, subject_path, detail, attempts, written_at, written_seq)
            SELECT 'speech-profile', '', media_file_id, '',
                   CASE WHEN refused_kind IS NULL THEN json_object('subtitle_language', subtitle_language, 'audio_stream', audio_stream)
                        ELSE json_object('subtitle_language', subtitle_language, 'audio_stream', audio_stream, 'refused_kind', refused_kind, 'refused_at', refused_at) END,
                   CASE WHEN refused_kind IS NULL THEN 0 ELSE 1 END, asked_at, %seq
              FROM \"runtime\".\"media_file_owed_speech_profiles\"",
    ];

    public function targetVersion(): int
    {
        return 125;
    }

    public function describe(): string
    {
        return 'Moving the rest of the owed work into the main database';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $present = [];
        foreach (self::MOVED_TABLES as $table) {
            $present[$table] = $main->querySingle("SELECT 1 FROM \"runtime\".sqlite_master WHERE type = 'table' AND name = '" . $table . "'") !== null;
        }
        $owedWork = $main->querySingle("SELECT 1 FROM main.sqlite_master WHERE type = 'table' AND name = 'scan_owed_work_items'") !== null;

        $statements = [];
        if ($owedWork && in_array(true, $present, true)) {
            $statements[] = "UPDATE main.scan_owed_sequences SET value = value + 1 WHERE name = 'scan_owed_work_items'";
            if ($present['media_file_owed_sidecar_moves']) {
                // A new sidecar row takes the number of its write as its ID, so the numbers start past every moved ID.
                $statements[] = "UPDATE main.scan_owed_sequences SET value = MAX(value, COALESCE((SELECT MAX(id) FROM \"runtime\".\"media_file_owed_sidecar_moves\"), 0) + 1)
                    WHERE name = 'scan_owed_work_items'";
            }
            $seq = "(SELECT value FROM main.scan_owed_sequences WHERE name = 'scan_owed_work_items')";
            foreach (self::MOVES as $table => $sql) {
                if ($present[$table]) {
                    $statements[] = str_replace('%seq', $seq, $sql);
                }
            }
        }
        foreach (self::MOVED_TABLES as $table) {
            if ($present[$table]) {
                $statements[] = 'DROP TABLE "runtime"."' . $table . '"';
            }
        }
        if ($main->querySingle("SELECT 1 FROM \"runtime\".sqlite_master WHERE type = 'table' AND name = 'app_table_changes'") !== null) {
            $statements[] = "DELETE FROM \"runtime\".\"app_table_changes\" WHERE name = 'mediamanager_owed_reads'";
        }
        foreach ($statements as $sql) {
            /* sql-identifier: every statement is a literal above, its table names from MOVED_TABLES */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not move the rest of the owed work into the main database: ' . $main->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('The rest of the owed work is in the main database.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
