<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeMigrationStep;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Creates `runtime.cache_query_sets` and the tables of its rows, where the filter sets, rollups,
 * folder structures, and Additional Files matches the Media table builds for a request are stored
 * once for every web worker, see {@see \App\Web\Query\SharedQuerySets}. They start empty, so the
 * first request after the update that needs one builds it.
 */
final class R101SharedQuerySets implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 101;
    }

    public function describe(): string
    {
        return 'Keeping the sets and folders the Media table builds once for every web worker';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (RuntimeSchema::sharedQuerySetStatements() as $sql) {
            /* sql-identifier: sharedQuerySetStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create the tables of the shared Media table sets: ' . $main->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('The tables of the shared Media table sets are ready.', LogLevel::Debug)->withCategory($category);
    }
}
