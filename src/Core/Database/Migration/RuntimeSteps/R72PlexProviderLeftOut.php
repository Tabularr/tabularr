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
 * Adds `runtime.mediaserver_provider_requests.left_out_own_key`, how many fields an answer to Plex
 * left out because TheTVDB's text needs the user's own key, which the Recent Requests list says. A
 * request kept before the step counts none, because its answer did not count them.
 */
final class R72PlexProviderLeftOut implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 72;
    }

    public function describe(): string
    {
        return 'Counting the fields an answer to Plex left out for TVDB';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        // A runtime.db can be at version 68 without the table, so the table is made first where it
        // is missing, with the column in it, as steps 67 and 69 make it.
        foreach (RuntimeSchema::plexProviderRequestStatements() as $sql) {
            /* sql-identifier: plexProviderRequestStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create runtime.mediaserver_provider_requests: ' . $main->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }
        if (!$ddl->addColumnIfMissing($main, 'mediaserver_provider_requests', 'left_out_own_key', 'INTEGER NOT NULL DEFAULT 0')) {
            return Result::databaseFailure('Could not add runtime.mediaserver_provider_requests.left_out_own_key: ' . $main->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('runtime.mediaserver_provider_requests.left_out_own_key added.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
