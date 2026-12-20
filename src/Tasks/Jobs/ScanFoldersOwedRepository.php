<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Files\SameFileOnDisk;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Scanner\OwedFolder;
use App\Library\Scanner\QueuedWatchFolders;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\SavedTaskOptions;
use App\Tasks\Execution\Support\TaskRunEventRecorder;
use App\Tasks\Execution\TaskRegistry;

/**
 * The folders a scan owes, `scan_owed_folders`, which every source of a scan appends to and the
 * running scan drains.
 *
 * A scan launch that has to wait adds its folders to the queued scan of the same kind, so a burst
 * of imports, folder changes, and presses behind a running scan leaves one waiting scan. That
 * queued job holds no paths of its own: each folder is a row that names the job, and the job's
 * readers see the rows as its target paths through {@see TaskJobRepository::TARGET_PATHS_COLUMN}.
 * The worker that starts the job takes the rows into the job, {@see takeForRun()}. A running
 * plain scan reads the rows of the waiting plain scans inside its folders, {@see foldersWithin()},
 * walks them, and ends the rows it read once the walk returned, {@see takeWalked()}, ending a
 * waiting scan left with none in the same transaction. Every write of a row takes the next number
 * of the table's sequence, so the take ends only the rows no write touched after the read, and a
 * folder asked for again while the walk ran waits for its own scan. See docs/TASK_ENGINE.md "One
 * waiting scan of each kind" and docs/LIBRARY_SCAN_CONTRACT.md "A full scan takes in the folders
 * that changed while it ran".
 */
class ScanFoldersOwedRepository
{
    /**
     * The options a queued scan may carry and still be taken in by a running scan. They say where
     * and within what limits a scan runs, never what it reads. The files a watcher's events named
     * are taken in with their folders, and the running scan reads them as the waiting scan would.
     *
     * @var list<string>
     */
    private const array INTAKE_NEUTRAL_OPTIONS = ['run_all', 'library_ids', 'memory_limit_mb', 'run_time_limit_seconds', TaskJob::WATCHED_FILES_OPTION, TaskJob::OWED_FOLDERS_OPTION, TaskJob::SCAN_REQUESTS_OPTION];

    /** How often a step that compares spellings asks the disk again about rows written while it asked. */
    private const int SPELLING_ATTEMPTS = 3;

    /** What {@see holdInside()} did: moved the folders, found none, or found the job claimed by a worker. */
    private const int HELD = 1;
    private const int NOTHING_TO_HOLD = 0;
    private const int LEFT_THE_QUEUE = -1;

