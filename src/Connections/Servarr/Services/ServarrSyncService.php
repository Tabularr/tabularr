<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Services;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionRunWatch;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Servarr\Clients\ServarrBulkClient;
use App\Connections\Servarr\Clients\ServarrLookupClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Resolution\ServarrTitlePath;
use App\Connections\Servarr\ServarrModule;
use App\Connections\Servarr\Sync\LidarrSyncAdapter;
use App\Connections\Servarr\Sync\RadarrSyncAdapter;
use App\Connections\Servarr\Sync\ServarrFilesOnDisk;
use App\Connections\Servarr\Sync\ServarrSyncAdapter;
use App\Connections\Servarr\Sync\ServarrSyncNames;
use App\Connections\Servarr\Sync\ServarrSyncPass;
use App\Connections\Servarr\Sync\ServarrTitleVerdicts;
use App\Connections\Servarr\Sync\SonarrSyncAdapter;
use App\Connections\Servarr\Updates\ServarrOwedPathSender;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Progress\NullWorkProgress;
use App\Core\Progress\WorkProgressListener;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\ListWords;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Merge\DeferredMerge;
use App\Library\Merge\MergeProgress;
use App\Library\Merge\MetadataMergeService;
use App\Library\Scanner\ScanFence;
use App\Library\Scanner\ScanPaths;
use App\MediaManager\HeldBackAlbums;
use App\MediaManager\MediaManagerOwedReads;
use App\MediaManager\MediaManagerReadPace;
use App\MediaManager\MediaManagerScanCoverage;
use App\MediaManager\MediaManagerScanSync;
use App\MediaManager\MediaManagerSyncStats;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaManager\Repositories\MediaManagerTitleAbsenceRepository;
use App\MediaManager\Repositories\MediaManagerTitleRepository;

/**
 * Syncs Tabularr's titles with what Sonarr, Radarr, and Lidarr hold, in one reconcile shared by
 * the three apps, then materializes canonical metadata through MetadataMergeService.
 *
 * The reconcile runs in small steps. {@see selectTitles()} picks the titles a usable connection
 * covers and groups them by the app's adapter and address. {@see openPass()} starts the pass.
 * {@see reconcileCatalogs()} hands each adapter its groups: {@see SonarrSyncAdapter} and
 * {@see RadarrSyncAdapter} look each title up alone, and {@see LidarrSyncAdapter} walks its
 * artists for the albums, after the others, once their catalogs are dropped.
 * {@see recordVerdicts()} warns of what matched nothing and records the absences and releases,
 * and {@see closePass()} merges, reports, and settles the owed reads.
 *
 * Quick mode, in syncQuick(), fetches only rows where remote_updated_at IS NULL. It is the
 * fast top-up that runs after a library scan, so newly discovered titles get their metadata
 * without touching already-synced rows.
 *
 * Force mode, in syncForce(), walks every row in media_titles, or every row under a given
 * directory prefix, compares the current winning Servarr satellite values against the live
 * response, and refreshes the source row. remote_updated_at is refreshed on every source row,
 * so the last check is visible.
 *
 * Both modes accept an optional $directoryPrefix that narrows the work to a subtree of the
 * library, such as after scanning a single show folder.
 *
 * @phpstan-import-type MediaTitleRow from MediaManagerSatelliteRepository
 * @phpstan-import-type ServarrSyncGroup from ServarrSyncAdapter
 * @phpstan-import-type TitleVerdicts from ServarrSyncPass
 */
class ServarrSyncService implements MediaManagerScanSync
{
    /**
     * The adapters, those that look each title up alone first, in the order the reconcile runs them.
     *
     * @var list<ServarrSyncAdapter>
     */
    private readonly array $adapters;

    public function __construct(
        private readonly LoggerInterface         $logger,
        private readonly ServarrContextProcessor $servarrContextProcessor,
        private readonly ServarrBulkClient       $servarrBulkClient,
        private readonly ServarrLookupClient     $servarrLookupClient,
        private readonly MediaManagerSatelliteRepository  $mediaManagerSatelliteRepository,
        private readonly MediaManagerTitleRepository  $servarrTitleRepository,
        private readonly MediaManagerTitleAbsenceRepository $mediaManagerTitleAbsenceRepository,
        private readonly MetadataMergeService    $metadataMergeService,
        private readonly MediaWriteTransaction   $mediaWriteTransaction,
        private readonly ResultHandler           $resultHandler,
        private readonly ServarrRootFolderRecorder $rootFolderRecorder,
        private readonly ServarrOwedPathSender   $owedPaths,
        private readonly MediaManagerOwedReads   $owedReads,
        private readonly ServarrTitleVerdicts    $verdicts,
        private readonly ServarrFilesOnDisk      $filesOnDisk,
        SonarrSyncAdapter                        $sonarr,
        RadarrSyncAdapter                        $radarr,
        LidarrSyncAdapter                        $lidarr,
        /**
         * The open run's watch, which a scan holds. Optional for the tests, and the container
         * names it, because PHP-DI skips an optional parameter.
         */
        private readonly ?ConnectionRunWatch $runWatch = null,
    ) {
        $this->adapters = [$sonarr, $radarr, $lidarr];
    }

    public function types(): array
    {
        return array_map(
            static fn(ConnectionTypeDescriptor $descriptor): string => $descriptor->type,
            ServarrModule::descriptors(),
        );
    }

    /**
     * Sends each Sonarr and Radarr connection of the pass the folders it owes, before the pass
     * reads it, so a title that moved while the service did not answer matches the item at its
     * new folder. Lidarr writes no title folder.
     *
     * @param array<int, ServarrContext> $contextsByTitleId
     */
    private function sendOwedPaths(array $contextsByTitleId): void
    {
        $sent = [];
        foreach ($contextsByTitleId as $context) {
            $connectionId = $context->getDbId();
            if ($context->isLidarr() || $connectionId === null || isset($sent[$connectionId])) {
                continue;
            }
            $sent[$connectionId] = true;
            $this->owedPaths->sendOwed($context);
        }
    }

    /**
     * Syncs only rows where remote_updated_at IS NULL, optionally filtered to a directory
     * prefix.
     *
     * The optional `$progress` advances once per title, so a caller such as the library
     * scan's Servarr phase shows movement rather than a frozen bar for however long the API
     * pass takes.
     *
     * @param string $type See {@see syncChangedTitles()}.
     */
    public function syncQuick(
        string                $type,
        ?string               $directoryPrefix = null,
        ?WorkProgressListener $progress = null,
    ): MediaManagerSyncStats {
        $this->logger->verbose('Quick sync started' . ($directoryPrefix ? ' for: ' . $directoryPrefix : '') . '.', LogCategory::forClass(self::class));

        $titles = $this->mediaManagerSatelliteRepository->findTitlesNeedingSync($directoryPrefix);
        // A sync of one folder downloads no catalog, as a scan over selected paths does not.
        return $this->processTitles($titles, forceCompare: false, allowTargetedLookup: false, progress: $progress, onlyType: $type, catalogFence: $directoryPrefix === null ? null : ScanFence::nothing());
    }

