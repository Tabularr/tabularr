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
 * Creates `runtime.mediaserver_order_reads` and `runtime.mediaserver_order_listings`, which keep what the
 * Set Episode Order in Plex dialog read from Plex, so a later open shows it without asking Plex and
 * its metadata service again. Both start empty, so the first open after the step reads every series
 * it shows, as every open did before.
 */
final class R88EpisodeOrderReads implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 88;
    }

    public function describe(): string
    {
        return 'Keeping what the Set Episode Order in Plex dialog read from Plex';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (RuntimeSchema::episodeOrderReadStatements() as $sql) {
            /* sql-identifier: episodeOrderReadStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create the tables of the kept episode order reads: ' . $main->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('runtime.mediaserver_order_reads and runtime.mediaserver_order_listings are ready.', LogLevel::Debug)->withCategory($category);
    }
}
