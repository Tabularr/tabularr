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

/** Records how each metadata provider connection's last pass ended, with its 429 count. */
final class R42MetadataProviderPasses implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 42;
    }

    public function describe(): string
    {
        return 'Recording how the last pass of each metadata provider connection ended';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (RuntimeSchema::metadataProviderPassStatements() as $sql) {
            /* sql-identifier: metadataProviderPassStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create the metadata provider pass record: ' . $main->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('The metadata provider pass record was created.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
