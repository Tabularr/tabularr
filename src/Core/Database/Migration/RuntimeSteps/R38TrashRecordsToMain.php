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
use App\Core\Utils\CountFormatter;

/**
 * Moves `runtime.job_files.trash_files_json` into `main.task_trash_copies` and
 * `runtime.job_files.track_revert_json` into `main.task_track_reverts`, then drops both columns.
 *
 * V165 creates the main tables. While the main database is below it, a runtime.db that holds a
 * record fails the step, which retries on the next boot, and one that holds none drops the
 * columns at once. The copy commits before the drop, because the two files do not commit
 * together, and a copy that runs again skips what it moved through the unique index and the
 * primary key.
 *
 * A trash entry that `media_file_trash_entries` already records for the same file is left out,
 * so one copy never has two ledgers, and so is a bare file name from an old run, which names
 * no one file. The entry's path is copied as recorded, relative to the
 * trash directory or absolute, because a runtime step has no configuration to resolve it with.
 * Every reader resolves both forms, and the File Cleanup pass rewrites a relative one.
 */
final class R38TrashRecordsToMain implements RuntimeMigrationStep
{
    private const string CATEGORY = self::class;

    /**
     * One row per object entry of a valid `trash_files_json`, with the file's path and its
     * library root as they read now. The suffix test against `media_file_trash_entries` uses
     * `substr()`, because `_` in a file name is a `LIKE` wildcard.
     */
    private const string COPY_TRASH = <<<'SQL'
        WITH entries AS (
            SELECT jf.job_id, jf.media_file_id, jf.created_at,
                   COALESCE(mf.file_path, jf.file_path, '') AS source_path,
                   json_extract(e.value, '$.role') AS role,
                   replace(trim(json_extract(e.value, '$.filename')), char(92), '/') AS trash_path,
                   json_extract(e.value, '$.track') AS track
              FROM "runtime"."job_files" jf
              JOIN json_each(jf.trash_files_json) e
              LEFT JOIN "main"."media_files" mf ON mf.id = jf.media_file_id
             WHERE jf.trash_files_json IS NOT NULL AND json_valid(jf.trash_files_json)
               AND e.type = 'object'
               AND json_type(e.value, '$.filename') = 'text'
        )
        INSERT OR IGNORE INTO "main"."task_trash_copies"
            (media_file_id, source_path, library_root, job_id, task_key, role, trash_path, track, created_at)
        SELECT en.media_file_id,
               en.source_path,
               (SELECT rtrim(lp.path, '/') FROM "main"."library_paths" lp
                  JOIN "main"."libraries" l ON l.id = lp.library_id
                 WHERE lp.deleted_at IS NULL AND l.deleted_at IS NULL AND en.source_path <> ''
                   AND substr(en.source_path, 1, length(rtrim(lp.path, '/')) + 1) = rtrim(lp.path, '/') || '/' COLLATE NOCASE
                 ORDER BY length(lp.path) DESC LIMIT 1),
               en.job_id,
               COALESCE(
                   (SELECT NULLIF(TRIM(j.task_key), '') FROM "main"."jobs" j WHERE j.id = en.job_id),
                   (SELECT NULLIF(TRIM(ev.task_key), '') FROM "main"."media_file_events" ev
                     WHERE ev.job_id = en.job_id AND ev.media_file_id = en.media_file_id LIMIT 1),
                   ''),
               COALESCE(en.role, ''),
               en.trash_path,
               CASE WHEN typeof(en.track) = 'integer' THEN en.track END,
               COALESCE(en.created_at, CURRENT_TIMESTAMP)
          FROM entries en
         WHERE instr(en.trash_path, '/') > 0
           AND NOT EXISTS (
               SELECT 1 FROM "main"."media_file_trash_entries" mft
                WHERE mft.media_file_id = en.media_file_id
                  AND length(mft.trashed_path) >= length(en.trash_path)
                  AND substr(mft.trashed_path, -length(en.trash_path)) = en.trash_path)
        SQL;

