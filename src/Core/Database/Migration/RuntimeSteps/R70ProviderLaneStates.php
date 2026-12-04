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
 * Creates `runtime.scan_provider_lane_states`, where a library scan's metadata provider lane keeps
 * its rounds while its process has ended to wait for the media managers and media servers. It
 * starts empty, because only a running scan writes it.
 */
final class R70ProviderLaneStates implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 70;
    }

    public function describe(): string
    {
        return 'Keeping a waiting metadata provider lane\'s rounds';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (RuntimeSchema::providerLaneStateStatements() as $sql) {
            /* sql-identifier: providerLaneStateStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create runtime.scan_provider_lane_states: ' . $main->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('runtime.scan_provider_lane_states is ready.', LogLevel::Debug)->withCategory($category);
    }
}
