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
 * v131 to v132: adds the reviewed mark and the retry origin to `jobs`.
 *
 * `reviewed_at` and `review_source` record when and how a failed run was marked reviewed.
 * `retry_of_job_id` names the run a retry retries. All three arrive empty.
 *
 * `idx_jobs_unreviewed_errors` serves the Health alert's unreviewed failure count, which
 * otherwise walks the primary key from its cursor: 9.9 ms against 0.05 ms on 30,000 jobs
 * with 112 error runs, 2026-10-17. The Task Dashboard counts seek `idx_jobs_status` already.
 */
final class V132JobReviewMark implements MigrationStep
{
    private const string CATEGORY = self::class;

    /** The partial index over unreviewed error runs. */
    private const string UNREVIEWED_ERRORS_INDEX = "CREATE INDEX IF NOT EXISTS idx_jobs_unreviewed_errors ON jobs(id) WHERE status IN ('failed', 'completed_with_errors') AND reviewed_at IS NULL";

    public function targetVersion(): int
    {
        return 132;
    }

    public function describe(): string
    {
        return 'Adding the reviewed mark and the retry origin of a job';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $ddl->addColumnIfMissing('jobs', 'reviewed_at', 'TEXT');
        $ddl->addColumnIfMissing('jobs', 'review_source', 'TEXT');
        $ddl->addColumnIfMissing('jobs', 'retry_of_job_id', 'INTEGER REFERENCES jobs(id) ON DELETE SET NULL');
        foreach (['reviewed_at', 'review_source', 'retry_of_job_id'] as $column) {
            if (!$ddl->columnExists('jobs', $column)) {
                return Result::databaseFailure('Could not add jobs.' . $column . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }

        if (!$db->exec('CREATE INDEX IF NOT EXISTS idx_jobs_retry_of ON jobs(retry_of_job_id)')) {
            return Result::databaseFailure('Could not index jobs.retry_of_job_id: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        if (!$db->exec(self::UNREVIEWED_ERRORS_INDEX)) {
            return Result::databaseFailure('Could not index the unreviewed error runs: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        return Result::success('Jobs carry the reviewed mark and the retry origin.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}
