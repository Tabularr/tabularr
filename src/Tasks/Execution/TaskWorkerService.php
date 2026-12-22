<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Config\Cli\RunEnvironment;
use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Loading\ConfigSettingsHydrator;
use App\Core\Cache\VersionedCache;
use App\Core\Database\Changes\SharedCountRefresher;
use App\Core\Database\ReplaceableDatabase;
use App\Core\Diagnostics\AppMemoryProbe;
use App\Core\Events\EventBuffer;
use App\Core\Events\EventFlusher;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Logging\TaskLogCapture;
use App\Core\Models\FailureCause;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Process\ProcessIdentity;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Library\FileUse\MediaCompletenessInspector;
use App\Library\FileUse\WriterHandoverRegistry;
use App\Library\Libraries\LibraryRepository;
use App\Realtime\Mercure\Events\TaskProgressEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\Presence\CachedMercurePresence;
use App\Tasks\Contracts\KeepsRunOutages;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\History\JobSettingsRepository;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Models\RunSettingSource;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Models\TaskTerminalVerdict;
use App\Tasks\Execution\Support\DesktopNotice;
use App\Tasks\Execution\Support\RunLogFile;
use App\Tasks\Execution\Support\TaskProgressReporterFactory;
use App\Tasks\Execution\Support\TaskRunEventRecorder;
use App\Tasks\Execution\Support\TaskTargetWait;
use App\Tasks\Jobs\RunFolderHold;
use App\Tasks\Jobs\ScanFoldersOwedRepository;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Logging\TaskLogRepository;
use App\Tasks\Plans\PlanReadInPagesInterface;
use App\Tasks\System\HeldFolderScans;

class TaskWorkerService
{
    public const string LOG_FINALIZED_MESSAGE = 'Task log finalized.';

    /**
     * The variables a run publishes to its own subprocesses for as long as it runs. They are
     * cleared when it ends, and a new worker starts with them blank.
     */
    public const array RUN_ENVIRONMENT = RunEnvironment::NAMES;
    public function __construct(
        private readonly TaskJobRepository           $taskJobRepository,
        private readonly TaskJobLifecycleRepository  $taskJobLifecycleRepository,
        private readonly TaskRegistry                $taskRegistry,
        private readonly ExecutableTaskFactory       $taskExecutableFactory,
        private readonly ResultHandler               $resultHandler,
        private readonly LoggerInterface             $logger,
        private readonly TaskProgressReporterFactory $taskProgressReporterFactory,
        private readonly QueuedJobGate               $queuedJobGate,
        private readonly CachedMercurePresence       $mercurePresence,
        private readonly Config                      $config,
        private readonly RunOptions                  $runOptions,
        private readonly WorkerMemoryLimit           $workerMemoryLimit,
        private readonly VersionedCache              $versionedCache,
        private readonly ConfigSettingsHydrator      $configSettingsHydrator,
        private readonly ReplaceableDatabase         $replaceableDatabase,
        private readonly LoggerFactory      $loggerFactory,
        private readonly TaskLogCapture     $taskLogCapture,
        private readonly TaskLogRepository  $taskLogRepository,
        private readonly WriterHandoverRegistry $writerHandoverRegistry,
        private readonly MediaCompletenessInspector $mediaCompletenessInspector,
        private readonly EventBuffer $eventBuffer,
        private readonly EventFlusher $eventFlusher,
        private readonly TaskRunEventRecorder $runEvents,
        private readonly TaskJobLifecycle $jobLifecycle,
        private readonly JobSettingsRepository $jobSettingsRepository,
        private readonly LibraryRepository $libraryRepository,
        private readonly \App\Tasks\Execution\TaskDeadline $deadline,
        private readonly TaskTargetWait $targetWait,
        private readonly TaskHandler $taskHandler,
        private readonly MercurePublisher $publisher,
        private readonly SharedCountRefresher $sharedCounts,
        private readonly RunWait $runWait,
        private readonly ScanFoldersOwedRepository $owedFolders,
        private readonly RunFolderHold $folderHold,
        private readonly HeldFolderScans $heldFolders,
    ) {}

