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
 * Indexes the run rows a purge looks up by file: the job_files rows that produced a purged
 * file, and the list rows that name a job_files row. Each index holds only the rows that have
 * the value. Without them a purge of 500 files reads the whole run history.
 */
final class R61PurgeRunFileIndexes implements RuntimeMigrationStep
{
    /** @var array<string, array{string, string}> Each index by the table and column it needs. */
    private const array INDEXES = [
        'job_files' => ['new_media_file_id', 'CREATE INDEX IF NOT EXISTS runtime.idx_job_files_new_media
            ON job_files(new_media_file_id) WHERE new_media_file_id IS NOT NULL'],
        'job_listed_files' => ['job_file_id', 'CREATE INDEX IF NOT EXISTS runtime.idx_job_listed_files_job_file
            ON job_listed_files(job_file_id) WHERE job_file_id IS NOT NULL'],
    ];

    public function targetVersion(): int
    {
        return 61;
    }

    public function describe(): string
    {
        return 'Indexing the run rows a purge looks up by file';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (self::INDEXES as $table => [$column, $sql]) {
            // A runtime.db without the column gets the table, with the index, from the sweep that follows.
            if (!$ddl->columnExists($main, $table, $column)) {
                continue;
            }
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not index runtime.' . $table . ' for purges: ' . $main->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('Indexed the run rows a purge looks up by file.', LogLevel::Debug)->withCategory($category);
    }
}
