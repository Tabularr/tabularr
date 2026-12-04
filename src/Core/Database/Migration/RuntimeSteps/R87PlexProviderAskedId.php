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
 * Adds `runtime.mediaserver_provider_requests.asked_id`, the ID Plex asked by, which the Name or ID
 * column of the Recent Requests list shows where Plex gave no name. A request kept before the step
 * has none, because it was not kept.
 */
final class R87PlexProviderAskedId implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 87;
    }

    public function describe(): string
    {
        return 'Keeping the ID each request from Plex asked by';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        // A runtime.db can be at version 86 without the table, so the table is made first where it
        // is missing, with the column in it, as step 72 makes it.
        foreach (RuntimeSchema::plexProviderRequestStatements() as $sql) {
            /* sql-identifier: plexProviderRequestStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create runtime.mediaserver_provider_requests: ' . $main->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }
        if (!$ddl->addColumnIfMissing($main, 'mediaserver_provider_requests', 'asked_id', 'TEXT')) {
            return Result::databaseFailure('Could not add runtime.mediaserver_provider_requests.asked_id: ' . $main->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('runtime.mediaserver_provider_requests.asked_id added.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
