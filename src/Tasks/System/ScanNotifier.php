<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Config\SettingsRegistry;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Identity\AddedTitle;
use App\Library\Identity\AddedTitleRepository;
use App\Library\Libraries\LibraryRepository;
use App\Library\Models\ScanStats;
use App\Notifications\NotificationEvent;
use App\Notifications\NotificationEventType;
use App\Notifications\NotificationOutbox;
use App\Notifications\NotificationScanCounts;

/**
 * Raises `scan.finished`, `title.added`, and the wrong episodes {@see EpisodeMismatchNotifier}
 * finds at the end of a scan that completed, for the
 * worker's scan task and the CLI's owned scan, which alone know the job.
 *
 * {@see begin()} records the highest title id, and {@see finished()} reads the titles above it
 * once the scan has committed, so a title that rolled back is never announced.
 */
class ScanNotifier
{
    public function __construct(
        private readonly NotificationOutbox $outbox,
        private readonly AddedTitleRepository $addedTitles,
        private readonly LibraryRepository $libraries,
        private readonly EpisodeMismatchNotifier $episodeMismatch,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** The highest title id before the scan, or null when no target wants what a scan raises. */
    public function begin(): ?int
    {
        if (!$this->outbox->wants(NotificationEventType::ScanFinished) && !$this->outbox->wants(NotificationEventType::TitleAdded)) {
            return null;
        }
        $highest = $this->addedTitles->highestTitleId()->log($this->resultHandler, __METHOD__);

        return $highest->isSuccess() ? $highest->getValue() : null;
    }

    /**
     * Raises the scan's events. A title is this scan's when its id is above $startTitleId,
     * it is in one of the scan's libraries, and its path is in the scan's changed-title
     * ledger, so a scan never announces the titles another scan added at the same time.
     *
     * @param list<string> $changedTitlePaths The scan's changed-title ledger.
     * @param list<int> $requestedLibraryIds The libraries the run named, or none.
     * @param list<string> $scannedPaths The folders the run walked, or none for every library.
     */
    public function finished(
        int $jobId,
        string $taskName,
        ?int $startTitleId,
        ScanStats $stats,
        array $changedTitlePaths,
        array $requestedLibraryIds,
        array $scannedPaths,
        string $sentence,
    ): void {
        $this->episodeMismatch->notify();
        if ($startTitleId === null || $jobId < 1) {
            return;
        }

        $libraryIds = $this->libraryIds($requestedLibraryIds, $scannedPaths);
        [$added, $announced] = $this->titlesAddedBy($startTitleId, $changedTitlePaths, $libraryIds);
        foreach ($announced as $title) {
            $this->outbox->raise(NotificationEvent::titleAdded($title->id, $title->name, $title->libraryName, $title->libraryId));
        }

        $this->outbox->raise(NotificationEvent::scanFinished(
            $jobId,
            $taskName,
            $libraryIds,
            new NotificationScanCounts(
                filesScanned: $stats->getTotalScanned(),
                filesAdded: $stats->getNewFiles(),
                filesChanged: $stats->getChanged(),
                filesRenamed: $stats->getRenamed(),
                filesMoved: $stats->getMoved(),
                filesMissing: $stats->getMissing(),
                titlesAdded: $added,
                titlesNotAnnounced: $added - count($announced),
            ),
            $sentence,
        ));
    }

    /**
     * How many titles the scan added, and the ones to announce in id order: none in a
     * library this scan filled for the first time, and no more than the cap.
     *
     * @param list<string> $changedTitlePaths
     * @param list<int> $libraryIds
     * @return array{0: int, 1: list<AddedTitle>}
     */
    private function titlesAddedBy(int $startTitleId, array $changedTitlePaths, array $libraryIds): array
    {
        if ($changedTitlePaths === [] || $libraryIds === []) {
            return [0, []];
        }

        $announcing = $this->outbox->wants(NotificationEventType::TitleAdded);
        $firstScan = [];
        foreach ($libraryIds as $libraryId) {
            $held = $announcing ? $this->addedTitles->holdsTitlesUpTo($libraryId, $startTitleId)->log($this->resultHandler, __METHOD__) : null;
            $firstScan[$libraryId] = $held === null || $held->isFailure() || !$held->getValue();
        }
        $ledger = array_fill_keys($changedTitlePaths, true);

        $added = 0;
        $announced = [];
        $this->addedTitles->eachTitleAbove($startTitleId, static function (AddedTitle $title) use ($ledger, $firstScan, &$added, &$announced): void {
            if (!isset($ledger[$title->path], $firstScan[$title->libraryId])) {
                return;
            }
            $added++;
            if (!$firstScan[$title->libraryId] && count($announced) < SettingsRegistry::NOTIFICATIONS_TITLES_PER_SCAN_LIMIT) {
                $announced[] = $title;
            }
        })->log($this->resultHandler, __METHOD__);

        return [$added, $announced];
    }

    /**
     * The libraries the scan covered: the ones the run named, else the ones its folders
     * overlap, else every library.
     *
     * @param list<int> $requested
     * @param list<string> $scannedPaths
     * @return list<int>
     */
    private function libraryIds(array $requested, array $scannedPaths): array
    {
        if ($requested !== []) {
            return $requested;
        }
        $libraries = $this->libraries->listLibrariesWithPaths()->log($this->resultHandler, __METHOD__);
        if ($libraries->isFailure()) {
            return [];
        }

        $ids = [];
        foreach ($libraries->getValue() as $library) {
            $paths = is_array($library['paths'] ?? null) ? $library['paths'] : [];
            foreach ($paths as $path) {
                $libraryPath = is_array($path) ? RowCast::string($path['path'] ?? null) : '';
                if ($scannedPaths === [] || $this->overlapsAny($libraryPath, $scannedPaths)) {
                    $ids[] = RowCast::int($library['id'] ?? null);
                    break;
                }
            }
        }
        sort($ids);

        return $ids;
    }

    /** @param list<string> $scannedPaths */
    private function overlapsAny(string $libraryPath, array $scannedPaths): bool
    {
        foreach ($scannedPaths as $scannedPath) {
            if (PathNormalizer::pathsOverlap($libraryPath, $scannedPath)) {
                return true;
            }
        }

        return false;
    }
}
