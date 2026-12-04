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
 * Creates `runtime.cache_title_sets` and `runtime.cache_title_set_positions`, where the sets of
 * titles the Posters view lists are stored once for every web worker, see
 * {@see \App\Web\Query\SharedTitleSets}. They start empty, so the first Posters view after the update
 * builds its set once and stores it.
 */
final class R95SharedTitleSets implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 95;
    }

    public function describe(): string
    {
        return 'Storing the titles of the Posters view once for all of Tabularr';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (RuntimeSchema::sharedTitleSetStatements() as $sql) {
            /* sql-identifier: sharedTitleSetStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create the tables of the stored Posters view sets: ' . $main->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('The tables of the stored Posters view sets are ready.', LogLevel::Debug)->withCategory($category);
    }
}
