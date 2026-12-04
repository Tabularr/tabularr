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

/** Adds `job_files.output_media_file_ids_json`, every media file a run's outputs became. */
final class R14JobFileOutputIds implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 14;
    }

    public function describe(): string
    {
        return 'Recording every output file of a job file run';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$ddl->addColumnIfMissing($main, 'job_files', 'output_media_file_ids_json', 'TEXT')) {
            return Result::databaseFailure('Could not add runtime.job_files.output_media_file_ids_json: ' . $main->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('runtime.job_files.output_media_file_ids_json added.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