    public function syncChangedTitlesForScan(
        string                $type,
        ScanPaths             $titlePaths,
        ?WorkProgressListener $progress = null,
        ?DeferredMerge        $deferredMerge = null,
    ): MediaManagerSyncStats {
        return $this->changedTitles($type, $titlePaths->paths, $progress, $deferredMerge, $titlePaths->fence->wholeLibraries());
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
        // An empty list covers the whole library, which only a fence of every library may ask for.
        if ($directoryPrefixes->isEmpty() && !$directoryPrefixes->fence->coversEveryLibrary()) {
            return new MediaManagerSyncStats();
        }

        // The catalog is listed for the titles of the libraries the fence holds whole, and the
        // pass looks titles up in it first only when every folder it reads lies in such a library.
        $wholeLibraries = $directoryPrefixes->fence->wholeLibraries();
        $wholeOnly = $directoryPrefixes->isEmpty() || $wholeLibraries->holdsAll($directoryPrefixes->paths);

        return $this->syncForceForDirectories($type, $directoryPrefixes->paths, $preferBulkPathLookup && $wholeOnly, $progress, $skipTitleIds, $deferredMerge, $heldBack, $wholeLibraries);
    }

    /**
     * Syncs the titles at these paths, whatever data they already hold, in a single pass.
     *
     * A plain library scan hands over the titles whose file set it changed. A file Sonarr,
     * Radarr or Lidarr upgraded, or that anything renamed, is a new row with no
     * `mediamanager_files` row while its title still holds a fresh stamp, so selecting only
     * the titles that need a sync would leave that file undecorated until a Scan & Update.
     * Each title is matched against the service's file list for that title alone, and a
     * title holding a remote id from this connection is fetched by that id rather than
     * through the catalog.
     *
     * The paths are titles rather than directories, so a title below one is not synced. The
     * tag-catalog pull, the bulk map and the Lidarr artist walk are per-pass costs, which is
     * why the whole ledger goes in one call rather than one per title.
     *
     * @param string $type A connection type of this module, which limits the pass to its titles.
     * @param array<int, string> $titlePaths
     * @param DeferredMerge|null $deferredMerge Collects the titles to merge, for a caller that merges once at the end of its pass.
     */
    public function syncChangedTitles(
        string                $type,
        array                 $titlePaths,
        ?WorkProgressListener $progress = null,
        ?DeferredMerge        $deferredMerge = null,
    ): MediaManagerSyncStats {
        return $this->changedTitles($type, $titlePaths, $progress, $deferredMerge, ScanFence::everyLibrary());
    }

    /**
     * {@see syncChangedTitles()}, with `$catalogFence` holding the titles that may be looked for
     * in the downloaded catalog, so in a scan over selected paths a title outside the libraries
     * it holds whole that neither id nor the history finds stays owed rather than download the
     * catalog.
     *
     * @param array<int, string> $titlePaths
     */
    private function changedTitles(
        string                $type,
        array                 $titlePaths,
        ?WorkProgressListener $progress,
        ?DeferredMerge        $deferredMerge,
        ScanFence             $catalogFence,
    ): MediaManagerSyncStats {
        $normalizedPaths = array_values(array_unique(array_filter(
            array_map(
                static fn(string $path): string => PathNormalizer::normalize($path),
                $titlePaths,
            ),
            static fn(string $path): bool => $path !== '',
        )));

        // An empty scope means nothing changed rather than sync the whole library, which is
        // the opposite of syncForceForDirectories()'s unscoped fallback. A plain scan that
        // discovered nothing does nothing.
        if ($normalizedPaths === []) {
            $this->logger->verbose('Quick sync: empty scope — nothing to do.', LogCategory::forClass(self::class));
            return new MediaManagerSyncStats();
        }

        $this->logger->verbose('Quick sync started for ' . CountFormatter::withNoun(count($normalizedPaths), 'changed title folder', 'changed title folders') . '.', LogCategory::forClass(self::class));

        return $this->processTitles(
            $this->mediaManagerSatelliteRepository->findTitlesAtPaths($normalizedPaths),
            forceCompare       : false,
            allowTargetedLookup: true,
            progress           : $progress,
            deferredMerge      : $deferredMerge,
            onlyType           : $type,
            catalogFence       : $catalogFence,
        );
    }

    /**
     * Reads the owed title folders of this type whose next read is due and that the fence holds.
     *
     * It makes an interrupted scan recoverable. The walk owes each title folder before it writes
     * the file that changed it, so a scan canceled, killed or restarted before its Servarr phase
     * leaves the debt, and the next scan of every library reads the folder even when it walks
     * other folders or none. A scan over selected paths reads only the owed folders in its paths
     * and leaves the rest owed, as docs/LIBRARY_SCAN_CONTRACT.md "A scan over selected paths
     * stays inside them" states. A read the service answers retires the debt in {@see processTitles()}, so the
     * owed list empties itself and a plain scan with nothing owed costs one indexed read of an
     * empty table. A folder no media manager covers is dropped, because no pass can read it.
     *
     * @param string $type See {@see syncChangedTitles()}.
     * @param DeferredMerge|null $deferredMerge See {@see syncChangedTitles()}.
     */
    public function syncOwedTitles(
        string                $type,
        ScanFence             $fence,
        ?WorkProgressListener $progress = null,
        ?DeferredMerge        $deferredMerge = null,
    ): MediaManagerSyncStats {
        [$mine, $uncovered] = $this->dueOwedTitlePaths($type, $fence);
        $this->owedReads->drop($uncovered);
        if ($mine === []) {
            return new MediaManagerSyncStats();
        }

        $this->logger->verbose(sprintf(
            'Owed read of %s a previous scan changed and the media manager has not answered for.',
            CountFormatter::withNoun(count($mine), 'title', 'titles'),
        ), LogCategory::forClass(self::class));

        return $this->processTitles(
            $this->mediaManagerSatelliteRepository->findTitlesAtPaths($mine),
            forceCompare       : false,
            allowTargetedLookup: true,
            progress           : $progress,
            deferredMerge      : $deferredMerge,
            onlyType           : $type,
            catalogFence       : $fence->wholeLibraries(),
        );
    }

    public function countOwedTitles(string $type, ScanFence $fence): int
    {
        return count($this->dueOwedTitlePaths($type, $fence)[0]);
    }

    /**
     * True when a due owed title has no stored artist, which the pass would find under that
     * artist without the list. An album its history names is still found without the list, so
     * the price can include a list the pass does not read, which costs the bar 1.45 s at most.
     */
    public function owesAnArtistList(string $type, ScanFence $fence): bool
    {
        $mine = $this->dueOwedTitlePaths($type, $fence)[0];
        if ($mine === []) {
            return false;
        }
        $rows = $this->mediaManagerSatelliteRepository->findTitlesAtPaths($mine);
        foreach ($rows as $row) {
            if ((int) ($row['artist_remote_id'] ?? 0) <= 0) {
                return true;
            }
        }

        // A folder no title holds yet has no stored artist either.
        return count($rows) < count($mine);
    }

