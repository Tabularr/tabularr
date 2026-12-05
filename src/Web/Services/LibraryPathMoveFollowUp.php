<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Utils\ResultHandler;
use App\Library\Services\LibraryConfigSyncService;
use App\Library\Statistics\LibraryStatisticsCache;
use App\Realtime\Mercure\Events\LibraryStatsReadyEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use App\Realtime\RowMutation\RowMutationEvent;

/**
 * What follows a library path moved to another library, which changes the library of every
 * file under it and nothing else. It runs after the answer is sent, because pointing every
 * file under a large path at its new library took 2.7 s for 317,117 files.
 *
 * The files under the path are pointed at the library they moved to first, and config.json is then
 * stamped as synced, so a process that stops before this ends has the next start point them, see
 * {@see LibraryConfigSyncService::settleDeferredAffinity()}. The statistics of both libraries are
 * marked stale, so a page shows them with its stale state and recalculates them. The open pages
 * are told, so the library band reads its figures again and a media table reloads the rows it
 * shows under its own filter, and a table filtered by either library shows the files in the
 * library they moved to without a reload. The table event names no file, because a path can hold
 * tens of thousands, and a reload of the visible rows finds them all.
 *
 * Not final, because the library controller's unit test doubles it.
 */
class LibraryPathMoveFollowUp
{
    public function __construct(
        private readonly LibraryConfigSyncService $libraryConfigSync,
        private readonly LibraryStatisticsCache   $libraryStatisticsCache,
        private readonly MercurePublisher         $mercurePublisher,
        private readonly ResultHandler            $resultHandler,
    ) {}

    /**
     * @param list<int> $libraryIds the library the path left and the one it joined
     * @param list<string> $affinityPaths the paths the save left for this, its `affinity_paths`
     * @param string $configHash the hash of the config.json the save wrote, its `config_hash`
     */
    public function afterMove(array $libraryIds, array $affinityPaths, string $configHash): void
    {
        $this->libraryConfigSync->settleDeferredAffinity($affinityPaths, $configHash)->log($this->resultHandler, __METHOD__);
        $this->libraryStatisticsCache->markStale($libraryIds)->log($this->resultHandler, __METHOD__);
        $this->mercurePublisher->publishEvent(MercureTopics::libraryStats(), LibraryStatsReadyEvent::forLibrary(null))
            ->log($this->resultHandler, __METHOD__);
        $this->mercurePublisher->publishRowMutation(RowMutationEvent::insertMany([]))->log($this->resultHandler, __METHOD__);
    }
}
