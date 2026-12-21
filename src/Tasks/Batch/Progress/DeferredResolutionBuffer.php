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
 * Per-run writer of the inconsequential outcomes, skips and evaluated no-ops, which writes each
 * file's result as the file ends and gathers only their live status messages, about one message
 * for each status for a hundred files.
 *
 * Each entry is written to `runtime.job_files` when it is added, so a Cancel, a worker that stops,
 * or a machine that goes down keeps the result of every file the run finished, and a file the run
 * finished never reads as not reached. A consequential outcome, meaning Failed, changed, matched,
 * wouldChange, needsUpdate or trash files present, never reaches this writer:
 * {@see \App\Tasks\Batch\Processors\BatchItemProcessor} writes and emits those itself.
 *
 * The status messages of the entries wait, and go out when {@see $maxItems} of them wait, when the
 * oldest is older than {@see $maxAgeSeconds}, or at run end, where BatchProcessor::run() calls
 * {@see \App\Tasks\Batch\Processors\BatchItemProcessor::flushDeferredResolutions()} in a
 * `finally`, so a fast run sends a couple of hub calls for a hundred files rather than one each. A
 * message lost to a hard kill costs nothing, because an open page reads the stored rows again.
 *
 * Entries are {@see DeferredResolution} scalars, never a TaskRunFile reference, so a mid-batch
 * `gc_collect_cycles()` can reclaim the batch's objects while their messages wait here.
 *
 * Built per run by {@see \App\Tasks\Batch\Processors\BatchItemProcessorFactory::create()},
 * with no container registration, because it is per-run state like its FileMutationClaim and
 * TaskResultRecorder siblings.
 */
final class DeferredResolutionBuffer
{
    /** @var list<array{int, string, string, string}> each waiting message's file, status, lane, and reason */
    private array $entries = [];

    /** Monotonic time of the first message that waits, not yet sent. */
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
     * Writes one inconsequential resolution now, and sends the waiting status messages when a
     * count or age trigger fires. The caller, BatchItemProcessor, guarantees the entry is a no-op
     * with a media_file_id of 1 or more.
     */
    public function add(DeferredResolution $entry): void
    {
        $this->write($entry);
        if ($this->entries === []) {
            $this->firstAppendAt = ($this->clock)();
        }
        $this->entries[] = [$entry->mediaFileId, $entry->status, $entry->lane, $entry->reason];

        if (count($this->entries) >= $this->maxItems) {
            $this->flush();
            return;
        }
        if (($this->clock)() - $this->firstAppendAt >= $this->maxAgeSeconds) {
            $this->flush();
        }
    }

    /**
     * Writes one resolution. Failures are logged through Result::log() rather than thrown, so a
     * write cannot interrupt the run.
     *
     * The order is fixed. First a main-connection transaction for the job_files and
     * task_processed_files writes, producing the history id. Then a separate task-log transaction
     * for the per-file log text, so a failed log write cannot roll back the already-durable
     * status.
     */
    private function write(DeferredResolution $entry): void
    {
        // Step 1: the run's file list and task_processed_files. A file with a log keeps a
        // job_files row for the log to land on.
        $perfMark = PerfTrace::mark();
        $written = $this->taskRunHistory->addResolvedBatch([[
            'mediaFileId'  => $entry->mediaFileId,
            'status'       => $entry->status,
            'writeHistory' => $entry->writeHistory,
            'matched'      => $entry->matched,
            'report'       => $entry->reportJson,
            'effect'       => $entry->effect,
            'keepDetail'   => trim($entry->fileLog) !== '',
        ]])->log($this->resultHandler, __METHOD__);
        PerfTrace::add('flush_db', $perfMark);
        if (trim($entry->fileLog) === '') {
            return;
        }

        // Step 2: the file's log, in a transaction of its own on the same connection. It is
        // stored once in job_files.raw_output and the job log carries a marker, or, when the
        // history row or the log write failed, the item's own __file_log was cleared at defer
        // time, so the captured text is folded into the job log inline, which is the no-loss
        // contract persistFileLog() honors.
        $historyId = $written->isSuccess() ? ($written->getValue()[0] ?? false) : false;
        if (!is_int($historyId) || $historyId < 1) {
            $this->taskLogCapture->appendJobLogLine($entry->fileLog);
            return;
        }
        $logged = $this->taskLogRepository->writeFileLogBatch([['jobFileId' => $historyId, 'rawOutput' => $entry->fileLog]])
            ->log($this->resultHandler, __METHOD__);
        $this->taskLogCapture->appendJobLogLine($logged->isSuccess() && ($logged->getValue()[0] ?? false) === true
            ? FileLogMarker::line($historyId)
            : $entry->fileLog);
    }

    /**
     * Sends the waiting status messages, one for each status group, and forgets them. It is
     * idempotent, since nothing waiting sends nothing.
     */
    public function flush(): void
    {
        if ($this->entries === []) {
            return;
        }
        // Detach the messages up front, so a re-entrant or double flush sends nothing twice.
        $entries = $this->entries;
        $this->entries = [];
        $this->firstAppendAt = 0.0;

        // One batched signal per status group rather than one publish per entry, so a full flush
        // is a couple of hub calls instead of a hundred, each of which is a cURL POST whenever a
        // monitor or Media Table tab is watching. A reason can be one file's own, such as its
        // bitrate, so the reasons travel with the group rather than splitting it.
        $statusGroups = [];
        $reasons = [];
        foreach ($entries as [$mediaFileId, $status, $lane, $reason]) {
            $key = $status . "\0" . $lane;
            $statusGroups[$key][] = $mediaFileId;
            if ($reason !== '') {
                $reasons[$key][$mediaFileId] = $reason;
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