    /**
     * The due owed title folders of this type that the fence holds, and those of them no media
     * manager covers. A folder outside the fence is in neither list, so its row stays as it was.
     *
     * @return array{list<string>, list<string>}
     */
    private function dueOwedTitlePaths(string $type, ScanFence $fence): array
    {
        $due = $fence->keep($this->owedReads->due());
        if ($due === []) {
            return [[], []];
        }

        $typePaths = $this->servarrContextProcessor->coveredLibraryPaths($type);
        $anyPaths = $this->servarrContextProcessor->coveredLibraryPaths();
        $mine = [];
        $uncovered = [];
        foreach ($due as $titlePath) {
            $normalized = PathNormalizer::normalize($titlePath);
            if (self::isUnderAny($normalized, $typePaths)) {
                $mine[] = $normalized;
            } elseif (!self::isUnderAny($normalized, $anyPaths)) {
                $uncovered[] = $titlePath;
            }
        }

        return [$mine, $uncovered];
    }

    /**
     * Seconds the owed read pass of this type takes at the pace its connections measured on
     * their last pass that walked artists, the slowest of them, or null while none of them has
     * one, which leaves the bar at the type's constants. The pass walks one artist for each
     * stored artist of an owed album and one for each album with none, reads the tracks of each
     * album, and reads the artist list once when an album has no stored artist, which a list no
     * pass has read yet prices at the type's constant.
     */
    public function owedReadSeconds(string $type, ScanFence $fence): ?float
    {
        // Only Lidarr's pass walks artists, so only its connections keep a pace.
        $listMicroseconds = null;
        foreach (ServarrModule::descriptors() as $descriptor) {
            if ($descriptor->type === $type && $descriptor->libraryKind === MediaKind::Music) {
                $listMicroseconds = $descriptor->scanWeights->owedArtistListMicroseconds;
            }
        }
        $mine = $listMicroseconds === null ? [] : $this->dueOwedTitlePaths($type, $fence)[0];
        if ($mine === []) {
            return null;
        }
        $connectionIds = [];
        foreach ($mine as $titlePath) {
            $connectionId = $this->servarrContextProcessor->create($titlePath)?->getDbId() ?? 0;
            if ($connectionId > 0) {
                $connectionIds[$connectionId] = $connectionId;
            }
        }
        $pace = $this->owedReads->paces()->slowest(array_values($connectionIds));
        if ($pace === null) {
            return null;
        }
        $rows = $this->mediaManagerSatelliteRepository->findTitlesAtPaths($mine);
        $storedArtists = [];
        $withoutArtist = count($mine) - count($rows);
        foreach ($rows as $row) {
            $artistId = (int) ($row['artist_remote_id'] ?? 0);
            if ($artistId > 0) {
                $storedArtists[$artistId] = true;
            } else {
                $withoutArtist++;
            }
        }
        return $pace->seconds(count($storedArtists) + $withoutArtist, count($mine), $withoutArtist > 0 && $listMicroseconds > 0, $listMicroseconds);
    }

    public function readPace(string $type): ?MediaManagerReadPace
    {
        return self::walksArtists($type) ? $this->owedReads->paces()->slowest($this->servarrContextProcessor->usableConnectionIds($type)) : null;
    }

