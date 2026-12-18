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
use App\Library\Owed\OwedWorkLedger;

/**
 * Which scans have written satellite rows and not yet committed the canonical merge that makes
 * them visible: the rows of the reason {@see OwedWorkLedger::CANONICAL_MERGE} in the owed work
 * ledger, whose subject is the job.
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
    private readonly OwedWorkLedger $ledger;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory, OwedWorkLedger $ledger)
    {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
        $this->ledger = $ledger;
    }

    /** @return Result<int> */
    public function record(int $jobId): Result
    {
        return $this->ledger->write(fn(int $seq): Result => $this->sqliteStatementRunner->execute(
            'INSERT INTO scan_owed_work_items (reason, source, subject_id, subject_path, written_at, written_seq) VALUES (:reason, \'\', :job_id, \'\', :owed_at, :seq)
             ON CONFLICT(reason, source, subject_id, subject_path) DO UPDATE SET written_at = excluded.written_at, written_seq = excluded.written_seq',
            [
                ':reason'  => [OwedWorkLedger::CANONICAL_MERGE, SQLITE3_TEXT],
                ':job_id'  => [max(0, $jobId), SQLITE3_INTEGER],
                ':owed_at' => [DbClock::now(), SQLITE3_TEXT],
                ':seq'     => [$seq, SQLITE3_INTEGER],
            ],
            'record',
            LogCategory::forClass(self::CATEGORY),
        ), 'record an owed merge');
    }

    /**
     * The debts whose scan is gone, leaving out `$exceptJobId`, as the number of the ledger's write
     * that recorded each, by job id. The row under 0 is never the asking scan's own, because a scan
     * asks before it records its debt.
     *
     * @return Result<array<int, int>>
     */
    public function findAbandoned(int $exceptJobId): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            "SELECT d.subject_id AS job_id, d.written_seq FROM scan_owed_work_items d
             WHERE d.reason = :reason AND (d.subject_id <> :except_job_id OR d.subject_id = 0)
               AND NOT EXISTS (
                   SELECT 1 FROM jobs j
                    WHERE j.id = d.subject_id AND j.status IN ('starting', 'running')
               )
             ORDER BY d.subject_id",
            [':reason' => [OwedWorkLedger::CANONICAL_MERGE, SQLITE3_TEXT], ':except_job_id' => [max(0, $exceptJobId), SQLITE3_INTEGER]],
            'findAbandoned',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($fetchResult->isFailure()) {
            return Result::databaseFailure($fetchResult->getMessage())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $abandoned = [];
        foreach ($fetchResult->getValue() as $row) {
            $abandoned[RowCast::int($row['job_id'] ?? null)] = RowCast::int($row['written_seq'] ?? null);
        }

        return Result::successWithArray($abandoned, 'Abandoned owed merges listed.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Removes the given debts {@see findAbandoned()} read and the run's own, once a merge that started
     * after they were read has committed. One recorded again meanwhile stays, because the merge may
     * have passed the titles it is about.
     *
     * @param array<int, int> $abandoned
     * @return Result<int> The number of debts removed.
     */
    public function settle(array $abandoned, ?int $ownJobId = null): Result
    {
        $settled = 0;
        foreach (($ownJobId === null ? [] : [max(0, $ownJobId) => null]) + $abandoned as $jobId => $writtenSeq) {
            $result = $this->sqliteStatementRunner->execute(
                'DELETE FROM scan_owed_work_items WHERE reason = :reason AND subject_id = :job_id AND (:written_seq IS NULL OR written_seq = :written_seq)',
                [':reason' => [OwedWorkLedger::CANONICAL_MERGE, SQLITE3_TEXT], ':job_id' => [$jobId, SQLITE3_INTEGER], ':written_seq' => [$writtenSeq, $writtenSeq === null ? SQLITE3_NULL : SQLITE3_INTEGER]],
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
