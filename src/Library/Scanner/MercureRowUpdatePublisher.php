<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\Events\FileScanningEvent;
use App\Realtime\Mercure\Events\FileStatusEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\RowMutation\RowMutationEvent;

/**
 * The Mercure-backed RowUpdatePublisher.
 *
 * A per-file event, `file.scanning` or a `row.mutation`, is published immediately while a scan
 * changes few files, because the volume stays low.
 *
 * A batched status event, `file.status`, is queued in memory and flushed every
 * BATCH_FLUSH_INTERVAL_SECONDS, which bounds the curl-call rate during a large no-op scan such
 * as a fast-path-only daily library scan. Added and updated files past the per-file threshold
 * are queued the same way and flushed as one `row.mutation` insert_many or replace_many, which
 * shows or refreshes the rows and sets no status. A first scan adds every file, and the scan
 * waits for each publish, so one publish per file takes far longer than indexing the files.
 *
 * A row mutation or scanning badge that presence suppresses is counted rather than logged, and
 * each flush logs the counts in one line. A first scan inserts every file and reads media info
 * for each, and one line per file was hundreds of thousands of identical lines.
 *
 * Every event goes to the media-rows topic, which the Media Table subscribes to by its exact
 * name. The browser routes each event to its row by the media_file_id in the payload, and the
 * payload carries the scan job id. Row mutations fail open and row badges fail closed, as
 * {@see MercurePublisher} gates them for a task.
 *
 * The LibraryScanner defaults to a NullRowUpdatePublisher, and LibraryScanSystemTask swaps in
 * an instance of this class, built by RowUpdatePublisherFactory and bound to the scan job id,
 * for every scan job. Whether anything reaches the hub is decided at publish time by Mercure
 * subscription presence rather than by a per-task flag.
 */
class MercureRowUpdatePublisher implements RowUpdatePublisher
{
    /** The most file ids one batched event carries, which bounds the payload. */
    private const int IDS_PER_EVENT = 5000;

    private readonly int $batchIntervalSeconds;
    private readonly int $perFileUpdateThreshold;

