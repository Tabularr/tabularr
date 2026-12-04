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
 * v193 to v194: adds `jobs.real_run_of_job_id`, the dry run a Run for Real carries out.
 *
 * Every existing run arrives with it empty, and nothing is deleted. The index keeps the
 * `ON DELETE SET NULL` check a seek when history pruning deletes a dry run, as
 * `idx_jobs_retry_of` does for a retry.
 */
final class V194JobRealRunOf implements MigrationStep
{
    public function targetVersion(): int
    {
        return 194;
    }

    public function describe(): string
    {
        return 'Recording the dry run a real run carries out';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $ddl->addColumnIfMissing('jobs', 'real_run_of_job_id', 'INTEGER REFERENCES jobs(id) ON DELETE SET NULL');
        if (!$ddl->columnExists('jobs', 'real_run_of_job_id')) {
            return Result::databaseFailure('Could not add jobs.real_run_of_job_id: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        if (!$db->exec('CREATE INDEX IF NOT EXISTS idx_jobs_real_run_of ON jobs(real_run_of_job_id)')) {
            return Result::databaseFailure('Could not index jobs.real_run_of_job_id: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Jobs carry the dry run a real run carries out.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
