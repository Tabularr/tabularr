<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Config\Config;
use App\Core\Background\BackgroundDuty;
use App\Core\Background\DutyWithBacklog;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\NameMark;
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
 * It reads the newest files first, as many at once as a library scan's MediaInfo reads, MediaInfo
 * Workers in Settings, and as many as {@see BUDGET_SECONDS} of work allows a pass, and it waits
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

    private readonly NewestFirstWalk $walk;

    /** How many files got their name since the list last emptied. */
    private int $stored = 0;

    public function __construct(
        private readonly MediaInfoRepository $repository,
        private readonly Config $config,
        private readonly StatisticsWriterReader $reader,
        private readonly ActiveLibraryScans $scans,
        private readonly UnreachableRootGuard $roots,
        private readonly MonotonicClock $clock,
        private readonly ResultHandler $handler,
        private readonly LoggerInterface $logger,
    ) {
        $this->nextLook = $this->clock->now() + self::FIRST_LOOK_SECONDS;
        $this->walk = new NewestFirstWalk();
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
            do {
                $found = $this->repository->filesNeedingStatisticsWriter(self::BATCH, $this->walk->below, $this->walk->above)->log($this->handler, __METHOD__);
                $this->queue = $found->isSuccess() ? $found->getValue() : [];
            } while ($this->queue === [] && $found->isSuccess() && $this->walk->goesOn());
            if ($this->queue === []) {
                $this->rest();

                return Result::noOp();
            }
            $this->walk->took(array_column($this->queue, 'id'));
        }
        $endsAt = $this->clock->now() + self::BUDGET_SECONDS;
        $atOnce = max(1, $this->config->getMediaInfoWorkers());
        while ($this->queue !== [] && $this->clock->now() < $endsAt) {
            $this->readGroup($atOnce);
        }
        $this->nextLook = $this->clock->now();

        return Result::success();
    }

    /** Nothing is held between passes. */
    #[Override]
    public function shutdown(): void {}

    /**
     * Reads the writers of the next `$atOnce` files of the list that still wait for one, all at
     * once, and stores each answer, so the duty reads as many files at once as a library scan's
     * MediaInfo reads.
     */
    private function readGroup(int $atOnce): void
    {
        /** @var array<int, MediaInfoRecord> $records */
        $records = [];
        $paths = [];
        while ($this->queue !== [] && count($paths) < $atOnce) {
            $file = array_shift($this->queue);
            $record = $this->waiting($file['id'], $file['path']);
            if ($record !== null) {
                $records[$file['id']] = $record;
                $paths[$file['id']] = $file['path'];
            }
        }
        foreach ($this->reader->readMany($paths, $atOnce, self::READ_SECONDS) as $mediaFileId => $read) {
            if ($read->isFailure()) {
                continue;
            }
            $written = $this->repository->storeStatisticsWriter($records[$mediaFileId], $read->getValue())->log($this->handler, __METHOD__);
            if ($written->isSuccess() && $written->getValue() === true) {
                $this->stored++;
            } else {
                $this->logger->debug('The writer of the statistics tags of ' . LogText::path($paths[$mediaFileId]) . ' was not stored, because its MediaInfo changed while it was read.', LogCategory::forClass(self::class));
            }
        }
    }

    /**
     * The stored MediaInfo of a file whose writer is to be read now, or null for a file that needs
     * none any more, is on a share that gave no answer, is gone, or changed since its MediaInfo was
     * read: the next scan reads a changed file, and the rest wait for the next look.
     */
    private function waiting(int $mediaFileId, string $path): ?MediaInfoRecord
    {
        $record = $this->repository->findRecordByMediaFileId($mediaFileId)->log($this->handler, __METHOD__);
        $stored = $record->isSuccess() ? $record->getValue() : null;
        if (!$stored instanceof MediaInfoRecord || !VideoBitrate::needsStatisticsWriter($stored)) {
            return null;
        }
        $stat = $this->roots->stat($path);

        return is_array($stat) && $stat['size'] === $stored->general?->sourceSize && $stat['mtime'] === $stored->general->sourceMtime ? $stored : null;
    }

    /** Waits {@see REST_SECONDS} for the next look, and says how many files got their name since the last. */
    private function rest(): void
    {
        $this->nextLook = $this->clock->now() + self::REST_SECONDS;
        $this->walk->startAgain();
        if ($this->stored > 0) {
            $this->logger->info(sprintf(
                NameMark::fromStars('Read which program wrote the statistics tags of %s, so the *Bitrate* column and *Find Low Bitrate for Resolution* use the bitrates of each file\'s own tracks wherever its tags are its own.'),
                CountFormatter::withNoun($this->stored, 'file', 'files'),
            ), LogCategory::forClass(self::class));
            $this->stored = 0;
        }
    }
}
