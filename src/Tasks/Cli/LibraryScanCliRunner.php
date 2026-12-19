<?php

declare(strict_types=1);

namespace App\Tasks\Cli;

use App\Config\Cli\RunOptions;
use App\Core\Cache\VersionedCache;
use App\Core\Database\Changes\SharedCountRefresher;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\TaskLogCapture;
use App\Core\Progress\StageSnapshot;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Models\ScanStats;
use App\Library\Scanner\LibraryScanner;
use App\Library\Scanner\LibraryScanRunner;
use App\Library\Scanner\NullScanProgressListener;
use App\Library\Scanner\RowUpdatePublisherFactory;
use App\Library\Scanner\ScanProgressReporterFactory;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanPlan;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Execution\Models\TaskTerminalVerdict;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\Support\TaskProgressReporterFactory;
use App\Tasks\Execution\Support\TaskScanProgressListenerFactory;
use App\Tasks\Execution\TaskJobLifecycle;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\WorkerMemoryLimit;
use App\Tasks\Logging\TaskLogRepository;
use App\Tasks\System\LibraryScanSummary;
use App\Tasks\System\ScanNotifier;
use App\Tasks\System\ScanStageChecklist;

/**
 * The CLI runner for bin/library-scan.php.
 *
 * It owns the owned-job lifecycle of create, markRunning and finalize, the row-update-publisher
 * wiring for the task-engine subprocess path, and the scan execution and its error handling.
 * The thin entry script strips `--row-updates-job` from argv before `Bootstrap::initialize()`,
 * so Config never sees it.
 *
 * A run it opens writes its line and its step list as a scan the task worker runs does, through
 * the same reporter and {@see ScanStageChecklist}, so the Tasks page follows it to its end, and
 * the command line prints its own lines as before.
 */
final class LibraryScanCliRunner
{
    public function __construct(
        private readonly RunOptions                $runOptions,
        private readonly LibraryScanRunner           $libraryScanTask,
        private readonly LibraryScanner            $libraryScanner,
        private readonly TaskJobLifecycle          $taskJobLifecycle,
        private readonly RowUpdatePublisherFactory $rowUpdatePublisherFactory,
        private readonly LoggerInterface           $logger,
        private readonly ResultHandler             $resultHandler,
        private readonly VersionedCache            $cache,
        private readonly TaskLogCapture            $taskLogCapture,
        private readonly TaskLogRepository         $taskLogRepository,
        private readonly TaskRegistry $taskRegistry,
        private readonly ScanNotifier $scanNotifier,
        private readonly WorkerMemoryLimit $workerMemoryLimit,
        private readonly SharedCountRefresher $sharedCounts,
        private readonly TaskProgressReporterFactory $progressReporters,
        private readonly ScanProgressReporterFactory $scanProgress,
        private readonly TaskScanProgressListenerFactory $scanListeners,
        private readonly LibraryChangeBroadcaster $libraryChangeBroadcaster,
    ) {}

