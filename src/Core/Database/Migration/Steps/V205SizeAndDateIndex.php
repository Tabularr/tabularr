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
 * v204 to v205: `media_files` loses `idx_media_files_size_mtime_live`.
 *
 * A file that moved is found by its edge hash and size, and a size sort, range, or total reads
 * `idx_media_files_sort_size`, which is narrower. Files with no edge hash are paired by size and
 * date through the two sort indexes, which {@see \App\Library\Files\RecentlyMissingFileRepository}
 * reads once for a chunk. Every write of a live row kept this index up beside them.
 */
final class V205SizeAndDateIndex implements MigrationStep
{
    public function targetVersion(): int
    {
        return 205;
    }

    public function describe(): string
    {
        return 'Dropping the file index on size and date';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($db->exec('DROP INDEX IF EXISTS idx_media_files_size_mtime_live') === false) {
            return Result::databaseFailure('Failed dropping idx_media_files_size_mtime_live: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('media_files has no index on size and date.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
