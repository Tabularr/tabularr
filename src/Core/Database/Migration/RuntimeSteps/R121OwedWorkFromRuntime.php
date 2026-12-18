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
 * Moves the owed work runtime.db kept into the main database's ledger `scan_owed_work_items`, which
 * main step V350 created, and drops the tables it came from.
 *
 * The titles a library scan owes a read, `scan_owed_title_reads`, become rows of the reason
 * `scan-title-read` with the title folder as their subject and the file category as their detail.
 * The videos whose subtitle tracks New Subtitles owes a listing, `media_file_owed_track_listings`,
 * become `subtitle-track-listing` rows. The titles each metadata provider owes an answer,
 * `metadataprovider_owed_fetches`, become `provider-fetch` rows whose source is the connection,
 * whose attempts are the failures, whose due time is the next try, and whose detail is `credits`
 * when the fetch asks for the cast.
 *
 * The launches of each source that joined a waiting scan, `scan_joins`, become the counts the
 * waiting scan's job keeps in its options as `scan_requests`, and the times running scans read the
 * waiting scans, `scan_watch_intake_reads`, go, because a running scan now ends the folders it
 * read by the number each write takes. A row whose job has finished is dropped with its table.
 */
final class R121OwedWorkFromRuntime implements RuntimeMigrationStep
{
    /** The runtime tables this step empties into the main database and drops. */
    private const array MOVED_TABLES = ['scan_owed_title_reads', 'media_file_owed_track_listings', 'metadataprovider_owed_fetches', 'scan_joins', 'scan_watch_intake_reads'];

    public function targetVersion(): int
    {
        return 121;
    }

    public function describe(): string
    {
        return 'Moving the scan\'s owed work into the main database';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $present = [];
        foreach (self::MOVED_TABLES as $table) {
            $present[$table] = $main->querySingle("SELECT 1 FROM \"runtime\".sqlite_master WHERE type = 'table' AND name = '" . $table . "'") !== null;
        }
        $owedWork = $main->querySingle("SELECT 1 FROM main.sqlite_master WHERE type = 'table' AND name = 'scan_owed_work_items'") !== null;
        $jobs = $main->querySingle("SELECT 1 FROM main.sqlite_master WHERE type = 'table' AND name = 'jobs'") !== null;

        $statements = [];
        if ($owedWork && ($present['scan_owed_title_reads'] || $present['media_file_owed_track_listings'] || $present['metadataprovider_owed_fetches'])) {
            $statements[] = "UPDATE main.scan_owed_sequences SET value = value + 1 WHERE name = 'scan_owed_work_items'";
            $seq = "(SELECT value FROM main.scan_owed_sequences WHERE name = 'scan_owed_work_items')";
            if ($present['scan_owed_title_reads']) {
                $statements[] = "INSERT OR IGNORE INTO main.scan_owed_work_items (reason, source, subject_id, subject_path, detail, written_at, written_seq)
                    SELECT 'scan-title-read', '', 0, title_path, file_category, owed_at, " . $seq . ' FROM "runtime"."scan_owed_title_reads"';
            }
            if ($present['media_file_owed_track_listings']) {
                $statements[] = "INSERT OR IGNORE INTO main.scan_owed_work_items (reason, source, subject_id, subject_path, written_at, written_seq)
                    SELECT 'subtitle-track-listing', '', media_file_id, '', owed_at, " . $seq . ' FROM "runtime"."media_file_owed_track_listings"';
            }
            if ($present['metadataprovider_owed_fetches']) {
                $statements[] = "INSERT OR IGNORE INTO main.scan_owed_work_items (reason, source, subject_id, subject_path, detail, attempts, due_at, written_at, written_seq)
                    SELECT 'provider-fetch', CAST(connection_id AS TEXT), media_title_id, '', CASE WHEN credits = 1 THEN 'credits' END,
                           failures, next_try_at, owed_at, " . $seq . ' FROM "runtime"."metadataprovider_owed_fetches"';
            }
        }
        // A launch count names a job, so a runtime.db with no count changes no job.
        if ($present['scan_joins'] && $jobs && $main->querySingle('SELECT 1 FROM "runtime"."scan_joins" LIMIT 1') !== null) {
            $statements[] = "UPDATE main.jobs SET options_json = json_set(options_json, '$.scan_requests',
                    json((SELECT json_group_object(source, launches) FROM \"runtime\".\"scan_joins\" sj WHERE sj.job_id = main.jobs.id)))
                  WHERE finished_at IS NULL AND json_valid(options_json)
                    AND id IN (SELECT job_id FROM \"runtime\".\"scan_joins\")";
        }
        foreach (self::MOVED_TABLES as $table) {
            if ($present[$table]) {
                $statements[] = 'DROP TABLE "runtime"."' . $table . '"';
            }
        }
        foreach ($statements as $sql) {
            /* sql-identifier: every statement is a literal above, its table names from MOVED_TABLES */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not move the scan\'s owed work into the main database: ' . $main->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('The scan\'s owed work is in the main database.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
