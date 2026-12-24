<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPort;
use App\Core\Progress\WorkProgressListener;
use App\Library\Merge\DeferredMerge;
use App\Library\Scanner\ScanFence;
use App\Library\Scanner\ScanPaths;

/**
 * The media manager syncs a library scan runs: the quick top-up, the changed-title pass, the
 * owed-read pass and the force pass.
 *
 * {@see MediaManagerScanSyncs} maps each type in {@see types()} to its implementation. One
 * implementation may serve several types, so every pass names the type it syncs, and covers
 * only that type's titles. docs/LIBRARY_SCAN_CONTRACT.md says which pass a scan may run.
 *
 * A library scan reaches a media manager only through the passes that take the scan's
 * {@see ScanFence} or the {@see ScanPaths} it selected, so a scan over selected paths reads no
 * title outside them, and every title it leaves out stays owed for the next run that covers
 * it. docs/LIBRARY_SCAN_CONTRACT.md "A scan over selected paths stays inside them" states the
 * rule, and `ScanWorkStaysInsideItsPathsRule` refuses scan code that hands a pass a plain path.
 */
interface MediaManagerScanSync extends ConnectionPort
{
    /**
     * Syncs the titles that hold no freshness stamp, under a directory prefix when one is given.
     *
     * @param string $type A type of {@see types()}, whose titles the pass covers.
     */
    public function syncQuick(
        string                $type,
        ?string               $directoryPrefix = null,
        ?WorkProgressListener $progress = null,
    ): MediaManagerSyncStats;

    /**
     * Syncs the titles at these paths, whatever data they already hold, in one pass.
     *
     * @param string $type See {@see syncQuick()}.
     * @param array<int, string> $titlePaths
     * @param DeferredMerge|null $deferredMerge Collects the titles to merge, for a caller that merges once at the end of its pass.
     */
    public function syncChangedTitles(
        string                $type,
        array                 $titlePaths,
        ?WorkProgressListener $progress = null,
        ?DeferredMerge        $deferredMerge = null,
    ): MediaManagerSyncStats;

    /**
     * {@see syncChangedTitles()} for a library scan, over the scan's changed titles inside its
     * fence.
     *
     * @param string $type See {@see syncQuick()}.
     * @param DeferredMerge|null $deferredMerge See {@see syncChangedTitles()}.
     */
    public function syncChangedTitlesForScan(
        string                $type,
        ScanPaths             $titlePaths,
        ?WorkProgressListener $progress = null,
        ?DeferredMerge        $deferredMerge = null,
    ): MediaManagerSyncStats;

    /**
     * Reads the owed title folders of this type whose next read is due and that the fence holds.
     * An owed title outside the fence stays owed exactly as it was, so a scan over selected paths
     * leaves it for the next run that covers it. See {@see MediaManagerOwedReads}.
     *
     * @param string $type See {@see syncQuick()}.
     * @param DeferredMerge|null $deferredMerge See {@see syncChangedTitles()}.
     */
    public function syncOwedTitles(
        string                $type,
        ScanFence             $fence,
        ?WorkProgressListener $progress = null,
        ?DeferredMerge        $deferredMerge = null,
    ): MediaManagerSyncStats;

    /**
     * How many owed title folders of this type the fence holds that are due now, which
     * {@see syncOwedTitles()} would read. A scan's progress bar prices them before its first
     * write.
     *
     * @param string $type See {@see syncQuick()}.
     */
    public function countOwedTitles(string $type, ScanFence $fence): int;

    /**
     * Whether an owed title folder of this type that the fence holds and that is due now has no
     * artist an earlier read stored, so {@see syncOwedTitles()} may read the service's whole
     * artist list once. A scan's progress bar prices that list.
     *
     * @param string $type See {@see syncQuick()}.
     */
    public function owesAnArtistList(string $type, ScanFence $fence): bool;

    /**
     * Seconds {@see syncOwedTitles()} takes over the owed title folders this type would read, at
     * the pace its connections measured on their last pass, or null while none has one, which
     * leaves a scan's progress bar at the type's constants. See {@see MediaManagerReadPaces}.
     *
     * @param string $type See {@see syncQuick()}.
     */
    public function owedReadSeconds(string $type, ScanFence $fence): ?float;

    /**
     * The slowest pace this type's usable connections measured on their last pass, or null while
     * none has one. A scan prices the new albums its walk finds at it. See
     * {@see MediaManagerReadPaces}.
     *
     * @param string $type See {@see syncQuick()}.
     */
    public function readPace(string $type): ?MediaManagerReadPace;

    /**
     * Compares every title under these prefixes with the service and refreshes it, in one
     * pass. An empty list covers the whole library.
     *
     * @param string $type See {@see syncQuick()}.
     * @param array<int, string> $directoryPrefixes
     * @param list<int> $skipTitleIds Titles a later pass syncs instead.
     * @param DeferredMerge|null $deferredMerge See {@see syncChangedTitles()}.
     * @param HeldBackAlbums|null $heldBack The albums an earlier pass held back, when this is the
     *        pass that reads them, and null for any other pass.
     */
    public function syncForceForDirectories(
        string                $type,
        array                 $directoryPrefixes,
        bool                  $preferBulkPathLookup = false,
        ?WorkProgressListener $progress = null,
        array                 $skipTitleIds = [],
        ?DeferredMerge        $deferredMerge = null,
        ?HeldBackAlbums       $heldBack = null,
    ): MediaManagerSyncStats;

    /**
     * {@see syncForceForDirectories()} for a library scan, over the scan's folders inside its
     * fence. An empty selection covers the whole library only for a fence of every library, and
     * covers nothing inside a fence over selected paths.
     *
     * @param string $type See {@see syncQuick()}.
     * @param list<int> $skipTitleIds Titles a later pass syncs instead.
     * @param DeferredMerge|null $deferredMerge See {@see syncChangedTitles()}.
     * @param HeldBackAlbums|null $heldBack See {@see syncForceForDirectories()}.
     */
    public function syncForceForScan(
        string                $type,
        ScanPaths             $directoryPrefixes,
        bool                  $preferBulkPathLookup = false,
        ?WorkProgressListener $progress = null,
        array                 $skipTitleIds = [],
        ?DeferredMerge        $deferredMerge = null,
        ?HeldBackAlbums       $heldBack = null,
    ): MediaManagerSyncStats;
}
