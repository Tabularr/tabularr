<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeMigrationStep;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/** Records the latest failed probe's message beside each connection's health state. */
final class R28ConnectionFailureMessages implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 28;
    }

    public function describe(): string
    {
        return 'Recording why a connection is unavailable';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        // A database with no health table gets it, column included, from the RuntimeSchema sweep.
        if (!$ddl->columnExists($main, 'connection_health_states', 'connection_config_key')) {
            return Result::success('No connection health table to extend.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }
        if (!$ddl->addColumnIfMissing($main, 'connection_health_states', 'failure_message', 'TEXT')) {
            return Result::databaseFailure('Could not add runtime.connection_health_states.failure_message: ' . $main->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Connection failure messages recorded.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
