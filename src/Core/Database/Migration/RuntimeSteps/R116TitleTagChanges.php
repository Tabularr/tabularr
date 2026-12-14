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
 * Makes the history of the tag changes of each title, which Edit Title Tags lists. It starts
 * empty, because the owners a title's tags had say who holds a tag and not when it changed.
 */
final class R116TitleTagChanges implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 116;
    }

    public function describe(): string
    {
        return 'Keeping the history of the tag changes of each title';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (RuntimeSchema::titleTagChangeStatements() as $sql) {
            /* sql-identifier: titleTagChangeStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create the history of tag changes: ' . $main->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('The history of tag changes is ready.', LogLevel::Debug)->withCategory($category);
    }
}
