<?php

declare(strict_types=1);

namespace Tests\Support\Scanner;

use App\Core\Progress\WorkProgressListener;
use App\Library\Merge\DeferredMerge;
use App\Library\Scanner\ScanFence;
use App\Library\Scanner\ScanPaths;
use App\MediaManager\HeldBackAlbums;
use App\MediaManager\MediaManagerReadPace;
use App\MediaManager\MediaManagerScanSync;
use App\MediaManager\MediaManagerScanSyncs;
use App\MediaManager\MediaManagerSyncStats;

/**
 * A {@see MediaManagerScanSync} that hands every pass to a {@see MediaManagerScanCalls} double,
 * with the type moved to the end where the scan suites expect it.
 */
final class ForwardingMediaManagerScanSync implements MediaManagerScanSync
{
    /** @param list<string> $types */
    public function __construct(
        private readonly MediaManagerScanCalls $calls,
        private readonly array $types,
    ) {}

    /**
     * A registry whose every type reaches `$calls`, in the catalog's media manager order
     * unless the suite names its own types.
     *
     * @param list<string> $types
     */
    public static function registry(MediaManagerScanCalls $calls, array $types = ['radarr', 'sonarr', 'lidarr']): MediaManagerScanSyncs
    {
        $sync = new self($calls, $types);

        return new MediaManagerScanSyncs(array_fill_keys($types, $sync));
    }

    public function types(): array
    {
        return $this->types;
    }

    public function syncQuick(string $type, ?string $directoryPrefix = null, ?WorkProgressListener $progress = null): MediaManagerSyncStats
    {
        return $this->calls->syncQuick($directoryPrefix, $progress, $type);
    }

    public function syncChangedTitles(string $type, array $titlePaths, ?WorkProgressListener $progress = null, ?DeferredMerge $deferredMerge = null): MediaManagerSyncStats
    {
        return $this->calls->syncChangedTitles($titlePaths, $progress, $deferredMerge, $type);
    }

    public function syncChangedTitlesForScan(string $type, ScanPaths $titlePaths, ?WorkProgressListener $progress = null, ?DeferredMerge $deferredMerge = null): MediaManagerSyncStats
    {
        return $this->calls->syncChangedTitles($titlePaths->paths, $progress, $deferredMerge, $type);
    }

    public function syncOwedTitles(string $type, ScanFence $fence, ?WorkProgressListener $progress = null, ?DeferredMerge $deferredMerge = null): MediaManagerSyncStats
    {
        return $this->calls->syncOwedTitles($progress, $deferredMerge, $type);
    }

    public function countOwedTitles(string $type, ScanFence $fence): int
    {
        return $this->calls->countOwedTitles($type);
    }

    public function owesAnArtistList(string $type, ScanFence $fence): bool
    {
        return $this->calls->owesAnArtistList($type);
    }

    public function owedReadSeconds(string $type, ScanFence $fence): ?float
    {
        return $this->calls->owedReadSeconds($type);
    }

    public function readPace(string $type): ?MediaManagerReadPace
    {
        return $this->calls->readPace($type);
    }

    public function syncForceForDirectories(
        string                $type,
        array                 $directoryPrefixes,
        bool                  $preferBulkPathLookup = false,
        ?WorkProgressListener $progress = null,
        array                 $skipTitleIds = [],
        ?DeferredMerge        $deferredMerge = null,
        ?HeldBackAlbums       $heldBack = null,
    ): MediaManagerSyncStats {
        return $this->calls->syncForceForDirectories($directoryPrefixes, $preferBulkPathLookup, $progress, $skipTitleIds, $deferredMerge, $type, $heldBack);
    }

    public function syncForceForScan(
        string                $type,
        ScanPaths             $directoryPrefixes,
        bool                  $preferBulkPathLookup = false,
        ?WorkProgressListener $progress = null,
        array                 $skipTitleIds = [],
        ?DeferredMerge        $deferredMerge = null,
        ?HeldBackAlbums       $heldBack = null,
    ): MediaManagerSyncStats {
        return $this->calls->syncForceForDirectories($directoryPrefixes->paths, $preferBulkPathLookup, $progress, $skipTitleIds, $deferredMerge, $type, $heldBack);
    }
}
