<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

use App\Connections\Registry\UnreadConnection;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\FailureCause;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * SQL owner of `runtime.job_awaited_outages`: the runs whose only problem was connections they could
 * not read, each with the connections the connection monitor did not hold unavailable yet.
 *
 * {@see settle()} compares them with the outages the monitor found. A run every one of whose
 * connections was down for an outage the run met gets {@see FailureCause::UnavailableConnection},
 * so Settings → Status counts it no more. A run with a connection that the monitor saw answer after
 * the run met it down, with no such outage, stays counted for good. The order in which the run and
 * the monitor write does not matter, because both judge the stored rows afterwards, and the cause
 * is written before the rows are deleted, so a stop between the two loses nothing.
 */
final class AwaitedOutageRepository
{
    /** Whether the monitor found an outage that the row `w` met. */
    private const string MET_AN_OUTAGE = 'EXISTS (SELECT 1 FROM "runtime"."connection_outages" o
                  WHERE o.connection_config_key = w.connection_config_key AND o.fingerprint = w.fingerprint
                    AND o.answered_before < w.met_at AND (o.ended_at IS NULL OR w.met_at <= o.ended_at))';

    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, SqliteRunnerFactory $sqliteRunnerFactory, LoggerInterface $logger)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Keeps the connections a run that just ended waits for.
     *
     * @param list<UnreadConnection> $connections
     * @return Result<int>
     */
    public function add(int $jobId, array $connections): Result
    {
        $added = 0;
        foreach ($connections as $connection) {
            $written = $this->runner->execute(
                'INSERT OR REPLACE INTO "runtime"."job_awaited_outages" (job_id, connection_config_key, fingerprint, met_at)
                 VALUES (:job_id, :connection, :fingerprint, :met_at)',
                [
                    ':job_id'      => [$jobId, SQLITE3_INTEGER],
                    ':connection'  => [$connection->id, SQLITE3_TEXT],
                    ':fingerprint' => [$connection->fingerprint, SQLITE3_TEXT],
                    ':met_at'      => [$connection->metAt, SQLITE3_TEXT],
                ],
                'awaited outage write',
                LogCategory::forClass(self::class),
            );
            if ($written->isFailure()) {
                return $written;
            }
            $added++;
        }

        return Result::successWithInt($added, 'The connections the run waits for are kept.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Judges the runs that wait by what the monitor found, and answers how many Settings → Status
     * counts no more.
     *
     * @return Result<int>
     */
    public function settle(): Result
    {
        $category = LogCategory::forClass(self::class);
        $waiting = $this->runner->fetchOne('SELECT 1 FROM "runtime"."job_awaited_outages"', [], 'awaited outage read', $category);
        if ($waiting->isFailure()) {
            return $waiting;
        }
        if ($waiting->getValue() === null) {
            return Result::successWithInt(0, 'No run waits for the connection monitor.', LogLevel::Debug)->withCategory($category);
        }
        /* sql-identifier: the test is the class's own literal */
        $settled = $this->runner->execute(
            'UPDATE "jobs" SET failure_cause = :cause
              WHERE failure_cause IS NULL
                AND status IN (\'failed\', \'completed_with_errors\')
                AND id IN (SELECT w.job_id FROM "runtime"."job_awaited_outages" w
                            GROUP BY w.job_id HAVING MIN(' . self::MET_AN_OUTAGE . ') = 1)',
            [':cause' => [FailureCause::UnavailableConnection->value, SQLITE3_TEXT]],
            'awaited outage settle',
            $category,
        );
        if ($settled->isFailure()) {
            return $settled;
        }
        /* sql-identifier: the test is the class's own literal */
        $judged = $this->runner->execute(
            'DELETE FROM "runtime"."job_awaited_outages"
              WHERE (SELECT j.failure_cause FROM "jobs" j WHERE j.id = "job_awaited_outages".job_id) IS NOT NULL
                 OR job_id IN (SELECT w.job_id FROM "runtime"."job_awaited_outages" w
                                 JOIN "runtime"."connection_health_states" s ON s.connection_config_key = w.connection_config_key
                                WHERE (s.fingerprint <> w.fingerprint OR s.last_answered_at >= w.met_at)
                                  AND NOT ' . self::MET_AN_OUTAGE . ')',
            [],
            'awaited outage forget',
            $category,
        );

        return $judged->isFailure() ? $judged : $settled;
    }
}
