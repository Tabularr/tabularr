<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Progress;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\TaskLogCapture;
use App\Core\Utils\PerfTrace;
use App\Core\Utils\ResultHandler;
use App\Tasks\Batch\Contracts\BatchProgressListener;
use App\Tasks\Execution\History\TaskRunHistory;
use App\Tasks\Logging\FileLogMarker;
use App\Tasks\Logging\TaskLogRepository;
use Closure;

/**
 * Per-run writer of the inconsequential outcomes, skips and evaluated no-ops, which writes the
 * results of a group of files at once and sends their live status messages with them, about one
 * message for each status for a hundred files.
 *
 * A group is written when {@see $maxItems} files wait, when its first file has waited
 * {@see $maxAgeSeconds}, as the next file ends or starts ({@see flushIfDue()}), or at run end,
 * where BatchProcessor::run() calls
 * {@see \App\Tasks\Batch\Processors\BatchItemProcessor::flushDeferredResolutions()} in a
 * `finally`. One transaction for a hundred files costs a fast run far less than one for each file.
 *
 * While a group waits it is held in {@see RunStopWrites}, so a Cancel, a Ctrl+C, or a service stop
 * that a handler can catch writes it before the process ends, and a file the run finished never
 * reads as not reached. A worker killed outright, or a machine that goes down, loses the group
 * that waits, at most a second of quick files: those files read as if the run had not reached
 * them. A consequential outcome, meaning Failed, changed, matched, wouldChange, needsUpdate or
 * trash files present, never reaches this writer:
 * {@see \App\Tasks\Batch\Processors\BatchItemProcessor} writes and emits those itself.
 *
 * Entries are {@see DeferredResolution} scalars, never a TaskRunFile reference, so a mid-batch
 * `gc_collect_cycles()` can reclaim the batch's objects while entries wait here.
 *
 * Built per run by {@see \App\Tasks\Batch\Processors\BatchItemProcessorFactory::create()},
 * with no container registration, because it is per-run state like its FileMutationClaim and
 * TaskResultRecorder siblings.
 */
final class DeferredResolutionBuffer
{
    /** @var list<DeferredResolution> */
    private array $entries = [];

    /** Monotonic time of the first entry of the group that waits. */
    private float $firstAppendAt = 0.0;

    /** The number {@see RunStopWrites} holds this writer by while a group waits, or 0. */
    private int $heldAs = 0;

    /**
     * @param Closure(): float $clock Injected so the age trigger is unit-testable without
     *                                sleeps. The factory supplies `MonotonicClock::now(...)`.
     */
    public function __construct(
        private readonly TaskRunHistory $taskRunHistory,
        private readonly TaskLogRepository $taskLogRepository,
        private readonly TaskLogCapture $taskLogCapture,
        private readonly BatchProgressListener $progressListener,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly int $maxItems,
        private readonly float $maxAgeSeconds,
        private readonly Closure $clock,
        private readonly ?RunStopWrites $stopWrites = null,
    ) {}

    /**
     * Adds one inconsequential resolution to the group that waits, and writes the group when a
     * count or age trigger fires. The caller, BatchItemProcessor, guarantees the entry is a no-op
     * with a media_file_id of 1 or more.
     */
    public function add(DeferredResolution $entry): void
    {
        if ($this->entries === []) {
            $this->firstAppendAt = ($this->clock)();
            if ($this->stopWrites !== null) {
                $this->heldAs = $this->stopWrites->hold($this->flush(...));
            }
        }
        $this->entries[] = $entry;

        if (count($this->entries) >= $this->maxItems) {
            $this->flush();
            return;
        }
        $this->flushIfDue();
    }

    /**
     * Writes the group that waits once its first file has waited {@see $maxAgeSeconds}. The run
     * also calls it as a file starts, so a group is not held through the files after it.
     */
    public function flushIfDue(): void
    {
        if ($this->entries !== [] && ($this->clock)() - $this->firstAppendAt >= $this->maxAgeSeconds) {
            $this->flush();
        }
    }

