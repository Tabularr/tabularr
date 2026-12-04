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

/** Keeps the login token a metadata provider issued, so a process reuses it until it expires. */
final class R43MetadataProviderTokens implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 43;
    }

    public function describe(): string
    {
        return 'Keeping the login tokens metadata providers issue';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (RuntimeSchema::metadataProviderTokenStatements() as $sql) {
            /* sql-identifier: metadataProviderTokenStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create the metadata provider token table: ' . $main->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('The metadata provider token table was created.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
