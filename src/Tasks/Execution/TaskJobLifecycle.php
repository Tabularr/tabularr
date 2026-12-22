<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Core\Logging\LiveLogSink;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\Events\TaskProgressEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultSnapshot;
use App\Tasks\Execution\Models\TaskRunSummary;
use App\Tasks\Execution\Models\TaskTerminalVerdict;
use App\Tasks\Execution\Support\DesktopNotice;
use App\Tasks\Execution\Support\TaskRunEventRecorder;
use App\Tasks\Jobs\RunFolderHold;
use App\Tasks\Jobs\TaskJobLifecycleRepository;

/**
 * Single owner of the job state transitions every task-execution path uses.
 *
 * It owns the create, mark running, attach pid and publish running-event sequence, and the
 * mark finished and publish final-event sequence, shared by BatchTaskCliExecutor,
 * SystemTaskCliExecutor, LibraryScanCliRunner and TaskWorkerService.
 */
final class TaskJobLifecycle
{
    public function __construct(
        private readonly TaskJobLifecycleRepository $taskJobLifecycleRepository,
        private readonly MercurePublisher           $mercurePublisher,
        private readonly ResultHandler     $resultHandler,
        private readonly LoggerInterface   $logger,
        private readonly TaskRegistry      $taskRegistry,
        private readonly TaskRunEventRecorder $runEvents,
        private readonly LiveLogSink $liveLogSink,
        private readonly AwaitedOutages $awaitedOutages,
        private readonly RunFolderHold $folderHold,
    ) {}

