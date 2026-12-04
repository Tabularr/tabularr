<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v246 to v247: a run records the process that claimed it to start its worker, in
 * `jobs.launcher_pid` and `jobs.launcher_start_mark`, and counts in `jobs.launch_retries` how
 * often it was queued again because that process stopped before it started a worker.
 *
 * Every existing row keeps no launcher and no retries, so a run claimed by the version before
 * is judged as before, by the grace a starting worker gets. Nothing a person made changes.
 */
final class V247RunLaunchers implements MigrationStep
{
    public function targetVersion(): int
    {
        return 247;
    }

    public function describe(): string
    {
        return 'Recording which process is starting each task run, so a run is started again when that process stops first';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach ([
            'launcher_pid' => 'INTEGER NOT NULL DEFAULT 0',
            'launcher_start_mark' => "TEXT NOT NULL DEFAULT ''",
            'launch_retries' => 'INTEGER NOT NULL DEFAULT 0',
        ] as $column => $definition) {
            if (!$ddl->addColumnIfMissing('jobs', $column, $definition)) {
                return Result::databaseFailure('Could not add jobs.' . $column . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('Columns ensured.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
