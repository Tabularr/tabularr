<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaManager\Repositories\MediaManagerOwedReadRepository;

/**
 * The title folders a media manager still owes a read, written before the work and retired by
 * the answer. See docs/LIBRARY_SCAN_CONTRACT.md
 * "The sanctioned absence-driven sweep and the owed media manager reads".
 *
 * Every method logs its own failure and returns what it could, because a lost debt costs a
 * Scan & Update and a failed write must not stop the scan that carries it.
 */
class MediaManagerOwedReads
{
    public function __construct(
        private readonly MediaManagerOwedReadRepository $repository,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly MediaManagerReadPaces $paces,
    ) {}

    /** Each Lidarr connection's own pace, which an owed read pass measures and the scan's bar prices it by. */
    public function paces(): MediaManagerReadPaces
    {
        return $this->paces;
    }

    /**
     * Owes a read of each title folder whose file set is about to change.
     *
     * @param list<string> $titlePaths
     */
    public function owe(array $titlePaths): void
    {
        if ($titlePaths !== []) {
            $this->repository->owe($titlePaths)->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * Owes one more read, due now, of each title folder the library holds, because its media
     * manager or a trigger reported a change.
     *
     * @param list<string> $titlePaths
     */
    public function reopen(array $titlePaths): void
    {
        if ($titlePaths !== []) {
            $this->repository->reopen($titlePaths)->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * The owed title folders whose next read is due, oldest debt first.
     *
     * @return list<string>
     */
    public function due(): array
    {
        $due = $this->repository->due()->log($this->resultHandler, __METHOD__);

        return $due->isSuccess() ? $due->getValue() : [];
    }

    /**
     * Retires the debt of each read title its media manager answered for, and holds the rest
     * back for their next read.
     *
     * @param list<int> $titleIds the titles a media manager read just covered
     */
    public function settle(array $titleIds): void
    {
        if ($titleIds === []) {
            return;
        }
        $settled = $this->repository->settleReads($titleIds)->log($this->resultHandler, __METHOD__);
        if ($settled->isFailure()) {
            return;
        }
        $settlement = $settled->getValue();
        foreach ($settlement->explained as $titlePath => $counts) {
            $this->logger->info(sprintf(
                'Stopped reading %s on each scan, because its media manager cannot list every file: %s.',
                LogText::path($titlePath),
                MediaManagerUnlistedFileReason::countsPhrase($counts),
            ), LogCategory::forClass(self::class));
        }
        if ($settlement->dropped !== []) {
            $this->logger->info(self::droppedLine(count($settlement->dropped), MediaManagerOwedReadRepository::readLimit(), implode(', ', $settlement->dropped)), LogCategory::forClass(self::class));
        }
    }

    /**
     * Records that a rescan of each title folder finished, so the app does not ask for another.
     *
     * @param list<string> $titlePaths
     */
    public function markRescanned(array $titlePaths): void
    {
        if ($titlePaths !== []) {
            $this->repository->markRescanned($titlePaths)->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * Drops the debt of title folders no media manager covers.
     *
     * @param list<string> $titlePaths
     */
    public function drop(array $titlePaths): void
    {
        if ($titlePaths !== []) {
            $this->repository->drop($titlePaths)->log($this->resultHandler, __METHOD__);
        }
    }

    /** The line of the titles read too often without their media manager listing every file, which no scan reads again. */
    private static function droppedLine(int $titles, int $reads, string $named): string
    {
        return sprintf(
            NameMark::fromStars('Read %s %d times without %s media manager listing every file, so %s no longer read on each scan. A change %s media manager reports, or *Scan & Update*, reads %s again: %s.'),
            CountFormatter::withNoun($titles, 'title', 'titles'),
            $reads,
            CountFormatter::noun($titles, 'its', 'their'),
            CountFormatter::noun($titles, 'it is', 'they are'),
            CountFormatter::noun($titles, 'its', 'their'),
            CountFormatter::noun($titles, 'it', 'them'),
            $named,
        );
    }
}