    /**
     * Runs the library scan and returns an exit code.
     *
     * @param string|null $scanJobId The --row-updates-job value (pre-stripped from argv), or null.
     * @return int Exit code (0 success, 1 on scan error)
     */
    public function run(?string $scanJobId): int
    {
        // Reset the per-request cache version memo so this scan reads fresh counters, because
        // a long-running CLI loop needs the reset to be explicit.
        $this->cache->beginRequest();

        $this->logger->debug('run: scanJobId=' . ($scanJobId ?? 'null'), LogCategory::forClass(self::class));

        // Apply the defaults.
        $this->runOptions->setScriptDefaults([
            'check_file_use' => false,
            'skip_processed' => false,
            'include_extensions'   => [],
        ]);

        // The script runs a Scan & Update, so its job is filed under the task that runs that
        // kind. History, the task monitor, conflicts, and scan.finished then name the scan it is.
        $gates = ScanGates::scanAndUpdate();
        $taskKey = $this->taskRegistry->scanKeyFor($gates->presetName());

        // The scan takes the memory a worker gives the scan tasks. No install shape's php.ini
        // sets a limit for the command line, so it would otherwise run on PHP's 128 MB, which a
        // merge of a large library outgrows.
        $this->workerMemoryLimit->apply(Cast::toStringKeyedArray($this->taskRegistry->get($taskKey)?->getDefaultOptions() ?? []));

        // Decide ownership of the job.
        $existingTaskJobId = (int) trim((string) getenv('TASK_JOB_ID'));
        $ownsTaskJob = $existingTaskJobId < 1
            && !(is_string($scanJobId) && trim($scanJobId) !== '');
        $cliTaskJobId = null;

        $this->logger->debug('run: ownsTaskJob=' . ($ownsTaskJob ? 'yes' : 'no') . ' existingTaskJobId=' . $existingTaskJobId, LogCategory::forClass(self::class));

        // The owned-job lifecycle.
        if ($ownsTaskJob) {
            $targetPaths = CliTargetPathResolver::dirsOnly($this->runOptions);

            // The job also records the kind it runs, as TaskHandler::launch() records it.
            $jobResult = $this->taskJobLifecycle->openCliJob(
                $taskKey,
                $targetPaths,
                'cli',
                ['scan_gates' => $gates->presetName()],
            );
            if ($jobResult->isSuccess()) {
                $cliTaskJobId = $jobResult->getValue();
            } else {
                $this->resultHandler->log($jobResult, __METHOD__);
            }
        }

        // A run this process opened writes its line and its step list as the worker's scan does.
        $reporter = null;
        $plan = $this->scanProgress->plan($gates);
        $lastSnapshot = null;
        if ($cliTaskJobId !== null) {
            $reporter = $this->progressReporters->create($cliTaskJobId, $taskKey);
            $reporter->setStageSnapshotProvider(ScanStageChecklist::provider($this->libraryScanner, $plan, $lastSnapshot));
            $paths = CliTargetPathResolver::dirsOnly($this->runOptions);
            $reporter->emit('running', 1, ScanStageChecklist::startMessage($plan), null, 'info', ['target_paths' => $paths]);
            $this->libraryScanner->setProgressListener($this->scanListeners->create($reporter, count($paths) === 1 ? $paths[0] : null));
        }

        // The row-update publisher, for the task-engine subprocess path.
        if (is_string($scanJobId) && trim($scanJobId) !== '') {
            $publisher = $this->rowUpdatePublisherFactory->create(trim($scanJobId));
            $this->libraryScanner->setRowUpdatePublisher($publisher);
            $this->logger->debug('run: row-update publisher wired for scanJobId=' . trim($scanJobId), LogCategory::forClass(self::class));
        }

        // Run the scan.
        // A returned failure and a thrown exception are the same outcome, a scan that did not
        // happen, and both reach the job below. A Result failure, which is the shape a scan of
        // a nonexistent path takes, would otherwise be logged inside the runner and dropped,
        // leaving this method to finalize the job as completed and exit 0. They are kept apart
        // so a missing path exits quietly with a code where a crash surfaces its stack
        // trace.
        $scanError = null;
        $scanFailureMessage = null;
        // A successful run's summary, built the way the worker's scan task builds it, so a
        // scan run here closes with the same counts, sentence and warning as one run there.
        $scanSummary = null;
        $scanStats = null;
        $startTitleId = $cliTaskJobId !== null ? $this->scanNotifier->begin() : null;
        // Before the scan's first write, as the task worker does, see KeptFolderViews::buildBeforeRun().
        $this->sharedCounts->prepareBeforeRun();
        try {
            $scanResult = $this->libraryScanTask->run($gates);
            $targeted = CliTargetPathResolver::dirsOnly($this->runOptions) !== []
                || $this->runOptions->getFiles() !== [];
            if ($targeted && LibraryScanSummary::isNothingToOpen($scanResult)) {
                // The task's rule: named paths that are all gone close completed, with the
                // sentence, and a whole-library scan with nothing to open fails.
                $this->logger->warning($scanResult->getMessage(), LogCategory::forClass(self::class));
                $scanSummary = LibraryScanSummary::nothingToOpen($scanResult->getMessage());
            } elseif ($scanResult->isFailure()) {
                $this->logger->error('Scan failed: ' . $scanResult->getMessage(), LogCategory::forClass(self::class));
                $scanFailureMessage = $scanResult->getMessage();
            } else {
                $stats = $scanResult->getValue();
                $scanStats = $stats instanceof ScanStats ? $stats : null;
                $scanSummary = $scanStats !== null ? LibraryScanSummary::fromStats($scanStats) : null;
            }
        } catch (\Throwable $e) {
            $scanError = $e;
            $scanFailureMessage = $e->getMessage();
            $this->logger->error('Scan failed: ' . $e->getMessage(), LogCategory::forClass(self::class));
        } finally {
            if ($reporter !== null) {
                $this->libraryScanner->setProgressListener(new NullScanProgressListener());
            }
        }
        if ($reporter !== null && $scanStats !== null) {
            $this->writeFinishedChecklist($reporter, $lastSnapshot, $plan, $scanStats);
        }
        // A scan that ended tells the media servers what it found, as the Library Scan task does,
        // through the same notifier and its guard: a library scan of each folder that changed, the
        // files added and the files gone alike, and never a metadata refresh. A scan that failed
        // or opened nothing sends nothing, as the task does.
        if ($scanStats !== null) {
            $this->libraryChangeBroadcaster->afterScanLedger(
                $this->libraryScanner->changedTitlePaths(),
                $this->runOptions->getTriggerSource(),
                $this->libraryScanner->moveDestinations(),
                $this->libraryScanner->sidecarOnlyTitlePaths(),
                $this->libraryScanner->heldMoveDestinations(),
                $this->libraryScanner->goneFiles(),
            );
        }

        // The counts every page shows are stored once for every worker, and the process that
        // wrote the tables they read counts them again before it finishes, as the task worker
        // does when a run ends, so the first page after this scan does not. It comes before the
        // job ends, so a scan that failed after it wrote leaves no stale count either.
        $this->sharedCounts->refreshAfterRun();

        // Finalize the owned job.
        if ($ownsTaskJob && $cliTaskJobId !== null) {
            $targetPaths = CliTargetPathResolver::dirsOnly($this->runOptions);
            if ($scanStats !== null && $scanSummary !== null) {
                $this->scanNotifier->finished(
                    $cliTaskJobId,
                    $this->taskRegistry->get($taskKey)?->getLabel() ?? 'Scan & Update',
                    $startTitleId,
                    $scanStats,
                    $this->libraryScanner->changedTitlePaths(),
                    [],
                    array_values($targetPaths),
                    $scanSummary->closingSentence ?? '',
                );
            }
            $verdict = $scanFailureMessage !== null
                ? TaskTerminalVerdict::failed($scanFailureMessage)
                : TaskTerminalVerdict::fromOutcome($scanSummary);
            $this->taskJobLifecycle->finalize(
                $cliTaskJobId,
                $taskKey,
                $targetPaths,
                $verdict,
                $scanSummary,
            )->log($this->resultHandler, __METHOD__);

            $this->flushJobLog($cliTaskJobId);
            $this->taskJobLifecycle->endLiveLog($cliTaskJobId);
        }

        if ($scanError !== null) {
            // Re-thrown so the thin script maps it to a non-zero exit code.
            // @phpstan-ignore-next-line (entry-point re-throw for exit code)
            throw $scanError;
        }

        return $scanFailureMessage !== null ? 1 : 0;
    }

