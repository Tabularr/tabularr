<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteBusyRetry;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Files\SameFileOnDisk;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\ProcessPresence;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\History\JobFileState;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\SavedTaskOptions;
use App\Tasks\Execution\Support\TaskRunEventRecorder;
use App\Tasks\Execution\TaskOptionHistory;
use App\Tasks\Execution\TaskRegistry;

/**
 * The task system's concurrency core: queue-claim, per-file mutation claims, and
 * per-file path locks.
 *
 * The whole claim and lock discipline lives in this one file. It owns the atomic
 * primitives behind the queue-drain contract, where a launch queues on contention and is
 * never dropped, and a user task runs in parallel across paths and serially per path. The
 * eligibility decisions live in {@see \App\Tasks\Execution\QueuedJobGate}, and this
 * repository provides the race-free primitives that gate composes:
 *
 *  - `job_path_locks` is the atomic mutex on a file or on a folder and all under it, claimed at
 *    queue-claim time in {@see claimQueuedJobWithPathLocks()} and released on any terminal transition through
 *    {@see releasePathLocks()}, which the lifecycle repository's markFinished() and
 *    forceCancelFinalize() call.
 *  - The processing state of a file in `runtime.job_listed_files` is the in-batch per-file
 *    mutation guard, taken by {@see tryClaimFileForProcessing()} and given back by
 *    {@see releaseFileClaim()}.
 *
 * Each claim path takes its schema's writer lock up front to serialize claimants
 * and self-heals a dead holder's marker through PID liveness. Those semantics
 * are the product, so preserve them.
 */
class TaskQueueRepository
{
    /** The trigger source of a scan the folder watcher queues. */
    public const string WATCH_TRIGGER = 'watch';

    /** The trigger source of a scan Get Recent Changes from Managers and Servers queues, which a running scan takes in as it does a watch scan. */
    public const string RECENT_CHANGES_TRIGGER = 'recent-changes';

    /**
     * The options a queued scan may carry and still be taken in by a running scan. They say where
     * and within what limits a scan runs, never what it reads. The files a watcher's events named
     * are taken in with their folders, and the running scan reads them as the watch scan would.
     *
     * @var list<string>
     */
    private const array INTAKE_NEUTRAL_OPTIONS = ['run_all', 'library_ids', 'memory_limit_mb', 'run_time_limit_seconds', TaskJob::WATCHED_FILES_OPTION];

    /** How often a claim asks the disk again about locks planted while it asked. */
    private const int SPELLING_ATTEMPTS = 3;

    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;
    private readonly SqliteTransactionRunner $transactionRunner;

