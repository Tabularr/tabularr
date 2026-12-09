<?php

declare(strict_types=1);

namespace App\MediaServer\Sync;

use App\Core\Progress\WorkProgressListener;
use App\Library\Merge\DeferredMerge;
use App\MediaServer\MusicSectionMode;

/**
 * What a caller asks of one media-server sync, whichever server it reaches.
 * {@see MediaServerSync} passes the pass-wide knobs to the pipeline, and each adapter's
 * {@see MediaServerSyncAdapter::optionsFor()} reads the ones its server has.
 *
 * The defaults are a full sync: every library walked, the stale sweep after it, no freshness
 * gate, no file checks and no per-leaf enrichment.
 *
 * `$sweep` deletes the rows a complete pass did not restamp, and `$respectWatermark` skips a
 * library the server reports unchanged. {@see MediaServerSyncPipeline} has both rules.
 * `$fullWalk` re-reads a Jellyfin family library in full rather than from its incremental
 * baseline. `$checkFiles` and `$enrichLeaves` are Plex's file checks and per-leaf detail.
 * `$deferredMerge` collects the titles to merge for a scan that merges once at its end.
 * `$pendingTitlePaths` adds each connection's due owed-read titles to its scoped pass,
 * keyed by connection config key, so one connection's rows never widen another's scope.
 * `$mayGoOn` is asked before each library a walk opens after its first and before each batch
 * of a read by id after its first, and when it says no the pass stops there, keeps what it
 * read, and says so in {@see \App\MediaServer\Support\MediaServerSyncStats::stoppedEarly()}.
 * `$sweepsAfterCountCheck` lets a pass that does not sweep remove the stale rows of the shows a
 * Jellyfin or Emby TV library's count check read again, and of one other Jellyfin or Emby library
 * whose count check started a full walk, when that walk saw every item the server counts, which a
 * plain library scan and Get Recent Changes from Managers and Servers ask for. `$feedTitles` holds, keyed by connection config key, the titles that connection's
 * change feed named when a scan read it, which join that connection's scope alone, as
 * {@see MediaServerFeedTitles} says. `$walkCovers` holds, keyed by connection config key, what the
 * change feed of each connection a scan read up to the present lets that connection's walk leave
 * out of its checks for new files, as {@see MediaServerWalkCover} says. A connection with no cover
 * keeps those checks whole. `$keepsReadKeys` keeps in each connection's
 * {@see \App\MediaServer\Support\MediaServerSyncStats} the change key of every item a walk read,
 * which Get Recent Changes from Managers and Servers compares with the changes a later part of its
 * run names, as {@see \App\MediaServer\Support\MediaServerReadKeys} says.
 */
final readonly class MediaServerSyncRequest
{
    public function __construct(
        public bool                  $sweep = true,
        public bool                  $respectWatermark = false,
        public bool                  $fullWalk = true,
        public bool                  $checkFiles = false,
        public bool                  $enrichLeaves = false,
        public MusicSectionMode      $musicSections = MusicSectionMode::Include,
        public ?WorkProgressListener $progress = null,
        public ?DeferredMerge        $deferredMerge = null,
        /** @var array<string, list<string>> */
        public array                 $pendingTitlePaths = [],
        /** @var ?\Closure(): bool */
        public ?\Closure             $mayGoOn = null,
        public bool                  $sweepsAfterCountCheck = false,
        /** @var array<string, MediaServerFeedTitles> */
        public array                 $feedTitles = [],
        /** @var array<string, MediaServerWalkCover> */
        public array                 $walkCovers = [],
        public bool                  $keepsReadKeys = false,
    ) {}
}
