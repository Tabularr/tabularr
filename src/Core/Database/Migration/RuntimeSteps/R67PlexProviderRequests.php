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
 * Creates `runtime.mediaserver_provider_requests`, where the Recent Requests list of the Plex Metadata
 * Provider section finds each request Plex made of the provider. It starts empty.
 */
final class R67PlexProviderRequests implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 67;
    }

    public function describe(): string
    {
        return 'Keeping what Plex asked the metadata provider';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (RuntimeSchema::plexProviderRequestStatements() as $sql) {
            /* sql-identifier: plexProviderRequestStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create runtime.mediaserver_provider_requests: ' . $main->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('runtime.mediaserver_provider_requests is ready.', LogLevel::Debug)->withCategory($category);
    }
}