    /** @return Result<null> */
    public function runJob(int $jobId): Result
    {
        // A job holds every path it names and the text of its plan, about 40 MB for a move of 50,000
        // files, and PHP's own limit can be 128 MB, so the worker takes its limit now and the run's own
        // limit once the job is read.
        $this->workerMemoryLimit->apply([]);

        $firstResult = null;
        $currentJobId = $jobId;
        $visited = [];
        $workerPid = function_exists('getmypid') ? (int) getmypid() : 0;

        while ($currentJobId > 0 && !isset($visited[$currentJobId])) {
            $visited[$currentJobId] = true;
            // Each run's peak is its own, because the worker may have run a scan before it.
            memory_reset_peak_usage();
            $result = $this->runSingleJob($currentJobId, $currentJobId === $jobId)->log($this->resultHandler, __METHOD__);
            if ($firstResult === null) {
                $firstResult = $result;
            }
            $this->logRunFinished($currentJobId, $result);
            // A run that asked for less memory asked for itself, and the queue is read after it.
            $this->workerMemoryLimit->apply([]);
            // The hub closes an idle keep-alive connection from its side, and a worker that holds
            // it leaves the socket in CLOSE-WAIT, as the worker of run #25 held two on 2026-11-27.
            $this->publisher->closeConnection();
            $this->mercurePresence->closeConnection();

            if (!$this->mayTakeAnotherRun($currentJobId)) {
                break;
            }

            // Keep this worker busy by chaining into the next eligible queued job, system or
            // user, rather than exiting and leaving the queue to stall. QueuedJobGate owns
            // eligibility, the parallel limit, the global cap and per-path exclusivity, so
            // it matches TaskHandler's launch gates.
            $claimed = $this->queuedJobGate->claimNextEligible($this->queuedJobGate->allTaskKeys(), $workerPid);
            if ($claimed === null) {
                break;
            }

            // A script job runs in a worker of its own, so a worker that ran one, or claimed
            // one, hands the claimed job to a fresh worker and exits. Each version of a script
            // then loads in a new process, and a fatal error in one ends only its own job.
            if ($this->isScriptJob($currentJobId) || $this->taskRegistry->isScript($claimed->taskKey)) {
                $this->taskHandler->startClaimed($claimed);
                break;
            }
            $currentJobId = $claimed->id;
        }

        return $firstResult ?? Result::success('No queued task runs.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Logs one run's end in the worker's own log, naming the run and its task, with the run's
     * peak PHP memory against its PHP memory limit. A worker takes the next run after its own, so this line
     * is written once per run rather than once when the worker exits, which would put the end
     * of the first run after every run the worker took.
     *
     * The peak is recorded on every run rather than only on failures, because knowing that a
     * task habitually peaks near its ceiling is what lets the ceiling be tuned before a run
     * dies of it, and a run the kernel kills for its memory never gets to log anything.
     *
     * @param Result<null> $result
     */
    private function logRunFinished(int $jobId, Result $result): void
    {
        $status = 'success';
        if ($result->isFailureOrNoOp()) {
            // getStatus() rather than isFailure(): the isFailureOrNoOp() narrowing to never
            // trips PHPStan's ImpossibleCheckType analysis of isFailure().
            $status = $result->getStatus() === ResultStatus::Failure ? 'failed' : 'noop';
        }
        $job = $this->taskJobRepository->getById($jobId)->log($this->resultHandler, __METHOD__);
        $taskKey = $job->isSuccess() ? $job->getValue()->taskKey : '';
        $label = $this->taskRegistry->get($taskKey)?->getLabel() ?? ($taskKey !== '' ? $taskKey : 'an unknown task');

        // The worker's own result is a success when the run reached its end with errors in its
        // files or connections, so the line names the status the run's row ended in, with the
        // sentence that says what went wrong.
        if ($job->isSuccess() && $job->getValue()->status === 'completed_with_errors') {
            $this->logger->info(sprintf(
                'Job #%d, %s, finished with errors. %s.',
                $jobId,
                LogText::name($label),
                rtrim($job->getValue()->errorMessage ?? $result->getMessage(), '.'),
            ), LogCategory::forClass(self::class));
        } else {
            $this->logger->info(sprintf(
                'Job #%d, %s, finished with status %s. %s.',
                $jobId,
                LogText::name($label),
                $status,
                rtrim($result->getMessage(), '.'),
            ), LogCategory::forClass(self::class));
        }
        // The peak is PHP's own memory, which its memory limit bounds. The process also holds the
        // PHP program, the SQLite page cache, and more, so the line says where the whole figure is.
        // The size formatter writes both figures, because PHP's own "768M" beside "74 MB" reads as
        // two kinds of unit, and "-1", a process with no limit, as a number.
        $sizes = new ByteFormatter();
        $limit = AppMemoryProbe::parseMemoryLimit((string) ini_get('memory_limit'));
        $this->logger->debug(sprintf(
            'Run #%d peaked at %s of PHP memory, %s. The whole process used more, which the memory panel shows.',
            $jobId,
            $sizes->formatRounded(memory_get_peak_usage(true)),
            $limit === null ? 'which no PHP memory limit bounds' : 'against its PHP memory limit of ' . $sizes->formatRounded($limit),
        ), LogCategory::forClass(self::class));
    }

    /**
     * Whether this worker may take another run after the run it just ran.
     *
     * Stop and the deadline duty signal the worker of a run that their own write found still
     * going, at any moment after that write. A worker drains the queue on one process, so it
     * takes another run only when its run holds no stop request and has ended in its row.
     * A run whose terminal write did not land still reads as going, and the signal meant for
     * it would end the next run too, so its worker leaves the row to the sweep of orphaned
     * runs and exits. The next drain of the queue starts the runs that wait.
     */
    private function mayTakeAnotherRun(int $jobId): bool
    {
        $stopAsked = $this->taskJobLifecycleRepository->isCancelRequested($jobId)->log($this->resultHandler, __METHOD__);
        if ($stopAsked->isFailure() || $stopAsked->getValue()) {
            return false;
        }
        $job = $this->taskJobRepository->getById($jobId)->log($this->resultHandler, __METHOD__);
        if (!$job->isSuccess()) {
            return false;
        }
        $status = JobLifecycle::tryFrom($job->getValue()->status);

        // A run that went back to the queue to wait has no worker in its row, so no signal can
        // be meant for this one.
        return ($status?->isTerminal() ?? false) || ($status === JobLifecycle::Queued && $job->getValue()->workerPid === null);
    }

    /** Whether the job ran a task a script declares, including one switched off since. */
    private function isScriptJob(int $jobId): bool
    {
        $job = $this->taskJobRepository->getById($jobId)->log($this->resultHandler, __METHOD__);

        return $job->isSuccess() && $this->taskRegistry->isScript($job->getValue()->taskKey);
    }

    /**
     * @param bool $ofCommandLine Whether the process was started for this run, so what its command
     *                            line says is meant for it. A run taken from the queue has its own.
     * @return Result<null>
     */
    private function runSingleJob(int $jobId, bool $ofCommandLine): Result
    {
        $this->logger->debug('Running task run #' . $jobId, LogCategory::forClass(self::class));

        // Run boundary. A long-lived worker chains jobs on one process, so the presence
        // singleton's TTL cache and metric counters are cleared before this job, and the
        // previous job's snapshot of whether a monitor or browser is open cannot leak in.
        $this->mercurePresence->resetForRun();

        // The same boundary, and the one that decides what this job can see. VersionedCache
        // memoizes the namespace version map for the life of a request, and a worker
        // draining the queue is one request that can last hours, so without this flush every
        // config.json and app_settings change made after the worker started is invisible to
        // every job it goes on to run, with no way back short of a restart. A web request
        // never hits that, because WebKernel flushes per request, and neither do the CLI
        // loops for the scheduler, the watcher, the library scan and the mediainfo lane
        // subprocesses. The queue drain is the one long-lived loop with no flush of its own.
        //
        // It fails without a word, which is what makes it expensive. Adding a library path while a
        // scan is running leaves LibraryRegistry on the pre-add snapshot, so files under the
        // new path match no library: media_type "unknown", an empty title path, and so an
        // empty changed-title ledger. Every one of those files is filed under a single
        // nameless media_title, and Servarr and all three media-server phases skip
        // themselves because nothing changed in the scan, while the scan reports success.
        //
        // hydrate() runs before beginRun(): it refreshes Config from the possibly reloaded
        // config.json document and the app_settings rows, and beginRun() rebuilds the
        // per-run option tiers on top of those fresh values.
        $this->versionedCache->beginRequest();
        // This runs before the hydrator reads app_settings, because a restore may have
        // replaced the database those settings live in since the previous job in this drain.
        // A drain runs for hours, and reopening here is what stops the rest of it writing
        // its results into the file the restore left behind.
        $this->replaceableDatabase->reopenIfReplaced();
        $this->configSettingsHydrator->hydrate($this->config)->log($this->resultHandler, __METHOD__);

        // The same boundary for the same reason. RunOptions is a singleton and
        // setScriptDefaults() writes only the keys it is handed, so without this the flags,
        // task options and target paths of the previous job survive into any job that does
        // not name them. It rebuilds the per-run state from config.json's defaults, and from the
        // command line only for the run this process was started for, and each task layers its own
        // options on top below.
        $this->runOptions->beginRun(ofCommandLine: $ofCommandLine);

        $jobResult = $this->taskJobRepository->getById($jobId)->log($this->resultHandler, __METHOD__);
        if ($jobResult->isFailure()) {
            return Result::commandFailure(ReaderMessage::of($jobResult))->withCause($jobResult);
        }
        /** @var \App\Tasks\Jobs\TaskJob $job */
        $job = $jobResult->getValue();
        $jobTargetPaths = $job->targetPaths;
        $jobPrimaryPath = $jobTargetPaths[0] ?? null;

        $taskKey = $job->taskKey;
        putenv('TASK_JOB_ID=' . $jobId);

        // From here to the `finally` below, this process's log lines go to
        // <log dir>/<handle>.log rather than the worker's own file. The worker is spawned
        // before any job is picked, so its boot-time log name is the worker's rather than
        // the task's. Without this redirection a task's own log file holds only the lines of
        // the lane children it spawned, which inherit TASK_HANDLE and resolve the right file
        // at boot, and none of the parent's own work. See ProcessLogRouter.
        //
        // The scope is closed on every path. This process drains job after job for hours, so
        // a redirection that outlived its job would file the next job's output under the
        // previous job's name, which is why one try and finally wraps the whole remainder
        // rather than a close before each return.
        $definition = $this->taskRegistry->get($taskKey);
        $handle = $definition?->handle() ?? $taskKey;
        $this->logger->debug('Task run #' . $jobId . ' task_key=' . $taskKey . ': routing task log to ' . $handle . '.log', LogCategory::forClass(self::class));
        $writesLogFile = $definition === null || RunLogFile::isWritten($definition, $job->options, $this->runOptions);
        $taskLogScope = $this->loggerFactory->beginTaskLogScope($handle, $writesLogFile);

        $claimed = false;
        try {
            // A run that ended, that another worker already runs, or that the sweep of orphaned
            // runs queued again because its launcher stopped first, is not this worker's to run.
            // Two workers may have been started for one claim, or a person may start
            // `bin/task-worker.php` with the id of a run that is going, and the first to get
            // here runs it. The claim comes before anything is written about the run, so the
            // other worker leaves no start on the Events page, does not end a run it does not
            // run, and adds nothing to that run's log.
            $running = $this->taskJobLifecycleRepository->markClaimedRunning($jobId)->log($this->resultHandler, __METHOD__);
            if ($running->isSuccess() && $running->getValue() === 0) {
                return Result::noOp('Task run #' . $jobId . ' was no longer waiting for a worker when its worker started.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
            }
            $claimed = true;
            // A waiting scan whose folders wait in scan_owed_folders takes them now, so its record
            // names what it scans and later launches queue a scan of their own. One whose folders
            // a running scan walked meanwhile has none left and ends.
            // A failed read leaves the run on the folders its row showed when it was read above.
            $owed = $this->owedFolders->takeForRun($jobId)->log($this->resultHandler, __METHOD__);
            if ($owed->isSuccess() && $owed->getValue() === 0) {
                $this->taskJobLifecycleRepository->markFinished($jobId, 'completed')->log($this->resultHandler, __METHOD__);
                $this->owedFolders->noteNothingLeft($jobId)->log($this->resultHandler, __METHOD__);

                return Result::noOp('Task run #' . $jobId . ' had no folder left to scan.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
            }
            if ($owed->isSuccess() && $owed->getValue() !== null) {
                $reread = $this->taskJobRepository->getById($jobId)->log($this->resultHandler, __METHOD__);
                if ($reread->isSuccess()) {
                    $job = $reread->getValue();
                    $jobTargetPaths = $job->targetPaths;
                    $jobPrimaryPath = $jobTargetPaths[0] ?? null;
                }
            }
            // A run that waited and looks again has started before, and its row kept the time.
            $this->runWait->beginRun($job->startedAt !== null);
            $this->deadline->bindJob($jobId, $this->taskJobLifecycleRepository, $this->resultHandler);
            // Logged while the run's scopes are open, so a failure is in the run's saved log and is
            // an event of the run, and a run that writes no log file adds nothing to Tabularr's log.
            return $this->executeJob($jobId, $job, $taskKey, $jobTargetPaths, $jobPrimaryPath)->log($this->resultHandler, __METHOD__);
        } finally {
            // The same boundary for the same reason: the run environment is process-scoped
            // state, and every return path passes through this one clear.
            $this->deadline->releaseJob();
            // However the run ended, the folders it held are read by a library scan now when one left them.
            if ($this->folderHold->jobId() === $jobId) {
                $this->folderHold->end();
                $this->heldFolders->settle($jobId);
            }
            if (!$writesLogFile) {
                // The saved log and the events hold everything this run says, so a fault that keeps
                // them from being stored is Tabularr's own, and a log file takes it.
                $taskLogScope->close();
            }
            if ($claimed) {
                $this->flushJobLog($jobId);
            } else {
                $this->taskLogCapture->resetJobBuffer();
            }
            $this->eventBuffer->endJobScope();
            $this->eventFlusher->flush();
            $this->logger->info(self::LOG_FINALIZED_MESSAGE, LogCategory::forClass(self::class));
            $this->jobLifecycle->endLiveLog($jobId);
            $this->taskLogCapture->resetJobBuffer();
            $this->clearRunEnvironment();
            $taskLogScope->close();
        }
    }

    /**
     * Persist this job's captured job-level log to `runtime.job_logs`.
     *
     * It is the only flush a system task gets. The other one lives in
     * {@see \App\Tasks\Cli\BatchTaskFinalizer::finalize()}, reached only through the batch
     * pipeline, so without this flush a library scan fills the capture buffer for its whole
     * run and throws it away at process exit. The scan writes `[Enrichment]` lines into that
     * buffer to survive log rotation, so losing it loses data, and it is also what leaves
     * the dashboard's Logs button dead for every scan: the button is gated on a `job_logs`
     * row existing, and no scan has one. Writing the row is the whole fix, because the gate
     * is data-driven.
     *
     * It appends, and must not go back to `writeJobLog()`. A batch job is flushed twice: the
     * finalizer drains the buffer, and the capture sink stays live, so the finalizer's
     * closing debug line, this worker's terminal bookkeeping and any warning in between all
     * land in the emptied buffer and arrive here as a second, much smaller payload for the
     * same job. `writeJobLog()` replaces, so that footer would overwrite the batch job's
     * whole captured log. Those trailing lines are the job's last words, in order, which is
     * what an append preserves.
     *
     * It sits in the `finally` rather than beside the terminal-status write, because a scan
     * that failed or was canceled is the one whose log someone wants.
     */
    private function flushJobLog(int $jobId): void
    {
        try {
            $jobLog = $this->taskLogCapture->flushJobLogBuffer($jobId);
            if ($jobLog !== null) {
                $this->taskLogRepository->appendJobLog($jobId, $jobLog);
            }
        } catch (\Throwable $e) {
            // Adapter boundary: a log that cannot be persisted must not turn a finished job
            // into a failed one.
            $this->logger->warning('Failed to write the task log for run #' . $jobId . ': ' . $e->getMessage(), LogCategory::forClass(self::class));
        } finally {
            // The write above logs its own line while the capture sink is still live, so it
            // would land back in the buffer just emptied and be inherited by the next job
            // this worker drains. Nothing logged after the flush belongs to any job's log.
            $this->taskLogCapture->resetJobBuffer();
        }
    }

    /**
     * Run one job whose row has already been loaded, with the task log routed and the
     * run environment cleared by {@see runSingleJob()}'s `finally`.
     *
     * @param list<string> $jobTargetPaths
     * @return Result<null>
     */
    private function executeJob(
        int $jobId,
        TaskJob $job,
        string $taskKey,
        array $jobTargetPaths,
        ?string $jobPrimaryPath,
    ): Result {
        $this->eventBuffer->beginJobScope($jobId);
        $this->logger->debug('Task run #' . $jobId . ' task_key=' . $taskKey . ' paths=' . count($jobTargetPaths), LogCategory::forClass(self::class));

        $definition = $this->taskRegistry->get($taskKey);
        if ($definition === null) {
            $reason = $this->taskRegistry->retiredRefusal($taskKey) ?? $this->taskRegistry->scriptLaunchRefusal($taskKey) ?? 'Unknown task key: ' . $taskKey;
            $this->taskJobLifecycleRepository->markFinished($jobId, 'failed', $reason)->log($this->resultHandler, __METHOD__);
            return Result::invalidArgumentFailure($reason, LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }

        $factoryResult = $this->taskExecutableFactory->create($taskKey)->log($this->resultHandler, __METHOD__);
        if ($factoryResult->isFailure()) {
            $this->taskJobLifecycleRepository->markFinished($jobId, 'failed', ReaderMessage::of($factoryResult))->log($this->resultHandler, __METHOD__);
            $this->runEvents->finished($job->id, $job->origin, $definition, JobLifecycle::Failed->value, ReaderMessage::of($factoryResult), null);
            return Result::commandFailure(ReaderMessage::of($factoryResult))->withCause($factoryResult);
        }

        $task = $factoryResult->getValue()['task'] ?? null;
        if (!$task instanceof \App\Tasks\Execution\Contracts\ExecutableTask) {
            $this->taskJobLifecycleRepository->markFinished($jobId, 'failed', 'Executable instance is invalid.')->log($this->resultHandler, __METHOD__);
            $this->runEvents->finished(
                $job->id,
                $job->origin,
                $definition,
                JobLifecycle::Failed->value,
                sprintf("'%s' could not be started.", $definition->getLabel()),
                null,
            );
            return Result::logicFailure('Executable instance is invalid.')->withCategory(LogCategory::forClass(self::class));
        }
        $this->logger->debug('Task executable created: ' . get_class($task), LogCategory::forClass(self::class));

        $taskLabel = $definition->getLabel();
        $this->folderHold->begin($jobId, $definition);
        // A run that waited and looks again started once, and the Events page says so once.
        if (!$this->runWait->resumed()) {
            $this->runEvents->started($job->id, $job->origin, $definition, array_values($jobTargetPaths));
        }

        // A run without its list of files would work on its task's whole scope, and one without its plan
        // on files nobody chose, so a run whose stored list or plan cannot be read ends here.
        // A plan whose task reads it in pages is read without its entries, which the run reads a page at
        // a time, so a worker never holds the plan of a move of 200,000 files.
        $planInPages = is_a($definition->getPlanClass() ?? '', PlanReadInPagesInterface::class, true);
        $given = $job->readInputs($planInPages)->log($this->resultHandler, __METHOD__);
        if ($given->isFailure()) {
            $this->taskJobLifecycleRepository->markFinished($jobId, 'failed', ReaderMessage::of($given))->log($this->resultHandler, __METHOD__);
            $this->runEvents->finished($job->id, $job->origin, $definition, JobLifecycle::Failed->value, ReaderMessage::of($given), null);

            return Result::commandFailure(ReaderMessage::of($given))->withCause($given);
        }

        $options = $definition->getDefaultOptions();
        /** @var array<string, mixed> $options */
        // TaskHandler resolves the preset options into the immutable job options before
        // insertion, so the worker never rereads live presets and a queued job stays
        // reproducible when a preset is edited or deleted before pickup. Precedence runs
        // from the task defaults, through the snapshotted preset options, to the per-job
        // options.
        if ($job->options !== []) {
            $options = array_merge($options, $job->options);
        }

        if ($jobTargetPaths !== []) {
            $options['target_paths'] = $jobTargetPaths;
        }
        // The files a watcher's events named are stored apart from the options, because the list can
        // grow to many megabytes while the scan waits, so a scan reads them here on their own. See
        // JobInputRepository.
        if ($this->taskRegistry->isScanFamily($taskKey)) {
            $watched = $this->taskJobRepository->watchedFiles($jobId)->log($this->resultHandler, __METHOD__);
            if ($watched->isSuccess() && $watched->getValue() !== []) {
                $options[TaskJob::WATCHED_FILES_OPTION] = $watched->getValue();
            }
        }

        // Apply the task's own memory ceiling before any of its work starts. The worker is a
        // detached CLI subprocess, so until this point it runs on whatever the system
        // php.ini gives it.
        $this->workerMemoryLimit->apply($options);
        if ($definition->getScanPreset() !== null) {
            $paths = $this->libraryRepository->listActivePaths()->log($this->resultHandler, __METHOD__);
            $settings = [];
            foreach ($definition->getDefaultOptions() as $key => $value) {
                if (!is_string($key)) {
                    continue;
                }
                $settings[$key] = ['value' => $value, 'source' => RunSettingSource::Task];
            }
            if ($paths->isSuccess()) {
                $settings[ScanRunSettings::SCOPE_KEY] = [
                    'value' => ScanRunSettings::scope($options, $jobTargetPaths, $paths->getValue()),
                    'source' => RunSettingSource::Task,
                ];
            }
            $memoryBytes = AppMemoryProbe::parseMemoryLimit((string) ini_get('memory_limit'));
            $settings[ScanRunSettings::MEMORY_KEY] = [
                'value' => $memoryBytes === null ? null : intdiv($memoryBytes, 1048576),
                'source' => RunSettingSource::Task,
            ];
            $this->jobSettingsRepository->record($jobId, $settings)->log($this->resultHandler, __METHOD__);
        }

        $cancelCheck = $this->taskJobLifecycleRepository->isCancelRequested($jobId)->log($this->resultHandler, __METHOD__);
        if ($cancelCheck->isSuccess() && $cancelCheck->getValue()) {
            $this->taskJobLifecycleRepository->markFinished($jobId, 'canceled', 'The task is canceled before starting.')->log($this->resultHandler, __METHOD__);
            $this->runEvents->finished(
                $job->id,
                $job->origin,
                $definition,
                JobLifecycle::Canceled->value,
                sprintf("Canceled '%s' before it started.", $taskLabel),
                null,
            );
            return Result::noOp('The task is canceled before execution.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
        }

        $worker = ProcessIdentity::current();
        if ($worker->isSet()) {
            $this->taskJobLifecycleRepository->updateWorkerPid($jobId, $worker)->log($this->resultHandler, __METHOD__);
        }

        putenv('TASK_JOB_ID=' . $jobId);
        putenv('TASK_ID=' . $taskKey);
        putenv('TASK_HANDLE=' . $definition->handle());
        putenv(RunEnvironment::WRITES_LOG_FILE . '=' . ($this->runOptions->logsToFile() ? '1' : '0'));
        putenv('TASK_TRIGGER_SOURCE=' . $job->triggerSource);
        putenv('TASK_STARTED_AT=' . DbClock::now());

        // Part of the same run environment. When the launch recorded that its caller had
        // finished writing the paths it named, those files are ones an external writer has
        // announced it is done with, so the mtime probe must not read that write as a live
        // writer. It is seeded unconditionally: a job carrying no declaration seeds nothing
        // declared, which stops a long-lived worker carrying the previous job's declaration
        // into this one.
        $this->writerHandoverRegistry->initializeFromJob($job->writerHandover, $jobTargetPaths, $job->queuedAt);

        // The same boundary for the same reason. The completeness probe's budget is per run
        // and one worker drains jobs for hours, so left unreset the first import-heavy job
        // spends the allowance and disables the probe for every job after it.
        $this->mediaCompletenessInspector->beginRun();

        $taskProgressReporter = $this->taskProgressReporterFactory->create(
            $jobId,
            $taskKey,
            null,  // jobs has no media_file_id column
        );

        // A task that runs BatchProcessor in-process, through BatchTaskAdapter, builds its
        // own WorkerBatchProgressListener and hands it to BatchProcessorFactory::create().
        // The live batch signals for discovery, per-file progress and per-row status travel
        // on that listener, so this worker has no shared emitter state to install, restore
        // or leak.

        // The status names the task alone. The monitor's Scope card lists the paths.
        $taskProgressReporter->started($definition->getLabel(), $jobPrimaryPath);
        // A line of the run's log, which the person reads in the task monitor. The progress row
        // would not keep it, because the next line replaces it.
        $retries = $this->taskJobLifecycleRepository->launchRetriesOf($jobId)->log($this->resultHandler, __METHOD__);
        if ($retries->isSuccess() && $retries->getValue() > 0) {
            $this->logger->info('This run started late, because the Tabularr process that was starting it stopped before the run began, so Tabularr queued the run again.', LogCategory::forClass(self::class));
        }

        // Before validate(), which is where a task first touches its targets. A target on a
        // share that does not answer holds that call in the kernel with nothing on the job.
        // A scan asks its own folders through LibraryRootWait, which goes on without one that
        // stays silent, so waiting here as well would hold it for as long as the share is away.
        $waited = !$this->taskRegistry->isScanFamily($taskKey) && $this->targetWait->await(
            $jobTargetPaths,
            static function (string $message) use ($taskProgressReporter, $jobPrimaryPath): void {
                $taskProgressReporter->emit('running', 5, $message, $jobPrimaryPath);
            },
        );
        if ($waited) {
            $taskProgressReporter->writeNextLine();
            $taskProgressReporter->emit('running', 5, 'Every folder answered. The task goes on.', $jobPrimaryPath);
            // The wait spent the flush the start armed for the task's own first line, which says
            // what the task does at once, so it is armed again.
            $taskProgressReporter->forceNextStageFlush();
        }

        /** @var array<string, mixed> $options */
        $context = new TaskExecutionContext(
            $jobId,
            $taskKey,
            $options,
            $jobTargetPaths,
            null,  // jobs has no media_file_id column
            $planInPages ? $job->planChoices() : $job->plan(),
            $job->triggerSource,
            $job->origin,
            $job->retryOfJobId,
            $job->realRunOfJobId,
        );

        $validateResult = $task->validate($context)->log($this->resultHandler, __METHOD__);
        if ($validateResult->isFailure()) {
            $taskProgressReporter->emit('failed', 0, ReaderMessage::of($validateResult), $context->getPrimaryPath(), 'error');
            $this->taskJobLifecycleRepository->markFinished($jobId, 'failed', ReaderMessage::of($validateResult))->log($this->resultHandler, __METHOD__);
            $this->runEvents->finished($job->id, $job->origin, $definition, JobLifecycle::Failed->value, ReaderMessage::of($validateResult), null);
            return Result::commandFailure(ReaderMessage::of($validateResult))->withCause($validateResult);
        }
        $this->logger->debug('Validation passes for task run #' . $jobId . ', executing...', LogCategory::forClass(self::class));

        // The Folder views a page read in the last day are built now, before the task's first
        // write, so a page opened while the run writes reads them rather than builds them, see
        // KeptFolderViews::buildBeforeRun().
        $this->sharedCounts->prepareBeforeRun();
        if ($definition->isSystemTask()) {
            $this->deadline->beginSystemRun(Cast::toInt($options['run_time_limit_seconds'] ?? 0));
        }
        $executeResult = $task->execute($context, $taskProgressReporter)->log($this->resultHandler, __METHOD__);
        // The counts every page shows are stored once for every worker, and the process that
        // wrote the tables they read counts them again before it finishes, so this run does it
        // now, before its row ends and the open pages refresh their top bar. It comes before
        // every ending, so a run that failed or was stopped after it wrote leaves no stale count.
        // It also counts the default Folder view again, see DefaultFolderViewCount.
        $this->sharedCounts->refreshAfterRun();
        // A system task that failed after its limit passed was stopped by it, typically a
        // killed command, so the job names the limit. One that succeeded keeps its outcome.
        if ($definition->isSystemTask() && $executeResult->isFailure()) {
            $executeResult = $this->deadline->runLimitFailure() ?? $executeResult;
        }

        $cancelCheckAfter = $this->taskJobLifecycleRepository->isCancelRequested($jobId)->log($this->resultHandler, __METHOD__);
        if ($cancelCheckAfter->isSuccess() && $cancelCheckAfter->getValue()) {
            // The counts the run reached go on the job first, because a stop the run read at its
            // next file, from Cancel, a time limit, or a stop whose signal never came, ends here,
            // and the canceled sentence on the Task Dashboard is made from the job's counts.
            $stoppedWith = $executeResult->isSuccess() ? $executeResult->getValue() : null;
            $this->jobLifecycle->recordCounts($jobId, $stoppedWith instanceof TaskOutcome ? $stoppedWith : null);
            // The sweep comes before the canceled write, which clears the file the run was working
            // on, so that file says the run was canceled while it worked on it.
            $this->taskJobLifecycleRepository->finalizeUnresolvedJobFiles($jobId, 'canceled')->log($this->resultHandler, __METHOD__);
            // A task that ended its canceled run with a line of its own, such as how many marks a
            // restore wrote, keeps it as the run's last line and its message, because it says more.
            $taskLine = $taskProgressReporter->canceledLine();
            if ($taskLine === null) {
                $taskProgressReporter->emit('canceled', 100, 'The task is canceled by the user.', $context->getPrimaryPath(), 'info');
            }
            $this->taskJobLifecycleRepository->markFinished($jobId, 'canceled', $taskLine ?? 'Canceled by user.')->log($this->resultHandler, __METHOD__);
            $this->runEvents->finished(
                $job->id,
                $job->origin,
                $definition,
                JobLifecycle::Canceled->value,
                sprintf("Canceled '%s'.", $taskLabel),
                null,
            );
            return Result::noOp('The task is canceled.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
        }

        $waitUntil = $this->runWait->until();
        if ($waitUntil !== null && !$executeResult->isFailure()) {
            $waited = $this->returnToQueue($job, $waitUntil, $this->runWait->line());
            if ($waited !== null) {
                return $waited;
            }
        }

        if ($executeResult->isFailure()) {
            $taskProgressReporter->emit('failed', 100, ReaderMessage::of($executeResult), $context->getPrimaryPath(), 'error', DesktopNotice::extra($job->origin, null));
            $cause = $executeResult->getFailureReason();
            $this->jobLifecycle->recordTerminal(
                $jobId,
                TaskTerminalVerdict::failed(ReaderMessage::of($executeResult), $cause instanceof FailureCause ? $cause : null, $task instanceof KeepsRunOutages ? $task->onlyOutages() : null),
                null,
            );
            $this->runEvents->finished(
                $job->id,
                $job->origin,
                $definition,
                JobLifecycle::Failed->value,
                ReaderMessage::of($executeResult),
                null,
                $executeResult->getLogLevel(),
            );
            return Result::commandFailure(ReaderMessage::of($executeResult), $executeResult->getLogLevel())->withCause($executeResult);
        }

        // Terminal status and message, read off the task's typed outcome. A batch task hands
        // back a TaskRunSummary and a system task a SystemTaskOutcome, and both are
        // TaskOutcomes carrying the status and the one sentence the dashboard shows. The
        // verdict, the counts and the job row are shared with the CLI's owned-job path
        // through TaskTerminalVerdict and TaskJobLifecycle::recordTerminal(), so a run ends
        // the same way whichever process ran it. The worker then emits the one terminal
        // progress event, after the task's own, so the outcome's sentence is the last word.
        $summary = $executeResult->getValue();
        $outcome = $summary instanceof TaskOutcome ? $summary : null;
        $verdict = TaskTerminalVerdict::fromOutcome($outcome);

        $this->jobLifecycle->recordTerminal($jobId, $verdict, $outcome);
        $taskProgressReporter->emit($verdict->status, 100, $verdict->message, $context->getPrimaryPath(), $verdict->progressLevel(), DesktopNotice::extra($job->origin, $outcome));
        $this->runEvents->finished(
            $job->id,
            $job->origin,
            $definition,
            $verdict->status,
            $verdict->message,
            $outcome,
        );

        // A run that reached normal finalization is not a worker failure, even when some
        // items failed. That partial-error state is recorded in the job status and the
        // result_failed count rather than by failing the run.

        // One aggregated presence-metrics line for the whole job, covering hits, misses,
        // queries and suppressed events, rather than one line per event.
        $this->mercurePresence->flushMetrics('job ' . $jobId);

        return Result::success('The task is complete.', LogLevel::Verbose)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Puts the run back in the queue until `$until`, as {@see RunWait} asked, and tells the open
     * pages, so its row changes in place to say what it waits for and when it looks again, and
     * its Stages list shows every stage it has not finished as waiting. A run
     * whose stop was asked meanwhile is not put back, and null lets the caller end it as usual.
     *
     * @return Result<null>|null
     */
    private function returnToQueue(TaskJob $job, int $until, string $line): ?Result
    {
        $returned = $this->taskJobLifecycleRepository->returnToQueue($job->id, DbClock::fromTimestamp($until), $line)
            ->log($this->resultHandler, __METHOD__);
        if (!$returned->isSuccess() || !$returned->getValue()) {
            return null;
        }
        $this->logger->info($line, LogCategory::forClass(self::class));
        // The checklist the run stored for the wait goes with the event, so an open Stages list
        // shows its unfinished stages as waiting at once rather than at the next page load.
        $stages = $this->taskJobRepository->progressStages($job->id)->log($this->resultHandler, __METHOD__);
        $extra = $stages->isSuccess() && !$stages->getValue()->isEmpty() ? ['stages' => $stages->getValue()->toArray()] : [];
        $this->publisher->publishTaskEvent($job->id, TaskProgressEvent::make($job->id, JobLifecycle::Queued->value, 0, $line, null, $job->taskKey, $extra))
            ->log($this->resultHandler, __METHOD__);
        $this->mercurePresence->flushMetrics('job ' . $job->id);

        return Result::success('The run waits in the queue and looks again later.', LogLevel::Verbose)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Drop the process-scoped environment this job published for its own subprocesses
     * (lane children, Read Missing MediaInfo's child) and for {@see \App\Tasks\Execution\History\TaskRunHistory}.
     *
     * It is cleared from one `finally` rather than before each return. A worker drains job
     * after job on this process, so a leaked `TASK_ID` would make the next job's children
     * resolve the previous job's identity, and one `finally` covers every early return.
     */
    private function clearRunEnvironment(): void
    {
        foreach (self::RUN_ENVIRONMENT as $name) {
            putenv($name);
        }
        // The same boundary for the same reason. A writer handover vouches for the files one
        // launch named, so left standing it would exempt those paths from the mtime probe
        // for every later job this worker drains.
        $this->writerHandoverRegistry->clear();
    }
}
