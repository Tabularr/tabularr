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

/** Records the linked folders a scan entered, which the watcher adds as roots. */
final class R32ScanFollowedLinks implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 32;
    }

    public function describe(): string
    {
        return 'Recording the linked folders a scan entered';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (RuntimeSchema::followedLinkStatements() as $sql) {
            /* sql-identifier: followedLinkStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create the followed link record: ' . $main->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('The followed link record was created.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
