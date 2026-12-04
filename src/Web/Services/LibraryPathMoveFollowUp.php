<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Utils\ResultHandler;
use App\Library\Statistics\LibraryStatisticsCache;
use App\Realtime\Mercure\Events\LibraryStatsReadyEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use App\Realtime\RowMutation\RowMutationEvent;

/**
 * What follows a library path moved to another library, which changes the library of every
 * file under it and nothing else.
 *
 * The statistics of both libraries are marked stale, so a page shows them with its stale state
 * and recalculates them. The open pages are told, so the Media Library panel reads its figures
 * again and a media table reloads the rows it shows under its own filter, and a table filtered
 * by either library shows the files in the library they moved to without a reload. The table
 * event names no file, because a path can hold tens of thousands, and a reload of the visible
 * rows finds them all.
 *
 * Not final, because the library controller's unit test doubles it.
 */
class LibraryPathMoveFollowUp
{
    public function __construct(
        private readonly LibraryStatisticsCache $libraryStatisticsCache,
        private readonly MercurePublisher       $mercurePublisher,
        private readonly ResultHandler          $resultHandler,
    ) {}

    /** @param list<int> $libraryIds the library the path left and the one it joined */
    public function afterMove(array $libraryIds): void
    {
        $this->libraryStatisticsCache->markStale($libraryIds)->log($this->resultHandler, __METHOD__);
        $this->mercurePublisher->publishEvent(MercureTopics::libraryStats(), LibraryStatsReadyEvent::forLibrary(null))
            ->log($this->resultHandler, __METHOD__);
        $this->mercurePublisher->publishRowMutation(RowMutationEvent::insertMany([]))->log($this->resultHandler, __METHOD__);
    }
}