    public function __construct(
        private readonly MainDatabase     $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly LoggerInterface     $logger,
        private readonly TaskRegistry $taskRegistry,
        private readonly ResultHandler $resultHandler,
        private readonly SameFileOnDisk $sameFile,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
        $this->transactionRunner = $sqliteRunnerFactory->createTransactionRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Atomically claims a file for in-place mutation by moving it to the processing state in
     * this job's file list, and only when no other live worker is mutating that same file. It is the per-file exclusivity guard for a file-mutating task, and it keeps all
     * coordination in SQLite rather than in an advisory `flock`.
     *
     * Correctness rests on two things:
     *  1. The runtime.db writer lock is taken up front, so two claimers
     *     serialize: the second cannot run its conflict check until the first
     *     has committed its marker, closing the check-then-set TOCTOU window.
     *  2. Only mutating tasks ever move a file to the processing state, so a processing
     *     file in another running job is by definition a concurrent mutation of the same
     *     file.
     *
     * Stale markers self-heal: a claim held by a dead worker is ignored here
     * (PID liveness) and swept by finalizeUnresolvedJobFiles on the holder's
     * reconcile, so a crashed worker never blocks a file permanently (the
     * property `flock` gave us via kernel auto-release).
     *
     * `$alongPaths` are the other files the change moves with this one, such as a video's
     * subtitles or the later parts of a join. They are claimed in the same transaction, so the
     * claim holds every file or none, and each is listed in the run while it is held, because a
     * claim is a mark on the run's own list row. {@see releaseFileClaim()} takes each out of the
     * list again unless the run listed it itself. See docs/TASK_ENGINE.md "Files that move
     * along". A claim of `$alongPaths` alone holds those files and no file of its own, as the
     * rename of a folder does.
     *
     * @param list<string> $alongPaths
     * @return Result<bool> true = claimed; false = contended (retry);
     *                      failure = hard DB error.
     */
    public function tryClaimFileForProcessing(int $jobId, int $mediaFileId, ?string $filePath, array $alongPaths = []): Result
    {
        $path = $filePath !== null && !PathNormalizer::isBlank($filePath) ? $filePath : '';
        $along = self::alongPaths($path, $alongPaths);
        if ($jobId < 1 || ($mediaFileId < 1 && $path === '' && $along === [])) {
            // No job context and no stable file identity, so there is nothing to
            // serialize on.
            return Result::successWithBool(true, 'File claim skipped (no job/identity).', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // The library holds a row per spelling it was given, and a file outside every library
        // has only its path, so another run can hold this file under another name. What the disk
        // says about each such name is read before the writer lock is taken, and again when a
        // new one was marked meanwhile.
        return $this->withSpellings(
            fn(SpellingAnswers $sameFile): Result => $this->otherSpellingsInWork($jobId, [$path, ...$along], $sameFile),
            fn(SpellingAnswers $sameFile): Result => $this->claimFile($jobId, $mediaFileId, $path, $along, $sameFile),
            Result::successWithBool(false, 'File claim contended (claims kept changing).', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class)),
        );
    }

    /**
     * Runs a step that compares spellings inside a transaction: `$read` first asks the disk about
     * the rows there are, and `$step` compares them again under the writer lock. A row planted
     * between the two has no answer, so the step runs again, and `$givenUp` is the result when
     * such rows keep coming.
     *
     * @template T
     * @param \Closure(SpellingAnswers): Result<mixed> $read
     * @param \Closure(SpellingAnswers): Result<T> $step
     * @param Result<T> $givenUp
     * @return Result<T>
     */
    private function withSpellings(\Closure $read, \Closure $step, Result $givenUp): Result
    {
        $sameFile = new SpellingAnswers($this->sameFile->key(...), $this->sameFile->isOne(...));
        for ($attempt = 1; $attempt <= self::SPELLING_ATTEMPTS; $attempt++) {
            $sameFile->open();
            $rows = $read($sameFile);
            if ($rows->isFailure()) {
                return $rows;
            }
            $sameFile->hold();
            $result = $step($sameFile);
            if (!$sameFile->missed()) {
                return $result;
            }
        }

        return $givenUp;
    }

    /**
     * The normalized files a claim moves along with `$path`, each once, without `$path`.
     *
     * @param list<string> $alongPaths
     * @return list<string>
     */
    private static function alongPaths(string $path, array $alongPaths): array
    {
        $own = PathNormalizer::normalize($path);
        $along = [];
        foreach ($alongPaths as $alongPath) {
            $normalized = PathNormalizer::normalize($alongPath);
            if ($normalized !== '' && $normalized !== $own) {
                $along[$normalized] = $normalized;
            }
        }

        return array_values($along);
    }

    /**
     * The workers of the other live runs at work on any of the files by its path, under any
     * spelling. The rows are read once for every path.
     *
     * It is asked on every host, because one run can list a file by its path before a scan
     * registers it and another by the library's id, and the claim by id sees only the second.
     *
     * @param list<string> $paths
     * @return Result<list<array<string, mixed>>>
     */
    private function otherSpellingsInWork(int $jobId, array $paths, SpellingAnswers $sameFile): Result
    {
        $paths = array_values(array_filter($paths, static fn(string $path): bool => $path !== ''));
        if ($paths === []) {
            return Result::successWithArray([], 'No path to compare.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // Each active run is one seek on idx_job_listed_files_state, and few files are in work.
        /* sql-identifier: lifecycle values come from JobLifecycle enum cases */
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT /* bulk-read-allow: the files other live runs have in work, which are few */ COALESCE(mf.file_path, jf.file_path) AS path, j.worker_pid AS worker_pid, j.worker_start_mark AS worker_start_mark
             FROM "jobs" j
             JOIN "runtime"."job_listed_files" l INDEXED BY idx_job_listed_files_state ON l.job_id = j.id AND l.state = 1
             LEFT JOIN media_files mf ON mf.id = l.media_file_id
             LEFT JOIN "runtime"."job_files" jf ON jf.id = l.job_file_id
             WHERE j.status IN (' . JobLifecycle::activeSqlList() . ') AND j.id <> :job_id',
            [':job_id' => [$jobId, SQLITE3_INTEGER]],
            'tryClaimFileForProcessing(spellings)',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $others = [];
        foreach ($rows->getValue() as $row) {
            $rowPath = RowCast::string($row['path'] ?? '');
            // Every pair is asked, so the answers the transaction holds cover each one.
            if (array_filter($paths, static fn(string $path): bool => $sameFile->isOne($path, $rowPath)) !== []) {
                $others[] = $row;
            }
        }

        return Result::successWithArray($others, 'Other spellings read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * One attempt of {@see tryClaimFileForProcessing()}, with what the disk answered about the
     * names other runs hold.
     *
     * @param list<string> $along
     * @return Result<bool>
     */
    private function claimFile(int $jobId, int $mediaFileId, string $path, array $along, SpellingAnswers $sameFile): Result
    {
        // The runner takes runtime.db's writer lock up front to serialize
        // claimers and owns COMMIT/ROLLBACK. A rollback branch carries its intended
        // Result out via $rollbackOutcome and returns false to roll back; the happy
        // path returns true and the claimed result is built after a confirmed COMMIT.
        $rollbackOutcome = null;
        $plantedNoMarker = false;

        $committed = $this->transactionRunner->runImmediateOn(
            RuntimeDatabase::SCHEMA_ALIAS,
            'job_files',
            function () use ($jobId, $mediaFileId, $path, $along, $sameFile, &$rollbackOutcome, &$plantedNoMarker): bool {
                // A file is found across runs on idx_job_listed_files_media, which the literal
                // `media_file_id > 0` lets the planner use. A file with no media_files id is
                // found by its path on the few job_files rows that hold one, and its list row
                // on idx_job_listed_files_path, named because a planner with no statistics walks
                // the whole run on the primary key instead.
                if ($mediaFileId > 0) {
                    $conflictSql = "SELECT j.worker_pid AS worker_pid, j.worker_start_mark AS worker_start_mark
                        FROM \"runtime\".\"job_listed_files\" l
                        JOIN \"jobs\" j ON j.id = l.job_id
                        WHERE l.media_file_id = :mid
                          AND l.media_file_id > 0
                          AND l.state = 1
                          AND l.job_id <> :job_id
                          AND j.status IN (" . JobLifecycle::activeSqlList() . ")";
                    $conflictParams = [':mid' => [$mediaFileId, SQLITE3_INTEGER], ':job_id' => [$jobId, SQLITE3_INTEGER]];
                } else {
                    $conflictSql = "SELECT j.worker_pid AS worker_pid, j.worker_start_mark AS worker_start_mark
                        FROM \"runtime\".\"job_files\" jf
                        JOIN \"runtime\".\"job_listed_files\" l INDEXED BY idx_job_listed_files_path ON l.job_id = jf.job_id AND l.job_file_id = jf.id AND l.media_file_id = 0
                        JOIN \"jobs\" j ON j.id = jf.job_id
                        WHERE jf.media_file_id = 0
                          AND jf.file_path = :path
                          AND l.state = 1
                          AND jf.job_id <> :job_id
                          AND j.status IN (" . JobLifecycle::activeSqlList() . ")";
                    $conflictParams = [':path' => [$path, SQLITE3_TEXT], ':job_id' => [$jobId, SQLITE3_INTEGER]];
                }

                /* sql-identifier: lifecycle values come from JobLifecycle enum cases */
                $conflictResult = $this->sqliteStatementRunner->fetchAll(
                    $conflictSql,
                    $conflictParams,
                    'tryClaimFileForProcessing(conflict)',
                    LogCategory::forClass(self::class),
                );
                if ($conflictResult->isFailure()) {
                    $rollbackOutcome = $conflictResult;
                    return false;
                }

                $spellingsResult = $this->otherSpellingsInWork($jobId, [$path, ...$along], $sameFile);
                if ($spellingsResult->isFailure()) {
                    $rollbackOutcome = $spellingsResult;
                    return false;
                }

                $conflict = false;
                foreach ([...$conflictResult->getValue(), ...$spellingsResult->getValue()] as $row) {
                    $holder = new ProcessIdentity(Cast::toInt($row['worker_pid'] ?? 0, 0), RowCast::string($row['worker_start_mark'] ?? ''));
                    // A gone worker's marker is stale, so it is skipped and the reconcile
                    // sweep ends its run. A live holder, one whose pid runs but cannot be
                    // confirmed, or one recorded as pid 0 and not yet updated, is a real
                    // conflict, and the sweep bounds the unconfirmed one.
                    if (self::holderIsGone($holder)) {
                        continue;
                    }
                    $conflict = true;
                    break;
                }

                if ($conflict) {
                    $rollbackOutcome = Result::successWithBool(false, 'File is being mutated by another worker.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
                    return false;
                }

                // Plant this job's own marker. Only a queued or processing file moves, so a
                // re-run never resurrects a file the run already finished.
                if ($mediaFileId > 0) {
                    $claimSql = 'UPDATE "runtime"."job_listed_files" SET state = 1
                        WHERE media_file_id = :mid AND job_id = :job_id AND media_file_id > 0 AND state IN (0, 1)';
                    $claimParams = [':job_id' => [$jobId, SQLITE3_INTEGER], ':mid' => [$mediaFileId, SQLITE3_INTEGER]];
                } else {
                    // Both rows are found on their path indexes, as in the release below.
                    $claimSql = '/* plan-audit-allow */ UPDATE "runtime"."job_listed_files" INDEXED BY idx_job_listed_files_path SET state = 1
                        WHERE job_id = :job_id AND media_file_id = 0 AND state IN (0, 1)
                          AND job_file_id = (
                              SELECT id FROM "runtime"."job_files" WHERE job_id = :job_id AND file_path = :path AND media_file_id = 0
                          )';
                    $claimParams = [':job_id' => [$jobId, SQLITE3_INTEGER], ':path' => [$path, SQLITE3_TEXT]];
                }

                $claimStmt = $this->db->prepare($claimSql);
                if ($claimStmt === false) {
                    $rollbackOutcome = Result::databaseFailure(
                        $this->formatDatabaseError($this->db->lastErrorCode(), $this->db->lastErrorMsg(), 'tryClaimFileForProcessing(claim)'),
                    );
                    return false;
                }
                foreach ($claimParams as $key => $binding) {
                    $claimStmt->bindValue($key, $binding[0], $binding[1]);
                }
                if ($this->sqliteStatementRunner->executeWrite($claimStmt, 'TaskQueueRepository tryClaimFileForProcessing(claim)') === false) {
                    $rollbackOutcome = Result::databaseFailure(
                        $this->formatDatabaseError($this->db->lastErrorCode(), $this->db->lastErrorMsg(), 'tryClaimFileForProcessing(claim-exec)'),
                    );
                    return false;
                }

                // The row is missing, from an unseeded path, or already terminal, so no
                // marker is planted. It is recorded for the post-commit path to log, and
                // the claim proceeds as a best effort rather than blocking real work on a
                // bookkeeping edge.
                $plantedNoMarker = $this->db->changes() === 0;

                foreach ($along as $alongPath) {
                    $marked = $this->markAlong($jobId, $alongPath);
                    if ($marked->isFailure()) {
                        $rollbackOutcome = $marked;
                        return false;
                    }
                    $plantedNoMarker = $plantedNoMarker || !$marked->getValue();
                }

                return true;
            },
            'tryClaimFileForProcessing',
        );

        // A rollback branch fired, from a conflict, contention or a DB error, so its
        // Result is returned.
        if ($rollbackOutcome !== null) {
            return $rollbackOutcome;
        }

        // No rollback branch, yet the transaction did not commit: the runtime write lock /
        // COMMIT machinery failed (or the closure threw and the runner rolled back). A
        // busy lock is the common cause, so it reports a retry rather than a hard error
        // and the caller keeps block-waiting. Anything else is a real DB failure.
        if ($committed === false) {
            if (SqliteBusyRetry::isBusyOrLockedError($this->db->lastErrorCode(), $this->db->lastErrorMsg())) {
                return Result::successWithBool(false, 'File claim contended (begin busy).', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }
            return Result::databaseFailure(
                $this->formatDatabaseError($this->db->lastErrorCode(), $this->db->lastErrorMsg(), 'tryClaimFileForProcessing(transaction)'),
            );
        }

        if ($plantedNoMarker) {
            $this->logger->debug('File claim planted no marker (row missing/terminal) job=' . $jobId . ' mediaFileId=' . $mediaFileId, LogCategory::forClass(self::class));
        }

        return Result::successWithBool(true, 'File claimed for processing.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Release a file claim taken by {@see tryClaimFileForProcessing}: move this job's
     * processing file back to queued so the file is free again. The state guard reverts only
     * this job's own live marker, and leaves a result the run already wrote untouched. The batch finalizer writes the
     * authoritative terminal status later.
     *
     * The files claimed along with it are released with it: a row the claim listed leaves the
     * run's list, and a row the run listed itself goes back to queued.
     *
     * @param list<string> $alongPaths The files the claim named.
     * @return Result<int>
     */
    public function releaseFileClaim(int $jobId, int $mediaFileId, ?string $filePath, array $alongPaths = []): Result
    {
        if ($jobId < 1) {
            return Result::successWithInt(0, 'File claim release skipped (no job).', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $along = self::alongPaths($filePath ?? '', $alongPaths);
        if ($along !== []) {
            $released = $this->releaseAlong($jobId, $along);
            if ($released->isFailure()) {
                return $released;
            }
        }

        if ($mediaFileId > 0) {
            return $this->sqliteStatementRunner->execute(
                'UPDATE "runtime"."job_listed_files" SET state = 0
                 WHERE media_file_id = :mid AND job_id = :job_id AND media_file_id > 0 AND state = 1',
                [':job_id' => [$jobId, SQLITE3_INTEGER], ':mid' => [$mediaFileId, SQLITE3_INTEGER]],
                'releaseFileClaim',
                LogCategory::forClass(self::class),
            );
        }

        $path = $filePath !== null && !PathNormalizer::isBlank($filePath) ? $filePath : '';
        if ($path === '') {
            return Result::successWithInt(0, 'File claim release skipped (no identity).', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // The path's job_files row and its list row are each found on their path index, as in
        // JobListedFileRepository::listedRow(). An id-keyed index cannot seek a row whose
        // media_file_id is 0.
        return $this->sqliteStatementRunner->execute(
            '/* plan-audit-allow */ UPDATE "runtime"."job_listed_files" INDEXED BY idx_job_listed_files_path SET state = 0
             WHERE job_id = :job_id AND media_file_id = 0 AND state = 1
               AND job_file_id = (
                   SELECT id FROM "runtime"."job_files" WHERE job_id = :job_id AND file_path = :path AND media_file_id = 0
               )',
            [':job_id' => [$jobId, SQLITE3_INTEGER], ':path' => [$path, SQLITE3_TEXT]],
            'releaseFileClaim',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Releases the claim of a folder and the files below it, which holds no file of its own. The
     * rows of the files can have moved with the folder since the claim, so each file the run lists
     * by its library ID is found by its mark in the run's list and not by the path it had.
     *
     * @param list<string> $held The folder and the files as the claim named them.
     * @return Result<int>
     */
    public function releaseFolderClaim(int $jobId, array $held): Result
    {
        $released = $jobId < 1 || $held === [] ? Result::successWithInt(0, 'No folder to release.', LogLevel::Debug) : $this->releaseAlong($jobId, self::alongPaths('', $held));
        if ($jobId < 1 || $released->isFailure()) {
            return $released->withCategory(LogCategory::forClass(self::class));
        }

        return $this->sqliteStatementRunner->execute(
            'UPDATE "runtime"."job_listed_files" SET state = :queued WHERE job_id = :job_id AND state = :processing AND media_file_id > 0',
            [
                ':queued'     => [JobFileState::Queued->value, SQLITE3_INTEGER],
                ':processing' => [JobFileState::Processing->value, SQLITE3_INTEGER],
                ':job_id'     => [$jobId, SQLITE3_INTEGER],
            ],
            'releaseFolderClaim',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Marks a file the claim moves along as in work in this run. A file the run lists, by its
     * library id or its path, takes the mark on that row. Any other is listed by its path with a
     * `job_files` row whose status is `processing`, which no other row carries, so the release
     * knows to take it out again. A file the run has finished already keeps its result.
     *
     * @return Result<bool> Whether the file carries the mark.
     */
    private function markAlong(int $jobId, string $path): Result
    {
        $byId = $this->sqliteStatementRunner->fetchOne(
            'SELECT l.seq AS seq FROM media_files mf
             JOIN "runtime"."job_listed_files" l ON l.media_file_id = mf.id AND l.job_id = :job_id AND l.media_file_id > 0
             WHERE mf.file_path = :path AND l.state IN (0, 1)',
            [':job_id' => [$jobId, SQLITE3_INTEGER], ':path' => [$path, SQLITE3_TEXT]],
            'tryClaimFileForProcessing(along by id)',
            LogCategory::forClass(self::class),
        );
        if ($byId->isFailure()) {
            return $byId;
        }
        $listed = $byId->getValue();
        if (!is_array($listed)) {
            // Found on idx_job_files_job_path and idx_job_listed_files_path, as listedRow() finds it.
            $byPath = $this->sqliteStatementRunner->fetchOne(
                '/* plan-audit-allow */ SELECT l.seq AS seq, l.state AS state
                 FROM "runtime"."job_files" jf
                 JOIN "runtime"."job_listed_files" l INDEXED BY idx_job_listed_files_path ON l.job_id = jf.job_id AND l.job_file_id = jf.id AND l.media_file_id = 0
                 WHERE jf.job_id = :job_id AND jf.file_path = :path AND jf.media_file_id = 0',
                [':job_id' => [$jobId, SQLITE3_INTEGER], ':path' => [$path, SQLITE3_TEXT]],
                'tryClaimFileForProcessing(along by path)',
                LogCategory::forClass(self::class),
            );
            if ($byPath->isFailure()) {
                return $byPath;
            }
            $listed = $byPath->getValue();
            if (is_array($listed) && !in_array(RowCast::int($listed['state'] ?? 0), [JobFileState::Queued->value, JobFileState::Processing->value], true)) {
                return Result::successWithBool(false, 'The run has finished with the file.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }
        }
        if (is_array($listed)) {
            $marked = $this->sqliteStatementRunner->execute(
                'UPDATE "runtime"."job_listed_files" SET state = :state WHERE job_id = :job_id AND seq = :seq',
                [
                    ':state'  => [JobFileState::Processing->value, SQLITE3_INTEGER],
                    ':job_id' => [$jobId, SQLITE3_INTEGER],
                    ':seq'    => [RowCast::int($listed['seq'] ?? 0), SQLITE3_INTEGER],
                ],
                'tryClaimFileForProcessing(along mark)',
                LogCategory::forClass(self::class),
            );

            return $marked->isFailure() ? $marked : Result::successWithBool(true, 'The listed file is marked.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $detail = $this->sqliteStatementRunner->execute(
            'INSERT INTO "runtime"."job_files" (job_id, media_file_id, file_path, status, created_at)
             VALUES (:job_id, 0, :path, :status, :now)',
            [
                ':job_id' => [$jobId, SQLITE3_INTEGER],
                ':path'   => [$path, SQLITE3_TEXT],
                ':status' => [JobFileState::Processing->statusWord(), SQLITE3_TEXT],
                ':now'    => [DbClock::now(), SQLITE3_TEXT],
            ],
            'tryClaimFileForProcessing(along detail)',
            LogCategory::forClass(self::class),
        );
        if ($detail->isFailure()) {
            return $detail;
        }
        $listedRow = $this->sqliteStatementRunner->execute(
            'INSERT INTO "runtime"."job_listed_files" (job_id, seq, media_file_id, state, job_file_id)
             VALUES (:job_id, (SELECT COALESCE(MAX(seq), 0) + 1 FROM "runtime"."job_listed_files" WHERE job_id = :job_id), 0, :state, :job_file_id)',
            [
                ':job_id'      => [$jobId, SQLITE3_INTEGER],
                ':state'       => [JobFileState::Processing->value, SQLITE3_INTEGER],
                ':job_file_id' => [(int) $this->db->lastInsertRowID(), SQLITE3_INTEGER],
            ],
            'tryClaimFileForProcessing(along list)',
            LogCategory::forClass(self::class),
        );

        return $listedRow->isFailure() ? $listedRow : Result::successWithBool(true, 'The file is listed and marked.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Releases the files a claim moved along: a row the claim listed leaves the run's list with
     * its `job_files` row, and a row the run listed itself goes back to queued.
     *
     * @param list<string> $along
     * @return Result<int> How many rows were released.
     */
    private function releaseAlong(int $jobId, array $along): Result
    {
        // The row the claim listed and its job_files row, then a row the run listed by the
        // path, then one it listed by the file's library id.
        $steps = [
            '/* plan-audit-allow */ DELETE FROM "runtime"."job_listed_files" INDEXED BY idx_job_listed_files_path
             WHERE job_id = :job_id AND media_file_id = 0 AND job_file_id = (
                 SELECT id FROM "runtime"."job_files" WHERE job_id = :job_id AND file_path = :path AND media_file_id = 0 AND status = :listed
             )',
            'DELETE FROM "runtime"."job_files" WHERE job_id = :job_id AND file_path = :path AND media_file_id = 0 AND status = :listed',
            '/* plan-audit-allow */ UPDATE "runtime"."job_listed_files" INDEXED BY idx_job_listed_files_path SET state = :queued
             WHERE job_id = :job_id AND media_file_id = 0 AND state = :processing AND job_file_id = (
                 SELECT id FROM "runtime"."job_files" WHERE job_id = :job_id AND file_path = :path AND media_file_id = 0
             )',
            'UPDATE "runtime"."job_listed_files" SET state = :queued
             WHERE job_id = :job_id AND media_file_id > 0 AND state = :processing
               AND media_file_id IN (SELECT id FROM media_files WHERE file_path = :path)',
        ];
        $failure = null;
        $released = 0;
        $committed = $this->transactionRunner->runImmediateOn(
            RuntimeDatabase::SCHEMA_ALIAS,
            'job_files',
            function () use ($jobId, $along, $steps, &$failure, &$released): bool {
                foreach ($along as $path) {
                    foreach ($steps as $index => $sql) {
                        $params = [':job_id' => [$jobId, SQLITE3_INTEGER], ':path' => [$path, SQLITE3_TEXT]];
                        if ($index < 2) {
                            $params[':listed'] = [JobFileState::Processing->statusWord(), SQLITE3_TEXT];
                        } else {
                            $params[':queued'] = [JobFileState::Queued->value, SQLITE3_INTEGER];
                            $params[':processing'] = [JobFileState::Processing->value, SQLITE3_INTEGER];
                        }
                        $step = $this->sqliteStatementRunner->execute($sql, $params, 'releaseFileClaim(along)', LogCategory::forClass(self::class));
                        if ($step->isFailure()) {
                            $failure = $step;

                            return false;
                        }
                        if ($index !== 1) {
                            $released += $step->getValue();
                        }
                    }
                }

                return true;
            },
            'releaseFileClaim(along)',
        );
        if ($failure !== null) {
            return $failure;
        }
        if ($committed === false) {
            return Result::databaseFailure(
                $this->formatDatabaseError($this->db->lastErrorCode(), $this->db->lastErrorMsg(), 'releaseFileClaim(along)'),
            );
        }

        return Result::successWithInt($released, 'Released the files that moved along.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<int> */
    public function countRunningByTaskKey(string $taskKey): Result
    {
        return $this->sqliteStatementRunner->fetchScalarInt(
            "SELECT COUNT(1) AS cnt FROM \"jobs\" WHERE /* sql-identifier: lifecycle values come from JobLifecycle enum cases */ task_key = :task_key AND status IN (" . JobLifecycle::activeSqlList() . ")",
            [':task_key' => [$taskKey, SQLITE3_TEXT]],
            'countRunningByTaskKey',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The folders the unfinished jobs of one task key and trigger source target, each once.
     * The auto scan Check Files on Disk queues leaves out a folder a queued or running scan
     * already covers, and queues the rest.
     *
     * @return Result<list<string>>
     */
    public function unfinishedTargetPaths(string $taskKey, string $triggerSource): Result
    {
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT target_paths_json FROM "jobs" WHERE /* sql-identifier: lifecycle values come from JobLifecycle enum cases */ status IN ('
            . JobLifecycle::activeSqlList(true) . ') AND task_key = :task_key AND trigger_source = :trigger_source',
            [
                ':task_key'       => [$taskKey, SQLITE3_TEXT],
                ':trigger_source' => [$triggerSource, SQLITE3_TEXT],
            ],
            'unfinishedTargetPaths',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $paths = [];
        foreach ($rows->getValue() as $row) {
            $decoded = Json::decodeStored(RowCast::string($row['target_paths_json'] ?? ''), $jsonError);
            if ($jsonError === null && is_array($decoded)) {
                array_push($paths, ...Cast::toStringList($decoded));
            }
        }

        return Result::successWithArray(array_values(array_unique($paths)), 'Unfinished target paths read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * When the latest ended job of one task key and trigger source that targeted each folder
     * started, as a Unix time by folder. A job canceled while it waited counts from when it was
     * queued. Only a job that ended within `$withinSeconds` counts, and a failed one within
     * `$failedWithinSeconds`. The auto scan Check Files on Disk queues leaves these folders out
     * until something in them changes.
     *
     * @return Result<array<string, int>>
     */
    public function endedTargetStarts(string $taskKey, string $triggerSource, int $withinSeconds, int $failedWithinSeconds): Result
    {
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT status, target_paths_json, COALESCE(started_at, queued_at) AS started_at,'
            . " finished_at >= datetime('now', :failed_window) AS failure_stands"
            . ' FROM "jobs" WHERE trigger_source = :trigger_source AND task_key = :task_key'
            . " AND finished_at >= datetime('now', :window) ORDER BY id DESC",
            [
                ':task_key'       => [$taskKey, SQLITE3_TEXT],
                ':trigger_source' => [$triggerSource, SQLITE3_TEXT],
                ':window'         => ['-' . max(0, $withinSeconds) . ' seconds', SQLITE3_TEXT],
                ':failed_window'  => ['-' . max(0, $failedWithinSeconds) . ' seconds', SQLITE3_TEXT],
            ],
            'endedTargetStarts',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $starts = [];
        foreach ($rows->getValue() as $row) {
            $decoded = Json::decodeStored(RowCast::string($row['target_paths_json'] ?? ''), $jsonError);
            $startedAt = DbClock::parse(RowCast::string($row['started_at'] ?? ''));
            if ($jsonError !== null || !is_array($decoded) || $startedAt === null) {
                continue;
            }
            $lapsed = RowCast::string($row['status'] ?? '') === JobLifecycle::Failed->value
                && RowCast::int($row['failure_stands'] ?? 0) !== 1;
            foreach (Cast::toStringList($decoded) as $folder) {
                // The newest job comes first, so one that lapsed frees the folder from older ones too.
                $starts[$folder] ??= $lapsed ? 0 : $startedAt;
            }
        }

        return Result::successWithArray(array_filter($starts), 'Ended target starts read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The ids of the jobs still queued for one task key, oldest first. Switching a script task
     * off cancels them, because no worker claims a job whose task left the registry.
     *
     * @return Result<list<int>>
     */
    public function queuedJobIds(string $taskKey): Result
    {
        $rows = $this->sqliteStatementRunner->fetchAll(
            "SELECT id FROM \"jobs\" WHERE task_key = :task_key AND status = 'queued' ORDER BY id",
            [':task_key' => [$taskKey, SQLITE3_TEXT]],
            'queuedJobIds',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $rows->getValue()), 'Queued jobs read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Counts the active workers across every task type, including workers that are canceling. It enforces
     * the global tasks.max_parallel_workers cap, which leaves out the runs of `$besideKeys`,
     * the tasks that run beside every other task and take no place under the cap.
     *
     * @param list<string> $besideKeys
     * @return Result<int>
     */
    public function countTotalRunningWorkers(array $besideKeys = []): Result
    {
        $beside = SqlFragment::inList('task_key', array_values($besideKeys), new SqlPlaceholderAllocator('b'));

        return $this->sqliteStatementRunner->fetchScalarInt(
            "SELECT COUNT(1) AS cnt FROM \"jobs\" WHERE /* sql-identifier: lifecycle values come from JobLifecycle enum cases */ status IN (" . JobLifecycle::activeSqlList() . ")"
                . ($besideKeys === [] ? '' : ' AND NOT (' . $beside->sql . ')'),
            $besideKeys === [] ? [] : $beside->bindings,
            'countTotalRunningWorkers',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Running worker counts grouped by task key, in ONE query.
     *
     * It lets {@see \App\Tasks\Execution\QueuedJobGate::claimNextEligible()} enforce each
     * task's parallel limit without an N+1, because one grouped scan replaces a
     * `countRunningByTaskKey` call per queued job. The map may be a few milliseconds stale
     * against the atomic claim, which stays the authority, as the comment at the claim site
     * says.
     *
     * @return Result<array<string, int>>  one running count per task_key
     */
    public function summarizeRunningByTaskKey(): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            "SELECT task_key, COUNT(1) AS cnt FROM \"jobs\" WHERE /* sql-identifier: lifecycle values come from JobLifecycle enum cases */ status IN (" . JobLifecycle::activeSqlList() . ") GROUP BY task_key",
            [],
            'summarizeRunningByTaskKey',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        /** @var array<string, int> $map */
        $map = [];
        foreach ($fetchResult->getValue() as $row) {
            $taskKey = RowCast::string($row['task_key'] ?? '');
            if ($taskKey !== '') {
                $map[$taskKey] = RowCast::int($row['cnt'] ?? 0);
            }
        }

        return Result::successWithArray($map, 'Running counts grouped by task key.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether a queued or running job targets the path.
     *
     * The paths compare by {@see PathHolds::waitKey()} on every host, because a caller that waits on the
     * answer only starts later, and a share can open one file under two spellings. A caller that
     * gives the file up on the answer passes `$onDisk`, which asks {@see SameFileOnDisk}.
     *
     * @param string[]|null $taskKeys
     * @param int[]|null $excludeJobIds
     *
     * @return Result<bool>
     */
    public function hasActiveJobForPath(string $path, ?array $taskKeys = null, ?array $excludeJobIds = null, bool $runningOnly = false, bool $exactPathMatch = false, bool $onDisk = false): Result
    {
        $statuses = '(' . JobLifecycle::activeSqlList(includeQueued: !$runningOnly) . ')';
        $sql = 'SELECT ' . TaskJobRepository::JOB_COLUMNS . " FROM jobs WHERE status IN $statuses";
        $params = [];
        if (is_array($taskKeys)) {
            $normalizedIds = array_values(array_filter(array_map(static fn($id): string => trim((string) $id), $taskKeys), static fn(string $id): bool => $id !== ''));
            if ($normalizedIds === []) {
                return Result::successWithBool(false, 'Active path check completed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }
            $placeholders = [];
            foreach ($normalizedIds as $index => $id) {
                $key = ':task_key_' . $index;
                $placeholders[] = $key;
                $params[$key] = [$id, SQLITE3_TEXT];
            }
            $sql .= ' AND task_key IN (' . implode(', ', $placeholders) . ')';
        }

        if (is_array($excludeJobIds)) {
            $normalizedExcludeIds = array_values(array_filter(array_map(static fn($id): int => (int) $id, $excludeJobIds), static fn(int $id): bool => $id > 0));
            if ($normalizedExcludeIds !== []) {
                $in = SqlFragment::placeholders($normalizedExcludeIds, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
                $params += $in->bindings;
                $sql .= ' AND id NOT IN (' . $in->sql . ')';
            }
        }
        // A check for the same file reads only the jobs that may name it, so a queue of thousands
        // keeps no job out of the window. A check for a folder and what is inside it reads them all.
        if ($exactPathMatch && !PathNormalizer::isBlank($path)) {
            [$naming, $namingParams] = $onDisk
                ? $this->namingCondition($this->sameFile->key($path), ':naming_key')
                : $this->namingCondition(PathHolds::waitKey($path), ':naming_key', waitKey: true);
            $sql .= ' AND ' . $naming;
            $params += $namingParams;
        }
        $sql .= ' ORDER BY id DESC LIMIT 500';

        /* sql-identifier: the WHERE is a literal predicate list built above, with every value bound */
        $fetchResult = $this->sqliteStatementRunner->fetchAll($sql, $params, 'hasActiveJobForPath', LogCategory::forClass(self::class));

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $wanted = PathHolds::waitKey($path);
        foreach ($fetchResult->getValue() as $row) {
            $decoded = $this->readJob($row, __METHOD__);
            if ($decoded->isFailure()) {
                return $decoded;
            }
            $job = $decoded->getValue();
            foreach ($job->targetPaths as $candidatePath) {
                $held = PathHolds::waitKey($candidatePath);
                if ($wanted === '' || $held === '') {
                    continue;
                }
                // Exact-path mode asks about the one file, as a launch does of the queued
                // jobs that may already cover it. Overlap mode, the default, also treats a
                // folder and a file under it as a conflict.
                $conflicts = match (true) {
                    $onDisk && $exactPathMatch => $this->sameFile->isOne($path, $candidatePath),
                    $onDisk                    => $this->sameFile->holds($candidatePath, $path) || $this->sameFile->holds($path, $candidatePath),
                    $exactPathMatch            => $wanted === $held,
                    default                    => $wanted === $held || str_starts_with($wanted, $held . '/') || str_starts_with($held, $wanted . '/'),
                };
                if ($conflicts) {
                    return Result::successWithBool(true, 'Active path check completed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
                }
            }
        }

        return Result::successWithBool(false, 'Active path check completed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The paths the running jobs of `$taskKeys` hold, read once for every question asked of them.
     *
     * @param string[] $taskKeys The tasks that change files.
     * @param string|null $startedBy Takes only the runs that started at this time or before it, as
     *        {@see DbClock} writes it, or every run at work when null.
     * @return Result<PathHolds>
     */
    public function runningPathHolds(array $taskKeys, WholeLibraryFolders $libraries, ?string $startedBy = null): Result
    {
        $keys = Json::encodeValue(array_values($taskKeys));
        if ($keys === null) {
            return Result::invalidJsonFailure('The task keys could not be written as JSON: ' . json_last_error_msg())->withCategory(LogCategory::forClass(self::class));
        }
        /* sql-identifier: lifecycle values come from JobLifecycle enum cases */
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT /* bulk-read-allow: the runs at work now, which the worker cap bounds */ id, task_key, target_paths_json, options_json
               FROM jobs WHERE status IN (' . JobLifecycle::activeSqlList() . ') AND task_key IN (SELECT value FROM json_each(:task_keys)) AND (:started_by IS NULL OR started_at <= :started_by) ORDER BY id',
            [':task_keys' => [$keys, SQLITE3_TEXT], ':started_by' => [$startedBy, $startedBy === null ? SQLITE3_NULL : SQLITE3_TEXT]],
            'runningPathHolds',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $holds = new PathHolds();
        foreach ($rows->getValue() as $row) {
            $options = Json::decodeObjectOrEmpty(RowCast::string($row['options_json'] ?? ''));
            $paths = array_filter(Json::decodeArrayOrEmpty(RowCast::string($row['target_paths_json'] ?? '')), is_string(...));
            $holds->hold(RowCast::int($row['id'] ?? 0), $paths, RunReach::of($this->taskRegistry->get(RowCast::string($row['task_key'] ?? '')), $options, $libraries));
        }

        /** @var Result<PathHolds> $result */
        $result = Result::successWithObject($holds, 'Held paths read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));

        return $result;
    }

    /**
     * The id of an existing queued job, meaning one not yet started, for one of $taskKeys
     * that names the file at $path and whose plan equals $plan, or 0 when none exists. A job
     * on the folder around the file does not name it, because that run may leave the file out.
     * It collapses webhook storms, because a repeated hook for a file already waiting in
     * the queue returns the pending job rather than stacking duplicate runs of the same work.
     *
     * The plan and the options take part because they are the work. An edit-tracks storm
     * compiles the same plan each time and finds its job, and a launch with a different
     * preset, or a plain launch next to a planned job, is different work and queues its own.
     * So is a launch whose options differ, such as one trigger's dry run beside another's real
     * run of the same file, which would otherwise be answered by a run that changes nothing.
     *
     * `$mayJoin` refuses a queued job the launch may not join, as
     * {@see findQueuedDuplicateJob()} says.
     *
     * @param string[]                       $taskKeys
     * @param array<string, mixed>           $plan
     * @param array<string, mixed>           $options the options the launch would store on its job
     * @param (\Closure(TaskJob): bool)|null $mayJoin
     * @return Result<int>
     */
    public function findQueuedJobForPath(string $path, array $taskKeys, array $plan, array $options, ?\Closure $mayJoin = null): Result
    {
        $normalizedIds = array_values(array_filter(array_map(static fn($id): string => trim((string) $id), $taskKeys), static fn(string $id): bool => $id !== ''));
        if ($normalizedIds === []) {
            return Result::successWithInt(0, 'Queued duplicate check completed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        if (PathNormalizer::isBlank($path)) {
            return Result::successWithInt(0, 'Queued duplicate check completed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $params = [':status' => ['queued', SQLITE3_TEXT]];
        $in = SqlFragment::placeholders($normalizedIds, new SqlPlaceholderAllocator(), SQLITE3_TEXT);
        $params += $in->bindings;
        [$naming, $namingParams] = $this->namingCondition($this->sameFile->key($path), ':naming_key');
        $params += $namingParams;
        $sql = 'SELECT ' . TaskJobRepository::JOB_COLUMNS . ' FROM jobs WHERE status = :status AND task_key IN (' . $in->sql . ') AND ' . $naming . ' ORDER BY id ASC LIMIT 500';

        /* sql-identifier: a run of named placeholders, one per bound task key, and the naming condition's literal SQL */
        $fetchResult = $this->sqliteStatementRunner->fetchAll($sql, $params, 'findQueuedJobForPath', LogCategory::forClass(self::class));
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $wantedPlan = $this->optionsSignature($plan);
        $wantedOptions = $this->optionsSignature($options);
        foreach ($fetchResult->getValue() as $row) {
            $decoded = $this->readJob($row, __METHOD__);
            if ($decoded->isFailure()) {
                return $decoded;
            }
            $job = $decoded->getValue();
            if ($this->optionsSignature($job->plan) !== $wantedPlan || $this->optionsSignature($job->options) !== $wantedOptions) {
                continue;
            }
            if ($mayJoin !== null && !$mayJoin($job)) {
                continue;
            }
            foreach ($job->targetPaths as $candidatePath) {
                if ($this->sameFile->isOne($path, $candidatePath)) {
                    return Result::successWithInt($job->id, 'Queued duplicate found.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
                }
            }
        }

        return Result::successWithInt(0, 'Queued duplicate check completed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The id of an existing queued job that is an exact duplicate of a launch about to be
     * created, meaning the same task key, the same target-path set and the same per-run
     * options with neither carrying a plan, or 0 when none exists.
     *
     * The sibling {@see findQueuedJobForPath()} refuses a multi-path launch, because it
     * matches one path and collapsing a batch into a queued job covering only some
     * of its paths would drop the rest. Exact matching on the whole set has no such
     * ambiguity, which is what makes it safe for the case that needs it. A library scan
     * carries every library path, so pressing "Scan Libraries" three times while one runs
     * would otherwise stack three identical scans behind it. Identity is the full launch
     * rather than the task alone: a different preset is a different task and queues
     * normally, which is what lets several scan actions line up.
     *
     * The options take part in the comparison, because two launches of the same task over
     * the same paths are the same work only when they were configured the same way. A
     * scan's gates ride there, as TaskHandler::launch() shows, so "Scan" and "Re-read
     * MediaInfo", which share the Library Scan key, never collapse into each
     * other.
     *
     * `$mayJoin`, when given, answers whether a queued job does all this launch asks for. A
     * job it refuses is not a duplicate. {@see \App\Tasks\Execution\TaskHandler::launch()}
     * holds the reasons.
     *
     * @param list<string>                   $targetPaths
     * @param array<string, mixed>           $options
     * @param (\Closure(TaskJob): bool)|null $mayJoin
     * @return Result<int>
     */
    public function findQueuedDuplicateJob(string $taskKey, array $targetPaths, array $options, ?\Closure $mayJoin = null): Result
    {
        $normalizedTaskKey = trim($taskKey);
        if ($normalizedTaskKey === '') {
            return Result::successWithInt(0, 'Queued duplicate check completed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $params = [
            ':status'  => ['queued', SQLITE3_TEXT],
            ':task_key' => [$normalizedTaskKey, SQLITE3_TEXT],
        ];
        // A job that names the same files names the first of them, so the rows are narrowed by it.
        $firstPath = array_values(array_filter($targetPaths, static fn(string $path): bool => !PathNormalizer::isBlank($path)))[0] ?? null;
        $naming = '';
        if ($firstPath !== null) {
            [$condition, $namingParams] = $this->namingCondition($this->sameFile->key($firstPath), ':naming_key');
            $naming = ' AND ' . $condition;
            $params += $namingParams;
        }
        $sql = 'SELECT ' . TaskJobRepository::JOB_COLUMNS . ' FROM jobs'
            . ' WHERE status = :status AND task_key = :task_key' . $naming . ' ORDER BY id ASC LIMIT 500';

        /* sql-identifier: the naming condition is literal SQL with its key bound */
        $fetchResult = $this->sqliteStatementRunner->fetchAll($sql, $params, 'findQueuedDuplicateJob', LogCategory::forClass(self::class));
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $wantedOptions = $this->optionsSignature($options);

        foreach ($fetchResult->getValue() as $row) {
            $decoded = $this->readJob($row, __METHOD__);
            if ($decoded->isFailure()) {
                return $decoded;
            }
            $job = $decoded->getValue();
            if ($job->plan !== []) {
                // A plan is a per-file instruction set; two launches carrying plans are
                // only interchangeable if the plans match, and that is not this check's
                // job. Scans never carry one, so nothing that needs collapsing is lost.
                continue;
            }
            if ($this->optionsSignature($job->options) !== $wantedOptions) {
                continue;
            }
            if ($mayJoin !== null && !$mayJoin($job)) {
                continue;
            }
            // Last, because two spellings of one file are asked about on the disk.
            if (!$this->namesSameFiles($targetPaths, $job->targetPaths)) {
                continue;
            }

            return Result::successWithInt($job->id, 'Queued duplicate found.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt(0, 'Queued duplicate check completed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Adds the watcher's folders to a plain scan waiting in the queue, and returns that job, or
     * 0 when none waits and the caller launches. It is {@see joinQueuedScan()} for a plain scan
     * the app starts by itself, so a scan Sonarr queued takes the folders in as a watch scan does.
     *
     * `$watchedFiles` are the files the watcher's events named, which the job adds to its own.
     * `$feedItemIds` are the ids each media server's change gave the folders, which the job adds
     * to its own {@see TaskJob::FEED_ITEM_IDS_OPTION}.
     *
     * @param list<string> $paths
     * @param list<string> $watchedFiles
     * @param array<string, array<string, list<string>>> $feedItemIds by connection key and then by title folder
     * @return Result<int>
     */
    public function absorbPathsIntoQueuedWatchScan(array $paths, string $source = self::WATCH_TRIGGER, array $watchedFiles = [], array $feedItemIds = []): Result
    {
        $options = ['scan_gates' => 'scan'];
        if ($watchedFiles !== []) {
            $options[TaskJob::WATCHED_FILES_OPTION] = array_values($watchedFiles);
        }
        if ($feedItemIds !== []) {
            $options[TaskJob::FEED_ITEM_IDS_OPTION] = TaskJob::feedItemIdsOption($feedItemIds);
        }
        $joined = $this->joinQueuedScan(new QueuedScanJoin(
            taskKey: $this->taskRegistry->scanKeyFor('scan'),
            paths: $paths,
            options: $options,
            presetIds: [],
            source: $source,
            byPerson: false,
        ));
        if ($joined->isFailure()) {
            return $joined;
        }

        return Result::successWithInt($joined->getValue()->jobId, $joined->getMessage(), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Adds a scan launch's paths to the oldest scan of the same kind waiting in the queue, so a
     * burst of launches leaves one waiting scan. A `jobId` of 0 means none took them.
     *
     * A job whose scope holds every path takes the launch in unchanged, and a scan of every
     * library holds every path inside a library. A job that names its folders takes the new ones, where an
     * ancestor covers its descendants, unless a schedule, a retry, or a Run for Real queued it.
     * See docs/TASK_ENGINE.md "One waiting scan of each kind".
     *
     * @return Result<JoinedScan>
     */
    public function joinQueuedScan(QueuedScanJoin $join): Result
    {
        $incoming = [];
        foreach ($join->paths as $path) {
            $normalized = PathNormalizer::normalize($path);
            if ($normalized !== '') {
                $incoming[] = $normalized;
            }
        }
        $incoming = array_values(array_unique($incoming));
        if ($incoming === [] || trim($join->taskKey) === '') {
            return Result::successWithObject(new JoinedScan(), 'Scan join skipped (no paths).', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->withSpellings(
            function (SpellingAnswers $sameFile) use ($join, $incoming): Result {
                $queued = $this->queuedScansToJoin($join, 'joinQueuedScan(read)');
                foreach ($queued->isSuccess() ? $queued->getValue() : [] as [$job]) {
                    $this->mergeWatchScanPaths($job->targetPaths, $incoming, $sameFile);
                }

                return $queued;
            },
            fn(SpellingAnswers $sameFile): Result => $this->joinInto($join, $incoming, $sameFile),
            Result::successWithObject(new JoinedScan(), 'Scan join skipped (paths kept changing).', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class)),
        );
    }

    /**
     * One attempt of {@see joinQueuedScan()}, with what the disk answered about the folders'
     * spellings.
     *
     * @param list<string> $incoming
     * @return Result<JoinedScan>
     */
    private function joinInto(QueuedScanJoin $join, array $incoming, SpellingAnswers $sameFile): Result
    {
        $joined = new JoinedScan();
        $rollbackOutcome = null;

        $committed = $this->transactionRunner->runImmediate(
            function () use ($join, $incoming, $sameFile, &$joined, &$rollbackOutcome): bool {
                $queued = $this->queuedScansToJoin($join, 'joinQueuedScan(select)');
                if ($queued->isFailure()) {
                    $rollbackOutcome = $queued;

                    return false;
                }

                foreach ($queued->getValue() as [$job, $growable]) {
                    $coversEverything = self::coversEverything($job);
                    // A scan of every library walks the libraries alone, so a work folder waits apart.
                    if ($coversEverything && $join->outsideLibraries) {
                        continue;
                    }
                    $merged = $coversEverything
                        ? $job->targetPaths
                        : $this->mergeWatchScanPaths($job->targetPaths, $incoming, $sameFile);
                    if ($sameFile->missed()) {
                        $rollbackOutcome = Result::successWithObject(new JoinedScan(), 'A folder was queued under another spelling.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));

                        return false;
                    }
                    $grew = !$this->samePathSet($merged, $job->targetPaths);
                    if ($grew && !$growable) {
                        continue;
                    }

                    $update = $this->joinUpdate($job->id, $grew ? $merged : null, $join, TaskJob::watchedFilesOf($join->options), self::joinedFeedItemIds($job, $join));
                    if ($update->isFailure()) {
                        $rollbackOutcome = $update;

                        return false;
                    }
                    if ($update->getValue() !== 1) {
                        continue;
                    }
                    $recorded = $this->recordScanJoin($job->id, $join->source);
                    if ($recorded->isFailure()) {
                        $rollbackOutcome = $recorded;

                        return false;
                    }
                    // The same comparison as the join's write of `not_before`.
                    $joined = new JoinedScan($job->id, $grew, $join->notBefore !== '' && strcmp($job->notBefore ?? '', $join->notBefore) < 0);

                    return true;
                }

                return true;
            },
            'joinQueuedScan',
        );

        if ($rollbackOutcome !== null) {
            return $rollbackOutcome;
        }
        if ($committed === false) {
            return Result::databaseFailure(
                $this->formatDatabaseError($this->db->lastErrorCode(), $this->db->lastErrorMsg(), 'joinQueuedScan(transaction)'),
            );
        }

        return Result::successWithObject(
            $joined,
            $joined->jobId > 0
                ? 'Scan paths joined queued job #' . $joined->jobId . '.'
                : 'No queued scan of the same kind to join.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Writes a join to its job. A repeat still moves `updated_at`, because it says the folder
     * changed again, and a running scan takes a folder out of a job only when the job is unchanged
     * since it read it. The job vouches for its files only while every launch in it did, and a
     * delayed launch moves its start out.
     *
     * The files the launch's watcher events named are added to the job's own in SQLite, after
     * them and each once, so the list the job holds is never decoded here. A queued scan that
     * waits behind a long scan can hold the files of every folder change for hours, and this runs
     * in the background runner, whose memory must not grow with that list.
     *
     * The ids the launch's changes gave its folders replace the job's own with both together,
     * which the caller reads in the same transaction.
     *
     * @param list<string>|null $paths the job's new paths, or null to keep them
     * @param list<string> $watchedFiles the files the launch names, which the job adds to its own
     * @param list<array{string, string, list<string>}> $feedItemIds the job's ids with the launch's, or none to keep the job's
     * @return Result<int> the rows changed, 0 when the job has left the queue
     */
    private function joinUpdate(int $jobId, ?array $paths, QueuedScanJoin $join, array $watchedFiles = [], array $feedItemIds = []): Result
    {
        // Every change of the options is one json_set over the stored options, and options that
        // are not valid JSON are left as they are.
        $options = 'options_json';
        $sets = ['updated_at = CURRENT_TIMESTAMP'];
        $params = [
            ':id'     => [$jobId, SQLITE3_INTEGER],
            ':status' => ['queued', SQLITE3_TEXT],
        ];
        if ($paths !== null) {
            $pathsJson = Json::encodeStored($paths);
            if ($pathsJson === null) {
                return Result::invalidJsonFailure('Could not encode jobs.target_paths_json as JSON: ' . json_last_error_msg());
            }
            $sets[] = 'target_paths_json = :paths';
            $params[':paths'] = [$pathsJson, SQLITE3_TEXT];
        }
        if ($feedItemIds !== []) {
            $idsJson = Json::encodeStored($feedItemIds);
            if ($idsJson === null) {
                return Result::invalidJsonFailure('Could not encode the IDs the media servers gave the folders as JSON: ' . json_last_error_msg());
            }
            $options = 'json_set(' . $options . ", '$." . TaskJob::FEED_ITEM_IDS_OPTION . "', json(:feed_item_ids))";
            $params[':feed_item_ids'] = [$idsJson, SQLITE3_TEXT];
        }
        if ($watchedFiles !== []) {
            $filesJson = Json::encodeStored($watchedFiles);
            if ($filesJson === null) {
                return Result::invalidJsonFailure('Could not encode the watched files as JSON: ' . json_last_error_msg());
            }
            // The held files keep their places, and a new file goes after them unless the job
            // holds it already. The list is wrapped in json() because SQLite 3.54 drops the JSON
            // mark of a value that leaves a subquery, and json_set would then store the whole list
            // as one string.
            $path = "'$." . TaskJob::WATCHED_FILES_OPTION . "'";
            $options = 'json_set(' . $options . ', ' . $path . ', json((SELECT json_group_array(file) FROM ('
                . 'SELECT file, MIN(place) AS place FROM ('
                . 'SELECT held.value AS file, held.key AS place FROM json_each(jobs.options_json, ' . $path . ") AS held WHERE held.type = 'text'"
                . ' UNION ALL SELECT added.value, 1000000000 + added.key FROM json_each(:watched_files) AS added'
                . ') GROUP BY file ORDER BY place'
                . '))))';
            $params[':watched_files'] = [$filesJson, SQLITE3_TEXT];
        }
        if ($options !== 'options_json') {
            $sets[] = 'options_json = CASE WHEN json_valid(options_json) THEN ' . $options . ' ELSE options_json END';
        }
        if (!$join->handsOver) {
            $sets[] = 'writer_handover = 0';
        }
        if ($join->notBefore !== '') {
            $sets[] = "not_before = CASE WHEN COALESCE(not_before, '') < :not_before THEN :not_before ELSE not_before END";
            $params[':not_before'] = [$join->notBefore, SQLITE3_TEXT];
        }

        /* sql-identifier: each SET clause is a literal from the list above, with every value bound */
        return $this->sqliteStatementRunner->execute(
            'UPDATE jobs SET ' . implode(', ', $sets) . ' WHERE id = :id AND status = :status',
            $params,
            'joinQueuedScan(update)',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Each queued scan the launch may join, oldest first, with whether it may take new folders.
     * A job of another kind of start, presets, or options is left out, and so is one the caller's
     * `mayJoin` refuses, one whose scope is a list of libraries, and one that carries a plan.
     *
     * @return Result<list<array{TaskJob, bool}>>
     */
    private function queuedScansToJoin(QueuedScanJoin $join, string $operation): Result
    {
        $params = [
            ':status'   => ['queued', SQLITE3_TEXT],
            ':task_key' => [$join->taskKey, SQLITE3_TEXT],
        ];
        $sourceClause = '';
        if ($join->onlySource !== null) {
            $sourceClause = ' AND trigger_source = :only_source';
            $params[':only_source'] = [$join->onlySource, SQLITE3_TEXT];
        }
        /* sql-identifier: the trigger source clause is a literal, with its value bound */
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT ' . TaskJobRepository::JOB_COLUMNS . ', schedule_id AS join_schedule_id FROM jobs'
            . ' WHERE status = :status AND task_key = :task_key' . $sourceClause . ' ORDER BY id ASC LIMIT 500',
            $params,
            $operation,
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $wantedKind = $this->kindSignature($join->taskKey, $join->options);
        $candidates = [];
        foreach ($rows->getValue() as $row) {
            $decoded = $this->readJob($row, __METHOD__);
            if ($decoded->isFailure()) {
                continue;
            }
            $job = $decoded->getValue();
            if ($job->plan !== []
                || TaskRunEventRecorder::isStartedByPerson($job->origin) !== $join->byPerson
                || $this->kindSignature($job->taskKey, $job->options) !== $wantedKind
                || ($job->targetPaths === [] && !self::coversEverything($job))
                || ($join->mayJoin !== null && !($join->mayJoin)($job))) {
                continue;
            }
            $growable = $job->targetPaths !== []
                && RowCast::nullableInt($row['join_schedule_id'] ?? null) === null
                && $job->retryOfJobId === null
                && $job->realRunOfJobId === null;
            $candidates[$job->id] = [$job, $growable];
        }
        if ($candidates === []) {
            return Result::successWithArray([], 'No queued scan to join.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $presets = $this->presetIdsOf(array_keys($candidates));
        if ($presets->isFailure()) {
            return $presets;
        }
        $kept = [];
        foreach ($candidates as $jobId => $candidate) {
            if (($presets->getValue()[$jobId] ?? []) === $join->presetIds) {
                $kept[] = $candidate;
            }
        }

        return Result::successWithArray($kept, 'Read the queued scans to join.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The presets each job was launched with, in order, by job id. A preset deleted since keeps
     * its place as 0, so the job matches no launch.
     *
     * @param list<int> $jobIds
     * @return Result<array<int, list<int>>>
     */
    private function presetIdsOf(array $jobIds): Result
    {
        if ($jobIds === []) {
            return Result::successWithArray([], 'No queued scan to read presets of.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $in = SqlFragment::placeholders($jobIds, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
        /* sql-identifier: a run of named placeholders, one per bound job id */
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT job_id, source_preset_id FROM job_preset_snapshots WHERE job_id IN (' . $in->sql . ') ORDER BY job_id, position',
            $in->bindings,
            'joinQueuedScan(presets)',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $presets = [];
        foreach ($rows->getValue() as $row) {
            $presets[RowCast::int($row['job_id'] ?? 0)][] = RowCast::nullableInt($row['source_preset_id'] ?? null) ?? 0;
        }

        return Result::successWithArray($presets, 'Read the presets of the queued scans.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * What a scan does, apart from where. The scope keys leave it, because the paths say where,
     * the names of the libraries a schedule left out leave it, because they say where it does not
     * read, and a job that names no kind records its task's own.
     *
     * @param array<string, mixed> $options
     */
    private function kindSignature(string $taskKey, array $options): string
    {
        unset($options['run_all'], $options['library_ids'], $options[TaskJob::WATCHED_FILES_OPTION], $options[TaskJob::LEFT_OUT_LIBRARIES_OPTION], $options[TaskJob::FEED_ITEM_IDS_OPTION]);
        $gates = trim(Cast::toString($options['scan_gates'] ?? ''));
        $options['scan_gates'] = $gates !== '' ? $gates : ($this->taskRegistry->get($taskKey)?->getScanPreset() ?? '');

        return $this->optionsSignature($options);
    }

    /**
     * The ids a join writes to `$job`: the job's own with the launch's, as the triples of
     * {@see TaskJob::FEED_ITEM_IDS_OPTION}, or none when the launch carries none, so the job keeps
     * what it holds.
     *
     * @return list<array{string, string, list<string>}>
     */
    private static function joinedFeedItemIds(TaskJob $job, QueuedScanJoin $join): array
    {
        $added = TaskJob::feedItemIdsOf($join->options);
        if ($added === []) {
            return [];
        }
        $ids = TaskJob::feedItemIdsOf($job->options);
        foreach ($added as $connection => $byTitle) {
            foreach ($byTitle as $titlePath => $titleIds) {
                $ids[$connection][$titlePath] = array_values(array_unique([...($ids[$connection][$titlePath] ?? []), ...$titleIds]));
            }
        }

        return TaskJob::feedItemIdsOption($ids);
    }

    /** Whether a queued scan names no folder and covers every library, as a scan with neither folders nor libraries does. */
    private static function coversEverything(TaskJob $job): bool
    {
        return $job->targetPaths === []
            && (Cast::toBool($job->options['run_all'] ?? false) || TaskDefinition::libraryIds($job->options['library_ids'] ?? null) === []);
    }

    /**
     * Counts a launch that joined queued scan `$jobId`, by its trigger source, for the task list
     * to name every source of the scan. It forgets the joins of jobs that have finished.
     *
     * @return Result<int>
     */
    private function recordScanJoin(int $jobId, string $source): Result
    {
        $forget = $this->sqliteStatementRunner->execute(
            'DELETE FROM "runtime"."scan_joins" WHERE job_id NOT IN (SELECT id FROM jobs WHERE finished_at IS NULL)',
            [],
            'joinQueuedScan(forget)',
            LogCategory::forClass(self::class),
        );
        if ($forget->isFailure()) {
            return $forget;
        }

        return $this->sqliteStatementRunner->execute(
            'INSERT INTO "runtime"."scan_joins" (job_id, source, launches) VALUES (:job_id, :source, 1)'
            . ' ON CONFLICT (job_id, source) DO UPDATE SET launches = launches + 1',
            [
                ':job_id' => [$jobId, SQLITE3_INTEGER],
                ':source' => [trim($source) !== '' ? trim($source) : 'manual', SQLITE3_TEXT],
            ],
            'joinQueuedScan(record)',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The launches that joined each queued scan, by trigger source, keyed by job id.
     *
     * @param list<int> $jobIds
     * @return Result<array<int, array<string, int>>>
     */
    public function scanJoins(array $jobIds): Result
    {
        $jobIds = array_values(array_filter($jobIds, static fn(int $id): bool => $id > 0));
        if ($jobIds === []) {
            return Result::successWithArray([], 'No scan joins asked for.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $in = SqlFragment::placeholders($jobIds, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
        /* sql-identifier: a run of named placeholders, one per bound job id */
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT job_id, source, launches FROM "runtime"."scan_joins" WHERE job_id IN (' . $in->sql . ') ORDER BY job_id, launches DESC, source',
            $in->bindings,
            'scanJoins',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $joins = [];
        foreach ($rows->getValue() as $row) {
            $joins[RowCast::int($row['job_id'] ?? 0)][RowCast::string($row['source'] ?? '')] = RowCast::int($row['launches'] ?? 0);
        }

        return Result::successWithArray($joins, 'Read the scan joins.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The paths that the queued scans a running scan takes in hold inside `$roots`, for the
     * library scan that is running to walk, the files their watcher's events named there, and
     * the database's time of the read. It changes no job. {@see isTakenInByARunningScan()} says which scans those are.
     *
     * A scan of every library holds no paths and is not read. An empty `$roots` reads every path,
     * for a scan of every library.
     *
     * @param list<string> $roots
     * @return Result<array{paths: list<string>, files: list<string>, readAt: string}>
     */
    public function findQueuedWatchScanPaths(array $roots): Result
    {
        $clock = $this->sqliteStatementRunner->fetchOne('SELECT CURRENT_TIMESTAMP AS now', [], 'findQueuedWatchScanPaths(clock)', LogCategory::forClass(self::class));
        if ($clock->isFailure()) {
            return $clock;
        }
        $clockRow = $clock->getValue();
        $readAt = is_array($clockRow) ? RowCast::string($clockRow['now'] ?? null) : '';
        $jobs = $this->queuedWatchScans('findQueuedWatchScanPaths(select)');
        if ($jobs->isFailure()) {
            return $jobs;
        }

        $sameFile = new SpellingAnswers($this->sameFile->key(...), $this->sameFile->isOne(...));
        $paths = [];
        $files = [];
        foreach ($jobs->getValue() as $job) {
            foreach ($job->targetPaths as $path) {
                if (self::insideAnyRoot($path, $roots, $sameFile)) {
                    $paths[] = $path;
                }
            }
        }
        $watched = $this->watchedFilesOfJobs(array_map(static fn(TaskJob $job): int => $job->id, $jobs->getValue()));
        if ($watched->isFailure()) {
            return $watched;
        }
        foreach ($watched->getValue() as $file) {
            if (self::insideAnyRoot($file, $roots, $sameFile)) {
                $files[$file] = true;
            }
        }

        return Result::successWithArray(
            ['paths' => $this->mergeWatchScanPaths([], $paths, $sameFile), 'files' => array_map(strval(...), array_keys($files)), 'readAt' => $readAt],
            'Read ' . count($paths) . ' queued watch-scan path(s).',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Takes the paths inside `$walked` out of each queued scan the running library scan takes in,
     * once it has walked them.
     *
     * A job left with none ends completed, its line naming `$byJobId`, and one with a path
     * outside keeps that path. A job whose `updated_at` is not earlier than `$readAt` changed
     * after {@see findQueuedWatchScanPaths()} read it, maybe after the walk passed its folder,
     * so it keeps every path and runs. The clock counts whole seconds, so a change in the
     * second of the read counts as one.
     *
     * @param list<string> $walked
     * @return Result<array{paths: list<string>, ended: list<int>, changed: list<int>, taskKey: string}>
     */
    public function takeQueuedWatchScanPaths(array $walked, string $readAt, int $byJobId): Result
    {
        $taskKey = $this->taskRegistry->scanKeyFor('scan');
        $none = ['paths' => [], 'ended' => [], 'changed' => [], 'taskKey' => $taskKey];
        if ($walked === []) {
            return Result::successWithArray($none, 'No walked folder to take.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->withSpellings(
            function (SpellingAnswers $sameFile) use ($walked): Result {
                $queued = $this->queuedWatchScans('takeQueuedWatchScanPaths(read)');
                foreach ($queued->isSuccess() ? $queued->getValue() : [] as $job) {
                    foreach ($job->targetPaths as $path) {
                        self::insideAnyRoot($path, $walked, $sameFile);
                    }
                }

                return $queued;
            },
            fn(SpellingAnswers $sameFile): Result => $this->takeWalked($walked, $readAt, $byJobId, $taskKey, $sameFile),
            Result::successWithArray($none, 'The queued folders kept changing.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class)),
        );
    }

    /**
     * One attempt of {@see takeQueuedWatchScanPaths()}, with what the disk answered about the
     * folders' spellings.
     *
     * @param list<string> $walked
     * @return Result<array{paths: list<string>, ended: list<int>, changed: list<int>, taskKey: string}>
     */
    private function takeWalked(array $walked, string $readAt, int $byJobId, string $taskKey, SpellingAnswers $sameFile): Result
    {
        $taken = [];
        $ended = [];
        $changed = [];
        $rollbackOutcome = null;
        $line = $byJobId > 0
            ? 'Scanned by the library scan that was already running, #' . $byJobId . '.'
            : 'Scanned by the library scan that was already running.';

        $committed = $this->transactionRunner->runImmediate(
            function () use ($walked, $readAt, $line, $sameFile, &$taken, &$ended, &$changed, &$rollbackOutcome): bool {
                $jobs = $this->queuedWatchScans('takeQueuedWatchScanPaths(select)');
                if ($jobs->isFailure()) {
                    $rollbackOutcome = $jobs;

                    return false;
                }

                foreach ($jobs->getValue() as $job) {
                    $inside = [];
                    $outside = [];
                    foreach ($job->targetPaths as $path) {
                        if (self::insideAnyRoot($path, $walked, $sameFile)) {
                            $inside[] = $path;
                        } else {
                            $outside[] = $path;
                        }
                    }
                    if ($sameFile->missed()) {
                        $rollbackOutcome = Result::databaseFailure('A folder was queued under another spelling.');

                        return false;
                    }
                    if ($inside === []) {
                        continue;
                    }
                    if (self::changedSinceRead($job, $readAt)) {
                        $changed[] = $job->id;
                        continue;
                    }

                    $update = $outside === []
                        ? $this->sqliteStatementRunner->execute(
                            'UPDATE jobs SET status = :completed, percent = 100, latest_log_line = :line,'
                            . ' finished_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP'
                            . ' WHERE id = :id AND status = :status AND updated_at < :read_at',
                            [
                                ':completed' => [JobLifecycle::Completed->value, SQLITE3_TEXT],
                                ':line'      => [$line, SQLITE3_TEXT],
                                ':id'        => [$job->id, SQLITE3_INTEGER],
                                ':status'    => ['queued', SQLITE3_TEXT],
                                ':read_at'   => [$readAt, SQLITE3_TEXT],
                            ],
                            'takeQueuedWatchScanPaths(end)',
                            LogCategory::forClass(self::class),
                        )
                        : $this->sqliteStatementRunner->execute(
                            'UPDATE jobs SET target_paths_json = :paths, updated_at = CURRENT_TIMESTAMP'
                            . ' WHERE id = :id AND status = :status AND updated_at < :read_at',
                            [
                                ':paths'   => [Json::encodeStored($outside) ?? '[]', SQLITE3_TEXT],
                                ':id'      => [$job->id, SQLITE3_INTEGER],
                                ':status'  => ['queued', SQLITE3_TEXT],
                                ':read_at' => [$readAt, SQLITE3_TEXT],
                            ],
                            'takeQueuedWatchScanPaths(trim)',
                            LogCategory::forClass(self::class),
                        );
                    if ($update->isFailure()) {
                        $rollbackOutcome = $update;

                        return false;
                    }
                    foreach ($inside as $path) {
                        $taken[] = $path;
                    }
                    if ($outside === []) {
                        $ended[] = $job->id;
                    }
                }

                return true;
            },
            'takeQueuedWatchScanPaths',
        );

        if ($rollbackOutcome !== null) {
            return $rollbackOutcome;
        }
        if ($committed === false) {
            return Result::databaseFailure(
                $this->formatDatabaseError($this->db->lastErrorCode(), $this->db->lastErrorMsg(), 'takeQueuedWatchScanPaths(transaction)'),
            );
        }

        return Result::successWithArray(
            ['paths' => $this->mergeWatchScanPaths([], $taken, $sameFile), 'ended' => $ended, 'changed' => $changed, 'taskKey' => $taskKey],
            'Took ' . count($taken) . ' queued watch-scan path(s).',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether a queued watch scan changed after a running scan read the queue at `$readAt`, so
     * the take leaves it whole. The clock counts whole seconds, so a change in the second of the
     * read counts as one.
     */
    public static function changedSinceRead(TaskJob $job, string $readAt): bool
    {
        return $readAt === '' || $job->updatedAt === '' || strcmp($job->updatedAt, $readAt) >= 0;
    }

    /**
     * Records when the running library scan `$jobId` read the queued watch scans, so
     * {@see RunningScanIntakeReader} shows as taken in only the jobs its take will end. It
     * forgets the reads of scans that have finished.
     *
     * @return Result<bool>
     */
    public function recordWatchIntakeRead(int $jobId, string $readAt): Result
    {
        if ($jobId < 1 || $readAt === '') {
            return Result::successWithBool(false, 'No watch intake read to record.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $forget = $this->sqliteStatementRunner->execute(
            'DELETE FROM "runtime"."scan_watch_intake_reads"'
            . ' WHERE job_id NOT IN (SELECT id FROM jobs WHERE finished_at IS NULL)',
            [],
            'recordWatchIntakeRead(forget)',
            LogCategory::forClass(self::class),
        );
        if ($forget->isFailure()) {
            return $forget;
        }
        $record = $this->sqliteStatementRunner->execute(
            'INSERT OR REPLACE INTO "runtime"."scan_watch_intake_reads" (job_id, read_at) VALUES (:job_id, :read_at)',
            [
                ':job_id'  => [$jobId, SQLITE3_INTEGER],
                ':read_at' => [$readAt, SQLITE3_TEXT],
            ],
            'recordWatchIntakeRead(record)',
            LogCategory::forClass(self::class),
        );
        if ($record->isFailure()) {
            return $record;
        }

        return Result::successWithBool(true, 'Recorded the watch intake read of job #' . $jobId . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * When the running library scan `$jobId` read the queued watch scans, or an empty string
     * when it has not read them yet.
     *
     * @return Result<string>
     */
    public function watchIntakeReadAt(int $jobId): Result
    {
        $fetch = $this->sqliteStatementRunner->fetchOne(
            'SELECT read_at FROM "runtime"."scan_watch_intake_reads" WHERE job_id = :job_id',
            [':job_id' => [$jobId, SQLITE3_INTEGER]],
            'watchIntakeReadAt',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }
        $row = $fetch->getValue();

        return Result::successWithString(
            is_array($row) ? RowCast::string($row['read_at'] ?? null) : '',
            'Read the watch intake read time of job #' . $jobId . '.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The files a watcher's events named on each of `$jobIds`, read one row at a time from the
     * options, so the list never passes through a JSON decode. See
     * {@see TaskJobRepository::OPTIONS_COLUMN} for why a job read leaves them out.
     *
     * @param list<int> $jobIds
     * @return Result<list<string>>
     */
    private function watchedFilesOfJobs(array $jobIds): Result
    {
        if ($jobIds === []) {
            return Result::successWithArray([], 'No queued scan to read the watched files of.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $in = SqlFragment::placeholders($jobIds, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
        /* sql-identifier: a run of named placeholders, one per bound job id */
        $rows = $this->sqliteStatementRunner->fetchAll(
            "SELECT watched.value AS file FROM jobs, json_each(jobs.options_json, '$." . TaskJob::WATCHED_FILES_OPTION . "') AS watched"
            . ' WHERE jobs.id IN (' . $in->sql . ") AND json_valid(jobs.options_json) AND watched.type = 'text'",
            $in->bindings,
            'watchedFilesOfJobs',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(
            array_values(array_filter(array_map(static fn(array $row): string => RowCast::string($row['file'] ?? null), $rows->getValue()), static fn(string $file): bool => $file !== '')),
            'Read the watched files of the queued scans.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Every queued scan a running plain scan takes in, oldest first, see
     * {@see isTakenInByARunningScan()}. A schedule's job is left out here, because the job row
     * alone names its schedule.
     *
     * @return Result<list<TaskJob>>
     */
    private function queuedWatchScans(string $operation): Result
    {
        $scanKey = $this->taskRegistry->scanKeyFor('scan');
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT ' . TaskJobRepository::JOB_COLUMNS . ' FROM jobs'
            . ' WHERE status = :status AND task_key = :task_key AND schedule_id IS NULL'
            . ' ORDER BY id ASC',
            [
                ':status'   => ['queued', SQLITE3_TEXT],
                ':task_key' => [$scanKey, SQLITE3_TEXT],
            ],
            $operation,
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $jobs = [];
        foreach ($fetchResult->getValue() as $row) {
            $decoded = $this->readJob($row, __METHOD__);
            if ($decoded->isSuccess() && self::isTakenInByARunningScan($decoded->getValue(), $scanKey)) {
                $jobs[] = $decoded->getValue();
            }
        }

        return Result::successWithArray($jobs, 'Read the queued scans a running scan takes in.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether a running scan that does what a plain scan does may take in this queued job: a plain
     * scan the app started by itself, of folders it names, whose delayed start has come. A
     * person's scan keeps its own run, because `MissingFilesGuard` judges a person's scan apart.
     * A schedule's run, a retry, and a Run for Real keep theirs, because their records name them.
     */
    public static function isTakenInByARunningScan(TaskJob $job, string $plainScanKey): bool
    {
        if ($job->status !== 'queued' || $plainScanKey === '' || $job->taskKey !== $plainScanKey || $job->targetPaths === []
            || $job->plan !== [] || $job->retryOfJobId !== null || $job->realRunOfJobId !== null
            || TaskExecutionContext::isPersonOrScheduleSource($job->origin)
            || ($job->notBefore !== null && $job->notBefore !== '' && strcmp($job->notBefore, DbClock::now()) > 0)) {
            return false;
        }
        foreach ($job->options as $key => $value) {
            $plain = $key === 'scan_gates'
                ? in_array(trim(Cast::toString($value)), ['', 'scan'], true)
                : in_array($key, self::INTAKE_NEUTRAL_OPTIONS, true);
            if (!$plain) {
                return false;
            }
        }

        return true;
    }

    /** @param list<string> $roots */
    private static function insideAnyRoot(string $path, array $roots, SpellingAnswers $sameFile): bool
    {
        return $roots === [] || array_any($roots, static fn(string $root): bool => $sameFile->holds($root, $path));
    }

    /**
     * Union of two scan-path lists: unique, and a parent drops any child already
     * covered by it. Order is existing-then-incoming, minus the dropped descendants.
     *
     * @param list<string> $existing
     * @param list<string> $incoming
     * @return list<string>
     */
    private function mergeWatchScanPaths(array $existing, array $incoming, SpellingAnswers $sameFile): array
    {
        $combined = [];
        foreach (array_merge($existing, $incoming) as $path) {
            $normalized = PathNormalizer::normalize($path);
            if ($normalized !== '') {
                $combined[] = $normalized;
            }
        }

        $kept = [];
        foreach (array_values(array_unique($combined)) as $path) {
            $redundant = false;
            foreach ($kept as $index => $keptPath) {
                if ($sameFile->holds($keptPath, $path)) {
                    $redundant = true;
                    break;
                }
                if ($sameFile->holds($path, $keptPath)) {
                    unset($kept[$index]);
                }
            }
            if (!$redundant) {
                $kept[] = $path;
            }
        }

        return array_values($kept);
    }

    /**
     * Whether two merged scan-path lists hold the same paths. A merge keeps the spelling it met
     * first, so the paths compare as they are written.
     *
     * @param list<string> $merged
     * @param list<string> $existing
     */
    private function samePathSet(array $merged, array $existing): bool
    {
        return array_diff($merged, array_map(PathNormalizer::normalize(...), $existing)) === []
            && array_diff(array_map(PathNormalizer::normalize(...), $existing), $merged) === [];
    }

    /**
     * Whether two target-path sets name the same files, in any order. A launch answered by another
     * set's job is never run, so each spelling of one set needs its file in the other.
     *
     * @param list<string> $first
     * @param list<string> $second
     */
    private function namesSameFiles(array $first, array $second): bool
    {
        $firstByKey = $this->spellingsByKey($first);
        $secondByKey = $this->spellingsByKey($second);
        if (count($firstByKey) !== count($secondByKey) || array_diff_key($firstByKey, $secondByKey) !== []) {
            return false;
        }

        foreach ($firstByKey as $key => $spellings) {
            if (!$this->eachIsIn($spellings, $secondByKey[$key]) || !$this->eachIsIn($secondByKey[$key], $spellings)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether each spelling names a file one of the others names.
     *
     * @param list<string> $spellings
     * @param list<string> $others
     */
    private function eachIsIn(array $spellings, array $others): bool
    {
        return array_all(
            $spellings,
            fn(string $spelling): bool => in_array($spelling, $others, true)
                || array_any($others, fn(string $other): bool => $this->sameFile->isOne($spelling, $other)),
        );
    }

    /**
     * The spellings of a path set, grouped by the key they share.
     *
     * @param array<array-key, mixed> $paths
     * @return array<string, list<string>>
     */
    private function spellingsByKey(array $paths): array
    {
        $byKey = [];
        foreach ($paths as $path) {
            $spelling = PathNormalizer::normalize(Cast::toString($path));
            if ($spelling !== '') {
                // The prefix keeps a key of digits from becoming an integer.
                $byKey['/' . $this->sameFile->key($spelling)]['/' . $spelling] = $spelling;
            }
        }

        return array_map(array_values(...), $byKey);
    }

    /**
     * The canonical signature of a per-run options map or a plan. Key order is an artifact of
     * how the map was built, so it is sorted away before comparison. A nested map is sorted
     * too, because a task option may be an object.
     *
     * @param array<string, mixed> $options
     */
    private function optionsSignature(array $options): string
    {
        return Json::encodeValue(self::canonicalizeForSignature($options)) ?? serialize(self::canonicalizeForSignature($options));
    }

    private static function canonicalizeForSignature(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $canonical = [];
        foreach ($value as $key => $item) {
            $canonical[$key] = self::canonicalizeForSignature($item);
        }
        if (!array_is_list($canonical)) {
            ksort($canonical);
        }

        return $canonical;
    }

    /**
     * The oldest waiting runs of `$taskKeys` whose wait is over, at most `$limit` of them. A
     * drain reads the queue a page at a time, so `$afterId` is the id its last page ended at.
     *
     * @param string[] $taskKeys
     * @return Result<array<mixed>>
     */
    public function listQueuedJobsByTaskKeys(array $taskKeys, int $limit = 100, int $afterId = 0): Result
    {
        $normalizedIds = array_values(array_filter(array_map(static fn($id): string => trim((string) $id), $taskKeys), static fn(string $id): bool => $id !== ''));
        if ($normalizedIds === []) {
            return Result::successWithArray([], 'No queued jobs requested.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $params = [':status' => ['queued', SQLITE3_TEXT]];
        $in = SqlFragment::placeholders($normalizedIds, new SqlPlaceholderAllocator(), SQLITE3_TEXT);
        $params += $in->bindings;
        $params[':limit'] = [max(1, $limit), SQLITE3_INTEGER];
        $params[':after_id'] = [$afterId, SQLITE3_INTEGER];
        // A job holding a `not_before` is invisible to every drain until that instant
        // passes. The column is canonical naive-UTC text, as CURRENT_TIMESTAMP is, so the
        // comparison is lexical and needs no conversion.
        //
        // The first page finds the waiting runs by their status, wherever they are among the
        // finished ones, and sorts them all. A later page walks the table from the run the last
        // one ended at, because the rows after it are mostly waiting too, and sorting every
        // waiting run again for each page took 48 s for 200,000 of them.
        $sql = 'SELECT ' . TaskJobRepository::JOB_COLUMNS . ' FROM jobs' . ($afterId > 0 ? ' NOT INDEXED' : '') . ' WHERE status = :status AND task_key IN (' . $in->sql . ')'
            . ' AND id > :after_id AND ' . self::waitIsOver() . ' ORDER BY id ASC LIMIT :limit';

        /* sql-identifier: a run of named placeholders, one per bound task key */
        $fetchResult = $this->sqliteStatementRunner->fetchAll($sql, $params, 'listQueuedJobsByTaskKeys', LogCategory::forClass(self::class));

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $rows = [];
        foreach ($fetchResult->getValue() as $row) {
            $decoded = $this->readJob($row, __METHOD__);
            if ($decoded->isFailure()) {
                return $decoded;
            }
            $rows[] = $decoded->getValue();
        }

        return Result::successWithArray($rows, 'Queued jobs loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param list<string> $conflictingTaskKeys Tasks whose starting or running jobs block this claim.
     * @param ?ProcessIdentity $launcher The process that claims the run to start its worker, which
     *        the sweep of orphaned runs asks about until that process records the worker.
     * @return Result<bool>
     */
    public function claimQueuedJob(int $jobId, int $workerPid, array $conflictingTaskKeys = [], ?ProcessIdentity $launcher = null): Result
    {
        // The `not_before` predicate is repeated from listQueuedJobsByTaskKeys() rather
        // than trusted from it. The listing and the claim are two statements, and a job
        // may be deferred further between them by a repeated notification.
        $stmt = $this->db->prepare("UPDATE \"jobs\"
            SET status = 'starting',
                worker_pid = :worker_pid,
                worker_start_mark = :worker_start_mark,
                launcher_pid = :launcher_pid,
                launcher_start_mark = :launcher_start_mark,
                deadline_clock = :start_by,
                updated_at = CURRENT_TIMESTAMP
            WHERE id = :id AND status = 'queued'
              AND " . self::waitIsOver() . "
              AND NOT EXISTS (
                  SELECT 1 FROM jobs active
                  WHERE /* sql-identifier: lifecycle values come from JobLifecycle enum cases */ active.status IN (" . JobLifecycle::activeSqlList() . ")
                    AND active.task_key IN (SELECT value FROM json_each(:conflicting_task_keys))
              )");
        if ($stmt === false) {
            return Result::databaseFailure('Failed to prepare the queued task claim.')->withCategory(LogCategory::forClass(self::class));
        }

        $worker = ProcessIdentity::of($workerPid);
        $launcher ??= ProcessIdentity::none();
        $stmt->bindValue(':worker_pid', $worker->pid, SQLITE3_INTEGER);
        $stmt->bindValue(':worker_start_mark', $worker->startMark, SQLITE3_TEXT);
        $stmt->bindValue(':launcher_pid', $launcher->pid, SQLITE3_INTEGER);
        $stmt->bindValue(':launcher_start_mark', $launcher->startMark, SQLITE3_TEXT);
        $stmt->bindValue(':start_by', RunWorkerLiveness::startByFromNow(), SQLITE3_INTEGER);
        $stmt->bindValue(':id', $jobId, SQLITE3_INTEGER);
        $conflictingTaskKeysJson = Json::encodeValue($conflictingTaskKeys);
        if ($conflictingTaskKeysJson === null) {
            return Result::invalidJsonFailure('Could not encode conflicting_task_keys as JSON: ' . json_last_error_msg());
        }

        $stmt->bindValue(':conflicting_task_keys', $conflictingTaskKeysJson, SQLITE3_TEXT);
        $result = $stmt->execute();
        if ($result === false) {
            return Result::databaseFailure('Failed to claim the queued task: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        $result->finalize();

        return Result::successWithBool($this->db->changes() > 0, 'Queued job claim attempted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Stores the options a claimed run starts with, as this version reads them, with this
     * version's number, when the run waited in the queue since an earlier version of the
     * options. The run's record then shows what it ran with. See
     * {@see \App\Tasks\Execution\TaskOptionHistory}.
     *
     * @param array<string, mixed> $options
     * @return Result<null>
     */
    public function settleStartingOptions(int $jobId, array $options): Result
    {
        $json = Json::encodeValue($options, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === null) {
            return Result::invalidJsonFailure('Could not encode the options of run #' . $jobId . ' for storage.')->withCategory(LogCategory::forClass(self::class));
        }
        $written = $this->sqliteStatementRunner->execute(
            'UPDATE jobs SET options_json = :options_json, options_version = :version WHERE id = :id',
            [
                ':options_json' => [$json, SQLITE3_TEXT],
                ':version'      => [TaskOptionHistory::VERSION, SQLITE3_INTEGER],
                ':id'           => [$jobId, SQLITE3_INTEGER],
            ],
            'settleStartingOptions',
            LogCategory::forClass(self::class),
        );

        return $written->isFailure()
            ? $written
            : Result::success('Run #' . $jobId . ' starts with the options this version reads.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Brings the look of each run of a task that waits in the queue forward to `$notBefore`, where
     * it would look later, with `$line` as the sentence its row shows meanwhile. A run waits so as
     * to look again when its next piece of work falls due, so work that falls due sooner, such as a
     * read a new change adds, wakes it then rather than at the time it asked for. A run with no
     * `not_before` never asked to wait, and one a person stopped is left as it is.
     *
     * The ids of the runs it changed come back, so the caller announces each one, because a page
     * that leaves out a run that waits for its start time shows it once its start has come.
     *
     * @param string $notBefore The instant the run looks again, as canonical naive-UTC text.
     * @return Result<list<int>> The runs that look sooner now.
     */
    public function wakeWaitingRuns(string $taskKey, string $notBefore, string $line): Result
    {
        $woken = $this->sqliteStatementRunner->executeReturning(
            "UPDATE \"jobs\" SET not_before = :not_before, latest_log_line = :line, updated_at = CURRENT_TIMESTAMP
              WHERE task_key = :task_key AND status = 'queued' AND not_before IS NOT NULL AND not_before > :not_before AND cancel_requested_at IS NULL
              RETURNING id",
            [
                ':not_before' => [$notBefore, SQLITE3_TEXT],
                ':line'       => [DisplayUtils::stripColor($line), SQLITE3_TEXT],
                ':task_key'   => [$taskKey, SQLITE3_TEXT],
            ],
            'wake waiting runs',
            LogCategory::forClass(self::class),
        );
        if ($woken->isFailure()) {
            return $woken;
        }
        $ids = array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $woken->getValue());
        sort($ids);

        return Result::successWithArray($ids, 'Waiting runs woken.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Push a waiting job's `not_before` further out, never past a ceiling measured from
     * when it was queued.
     *
     * A repeated directory notification lands on the job the first one queued, and each
     * repeat means another file in that folder has just been written. Extending the wait
     * is what makes one run cover the whole burst. The ceiling stops a steady stream of
     * notifications from postponing that run for ever.
     *
     * It changes nothing, and answers {@see QueuedJobDeferral::NotWaiting}, for a job that is
     * not queued and for one with no `not_before`, because a job nobody delayed is not this
     * mechanism's to delay. The caller queues its own job instead. Otherwise it says whether the
     * start moved, which the caller announces to the open pages.
     *
     * @param string $notBefore   The earliest instant this caller will accept, as canonical naive-UTC text.
     * @param int    $capSeconds  How far past `queued_at` the wait may ever reach.
     * @return Result<QueuedJobDeferral>
     */
    public function deferQueuedJob(int $jobId, string $notBefore, int $capSeconds): Result
    {
        $category = LogCategory::forClass(self::class);
        $read = $this->sqliteStatementRunner->fetchOne(
            "SELECT not_before FROM \"jobs\" WHERE id = :id AND status = 'queued' AND not_before IS NOT NULL",
            [':id' => [$jobId, SQLITE3_INTEGER]],
            'TaskQueueRepository deferQueuedJob(read)',
            $category,
        );
        if ($read->isFailure()) {
            return $read;
        }
        $before = $read->getValue();
        if ($before === null) {
            return Result::successWithObject(QueuedJobDeferral::NotWaiting, 'The job does not wait for a start.', LogLevel::Debug)->withCategory($category);
        }
        $stmt = $this->db->prepare("UPDATE \"jobs\"
            SET not_before = MIN(
                    COALESCE(datetime(queued_at, :cap_offset), :not_before),
                    MAX(not_before, :not_before)
                ),
                updated_at = CURRENT_TIMESTAMP
            WHERE id = :id AND status = 'queued' AND not_before IS NOT NULL");
        if ($stmt === false) {
            return Result::databaseFailure('Failed to prepare the queued task deferral.')->withCategory(LogCategory::forClass(self::class));
        }

        $stmt->bindValue(':cap_offset', '+' . max(0, $capSeconds) . ' seconds', SQLITE3_TEXT);
        $stmt->bindValue(':not_before', $notBefore, SQLITE3_TEXT);
        $stmt->bindValue(':id', $jobId, SQLITE3_INTEGER);
        if ($this->sqliteStatementRunner->executeWrite($stmt, 'TaskQueueRepository deferQueuedJob') === false) {
            return Result::databaseFailure(
                $this->formatDatabaseError($this->db->lastErrorCode(), $this->db->lastErrorMsg(), 'defer queued job'),
            )->withCategory(LogCategory::forClass(self::class));
        }

        if ($this->db->changes() === 0) {
            return Result::successWithObject(QueuedJobDeferral::NotWaiting, 'The job left the queue.', LogLevel::Debug)->withCategory($category);
        }
        $after = $this->sqliteStatementRunner->fetchOne(
            'SELECT not_before FROM "jobs" WHERE id = :id',
            [':id' => [$jobId, SQLITE3_INTEGER]],
            'TaskQueueRepository deferQueuedJob(after)',
            $category,
        );
        if ($after->isFailure()) {
            return $after;
        }
        $moved = ($after->getValue()['not_before'] ?? null) !== $before['not_before'];

        return Result::successWithObject($moved ? QueuedJobDeferral::Moved : QueuedJobDeferral::Kept, 'Queued job deferral attempted.', LogLevel::Debug)
            ->withCategory($category);
    }

    /**
     * Atomically claims a queued job, moving it from queued to starting, and acquires an
     * exclusive lock on each of its target paths, in one BEGIN IMMEDIATE transaction. It is the
     * race-free path gate for a mutating task. The locks are read and planted under the writer
     * lock, so two concurrent claimants for the same file cannot both win, however each spells it.
     * {@see SameFileOnDisk} says which spellings are one file.
     *
     * A lock on a folder holds every file and folder under it, as {@see PathHolds} says, so the
     * claim also waits for a live job on a folder above one of its paths or on what is under one.
     * {@see RunReach} says which jobs take part in neither.
     *
     * It returns true only when the job was claimed and every path locked. It returns
     * false, with no state change, when a live job holds any path or when the job-row claim
     * is lost to another worker. A dead holder's lock is reclaimed here through PID
     * liveness, as {@see tryClaimFileForProcessing()} does, and a lock the same job left
     * behind is re-taken, so a crash never wedges a file.
     *
     * @param string[] $lockPaths Exact target paths this job must hold to run.
     * @param list<string> $conflictingTaskKeys Tasks whose active jobs block the atomic claim.
     * @param ?ProcessIdentity $launcher The process that claims the run to start its worker, as
     *        {@see claimQueuedJob()} records it.
     * @param ?RunReach $reach How far the job's hold on its paths reaches, the widest when it is
     *        not given. The jobs that hold the paths now are judged by the libraries it names.
     * @return Result<bool>
     */
    public function claimQueuedJobWithPathLocks(int $jobId, int $workerPid, array $lockPaths, array $conflictingTaskKeys = [], ?ProcessIdentity $launcher = null, ?RunReach $reach = null): Result
    {
        $reach ??= RunReach::ofEverything();
        $paths = array_values(array_unique(array_filter(
            array_map(static fn(mixed $p): string => PathNormalizer::normalize(Cast::toString($p)), $reach->pathsHeld($lockPaths)),
            static fn(string $p): bool => $p !== '',
        )));

        // With no lockable path there is nothing to serialize on, and a plain row claim is
        // still atomic and sufficient.
        if ($paths === []) {
            return $this->claimQueuedJob($jobId, $workerPid, $conflictingTaskKeys, $launcher);
        }

        // Read before the transaction, because on macOS the mark costs a subprocess.
        $worker = ProcessIdentity::of($workerPid);

        // A lock row holds the path its job was given, and two spellings of one file are one lock.
        return $this->withSpellings(
            fn(SpellingAnswers $sameFile): Result => $this->pathLockHolders($paths, $reach, $sameFile),
            fn(SpellingAnswers $sameFile): Result => $this->claimWithPathLocks($jobId, $worker, $launcher ?? ProcessIdentity::none(), $paths, $reach, $conflictingTaskKeys, $sameFile),
            Result::successWithBool(false, 'Path-lock claim contended (locks kept changing).', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class)),
        );
    }

    /**
     * The locks a run on `$paths` meets: each lock on one of the paths under any spelling, for a
     * run that changes files each lock on a folder above one of them, and for a path whose hold
     * reaches what is under it each lock there. A lock on a folder above keeps the run waiting only
     * when the job that holds it reaches that far too, which {@see claimWithPathLocks()} asks.
     *
     * Where names are compared exactly, each question is one statement that seeks the locks' own
     * index, however many paths there are. Where a name has spellings, every lock is read and
     * compared here, because an index finds one spelling.
     *
     * @param list<string> $paths
     * @return Result<list<array{path: string, job_id: int, at: PathLockPlace}>>
     */
    private function pathLockHolders(array $paths, RunReach $reach, SpellingAnswers $sameFile): Result
    {
        if ($this->sameFile->hasSpellings()) {
            return $this->pathLockHoldersBySpelling($paths, $reach, $sameFile);
        }

        $pathsJson = Json::encodeValue($paths);
        $folders = [];
        foreach ($reach->changesFiles ? $paths : [] as $path) {
            $folder = PathHolds::folderOf($path);
            while ($folder !== '' && !isset($folders['/' . $folder])) {
                $folders['/' . $folder] = $folder;
                $folder = PathHolds::folderOf($folder);
            }
        }
        $foldersJson = Json::encodeValue(array_values($folders));
        $reachingJson = Json::encodeValue(array_values(array_filter($paths, $reach->holdsWhatIsUnder(...))));
        if ($pathsJson === null || $foldersJson === null || $reachingJson === null) {
            return Result::invalidJsonFailure('The paths of a claim could not be written as JSON: ' . json_last_error_msg())->withCategory(LogCategory::forClass(self::class));
        }

        $holders = [];
        foreach ([
            [PathLockPlace::OnThePath, 'SELECT l.path AS path, l.job_id AS job_id FROM json_each(:paths) w CROSS JOIN job_path_locks l ON l.path = w.value', $pathsJson],
            [PathLockPlace::Above, 'SELECT l.path AS path, l.job_id AS job_id FROM json_each(:paths) w CROSS JOIN job_path_locks l ON l.path = w.value', $foldersJson],
            [PathLockPlace::Under, "SELECT MIN(l.path) AS path, l.job_id AS job_id FROM json_each(:paths) w CROSS JOIN job_path_locks l ON l.path > w.value || '/' AND l.path < w.value || '0' GROUP BY l.job_id", $reachingJson],
        ] as [$place, $sql, $json]) {
            if ($json === '[]') {
                continue;
            }
            $rows = $this->sqliteStatementRunner->fetchAll($sql, [':paths' => [$json, SQLITE3_TEXT]], 'claimQueuedJobWithPathLocks(holders)', LogCategory::forClass(self::class));
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $holders[] = ['path' => RowCast::string($row['path'] ?? ''), 'job_id' => RowCast::int($row['job_id'] ?? 0), 'at' => $place];
            }
        }

        return Result::successWithArray($holders, 'Path locks read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * {@see pathLockHolders()} on a host where a name has spellings. Two paths, or a path and the
     * start of a longer one, that share a key are asked about on the disk.
     *
     * @param list<string> $paths
     * @return Result<list<array{path: string, job_id: int, at: PathLockPlace}>>
     */
    private function pathLockHoldersBySpelling(array $paths, RunReach $reach, SpellingAnswers $sameFile): Result
    {
        $rows = $this->sqliteStatementRunner->fetchAll('SELECT path, job_id FROM job_path_locks', [], 'claimQueuedJobWithPathLocks(holders)', LogCategory::forClass(self::class));
        if ($rows->isFailure()) {
            return $rows;
        }
        $wanted = $rows->getValue() === [] ? [] : $this->spellingsByKey($paths);
        $reaching = $wanted === [] ? [] : array_values(array_filter($paths, $reach->holdsWhatIsUnder(...)));
        $reaching = count($reaching) === count($paths) ? $wanted : $this->spellingsByKey($reaching);
        // The folders above the wanted paths, each spelling once, so a lock on a folder is compared
        // with the few ways its own name is written rather than with every path under it.
        $above = [];
        $entered = [];
        foreach ($reach->changesFiles && $wanted !== [] ? $paths : [] as $path) {
            $folder = PathHolds::folderOf($path);
            while ($folder !== '' && !isset($entered['/' . $folder])) {
                $entered['/' . $folder] = true;
                $above['/' . $this->sameFile->key($folder)][] = $folder;
                $folder = PathHolds::folderOf($folder);
            }
        }

        $isOneOf = static function (string $held, array $spellings) use ($sameFile): bool {
            foreach ($spellings as $spelling) {
                if (is_string($spelling) && $sameFile->isOne($spelling, $held)) {
                    return true;
                }
            }

            return false;
        };
        // Whether a folder is one of the paths whose hold reaches further, or is under one, worked
        // out once per folder.
        $isWithin = [];
        $within = function (string $folder) use (&$isWithin, &$within, $isOneOf, $reaching): bool {
            return $folder !== '' && ($isWithin['/' . $folder] ??= $isOneOf($folder, $reaching['/' . $this->sameFile->key($folder)] ?? [])
                || $within(PathHolds::folderOf($folder)));
        };
        $holders = [];
        foreach ($rows->getValue() as $row) {
            $held = RowCast::string($row['path'] ?? '');
            $jobId = RowCast::int($row['job_id'] ?? 0);
            $key = '/' . $this->sameFile->key($held);
            if ($isOneOf($held, $wanted[$key] ?? [])) {
                $holders[] = ['path' => $held, 'job_id' => $jobId, 'at' => PathLockPlace::OnThePath];
                continue;
            }
            // A lock can be above one path of the run and under another.
            if ($isOneOf($held, $above[$key] ?? [])) {
                $holders[] = ['path' => $held, 'job_id' => $jobId, 'at' => PathLockPlace::Above];
            }
            if ($reaching !== [] && $within(PathHolds::folderOf($held))) {
                $holders[] = ['path' => $held, 'job_id' => $jobId, 'at' => PathLockPlace::Under];
            }
        }

        return Result::successWithArray($holders, 'Path locks read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The jobs among `$jobIds` that hold their locks now, with how far each hold reaches. A holder
     * is active while starting, running or canceling. A pid of 0 there means the worker is spawning
     * and not yet recorded, and it counts as live so a racing claimant cannot steal the path
     * mid-spawn. A gone worker, and any holder that is terminal or missing, is stale.
     *
     * @param list<int> $jobIds
     * @return Result<array<int, RunReach>>
     */
    private function liveLockHolders(array $jobIds, RunReach $reach): Result
    {
        $ids = Json::encodeValue(array_values(array_unique($jobIds)));
        if ($jobIds === [] || $ids === null) {
            return Result::successWithArray([]);
        }
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT id, task_key, status, worker_pid, worker_start_mark, options_json FROM jobs WHERE id IN (SELECT value FROM json_each(:ids))',
            [':ids' => [$ids, SQLITE3_TEXT]],
            'claimQueuedJobWithPathLocks(jobs)',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $live = [];
        foreach ($rows->getValue() as $row) {
            $holder = new ProcessIdentity(RowCast::int($row['worker_pid'] ?? 0), RowCast::string($row['worker_start_mark'] ?? ''));
            if ((JobLifecycle::tryFrom(strtolower(trim(RowCast::string($row['status'] ?? ''))))?->isActive() ?? false) && !self::holderIsGone($holder)) {
                $options = Json::decodeObjectOrEmpty(RowCast::string($row['options_json'] ?? ''));
                $live[RowCast::int($row['id'] ?? 0)] = $reach->ofRun($this->taskRegistry->get(RowCast::string($row['task_key'] ?? '')), $options);
            }
        }

        return Result::successWithArray($live);
    }

    /**
     * One attempt of {@see claimQueuedJobWithPathLocks()}, with what the disk answered about the
     * spellings the locks hold.
     *
     * @param list<string> $paths
     * @param list<string> $conflictingTaskKeys
     * @return Result<bool>
     */
    private function claimWithPathLocks(int $jobId, ProcessIdentity $worker, ProcessIdentity $launcher, array $paths, RunReach $reach, array $conflictingTaskKeys, SpellingAnswers $sameFile): Result
    {
        // The runner takes the `BEGIN IMMEDIATE` writer lock up front (serializing
        // claimers) and owns COMMIT/ROLLBACK. A rollback branch carries its intended
        // Result out via $rollbackOutcome and returns false to roll back; the happy
        // path returns true and the claimed result is built after a confirmed COMMIT.
        $rollbackOutcome = null;

        $committed = $this->transactionRunner->runImmediate(
            function () use ($jobId, $worker, $launcher, $paths, $reach, $conflictingTaskKeys, $sameFile, &$rollbackOutcome): bool {
                // 1) For each held path, decide conflict-vs-reclaim by the CURRENT liveness of
                //    the holding job (read from jobs), not a stale pid stored on the lock.
                $reclaimPaths = [];
                $holderResult = $this->pathLockHolders($paths, $reach, $sameFile);
                if ($holderResult->isFailure()) {
                    $rollbackOutcome = Result::databaseFailure($holderResult->getMessage());
                    return false;
                }
                $holders = $holderResult->getValue();
                $liveResult = $this->liveLockHolders(array_column($holders, 'job_id'), $reach);
                if ($liveResult->isFailure()) {
                    $rollbackOutcome = Result::databaseFailure($liveResult->getMessage());
                    return false;
                }
                $live = $liveResult->getValue();
                foreach ($holders as $holder) {
                    // This job's own leftover lock, from a re-run or a requeue, is always
                    // reclaimable, and so is the lock of a job that no longer holds it.
                    $holderReach = $holder['job_id'] === $jobId ? null : $live[$holder['job_id']] ?? null;
                    $isHeld = $holderReach !== null && match ($holder['at']) {
                        PathLockPlace::OnThePath => true,
                        PathLockPlace::Above     => $holderReach->holdsWhatIsUnder($holder['path']),
                        PathLockPlace::Under     => $holderReach->changesFiles,
                    };
                    if ($isHeld) {
                        $rollbackOutcome = Result::successWithBool(false, 'Path held by a live job.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
                        return false;
                    }
                    if ($holder['at'] === PathLockPlace::OnThePath) {
                        $reclaimPaths['/' . $holder['path']] = $holder['path'];
                    }
                }

                // 2) Drop any stale/own locks on our paths so the inserts below are clean.
                foreach ($reclaimPaths as $path) {
                    $delStmt = $this->db->prepare('DELETE FROM job_path_locks WHERE path = :path');
                    if ($delStmt === false) {
                        $rollbackOutcome = Result::databaseFailure('Failed to prepare stale lock delete.')->withCategory(LogCategory::forClass(self::class));
                        return false;
                    }
                    $delStmt->bindValue(':path', $path, SQLITE3_TEXT);
                    if ($this->sqliteStatementRunner->executeWrite($delStmt, 'TaskQueueRepository claimQueuedJobWithPathLocks(reclaim)') === false) {
                        $rollbackOutcome = Result::databaseFailure(
                            $this->formatDatabaseError($this->db->lastErrorCode(), $this->db->lastErrorMsg(), 'reclaim stale path lock'),
                        );
                        return false;
                    }
                }

                // 3) Atomically claim the job row itself; bail if another worker won it.
                $claimStmt = $this->db->prepare("UPDATE \"jobs\"
                    SET status = 'starting',
                        worker_pid = :worker_pid,
                        worker_start_mark = :worker_start_mark,
                        launcher_pid = :launcher_pid,
                        launcher_start_mark = :launcher_start_mark,
                        deadline_clock = :start_by,
                        updated_at = CURRENT_TIMESTAMP
                    WHERE id = :id AND status = 'queued'
                      AND " . self::waitIsOver() . "
                      AND NOT EXISTS (
                          SELECT 1 FROM jobs active
                          WHERE /* sql-identifier: lifecycle values come from JobLifecycle enum cases */ active.status IN (" . JobLifecycle::activeSqlList() . ")
                            AND active.task_key IN (SELECT value FROM json_each(:conflicting_task_keys))
                      )");
                if ($claimStmt === false) {
                    $rollbackOutcome = Result::databaseFailure('Failed to prepare the task path-lock claim.')->withCategory(LogCategory::forClass(self::class));
                    return false;
                }
                $claimStmt->bindValue(':worker_pid', $worker->pid, SQLITE3_INTEGER);
                $claimStmt->bindValue(':worker_start_mark', $worker->startMark, SQLITE3_TEXT);
                $claimStmt->bindValue(':launcher_pid', $launcher->pid, SQLITE3_INTEGER);
                $claimStmt->bindValue(':launcher_start_mark', $launcher->startMark, SQLITE3_TEXT);
                $claimStmt->bindValue(':start_by', RunWorkerLiveness::startByFromNow(), SQLITE3_INTEGER);
                $claimStmt->bindValue(':id', $jobId, SQLITE3_INTEGER);
                $conflictingTaskKeysJson = Json::encodeValue($conflictingTaskKeys);
                if ($conflictingTaskKeysJson === null) {
                    $rollbackOutcome = Result::invalidJsonFailure('Could not encode SQL parameter conflicting_task_keys as JSON: ' . json_last_error_msg());
                    return false;
                }

                $claimStmt->bindValue(':conflicting_task_keys', $conflictingTaskKeysJson, SQLITE3_TEXT);
                if ($this->sqliteStatementRunner->executeWrite($claimStmt, 'TaskQueueRepository claimQueuedJobWithPathLocks(claim)') === false) {
                    $rollbackOutcome = Result::databaseFailure(
                        $this->formatDatabaseError($this->db->lastErrorCode(), $this->db->lastErrorMsg(), 'claim queued job with path locks'),
                    );
                    return false;
                }
                if ($this->db->changes() === 0) {
                    // The row claim went to another worker. Nothing was planted, so
                    // nothing is released and the caller moves on.
                    $rollbackOutcome = Result::successWithBool(false, 'Queued job claim lost (already claimed).', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
                    return false;
                }

                // 4) Plant our locks. Paths are free by construction (step 2), so this
                //    cannot collide with a live holder.
                foreach ($paths as $path) {
                    $insStmt = $this->db->prepare('INSERT OR REPLACE INTO job_path_locks (path, job_id, worker_pid) VALUES (:path, :job_id, :worker_pid)');
                    if ($insStmt === false) {
                        $rollbackOutcome = Result::databaseFailure('Failed to prepare path lock insert.')->withCategory(LogCategory::forClass(self::class));
                        return false;
                    }
                    $insStmt->bindValue(':path', $path, SQLITE3_TEXT);
                    $insStmt->bindValue(':job_id', $jobId, SQLITE3_INTEGER);
                    $insStmt->bindValue(':worker_pid', $worker->pid, SQLITE3_INTEGER);
                    if ($this->sqliteStatementRunner->executeWrite($insStmt, 'TaskQueueRepository claimQueuedJobWithPathLocks(insert)') === false) {
                        $rollbackOutcome = Result::databaseFailure(
                            $this->formatDatabaseError($this->db->lastErrorCode(), $this->db->lastErrorMsg(), 'plant path lock'),
                        );
                        return false;
                    }
                }

                return true;
            },
            'claimQueuedJobWithPathLocks',
        );

        // A rollback branch fired, from a live holder, a lost claim or a DB error, so its
        // Result is returned.
        if ($rollbackOutcome !== null) {
            return $rollbackOutcome;
        }

        // No rollback branch, yet the transaction did not commit: the BEGIN IMMEDIATE /
        // COMMIT machinery failed (or the closure threw and the runner rolled back). A
        // busy lock is the common cause, so it reports "not claimed" and the caller tries
        // the next queued job or drains again later, rather than a hard error.
        if ($committed === false) {
            if (SqliteBusyRetry::isBusyOrLockedError($this->db->lastErrorCode(), $this->db->lastErrorMsg())) {
                return Result::successWithBool(false, 'Path-lock claim contended (begin busy).', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }
            return Result::databaseFailure(
                $this->formatDatabaseError($this->db->lastErrorCode(), $this->db->lastErrorMsg(), 'claimQueuedJobWithPathLocks(transaction)'),
            );
        }

        return Result::successWithBool(true, 'Queued job claimed with path locks.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Release every per-file lock held by a job. Called on any terminal transition
     * from the lifecycle repository's markFinished()/forceCancelFinalize() so a
     * finished/failed/canceled job never keeps a file reserved. A no-op for jobs
     * that held no lock (non-mutating tasks). Public because lock release is the
     * other half of the claim lifecycle owned here, invoked by the lifecycle repo.
     */
    public function releasePathLocks(int $jobId): void
    {
        $stmt = $this->db->prepare('DELETE FROM job_path_locks WHERE job_id = :job_id');
        if ($stmt === false) {
            $this->logger->warning('Failed to prepare path lock release for task run ' . $jobId . '.', LogCategory::forClass(self::class));
            return;
        }
        $stmt->bindValue(':job_id', $jobId, SQLITE3_INTEGER);
        if ($this->sqliteStatementRunner->executeWrite($stmt, 'TaskQueueRepository releasePathLocks') === false) {
            $this->logger->warning('Failed to release path locks for task run ' . $jobId . '.', LogCategory::forClass(self::class));
        }
    }

    /**
     * Whether the worker of a run that holds a file or a path has provably ended, so its hold
     * is stale. A run with no worker recorded yet still holds, and so does one whose worker
     * cannot be confirmed, which the stale-run sweep ends in time.
     */
    private static function holderIsGone(ProcessIdentity $holder): bool
    {
        if (!$holder->isSet()) {
            return false;
        }
        if ($holder->startMark === ProcessIdentity::EARLIER_VERSION_MARK) {
            return true;
        }

        return $holder->presence() === ProcessPresence::Gone;
    }

    /**
     * Reverse of {@see claimQueuedJob()}: return a job that was claimed
     * ('starting') back to the 'queued' pool and clear its worker PID. Used when
     * spawning the worker subprocess fails after the claim, so the job is not
     * stranded in 'starting' with no live worker (it stays drainable instead).
     *
     * @return Result<bool>
     */
    public function requeueClaimedJob(int $jobId): Result
    {
        $stmt = $this->db->prepare("UPDATE \"jobs\"
            SET status = 'queued',
                worker_pid = NULL,
                worker_start_mark = '',
                launcher_pid = 0,
                launcher_start_mark = '',
                deadline_clock = NULL,
                updated_at = CURRENT_TIMESTAMP
            WHERE id = :id AND status = 'starting'");
        if ($stmt === false) {
            return Result::databaseFailure('Failed to prepare requeue statement.')->withCategory(LogCategory::forClass(self::class));
        }

        $stmt->bindValue(':id', $jobId, SQLITE3_INTEGER);
        $result = $stmt->execute();
        if ($result === false) {
            return Result::databaseFailure('Failed to requeue the claimed task: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        $result->finalize();

        // Capture the requeue outcome before releasing locks, because releasePathLocks()
        // runs its own DELETE and would overwrite $this->db->changes().
        $requeued = $this->db->changes() > 0;

        // Only a successful requeue releases the job's path locks.
        if ($requeued) {
            $this->releasePathLocks($jobId);
        }

        return Result::successWithBool($requeued, 'Claimed job returned to queue.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Returns a claimed run to the queue because the process that claimed it stopped before it
     * started a worker, and counts that in `launch_retries`. It changes the row only while the
     * run is still at `starting` with that launcher, so a run whose launcher recorded a worker
     * since, or that another claim took, is left alone. A worker that was started for the claim
     * after all finds the run queued or claimed again, and
     * {@see TaskJobLifecycleRepository::markClaimedRunning()} lets only the first worker run it.
     *
     * @return Result<bool> Whether the run went back to the queue.
     */
    public function requeueAfterStoppedLauncher(int $jobId, ProcessIdentity $launcher): Result
    {
        $result = $this->sqliteStatementRunner->execute("UPDATE \"jobs\"
            SET status = 'queued',
                worker_pid = NULL,
                worker_start_mark = '',
                launcher_pid = 0,
                launcher_start_mark = '',
                launch_retries = launch_retries + 1,
                deadline_clock = NULL,
                updated_at = CURRENT_TIMESTAMP
            WHERE id = :id AND status = 'starting' AND launcher_pid = :launcher_pid AND launcher_start_mark = :launcher_start_mark", [
            ':id'                  => [$jobId, SQLITE3_INTEGER],
            ':launcher_pid'        => [$launcher->pid, SQLITE3_INTEGER],
            ':launcher_start_mark' => [$launcher->startMark, SQLITE3_TEXT],
        ], 'requeueAfterStoppedLauncher', LogCategory::forClass(self::class));
        if ($result->isFailure()) {
            return $result;
        }
        $requeued = $result->getValue() > 0;
        if ($requeued) {
            $this->releasePathLocks($jobId);
        }

        return Result::successWithBool($requeued, '', LogLevel::Debug);
    }

    /**
     * The condition under which a queued job's wait is over: it has none, its instant has
     * passed, or its instant lies farther ahead than any launch waits, which a clock that ran
     * ahead and was set right leaves behind. {@see StartTimeWait} owns it, because the pages
     * that leave a waiting run out must agree with the queue on when its wait ends.
     */
    private static function waitIsOver(): string
    {
        return StartTimeWait::overSql();
    }

    /**
     * A condition on a `jobs` row that holds for every job naming a file whose key equals
     * `$key`, and for few others, with its binding. A queue holds thousands of jobs after a
     * burst of triggers, so the rows are narrowed before any window is taken.
     *
     * The stored path is normalized as {@see PathNormalizer::normalize()} does. A host whose
     * names fold compares it in lower case, which folds an ASCII name exactly, and keeps every
     * name with another character as a candidate for the PHP comparison that follows.
     *
     * @param bool $waitKey Whether `$key` is a {@see PathHolds::waitKey()}, which trims and folds case on every host.
     * @return array{string, array<string, array{string, int}>}
     */
    private function namingCondition(string $key, string $param, bool $waitKey = false): array
    {
        $stored = $waitKey
            ? "lower(rtrim(trim(replace(t.value, char(92), '/')), '/'))"
            : "rtrim(replace(t.value, char(92), '/'), '/')";
        $match = $waitKey || $this->sameFile->hasSpellings()
            ? '(' . ($waitKey ? $stored : 'lower(' . $stored . ')') . ' = ' . $param . " OR t.value GLOB '*[^ -~]*')"
            : $stored . ' = ' . $param;

        return [
            'EXISTS (SELECT 1 FROM json_each(jobs.target_paths_json) t WHERE ' . $match . ')',
            [$param => [$key, SQLITE3_TEXT]],
        ];
    }

    /**
     * Produce an actionable error message, especially for SQLITE_READONLY
     * (permission) errors that will be shown directly to the end user.
     */
    private function formatDatabaseError(int $errorCode, string $rawMessage, string $operation): string
    {
        $dbPath = $this->mainDatabase->getDatabasePath();

        // Log detailed technical context server-side
        if (SqliteBusyRetry::isReadOnlyError($errorCode, $rawMessage)) {
            $this->logger->error(sprintf(
                'Database is read-only. Check file permissions. '
                . 'DB path: %s, operation: %s, SQLite error: (%d) %s',
                LogText::path($dbPath),
                $operation,
                $errorCode,
                $rawMessage,
            ), LogCategory::forClass(self::class));
        } else {
            $this->logger->error(sprintf(
                'Database error during "%s" on %s: (%d) %s',
                $operation,
                LogText::path($dbPath),
                $errorCode,
                $rawMessage,
            ), LogCategory::forClass(self::class));
        }

        // Delegate user-facing message to the shared helper
        return SqliteBusyRetry::formatUserError($errorCode, $rawMessage, $dbPath, $operation);
    }

    /**
     * The run a row holds, with its options read as this version names them. See
     * {@see SavedTaskOptions::job()}.
     *
     * @param array<string, mixed> $row
     * @return Result<TaskJob>
     */
    private function readJob(array $row, string $context): Result
    {
        $decoded = TaskJob::fromRow($row)->log($this->resultHandler, $context);
        if ($decoded->isFailure()) {
            return $decoded;
        }

        /** @var Result<TaskJob> */
        return Result::successWithObject(SavedTaskOptions::job($decoded->getValue(), $this->taskRegistry), 'Run read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
