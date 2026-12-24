<?php

declare(strict_types=1);

namespace Tests\Support\Scanner;

use App\Core\Progress\WorkProgressListener;
use App\Library\Merge\DeferredMerge;
use App\MediaManager\HeldBackAlbums;
use App\MediaManager\MediaManagerReadPace;
use App\MediaManager\MediaManagerSyncStats;

/**
 * The scan's four media manager passes with the type last, the argument order the scan suites
 * were written against. A suite mocks this, and {@see ForwardingMediaManagerScanSync} hands
 * each port call to it, so the suite's expectations read the calls as they always did.
 */
interface MediaManagerScanCalls
{
    public function syncQuick(
        ?string               $directoryPrefix = null,
        ?WorkProgressListener $progress = null,
        ?string               $onlyType = null,
    ): MediaManagerSyncStats;

    /** @param array<int, string> $titlePaths */
    public function syncChangedTitles(
        array                 $titlePaths,
        ?WorkProgressListener $progress = null,
        ?DeferredMerge        $deferredMerge = null,
        ?string               $onlyType = null,
    ): MediaManagerSyncStats;

    public function syncOwedTitles(
        ?WorkProgressListener $progress = null,
        ?DeferredMerge        $deferredMerge = null,
        ?string               $onlyType = null,
    ): MediaManagerSyncStats;

    public function countOwedTitles(string $type): int;

    public function owesAnArtistList(string $type): bool;

    public function owedReadSeconds(string $type): ?float;

    public function readPace(string $type): ?MediaManagerReadPace;

    /**
     * @param array<int, string> $directoryPrefixes
     * @param list<int> $skipTitleIds
     */
    public function syncForceForDirectories(
        array                 $directoryPrefixes,
        bool                  $preferBulkPathLookup = false,
        ?WorkProgressListener $progress = null,
        array                 $skipTitleIds = [],
        ?DeferredMerge        $deferredMerge = null,
        ?string               $onlyType = null,
        ?HeldBackAlbums       $heldBack = null,
    ): MediaManagerSyncStats;

    /**
     * The unscoped force pass, which no scan reaches. The suites assert that it stays so.
     *
     * @param list<int> $skipTitleIds
     */
    public function syncForce(
        ?string               $directoryPrefix = null,
        bool                  $preferBulkPathLookup = false,
        ?WorkProgressListener $progress = null,
        array                 $skipTitleIds = [],
        ?DeferredMerge        $deferredMerge = null,
        ?string               $onlyType = null,
    ): MediaManagerSyncStats;
}
