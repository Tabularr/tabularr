<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Background\BackgroundDuty;
use App\Core\Background\DutyWithBacklog;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\StatisticsWriterReader;
use App\MediaInfo\VideoBitrate;
use App\Tasks\Jobs\ActiveLibraryScans;
use Override;

/**
 * Reads, in the background, the name of the program that wrote the statistics tags of each file a
 * library held before Tabularr kept it, and stores it with the bitrate it gives, so a file whose tags
 * mkvpropedit refreshed reads its own bitrate in the Bitrate column and in Find Low Bitrate for
 * Resolution without a person's action. A file read since gets the name with its MediaInfo, through
 * {@see StatisticsWriterReader}, so the duty's list empties itself.
 *
 * It reads the newest files first, as many as {@see BUDGET_SECONDS} of work allows a pass, and waits
 * while a library scan runs or waits, so the scan has the drives to itself. A file on a share that
 * gave no answer, a file that is gone or changed since its MediaInfo was read, and a read that failed
 * are passed by, and once the list is through, the duty looks again after {@see REST_SECONDS}, from
 * the newest file, which reads them again, and a file whose read found ffprobe missing then too.
 */
final class StatisticsWriterBackfillDuty implements BackgroundDuty, DutyWithBacklog
{
    /** How long after the runner starts the duty first looks, so the start is not slowed. */
    public const int FIRST_LOOK_SECONDS = 120;

    /** How long a pass reads before it gives the runner back. */
    public const float BUDGET_SECONDS = 2.0;

    /** How long a pass waits while a library scan runs or waits. */
    public const int SCAN_WAIT_SECONDS = 60;

    /** How long after the list emptied the duty looks again. */
    public const int REST_SECONDS = 21600;

    /** How many files one look takes. */
    public const int BATCH = 200;

    /** How long one read may take, which a share that went silent spends at most once a pass. */
    public const int READ_SECONDS = 30;

    private float $nextLook;

    /** @var list<array{id: int, path: string}> */
    private array $queue = [];

    /** The file the next batch starts under, the last of the batch before, so a file left waits for the next look. */
    private int $below = PHP_INT_MAX;

    /** How many files got their name since the list last emptied. */
    private int $stored = 0;

    public function __construct(
        private readonly MediaInfoRepository $repository,
        private readonly StatisticsWriterReader $reader,
        private readonly ActiveLibraryScans $scans,
        private readonly UnreachableRootGuard $roots,
        private readonly MonotonicClock $clock,
        private readonly ResultHandler $handler,
        private readonly LoggerInterface $logger,
    ) {
        $this->nextLook = $this->clock->now() + self::FIRST_LOOK_SECONDS;
    }

    #[Override]
    public function name(): string
    {
        return 'statistics-writer-backfill';
    }

    #[Override]
    public function hasBacklog(): bool
    {
        return $this->queue !== [];
    }

    #[Override]
    public function secondsUntilNextTick(): int
    {
        return max(0, (int) ceil($this->nextLook - $this->clock->now()));
    }

    /** @return Result<null> */
    #[Override]
    public function tick(): Result
    {
        if ($this->secondsUntilNextTick() > 0) {
            return Result::noOp();
        }
        $scanning = $this->scans->any()->log($this->handler, __METHOD__);
        if ($scanning->isFailure() || $scanning->getValue() === true) {
            $this->nextLook = $this->clock->now() + self::SCAN_WAIT_SECONDS;

            return Result::noOp();
        }
        if ($this->queue === []) {
            $found = $this->repository->filesNeedingStatisticsWriter(self::BATCH, $this->below)->log($this->handler, __METHOD__);
            $this->queue = $found->isSuccess() ? $found->getValue() : [];
            if ($this->queue === []) {
                $this->rest();

                return Result::noOp();
            }
            $this->below = $this->queue[count($this->queue) - 1]['id'];
        }
        $endsAt = $this->clock->now() + self::BUDGET_SECONDS;
        while ($this->queue !== [] && $this->clock->now() < $endsAt) {
            $file = array_shift($this->queue);
            $this->readOne($file['id'], $file['path']);
        }
        $this->nextLook = $this->clock->now();

        return Result::success();
    }

    /** Nothing is held between passes. */
    #[Override]
    public function shutdown(): void {}

    /** Reads and stores the writer of one file, or leaves the file for the next start of the runner. */
    private function readOne(int $mediaFileId, string $path): void
    {
        $record = $this->repository->findRecordByMediaFileId($mediaFileId)->log($this->handler, __METHOD__);
        $stored = $record->isSuccess() ? $record->getValue() : null;
        if (!$stored instanceof MediaInfoRecord || !VideoBitrate::needsStatisticsWriter($stored)) {
            return;
        }
        $stat = $this->roots->stat($path);
        if (!is_array($stat) || $stat['size'] !== $stored->general?->sourceSize || $stat['mtime'] !== $stored->general->sourceMtime) {
            // A share that gave no answer, a file that is gone, or one that changed since its
            // MediaInfo was read: the next scan reads a changed file, and the rest wait for the next look.
            return;
        }
        $read = $this->reader->read($path, self::READ_SECONDS);
        if ($read->isFailure()) {
            return;
        }
        $written = $this->repository->storeStatisticsWriter($stored, $read->getValue())->log($this->handler, __METHOD__);
        if ($written->isSuccess() && $written->getValue() === true) {
            $this->stored++;
        } else {
            $this->logger->debug('The writer of the statistics tags of ' . LogText::path($path) . ' was not stored, because its MediaInfo changed while it was read.', LogCategory::forClass(self::class));
        }
    }

    /** Waits {@see REST_SECONDS} for the next look, and says how many files got their name since the last. */
    private function rest(): void
    {
        $this->nextLook = $this->clock->now() + self::REST_SECONDS;
        $this->below = PHP_INT_MAX;
        if ($this->stored > 0) {
            $this->logger->info(sprintf(
                'Read the program that wrote the statistics tags of %s, so their bitrate in the Bitrate column and in Find Low Bitrate for Resolution counts no copied tags.',
                CountFormatter::withNoun($this->stored, 'file', 'files'),
            ), LogCategory::forClass(self::class));
            $this->stored = 0;
        }
    }
}
