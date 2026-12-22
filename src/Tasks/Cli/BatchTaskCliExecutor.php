<?php

declare(strict_types=1);

namespace App\Tasks\Cli;

use App\Config\Cli\RunOptions;
use App\Config\Registry\LibraryRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Batch\Contracts\BatchProgressListener;
use App\Tasks\Batch\Processors\BatchProcessorFactory;
use App\Tasks\Batch\Progress\NullBatchProgressListener;
use App\Tasks\Execution\History\JobSettingsRepository;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\Models\TaskRunSummary;
use App\Tasks\Execution\Models\TaskTerminalVerdict;
use App\Tasks\Execution\Support\BatchRunStages;
use App\Tasks\Execution\Support\TaskOptionApplier;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Execution\TaskJobLifecycle;
use App\Tasks\Execution\TaskNeeds;
use App\Tasks\Execution\WorkerMemoryLimit;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Scripts\ScriptTaskLoader;

/**
 * Executes user and batch tasks from the CLI path: job creation, progress registration,
 * BatchProcessor execution and exception handling.
 */
final class BatchTaskCliExecutor
{
    public function __construct(
        private readonly CliTaskCatalog        $cliTaskCatalog,
        private readonly ScriptTaskLoader      $scriptTaskLoader,
        private readonly BatchProcessorFactory $batchProcessorFactory,
        private readonly TaskJobLifecycle      $taskJobLifecycle,
        private readonly RunOptions            $runOptions,
        private readonly LoggerInterface       $logger,
        private readonly ResultHandler         $resultHandler,
        private readonly BatchProgressBridge   $progressBridge,
        private readonly BatchTaskFinalizer    $finalizer,
        private readonly TaskOptionApplier     $taskOptionApplier,
        private readonly LaunchOptionSanitizer $launchOptionSanitizer,
        private readonly LibraryRegistry       $libraryRegistry,
        private readonly JobSettingsRepository $jobSettingsRepository,
        private readonly WorkerMemoryLimit     $memoryLimit,
        private readonly LibraryChangeBroadcaster $libraryChangeBroadcaster,
        /** What the run checks before its first file, of the tools and models its files need, as a run from the queue does. */
        private readonly ?TaskNeeds $taskNeeds = null,
        /**
         * The clock and Stop request the run's files are worked through by, which a run this
         * process owns binds to read its Cancel between two groups, as a run of a task worker does.
         * It and `$jobs` are optional only so that a test of something else may leave them out.
         */
        private readonly ?TaskDeadline $deadline = null,
        private readonly ?TaskJobLifecycleRepository $jobs = null,
    ) {}

