<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Locking;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Tasks\Jobs\TaskQueueRepository;

/**
 * Per-file exclusivity guard for file-mutating tasks, backed by the task database rather
 * than an OS advisory lock. A claim holds the files the change moves along too.
 *
 * Two file-mutating workers must never edit the same media file at once. Both would read
 * the same original, both would install their own copy, and the last writer would win.
 * A claim is acquired by setting the file's `runtime.job_listed_files` row to
 * {@see \App\Tasks\Execution\History\JobFileState::Processing} through
 * {@see TaskQueueRepository::tryClaimFileForProcessing()}, a
 * check-and-set that serializes claimers on runtime.db's writer lock. On contention it
 * block-waits up to a timeout, so the loser of a collision waits for the winner. A claim
 * held by a dead worker counts as free, by the PID liveness check in the repository, and
 * is swept by the ghost-job reconcile, so a crashed worker never blocks a file
 * permanently.
 *
 * Built per run by {@see \App\Tasks\Batch\Processors\BatchItemProcessorFactory}, bound to
 * that run's job id, and carried on the {@see \App\Tasks\Batch\Models\BatchContext}.
 */
final class FileMutationClaim
{
    private readonly int $pollIntervalMicros;

    public function __construct(
        private readonly TaskQueueRepository $taskQueueRepository,
        private readonly LoggerInterface     $logger,
        private readonly int                 $jobId,
        private readonly \App\Tasks\Execution\TaskDeadline $taskDeadline,
        int                 $pollIntervalMicros = SettingsRegistry::TASK_FILE_CLAIM_POLL_INTERVAL_MICROS,
    ) {
        $this->pollIntervalMicros = max(1000, $pollIntervalMicros);
    }

    /**
     * Acquire an exclusive claim for the file and the files it moves along, block-waiting up to
     * $timeoutSeconds.
     *
     * Returns success once every one is claimed, or a failure when one stays claimed by a live
     * worker past the timeout, so the caller records the file as errored rather than
     * editing it under contention.
     *
     * @param list<string> $alongPaths Other files the change moves with this one.
     * @return Result<null>
     */
    public function acquire(int $mediaFileId, ?string $filePath, int $timeoutSeconds, array $alongPaths = []): Result
    {
        $seconds = min(max(0, $timeoutSeconds), $this->taskDeadline->secondsLeft() ?? INF);
        $deadline = hrtime(true) / 1_000_000_000 + $seconds;

        while (true) {
            $result = $this->taskQueueRepository->tryClaimFileForProcessing($this->jobId, $mediaFileId, $filePath, $alongPaths);
            if ($result->isFailure()) {
                // Hard DB error. The batch loop marks the item errored.
                return $result;
            }
            if ($result->getValue() === true) {
                return Result::success('File claimed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }
            if (hrtime(true) / 1_000_000_000 >= $deadline) {
                // The first line is the cause the task monitor groups failures by, so the
                // file's identity goes on the second.
                return Result::runtimeFailure(
                    'Another task kept the file locked for ' . $timeoutSeconds . " s\n"
                    . ($mediaFileId > 0 ? 'media_file_id ' . $mediaFileId : LogText::path((string) $filePath)),
                )->withCategory(LogCategory::forClass(self::class));
            }
            usleep((int) min($this->pollIntervalMicros, max(0.0, ($deadline - hrtime(true) / 1_000_000_000) * 1_000_000)));
        }
    }

    /**
     * Release a previously acquired claim, reverting this run's `'processing'` marker so
     * the file is free for other workers. Best-effort: a failed release is logged and
     * never interrupts the batch, and the reconcile sweep is the backstop.
     *
     * @param list<string> $alongPaths The files the claim moved along.
     */
    public function release(int $mediaFileId, ?string $filePath, array $alongPaths = []): void
    {
        $result = $this->taskQueueRepository->releaseFileClaim($this->jobId, $mediaFileId, $filePath, $alongPaths);
        if ($result->isFailure()) {
            $this->logger->warning('Failed to release claim: ' . $result->getMessage(), LogCategory::forClass(self::class));
        }
    }
}
