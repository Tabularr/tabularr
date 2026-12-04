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
 * Drops the mkvmerge cache's index on path, modified time and size. Every read names the path,
 * and the path's UNIQUE index finds the one row.
 */
final class R62UnusedCacheIndex implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 62;
    }

    public function describe(): string
    {
        return 'Dropping the mkvmerge cache index the path index serves';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$main->exec('DROP INDEX IF EXISTS runtime.idx_cache_mkvmerge_entries_lookup')) {
            return Result::databaseFailure('Could not drop the mkvmerge cache index: ' . $main->lastErrorMsg())->withCategory($category);
        }

        return Result::success('Dropped the mkvmerge cache index the path index serves.', LogLevel::Debug)->withCategory($category);
    }
}