    /** Whether any entry is one {@see COPY_TRASH} can copy, before the main tables are checked. */
    private const string ANY_TRASH = <<<'SQL'
        SELECT EXISTS (
            SELECT 1 FROM "runtime"."job_files" jf
              JOIN json_each(jf.trash_files_json) e
             WHERE jf.trash_files_json IS NOT NULL AND json_valid(jf.trash_files_json)
               AND e.type = 'object' AND json_type(e.value, '$.filename') = 'text'
               AND instr(replace(json_extract(e.value, '$.filename'), char(92), '/'), '/') > 0)
        SQL;

    /** Whether any row holds a track edit record that names its output. */
    private const string ANY_TRACK_REVERT = <<<'SQL'
        SELECT EXISTS (
            SELECT 1 FROM "runtime"."job_files"
             WHERE track_revert_json IS NOT NULL AND track_revert_json <> '' AND new_media_file_id IS NOT NULL)
        SQL;

    /** The newest record per version whose output is still live, which is the one Restore reads. */
    private const string COPY_TRACK_REVERTS = <<<'SQL'
        INSERT OR IGNORE INTO "main"."task_track_reverts"
            (media_file_id, output_media_file_id, job_id, revert_json, created_at)
        SELECT jf.media_file_id, jf.new_media_file_id, jf.job_id, jf.track_revert_json,
               COALESCE(jf.created_at, CURRENT_TIMESTAMP)
          FROM "runtime"."job_files" jf
         WHERE jf.track_revert_json IS NOT NULL AND jf.track_revert_json <> ''
           AND jf.new_media_file_id IS NOT NULL
           AND EXISTS (SELECT 1 FROM "main"."media_files" v WHERE v.id = jf.media_file_id)
           AND EXISTS (SELECT 1 FROM "main"."media_files" o WHERE o.id = jf.new_media_file_id AND o.deleted_at IS NULL)
         ORDER BY jf.id DESC
        SQL;

    public function targetVersion(): int
    {
        return 38;
    }

    public function describe(): string
    {
        return 'Moving the trash copies and track edit records into the main database';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $hasTrash = $ddl->columnExists($main, 'job_files', 'trash_files_json');
        $hasReverts = $ddl->columnExists($main, 'job_files', 'track_revert_json');
        $recorded = ($hasTrash && $this->holdsAny($main, self::ANY_TRASH))
            || ($hasReverts && $this->holdsAny($main, self::ANY_TRACK_REVERT));
        $mainTables = (int) $main->querySingle(
            "SELECT COUNT(*) FROM \"main\".sqlite_master WHERE type = 'table' AND name IN ('task_trash_copies', 'task_track_reverts')",
        );
        if ($recorded && $mainTables !== 2) {
            return Result::databaseFailure('The main database has no task_trash_copies table yet, so the trash records stay in runtime.db until it is migrated.')
                ->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $copied = 0;
        if ($recorded && $hasTrash) {
            if (!$main->exec(self::COPY_TRASH)) {
                return Result::databaseFailure('Could not copy the trash records: ' . $main->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
            $copied = $main->changes();
        }

        $reverts = 0;
        if ($recorded && $hasReverts) {
            if (!$main->exec(self::COPY_TRACK_REVERTS)) {
                return Result::databaseFailure('Could not copy the track edit records: ' . $main->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
            $reverts = $main->changes();
        }

        foreach (['trash_files_json', 'track_revert_json'] as $column) {
            if (!$ddl->dropColumnIfPresent($main, 'job_files', $column)) {
                return Result::databaseFailure('Could not drop runtime.job_files.' . $column . ': ' . $main->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }

        $logger->verbose(sprintf(
            'Moved %s and %s into the main database.',
            CountFormatter::withNoun($copied, 'trash record', 'trash records'),
            CountFormatter::withNoun($reverts, 'track edit record', 'track edit records'),
        ), LogCategory::forClass(self::CATEGORY));

        return Result::success('Trash records moved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /** Whether the probe, one of this step's literal EXISTS statements, finds a row. */
    private function holdsAny(SqliteConnection $main, string $probe): bool
    {
        /* sql-identifier: the probe is one of this step's literal statements */
        return (int) $main->querySingle($probe) === 1;
    }
}
