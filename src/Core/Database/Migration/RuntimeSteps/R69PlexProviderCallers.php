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
 * Adds `runtime.mediaserver_provider_requests.connection_key`, the Plex connection whose address a
 * request to the metadata provider came from, so the Recent Requests list keeps each connected
 * Plex's rows apart from every other caller's. A request kept before the step counts as another
 * caller's, because nobody checked where it came from.
 */
final class R69PlexProviderCallers implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 69;
    }

    public function describe(): string
    {
        return 'Keeping the requests of each connected Plex apart in Recent Requests';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        // A runtime.db can be at version 68 without the table, so the table is made first where it
        // is missing, with the column in it.
        foreach (RuntimeSchema::plexProviderRequestStatements() as $sql) {
            /* sql-identifier: plexProviderRequestStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create runtime.mediaserver_provider_requests: ' . $main->lastErrorMsg())->withCategory($category);
            }
        }
        if (!$ddl->addColumnIfMissing($main, 'mediaserver_provider_requests', 'connection_key', "TEXT NOT NULL DEFAULT ''")) {
            return Result::databaseFailure('Could not add runtime.mediaserver_provider_requests.connection_key: ' . $main->lastErrorMsg())->withCategory($category);
        }
        foreach (RuntimeSchema::plexProviderCallerStatements() as $sql) {
            /* sql-identifier: plexProviderCallerStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not index runtime.mediaserver_provider_requests.connection_key: ' . $main->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('runtime.mediaserver_provider_requests.connection_key added.', LogLevel::Debug)->withCategory($category);
    }
}