    /**
     * Execute a batch or user task. A run that ended with a failed file, or was stopped by its
     * time limit, is a failure, so the command line exits nonzero.
     *
     * @param array<string, mixed> $optionOverrides Parsed `--option key=value` values
     *                                              at tier 5, which is per-run, so they win.
     *                                              They pass through LaunchOptionSanitizer
     *                                              as a UI launch does.
     * @return Result<null>
     */
    public function execute(string $taskKey, array $optionOverrides = []): Result
    {
        $this->logger->debug('execute: task=' . $taskKey, LogCategory::forClass(self::class));

        $definition = $this->cliTaskCatalog->userTask($taskKey);
        if ($definition === null) {
            return Result::invalidArgumentFailure(
                'Task not found in user tasks: ' . $taskKey,
                LogLevel::Error,
            )->withCategory(LogCategory::forClass(self::class));
        }
        /** @var array<string, mixed> $defaults */
        $defaults = $definition->getDefaultOptions();

        // Apply the options to config, on both channels, through the same applier the
        // worker uses. A task-specific option reaches a task only through TaskRunOptions,
        // so the applier is what makes `--option` work from the command line.
        $options = $this->launchOptionSanitizer->sanitize($optionOverrides, $definition);
        if ($options !== []) {
            $this->logger->debug('Applied --option overrides: '
                . implode(', ', array_keys($options)), LogCategory::forClass(self::class));
        }
        // The job keeps what the run resolved and the defaults it was compared with, as a
        // launched run's worker records them, so the task monitor shows what ran. Both are
        // read before the run's own options land.
        $resolved = $this->taskOptionApplier->resolvedOptions($definition, $options);
        $defaultsInEffect = $this->taskOptionApplier->defaultsInEffect($defaults);
        $applied = $this->taskOptionApplier->apply($defaults, $options);
        $this->resultHandler->log($applied, __METHOD__);
        if ($applied->isFailure()) {
            return $applied;
        }
        // The run gets the memory ceiling a worker gives the same options, before the task
        // reads anything. The command line starts on the CLI php.ini's limit, often 128 MB.
        $this->memoryLimit->apply($resolved);

        // Build the task, loading its script first when a script declares it.
        $built = $this->scriptTaskLoader->instantiate($definition)->log($this->resultHandler, __METHOD__);
        if ($built->isFailure()) {
            return $built;
        }
        $processorInterface = $built->getValue();
        if (!($processorInterface instanceof \App\Tasks\Batch\Contracts\ProcessorInterface)) {
            return Result::logicFailure(
                'Task class does not implement ProcessorInterface: ' . LogText::name($definition->getClassName()),
            )->withCategory(LogCategory::forClass(self::class));
        }

        if ($processorInterface instanceof \App\Tasks\Batch\Processors\AbstractBatchProcessor) {
            $prepared = $processorInterface->prepareDiscovery();
            $this->resultHandler->log($prepared, __METHOD__);
            if ($prepared->isFailure()) {
                return $prepared;
            }
        }

        // Collect the target paths the job records.
        $targetPaths = CliTargetPathResolver::recordedScope($this->runOptions, $this->libraryRegistry->getLibraries());

        // Create or reuse the task job.
        $existingTaskJobId = (int) trim((string) getenv('TASK_JOB_ID'));
        $ownsTaskJob = $existingTaskJobId < 1;
        $taskJobId = $ownsTaskJob ? null : $existingTaskJobId;

        if ($ownsTaskJob) {
            // The job records the folders of the files `--file` names, and the Events page names the files.
            $startedOn = array_values(array_filter(
                array_map(static fn(mixed $path): string => trim((string) $path), [...$this->runOptions->getDirectories(), ...$this->runOptions->getFiles()]),
                static fn(string $path): bool => $path !== '',
            ));
            $jobResult = $this->taskJobLifecycle->openCliJob($taskKey, $targetPaths, options: $resolved, startedOn: $startedOn === [] ? null : $startedOn);
            if ($jobResult->isSuccess()) {
                $taskJobId = $jobResult->getValue();
                $this->jobSettingsRepository->record($taskJobId, $defaultsInEffect)->log($this->resultHandler, __METHOD__);
            } else {
                $this->logger->warning('Failed to create a task run: ' . $jobResult->getMessage(), LogChannel::CLI);
                $this->resultHandler->log($jobResult, __METHOD__);
                $taskJobId = null;
            }
        } else {
            $this->logger->debug("[CLI] Reusing existing task run id=$taskJobId for task=$taskKey.");
        }

        // A run this process owns writes the step list a run of the task worker writes, and its
        // card says what it asks the connections and what it waits for, as BatchTaskAdapter has it.
        $stages = $ownsTaskJob && $taskJobId !== null
            ? new BatchRunStages($definition->mutatesFiles() && $this->runOptions->isAskConnectionsToRescan())
            : null;

        // Register the progress bridge as the run's live-update listener.
        $progressListener = $this->resolveProgressListener($taskJobId, $taskKey, $targetPaths, $stages);
        if ($stages !== null) {
            $bridge = $this->progressBridge;
            $this->libraryChangeBroadcaster->setUpdateObserver(
                static function (bool $starting, string $path) use ($bridge): void {
                    $starting ? $bridge->onUpdateStarted($path) : $bridge->onUpdateFinished();
                },
                static function (int $titles, string $app) use ($bridge): void {
                    $bridge->onUpdateWaits($titles, $app);
                },
            );
        }

        // A run this process owns reads its Cancel between two groups, as a run of a task worker
        // does, because Cancel on Windows sends no Ctrl+Break to a person's console, whose other
        // programs would take it too. The run then ends canceled below, after the group it held.
        $readsCancel = $ownsTaskJob && $taskJobId !== null && $this->deadline !== null && $this->jobs !== null;
        if ($readsCancel) {
            $this->deadline?->readsStopOf($taskJobId, $this->jobs, $this->resultHandler);
        }

        // Run the BatchProcessor.
        try {
            $this->batchProcessorFactory
                ->create($processorInterface, $progressListener, startNeeds: $this->taskNeeds?->forRun($definition, $processorInterface))
                ->run($taskJobId ?? 0);
            // @phpstan-ignore-next-line (delegated to handleBatchException, which logs + re-throws)
        } catch (\Throwable $e) {
            return $this->handleBatchException($e, $taskKey, $targetPaths, $taskJobId, $ownsTaskJob);
        } finally {
            if ($stages !== null) {
                $this->libraryChangeBroadcaster->setUpdateObserver(null);
            }
        }
        $canceled = $readsCancel && $this->deadline?->stopAsked() === true;
        $this->deadline?->releaseJob();
        if ($canceled && $taskJobId !== null) {
            return $this->endCanceled($taskJobId, $taskKey);
        }

        // Browser row mutations are published per batch from typed mutation facts during
        // the run, through App\Tasks\Batch\Progress\TaskRowMutationDispatcher, so there is
        // no final history-rescan pass here.
        // A run its time limit stopped did not reach every file, so Process Files stays unended,
        // as a run of the task worker leaves it.
        $reachedEveryFile = !$this->finalizer->stoppedAtTheRunTimeLimit();
        if ($stages !== null && $reachedEveryFile) {
            $stages->processed($this->finalizer->failedCount());
            $this->progressBridge->writeSteps(95, BatchRunStages::FINALIZING_LINE);
        }

        // Finalize. finalize() flushes the job-log buffer and hands back the run summary,
        // and it marks no terminal status. See the BatchTaskFinalizer docblock. It always
        // runs, whoever owns the job.
        $summary = null;
        if ($taskJobId !== null) {
            $finalizeResult = $this->finalizer->finalize($taskJobId, $taskKey)
                ->log($this->resultHandler, __METHOD__);

            $value = $finalizeResult->isSuccess() ? $finalizeResult->getValue() : null;
            // The finished step list goes out before the closing write, which keeps it.
            if ($stages !== null && $reachedEveryFile) {
                $stages->finished();
                $this->progressBridge->writeSteps(95, BatchRunStages::FINALIZING_LINE);
            }
            // The closing line counts the rows and names the blocked ones in the task's own
            // words, as a run the worker starts does through BatchTaskAdapter.
            $summary = $value instanceof TaskRunSummary ? $value->failingUnseenFiles()->inWords($definition->getResultWording()) : null;

            // Terminal status is a lifecycle transition, so only the job's owner performs
            // it. A standalone CLI invocation owns the job it created and marks it terminal
            // here, or the job and the dashboard's progress bar never leave running at 95%.
            // When TASK_JOB_ID was inherited from a parent worker that shells out to
            // run.php, that worker is the single lifecycle authority and marks terminal
            // status itself, so this child must not race it.
            if ($ownsTaskJob) {
                $this->taskJobLifecycle->finalize(
                    $taskJobId,
                    $taskKey,
                    $targetPaths,
                    TaskTerminalVerdict::fromOutcome($summary),
                    $summary,
                )->log($this->resultHandler, __METHOD__);
                $this->taskJobLifecycle->endLiveLog($taskJobId);
            }
        }

        // Tear down the progress bridge, releasing the signal handlers and the output buffer,
        // once the run's last step is written.
        $this->progressBridge->teardown();

        // The job's closing event and the file list say what failed, so this line adds no event.
        $verdict = TaskTerminalVerdict::fromOutcome($summary ?? $this->finalizer->summary()->failingUnseenFiles()->inWords($definition->getResultWording()));

        return $verdict->reportsFailure()
            ? Result::runtimeFailure($verdict->message, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class))
            : Result::success('Batch task completed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Ends a run whose Cancel it read between two groups as a Ctrl+C ends it: the run's log is
     * kept, the results it holds are written, the files it did not reach are marked, and the job
     * ends canceled. The command line then exits as after a run that ended.
     *
     * @return Result<null>
     */
    private function endCanceled(int $taskJobId, string $taskKey): Result
    {
        $this->finalizer->finalize($taskJobId, $taskKey)->log($this->resultHandler, __METHOD__);
        $this->progressBridge->endCanceledByCancel();
        $this->taskJobLifecycle->endLiveLog($taskJobId);
        $this->progressBridge->teardown();

        return Result::noOp(sprintf('Job #%d was canceled.', $taskJobId), LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Bind the progress bridge to the job, installing the output capture and the signal
     * handlers, and return it as the run's listener. With no job to report against, return
     * a no-op listener so the processor runs inert.
     *
     * @param string[] $targetPaths
     */
    private function resolveProgressListener(?int $taskJobId, string $taskKey, array $targetPaths, ?BatchRunStages $stages): BatchProgressListener
    {
        if ($taskJobId === null) {
            return new NullBatchProgressListener();
        }

        $this->progressBridge->register($taskJobId, $taskKey, $targetPaths, $stages);
        return $this->progressBridge;
    }

    /**
     * Handle an exception during BatchProcessor execution: tear down the CLI process hooks,
     * mark the job failed when this process owns it, log, and re-throw.
     *
     * @param string[] $targetPaths
     * @return Result<never>
     */
    private function handleBatchException(
        \Throwable $e,
        string     $taskKey,
        array      $targetPaths,
        ?int       $taskJobId,
        bool       $ownsTaskJob,
    ): Result {
        // Release the output buffer and the signal handlers. The captured output is used
        // only on the success path, so it is discarded here.
        $this->progressBridge->teardown();

        // Only the job's owner marks terminal status. When TASK_JOB_ID was inherited from a
        // parent worker, this child re-throws below, so the parent observes the non-zero
        // exit and marks the job failed itself. The child must not race that single
        // lifecycle authority.
        if ($taskJobId !== null && $ownsTaskJob) {
            // @phpstan-ignore-next-line (the result is logged inside TaskJobLifecycle)
            $this->taskJobLifecycle->finalize(
                $taskJobId,
                $taskKey,
                $targetPaths,
                TaskTerminalVerdict::failed('CLI task failed: ' . $e->getMessage()),
            );
        }

        $this->logger->error('Task failed with exception: ' . $e->getMessage()
            . ' in ' . LogText::path($e->getFile()) . ':' . $e->getLine(), LogChannel::CLI);
        if ($taskJobId !== null && $ownsTaskJob) {
            $this->taskJobLifecycle->endLiveLog($taskJobId);
        }

        // Re-throw so the CLI exits with an error code and a stack trace.
        // @phpstan-ignore-next-line (a CLI entry point re-throws to exit with an error code and show the stack trace)
        throw $e;
    }
}
