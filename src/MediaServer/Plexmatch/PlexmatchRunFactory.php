<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

use App\Connections\Registry\ConnectionRegistry;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Merge\MetadataMergeService;
use App\Library\Scanner\NewTitleReads;
use App\MediaServer\MediaServerPause;
use App\MediaServer\Notify\RescanConnections;
use App\MediaServer\SeriesWriters\SeriesWriters;
use App\MediaServer\Sync\MediaServerSync;
use App\MediaServer\WatchHistory\WatchHistoryRestorer;
use App\MediaServer\WatchHistory\WatchHistorySaver;
use App\MediaServer\WatchHistory\WatchHistoryStore;

/** Makes what one run over many series shares. */
class PlexmatchRunFactory
{
    public function __construct(
        private readonly PlexmatchDecider $decider,
        private readonly PlexmatchReaders $readers,
        private readonly PlexmatchPlaceFactory $placeFactory,
        private readonly ConnectionRegistry $connections,
        private readonly PlexmatchRepository $records,
        private readonly PlexmatchSeriesRepository $series,
        private readonly PlexmatchDisk $disk,
        private readonly PlexmatchFinder $finder,
        private readonly MetadataMergeService $merge,
        private readonly PlexmatchWait $wait,
        private readonly MediaServerSync $sync,
        private readonly WatchHistorySaver $saver,
        private readonly WatchHistoryRestorer $restorer,
        private readonly WatchHistoryStore $store,
        private readonly ResultHandler $resultHandler,
        private readonly SeriesWriters $writers,
        private readonly MediaServerPause $pause,
        private readonly PlexmatchNoLineRepository $noLines,
        private readonly RescanConnections $rescanConnections,
        private readonly NewTitleReads $reads,
    ) {}

    /** @return Result<PlexmatchRun> */
    public function create(PlexmatchRunOptions $options): Result
    {
        $series = $options->saveWatchHistory && !$options->dryRun ? $this->series->remoteTitles($options->titlePaths) : Result::successWithArray([], '', LogLevel::Debug);
        if ($series->isFailure()) {
            return $series;
        }

        return Result::successWithObject(new PlexmatchRun(
            $options,
            $this->decider,
            new PlexmatchPlaces($this->readers, $this->connections, $this->series, $this->placeFactory, $this->resultHandler, $this->pause, $this->rescanConnections),
            $this->records,
            $this->series,
            $this->disk,
            $this->finder,
            $this->merge,
            new PlexmatchWatchHistory($this->saver, $this->restorer, $this->store, $this->resultHandler, $options->reason, $series->getValue()),
            $this->wait,
            $this->sync,
            $this->resultHandler,
            $this->writers,
            $this->noLines,
            $this->reads,
        ), '', LogLevel::Debug);
    }
}
