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

/** Records the titles whose metadata provider fetch is owed until a fetch answers. */
final class R41MetadataProviderOwedFetches implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 41;
    }

    public function describe(): string
    {
        return 'Recording the metadata provider fetches a title is owed';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (RuntimeSchema::metadataProviderOwedFetchStatements() as $sql) {
            /* sql-identifier: metadataProviderOwedFetchStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create the owed fetch record: ' . $main->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('The owed fetch record was created.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
