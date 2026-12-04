<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Core\Utils\ResultHandler;
use App\Library\Identity\RenumberedItems;
use App\Library\Merge\MetadataMergeService;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\MediaServer\Plexmatch\PlexmatchNumbers;
use App\MediaServer\SeriesWriters\SeriesWriters;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackService;
use App\MetadataProvider\EpisodeMap\EpisodeMapRepository;
use App\MetadataProvider\EpisodeRename\EpisodeRenamePlanner;
use App\MetadataProvider\EpisodeRename\EpisodeRenameRepository;

/** Makes the {@see EpisodeRenameRun} of one run. */
readonly class EpisodeRenameRunFactory
{
    public function __construct(
        private EpisodeRenameRepository $repository,
        private RenumberedItems $items,
        private EpisodeMapRepository $map,
        private MetadataMergeService $merge,
        private WatchPutBackService $watchHistory,
        private LibraryChangeBroadcaster $broadcaster,
        private ResultHandler $resultHandler,
        private EpisodeRenamePlanner $planner,
        private SeriesWriters $writers,
        private PlexmatchNumbers $plexmatchNumbers,
    ) {}

    public function create(): EpisodeRenameRun
    {
        return new EpisodeRenameRun($this->repository, $this->items, $this->map, $this->merge, $this->watchHistory, $this->broadcaster, $this->resultHandler, $this->planner, $this->writers, $this->plexmatchNumbers);
    }
}
