<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\MediaManager\Repositories\MediaManagerReadPaceRepository;

/**
 * Each Lidarr connection's own pace, measured on its last pass that walked artists and kept in
 * runtime.db, which a scan's bar prices that connection's owed reads by. A connection with no
 * earlier pass is priced at its type's constants, which were measured on a Lidarr of 3,160
 * artists, so a pace of its own keeps the bar to the time on a Lidarr of a few dozen artists and
 * on one of thousands alike. See docs/LIBRARY_SCAN_CONTRACT.md "The progress bar spends time".
 *
 * Every method logs its own failure, because a pace that could not be kept or read costs the
 * bar its accuracy and never the scan.
 */
class MediaManagerReadPaces
{
    public function __construct(
        private readonly MediaManagerReadPaceRepository $repository,
        private readonly MonotonicClock $clock,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /** Starts timing one connection's pass. */
    public function startPass(): MediaManagerPassTiming
    {
        return new MediaManagerPassTiming($this->clock->now(...));
    }

    /**
     * Keeps the pace `$timing` measured for the connection. A part the pass did not measure, an
     * album it did not write or a list it did not read, keeps the part an earlier pass measured.
     */
    public function record(int $connectionId, MediaManagerPassTiming $timing): void
    {
        $pace = $timing->pace();
        if ($pace === null || $connectionId < 1) {
            return;
        }
        $stored = $this->repository->find([$connectionId])->log($this->resultHandler, __METHOD__);
        $earlier = $stored->isSuccess() ? ($stored->getValue()[$connectionId] ?? null) : null;
        if ($earlier !== null) {
            $pace = new MediaManagerReadPace(
                $pace->artistMicroseconds,
                $pace->albumMicroseconds > 0 ? $pace->albumMicroseconds : $earlier->albumMicroseconds,
                $pace->artistListMicroseconds > 0 ? $pace->artistListMicroseconds : $earlier->artistListMicroseconds,
            );
        }
        $this->repository->save($connectionId, $pace, time())->log($this->resultHandler, __METHOD__);
        $this->logger->verbose(sprintf(
            'Lidarr connection %d answered %s at %.0f ms an artist, %.0f ms an album, and %.0f ms for the artist list, which the next scan\'s bar prices its owed reads at.',
            $connectionId,
            $timing->counts(),
            $pace->artistMicroseconds / 1000,
            $pace->albumMicroseconds / 1000,
            $pace->artistListMicroseconds / 1000,
        ), LogCategory::forClass(self::class));
    }

    /**
     * The slowest stored pace of `$connectionIds` in each part, or null when none of them has a
     * pace yet, which leaves the bar at the type's constants.
     *
     * @param list<int> $connectionIds
     */
    public function slowest(array $connectionIds): ?MediaManagerReadPace
    {
        $found = $this->repository->find($connectionIds)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return null;
        }
        $slowest = null;
        foreach ($found->getValue() as $pace) {
            $slowest = $slowest === null ? $pace : $slowest->slowerOf($pace);
        }

        return $slowest;
    }
}
