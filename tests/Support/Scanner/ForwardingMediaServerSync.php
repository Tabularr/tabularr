<?php

declare(strict_types=1);

namespace Tests\Support\Scanner;

use App\Library\Scanner\ScanPaths;
use App\MediaServer\MediaServerService;
use App\MediaServer\Sync\MediaServerAdapters;
use App\MediaServer\Sync\MediaServerOwedReadBatch;
use App\MediaServer\Sync\MediaServerScanFill;
use App\MediaServer\Sync\MediaServerSync;
use App\MediaServer\Sync\MediaServerSyncPipeline;
use App\MediaServer\Sync\MediaServerSyncRequest;
use Tests\Support\Logging\SpyLogger;

/**
 * A {@see MediaServerSync} whose scoped pass reaches a Plex or Jellyfin family double in the
 * argument order the scan suites were written against, so their expectations read each call
 * as they always did. A scan's pass reaches the same doubles with its paths and the owed titles
 * its fence keeps. Its other entry points are the real ones over an empty registry.
 */
final class ForwardingMediaServerSync extends MediaServerSync
{
    public function __construct(
        private readonly PlexScanCalls           $plex,
        private readonly JellyfinFamilyScanCalls $family,
    ) {
        $pipeline = (new \ReflectionClass(MediaServerSyncPipeline::class))->newInstanceWithoutConstructor();
        parent::__construct($pipeline, new MediaServerAdapters([]), new SpyLogger());
    }

    public function syncForScan(MediaServerService $service, ScanPaths $paths, MediaServerSyncRequest $request, MediaServerOwedReadBatch $owedReads, MediaServerScanFill $fill): array
    {
        return $this->syncForScanReading($service, $paths, $request, self::pendingTitlePaths($service, $owedReads, $fill, $paths->fence));
    }

    /** @param array<string, list<string>> $pendingTitlePaths */
    #[\Override]
    public function syncForScanReading(MediaServerService $service, ScanPaths $paths, MediaServerSyncRequest $request, array $pendingTitlePaths): array
    {
        return $this->syncScopedForPaths($service, $paths->paths, new MediaServerSyncRequest(
            sweep: $request->sweep,
            checkFiles: $request->checkFiles,
            enrichLeaves: $request->enrichLeaves,
            respectWatermark: $request->respectWatermark,
            progress: $request->progress,
            fullWalk: $request->fullWalk,
            musicSections: $request->musicSections,
            deferredMerge: $request->deferredMerge,
            pendingTitlePaths: $pendingTitlePaths,
            sweepsAfterCountCheck: $request->sweepsAfterCountCheck,
            mayGoOn: $request->mayGoOn,
            feedTitles: $request->feedTitles,
            walkCovers: $request->walkCovers,
        ));
    }

    public function syncScopedForPaths(MediaServerService $service, array $scopePaths, MediaServerSyncRequest $request): array
    {
        if ($service === MediaServerService::from('plex')) {
            return $this->plex->syncScopedForPaths(
                $scopePaths,
                $request->sweep,
                $request->checkFiles,
                $request->respectWatermark,
                $request->progress,
                $request->musicSections,
                $request->deferredMerge,
                $request->pendingTitlePaths,
            );
        }

        return $this->family->syncScopedForPaths(
            $service,
            $scopePaths,
            $request->sweep,
            $request->respectWatermark,
            $request->progress,
            $request->fullWalk,
            $request->musicSections,
            $request->deferredMerge,
            $request->pendingTitlePaths,
            $request->sweepsAfterCountCheck,
        );
    }
}