    /**
     * Writes every resolution that waits, then sends their status messages, and forgets them. It
     * is idempotent, since nothing waiting writes nothing, and it clears the group even when a
     * write fails. Failures are logged through Result::log() rather than thrown, so a write cannot
     * interrupt the run. The signals that stop a run wait while the group is written, so a stop's
     * handler never writes it a second time.
     */
    public function flush(): void
    {
        if ($this->entries === []) {
            return;
        }
        RunStopWrites::quietly(function (): void {
            // Detach the group up front, so a re-entrant or double flush writes nothing twice.
            $entries = $this->entries;
            $this->entries = [];
            $this->firstAppendAt = 0.0;
            if ($this->heldAs > 0) {
                $this->stopWrites?->release($this->heldAs);
                $this->heldAs = 0;
            }
            $this->write($entries);
            $this->send($entries);
        });
    }

    /**
     * Writes the group's results.
     *
     * The order is fixed. First a main-connection transaction for the job_files and
     * task_processed_files writes, producing the per-entry history ids. Then a separate task-log
     * transaction for the per-file log text, so a failed log write cannot roll back the
     * already-durable statuses.
     *
     * @param list<DeferredResolution> $entries
     */
    private function write(array $entries): void
    {
        // Step 1: the run's file list and task_processed_files, in one transaction. A file
        // with a log keeps a job_files row for the log to land on.
        $historyEntries = [];
        foreach ($entries as $entry) {
            $historyEntries[] = [
                'mediaFileId'  => $entry->mediaFileId,
                'status'       => $entry->status,
                'writeHistory' => $entry->writeHistory,
                'matched'      => $entry->matched,
                'report'       => $entry->reportJson,
                'effect'       => $entry->effect,
                'keepDetail'   => trim($entry->fileLog) !== '',
            ];
        }
        $perfMark = PerfTrace::mark();
        $written = $this->taskRunHistory->addResolvedBatch($historyEntries)->log($this->resultHandler, __METHOD__);
        PerfTrace::add('flush_db', $perfMark);
        /** @var array<int, int|false> $historyIds */
        $historyIds = $written->isSuccess() ? $written->getValue() : [];

        // Step 2: the files' logs, in a transaction of their own on the same connection. Each is
        // stored once in job_files.raw_output and the job log carries a marker, or, when its
        // history row or the log write failed, the item's own __file_log was cleared at defer
        // time, so the captured text is folded into the job log inline, which is the no-loss
        // contract persistFileLog() honors.
        $logWrites = [];
        foreach ($entries as $i => $entry) {
            if (trim($entry->fileLog) === '') {
                continue;
            }
            $historyId = $historyIds[$i] ?? false;
            if ($historyId === false || $historyId < 1) {
                $this->taskLogCapture->appendJobLogLine($entry->fileLog);
                continue;
            }
            $logWrites[] = ['jobFileId' => $historyId, 'rawOutput' => $entry->fileLog];
        }
        if ($logWrites === []) {
            return;
        }
        $logged = $this->taskLogRepository->writeFileLogBatch($logWrites)->log($this->resultHandler, __METHOD__);
        /** @var array<int, bool> $loggedOk */
        $loggedOk = $logged->isSuccess() ? $logged->getValue() : [];
        foreach ($logWrites as $j => $logWrite) {
            $this->taskLogCapture->appendJobLogLine(($loggedOk[$j] ?? false) === true
                ? FileLogMarker::line($logWrite['jobFileId'])
                : $logWrite['rawOutput']);
        }
    }

    /**
     * Sends the group's status messages, strictly after its results are written.
     *
     * @param list<DeferredResolution> $entries
     */
    private function send(array $entries): void
    {
        // One batched signal per status group rather than one publish per entry, so a full flush
        // is a couple of hub calls instead of a hundred, each of which is a cURL POST whenever a
        // monitor or Media Table tab is watching. A reason can be one file's own, such as its
        // bitrate, so the reasons travel with the group rather than splitting it.
        $statusGroups = [];
        $reasons = [];
        foreach ($entries as $entry) {
            $key = $entry->status . "\0" . $entry->lane;
            $statusGroups[$key][] = $entry->mediaFileId;
            if ($entry->reason !== '') {
                $reasons[$key][$entry->mediaFileId] = $entry->reason;
            }
        }
        $perfMark = PerfTrace::mark();
        foreach ($statusGroups as $key => $mediaFileIds) {
            [$status, $lane] = explode("\0", $key);
            try {
                $this->progressListener->onFileStatusBatch($status, $mediaFileIds, $lane, $reasons[$key] ?? []);
            } catch (\Throwable $e) {
                $this->logger->warning('status batch emit failed: ' . $e->getMessage(), LogCategory::forClass(self::class));
            }
        }
        PerfTrace::add('flush_emit', $perfMark);
    }
}