    /** @var array<string, array<int, int>> status => list of media_file_ids */
    private array $statusBuckets = [];
    private float $lastFlushAt;
    private int $perFileUpdateCount = 0;
    /** @var array<int, true> files past the threshold whose rows the next flush refreshes */
    private array $bulkUpdateIds = [];
    /** @var array<int, true> files past the threshold whose rows the next flush shows */
    private array $bulkInsertIds = [];
    /** Row mutations suppressed since the last flush, because no Media Table was listening. */
    private int $suppressedRowMutations = 0;
    /** Scanning badges suppressed since the last flush, because no Media Table was listening. */
    private int $suppressedScanningBadges = 0;

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        private readonly MercurePublisher     $publisher,
        private readonly LoggerInterface      $logger,
        private readonly ResultHandler        $resultHandler,
        private readonly string               $scanJobId,
        int                  $batchIntervalSeconds = SettingsRegistry::MERCURE_ROW_UPDATE_BATCH_FLUSH_INTERVAL_SECONDS,
        int                  $perFileUpdateThreshold = SettingsRegistry::MERCURE_ROW_UPDATE_PER_FILE_THRESHOLD,
    ) {
        $this->batchIntervalSeconds = max(1, $batchIntervalSeconds);
        $this->perFileUpdateThreshold = max(1, $perFileUpdateThreshold);
        $this->lastFlushAt = $this->monotonicClock->now();
    }

    #[\Override]
    public function publishFileScanning(int $mediaFileId): void
    {
        if ($mediaFileId < 1) {
            return;
        }

        $result = $this->publisher->publishRowBadge(FileScanningEvent::make($mediaFileId, $this->scanJobId));
        if ($result->isNoOp()) {
            $this->suppressedScanningBadges++;
        } else {
            $result->log($this->resultHandler, __METHOD__);
        }

        $this->maybeFlush();
    }

    #[\Override]
    public function publishFileUpdated(int $mediaFileId): void
    {
        if ($mediaFileId < 1) {
            return;
        }

        $this->perFileUpdateCount++;

        // Past the threshold the file joins one batched refresh, so the publisher sends one curl
        // call every batchIntervalSeconds carrying thousands of file_ids rather than one per file.
        if ($this->perFileUpdateCount > $this->perFileUpdateThreshold) {
            if ($this->perFileUpdateCount === $this->perFileUpdateThreshold + 1) {
                $this->logger->verbose(sprintf(
                    'The scan updated more than %s files. Later updates go out in batches.',
                    CountFormatter::format($this->perFileUpdateThreshold),
                ), LogCategory::forClass(self::class));
            }
            $this->bulkUpdateIds[$mediaFileId] = true;
            $this->flushWhenAnEventIsFull($this->bulkUpdateIds);
            return;
        }

        $this->publishRowMutation(RowMutationEvent::replace($mediaFileId, $this->scanJobId));

        $this->maybeFlush();
    }

    #[\Override]
    public function publishFileInserted(int $mediaFileId): void
    {
        if ($mediaFileId < 1) {
            return;
        }

        $this->perFileUpdateCount++;

        // Past the threshold an added file joins one batched insert, as an updated file joins
        // one batched refresh, so a first scan does not wait for one publish per file.
        if ($this->perFileUpdateCount > $this->perFileUpdateThreshold) {
            $this->bulkInsertIds[$mediaFileId] = true;
            $this->flushWhenAnEventIsFull($this->bulkInsertIds);
            return;
        }

        $this->publishRowMutation(RowMutationEvent::insert($mediaFileId, $this->scanJobId));

        $this->maybeFlush();
    }

    #[\Override]
    public function publishFilesInserted(array $mediaFileIds): void
    {
        $mediaFileIds = array_values(array_unique(array_filter($mediaFileIds, static fn(int $id): bool => $id > 0)));
        if (count($mediaFileIds) < 2) {
            foreach ($mediaFileIds as $mediaFileId) {
                $this->publishFileInserted($mediaFileId);
            }

            return;
        }

        // Files handed over together leave together and now, whatever the threshold says,
        // because the page reads the table once for them either way. Sent one by one, the
        // first 5,000 files of a first scan kept the scan waiting 50 seconds.
        $this->perFileUpdateCount += count($mediaFileIds);
        foreach ($mediaFileIds as $mediaFileId) {
            $this->bulkInsertIds[$mediaFileId] = true;
        }
        $this->flush();
    }

    #[\Override]
    public function publishFileRemoved(int $mediaFileId, ?string $leftFolder = null): void
    {
        if ($mediaFileId < 1) {
            return;
        }

        $this->publishRowMutation(RowMutationEvent::remove($mediaFileId, $this->scanJobId)->ofRun(null, $leftFolder));

        $this->maybeFlush();
    }

    #[\Override]
    public function queueStatus(int $mediaFileId, string $status): void
    {
        if ($mediaFileId < 1) {
            return;
        }
        $status = trim($status);
        if ($status === '') {
            return;
        }

        $this->statusBuckets[$status][] = $mediaFileId;
        $this->maybeFlush();
    }

    #[\Override]
    public function scanJobId(): string
    {
        return $this->scanJobId;
    }

    #[\Override]
    public function flush(): void
    {
        foreach (array_chunk(array_keys($this->bulkUpdateIds), self::IDS_PER_EVENT) as $chunk) {
            $this->publishRowMutation(RowMutationEvent::replaceMany($chunk, $this->scanJobId), count($chunk));
        }
        $this->bulkUpdateIds = [];
        foreach (array_chunk(array_keys($this->bulkInsertIds), self::IDS_PER_EVENT) as $chunk) {
            $this->publishRowMutation(RowMutationEvent::insertMany($chunk, $this->scanJobId), count($chunk));
        }
        $this->bulkInsertIds = [];
        $this->logSuppressed();

        foreach ($this->statusBuckets as $status => $ids) {
            if ($ids === []) {
                continue;
            }
            // Deduplicate and cap the payload size, chunking for a large scan.
            $unique = array_values(array_unique($ids));
            foreach (array_chunk($unique, self::IDS_PER_EVENT) as $chunk) {
                $this->publisher->publishRowBadge(FileStatusEvent::forScan($status, $chunk, $this->scanJobId, self::STATUS_TEXT[$status] ?? ''))->log($this->resultHandler, __METHOD__);
            }
        }

        $this->statusBuckets = [];
        $this->lastFlushAt = $this->monotonicClock->now();
    }

    /** Publishes one row mutation, counting its files instead of logging it when presence suppresses it. */
    private function publishRowMutation(RowMutationEvent $event, int $files = 1): void
    {
        $result = $this->publisher->publishRowMutation($event);
        if ($result->isNoOp()) {
            $this->suppressedRowMutations += $files;
            return;
        }
        $result->log($this->resultHandler, __METHOD__);
    }

    private function logSuppressed(): void
    {
        if ($this->suppressedRowMutations > 0) {
            $this->logger->debug(sprintf(
                NameMark::fromStars('Suppressed %s (no *Media Table*).'),
                CountFormatter::withNoun($this->suppressedRowMutations, 'row mutation', 'row mutations'),
            ), LogCategory::forClass(self::class));
            $this->suppressedRowMutations = 0;
        }
        if ($this->suppressedScanningBadges > 0) {
            $this->logger->debug(sprintf(
                NameMark::fromStars('Suppressed %s (no *Media Table*).'),
                CountFormatter::withNoun($this->suppressedScanningBadges, 'scanning badge', 'scanning badges'),
            ), LogCategory::forClass(self::class));
            $this->suppressedScanningBadges = 0;
        }
    }

    /**
     * Sends the batched files as soon as they fill one event, and otherwise on the interval. A
     * merge of a whole library announces hundreds of thousands of files within one interval, and
     * held until it ends they would all be in memory at once.
     *
     * @param array<int, true> $batch
     */
    private function flushWhenAnEventIsFull(array $batch): void
    {
        if (count($batch) >= self::IDS_PER_EVENT) {
            $this->flush();
            return;
        }
        $this->maybeFlush();
    }

    private function maybeFlush(): void
    {
        if (($this->monotonicClock->now() - $this->lastFlushAt) >= $this->batchIntervalSeconds) {
            $this->flush();
        }
    }

    public function __destruct()
    {
        // The final drain, when the scanner finishes.
        try {
            $this->flush();
        } catch (\Throwable $throwable) {
            $this->logger->warning('Final flush failed: ' . $throwable->getMessage(), LogCategory::forClass(self::class));
        }
    }
}
