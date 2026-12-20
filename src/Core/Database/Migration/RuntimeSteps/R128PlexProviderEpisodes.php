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
 * Adds `runtime.mediaserver_provider_requests.episodes_json`, every episode of a request for a file
 * that holds more than one, which the Recent Requests list names. A request kept before the step shows
 * the first episode alone, because the others were not kept.
 */
final class R128PlexProviderEpisodes implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 128;
    }

    public function describe(): string
    {
        return 'Keeping every episode each request from Plex asked for';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        // A runtime.db can be at version 127 without the table, so the table is made first where it
        // is missing, with the column in it, as step 87 makes it.
        foreach (RuntimeSchema::plexProviderRequestStatements() as $sql) {
            /* sql-identifier: plexProviderRequestStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create runtime.mediaserver_provider_requests: ' . $main->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }
        if (!$ddl->addColumnIfMissing($main, 'mediaserver_provider_requests', 'episodes_json', 'TEXT')) {
            return Result::databaseFailure('Could not add runtime.mediaserver_provider_requests.episodes_json: ' . $main->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('runtime.mediaserver_provider_requests.episodes_json added.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