    /**
     * Create a CLI-owned job as running with this process as its worker, publish the initial
     * running event, and return the job id.
     *
     * It sets TASK_JOB_ID in the environment so a nested process can discover it.
     *
     * @param string[] $targetPaths
     * @param array<string, mixed> $options The options the run resolved, which the job keeps
     *        as a launch keeps them, so its card shows what ran.
     * @param list<string>|null $startedOn What the person started the run on, which the Events page
     *        names, such as the files of `--file` whose folders the job records, or null for the
     *        target paths themselves.
     * @return Result<int> The new job ID on success.
     */
    public function openCliJob(string $taskKey, array $targetPaths, string $triggerSource = 'cli', array $options = [], ?array $startedOn = null): Result
    {
        $definition = $this->taskRegistry->get($taskKey);
        $jobResult = $this->taskJobLifecycleRepository->createJob([
            'preset_snapshots' => [],
            'task_key'        => $taskKey,
            // Running from the start, with this process as its worker. A run written as
            // queued and marked running a moment later could be claimed by a drain in that
            // moment, and the worker the drain starts would run it beside this process.
            'status'         => 'running',
            'worker'         => ProcessIdentity::current(),
            'target_paths'   => $targetPaths,
            'trigger_source' => $triggerSource,
            'options'        => $options,
            'result_snapshot' => $definition?->getResultSnapshot() ?? TaskResultSnapshot::forProfile(TaskResultProfile::Mutation),
            'result_columns' => $definition?->getResultColumns() ?? [],
        ]);

        if ($jobResult->isFailure()) {
            $this->logger->warning('Failed to create a run for ' . (LogText::name($definition?->getLabel() ?? $taskKey)), LogCategory::forClass(self::class));
            $this->resultHandler->log($jobResult, __METHOD__);
            return $jobResult;
        }

        $jobId = $jobResult->getValue();
        putenv('TASK_JOB_ID=' . $jobId);

        $targetPathsStr = !empty($targetPaths) ? implode(', ', $targetPaths) : '(none)';
        $this->logger->debug("[TaskJobLifecycle] Created job: id=$jobId, task=$taskKey, paths=$targetPathsStr");

        // Publish the initial progress and event.
        $runningPath = !empty($targetPaths) ? (string) $targetPaths[0] : null;
        $this->taskJobLifecycleRepository->updateProgress($jobId, 'running', 5, 'CLI task started.')
            ->log($this->resultHandler, __METHOD__);

        $runningEvent = TaskProgressEvent::make(
            $jobId,
            'running',
            5,
            'CLI task started.',
            $runningPath,
            $taskKey,
            ['trigger_source' => $triggerSource],
        );

        $this->mercurePublisher->publishTaskEvent($jobId, $runningEvent)
            ->log($this->resultHandler, __METHOD__);

        $definition = $this->taskRegistry->get($taskKey);
        if ($definition !== null) {
            $this->folderHold->begin($jobId, $definition);
            $this->runEvents->started($jobId, $triggerSource, $definition, $startedOn ?? array_values($targetPaths));
        }

        return Result::successWithInt($jobId, 'Job opened and announced.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Attach the current worker PID to an existing job.
     *
     * @return Result<null>
     */
    /** @return Result<null> */
    public function attachWorkerPid(int $jobId): Result
    {
        $worker = ProcessIdentity::current();
        $this->logger->debug('attachWorkerPid: jobId=' . $jobId . ' pid=' . $worker->pid . ' start=' . $worker->startMark, LogCategory::forClass(self::class));
        if ($worker->isSet()) {
            /** @var Result<null> */
            return $this->taskJobLifecycleRepository->updateWorkerPid($jobId, $worker);
        }

        return Result::noOp('No PID available.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Write a finished run to its job: the result counts, the sweep of job_files that never
     * resolved, and the terminal status.
     *
     * The one place either process does it, so a CLI-owned job and a worker-run job end in
     * the same state. The counts come from the run's TaskRunSummary for a batch task and a
     * system task alike, so a task that returns a summary never reports 0 of 0, or from a
     * system task's {@see SystemTaskCount}. A running batch's progress writes carry the tally
     * so far, and this final write replaces it. A system task's count also writes its words
     * into the run's result snapshot, which the Task Dashboard reads the count in. The job keeps
     * its message only when the verdict needs attention. A run that could only not read some
     * connections waits for the connection monitor in {@see AwaitedOutages}.
     */
    public function recordTerminal(int $jobId, TaskTerminalVerdict $verdict, ?TaskOutcome $outcome): void
    {
        $this->recordCounts($jobId, $outcome);

        $this->taskJobLifecycleRepository->finalizeUnresolvedJobFiles($jobId, $verdict->status)
            ->log($this->resultHandler, __METHOD__);
        $this->taskJobLifecycleRepository->markFinished($jobId, $verdict->status, $verdict->storedMessage(), $verdict->cause, $verdict->messageIsFailureCount)
            ->log($this->resultHandler, __METHOD__);
        $this->awaitedOutages->keep($jobId, $verdict->waitsFor);
    }

    /**
     * Writes the counts a run's outcome holds to its job, and a system task's words to its result
     * snapshot, which replace the tally so far that a running batch's progress writes carry. A
     * run that ends because it read a stop calls this before its canceled write too, because the
     * canceled sentence on the Task Dashboard is made from these counts, and the last progress
     * write can come before the file the run finished last.
     */
    public function recordCounts(int $jobId, ?TaskOutcome $outcome): void
    {
        $summary = $outcome instanceof TaskRunSummary ? $outcome : null;
        $count = $outcome instanceof SystemTaskOutcome ? $outcome->count : null;
        if ($count !== null) {
            $whole = $count->storedWhole();
            $this->taskJobLifecycleRepository->updateResultCounts($jobId, [
                'total'     => $whole,
                'evaluated' => $whole - max(0, $count->failed),
                'failed'    => max(0, $count->failed),
                'changed'   => max(0, $count->part),
                'matched'   => max(0, $count->added),
            ])->log($this->resultHandler, __METHOD__);
            $this->taskJobLifecycleRepository->updateResultSnapshot($jobId, new TaskResultSnapshot(TaskResultProfile::System, $count->wording()))
                ->log($this->resultHandler, __METHOD__);
        }
        if ($summary !== null && $summary->words->profile === TaskResultProfile::System && $summary->words->row !== '') {
            $this->taskJobLifecycleRepository->updateResultSnapshot($jobId, new TaskResultSnapshot(TaskResultProfile::System, $summary->words))
                ->log($this->resultHandler, __METHOD__);
        }
        if ($summary !== null) {
            $this->taskJobLifecycleRepository->updateResultCounts($jobId, [
                'total'        => $summary->total,
                'evaluated'    => $summary->evaluated,
                'failed'       => $summary->failed,
                'skipped'      => $summary->skipped,
                'deferred'     => $summary->deferred,
                'changed'      => $summary->changed,
                'matched'      => $summary->matched,
                'would_change' => $summary->wouldChange,
                'scope_file_count' => $summary->scopeFileCount,
            ])->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * Finish a CLI-owned job the way the worker finishes one: the shared terminal write, the
     * closing progress line, at 100 percent for a completed run and at the percent reached for
     * any other, and the Events page row.
     *
     * @param string[] $targetPaths
     * @return Result<null>
     */
    public function finalize(
        int                 $jobId,
        string              $taskKey,
        array               $targetPaths,
        TaskTerminalVerdict $verdict,
        ?TaskOutcome        $outcome = null,
        string              $triggerSource = 'cli',
    ): Result {
        $this->recordTerminal($jobId, $verdict, $outcome);

        $this->taskJobLifecycleRepository->updateProgress($jobId, $verdict->status, 100, $verdict->message)
            ->log($this->resultHandler, __METHOD__);
        $percent = 100;
        if (!JobLifecycle::statusEndsAtFullPercent($verdict->status)) {
            $percent = $this->taskJobLifecycleRepository->storedPercent($jobId) ?? 0;
        }

        $finalEvent = TaskProgressEvent::make(
            $jobId,
            $verdict->status,
            $percent,
            $verdict->message,
            $targetPaths !== [] ? (string) $targetPaths[0] : null,
            $taskKey,
            ['trigger_source' => $triggerSource, ...DesktopNotice::extra($triggerSource, $outcome)],
        );
        $this->mercurePublisher->publishTaskEvent($jobId, $finalEvent)
            ->log($this->resultHandler, __METHOD__);

        $definition = $this->taskRegistry->get($taskKey);
        if ($definition !== null) {
            $this->runEvents->finished($jobId, $triggerSource, $definition, $verdict->status, $verdict->message, $outcome);
        }

        $this->logger->debug("[TaskJobLifecycle] Job $jobId finalized as {$verdict->status}.");

        return Result::success('Job finalized.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Removes the job's live file once its last line is written and its saved log is
     * stored. The viewer reads the saved log as soon as the file is gone, so the process
     * that runs the job calls this after its own last flush, and a later line this process
     * logs for the job goes nowhere live.
     */
    public function endLiveLog(int $jobId): void
    {
        $this->liveLogSink->end($jobId);
    }
}
