<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\Tasks\Execution\Models\JobLifecycle;

/**
 * When each title held back from its rescan was first held, and the runs that hold it or wait to
 * look at it again.
 *
 * A hold lasts while one of its runs is queued or working. A run the app's stop or a crash ended
 * queued no other, so it keeps the hold
 * {@see SettingsRegistry::MEDIAMANAGER_RESCAN_HOLD_LIMIT_SECONDS} more, until a scan asks again. A
 * run that finished without the title, or that a person canceled, keeps nothing.
 *
 * Several runs can wait for one title. The rescan sent at the limit answers each that held it or
 * was queued for it, so none starts the hold again. A run queued or asked for later is not
 * answered. A title is counted apart
 * for each {@see RescanAsks}, so a rescan answers no run that asks a connection it did not ask.
 */
final class MediaManagerRescanHoldRepository
{
    private const int WAITS = 0;
    private const int BEING_SENT = 1;
    private const int ANSWERED = 2;

    /** Whether the job `j` is the run of a hold row. A database restored from a backup gives a job's id out again. */
    private const string SAME_JOB = 'j.id = r.job_id AND j.created_at = r.job_created_at';

    /** When the run was created, or an empty text for a run with no job. */
    private const string JOB_CREATED_AT = 'COALESCE((SELECT created_at FROM "main"."jobs" WHERE id = :job_id), \'\')';

    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Records that the run `$jobId` holds the title, and returns when the title was first held
     * as a Unix time. It records nothing and returns 0 when the rescan sent at the limit answered
     * the run.
     *
     * @return Result<int>
     */
    public function hold(string $titlePath, RescanAsks $asks, int $jobId, int $now): Result
    {
        $ended = $this->dropEnded($now);
        if ($ended->isFailure()) {
            return $ended;
        }
        $run = [
            ':title_path' => [PathNormalizer::normalize($titlePath), SQLITE3_TEXT],
            ':asks'      => [$asks->value, SQLITE3_TEXT],
            ':job_id'    => [max(0, $jobId), SQLITE3_INTEGER],
        ];
        $answered = $this->runner->exists(
            'SELECT 1 FROM "runtime"."mediamanager_rescan_hold_runs" WHERE title_path = :title_path AND asks = :asks AND job_id = :job_id AND answer = :answered',
            [...$run, ':answered' => [self::ANSWERED, SQLITE3_INTEGER]],
            'whether a media manager rescan was sent at its limit',
            LogCategory::forClass(self::class),
        );
        if ($answered->isFailure()) {
            return $answered;
        }
        if ($answered->getValue()) {
            return Result::successWithInt(0, 'The rescan was sent at its limit.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $at = DbClock::fromTimestamp($now);
        /* sql-identifier: JOB_CREATED_AT is a literal subquery */
        $recorded = $this->runner->execute(
            'INSERT INTO "runtime"."mediamanager_rescan_hold_runs" (title_path, asks, job_id, job_created_at, held_at)
             VALUES (:title_path, :asks, :job_id, ' . self::JOB_CREATED_AT . ', :now)
             ON CONFLICT(title_path, asks, job_id) DO UPDATE SET job_created_at = excluded.job_created_at, held_at = excluded.held_at',
            [...$run, ':now' => [$at, SQLITE3_TEXT]],
            'record the run that holds a media manager rescan',
            LogCategory::forClass(self::class),
        );
        if ($recorded->isFailure()) {
            return $recorded;
        }
        $held = $this->runner->executeReturning(
            'INSERT INTO "runtime"."mediamanager_rescan_holds" (title_path, asks, held_since) VALUES (:title_path, :asks, :now)
             ON CONFLICT(title_path, asks) DO UPDATE SET held_since = COALESCE(held_since, excluded.held_since)
             RETURNING held_since',
            [':title_path' => $run[':title_path'], ':asks' => $run[':asks'], ':now' => [$at, SQLITE3_TEXT]],
            'hold a media manager rescan',
            LogCategory::forClass(self::class),
        );
        if ($held->isFailure()) {
            return $held;
        }

        return Result::successWithInt(
            DbClock::parse(RowCast::string($held->getValue()[0]['held_since'] ?? null)) ?? $now,
            'Rescan hold recorded.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * When each held title of `$titlePaths` was first held, as Unix times keyed by the path given.
     *
     * @param list<string> $titlePaths
     * @return Result<array<string, int>>
     */
    public function heldSince(array $titlePaths, RescanAsks $asks): Result
    {
        $byPath = [];
        foreach ($titlePaths as $titlePath) {
            $byPath[PathNormalizer::normalize($titlePath)][] = $titlePath;
        }
        $since = [];
        foreach (array_chunk(array_map(strval(...), array_keys($byPath)), 500) as $chunk) {
            $in = SqlFragment::inList('title_path', $chunk, new SqlPlaceholderAllocator());
            $rows = $this->runner->fetchAll(
                'SELECT title_path, held_since FROM "runtime"."mediamanager_rescan_holds" WHERE held_since IS NOT NULL AND asks = :asks AND ' . $in->sql,
                [...$in->bindings, ':asks' => [$asks->value, SQLITE3_TEXT]],
                'media manager rescan holds',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $first = DbClock::parse(RowCast::string($row['held_since'] ?? null));
                if ($first === null) {
                    continue;
                }
                foreach ($byPath[RowCast::string($row['title_path'] ?? null)] ?? [] as $titlePath) {
                    $since[$titlePath] = $first;
                }
            }
        }

        return Result::successWithArray($since, 'Rescan holds read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The run a title with these asks joins for each of the titles, {@see RescanAsks::joins()}, keyed by the normalized title
     * path: a run that held the title, or was queued to look at it again, that has not finished,
     * that no stop was asked of, and that no rescan sent at the limit answered. The oldest such
     * run answers for a title. `$exceptJobId` leaves the asking run itself out.
     *
     * @param list<string> $titlePaths
     * @return Result<array<string, int>>
     */
    public function waitingRuns(array $titlePaths, RescanAsks $asks, int $exceptJobId = 0): Result
    {
        $waiting = [];
        foreach (array_chunk(array_values(array_unique(array_map(PathNormalizer::normalize(...), $titlePaths))), 500) as $chunk) {
            $allocator = new SqlPlaceholderAllocator();
            $in = SqlFragment::inList('r.title_path', $chunk, $allocator);
            $asked = SqlFragment::inList('r.asks', array_column($asks->joins(), 'value'), $allocator);
            /* sql-identifier: the status list is JobLifecycle's own literal list, and SAME_JOB a literal condition */
            $rows = $this->runner->fetchAll(
                'SELECT r.title_path, MIN(r.job_id) AS job_id FROM "runtime"."mediamanager_rescan_hold_runs" AS r
                  WHERE ' . $asked->sql . ' AND r.answer = :waits AND r.job_id > 0 AND r.job_id <> :except AND ' . $in->sql . '
                    AND EXISTS (SELECT 1 FROM "main"."jobs" j WHERE ' . self::SAME_JOB . '
                                   AND j.status IN (' . JobLifecycle::activeSqlList(includeQueued: true) . ')
                                   AND j.cancel_requested_at IS NULL)
                  GROUP BY r.title_path',
                [
                    ...$in->bindings,
                    ...$asked->bindings,
                    ':waits'  => [self::WAITS, SQLITE3_INTEGER],
                    ':except' => [max(0, $exceptJobId), SQLITE3_INTEGER],
                ],
                'the runs that wait for held media manager rescans',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $waiting[RowCast::string($row['title_path'] ?? null)] = RowCast::int($row['job_id'] ?? null);
            }
        }

        return Result::successWithArray($waiting, 'Waiting rescan runs read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * When the run `$jobId` starts, in seconds since the epoch, from the `not_before` of a run
     * that waits in the queue for it, or null when the run holds no set time: it is running, it
     * waits for a free worker only, or it is gone.
     *
     * @return Result<int|null>
     */
    public function queuedStart(int $jobId): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT not_before FROM "main"."jobs" WHERE id = :id AND status = :queued',
            [
                ':id'     => [$jobId, SQLITE3_INTEGER],
                ':queued' => [JobLifecycle::Queued->value, SQLITE3_TEXT],
            ],
            'the start of a waiting rescan run',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $start = DbClock::parse(RowCast::string($row->getValue()['not_before'] ?? null));

        return Result::successWithNullableInt($start, 'Waiting rescan run start read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Records that the run `$jobId` was queued, or asked again while it waited, for the titles.
     * It writes nothing for a title that is not held. A run an earlier rescan answered has
     * the rescan to send again.
     *
     * @param list<string> $titlePaths
     * @return Result<null>
     */
    public function queued(array $titlePaths, RescanAsks $asks, int $jobId): Result
    {
        foreach ($jobId < 1 ? [] : array_chunk(array_map(PathNormalizer::normalize(...), $titlePaths), 500) as $chunk) {
            $in = SqlFragment::inList('title_path', $chunk, new SqlPlaceholderAllocator());
            /* sql-identifier: JOB_CREATED_AT is a literal subquery */
            $written = $this->runner->execute(
                'INSERT INTO "runtime"."mediamanager_rescan_hold_runs" (title_path, asks, job_id, job_created_at, held_at)
                 SELECT title_path, asks, :job_id, ' . self::JOB_CREATED_AT . ', :now FROM "runtime"."mediamanager_rescan_holds" WHERE asks = :asks AND ' . $in->sql . '
                 ON CONFLICT(title_path, asks, job_id) DO UPDATE SET job_created_at = excluded.job_created_at, held_at = excluded.held_at, answer = excluded.answer',
                [
                    ...$in->bindings,
                    ':asks'   => [$asks->value, SQLITE3_TEXT],
                    ':job_id' => [$jobId, SQLITE3_INTEGER],
                    ':now'    => [DbClock::now(), SQLITE3_TEXT],
                ],
                'record the run that looks at held titles again',
                LogCategory::forClass(self::class),
            );
            if ($written->isFailure()) {
                return $written;
            }
        }

        /** @var Result<null> */
        return Result::success('Rescan holds queued.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Marks the runs that wait for the title as the ones the rescan about to be sent answers. A
     * run asked for while the rescan is sent loses the mark.
     *
     * @return Result<int>
     */
    public function sending(string $titlePath, RescanAsks $asks): Result
    {
        return $this->mark($titlePath, $asks, self::WAITS, self::BEING_SENT);
    }

    /**
     * Takes the marks of {@see sending()} back, because the rescan was not sent.
     *
     * @return Result<int>
     */
    public function notSent(string $titlePath, RescanAsks $asks): Result
    {
        return $this->mark($titlePath, $asks, self::BEING_SENT, self::WAITS);
    }

    /**
     * Ends the title's hold, because its rescan was sent at the limit, and answers the marked runs.
     *
     * @return Result<int>
     */
    public function answer(string $titlePath, RescanAsks $asks): Result
    {
        $marked = $this->mark($titlePath, $asks, self::BEING_SENT, self::ANSWERED);
        if ($marked->isFailure()) {
            return $marked;
        }
        $in = SqlFragment::inList('asks', self::valuesOf($asks), new SqlPlaceholderAllocator());

        return $this->runner->execute(
            'UPDATE "runtime"."mediamanager_rescan_holds" SET held_since = NULL WHERE title_path = :title_path AND ' . $in->sql,
            [...$in->bindings, ':title_path' => [PathNormalizer::normalize($titlePath), SQLITE3_TEXT]],
            'answer a held media manager rescan',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Ends the title's holds, because it settled. A title that is not held, which is nearly every
     * one, costs one read by key and no write.
     *
     * @return Result<null>
     */
    public function end(string $titlePath): Result
    {
        $bindings = [':title_path' => [PathNormalizer::normalize($titlePath), SQLITE3_TEXT]];
        $held = $this->runner->exists(
            'SELECT 1 FROM "runtime"."mediamanager_rescan_holds" WHERE title_path = :title_path',
            $bindings,
            'whether a media manager rescan is held',
            LogCategory::forClass(self::class),
        );
        if ($held->isFailure()) {
            return $held;
        }
        if ($held->getValue()) {
            $deleted = $this->runner->execute(
                'DELETE FROM "runtime"."mediamanager_rescan_hold_runs" WHERE title_path = :title_path',
                $bindings,
                'end the runs of a media manager rescan hold',
                LogCategory::forClass(self::class),
            );
            if ($deleted->isFailure()) {
                return $deleted;
            }
            $deleted = $this->runner->execute(
                'DELETE FROM "runtime"."mediamanager_rescan_holds" WHERE title_path = :title_path',
                $bindings,
                'end a media manager rescan hold',
                LogCategory::forClass(self::class),
            );
            if ($deleted->isFailure()) {
                return $deleted;
            }
        }

        /** @var Result<null> */
        return Result::success('Rescan hold ended.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Drops the runs that ended, ends the holds no run is left for, and deletes the rows of the
     * titles no run is left for.
     *
     * @return Result<int>
     */
    private function dropEnded(int $now): Result
    {
        $unfinished = JobLifecycle::activeSqlList(includeQueued: true);

        /* sql-identifier: the status list is JobLifecycle's own literal list, and SAME_JOB a literal condition */
        $dropped = $this->runner->execute(
            'DELETE FROM "runtime"."mediamanager_rescan_hold_runs" AS r
              WHERE NOT EXISTS (SELECT 1 FROM "main"."jobs" j WHERE ' . self::SAME_JOB . ' AND j.status IN (' . $unfinished . '))
                AND NOT (r.held_at >= :cutoff
                         AND (r.job_id = 0 OR EXISTS (SELECT 1 FROM "main"."jobs" j
                                                       WHERE ' . self::SAME_JOB . ' AND j.cancel_requested_at IS NULL
                                                         AND j.status IN (:failed, :canceled))))',
            [
                ':cutoff'   => [DbClock::fromTimestamp($now - SettingsRegistry::MEDIAMANAGER_RESCAN_HOLD_LIMIT_SECONDS), SQLITE3_TEXT],
                ':failed'   => [JobLifecycle::Failed->value, SQLITE3_TEXT],
                ':canceled' => [JobLifecycle::Canceled->value, SQLITE3_TEXT],
            ],
            'drop the ended runs of media manager rescan holds',
            LogCategory::forClass(self::class),
        );
        if ($dropped->isFailure()) {
            return $dropped;
        }
        $ended = $this->runner->execute(
            'UPDATE "runtime"."mediamanager_rescan_holds" AS h SET held_since = NULL
              WHERE held_since IS NOT NULL
                AND NOT EXISTS (SELECT 1 FROM "runtime"."mediamanager_rescan_hold_runs" r
                                 WHERE r.title_path = h.title_path AND r.asks = h.asks AND r.answer <> :answered)',
            [':answered' => [self::ANSWERED, SQLITE3_INTEGER]],
            'end media manager rescan holds',
            LogCategory::forClass(self::class),
        );
        if ($ended->isFailure()) {
            return $ended;
        }

        return $this->runner->execute(
            'DELETE FROM "runtime"."mediamanager_rescan_holds" AS h
              WHERE held_since IS NULL
                AND NOT EXISTS (SELECT 1 FROM "runtime"."mediamanager_rescan_hold_runs" r WHERE r.title_path = h.title_path AND r.asks = h.asks)',
            [],
            'drop ended media manager rescan holds',
            LogCategory::forClass(self::class),
        );
    }

    /** @return Result<int> */
    private function mark(string $titlePath, RescanAsks $asks, int $from, int $to): Result
    {
        $in = SqlFragment::inList('asks', self::valuesOf($asks), new SqlPlaceholderAllocator());

        return $this->runner->execute(
            'UPDATE "runtime"."mediamanager_rescan_hold_runs" SET answer = :to WHERE title_path = :title_path AND answer = :from AND ' . $in->sql,
            [
                ...$in->bindings,
                ':title_path' => [PathNormalizer::normalize($titlePath), SQLITE3_TEXT],
                ':from'      => [$from, SQLITE3_INTEGER],
                ':to'        => [$to, SQLITE3_INTEGER],
            ],
            'mark the runs a media manager rescan answers',
            LogCategory::forClass(self::class),
        );
    }

    /** @return list<string> */
    private static function valuesOf(RescanAsks $asks): array
    {
        return array_column($asks->answers(), 'value');
    }
}
