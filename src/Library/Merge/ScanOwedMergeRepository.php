<?php

declare(strict_types=1);

namespace App\Library\Merge;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;

/**
 * The `scan_owed_merges` table: which scans have written satellite rows and not yet
 * committed the canonical merge that makes them visible.
 *
 * A scan records its debt before its first satellite write and settles it after its final
 * merge commits. A scan killed in between leaves its row, and the canonical columns of
 * whatever it touched stay stale, because no later scan knows which titles those were. The
 * next scan or `RebuildTitleMetadataSystemTask` repays such a debt with a whole-library merge, which
 * costs about 4 s on a 13,800-title library.
 *
 * A row belongs to a job id, because scans of different libraries can overlap. A debt is
 * abandoned only when its job is no longer starting or running, so a scan never repays, or
 * settles, another scan's debt while that scan is still writing. A scan with no job records
 * job id 0, and a leftover row under 0 is always abandoned, to a scan with no job as well. A schema
 * step that adds a canonical column owes its merge under 0 too.
 */
class ScanOwedMergeRepository
{
    private const string CATEGORY = self::class;

    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /** @return Result<int> */
    public function record(int $jobId): Result
    {
        return $this->sqliteStatementRunner->execute(
            'INSERT INTO scan_owed_merges (job_id, owed_at) VALUES (:job_id, :owed_at)
             ON CONFLICT(job_id) DO UPDATE SET owed_at = excluded.owed_at',
            [
                ':job_id'      => [max(0, $jobId), SQLITE3_INTEGER],
                ':owed_at' => [DbClock::now(), SQLITE3_TEXT],
            ],
            'record',
            LogCategory::forClass(self::CATEGORY),
        );
    }

    /**
     * The debts whose scan is gone, leaving out `$exceptJobId`, as the moment each was recorded by job
     * id. The row under 0 is never the asking scan's own, because a scan asks before it records its debt.
     *
     * @return Result<array<int, string>>
     */
    public function findAbandoned(int $exceptJobId): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            "SELECT d.job_id, d.owed_at FROM scan_owed_merges d
             WHERE (d.job_id <> :except_job_id OR d.job_id = 0)
               AND NOT EXISTS (
                   SELECT 1 FROM jobs j
                    WHERE j.id = d.job_id AND j.status IN ('starting', 'running')
               )
             ORDER BY d.job_id",
            [':except_job_id' => [max(0, $exceptJobId), SQLITE3_INTEGER]],
            'findAbandoned',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($fetchResult->isFailure()) {
            return Result::databaseFailure($fetchResult->getMessage())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $abandoned = [];
        foreach ($fetchResult->getValue() as $row) {
            $abandoned[RowCast::int($row['job_id'] ?? null)] = RowCast::string($row['owed_at'] ?? null);
        }

        return Result::successWithArray($abandoned, 'Abandoned owed merges listed.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Removes the given debts {@see findAbandoned()} read and the run's own, once a merge that started
     * after they were read has committed. One recorded again meanwhile stays, because the merge may
     * have passed the titles it is about.
     *
     * @param array<int, string> $abandoned
     * @return Result<int> The number of debts removed.
     */
    public function settle(array $abandoned, ?int $ownJobId = null): Result
    {
        $settled = 0;
        foreach (($ownJobId === null ? [] : [max(0, $ownJobId) => null]) + $abandoned as $jobId => $owedAt) {
            $result = $this->sqliteStatementRunner->execute(
                'DELETE FROM scan_owed_merges WHERE job_id = :job_id AND (:owed_at IS NULL OR owed_at = :owed_at)',
                [':job_id' => [$jobId, SQLITE3_INTEGER], ':owed_at' => [$owedAt, $owedAt === null ? SQLITE3_NULL : SQLITE3_TEXT]],
                'settle',
                LogCategory::forClass(self::CATEGORY),
            );
            if ($result->isFailure()) {
                return $result;
            }
            $settled += $result->getValue();
        }

        return Result::successWithInt($settled, 'Owed merges settled.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}