    /** Whether `$type` is a media manager whose pass walks artists, which only such a pass times. */
    private static function walksArtists(string $type): bool
    {
        foreach (ServarrModule::descriptors() as $descriptor) {
            if ($descriptor->type === $type && $descriptor->libraryKind === MediaKind::Music) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $libraryPaths */
    private static function isUnderAny(string $path, array $libraryPaths): bool
    {
        foreach ($libraryPaths as $libraryPath) {
            if (PathNormalizer::isDescendantOrSelf($path, $libraryPath)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Syncs all rows, comparing current database values to the live API response and
     * updating what has changed, optionally filtered to a directory prefix.
     *
     * @param list<int> $skipTitleIds Deferred titles; see {@see processTitles()}.
     * @param DeferredMerge|null $deferredMerge See {@see syncChangedTitles()}.
     * @param string|null $onlyType A connection type of this module that limits the pass to its titles. Null covers every type.
     */
    public function syncForce(
        ?string               $directoryPrefix = null,
        bool                  $preferBulkPathLookup = false,
        ?WorkProgressListener $progress = null,
        array                 $skipTitleIds = [],
        ?DeferredMerge        $deferredMerge = null,
        ?string               $onlyType = null,
    ): MediaManagerSyncStats {
        $this->logger->verbose('Force sync started' . ($directoryPrefix ? ' for: ' . $directoryPrefix : '') . '.', LogCategory::forClass(self::class));

        $titles = $this->mediaManagerSatelliteRepository->findAllTitles($directoryPrefix);
        if ($directoryPrefix !== null) {
            $this->logger->debug(sprintf(
                'findAllTitles prefix="%s" → %s',
                $directoryPrefix,
                CountFormatter::withNoun(count($titles), 'title', 'titles'),
            ), LogCategory::forClass(self::class));
        }
        return $this->processTitles(
            $titles,
            forceCompare        : true,
            allowTargetedLookup : false,
            preferBulkPathLookup: $preferBulkPathLookup,
            progress            : $progress,
            skipTitleIds        : $skipTitleIds,
            deferredMerge       : $deferredMerge,
            onlyType            : $onlyType,
        );
    }

    /**
     * Syncs all rows under any of the provided directory prefixes in a single pass.
     *
     * This avoids repeated processTitles() runs, and the repeated bulk-map setup that comes
     * with them, when a scan is scoped to several --dir values.
     *
     * @param string $type See {@see syncChangedTitles()}.
     * @param array<int, string> $directoryPrefixes
     * @param list<int> $skipTitleIds Deferred titles; see {@see processTitles()}.
     * @param DeferredMerge|null $deferredMerge See {@see syncChangedTitles()}.
     * @param HeldBackAlbums|null $heldBack The albums wave 1 held back, when this is wave 2's pass.
     * @param ScanFence|null $catalogFence The titles that may be looked for in the downloaded
     *        catalog, see {@see processTitles()}, and null for every title.
     */
    public function syncForceForDirectories(
        string                $type,
        array                 $directoryPrefixes,
        bool                  $preferBulkPathLookup = false,
        ?WorkProgressListener $progress = null,
        array                 $skipTitleIds = [],
        ?DeferredMerge        $deferredMerge = null,
        ?HeldBackAlbums       $heldBack = null,
        ?ScanFence            $catalogFence = null,
    ): MediaManagerSyncStats {
        $normalizedPrefixes = array_values(array_unique(array_filter(
            array_map(
                static fn(string $prefix): string => PathNormalizer::normalize($prefix),
                $directoryPrefixes,
            ),
            static fn(string $prefix): bool => $prefix !== '',
        )));

        if ($normalizedPrefixes === []) {
            return $this->syncForce(null, $preferBulkPathLookup, $progress, $skipTitleIds, $deferredMerge, $type);
        }

        $this->logger->verbose('Force sync started for multiple folders: ' . count($normalizedPrefixes) . '.', LogCategory::forClass(self::class));

        $titlesById = [];
        foreach ($normalizedPrefixes as $prefix) {
            $prefixTitles = $this->mediaManagerSatelliteRepository->findAllTitles($prefix);
            $this->logger->debug(sprintf(
                'findAllTitles prefix="%s" → %s',
                $prefix,
                CountFormatter::withNoun(count($prefixTitles), 'title', 'titles'),
            ), LogCategory::forClass(self::class));
            foreach ($prefixTitles as $row) {
                $rowId = $row['id'];
                if ($rowId > 0) {
                    $titlesById[$rowId] = $row;
                }
            }
        }

        $titles = array_values($titlesById);
        return $this->processTitles(
            $titles,
            forceCompare        : true,
            allowTargetedLookup : !$preferBulkPathLookup,
            preferBulkPathLookup: $preferBulkPathLookup,
            progress            : $progress,
            skipTitleIds        : $skipTitleIds,
            deferredMerge       : $deferredMerge,
            onlyType            : $type,
            catalogFence        : $catalogFence,
            heldBack            : $heldBack,
        );
    }

    // Private.

    /**
     * The shared reconcile, in the steps the class docblock names.
     *
     * @param array<int, MediaTitleRow> $titles
     * @param list<int> $skipTitleIds Titles this pass must not touch, which are the scan's
     *        deferred set; see docs/LIBRARY_SCAN_CONTRACT.md "Fetching less is only allowed".
     *
     * A skipped title makes no API call and never reaches the probed-with-no-match ledger. A
     * `mediamanager_title_absences` row is a permanent verdict that answers for the title, and
     * concluding one for an album whose MusicBrainz tags this scan has not extracted is a verdict
     * no later pass revisits. Deferred titles are re-synced by the parallel scan's wave 2 once
     * the mediainfo phase has finished, and a skipped title's owed read is left due, so if the
     * scan dies between the waves {@see syncOwedTitles()} reads it on the next scan.
     *
     * `$onlyType` drops every title whose connection has another type before any call, so a
     * scan runs one pass per media manager and each reports progress against its own titles.
     * A dropped title is neither skipped nor discounted, because another pass owns it.
     *
     * @param DeferredMerge|null $deferredMerge See {@see syncChangedTitles()}.
     *
     * `$catalogFence` holds the titles that may be looked for in the downloaded catalog, and null
     * holds every title. A scan over selected paths reads nothing outside them, as
     * docs/LIBRARY_SCAN_CONTRACT.md "A scan over selected paths stays inside them" states, so it
     * gives the libraries it holds whole, which it reads as a scan of every library does. A title
     * outside them that neither its stored id, its folder's id, nor the history finds is then left
     * unanswered rather than looked for in the downloaded catalog, so its owed read stays due for
     * the next run that covers its library.
     *
     * `$heldBack` holds the albums wave 1 held back when this pass is wave 2's, see
     * {@see HeldBackAlbums}.
     */
    private function processTitles(
        array                 $titles,
        bool                  $forceCompare,
        bool                  $allowTargetedLookup,
        bool                  $preferBulkPathLookup = false,
        ?WorkProgressListener $progress = null,
        array                 $skipTitleIds = [],
        ?DeferredMerge        $deferredMerge = null,
        ?string               $onlyType = null,
        ?ScanFence            $catalogFence = null,
        ?HeldBackAlbums       $heldBack = null,
    ): MediaManagerSyncStats {
        $pass = new ServarrSyncPass(
            forceCompare        : $forceCompare,
            allowTargetedLookup : $allowTargetedLookup,
            preferBulkPathLookup: $preferBulkPathLookup,
            catalogFence        : $catalogFence ?? ScanFence::everyLibrary(),
            libraryFolders      : $this->libraryFolders(),
            handedTitleIds      : array_fill_keys(array_column($titles, 'id'), true),
            newTitlePath        : $this->titlePathFor(...),
            heldBack            : $heldBack,
        );
        $progress ??= new NullWorkProgress();
        $readTitleIds = $this->reconcileCatalogs($pass, $this->selectTitles($pass, $titles, $skipTitleIds, $onlyType), $progress);
        $this->recordVerdicts($pass);
        $this->closePass($pass, $progress, $deferredMerge, $onlyType, $readTitleIds);

        return $pass->stats;
    }

    /**
     * Picks the titles the pass reads, the ones a usable connection of its type covers, gives
     * each its connection in the pass, and groups them by the adapter of their app and by the
     * app's address, in the order the titles came.
     *
     * @param array<int, MediaTitleRow> $titles
     * @param list<int> $skipTitleIds
     * @return array<int, array<string, ServarrSyncGroup>> the groups of each adapter, by its place in the adapters, then by address
     */
    private function selectTitles(ServarrSyncPass $pass, array $titles, array $skipTitleIds, ?string $onlyType): array
    {
        /** @var array<int, true> $skipSet */
        $skipSet = array_fill_keys($skipTitleIds, true);
        /** @var array<int, array<string, ServarrSyncGroup>> $groups */
        $groups = [];
        $discounted = 0;
        $deferred = 0;
        foreach ($titles as $titleRow) {
            $titlePath = (string) ($titleRow['title_path'] ?? '');
            $titleId = (int) ($titleRow['id'] ?? 0);

            // A pass limited to one type resolves the context first, so a title another pass
            // owns is not counted here, deferred or otherwise.
            $context = null;
            $contextResolved = false;
            if ($onlyType !== null) {
                $context = $titlePath !== '' ? $this->servarrContextProcessor->create($titlePath) : null;
                $contextResolved = true;
                if ($context !== null && $context->getType() !== $onlyType) {
                    continue;
                }
            }

            // Dropped before any call, so a deferred title costs nothing and, as the docblock
            // of processTitles() says, cannot reach any verdict this pass records.
            if ($titleId > 0 && isset($skipSet[$titleId])) {
                $pass->stats->incrementSkipped();
                $deferred++;
                continue;
            }

            if (!$contextResolved) {
                $context = $titlePath !== '' ? $this->servarrContextProcessor->create($titlePath) : null;
            }
            $adapter = $context !== null ? $this->adapterOf($context) : null;
            if ($context === null || $adapter === null || $titleId < 1) {
                $discounted++;
                continue;
            }
            // A manager that did not answer earlier in the run, or that the connection monitor
            // holds unavailable, is asked nothing, and the run's closing line names it once. Its
            // titles keep what they hold, and the next scan that may ask it reads them.
            if ($this->runWatch !== null && !$this->runWatch->mayAsk($context->getConnectionKey())) {
                $pass->stats->noteNotAsked();
                continue;
            }

            $pass->total++;
            $pass->contexts[$titleId] = $context;
            $address = ServarrSyncNames::addressKey($context);
            $groups[$adapter][$address] ??= ['context' => $context, 'titles' => []];
            $groups[$adapter][$address]['titles'][] = $titleRow;
        }
        if ($discounted > 0 && $pass->total === 0 && $deferred === 0) {
            // A run that discounted its whole scope read nothing and had nothing to fail
            // on, so the verdict stays success and this sentence is the only thing that can
            // say what happened. It is the commonest way a Servarr sync produces nothing,
            // because a library path with no connection is invisible here, and at verbose
            // the run reads as a healthy no-op.
            $this->logger->warning(MediaManagerScanCoverage::unassignedWarning($discounted), LogCategory::forClass(self::class));
        } elseif ($discounted > 0) {
            $this->logger->verbose(sprintf(
                'Discounted %s outside a usable Sonarr, Radarr, or Lidarr connection.',
                CountFormatter::withNoun($discounted, 'title', 'titles'),
            ), LogCategory::forClass(self::class));
        }
        if ($deferred > 0) {
            $this->logger->verbose(self::deferredLine($deferred), LogCategory::forClass(self::class));
        }
        $this->logger->verbose('Titles to process: ' . $pass->total, LogCategory::forClass(self::class));

        return $groups;
    }

    /** The place in the adapters of the adapter that syncs the connection's type, or null when none does. */
    private function adapterOf(ServarrContext $context): ?int
    {
        foreach ($this->adapters as $index => $adapter) {
            if (in_array($context->getType(), $adapter->types(), true)) {
                return $index;
            }
        }

        return null;
    }

    /**
     * Starts the pass: clears the lookup cache, which outlives a pass, sends each connection
     * the folders it owes before it is read, and starts the progress bar. The pass builds its own
     * path checks, one per connection, and none outlives it, because the person can edit the
     * mappings between runs and this service outlives a request under worker mode.
     */
    private function openPass(ServarrSyncPass $pass, WorkProgressListener $progress): void
    {
        $this->servarrLookupClient->clearCache();
        $this->sendOwedPaths($pass->contexts);
        // The titles every adapter handles count on one counter, so the caller sees a single
        // run to the total rather than one restart for each app.
        $progress->advance(0, $pass->total);
    }

    /**
     * Hands each adapter its groups: first the adapters that look each title up alone, then,
     * once their catalogs are dropped, the adapters that walk their whole catalog, so two
     * catalogs the size of a library are never held at once. Returns every title the pass read.
     *
     * @param array<int, array<string, ServarrSyncGroup>> $groups
     * @return list<int>
     */
    private function reconcileCatalogs(ServarrSyncPass $pass, array $groups, WorkProgressListener $progress): array
    {
        $this->openPass($pass, $progress);
        foreach ($this->adapters as $index => $adapter) {
            if (!$adapter->walksCatalog() && isset($groups[$index])) {
                $adapter->reconcile($pass, array_values($groups[$index]), $progress);
                unset($groups[$index]);
            }
        }

        // Read every connection this pass resolved, the Lidarr ones included, for the title
        // folder warning. The recorder skips a connection it read within its interval.
        $this->rootFolderRecorder->recordFor(array_values($pass->contexts));
        $readTitleIds = array_keys($pass->contexts);

        // The adapters that look titles up alone are done, and their contexts and catalogs are
        // not needed by a walk. Releasing them here avoids overlapping two dataset-sized phases.
        $pass->contexts = [];
        $pass->bulkMaps = [];
        $this->servarrBulkClient->clearCache();

        foreach ($this->adapters as $index => $adapter) {
            if ($adapter->walksCatalog() && isset($groups[$index])) {
                $adapter->reconcile($pass, array_values($groups[$index]), $progress);
            }
        }

        return $readTitleIds;
    }

    /**
     * Warns of a connection or a library folder that matched nothing, recounts the tags, and
     * records the pass's verdicts: the absences, the titles a manager no longer holds, the
     * titles it holds under another path, and the albums another folder holds.
     */
    private function recordVerdicts(ServarrSyncPass $pass): void
    {
        $stats = $pass->stats;
        [$warnedNoMatch, $heldUnderAnotherPath] = $this->warnIfNoTitleMatched($pass, $pass->titleVerdicts, $stats);
        $pass->titleVerdicts = [];
        $this->servarrBulkClient->clearCache();

        // Each tag's title count reads `tags_json`, which the adapters rewrote title by title,
        // so the counts are taken once every title of the pass is written. A pass that wrote no
        // title for a connection recounts nothing, and a pass that wrote any title recounts that
        // connection, a quick pass included, so a newly found title's tags are counted now
        // rather than at the next force pass.
        foreach (array_keys($pass->writtenConnectionIds) as $catalogConnectionId) {
            $this->mediaManagerSatelliteRepository->refreshMediaTagTitleCounts($catalogConnectionId)
                ->log($this->resultHandler, __METHOD__);
        }

        // Record this pass's probed-with-no-match verdicts in `mediamanager_title_absences`. A
        // matched title carries a freshness stamp instead, so its row goes, and an unmatched
        // one gets a row, which answers for it and retires its owed read. A title whose lookup
        // failed is in neither list, stays invisible to both ledgers and is retried, which is
        // the point of the distinction.
        // An album no answer placed or ruled out holds no row either, so its owed read stays and
        // a later read asks about it again, and a row an earlier pass wrote for it goes.
        $matchedTitleIds = array_values(array_unique(array_merge($pass->matchedTitleIds, array_keys($pass->syncedTitleIds), $pass->unplacedTitleIds)));
        if ($matchedTitleIds !== []) {
            $this->mediaManagerTitleAbsenceRepository->forget($matchedTitleIds)
                ->log($this->resultHandler, __METHOD__);
        }
        $unmatchedTitleIds = $pass->unmatchedTitleIds;
        if ($unmatchedTitleIds !== []) {
            $this->mediaManagerTitleAbsenceRepository->recordUnmatched($unmatchedTitleIds, DbClock::now())
                ->log($this->resultHandler, __METHOD__);
            // A title is managed only while its manager holds it, so the rows of a manager that
            // answered that it lists no title in the folder go, and the merge below draws a title
            // that lost rows again from the sources that still hold it. A manager that did not
            // answer is in neither list and changes nothing, and neither does one whose answer
            // in this pass held a failure, because a partial answer may leave out a title it holds.
            // A title the manager has under another path is kept, because the path mapping is what
            // is wrong, and the warning above names it.
            $syncedTitleIds = $pass->syncedTitleIds;
            $answeredInPart = $pass->answeredInPart;
            $releasing = array_filter(
                $pass->releasedConnectionOf,
                static fn(int $connectionId, int $titleId): bool => $connectionId > 0 && !isset($syncedTitleIds[$titleId]) && !isset($answeredInPart[$connectionId])
                    && !isset($heldUnderAnotherPath[$titleId]),
                ARRAY_FILTER_USE_BOTH,
            );
            foreach ($this->releaseTitles($releasing, $pass->releasingContexts, $stats, $warnedNoMatch) as $releasedTitleId) {
                $pass->syncedTitleIds[$releasedTitleId] = true;
                // Its row shows what the manager held, such as the monitored state, which no merge changes.
                $stats->changedRows()->title($releasedTitleId);
            }
            $this->keepTitlesUnderAnotherPath($heldUnderAnotherPath, $stats);
            $this->logger->verbose(sprintf(
                'Recorded %s as probed with no Servarr match.',
                CountFormatter::withNoun(count($unmatchedTitleIds), 'title', 'titles'),
            ), LogCategory::forClass(self::class));
        }
        // A Lidarr album whose track files sit in two folders is answered for the folder its
        // row did not go to, which names the folder that holds it.
        if ($pass->heldElsewhereTitleIds !== []) {
            $this->mediaManagerTitleAbsenceRepository->recordHeldElsewhere($pass->heldElsewhereTitleIds, DbClock::now())
                ->log($this->resultHandler, __METHOD__);
            $this->logger->verbose(sprintf(
                'Recorded %s whose Lidarr album another folder holds.',
                CountFormatter::withNoun(count($pass->heldElsewhereTitleIds), 'album title', 'album titles'),
            ), LogCategory::forClass(self::class));
        }
        $unplaced = count($stats->getUnplacedTitleIds());
        if ($unplaced > 0) {
            $this->logger->verbose(self::unplacedLine($unplaced), LogCategory::forClass(self::class));
        }
    }

    /**
     * Merges the titles the pass wrote, or hands them to the caller's final merge, writes the
     * run's closing lines, and settles the owed reads: the read retires the owed read of every
     * title it answered for and holds the rest back, so a title it could not answer for is read
     * again on a later scan.
     *
     * @param list<int> $readTitleIds every title the pass read
     */
    private function closePass(ServarrSyncPass $pass, WorkProgressListener $progress, ?DeferredMerge $deferredMerge, ?string $onlyType, array $readTitleIds): void
    {
        $stats = $pass->stats;
        // Materialize the canonical columns from the satellites through the precedence merge,
        // or hand the titles to the caller's final merge. The merge is deterministic, local
        // and idempotent, so re-running reproduces the values.
        if ($pass->syncedTitleIds !== []) {
            MergeProgress::mergeTitlesOrDefer($this->metadataMergeService, array_keys($pass->syncedTitleIds), $progress, $deferredMerge, $stats->changedRows())
                ->log($this->resultHandler, __METHOD__);
        }

        $this->logger->verbose(sprintf(
            'Done. Total=%s Updated=%d Unchanged=%d Skipped=%d Failed=%s NotListed=%s Files=%d/%d matched',
            CountFormatter::format($pass->total),
            $stats->getUpdated(),
            $stats->getUnchanged(),
            $stats->getSkipped(),
            CountFormatter::format($stats->getFailed()),
            CountFormatter::format($stats->unlisted()->total()),
            $stats->getFilesMatched(),
            $stats->getFilesFetched(),
        ), LogCategory::forClass(self::class));

        $failures = $stats->failureLine($onlyType !== null ? ConnectionTypeCatalog::label($onlyType) : 'The media managers');
        if ($failures !== '') {
            $this->logger->info($failures, LogCategory::forClass(self::class));
        }
        foreach ($stats->notListedLines() as $line) {
            $this->logger->info($line, LogCategory::forClass(self::class));
        }
        $this->warnIfNoFileMatched($stats);
        $this->warnOfUnansweredLookups($pass->unansweredLookups);

        $unansweredTitleIds = $pass->unansweredTitleIds;
        $this->owedReads->settle(array_values(array_filter(
            $readTitleIds,
            static fn(int $titleId): bool => !isset($unansweredTitleIds[$titleId]),
        )));
    }

    /**
     * A connection's path check, built for each pass, whose mapper gives a local candidate the
     * configured spelling of the library path holding it. See {@see ServarrSyncPass::titlePath()}.
     */
    private function titlePathFor(ServarrContext $context): ServarrTitlePath
    {
        return (new ServarrTitlePath($context->getPathMappings(), $this->servarrContextProcessor->coveredLibraryPaths()))->withRefusalLog($this->resultHandler, __METHOD__);
    }

    /**
     * Releases each title whose manager answered that it lists no title in the title's folder, all
     * in one transaction, and returns the titles that lost rows.
     *
     * A connection whose answer lists none of the two or more titles it holds keeps all of them,
     * because an empty catalog or a wrong path mapping answers that way for every title at once,
     * and the releases would empty the connection until a later sync wrote every row again. It
     * warns of it once, so a connection {@see warnIfNoTitleMatched()} already judged in the pass is
     * not named again: it was warned of, or its catalog showed that it does not have the titles. A connection that holds one title releases it, because its complete
     * answer no longer lists it, as an app whose one series a person deleted answers. A row with
     * no ID of the manager's own, which an earlier version wrote for a title the manager only
     * looked up, holds no title, so it goes whatever the connection keeps. A failed
     * delete rolls back every release of the pass, so no title is left half released.
     *
     * @param array<int, int> $releasing the connection of each title to release, by title
     * @param array<int, ServarrContext> $contexts each connection's context, by connection
     * @param array<int, true> $warned the connections whose titles the pass already judged, by connection
     * @return list<int>
     */
    private function releaseTitles(array $releasing, array $contexts, MediaManagerSyncStats $stats, array $warned = []): array
    {
        /** @var array<int, array<int, true>> $byConnection */
        $byConnection = [];
        foreach ($releasing as $titleId => $connectionId) {
            $byConnection[$connectionId][$titleId] = true;
        }

        /** @var list<array{int, int}> $pairs */
        $pairs = [];
        foreach ($byConnection as $connectionId => $titleIds) {
            $held = $this->servarrTitleRepository->heldTitleIds($connectionId)->log($this->resultHandler, __METHOD__);
            if ($held->isFailure()) {
                continue;
            }
            $heldIds = array_fill_keys($held->getValue(), true);
            if (count($heldIds) > 1 && array_diff_key($heldIds, $titleIds) === []) {
                if (!isset($warned[$connectionId])) {
                    $this->warnEveryTitleKept($contexts[$connectionId] ?? null, $connectionId, count($heldIds), $stats);
                }
                $titleIds = array_diff_key($titleIds, $heldIds);
            }
            foreach (array_keys($titleIds) as $titleId) {
                $pairs[] = [$titleId, $connectionId];
            }
        }
        if ($pairs === []) {
            return [];
        }

        /** @var list<int> $released */
        $released = [];
        $written = $this->mediaWriteTransaction->run(function () use ($pairs, &$released): Result {
            // A retried transaction starts its list again, because the rollback undid its deletes.
            $released = [];
            foreach ($pairs as [$titleId, $connectionId]) {
                $result = $this->servarrTitleRepository->release($titleId, $connectionId);
                if ($result->isFailure()) {
                    return $result;
                }
                if ($result->getValue() === true) {
                    $released[] = $titleId;
                }
            }

            return Result::successWithInt(count($released), 'Released the titles their managers no longer hold.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        });
        if (!$written instanceof Result) {
            return [];
        }
        $written->log($this->resultHandler, __METHOD__);

        return $written->isSuccess() ? $released : [];
    }

    /**
     * Gives each title a connection has under another path the connection's own ID of the item it
     * has it as, where Tabularr held the title by another one, as after the manager's database was
     * built anew and gave its items new IDs. The title stays managed by the connection, and a change
     * Tabularr later sends the manager by that ID, such as an edit of the title or its tags, then
     * reaches the item the manager has the title as and no other.
     *
     * @param array<int, array{int, int}> $kept the connection and its own ID of the item, by title
     */
    private function keepTitlesUnderAnotherPath(array $kept, MediaManagerSyncStats $stats): void
    {
        $kept = array_filter($kept, static fn(array $held): bool => $held[0] > 0 && $held[1] > 0);
        if ($kept === []) {
            return;
        }
        /** @var list<int> $changed */
        $changed = [];
        $written = $this->mediaWriteTransaction->run(function () use ($kept, &$changed): Result {
            // A retried transaction starts its list again, because the rollback undid its writes.
            $changed = [];
            foreach ($kept as $titleId => [$connectionId, $remoteId]) {
                $result = $this->servarrTitleRepository->adoptRemoteId($titleId, $connectionId, (string) $remoteId);
                if ($result->isFailure()) {
                    return $result;
                }
                if ($result->getValue() === true) {
                    $changed[] = $titleId;
                }
            }

            return Result::successWithInt(count($changed), 'The titles kept under another path name the items their managers hold them as.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        });
        if (!$written instanceof Result) {
            return;
        }
        $written->log($this->resultHandler, __METHOD__);
        if ($written->isSuccess()) {
            foreach ($changed as $titleId) {
                $stats->changedRows()->title($titleId);
            }
        }
    }

    /**
     * Warns that a connection listed none of the titles it holds, so the sync kept all of them,
     * and names the connection and how many titles it kept.
     */
    private function warnEveryTitleKept(?ServarrContext $context, int $connectionId, int $held, MediaManagerSyncStats $stats): void
    {
        $name = $context !== null ? ServarrSyncNames::connectionName($context) : 'Connection ' . $connectionId;
        $stats->unlisted()->noteNone($context !== null ? ServarrSyncNames::connectionLabel($context) : $name);
        $singular = match (true) {
            $context === null => 'title',
            $context->isLidarr() => 'album',
            default => $context->getEntityLabel(),
        };
        $plural = $singular === 'series' ? $singular : $singular . 's';

        $this->logger->warning(
            sprintf('%1$s listed none of the %2$s Tabularr holds for it, so Tabularr kept all of them as managed by %1$s.', LogText::name($name), CountFormatter::withNoun($held, $singular, $plural))
                . ' Check ' . SettingsPath::Connections->then('Path Mappings') . '.',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Says out loud that every file record the services handed back landed nowhere, because the
     * scan then reports success while the quality, custom-format and release-group columns stay
     * blank, which is indistinguishable from a library nobody has enriched.
     *
     * A broken path mapping rarely comes here. A title matches only where the manager's path of
     * it translates to the title's folder, by its stored ID as by every other lookup, so a mapping
     * that is wrong for a folder leaves its titles unmatched, and {@see warnIfNoTitleMatched()}
     * names the folder and the path the manager has them under. What is left is a mapping that
     * translates a title's folder and not its files, and a file the manager lists that no library
     * scan has added yet, as when Get Recent Changes reads a title moments after its import. The
     * disk tells the two apart: {@see ServarrFilesOnDisk} finds the second at its mapped path. It
     * needs no word but a debug line, because the scan that adds the file reads its title again.
     *
     * It is silent when nothing was fetched, because a Radarr with no files for the titles in
     * scope is an ordinary, correct outcome and warning about it would train the user to
     * ignore the warning that matters. A record whose mapped path names a file this app saw
     * leave is stale and counts neither way, because the mapping found the right place and
     * the media manager's next rescan of the title updates it.
     */
    private function warnIfNoFileMatched(MediaManagerSyncStats $stats): void
    {
        $stale = $stats->getFilesStale();
        if ($stale > 0) {
            $this->logger->verbose(sprintf(
                '%s from Sonarr/Radarr/Lidarr %s a file that moved, was renamed or was removed here since the media manager last rescanned it.',
                CountFormatter::withNoun($stale, 'file record', 'file records'),
                $stale === 1 ? 'names' : 'name',
            ), LogCategory::forClass(self::class));
        }

        $fetched = $stats->getFilesFetched() - $stale;
        if ($fetched < 1 || $stats->getFilesMatched() > 0) {
            return;
        }

        $records = CountFormatter::withNoun($fetched, 'file record', 'file records');
        $onDisk = $this->filesOnDisk->anyIsThere($stats->getUnmatchedFiles());
        if ($onDisk === true) {
            $this->logger->debug(sprintf(
                'None of %s from Sonarr/Radarr/Lidarr matches a file in the library yet, and the files are on the disk where Tabularr looks for them. The library scan that adds them stores their quality, custom formats, and release groups.',
                $records,
            ), LogCategory::forClass(self::class));

            return;
        }
        if (is_string($onDisk)) {
            $this->logger->warning(sprintf(
                'None of %s from Sonarr/Radarr/Lidarr matches a file in the library, and the disk did not answer when Tabularr looked for %s. '
                . 'No quality, custom-format, or release-group data is stored.',
                $records,
                LogText::path($onDisk),
            ), LogCategory::forClass(self::class));

            return;
        }

        $this->logger->warning(sprintf(
            'None of %s from Sonarr/Radarr/Lidarr matches a file in the library, and none of the files is on the disk where Tabularr looks for it. '
            . 'No quality, custom-format, or release-group data is stored. '
            . 'The usual cause is a missing or wrong path mapping. The connection reports paths '
            . 'from its own machine, which need translation to the paths Tabularr indexes. Check '
            . SettingsPath::Connections->then('Path Mappings') . '. The debug log lists each path checked.',
            $records,
        ), LogCategory::forClass(self::class));
    }

    /**
     * Warns about each connection that answered every lookup and matched none of at least
     * {@see SettingsRegistry::SERVARR_NO_MATCH_WARNING_TITLES} titles, and, where it matched others,
     * about each library folder of at least that many titles of which it has none. A title is found
     * by its path, so a wrong path mapping leaves every title of a folder unmatched with no failure
     * to report. A failed lookup's own line explains its pass, so that pass stays quiet, and so does
     * a folder with a title the connection did not answer for or this pass did not ask about,
     * because the connection may have that one.
     *
     * {@see ServarrTitleVerdicts::judgeTitlesWithoutAMatch()} tells three cases apart. Where the connection has such
     * titles under another path, the warning names that path, and the titles stay managed by it.
     * Where it does not have them, because nobody added them there or a person deleted them, no
     * warning is written, and the titles are counted as any title it does not have. Where no title
     * holds an ID of the manager's metadata provider, nothing can be told, and the warning says the
     * usual cause is a path mapping.
     *
     * The run's closing line says the same, from what this notes in `$stats`. A connection this
     * pass finds no title of keeps the folders it lacks there too, because another pass of the run
     * may find it a title in another folder.
     *
     * @param array<int, TitleVerdicts> $titleVerdicts
     * @return array{array<int, true>, array<int, array{int, int}>} The connections whose titles need
     *         no further word when they are all kept, by connection, and for each title a connection
     *         has under another path, that connection and its own ID of the item, by title.
     */
    private function warnIfNoTitleMatched(ServarrSyncPass $pass, array $titleVerdicts, MediaManagerSyncStats $stats): array
    {
        $libraryFolders = $pass->libraryFolders;
        $quiet = [];
        $heldElsewhere = [];
        foreach ($titleVerdicts as $connectionId => $verdicts) {
            $context = $verdicts['context'];
            $label = ServarrSyncNames::connectionLabel($context);
            $judged = $verdicts['judged'] ?? $this->verdicts->judgeTitlesWithoutAMatch($pass, $verdicts, null);
            if ($verdicts['matched'] > 0 || $verdicts['failed'] > 0) {
                $stats->unlisted()->noteSome($label, ...array_map(strval(...), array_keys($verdicts['others'])));
            }
            // A connection with fewer titles than a warning of its own needs, which lists none of
            // those it holds, is warned of by releaseTitles() as before where nothing can be told.
            $warnsOfItself = count($verdicts['unmatched']) >= SettingsRegistry::SERVARR_NO_MATCH_WARNING_TITLES;
            if ($judged['none'] && ($judged['found'] !== null || $warnsOfItself)) {
                $quiet[$connectionId] = true;
                $found = $judged['found'];
                $asked = sprintf(
                    'the %s titles this scan asked it about, under %s',
                    CountFormatter::format(count($verdicts['unmatched'])),
                    implode(', ', self::libraryPathsOf(array_values($verdicts['unmatched']), $libraryFolders)),
                );
                if ($found === null) {
                    $stats->unlisted()->noteNone($label);
                    $this->warnOfAPathMapping($context, $asked);
                } elseif ($found !== []) {
                    $stats->unlisted()->noteNone($label)->noteElsewhere($label, '', count($found), self::foldersAbove($found));
                    $this->warnOfTitlesElsewhere($context, self::libraryPathsOf(array_values($verdicts['unmatched']), $libraryFolders), count($verdicts['unmatched']), $found);
                    $heldElsewhere += self::heldBy($connectionId, $found);
                }
            }
            foreach ($judged['folders'] as $folder => ['titles' => $titles, 'found' => $found]) {
                if ($found === []) {
                    continue;
                }
                $stats->unlisted()->noteFolder($label, $folder);
                $named = sprintf('the %s titles in %s', CountFormatter::format(count($titles)), LogText::path($folder));
                if ($found === null) {
                    if (!$judged['none']) {
                        $this->warnOfAPathMapping($context, $named);
                    }
                    continue;
                }
                $stats->unlisted()->noteElsewhere($label, $folder, count($found), self::foldersAbove($found));
                $heldElsewhere += self::heldBy($connectionId, $found);
                if (!$judged['none']) {
                    $this->warnOfTitlesElsewhere($context, [$folder], count($titles), $found);
                }
            }
        }

        return [$quiet, $heldElsewhere];
    }

    /** @param string $titles the titles the connection has none of, such as "the 12 titles in /media/Movies" */
    private function warnOfAPathMapping(ServarrContext $context, string $titles): void
    {
        $this->logger->warning(sprintf(
            '%s matched none of %s. It answered every request, '
            . 'so the usual cause is a missing or wrong path mapping. The connection reports paths from its '
            . 'own machine, which need translation to the paths Tabularr indexes. Check '
            . SettingsPath::Connections->then('Path Mappings') . '.',
            ServarrSyncNames::connectionName($context),
            $titles,
        ), LogCategory::forClass(self::class));
    }

    /**
     * Warns that a connection has `$found` of the titles in these library folders under other
     * folders of its own, so Tabularr keeps those as managed by it, and says what a path mapping is
     * for, because a person who never set one up reads this.
     *
     * @param list<string> $folders the library folders Tabularr has the titles in
     * @param int $of how many titles of those folders the connection has none of at their folders
     * @param array<int, array{path: string, id: int}> $found the connection's item of each title it has elsewhere, by title
     */
    private function warnOfTitlesElsewhere(ServarrContext $context, array $folders, int $of, array $found): void
    {
        $held = min(count($found), $of);
        $at = self::foldersAbove($found);
        $named = sprintf('the %s in %s', CountFormatter::withNoun($of, 'title', 'titles'), ListWords::bounded(array_map(LogText::path(...), $folders)));
        $this->logger->warning(sprintf(
            '%1$s has %2$s under %3$s, %4$s, so Tabularr keeps %5$s as managed by %1$s.%6$s Most often %1$s and Tabularr see the '
            . 'same folders under different paths, and a path mapping tells Tabularr which of its folders each path of %1$s is. '
            . 'Add or correct one in ' . SettingsPath::Connections->then('Path Mappings') . '.',
            LogText::name(ServarrSyncNames::connectionName($context)),
            $held === $of ? $named : CountFormatter::format($held) . ' of ' . $named,
            count($at) === 1 ? 'another folder' : 'other folders',
            ListWords::bounded(array_map(LogText::path(...), $at)),
            match (true) {
                $held === $of => $of === 1 ? 'it' : 'them',
                $held === 1 => 'that one',
                default => 'those ' . CountFormatter::format($held),
            },
            $held === $of ? '' : ' It does not have the other ' . CountFormatter::format($of - $held) . '.',
        ), LogCategory::forClass(self::class));
    }

    /**
     * The connection and its own ID of the item of each title it has under another path, by title.
     *
     * @param array<int, array{path: string, id: int}> $found
     * @return array<int, array{int, int}>
     */
    private static function heldBy(int $connectionId, array $found): array
    {
        return array_map(static fn(array $item): array => [$connectionId, $item['id']], $found);
    }

    /**
     * The folders a manager keeps these items in, which are the folders above each item's own,
     * spelled as the manager shows them, so a Windows manager's folder keeps its backslashes.
     *
     * @param array<int, array{path: string, id: int}> $items
     * @return list<string>
     */
    private static function foldersAbove(array $items): array
    {
        $servicePaths = array_column($items, 'path');
        $folders = array_values(array_unique(array_map(static function (string $path): string {
            $folder = PathNormalizer::normalize(dirname(PathNormalizer::normalize($path)));

            return PathNormalizer::forDisplay(match (true) {
                $folder === '' => '/',
                preg_match('#^[A-Za-z]:$#', $folder) === 1 => $folder . '/',
                default => $folder,
            });
        }, $servicePaths)));
        sort($folders);

        return $folders;
    }

    /**
     * Every library folder a media manager covers, the longest first, so the first one that holds a
     * title is the one whose connection {@see ServarrContextProcessor::create()} gives it.
     *
     * @return list<string>
     */
    private function libraryFolders(): array
    {
        $folders = array_map(PathNormalizer::normalize(...), $this->servarrContextProcessor->coveredLibraryPaths());
        usort($folders, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));

        return $folders;
    }

    /**
     * The library folders holding these titles, or a title's parent folder where none of them does.
     *
     * @param list<string> $titlePaths
     * @param list<string> $libraryFolders
     * @return list<string>
     */
    private static function libraryPathsOf(array $titlePaths, array $libraryFolders): array
    {
        $roots = [];
        foreach ($titlePaths as $titlePath) {
            $folder = ServarrSyncNames::libraryFolderOf($titlePath, $libraryFolders);
            $roots[$folder !== '' ? $folder : PathNormalizer::normalize(dirname($titlePath))] = true;
        }
        $roots = array_map(strval(...), array_keys($roots));
        sort($roots);

        return $roots;
    }

    /**
     * One warning for each connection whose lookups by id went unanswered in this pass. Each
     * answer is a notice of its own, and each title keeps its owed read, so a later scan reads
     * it again.
     *
     * @param array<string, int> $unansweredLookups
     */
    private function warnOfUnansweredLookups(array $unansweredLookups): void
    {
        foreach ($unansweredLookups as $name => $count) {
            $this->logger->warning(sprintf(
                $count === 1
                    ? '%s did not answer %s lookup by ID. Its title is read again on a later scan.'
                    : '%s did not answer %s lookups by ID. Their titles are read again on a later scan.',
                LogText::name($name),
                CountFormatter::format($count),
            ), LogCategory::forClass(self::class));
        }
    }

    /** The line of the titles left for wave 2, because their media info is still being read. */
    private static function deferredLine(int $titles): string
    {
        return sprintf('Deferred %s to wave 2 — %s media info is still being read this scan.', CountFormatter::withNoun($titles, 'title', 'titles'), CountFormatter::noun($titles, 'its', 'their'));
    }

    /** The line of the album titles no Lidarr artist or probe placed, which a later pass looks for. */
    private static function unplacedLine(int $titles): string
    {
        return sprintf(
            'Left %s with no Lidarr artist and no probe answer unrecorded, so a later pass looks for %s again.',
            CountFormatter::withNoun($titles, 'album title', 'album titles'),
            CountFormatter::noun($titles, 'it', 'them'),
        );
    }
}
