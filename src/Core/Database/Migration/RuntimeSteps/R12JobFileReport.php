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

/**
 * Adds `job_files.report_json`, the FileReport the task monitor shows under a file name.
 *
 * A row written before it existed has none, and the monitor words its result from the status.
 */
final class R12JobFileReport implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 12;
    }

    public function describe(): string
    {
        return 'Recording what a run did to each job file in words';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$ddl->addColumnIfMissing($main, 'job_files', 'report_json', 'TEXT')) {
            return Result::databaseFailure('Could not add runtime.job_files.report_json: ' . $main->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('runtime.job_files.report_json added.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
