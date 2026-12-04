<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v180 to v181: `media_files` keeps one index per question.
 *
 * `idx_media_files_live_deleted_at` held every row, live ones under a NULL key, so without
 * statistics the planner took `deleted_at IS NULL` as a seek and walked every live file.
 * `idx_media_files_deleted_at` holds only deleted rows, which no live read can seek.
 * `idx_media_files_group_dir` duplicates the leading column of the `sort_group_*` indexes, and
 * `idx_media_files_fast_live` the live path index. Together the three are about 38 MB on a
 * 138,000-file library.
 */
final class V181MediaFilesIndexSet implements MigrationStep
{
    /** The indexes this step removes. */
    private const array RETIRED_INDEXES = [
        'idx_media_files_live_deleted_at',
        'idx_media_files_group_dir',
        'idx_media_files_fast_live',
    ];

    public function targetVersion(): int
    {
        return 181;
    }

    public function describe(): string
    {
        return 'Indexing only deleted files by their deletion date, and dropping two duplicated file indexes';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($db->exec(CurrentSchema::MEDIA_FILES_DELETED_AT_INDEX) === false) {
            return Result::databaseFailure('Failed creating idx_media_files_deleted_at: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        foreach (self::RETIRED_INDEXES as $index) {
            /* sql-identifier: the index names are the literals in RETIRED_INDEXES */
            if ($db->exec('DROP INDEX IF EXISTS ' . $index) === false) {
                return Result::databaseFailure('Failed dropping ' . $index . ': ' . $db->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('The media_files index set is current.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
