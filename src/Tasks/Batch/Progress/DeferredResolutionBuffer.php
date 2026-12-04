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
 * Per-run buffer that collapses the per-file bookkeeping fsyncs for inconsequential
 * outcomes, skips and evaluated no-ops, into one batched transaction per hundred files or
 * so.
 *
 * Every entry added here still converges to its final `runtime.job_files` status. The gain
 * is batching the writes, one `BEGIN IMMEDIATE` and about one fsync for a hundred files,
 * rather than omitting them. A consequential outcome, meaning Failed, changed, matched,
 * wouldChange, needsUpdate or trash files present, never reaches this buffer:
 * {@see \App\Tasks\Batch\Processors\BatchItemProcessor} writes and emits those immediately.
 *
 * A flush fires when the buffer reaches {@see $maxItems} entries, when its oldest entry is
 * older than {@see $maxAgeSeconds}, or at run end, where BatchProcessor::run() calls
 * {@see \App\Tasks\Batch\Processors\BatchItemProcessor::flushDeferredResolutions()} in a
 * `finally`. It must not be flushed at the end of a batch: `BatchMode::SINGLE` produces batches
 * of one, so a per-batch flush recreates the per-file writes the buffer exists to remove.
 *
 * A hard kill exits mid-run and loses at most one buffer of inconsequential statuses. The
 * job is being marked canceled anyway, and the leftover rows read `queued`, which is already
 * what an unprocessed file in a canceled job reads as. The buffer is therefore not wired
 * into the signal handler, and that bound is the crash-safety argument for the split between
 * immediate and deferred writes.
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

    /** Monotonic time of the first append into the current, not yet flushed, buffer. */
    private float $firstAppendAt = 0.0;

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
    ) {}

    /**
     * Append one inconsequential resolution and flush when a count or age trigger fires. The
     * caller, BatchItemProcessor, guarantees the entry is a no-op with a media_file_id of 1
     * or more.
     */
    public function add(DeferredResolution $entry): void
    {
        if ($this->entries === []) {
            $this->firstAppendAt = ($this->clock)();
        }
        $this->entries[] = $entry;

        if (count($this->entries) >= $this->maxItems) {
            $this->flush();
            return;
        }
        if (($this->clock)() - $this->firstAppendAt >= $this->maxAgeSeconds) {
            $this->flush();
        }
    }

    /**
     * Write every buffered resolution and clear the buffer. It is idempotent, since an empty
     * buffer is a no-op, and self-clearing even on partial failure. Failures are logged
     * through Result::log() rather than thrown, so a flush cannot interrupt the run.
     *
     * The order is fixed. First a main-connection transaction for the job_files and
     * task_processed_files writes, producing the per-entry history ids. Then a separate
     * task-log transaction for the per-file log text, so a failed log write cannot roll back
     * the already-durable status convergence. Then the batched Mercure emits, one per status
     * group, strictly after the database is durable.
     */
    public function flush(): void
    {
        if ($this->entries === []) {
            return;
        }

        // Detach the batch up front, so a re-entrant or double flush writes nothing and the
        // buffer is empty afterwards whatever the writes below do.
        $entries = $this->entries;
        $this->entries = [];
        $this->firstAppendAt = 0.0;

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
        $batchResult = $this->taskRunHistory->addResolvedBatch($historyEntries)
            ->log($this->resultHandler, __METHOD__);
        PerfTrace::add('flush_db', $perfMark);
        /** @var array<int, int|false> $historyIds */
        $historyIds = $batchResult->isSuccess() ? $batchResult->getValue() : [];

        // Step 2: per-file logs, in a separate transaction on the same connection. Collect
        // the historyId and text pairs, hand them to the batched writer, then translate each
        // per-entry result into either a marker, when it persisted, or an inline fold, when
        // it failed. That is the no-loss contract persistFileLog() honors.
        $logWrites = [];
        foreach ($entries as $i => $entry) {
            if (trim($entry->fileLog) === '') {
                continue;
            }
            $historyId = $historyIds[$i] ?? false;
            if ($historyId === false || $historyId < 1) {
                // The history write failed, for this row or for the whole batch, so there is
                // no job_files row to attach the text to, and the item's own __file_log was
                // cleared at defer time. The captured text is folded inline here or it is
                // lost, which is the no-loss guarantee the failed-write branch below honors
                // for entries that did get a row.
                $this->taskLogCapture->appendJobLogLine($entry->fileLog);
                continue;
            }
            $logWrites[] = [
                'jobFileId' => $historyId,
                'rawOutput' => $entry->fileLog,
            ];
        }

        if ($logWrites !== []) {
            $writeResult = $this->taskLogRepository->writeFileLogBatch($logWrites)
                ->log($this->resultHandler, __METHOD__);
            /** @var array<int, bool> $writeOk */
            $writeOk = $writeResult->isSuccess() ? $writeResult->getValue() : [];

            foreach ($logWrites as $j => $write) {
                if (($writeOk[$j] ?? false) === true) {
                    // Stored once in job_files.raw_output, and the job log carries a marker.
                    $this->taskLogCapture->appendJobLogLine(FileLogMarker::line($write['jobFileId']));
                } else {
                    // The write failed, so the text is folded inline and nothing is lost.
                    $this->taskLogCapture->appendJobLogLine($write['rawOutput']);
                }
            }
        }

        // Step 3: emit, strictly after the database is durable. One batched signal per
        // status group rather than one publish per entry, so a full flush is a couple of hub
        // calls instead of a hundred, each of which is a cURL POST whenever a monitor or
        // Media Table tab is watching. A reason can be one file's own, such as its bitrate, so
        // the reasons travel with the group rather than splitting it.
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
