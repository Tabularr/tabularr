<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v165 to v166: rebuilds `media_file_trash_entries` without its foreign key to `media_files`, so
 * a purge leaves the entry and its copy stays listed until Empty or retention removes it.
 *
 * SQLite drops a foreign key only by rebuilding the table. The rebuilt table carries what the
 * Trash page reads from the file row and its events, which a purge deletes, and the step fills
 * those columns. A restored file has no `deleted_at`, so its trashed time is when the copy left
 * the trash, which is the time the page already sorts it by. One transaction covers the step,
 * and a table that already has the columns is left alone.
 */
final class V166TrashEntriesOutlivePurge implements MigrationStep
{
    private const string CATEGORY = self::class;

    /** The DDL as of v166, frozen here because a later version may change the current one. */
    private const string REBUILT_DDL = <<<'SQL'
CREATE TABLE media_file_trash_entries_v166 (
    media_file_id  INTEGER PRIMARY KEY,
    trashed_path   TEXT NOT NULL,
    deleted_at     TEXT,
    deleted_reason TEXT,
    source_path    TEXT,
    filename       TEXT,
    file_size      INTEGER,
    trashed_at     TEXT,
    trashed_reason TEXT,
    library_root   TEXT,
    task_key       TEXT
)
SQL;

    private const string COPY_SQL = <<<'SQL'
INSERT INTO media_file_trash_entries_v166
    (media_file_id, trashed_path, deleted_at, deleted_reason, source_path, filename, file_size, trashed_at, trashed_reason, library_root, task_key)
SELECT mft.media_file_id, mft.trashed_path, mft.deleted_at, mft.deleted_reason,
       mf.file_path, mf.filename, mf.file_size, COALESCE(mf.deleted_at, mft.deleted_at), mf.deleted_reason,
       (SELECT rtrim(lp.path, '/')
          FROM library_paths lp
          JOIN libraries l ON l.id = lp.library_id
         WHERE lp.deleted_at IS NULL AND l.deleted_at IS NULL
           AND substr(mf.file_path, 1, length(rtrim(lp.path, '/')) + 1) = rtrim(lp.path, '/') || '/' COLLATE NOCASE
         ORDER BY length(lp.path) DESC LIMIT 1),
       (SELECT COALESCE(NULLIF(TRIM(j.task_key), ''), NULLIF(TRIM(ev.task_key), ''), '')
          FROM media_file_events ev
          LEFT JOIN jobs j ON j.id = ev.job_id
         WHERE ev.media_file_id = mf.id
           AND ((ev.new_media_file_id IS NOT NULL AND ev.new_media_file_id <> ev.media_file_id)
                OR (mf.deleted_reason = 'trashed' AND ev.details_json LIKE '%"trash_files"%'))
         ORDER BY ev.created_at DESC, ev.id DESC
         LIMIT 1)
  FROM media_file_trash_entries mft
  LEFT JOIN media_files mf ON mf.id = mft.media_file_id
SQL;

    public function targetVersion(): int
    {
        return 166;
    }

    public function describe(): string
    {
        return 'Keeping the trash records of a purged file';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($ddl->columnExists('media_file_trash_entries', 'task_key')) {
            return Result::success('Trash entries already outlive a purge.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        if (!$db->exec('BEGIN IMMEDIATE')) {
            return Result::databaseFailure('Could not start the trash entry rebuild: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        foreach ([
            'DROP TABLE IF EXISTS media_file_trash_entries_v166',
            self::REBUILT_DDL,
            self::COPY_SQL,
            'DROP TABLE media_file_trash_entries',
            'ALTER TABLE media_file_trash_entries_v166 RENAME TO media_file_trash_entries',
            'COMMIT',
        ] as $sql) {
            /* sql-identifier: every statement is a literal above */
            if (!$db->exec($sql)) {
                $message = $db->lastErrorMsg();
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not rebuild media_file_trash_entries: ' . $message)->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }

        return Result::success('Trash entries now outlive a purge.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}