    /**
     * Writes the finished step list with the run's counts, as the worker's scan does before its
     * closing write, which keeps the list it finds.
     */
    private function writeFinishedChecklist(TaskProgressReporter $reporter, ?StageSnapshot $last, ScanPlan $plan, ScanStats $stats): void
    {
        $finished = ScanStageChecklist::finished($last, $plan, LibraryScanSummary::metrics($stats));
        $reporter->setStageSnapshotProvider(static fn(): StageSnapshot => $finished);
        $reporter->forceNextStageFlush();
        $reporter->emit('running', 99, 'Finishing the library scan.');
    }

    /**
     * Persists this run's captured job-level log, the duty
     * {@see \App\Tasks\Execution\TaskWorkerService::flushJobLog()} performs for a queued job,
     * for the one scan path that does not go through the worker.
     *
     * It runs only for a job this process opened. When `TASK_JOB_ID` is already set the job
     * belongs to the worker that spawned this process, and that worker flushes its own capture
     * buffer at teardown, so writing here as well would file this subprocess's lines against a
     * job whose log another process is still assembling.
     *
     * It appends rather than replaces, for the reason given on
     * {@see TaskLogRepository::appendJobLog()}, and resets the buffer afterwards so the write's
     * own log line does not seed the next flush. The rule belongs with the flush rather than
     * with the lifetime of this caller.
     */
    private function flushJobLog(int $taskJobId): void
    {
        try {
            $jobLog = $this->taskLogCapture->flushJobLogBuffer($taskJobId);
            if ($jobLog !== null) {
                $this->taskLogRepository->appendJobLog($taskJobId, $jobLog);
            }
        } catch (\Throwable $e) {
            // An adapter boundary, so a log that cannot be persisted does not fail the scan
            // that produced it.
            $this->logger->warning('Failed to write the task log for run #' . $taskJobId . ': ' . $e->getMessage(), LogCategory::forClass(self::class));
        } finally {
            $this->taskLogCapture->resetJobBuffer();
        }
    }
}
