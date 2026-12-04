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
 * Creates `runtime.cache_shared_counts`, where the counts every page shows are stored once for all
 * the web workers, see {@see \App\Core\Database\Changes\SharedCounts}. It starts empty, so the first
 * page after the update counts each value once and stores it.
 */
final class R92SharedCounts implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 92;
    }

    public function describe(): string
    {
        return 'Storing the counts every page shows once for all of Tabularr';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (RuntimeSchema::sharedCountStatements() as $sql) {
            /* sql-identifier: sharedCountStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create the table of the stored counts: ' . $main->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('runtime.cache_shared_counts is ready.', LogLevel::Debug)->withCategory($category);
    }
}
