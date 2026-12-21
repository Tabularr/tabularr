<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Config\Cli\RunOptions;
use App\Core\Database\MainDatabase;
use App\Core\Events\EventFlusher;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Process\PhpCliCommand;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Support\StoppedRunEvent;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Logging\StoppedRunLog;

/**
 * Thin runner for bin/task-worker.php, the detached subprocess the web GUI spawns to run
 * one task job.
 *
 * It owns the orphan-finalization guard, the fatal-shutdown handler and the mapping from
 * result to exit code.
 */
final class TaskWorkerRunner
{
    /** The types of a PHP error that ends the process. */
    private const int ENDING_ERRORS = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR;

    private bool $workerFinishedNormally = false;

    public function __construct(
        private readonly TaskWorkerService          $taskWorkerService,
        private readonly TaskJobRepository          $taskJobRepository,
        private readonly TaskJobLifecycleRepository $taskJobLifecycleRepository,
        private readonly MainDatabase            $mainDatabase,
        private readonly LoggerInterface   $logger,
        private readonly ResultHandler     $resultHandler,
        private readonly EventFlusher      $eventFlusher,
        private readonly StoppedRunLog     $stoppedRunLog,
        private readonly StoppedRunEvent   $stoppedRunEvent,
        private readonly RunOptions        $runOptions,
        private readonly RunStopSignal     $runStopSignal,
    ) {}

    /**
     * Parse CLI args, run the job, install the orphan-finalize shutdown guard,
     * and return the process exit code.
     *
     * @param string[] $argv Raw $GLOBALS['argv']
     * @return int Exit code (0 success, 1 failure)
     */
    public function run(array $argv): int
    {
        // The job id is the one positional argument, as TaskWorkerLauncher passes it.
        // cli_boot() refuses an option it does not know, so a named form never reaches here.
        $jobId = isset($argv[1]) ? (int) $argv[1] : 0;
        if ($jobId < 1) {
            fwrite(STDERR, "Missing job ID (use task-worker.php 123)\n");
            return 1;
        }

        // A POSIX worker owns its process group so stopping it also stops its children. The
        // job still runs without one, because only the kill loses the children.
        if (function_exists('posix_setsid') && posix_getpgrp() !== getmypid() && @posix_setsid() === -1) {
            $this->logger->warning('Could not give the task worker its own process group. Stopping it will leave its child processes running.', LogCategory::forClass(self::class));
        }

        // Startup banner. PHP_BINARY is empty under an embedded SAPI such as FrankenPHP's
        // php-cli, so the SAPI is named beside it.
        $this->logger->verbose(sprintf(
            'Starting worker for job #%d using db=%s sapi=%s php=%s pid=%d.',
            $jobId,
            LogText::path($this->mainDatabase->getDatabasePath()),
            PHP_SAPI,
            PhpCliCommand::hostBinary(),
            function_exists('getmypid') ? (int) getmypid() : 0,
        ), LogCategory::forClass(self::class));

        // Install the orphan-finalize shutdown guard.
        $this->registerShutdownGuard($jobId);
        $this->logger->debug('Shutdown guard installed for job #' . $jobId, LogCategory::forClass(self::class));

        // Cancel asks the worker to stop with a signal of its own before it ends it, and the
        // worker then writes the results its run holds, so the run keeps every file it finished.
        $this->runStopSignal->install();

        // Run the job.
        $this->logger->debug('Calling TaskWorkerService::runJob for job #' . $jobId, LogCategory::forClass(self::class));
        try {
            $result = $this->taskWorkerService->runJob($jobId);
        } catch (\Throwable $e) {
            $this->finalizeOrphanedJob($jobId, 'Worker crashed: ' . $e->getMessage());
            $this->workerFinishedNormally = true;
            $this->logger->error('Unhandled exception: ' . $e->getMessage(), LogCategory::forClass(self::class));
            return 1;
        }
        $this->logger->debug('TaskWorkerService::runJob returned for job #' . $jobId, LogCategory::forClass(self::class));

        $this->workerFinishedNormally = true;

        // Each run's finished line and peak memory are logged by TaskWorkerService as the run
        // ends, because this worker may have taken other runs after the first.
        $this->resultHandler->log($result, __METHOD__);

        return $result->isFailure() ? 1 : 0;
    }

    // Job id parsing, and orphan finalization as the fail-safe for a crash or a fatal exit.

    /**
     * Mark a still running or queued job failed, or canceled, on a fatal exit.
     *
     * It is called from the shutdown function on a fatal shutdown, or from the catch block
     * on an unhandled exception mid-run.
     */
    private function finalizeOrphanedJob(int $jobId, string $reason): void
    {
        $jobResult = $this->taskJobRepository->getById($jobId);
        if ($jobResult->isFailure()) {
            $this->resultHandler->log($jobResult, __METHOD__);
            return;
        }

        /** @var \App\Tasks\Jobs\TaskJob $job */
        $job = $jobResult->getValue();
        $status = $job->status;

        if (JobLifecycle::tryFrom($status)?->isTerminal()) {
            return;
        }

        $cancelRequested = !empty($job->cancelRequestedAt);
        $finalStatus = $cancelRequested ? 'canceled' : 'failed';
        $message = $cancelRequested
            ? 'Worker exited before cancellation was finalized.'
            : $reason;

        $finished = $this->taskJobLifecycleRepository->markFinished($jobId, $finalStatus, $message)
            ->log($this->resultHandler, __METHOD__);
        // The run's start row may be on the Events page already, so its end is recorded too.
        // The error above is the technical line, so a failure reads as "'<label>' failed.".
        $this->stoppedRunEvent->record(
            $jobId,
            JobLifecycle::from($finalStatus),
            $cancelRequested ? "Canceled '%s'." : "'%s' failed.",
            LogLevel::Error,
        );
        // The shutdown flush cli_boot() registered has already run when the guard calls this.
        $this->eventFlusher->flush();
        // The run's lines this process held in memory never reach its saved log on this path,
        // so the live log every process of the run wrote is kept instead. It comes last,
        // because after a memory exhaustion reading it may fail too.
        if ($finished->isSuccess()) {
            $this->stoppedRunLog->keep($jobId);
        }
    }

    /**
     * Register a shutdown function that fires on a fatal or unexpected exit, such as an OOM
     * or a segfault-like condition where the try and catch never runs.
     *
     * It is a no-op when the worker finished normally.
     */
    private function registerShutdownGuard(int $jobId): void
    {
        register_shutdown_function(function () use ($jobId): void {
            if ($this->workerFinishedNormally) {
                return;
            }

            // PHP also keeps the last warning, a suppressed one included, which ended nothing.
            $lastError = error_get_last();
            $reason = 'Worker exited unexpectedly.';
            if (is_array($lastError) && ($lastError['type'] & self::ENDING_ERRORS) !== 0 && $lastError['message'] !== '') {
                $reason = 'Worker fatal shutdown: ' . Cast::toString($lastError['message']);
            }
            // A memory exhaustion reads as an opaque fatal without these two figures, and it
            // is the one failure whose cause is a setting the user can change.
            $reason .= sprintf(
                ' (peak_memory=%s, limit=%s)',
                $this->formatBytes(memory_get_peak_usage(true)),
                (string) ini_get('memory_limit'),
            );
            // The run's log scope never closed, and the lines from here on are the worker's own.
            $this->runOptions->endRunLogFile();
            $this->finalizeOrphanedJob($jobId, $reason);
        });
    }

    /** Human-readable byte size for the run banners, at MB granularity. */
    private function formatBytes(int $bytes): string
    {
        return (string) (int) round($bytes / 1048576) . 'M';
    }
}
