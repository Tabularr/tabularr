<?php

declare(strict_types=1);

namespace App\Tasks\Cli;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Logging\TaskLogCapture;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Execution\Models\TaskRunSummary;
use App\Tasks\Execution\RunWait;
use App\Tasks\Logging\TaskLogRepository;

/**
 * Post-task finalization for a CLI batch run.
 *
 * It flushes the per-job log buffer and builds the typed run summary the worker uses to
 * mark terminal status. It marks no job status and writes no result_* columns, because
 * TaskWorkerService is the single lifecycle and result-accounting authority and does both
 * from the returned summary.
 *
 * Two neighboring responsibilities live earlier in the pipeline, per batch, keyed on typed
 * facts rather than a job-end history rescan. Browser row mutations are published from
 * typed {@see \App\Tasks\Batch\Results\MediaMutationFact}s by
 * {@see \App\Tasks\Batch\Progress\TaskRowMutationDispatcher}. MediaInfo re-population and
 * Servarr metadata carry-over are done by
 * {@see \App\Tasks\Batch\Processors\OutputFileReconciler}. There is no job-end Servarr
 * force-pull; add one through facts if it is ever wanted.
 */
class BatchTaskFinalizer
{
    public function __construct(
        private readonly ProcessState      $processState,
        private readonly LoggerInterface   $logger,
        private readonly TaskLogCapture    $taskLogCapture,
        private readonly TaskLogRepository $taskLogRepository,
        private readonly RunWait $runWait,
    ) {}

    /**
     * Run the batch-specific finalization for a CLI task: flush the per-job log buffer and
     * return the typed run summary the worker, the single lifecycle authority, uses to mark
     * terminal status. It marks no job status and writes no result_* columns.
     *
     * @return Result<TaskRunSummary>
     */
    public function finalize(int $taskJobId, string $taskName, bool $repeatsAutomatically = false): Result
    {
        // TaskWorkerService, the single result-accounting authority, persists the result
        // counts from the TaskRunSummary this method returns, so one code path writes counts
        // for batch and system tasks alike. This method only aggregates.

        // Flush the job-level log buffer. This is batch-specific, because the per-job log
        // lives in runtime.db. TaskWorkerService, the single lifecycle authority, owns the
        // terminal status, the job_files sweep and the final progress event.
        try {
            $jobLog = $this->taskLogCapture->flushJobLogBuffer($taskJobId);
            // A run that waited and looks again keeps the log of each earlier look before it.
            if ($jobLog !== null && $this->runWait->resumed()) {
                $this->taskLogRepository->appendJobLog($taskJobId, $jobLog);
            } elseif ($jobLog !== null) {
                $this->taskLogRepository->writeJobLog($taskJobId, $jobLog);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Failed to write the task log: ' . $e->getMessage(), LogChannel::CLI);
        }

        // Build the run summary the worker marks terminal status from.
        $summary = $this->summary($repeatsAutomatically);
        $this->logger->debug(sprintf(
            'Finalized job %d (%s): %s.',
            $taskJobId,
            LogText::name($taskName),
            $summary->terminalMessage(),
        ), LogCategory::forClass(self::class));

        return Result::successWithObject($summary, 'Finalization complete.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many files of the run failed so far, which the run's Process Files step reads when the
     * run's files are worked through, before the run is finalized.
     */
    public function failedCount(): int
    {
        return $this->processState->getTotalFailed();
    }

    /**
     * Whether the run's time limit stopped or skipped a file, so the run did not reach every file
     * and its Process Files step stays unended, as a run that read a Stop leaves it. A per-file
     * limit stops one file and the run goes on, so it is not counted here.
     */
    public function stoppedAtTheRunTimeLimit(): bool
    {
        return $this->processState->getRunTimeLimitReachedSeconds() > 0;
    }

    /** The run's summary alone, for a run with no job to finalize. */
    public function summary(bool $repeatsAutomatically = false): TaskRunSummary
    {
        return TaskRunSummary::fromProcessState($this->processState, $repeatsAutomatically);
    }
}