    /** The name of the table's sequence in `scan_owed_sequences`. */
    private const string SEQUENCE = 'scan_owed_folders';

    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $runner;
    private readonly SqliteTransactionRunner $transactions;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly LoggerInterface $logger,
        private readonly TaskRegistry $taskRegistry,
        private readonly ResultHandler $resultHandler,
        private readonly SameFileOnDisk $sameFile,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->runner = $sqliteRunnerFactory->createStatementRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Adds the folders of a launch the app makes by itself to the plain scan waiting in the queue,
     * and returns that job, or 0 when none waits and the caller launches. A scan Sonarr queued takes
     * the folders in as one the watcher queued does.
     *
     * `$watchedFiles` are the files the watcher's events named, which the job adds to its own.
     * `$feedItemIds` are the ids each media server's change gave the folders, which the job adds to
     * its own {@see TaskJob::FEED_ITEM_IDS_OPTION}.
     *
     * @param list<string> $paths
     * @param list<string> $watchedFiles
     * @param array<string, array<string, list<string>>> $feedItemIds by connection key and then by title folder
     * @return Result<int>
     */
    public function addAutomaticFolders(array $paths, string $source = TaskQueueRepository::WATCH_TRIGGER, array $watchedFiles = [], array $feedItemIds = []): Result
    {
        $options = ['scan_gates' => 'scan'];
        if ($watchedFiles !== []) {
            $options[TaskJob::WATCHED_FILES_OPTION] = array_values($watchedFiles);
        }
        if ($feedItemIds !== []) {
            $options[TaskJob::FEED_ITEM_IDS_OPTION] = TaskJob::feedItemIdsOption($feedItemIds);
        }
        $joined = $this->addToWaitingScan(new QueuedScanJoin(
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
     * Adds a scan launch's folders to the oldest scan of the same kind waiting in the queue, so a
     * burst of launches leaves one waiting scan. A `jobId` of 0 means none took them.
     *
     * A job whose scope holds every folder takes the launch in unchanged, and a scan of every library
     * holds every folder inside a library. A waiting scan whose folders wait in this table takes the
     * new ones, where a folder covers the folders inside it, and a folder it holds already is written
     * again, so a running scan that read it before keeps it for this scan. A job that holds folders
     * of its own, which a schedule, a retry, or a Run for Real queued, takes the launch in only when
     * it covers every folder, because its record names that run.
     *
     * @return Result<JoinedScan>
     */
    public function addToWaitingScan(QueuedScanJoin $join): Result
    {
        return $this->joinOrQueue($join, null);
    }

    /**
     * {@see addToWaitingScan()}, and when no waiting scan takes the launch in, queues its scan with
     * `$queue` and moves the scan's folders into this table, all inside one write transaction, so two
     * launches of one kind that find no waiting scan at the same moment leave one: the second waits for
     * the first's transaction and then joins the scan it queued. The answer's `queued` says that
     * `$queue` made the job.
     *
     * @param \Closure(): Result<int> $queue creates the launch's job and answers its ID
     * @return Result<JoinedScan>
     */
    public function findOrQueueWaitingScan(QueuedScanJoin $join, \Closure $queue): Result
    {
        return $this->joinOrQueue($join, $queue);
    }

    /**
     * @param (\Closure(): Result<int>)|null $queue
     * @return Result<JoinedScan>
     */
    private function joinOrQueue(QueuedScanJoin $join, ?\Closure $queue): Result
    {
        $incoming = self::normalized($join->paths);
        if ($incoming === [] || trim($join->taskKey) === '') {
            if ($queue === null) {
                return Result::successWithObject(new JoinedScan(), 'Scan join skipped (no paths).', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }
            $made = $queue();

            return $made->isFailureOrNoOp() ? $made : Result::successWithObject(new JoinedScan($made->getValue(), queued: true), 'Queued a scan of its own.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->withSpellings(
            function (SpellingAnswers $sameFile) use ($join, $incoming): Result {
                $queued = $this->queuedScansToJoin($join, 'addToWaitingScan(read)');
                foreach ($queued->isSuccess() ? $queued->getValue() : [] as [$job]) {
                    self::plan($job->targetPaths, $incoming, $sameFile);
                }

                return $queued;
            },
            fn(SpellingAnswers $sameFile): Result => $this->joinInto($join, $incoming, $sameFile, $queue),
            Result::successWithObject(new JoinedScan(), 'Scan join skipped (paths kept changing).', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class)),
        );
    }

    /**
     * Moves the folders of a scan just queued out of its own target paths into this table, so later
     * launches of its kind add theirs to it, and marks it {@see TaskJob::OWED_FOLDERS_OPTION}. A job
     * that left the queue meanwhile keeps its folders, because a worker runs it already.
     *
     * @return Result<bool> whether the job's folders moved
     */
    public function holdFoldersOf(int $jobId, string $source): Result
    {
        $moved = false;
        $rollbackOutcome = null;
        $committed = $this->transactions->runImmediate(
            function () use ($jobId, $source, &$moved, &$rollbackOutcome): bool {
                $held = $this->holdInside($jobId, $source);
                if ($held->isFailure() || $held->getValue() === self::LEFT_THE_QUEUE) {
                    $rollbackOutcome = $held->isFailure() ? $held : Result::successWithBool(false, 'The scan left the queue before its folders moved.', LogLevel::Debug);

                    return false;
                }
                $moved = $held->getValue() === self::HELD;

                return true;
            },
            'holdFoldersOf',
        );
        if ($rollbackOutcome !== null) {
            return $rollbackOutcome;
        }
        if ($committed === false) {
            return Result::databaseFailure('Could not move the folders of queued scan #' . $jobId . ' into the folders scans owe: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithBool($moved, $moved ? 'The folders of queued scan #' . $jobId . ' wait in the folders scans owe.' : 'Queued scan #' . $jobId . ' named no folder.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Moves the folders of queued job `$jobId` into this table inside the caller's write transaction.
     *
     * @return Result<int> {@see self::HELD} when the folders moved, {@see self::NOTHING_TO_HOLD} when the job named
     *                     none, and {@see self::LEFT_THE_QUEUE} when a worker claimed it first
     */
    private function holdInside(int $jobId, string $source): Result
    {
        $row = $this->runner->fetchOne(
            "SELECT target_paths_json FROM jobs WHERE id = :id AND status = 'queued'",
            [':id' => [$jobId, SQLITE3_INTEGER]],
            'holdFoldersOf(read)',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $value = $row->getValue();
        $paths = is_array($value) ? self::normalized(Cast::toStringList(Json::decodeArrayOrEmpty(RowCast::string($value['target_paths_json'] ?? '')))) : [];
        if ($paths === []) {
            return Result::successWithInt(self::NOTHING_TO_HOLD, 'The scan named no folder.', LogLevel::Debug);
        }
        $written = $this->writeRows($jobId, $paths, $source, []);
        if ($written->isFailure()) {
            return $written;
        }
        $marked = $this->runner->execute(
            "UPDATE jobs SET target_paths_json = '[]', options_json = json_set(options_json, '$." . TaskJob::OWED_FOLDERS_OPTION . "', json('true'))"
            . " WHERE id = :id AND status = 'queued' AND json_valid(options_json)",
            [':id' => [$jobId, SQLITE3_INTEGER]],
            'holdFoldersOf(mark)',
            LogCategory::forClass(self::class),
        );
        if ($marked->isFailure()) {
            return $marked;
        }

        return Result::successWithInt($marked->getValue() === 1 ? self::HELD : self::LEFT_THE_QUEUE, 'Held the folders of the scan.', LogLevel::Debug);
    }

    /**
     * Takes the folders owed to job `$jobId` into its own target paths, as its worker starts it, so
     * the run's record names what it scans and later launches queue a scan of their own. Two
     * spellings of one folder and a folder inside another become one. The job is no longer
     * {@see TaskJob::OWED_FOLDERS_OPTION}.
     *
     * @return Result<int|null> the folders taken, 0 when the job waited for folders and none is left,
     *                          and null when the job keeps target paths of its own
     */
    public function takeForRun(int $jobId): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT folder FROM scan_owed_folders WHERE job_id = :id ORDER BY id',
            [':id' => [$jobId, SQLITE3_INTEGER]],
            'takeForRun(read)',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $folders = array_map(static fn(array $row): string => RowCast::string($row['folder'] ?? null), $rows->getValue());
        $marker = $this->runner->fetchOne(
            "SELECT 1 AS marked FROM jobs WHERE id = :id AND json_valid(options_json) AND json_extract(options_json, '$." . TaskJob::OWED_FOLDERS_OPTION . "') = 1",
            [':id' => [$jobId, SQLITE3_INTEGER]],
            'takeForRun(marker)',
            LogCategory::forClass(self::class),
        );
        if ($marker->isFailure()) {
            return $marker;
        }
        if ($folders === []) {
            return Result::successWithNullableInt(is_array($marker->getValue()) ? 0 : null, 'Job #' . $jobId . ' waited for no folders.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $merged = self::merge([], $folders, new SpellingAnswers($this->sameFile->key(...), $this->sameFile->isOne(...)));
        $pathsJson = Json::encodeStored($merged);
        if ($pathsJson === null) {
            return Result::invalidJsonFailure('Could not encode jobs.target_paths_json as JSON: ' . json_last_error_msg());
        }

        $rollbackOutcome = null;
        $committed = $this->transactions->runImmediate(
            function () use ($jobId, $pathsJson, &$rollbackOutcome): bool {
                $updated = $this->runner->execute(
                    "UPDATE jobs SET target_paths_json = :paths, options_json = CASE WHEN json_valid(options_json) THEN json_remove(options_json, '$." . TaskJob::OWED_FOLDERS_OPTION . "') ELSE options_json END WHERE id = :id",
                    [':paths' => [$pathsJson, SQLITE3_TEXT], ':id' => [$jobId, SQLITE3_INTEGER]],
                    'takeForRun(job)',
                    LogCategory::forClass(self::class),
                );
                $deleted = $updated->isFailure() ? $updated : $this->runner->execute(
                    'DELETE FROM scan_owed_folders WHERE job_id = :id',
                    [':id' => [$jobId, SQLITE3_INTEGER]],
                    'takeForRun(rows)',
                    LogCategory::forClass(self::class),
                );
                if ($deleted->isFailure()) {
                    $rollbackOutcome = $deleted;

                    return false;
                }

                return true;
            },
            'takeForRun',
        );
        if ($rollbackOutcome !== null) {
            return $rollbackOutcome;
        }
        if ($committed === false) {
            return Result::databaseFailure('Could not take the folders owed to job #' . $jobId . ': ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithNullableInt(count($merged), 'Job #' . $jobId . ' took ' . count($merged) . ' owed folder(s).', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Writes the line of a waiting scan that ended at its start because a running library scan
     * had walked every folder it waited for.
     *
     * @return Result<int>
     */
    public function noteNothingLeft(int $jobId): Result
    {
        return $this->runner->execute(
            'UPDATE jobs SET latest_log_line = :line, percent = 100 WHERE id = :id',
            [':line' => ['A library scan that was already running scanned every folder this scan was waiting for.', SQLITE3_TEXT], ':id' => [$jobId, SQLITE3_INTEGER]],
            'noteNothingLeft',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The folders the waiting plain scans owe inside `$roots`, for the library scan `$byJobId` that
     * is running to walk, the files their watcher's events named there, and the rows read with the
     * number of each one's write. An empty `$roots` reads every folder, for a scan of every library.
     * It changes no folder, and it records on the running job the number of the last write it read,
     * {@see TaskJob::OWED_READ_OPTION}, so the task list shows as taken in only what the read saw.
     * {@see isTakenInByARunningScan()} says which scans it reads.
     *
     * @param list<string> $roots
     * @return Result<QueuedWatchFolders>
     */
    public function foldersWithin(array $roots, int $byJobId): Result
    {
        $seq = $this->lastWrite();
        if ($seq->isFailure()) {
            return $seq;
        }
        $readSeq = $seq->getValue();
        if ($byJobId > 0) {
            // Only the task list reads it, so a failed write changes no take.
            $this->runner->execute(
                "UPDATE jobs SET options_json = json_set(options_json, '$." . TaskJob::OWED_READ_OPTION . "', :seq) WHERE id = :id AND json_valid(options_json)",
                [':seq' => [$readSeq, SQLITE3_INTEGER], ':id' => [$byJobId, SQLITE3_INTEGER]],
                'foldersWithin(record)',
                LogCategory::forClass(self::class),
            )->log($this->resultHandler, __METHOD__);
        }

        $scanKey = $this->taskRegistry->scanKeyFor('scan');
        $rows = $this->runner->fetchAll(
            'SELECT o.id, o.job_id, o.folder, o.written_seq FROM scan_owed_folders o JOIN jobs j ON j.id = o.job_id'
            . " WHERE j.status = 'queued' AND j.task_key = :task_key AND j.schedule_id IS NULL AND o.written_seq <= :seq ORDER BY o.id",
            [':task_key' => [$scanKey, SQLITE3_TEXT], ':seq' => [$readSeq, SQLITE3_INTEGER]],
            'foldersWithin(rows)',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $jobIds = array_values(array_unique(array_map(static fn(array $row): int => RowCast::int($row['job_id'] ?? null), $rows->getValue())));
        $jobs = $this->jobsById($jobIds, 'foldersWithin(jobs)');
        if ($jobs->isFailure()) {
            return $jobs;
        }

        $sameFile = new SpellingAnswers($this->sameFile->key(...), $this->sameFile->isOne(...));
        $taken = [];
        $takenJobs = [];
        foreach ($rows->getValue() as $row) {
            $jobId = RowCast::int($row['job_id'] ?? null);
            $job = $jobs->getValue()[$jobId] ?? null;
            $folder = RowCast::string($row['folder'] ?? null);
            if ($job === null || !self::isTakenInByARunningScan($job, $scanKey) || !self::insideAnyRoot($folder, $roots, $sameFile)) {
                continue;
            }
            $taken[] = new OwedFolder(RowCast::int($row['id'] ?? null), $jobId, $folder, RowCast::int($row['written_seq'] ?? null));
            $takenJobs[$jobId] = true;
        }
        $files = [];
        $watched = $this->watchedFilesOfJobs(array_keys($takenJobs));
        if ($watched->isFailure()) {
            return $watched;
        }
        foreach ($watched->getValue() as $file) {
            if (self::insideAnyRoot($file, $roots, $sameFile)) {
                $files[$file] = true;
            }
        }

        /** @var Result<QueuedWatchFolders> */
        return Result::successWithObject(
            new QueuedWatchFolders(
                self::merge([], array_map(static fn(OwedFolder $folder): string => $folder->folder, $taken), $sameFile),
                $readSeq,
                array_map(strval(...), array_keys($files)),
                $taken,
            ),
            'Read ' . count($taken) . ' folder(s) waiting scans owe.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Ends each folder the read found that lies inside one of `$walked`, unless a write touched it
     * after the read, once the running library scan `$byJobId` walked it. A waiting scan left with
     * no folder ends completed, its line naming the running scan, in the same transaction. A folder
     * the walk did not cover keeps its row, and its scan runs afterwards.
     *
     * @param list<string> $walked
     * @return Result<OwedFolderTake>
     */
    public function takeWalked(QueuedWatchFolders $read, array $walked, int $byJobId): Result
    {
        $taskKey = $this->taskRegistry->scanKeyFor('scan');
        $sameFile = new SpellingAnswers($this->sameFile->key(...), $this->sameFile->isOne(...));
        $inside = $walked === [] ? [] : array_values(array_filter($read->rows, static fn(OwedFolder $folder): bool => self::insideAnyRoot($folder->folder, $walked, $sameFile)));
        if ($inside === []) {
            return Result::successWithObject(new OwedFolderTake([], [], 0, $taskKey), 'No walked folder to take.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $line = $byJobId > 0
            ? 'Scanned by the library scan that was already running, #' . $byJobId . '.'
            : 'Scanned by the library scan that was already running.';

        $taken = [];
        $ended = [];
        $askedAgain = 0;
        $rollbackOutcome = null;
        $committed = $this->transactions->runImmediate(
            function () use ($inside, $line, &$taken, &$ended, &$askedAgain, &$rollbackOutcome): bool {
                $jobIds = [];
                $takenOf = [];
                foreach ($inside as $folder) {
                    $deleted = $this->runner->execute(
                        'DELETE FROM scan_owed_folders WHERE id = :id AND written_seq = :seq',
                        [':id' => [$folder->id, SQLITE3_INTEGER], ':seq' => [$folder->writtenSeq, SQLITE3_INTEGER]],
                        'takeWalked(row)',
                        LogCategory::forClass(self::class),
                    );
                    if ($deleted->isFailure()) {
                        $rollbackOutcome = $deleted;

                        return false;
                    }
                    if ($deleted->getValue() === 1) {
                        $taken[] = $folder->folder;
                        $takenOf[$folder->jobId][] = $folder->folder;
                    } else {
                        $askedAgain++;
                    }
                    $jobIds[$folder->jobId] = true;
                }
                foreach (array_keys($jobIds) as $jobId) {
                    // A waiting scan the take ends keeps the folders scanned for it in its record, as a run's record names what it scanned.
                    $paths = Json::encodeValue($takenOf[$jobId] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?? '[]';
                    $end = $this->runner->execute(
                        'UPDATE jobs SET status = :completed, percent = 100, latest_log_line = :line, finished_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP,'
                        . " target_paths_json = CASE WHEN target_paths_json = '[]' THEN :paths ELSE target_paths_json END"
                        . " WHERE id = :id AND status = 'queued' AND NOT EXISTS (SELECT 1 FROM scan_owed_folders WHERE job_id = :id)",
                        [
                            ':completed' => [JobLifecycle::Completed->value, SQLITE3_TEXT],
                            ':line'      => [$line, SQLITE3_TEXT],
                            ':paths'     => [$paths, SQLITE3_TEXT],
                            ':id'        => [$jobId, SQLITE3_INTEGER],
                        ],
                        'takeWalked(end)',
                        LogCategory::forClass(self::class),
                    );
                    if ($end->isFailure()) {
                        $rollbackOutcome = $end;

                        return false;
                    }
                    if ($end->getValue() === 1) {
                        $ended[] = $jobId;
                    }
                }

                return true;
            },
            'takeWalked',
        );
        if ($rollbackOutcome !== null) {
            return $rollbackOutcome;
        }
        if ($committed === false) {
            return Result::databaseFailure('Could not take the walked folders out of the waiting scans: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        /** @var Result<OwedFolderTake> */
        return Result::successWithObject(
            new OwedFolderTake(self::merge([], $taken, $sameFile), $ended, $askedAgain, $taskKey),
            'Took ' . count($taken) . ' folder(s) waiting scans owed.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The number of the last write to each queued job's owed folders, by job id, which the task list
     * compares with a running scan's {@see TaskJob::owedReadSeq()}.
     *
     * @param list<int> $jobIds
     * @return Result<array<int, int>>
     */
    public function lastWritesOf(array $jobIds): Result
    {
        $jobIds = array_values(array_filter($jobIds, static fn(int $id): bool => $id > 0));
        if ($jobIds === []) {
            return Result::successWithArray([], 'No waiting scan asked for.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $in = SqlFragment::inList('job_id', $jobIds, new SqlPlaceholderAllocator());
        $rows = $this->runner->fetchAll(
            'SELECT job_id, MAX(written_seq) AS last_write FROM scan_owed_folders WHERE ' . $in->sql . ' GROUP BY job_id',
            $in->bindings,
            'lastWritesOf',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $writes = [];
        foreach ($rows->getValue() as $row) {
            $writes[RowCast::int($row['job_id'] ?? null)] = RowCast::int($row['last_write'] ?? null);
        }

        return Result::successWithArray($writes, 'Read the last writes of the waiting scans.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether a running scan that does what a plain scan does may take in this queued job: a plain
     * scan the app started by itself, whose folders wait in the folders scans owe, whose delayed
     * start has come. A person's scan keeps its own run, because `MissingFilesGuard` judges a
     * person's scan apart. A schedule's run, a retry, and a Run for Real keep theirs, because their
     * records name them.
     */
    public static function isTakenInByARunningScan(TaskJob $job, string $plainScanKey): bool
    {
        if ($job->status !== 'queued' || $plainScanKey === '' || $job->taskKey !== $plainScanKey || $job->targetPaths === []
            || !$job->holdsOwedFolders()
            || $job->plan() !== [] || $job->retryOfJobId !== null || $job->realRunOfJobId !== null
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

    /**
     * One attempt of {@see addToWaitingScan()}, with what the disk answered about the folders'
     * spellings, which queues the launch's own scan with `$queue` when none takes it in.
     *
     * @param list<string> $incoming
     * @param (\Closure(): Result<int>)|null $queue
     * @return Result<JoinedScan>
     */
    private function joinInto(QueuedScanJoin $join, array $incoming, SpellingAnswers $sameFile, ?\Closure $queue = null): Result
    {
        $joined = new JoinedScan();
        $rollbackOutcome = null;

        $committed = $this->transactions->runImmediate(
            function () use ($join, $incoming, $sameFile, $queue, &$joined, &$rollbackOutcome): bool {
                // A waiting scan that was canceled or failed keeps the folders it waited for in
                // its own record, and its rows go.
                $kept = $this->runner->execute(
                    "UPDATE jobs SET target_paths_json = (SELECT json_group_array(folder) FROM (SELECT o.folder FROM scan_owed_folders o WHERE o.job_id = jobs.id ORDER BY o.id))
                      WHERE finished_at IS NOT NULL AND target_paths_json = '[]' AND id IN (SELECT job_id FROM scan_owed_folders)",
                    [],
                    'addToWaitingScan(keep)',
                    LogCategory::forClass(self::class),
                );
                $forget = $kept->isFailure() ? $kept : $this->runner->execute(
                    // Read from the folders that wait, each job by its key, so the cost follows them and
                    // not every run Tabularr keeps a record of.
                    'DELETE FROM scan_owed_folders WHERE NOT EXISTS (SELECT 1 FROM jobs j WHERE j.id = scan_owed_folders.job_id AND j.finished_at IS NULL)',
                    [],
                    'addToWaitingScan(forget)',
                    LogCategory::forClass(self::class),
                );
                if ($forget->isFailure()) {
                    $rollbackOutcome = $forget;

                    return false;
                }
                $queued = $this->queuedScansToJoin($join, 'addToWaitingScan(select)');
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
                    $plan = $coversEverything ? new FolderPlan([], [], []) : self::plan($job->targetPaths, $incoming, $sameFile);
                    if ($sameFile->missed()) {
                        $rollbackOutcome = Result::successWithObject(new JoinedScan(), 'A folder was queued under another spelling.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));

                        return false;
                    }
                    $grew = $plan->added !== [];
                    if (($grew || $plan->replaced !== []) && !$growable) {
                        continue;
                    }

                    $update = $this->joinUpdate($job->id, $join, TaskJob::watchedFilesOf($join->options), self::joinedFeedItemIds($job, $join));
                    if ($update->isFailure()) {
                        $rollbackOutcome = $update;

                        return false;
                    }
                    if ($update->getValue() !== 1) {
                        continue;
                    }
                    if ($growable) {
                        $written = $this->applyPlan($job->id, $plan, $join->source);
                        if ($written->isFailure()) {
                            $rollbackOutcome = $written;

                            return false;
                        }
                    }
                    // The same comparison as the join's write of `not_before`.
                    $joined = new JoinedScan($job->id, $grew, $join->notBefore !== '' && strcmp($job->notBefore ?? '', $join->notBefore) < 0);

                    return true;
                }
                if ($queue === null) {
                    return true;
                }
                // No waiting scan took the launch in, so it queues its own here, where a second launch
                // of its kind waits for this transaction and then joins it.
                $made = $queue();
                if ($made->isFailureOrNoOp()) {
                    $rollbackOutcome = $made;

                    return false;
                }
                $held = $this->holdInside($made->getValue(), $join->source);
                if ($held->isFailure()) {
                    $rollbackOutcome = $held;

                    return false;
                }
                $joined = new JoinedScan($made->getValue(), queued: true);

                return true;
            },
            'addToWaitingScan',
        );

        if ($rollbackOutcome !== null) {
            return $rollbackOutcome;
        }
        if ($committed === false) {
            return Result::databaseFailure('Could not add the folders to the waiting scan: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithObject(
            $joined,
            $joined->jobId > 0 ? 'Scan paths joined queued job #' . $joined->jobId . '.' : 'No queued scan of the same kind to join.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Writes what a join changes in the folders a waiting scan owes: the new folders, the folders a
     * new folder holds, which go, and the folders asked for again, which take the new write's number.
     *
     * @return Result<null>
     */
    private function applyPlan(int $jobId, FolderPlan $plan, string $source): Result
    {
        if ($plan->replaced !== []) {
            $in = SqlFragment::inList('folder', $plan->replaced, new SqlPlaceholderAllocator());
            $gone = $this->runner->execute(
                'DELETE FROM scan_owed_folders WHERE job_id = :id AND ' . $in->sql,
                [':id' => [$jobId, SQLITE3_INTEGER], ...$in->bindings],
                'addToWaitingScan(replaced)',
                LogCategory::forClass(self::class),
            );
            if ($gone->isFailure()) {
                return $gone;
            }
        }

        return $this->writeRows($jobId, $plan->added, $source, $plan->askedAgain);
    }

    /**
     * Writes `$added` as new folders of job `$jobId` and gives `$askedAgain`, folders it owes
     * already, the same write's number.
     *
     * @param list<string> $added
     * @param list<string> $askedAgain
     * @return Result<null>
     */
    private function writeRows(int $jobId, array $added, string $source, array $askedAgain): Result
    {
        if ($added === [] && $askedAgain === []) {
            /** @var Result<null> */
            return Result::success('No folder to write.', LogLevel::Debug);
        }
        $next = $this->runner->executeReturning(
            'UPDATE scan_owed_sequences SET value = value + 1 WHERE name = :name RETURNING value',
            [':name' => [self::SEQUENCE, SQLITE3_TEXT]],
            'scan folders owed (sequence)',
            LogCategory::forClass(self::class),
        );
        if ($next->isFailure()) {
            return $next;
        }
        $seq = RowCast::int($next->getValue()[0]['value'] ?? null);
        $now = DbClock::now();
        $source = trim($source) !== '' ? trim($source) : 'manual';
        foreach ($added as $folder) {
            $written = $this->runner->execute(
                'INSERT INTO scan_owed_folders (job_id, folder, source, written_seq, written_at) VALUES (:job_id, :folder, :source, :seq, :now)'
                . ' ON CONFLICT (job_id, folder) DO UPDATE SET written_seq = excluded.written_seq, written_at = excluded.written_at',
                [
                    ':job_id' => [$jobId, SQLITE3_INTEGER],
                    ':folder' => [$folder, SQLITE3_TEXT],
                    ':source' => [$source, SQLITE3_TEXT],
                    ':seq'    => [$seq, SQLITE3_INTEGER],
                    ':now'    => [$now, SQLITE3_TEXT],
                ],
                'scan folders owed (write)',
                LogCategory::forClass(self::class),
            );
            if ($written->isFailure()) {
                return $written;
            }
        }
        if ($askedAgain !== []) {
            $in = SqlFragment::inList('folder', $askedAgain, new SqlPlaceholderAllocator());
            $touched = $this->runner->execute(
                'UPDATE scan_owed_folders SET written_seq = :seq, written_at = :now WHERE job_id = :job_id AND ' . $in->sql,
                [':seq' => [$seq, SQLITE3_INTEGER], ':now' => [$now, SQLITE3_TEXT], ':job_id' => [$jobId, SQLITE3_INTEGER], ...$in->bindings],
                'scan folders owed (asked again)',
                LogCategory::forClass(self::class),
            );
            if ($touched->isFailure()) {
                return $touched;
            }
        }

        /** @var Result<null> */
        return Result::success('Wrote the folders scans owe.', LogLevel::Debug);
    }

    /**
     * Writes a join to its job's row: the files the launch's watcher events named, the ids its
     * changes gave the folders, the launch's source among the scan's requests, and a delayed start.
     * The job vouches for its files only while every launch in it did.
     *
     * The files are added to the job's own in SQLite, after them and each once, so the list the job
     * holds is never decoded here. A waiting scan behind a long scan can hold the files of every
     * folder change for hours, and this runs in the background runner, whose memory must not grow
     * with that list.
     *
     * @param list<string> $watchedFiles the files the launch names, which the job adds to its own
     * @param list<array{string, string, list<string>}> $feedItemIds the job's ids with the launch's, or none to keep the job's
     * @return Result<int> the rows changed, 0 when the job has left the queue
     */
    private function joinUpdate(int $jobId, QueuedScanJoin $join, array $watchedFiles = [], array $feedItemIds = []): Result
    {
        // Every change of the options is one json_set over the stored options, and options that
        // are not valid JSON are left as they are.
        $source = preg_match('/^[A-Za-z0-9_.-]+$/', trim($join->source)) === 1 ? trim($join->source) : 'manual';
        $requests = "'$." . TaskJob::SCAN_REQUESTS_OPTION . '."' . $source . "\"'";
        $options = 'json_set(options_json, ' . $requests . ', COALESCE(json_extract(options_json, ' . $requests . '), 0) + 1)';
        $sets = ['updated_at = CURRENT_TIMESTAMP'];
        $params = [
            ':id'     => [$jobId, SQLITE3_INTEGER],
            ':status' => ['queued', SQLITE3_TEXT],
        ];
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
        $sets[] = 'options_json = CASE WHEN json_valid(options_json) THEN ' . $options . ' ELSE options_json END';
        if (!$join->handsOver) {
            $sets[] = 'writer_handover = 0';
        }
        if ($join->notBefore !== '') {
            $sets[] = "not_before = CASE WHEN COALESCE(not_before, '') < :not_before THEN :not_before ELSE not_before END";
            $params[':not_before'] = [$join->notBefore, SQLITE3_TEXT];
        }

        /* sql-identifier: each SET clause is a literal from the list above, the source a checked token, with every value bound */
        return $this->runner->execute(
            'UPDATE jobs SET ' . implode(', ', $sets) . ' WHERE id = :id AND status = :status',
            $params,
            'addToWaitingScan(update)',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Each queued scan the launch may join, oldest first, with whether its folders wait in this
     * table and so may grow. A job of another kind of start, presets, or options is left out, and
     * so is one the caller's `mayJoin` refuses, one whose scope is a list of libraries, and one
     * that carries a plan.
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
        $rows = $this->runner->fetchAll(
            'SELECT ' . TaskJobRepository::LISTED_JOB_COLUMNS . ' FROM jobs'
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
            if ($job->plan() !== []
                || TaskRunEventRecorder::isStartedByPerson($job->origin) !== $join->byPerson
                || $this->kindSignature($job->taskKey, $job->options) !== $wantedKind
                || ($job->targetPaths === [] && !self::coversEverything($job))
                || ($join->mayJoin !== null && !($join->mayJoin)($job))) {
                continue;
            }
            $candidates[$job->id] = [$job, $job->holdsOwedFolders()];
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
     * @param non-empty-list<int> $jobIds
     * @return Result<array<int, list<int>>>
     */
    private function presetIdsOf(array $jobIds): Result
    {
        $in = SqlFragment::placeholders($jobIds, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
        /* sql-identifier: a run of named placeholders, one per bound job id */
        $rows = $this->runner->fetchAll(
            'SELECT job_id, source_preset_id FROM job_preset_snapshots WHERE job_id IN (' . $in->sql . ') ORDER BY job_id, position',
            $in->bindings,
            'addToWaitingScan(presets)',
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
     * read, the waiting scan's own bookkeeping leaves it, and a job that names no kind records its
     * task's own.
     *
     * @param array<string, mixed> $options
     */
    private function kindSignature(string $taskKey, array $options): string
    {
        unset(
            $options['run_all'],
            $options['library_ids'],
            $options[TaskJob::WATCHED_FILES_OPTION],
            $options[TaskJob::LEFT_OUT_LIBRARIES_OPTION],
            $options[TaskJob::FEED_ITEM_IDS_OPTION],
            $options[TaskJob::OWED_FOLDERS_OPTION],
            $options[TaskJob::SCAN_REQUESTS_OPTION],
            $options[TaskJob::OWED_READ_OPTION],
        );
        $gates = trim(Cast::toString($options['scan_gates'] ?? ''));
        $options['scan_gates'] = $gates !== '' ? $gates : ($this->taskRegistry->get($taskKey)?->getScanPreset() ?? '');

        return OptionsSignature::of($options);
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
        return $job->targetPaths === [] && !$job->holdsOwedFolders()
            && (Cast::toBool($job->options['run_all'] ?? false) || TaskDefinition::libraryIds($job->options['library_ids'] ?? null) === []);
    }

    /**
     * The queued jobs of `$jobIds` by id.
     *
     * @param list<int> $jobIds
     * @return Result<array<int, TaskJob>>
     */
    private function jobsById(array $jobIds, string $operation): Result
    {
        if ($jobIds === []) {
            return Result::successWithArray([], 'No job to read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $in = SqlFragment::placeholders($jobIds, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
        /* sql-identifier: a run of named placeholders, one per bound job id */
        $rows = $this->runner->fetchAll(
            'SELECT ' . TaskJobRepository::LISTED_JOB_COLUMNS . ' FROM jobs WHERE id IN (' . $in->sql . ')',
            $in->bindings,
            $operation,
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $jobs = [];
        foreach ($rows->getValue() as $row) {
            $decoded = $this->readJob($row, __METHOD__);
            if ($decoded->isSuccess()) {
                $jobs[$decoded->getValue()->id] = $decoded->getValue();
            }
        }

        return Result::successWithArray($jobs, 'Read the jobs.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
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
        $rows = $this->runner->fetchAll(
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

    /** @return Result<int> */
    private function lastWrite(): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT value FROM scan_owed_sequences WHERE name = :name',
            [':name' => [self::SEQUENCE, SQLITE3_TEXT]],
            'scan folders owed (last write)',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $value = $row->getValue();

        return Result::successWithInt(is_array($value) ? RowCast::int($value['value'] ?? null) : 0, 'Read the last write of the folders scans owe.', LogLevel::Debug);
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
     * What adding `$incoming` to the folders a waiting scan owes changes: the folders no owed folder
     * covers, the owed folders one of them holds, which it replaces, and the owed folders that cover
     * an incoming one, which are asked for again.
     *
     * @param list<string> $existing
     * @param list<string> $incoming
     */
    private static function plan(array $existing, array $incoming, SpellingAnswers $sameFile): FolderPlan
    {
        $kept = self::normalized($existing);
        $added = [];
        $replaced = [];
        $askedAgain = [];
        foreach ($incoming as $path) {
            $cover = null;
            foreach ([...$kept, ...$added] as $folder) {
                if ($sameFile->holds($folder, $path)) {
                    $cover = $folder;
                    break;
                }
            }
            if ($cover !== null) {
                if (in_array($cover, $kept, true)) {
                    $askedAgain[$cover] = true;
                }
                continue;
            }
            foreach ($kept as $index => $folder) {
                if ($sameFile->holds($path, $folder)) {
                    $replaced[] = $folder;
                    unset($kept[$index], $askedAgain[$folder]);
                }
            }
            foreach ($added as $index => $folder) {
                if ($sameFile->holds($path, $folder)) {
                    unset($added[$index]);
                }
            }
            $added[] = $path;
        }

        return new FolderPlan(array_values($added), $replaced, array_map(strval(...), array_keys($askedAgain)));
    }

    /**
     * Union of two folder lists: unique, and a folder drops any folder inside it. Order is
     * existing-then-incoming, minus the dropped folders.
     *
     * @param list<string> $existing
     * @param list<string> $incoming
     * @return list<string>
     */
    private static function merge(array $existing, array $incoming, SpellingAnswers $sameFile): array
    {
        $kept = [];
        foreach (self::normalized([...$existing, ...$incoming]) as $path) {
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
     * @param list<string> $paths
     * @return list<string>
     */
    private static function normalized(array $paths): array
    {
        $normalized = [];
        foreach ($paths as $path) {
            $path = PathNormalizer::normalize($path);
            if ($path !== '') {
                $normalized[] = $path;
            }
        }

        return array_values(array_unique($normalized));
    }

    /** @param list<string> $roots */
    private static function insideAnyRoot(string $path, array $roots, SpellingAnswers $sameFile): bool
    {
        return $roots === [] || array_any($roots, static fn(string $root): bool => $sameFile->holds($root, $path));
    }

    /**
     * The run a row holds, with its options read as this version names them, so a scan that waited
     * across an update joins and is taken in as one queued now is. See {@see SavedTaskOptions::job()}.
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
