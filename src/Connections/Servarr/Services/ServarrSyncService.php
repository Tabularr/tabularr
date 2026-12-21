<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Services;

use App\Config\Model\MediaKind;
use App\Config\Model\PathMapper;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionRunWatch;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Servarr\Clients\LidarrAlbumClient;
use App\Connections\Servarr\Clients\LidarrTrackClient;
use App\Connections\Servarr\Clients\LidarrTrackFileClient;
use App\Connections\Servarr\Clients\ServarrBulkClient;
use App\Connections\Servarr\Clients\ServarrCustomFormatClient;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrFilesClient;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Clients\ServarrLookupClient;
use App\Connections\Servarr\Clients\ServarrQualityProfileClient;
use App\Connections\Servarr\Clients\ServarrTagClient;
use App\Connections\Servarr\Clients\SonarrEpisodeClient;
use App\Connections\Servarr\Models\ServarrApiFile;
use App\Connections\Servarr\Models\ServarrCatalog;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrHistoryImports;
use App\Connections\Servarr\Models\ServarrTitleNames;
use App\Connections\Servarr\Models\SonarrSeriesFields;
use App\Connections\Servarr\Resolution\LidarrArtistResolver;
use App\Connections\Servarr\Resolution\ServarrRunTitleReads;
use App\Connections\Servarr\Resolution\ServarrTitlePath;
use App\Connections\Servarr\Resolution\ServarrTitlesElsewhere;
use App\Connections\Servarr\ServarrModule;
use App\Connections\Servarr\Updates\ServarrOwedPathSender;
use App\Core\Logging\ConsoleLabel;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Progress\NullWorkProgress;
use App\Core\Progress\WorkProgressListener;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\SettingsPath;
use App\Core\Utils\StoredJsonProblem;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\AbsoluteEpisodeLinks;
use App\Library\Merge\DeferredMerge;
use App\Library\Merge\MergeProgress;
use App\Library\Merge\MetadataMergeService;
use App\Library\Models\ArtworkFlags;
use App\Library\Scanner\ScanFence;
use App\Library\Scanner\ScanPaths;
use App\MediaManager\MediaManagerOwedReads;
use App\MediaManager\MediaManagerPassTiming;
use App\MediaManager\MediaManagerReadPace;
use App\MediaManager\MediaManagerScanCoverage;
use App\MediaManager\MediaManagerScanSync;
use App\MediaManager\MediaManagerSyncStats;
use App\MediaManager\Models\TitleFileSpellings;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaManager\Repositories\MediaManagerTitleAbsenceRepository;
use App\MediaManager\Repositories\MediaManagerTitleRepository;
use App\MediaManager\SonarrFilePlacer;
use App\MetadataProvider\Models\TvdbId;

/**
 * Orchestrates the two modes of syncing Servarr source satellites (and their group members)
 * from Sonarr/Radarr, then materializes canonical metadata through MetadataMergeService.
 *
 * Quick mode, in syncQuick(), fetches only rows where remote_updated_at IS NULL. It is the
 * fast top-up that runs after a library scan, so newly discovered titles get their metadata
 * without touching already-synced rows.
 *
 * Force mode, in syncForce(), walks every row in media_titles, or every row under a given
 * directory prefix, compares the current winning Servarr satellite values against the live
 * Sonarr or Radarr response, and refreshes the source row. remote_updated_at is refreshed
 * on every source row, so the last check is visible.
 *
 * Both modes accept an optional $directoryPrefix that narrows the work to a subtree of the
 * library, such as after scanning a single show folder.
 *
 * A partial pass looks each title up by the remote id its connection stored, then by the id
 * in its folder name, and then by path in the full catalog. Each title decides alone, so a
 * title without either id costs one catalog download per pass, shared by every such title.
 *
 * @phpstan-import-type MediaTitleRow from MediaManagerSatelliteRepository
 * @phpstan-import-type MediaManagerTitleData from MediaManagerTitleRepository
 *
 * @phpstan-type ServarrApiItem = array{
 *     id?: int,
 *     tags?: array<int, int>,
 *     genres?: array<int, string>,
 *     title?: string,
 *     releaseDate?: string,
 *     inCinemas?: string,
 *     collection?: array{title?: string, tmdbId?: int}|list<string>,
 *     firstAired?: string,
 *     year?: int,
 *     originalLanguage?: array{name?: string},
 *     status?: string,
 *     runtime?: int,
 *     tvdbId?: int,
 *     tmdbId?: int,
 *     imdbId?: string,
 *     tvMazeId?: int,
 *     titleSlug?: string,
 *     certification?: string,
 *     studio?: string,
 *     network?: string,
 *     overview?: string,
 *     monitored?: bool,
 *     added?: string,
 *     qualityProfileId?: int,
 *     seasons?: array<int, array{seasonNumber?: int, monitored?: bool}>,
 *     ratings?: array<string, mixed>,
 *     images?: list<array{coverType?: mixed}>
 * }
 *
 * @phpstan-type ServarrEpisodeItem = array{
 *     id?: int,
 *     seasonNumber?: int,
 *     episodeNumber?: int,
 *     absoluteEpisodeNumber?: int,
 *     title?: string,
 *     runtime?: int,
 *     airDate?: string,
 *     monitored?: bool,
 *     overview?: string,
 *     episodeFileId?: int
 * }
 *
 * @phpstan-type TitleVerdicts = array{
 *     context: ServarrContext,
 *     matched: int,
 *     failed: int,
 *     unmatched: array<int, string>,
 *     others: array<string, true>,
 *     judged?: TitlesJudged
 * }
 * @phpstan-type TitlesJudged = array{
 *     none: bool,
 *     found: array<int, array{path: string, id: int}>|null,
 *     folders: array<string, array{titles: array<int, string>, found: array<int, array{path: string, id: int}>|null}>
 * }
 * @phpstan-type MappedTitleData = array{
 *     connection_id: int|null,
 *     remote_id: int|null,
 *     tags: array<int, int>,
 *     title: string|null,
 *     release_date: string|null,
 *     release_year: int|null,
 *     original_language: string,
 *     status: string|null,
 *     duration: float|null,
 *     tvdb_id: int|null,
 *     tmdb_id: int|null,
 *     imdb_id: string|null,
 *     tvmaze_id: int|null,
 *     slug: string|null,
 *     certification: string|null,
 *     genres: array<int, string>
 * }
 */
class ServarrSyncService implements MediaManagerScanSync
{
    private readonly HostPlatform $hostPlatform;

    public function __construct(
        private readonly LoggerInterface         $logger,
        private readonly ServarrContextProcessor $servarrContextProcessor,
        private readonly ServarrBulkClient       $servarrBulkClient,
        private readonly ServarrItemClient       $servarrItemClient,
        private readonly ServarrLookupClient     $servarrLookupClient,
        private readonly ServarrTagClient        $servarrTagClient,
        private readonly SonarrEpisodeClient     $sonarrEpisodeClient,
        private readonly LidarrAlbumClient       $lidarrAlbumClient,
        private readonly LidarrTrackClient       $lidarrTrackClient,
        private readonly LidarrTrackFileClient   $lidarrTrackFileClient,
        private readonly ServarrFilesClient      $servarrFilesClient,
        private readonly MediaManagerSatelliteRepository  $mediaManagerSatelliteRepository,
        private readonly MediaManagerTitleRepository  $servarrTitleRepository,
        private readonly MediaManagerTitleAbsenceRepository $mediaManagerTitleAbsenceRepository,
        private readonly ServarrQualityProfileClient $servarrQualityProfileClient,
        private readonly MetadataMergeService    $metadataMergeService,
        private readonly MediaWriteTransaction   $mediaWriteTransaction,
        private readonly ResultHandler           $resultHandler,
        private readonly ServarrFetchFailureTracker $fetchFailures,
        private readonly LidarrArtistResolver    $lidarrArtistResolver,
        private readonly ScanExclusionPolicyFactory $exclusionPolicyFactory,
        private readonly ServarrCustomFormatClient $customFormatClient,
        private readonly ServarrRootFolderRecorder $rootFolderRecorder,
        private readonly ServarrOwedPathSender   $owedPaths,
        private readonly MediaManagerOwedReads   $owedReads,
        private readonly AbsoluteEpisodeLinks    $absoluteLinks,
        private readonly SonarrFilePlacer        $filePlacer,
        private readonly ServarrHistoryLookup    $historyLookup,
        private readonly ServarrTitlesElsewhere  $titlesElsewhere,
        ?HostPlatform $hostPlatform = null,
        /**
         * The open run's watch, which a scan holds. Optional for the tests, and the container
         * names it, because PHP-DI skips an optional parameter.
         */
        private readonly ?ConnectionRunWatch $runWatch = null,
        /**
         * The series or the movie that a run renaming the title's files read after its library scan, which the
         * read of the title takes rather than asking again. Optional for the tests, and the container names it.
         */
        private readonly ?ServarrRunTitleReads $runReads = null,
    ) {
        $this->hostPlatform = $hostPlatform ?? HostPlatform::current();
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
     * Per-connection path mappers for the pass currently running.
     *
     * Rebuilt at the top of every {@see processTitles()}. The reset there says why it must
     * not survive one.
     *
     * @var array<int, ServarrTitlePath>
     */
    private array $pathMappers = [];

    /** The mapper of the current pass's connection path rules. */
    private function pathMapperFor(ServarrContext $context): PathMapper
    {
        return $this->titlePathFor($context)->mapper;
    }

    /**
     * The shared title path check, held only for this pass. Its mapper gives a local
     * candidate the configured spelling of the library path holding it, which is the
     * spelling the file and track lookups compare byte for byte.
     */
    private function titlePathFor(ServarrContext $context): ServarrTitlePath
    {
        $connectionId = $context->getDbId() ?? 0;
        if ($connectionId < 1) {
            return (new ServarrTitlePath($context->getPathMappings(), $this->servarrContextProcessor->coveredLibraryPaths()))->withRefusalLog($this->resultHandler, __METHOD__);
        }

        return $this->pathMappers[$connectionId] ??= (new ServarrTitlePath(
            $context->getPathMappings(),
            $this->servarrContextProcessor->coveredLibraryPaths(),
        ))->withRefusalLog($this->resultHandler, __METHOD__);
    }

    /**
     * Withdraws a title's freshness stamp when any Servarr fetch failed while syncing its
     * components, so the next quick sync retries it instead of treating the gap as final.
     *
     * `$failuresBefore` is the tracker reading taken before the title's component fetches,
     * which is the snapshot-and-compare the Plex section walk does with its failed-page
     * counter. {@see ServarrFetchFailureTracker} says why an empty response and a failed one
     * are otherwise indistinguishable here.
     */
    private function withdrawStampIfFetchFailed(int $mediaTitleId, int $connectionId, int $failuresBefore, string $titlePath): void
    {
        if ($this->fetchFailures->count() === $failuresBefore) {
            return;
        }
        if (!$this->withdrawStamps([$mediaTitleId], $connectionId)) {
            return;
        }

        $this->logger->warning(sprintf(
            'Incomplete sync for media_title_id=%d ("%s"). A Servarr fetch failed, so its satellite data may be missing rows. The freshness stamp is withdrawn. The next quick sync retries it.',
            $mediaTitleId,
            LogText::path($titlePath),
        ), LogCategory::forClass(self::class));
    }

    /**
     * Withdraws candidate titles' stamps after a shared artist fetch fails, keeping both consumers retryable.
     * @param list<int> $mediaTitleIds
     */
    private function withdrawStampsIfFetchFailed(array $mediaTitleIds, int $connectionId, int $failuresBefore, string $scopeLabel): void
    {
        if ($mediaTitleIds === [] || $this->fetchFailures->count() === $failuresBefore) {
            return;
        }
        if (!$this->withdrawStamps($mediaTitleIds, $connectionId)) {
            return;
        }

        $this->logger->warning(sprintf(
            'Incomplete sync for %s under %s. A Servarr fetch failed, so their satellite data may be missing rows. Freshness stamps are withdrawn. The next quick sync retries them.',
            CountFormatter::withNoun(count($mediaTitleIds), 'title', 'titles'),
            LogText::name($scopeLabel),
        ), LogCategory::forClass(self::class));
    }

    /**
     * Clears the freshness stamp for each title in one transaction.
     * {@see MediaManagerTitleRepository::markTitleSyncIncomplete()} is a plain statement, so it is
     * safe inside this boundary, and SQLite has no nested BEGIN.
     * Returns true only when the withdrawal transaction commits.
     *
     * @param list<int> $mediaTitleIds
     */
    private function withdrawStamps(array $mediaTitleIds, int $connectionId): bool
    {
        $written = $this->mediaWriteTransaction->run(function () use ($mediaTitleIds, $connectionId): bool {
            foreach ($mediaTitleIds as $mediaTitleId) {
                $result = $this->servarrTitleRepository->markTitleSyncIncomplete($mediaTitleId, $connectionId)
                    ->log($this->resultHandler, __METHOD__);
                if ($result->isFailure()) {
                    return false;
                }
            }
            return true;
        });
        if ($written !== true) {
            $this->logger->error(
                'Freshness stamp withdrawal failed for connection ' . $connectionId . '. The stamps remain unchanged.',
                LogCategory::forClass(self::class),
            );
            return false;
        }
        return true;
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
    ): MediaManagerSyncStats {
        // An empty list covers the whole library, which only a fence of every library may ask for.
        if ($directoryPrefixes->isEmpty() && !$directoryPrefixes->fence->coversEveryLibrary()) {
            return new MediaManagerSyncStats();
        }

        // The catalog is listed for the titles of the libraries the fence holds whole, and the
        // pass looks titles up in it first only when every folder it reads lies in such a library.
        $wholeLibraries = $directoryPrefixes->fence->wholeLibraries();
        $wholeOnly = $directoryPrefixes->isEmpty() || $wholeLibraries->holdsAll($directoryPrefixes->paths);

        return $this->syncForceForDirectories($type, $directoryPrefixes->paths, $preferBulkPathLookup && $wholeOnly, $progress, $skipTitleIds, $deferredMerge, $wholeLibraries);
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
        );
    }

    // Private.

    /**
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
    ): MediaManagerSyncStats {
        $catalogFence ??= ScanFence::everyLibrary();
        $stats = new MediaManagerSyncStats();
        $handedTitleIds = array_fill_keys(array_column($titles, 'id'), true);
        /** @var array<int, true> $skipSet */
        $skipSet = array_fill_keys($skipTitleIds, true);
        /** @var array<int, ServarrContext> $contextsByTitleId */
        $contextsByTitleId = [];
        // The titles whose read the media manager did not answer, which keep their owed read
        // due without counting it, so an outage cannot spend a title's reads.
        /** @var array<int, true> $unansweredTitleIds */
        $unansweredTitleIds = [];
        // Lookups by id the media manager did not answer, by connection name, for one warning.
        /** @var array<string, int> $unansweredLookups */
        $unansweredLookups = [];
        // The connections this pass asks no more lookups by id, because one went unanswered.
        /** @var array<string, true> $lookupsOff */
        $lookupsOff = [];
        $connectedTitles = [];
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
            // says, cannot reach any verdict this pass records.
            if ($titleId > 0 && isset($skipSet[$titleId])) {
                $stats->incrementSkipped();
                $deferred++;
                continue;
            }

            if (!$contextResolved) {
                $context = $titlePath !== '' ? $this->servarrContextProcessor->create($titlePath) : null;
            }
            if ($context === null || $titleId < 1) {
                $discounted++;
                continue;
            }
            // A manager that did not answer earlier in the run, or that the connection monitor
            // holds unavailable, is asked nothing, and the run's closing line names it once. Its
            // titles keep what they hold, and the next scan that may ask it reads them.
            if ($this->runWatch !== null && !$this->runWatch->mayAsk($context->getConnectionKey())) {
                $stats->noteNotAsked();
                continue;
            }

            $connectedTitles[] = $titleRow;
            $contextsByTitleId[$titleId] = $context;
        }
        $titles = $connectedTitles;
        unset($connectedTitles);
        $total = count($titles);
        if ($discounted > 0 && $total === 0 && $deferred === 0) {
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
            $this->logger->verbose(sprintf(
                'Deferred %s to wave 2 — their media info is still being read this scan.',
                CountFormatter::withNoun($deferred, 'title', 'titles'),
            ), LogCategory::forClass(self::class));
        }
        $this->logger->verbose('Titles to process: ' . $total, LogCategory::forClass(self::class));
        // One path-mapper read per connection per pass, and never across passes, because the
        // user can edit the mappings between runs and this service outlives a request under
        // worker mode. Dropped here rather than at the end, so an early return cannot leave a
        // stale one behind.
        $this->pathMappers = [];
        $this->servarrLookupClient->clearCache();
        $this->sendOwedPaths($contextsByTitleId);
        $progress ??= new NullWorkProgress();
        // Titles handled by the generic loop below plus the Lidarr artist walk that follows
        // it, on one counter across both, so the caller sees a single monotonic run to
        // $total rather than two restarts.
        $processed = 0;
        $progress->advance(0, $total);
        $completeTitle = static function (string $detail) use (&$processed, $total, $progress): void {
            $processed++;
            $progress->advance($processed, $total, $detail);
        };

        /** @var array<string, true> $tagCatalogSynced */
        $tagCatalogSynced = [];
        /** @var array<int, true> $writtenConnectionIds connections this pass wrote a title's satellite row for */
        $writtenConnectionIds = [];

        /** @var array<string, ServarrCatalog> $bulkMaps typeKey to that connection's catalog */
        $bulkMaps = [];
        /** @var array<string, bool> $bulkMapFailed */
        $bulkMapFailed = [];
        /** @var array<string, ServarrHistoryImports> $historyImports typeKey to what that connection's recent history names */
        $historyImports = [];
        /** @var array<string, array{string, int}> $foundInHistory typeKey to the connection's name and the titles its history found */
        $foundInHistory = [];

        /** @var array<int, true> $syncedTitleIds media_title_ids whose servarr satellite this run wrote */
        $syncedTitleIds = [];

        // The probed-with-no-match ledger for this pass, `mediamanager_title_absences`. It is
        // recorded in one write at the end rather than per title, because it is title-scale
        // and a pass that dies partway must not leave half a verdict behind.
        /** @var list<int> $unmatchedTitleIds titles the service answered about, with no item */
        $unmatchedTitleIds = [];
        /** @var array<int, int> $releasedConnectionOf the connection of each title it answered it no longer holds, by title */
        $releasedConnectionOf = [];
        /** @var array<int, ServarrContext> $releasingContexts the context of each connection in $releasedConnectionOf, by connection */
        $releasingContexts = [];
        /** @var array<int, true> $answeredInPart connections a lookup, a write, or a read of files failed for in this pass, by connection */
        $answeredInPart = [];
        /** @var array<int, true> $warnedNoMatch connections warnIfNoTitleMatched() warned of, by connection */
        $warnedNoMatch = [];
        /** @var list<int> $matchedTitleIds titles that matched, so any stale absence row must go */
        $matchedTitleIds = [];
        /** @var list<int> $unplacedTitleIds albums no answer placed or ruled out, so any absence row must go */
        $unplacedTitleIds = [];
        /** @var array<int, int> $heldElsewhereTitleIds albums whose Lidarr album another title holds, valued by that title */
        $heldElsewhereTitleIds = [];

        // Lidarr is artist-centric rather than title-centric, so these are collected here and
        // processed by the artist walk after the generic loop. They are keyed by typeKey, so
        // one bulk /artist pull and one album or trackfile fetch per artist serves all that
        // artist's album titles.
        /** @var array<string, array{context: ServarrContext, titles: list<MediaTitleRow>}> $lidarrBuckets */
        $lidarrBuckets = [];

        // When $allowTargetedLookup is true, which a partial scan sets, each title holding a
        // remote id its own connection stored is fetched through GET /{endpoint}/{id}. Only
        // the titles without one take the folder id lookup and then the catalog, so a new
        // title never sends its neighbors to a library-sized download.
        if ($allowTargetedLookup) {
            $this->logLookupRoutes($titles, $contextsByTitleId);
        }

        // Each connection's title verdicts, which tell a pass that matched nothing, or nothing in
        // a library folder; see warnIfNoTitleMatched(). `unmatched` holds the title paths the
        // connection does not have, by title, and `others` the library folders of a title the
        // connection has or did not answer for.
        /** @var array<int, TitleVerdicts> $titleVerdicts */
        $titleVerdicts = [];
        $libraryFolders = $this->libraryFolders();

        foreach ($titles as $titleRow) {
            $titlePath = (string) ($titleRow['title_path'] ?? '');
            if ($titlePath === '') {
                $completeTitle('');
                continue;
            }

            $context = $contextsByTitleId[(int) ($titleRow['id'] ?? 0)] ?? null;
            if ($context === null) {
                $completeTitle(basename($titlePath));
                continue;
            }

            // Lidarr is artist-centric: one artist spans many album titles, so the
            // title-centric generic path, which keys the bulk map by the item's own path,
            // never matches an album folder. These are collected for the artist walk below
            // rather than processed here.
            if ($context->getType() === 'lidarr') {
                $lidarrTypeKey = $context->getType() . '|' . $context->getBaseUrl();
                if (!isset($lidarrBuckets[$lidarrTypeKey])) {
                    $lidarrBuckets[$lidarrTypeKey] = ['context' => $context, 'titles' => []];
                }
                $lidarrBuckets[$lidarrTypeKey]['titles'][] = $titleRow;
                continue;
            }

            $typeKey = $context->getType() . '|' . $context->getBaseUrl();

            // The tag and custom format catalogs, written once for each connection rather than
            // once for each address, because two connections can reach one app and a tag link of
            // either is held only while its own catalog names the app's tags as they are now. The
            // tag list is cached by address, so the second connection costs no request.
            $catalogKey = $typeKey . '|' . ($context->getDbId() ?? 0);
            if (!isset($tagCatalogSynced[$catalogKey])) {
                $allTags = $this->servarrTagClient->getAllTags($context);
                $tagConnectionId = $context->getDbId() ?? 0;
                if ($tagConnectionId > 0) {
                    $this->writeTagCatalog($tagConnectionId, $allTags, $stats);
                }
                $this->syncCustomFormatCatalog($context, $stats);
                $tagCatalogSynced[$catalogKey] = true;
            }

            // Step 1a is the targeted fetch by a known remote id. The failure counter
            // is snapshotted before this title's lookups, because every client collapses a
            // failed fetch to null, so a null $apiItem below means no such item only when the
            // counter has not moved.
            $lookupFailuresBefore = $this->fetchFailures->count();
            $apiItem = null;
            $consultedFailedBulkMap = false;
            // Set when the lookup by the folder's id was skipped, because a title it might have
            // found is then no answer about the title.
            $lookupSkipped = false;

            // The read bypasses the item cache, which outlives a pass. A stored id the service
            // answers with a 404 is no failure, and the title falls through to the folder id
            // and the catalog, as does one whose read failed. So does one the service now holds
            // at another folder, because the id then names another title, as every id does once
            // the service's database was built again, and the other routes find a title by its
            // folder.
            $storedId = $allowTargetedLookup ? self::storedRemoteId($titleRow, $context) : 0;
            if ($storedId > 0) {
                $kept = $this->runReads?->recall($context, $titlePath);
                $read = $kept !== null && Cast::toInt($kept['id'] ?? 0) === $storedId
                    ? Result::successWithArray($kept, 'The run read the item after its library scan.', LogLevel::Debug)
                    : $this->servarrItemClient->findItem($context, $storedId)->log($this->resultHandler, __METHOD__);
                if ($read->isSuccess()) {
                    $apiItem = $read->getValue();
                    $servicePath = Cast::toString($apiItem['path'] ?? '');
                    if ($servicePath !== '' && !$this->titlePathFor($context)->serviceHoldsTitleAt($servicePath, $titlePath)) {
                        $this->logger->debug(
                            'The stored ID ' . $storedId . ' names an item this connection now holds at ' . LogText::path($servicePath)
                            . ', not at this title, so the other lookups decide: ' . LogText::name(basename($titlePath)),
                            LogCategory::forClass(self::class),
                        );
                        $apiItem = null;
                    } else {
                        $this->logger->debug('Targeted ID fetch for: ' . LogText::name(basename($titlePath)), LogCategory::forClass(self::class));
                    }
                }
            }
            $readByStoredId = $apiItem !== null;

            if ($preferBulkPathLookup) {
                // A full-library scan takes the bulk map first, avoiding per-title API calls.
                if ($apiItem === null) {
                    if (!isset($bulkMaps[$typeKey])) {
                        $bulkFailuresBefore = $this->fetchFailures->count();
                        $bulkMaps[$typeKey] = $this->servarrBulkClient->getAllItemsByPath($context);
                        $bulkMapFailed[$typeKey] = $this->fetchFailures->count() !== $bulkFailuresBefore;
                        $this->logger->verbose(sprintf(
                            'Bulk map loaded for %s: %s items.',
                            $context->getType(),
                            CountFormatter::format(count($bulkMaps[$typeKey])),
                        ), LogCategory::forClass(self::class));
                    }

                    $consultedFailedBulkMap = $bulkMapFailed[$typeKey];
                    $apiItem = $this->findInBulkMap($bulkMaps[$typeKey], $context, $titlePath);
                    if ($apiItem !== null) {
                        $this->logger->debug('Bulk path match for: ' . LogText::name(basename($titlePath)), LogCategory::forClass(self::class));
                    }
                }

                if ($apiItem === null) {
                    $apiItem = $this->lookupByExternalId($context, $titlePath, $unansweredLookups, $lookupsOff, $lookupSkipped);
                }
            } else {
                // A partial or path scan prefers a targeted or external call before the bulk
                // fallback.
                if ($apiItem === null) {
                    $apiItem = $this->lookupByExternalId($context, $titlePath, $unansweredLookups, $lookupsOff, $lookupSkipped);
                }

                // A title neither id found is looked for in the record of the import that wrote
                // its files, before the whole catalog is downloaded. The history is read once a
                // connection, and a read that failed is no answer about the title, so the
                // failures it counted are left out of this title's verdict.
                if ($apiItem === null && $allowTargetedLookup) {
                    if (!isset($historyImports[$typeKey])) {
                        $historyFailuresBefore = $this->fetchFailures->count();
                        $historyImports[$typeKey] = $this->historyLookup->recentImports($context);
                        $lookupFailuresBefore += $this->fetchFailures->count() - $historyFailuresBefore;
                    }
                    $itemFailuresBefore = $this->fetchFailures->count();
                    $apiItem = $this->lookupInHistory($historyImports[$typeKey], $context, $titlePath);
                    $lookupFailuresBefore += $this->fetchFailures->count() - $itemFailuresBefore;
                    if ($apiItem !== null) {
                        $foundInHistory[$typeKey] = [self::connectionName($context), ($foundInHistory[$typeKey][1] ?? 0) + 1];
                    }
                }

                if ($apiItem === null && !$catalogFence->holds($titlePath)) {
                    // A scan over selected paths downloads no catalog for a title outside the
                    // libraries it holds whole, so the title stays owed for the next run that
                    // covers its library, and nothing is concluded.
                    $this->logger->verbose('Left for the next scan of its library, because a scan over selected paths downloads no catalog: ' . LogText::path($titlePath), LogCategory::forClass(self::class));
                    $unansweredTitleIds[(int) $titleRow['id']] = true;
                    $completeTitle(basename($titlePath));
                    continue;
                }

                if ($apiItem === null) {
                    if (!isset($bulkMaps[$typeKey])) {
                        $bulkFailuresBefore = $this->fetchFailures->count();
                        $bulkMaps[$typeKey] = $this->servarrBulkClient->getAllItemsByPath($context);
                        $bulkMapFailed[$typeKey] = $this->fetchFailures->count() !== $bulkFailuresBefore;
                        $this->logger->verbose(sprintf(
                            'Bulk map loaded for %s: %s items.',
                            $context->getType(),
                            CountFormatter::format(count($bulkMaps[$typeKey])),
                        ), LogCategory::forClass(self::class));
                    }

                    $consultedFailedBulkMap = $bulkMapFailed[$typeKey];
                    $apiItem = $this->findInBulkMap($bulkMaps[$typeKey], $context, $titlePath);
                    if ($apiItem !== null) {
                        $this->logger->debug('Bulk path fallback match for: ' . LogText::name(basename($titlePath)), LogCategory::forClass(self::class));
                    }
                }
            }

            if ($apiItem !== null && !$readByStoredId && $this->yieldsToTitleAtServiceSpelling($context, $apiItem, $titlePath)) {
                $apiItem = null;
            }

            $verdictConnectionId = $context->getDbId() ?? 0;
            $titleVerdicts[$verdictConnectionId] ??= ['context' => $context, 'matched' => 0, 'failed' => 0, 'unmatched' => [], 'others' => []];

            if ($apiItem === null || $consultedFailedBulkMap) {
                $this->logger->verbose(
                    ($consultedFailedBulkMap ? 'Bulk catalog lookup failed for: ' : 'API lookup returned null for: ') . LogText::path($titlePath),
                    LogCategory::forClass(self::class),
                );
                // Two different things land here: the service answered and has no such item,
                // or the service did not answer. Only the first is recorded as a probe,
                // because a row written while Sonarr was down marks this title already asked
                // and retires its owed read, turning an outage into permanent data
                // loss. The failure tracker is the bracket the freshness stamps use.
                $service = self::connectionLabel($context);
                if (!$consultedFailedBulkMap && !$lookupSkipped && $this->fetchFailures->count() === $lookupFailuresBefore) {
                    $unmatchedTitleIds[] = (int) $titleRow['id'];
                    $releasedConnectionOf[(int) $titleRow['id']] = $verdictConnectionId;
                    $releasingContexts[$verdictConnectionId] = $context;
                    $titleVerdicts[$verdictConnectionId]['unmatched'][(int) $titleRow['id']] = $titlePath;
                    $stats->noteNotListed(basename($titlePath), $service, libraryFolder: self::libraryFolderOf($titlePath, $libraryFolders));
                } else {
                    $titleVerdicts[$verdictConnectionId]['failed']++;
                    $titleVerdicts[$verdictConnectionId]['others'][self::libraryFolderOf($titlePath, $libraryFolders)] = true;
                    $answeredInPart[$verdictConnectionId] = true;
                    $unansweredTitleIds[(int) $titleRow['id']] = true;
                    $reason = match (true) {
                        $consultedFailedBulkMap => $service . "'s list of its titles could not be read",
                        $lookupSkipped => $service . ' was asked no more lookups in this pass after one went unanswered',
                        default => $service . ' did not answer',
                    };
                    $stats->noteFailure(basename($titlePath), $reason);
                }
                $completeTitle(basename($titlePath));
                continue;
            }

            // A matched title carries a freshness stamp, so an earlier unmatched row is stale
            // and must not stand for an answer the service no longer gives.
            $matchedTitleIds[] = (int) $titleRow['id'];
            $titleVerdicts[$verdictConnectionId]['matched']++;
            $titleVerdicts[$verdictConnectionId]['others'][self::libraryFolderOf($titlePath, $libraryFolders)] = true;

            /** @var ServarrApiItem $apiItem */
            $mappedData = $this->mapApiItemToTitleData($context, $apiItem);
            $now = DbClock::now();
            $mediaTitleId = (int) $titleRow['id'];

            $connectionId = $context->getDbId();
            $resolvedConnectionId = ($connectionId !== null && $connectionId > 0) ? $connectionId : 0;

            // The satellite mapping touches the network through the quality-profile lookup,
            // so it is built before the write transaction opens. The writer lock is never
            // held over HTTP.
            $servarrTitleData = $resolvedConnectionId > 0
                ? $this->mapApiItemToServarrTitleData($context, $apiItem, $mappedData)
                : null;

            // A title synced before is compared with what it held, on a quick pass as on a force
            // one, so a changed title whose own data did not move counts unchanged unless its
            // media manager row, such as its monitored state, or one of its files changed.
            $changedDiffs = $this->getChangedTitleDiffs($titleRow, $mappedData);
            $changedFields = array_keys($changedDiffs);
            $syncedBefore = ($titleRow['remote_updated_at'] ?? null) !== null;
            $isChanged = !(($forceCompare || $syncedBefore) && $changedDiffs === []);
            $rowChanged = $servarrTitleData !== null && !$this->holdsTitleRow($mediaTitleId, $resolvedConnectionId, $servarrTitleData);

            // One atomic source write per title. Canonical title metadata, including
            // external IDs, is materialized only after all source writes commit below. A row
            // that already holds the answer and its freshness stamp is not written again, as a
            // Lidarr album's is not, so a sync of an unchanged library writes no title row. The
            // stamp it keeps is still withdrawn below when a later fetch for the title fails.
            $sourceWriteSucceeded = $this->mediaWriteTransaction->run(function () use (
                $resolvedConnectionId,
                $servarrTitleData,
                $mediaTitleId,
                $now,
                $rowChanged
            ): bool {
                if ($resolvedConnectionId > 0 && $servarrTitleData !== null && $rowChanged) {
                    $upsertResult = $this->servarrTitleRepository->upsertTitle(
                        $mediaTitleId,
                        $resolvedConnectionId,
                        $servarrTitleData,
                        $now,
                    );
                    $this->resultHandler->log($upsertResult, __METHOD__);
                    if ($upsertResult->isFailure()) {
                        return false;
                    }
                }
                return true;
            });

            if ($sourceWriteSucceeded !== true || $resolvedConnectionId < 1 || $servarrTitleData === null) {
                $this->logger->error(sprintf(
                    'Source title write failed; canonical merge skipped: media_title_id=%d path="%s"',
                    $mediaTitleId,
                    LogText::path($titlePath),
                ), LogCategory::forClass(self::class));
                $stats->noteFailure(basename($titlePath), "Tabularr could not save what it read, which the line above names");
                $answeredInPart[$context->getDbId() ?? 0] = true;
                $unansweredTitleIds[$mediaTitleId] = true;
                $completeTitle(basename($titlePath));
                continue;
            }
            $syncedTitleIds[$mediaTitleId] = true;
            $writtenConnectionIds[$resolvedConnectionId] = true;

            if ($isChanged) {
                $this->logger->verbose(sprintf(
                    'Refreshed source title="%s" media_title_id=%d source=mediamanager_titles changed_fields=%s changed_values=%s',
                    LogText::name(RowCast::string($mappedData['title'] ?? basename($titlePath))),
                    $mediaTitleId,
                    $changedFields === [] ? 'none' : implode(',', $changedFields),
                    $this->formatChangedFieldDiffs($changedDiffs),
                ), ConsoleLabel::SUCCESS, 'ServarrSyncService');
            } elseif ($rowChanged) {
                $this->logger->verbose('Refreshed the media manager row of title="' . LogText::name(RowCast::string($mappedData['title'] ?? basename($titlePath))) . '" media_title_id=' . $mediaTitleId . ' without canonical changes.', LogCategory::forClass(self::class));
            } else {
                $this->logger->debug('No source diff detected; the source row already holds it: ' . LogText::name(basename($titlePath)), LogCategory::forClass(self::class));
            }
            $stats->recordSyncedTitle($mediaTitleId, $isChanged || $rowChanged);
            if ($stats->carriesRenamedTag($resolvedConnectionId, Cast::toPositiveIntList($mappedData['tags'] ?? null))) {
                $stats->changedRows()->title($mediaTitleId);
            }

            // The episode, season and file sync runs whether or not the title data changed.
            // The satellite row above carries a freshness stamp, this run's or the one it already
            // held, so a fetch failure from here on withdraws it. Otherwise the title looks synced while its entries
            // and files are missing, and quick sync never returns.
            $fetchFailuresBefore = $this->fetchFailures->count();
            if ($context->isSonarr() && isset($apiItem['id'])) {
                $this->syncEpisodes($context, $mediaTitleId, (int) $apiItem['id'], $stats);
                $this->syncSeasons($context, $mediaTitleId, $apiItem, $stats);
            }
            $listed = isset($apiItem['id']) ? $this->syncFiles($context, (int) $apiItem['id'], $stats, mediaTitleId: $mediaTitleId) : null;
            if ($context->isSonarr() && $listed !== null && $this->fetchFailures->count() === $fetchFailuresBefore) {
                if ($listed['whole']) {
                    $this->dropFilesNoLongerListed($mediaTitleId, $resolvedConnectionId, $listed, $stats, basename($titlePath));
                }
                $this->placeFiles($mediaTitleId, $titlePath, $listed['files'], $stats);
            }
            $this->withdrawStampIfFetchFailed($mediaTitleId, $resolvedConnectionId, $fetchFailuresBefore, $titlePath);
            if ($this->fetchFailures->count() !== $fetchFailuresBefore) {
                $answeredInPart[$context->getDbId() ?? 0] = true;
                $unansweredTitleIds[$mediaTitleId] = true;
            }
            $completeTitle(basename($titlePath));
        }

        foreach ($foundInHistory as $typeKey => [$name, $found]) {
            $this->logger->verbose(sprintf(
                isset($bulkMaps[$typeKey])
                    ? 'Found %s in the history of %s, and its catalog was downloaded for the titles the history did not name.'
                    : 'Found %s in the history of %s, so its catalog was not downloaded.',
                CountFormatter::withNoun($found, 'title', 'titles'),
                LogText::name($name),
            ), LogCategory::forClass(self::class));
        }
        $this->warnIfItemsSitBelowATitle($titleVerdicts, $bulkMaps, $bulkMapFailed);
        // Where Sonarr or Radarr has none of the titles of a folder, its catalog tells whether it has
        // them under another path, so the verdict is taken while the catalogs are still held.
        foreach ($titleVerdicts as $connectionId => $verdicts) {
            $typeKey = $verdicts['context']->getType() . '|' . $verdicts['context']->getBaseUrl();
            $titleVerdicts[$connectionId]['judged'] = $this->judgeTitlesWithoutAMatch(
                $verdicts,
                $libraryFolders,
                ($bulkMapFailed[$typeKey] ?? true) ? null : ($bulkMaps[$typeKey] ?? null),
            );
        }
        // Read every connection this pass resolved, the Lidarr ones included, for the title
        // folder warning. The recorder skips a connection it read within its interval.
        $this->rootFolderRecorder->recordFor(array_values($contextsByTitleId));
        $readTitleIds = array_keys($contextsByTitleId);

        // The generic title loop is complete, and its input rows, contexts, lookup decisions
        // and Sonarr and Radarr catalogs are not needed by the Lidarr walk. Releasing them
        // here avoids overlapping two dataset-sized phases.
        unset(
            $titles,
            $contextsByTitleId,
            $tagCatalogSynced,
            $bulkMaps,
            $apiItem,
            $mappedData,
            $servarrTitleData,
            $changedDiffs,
            $changedFields,
            $allTags,
        );
        $this->servarrBulkClient->clearCache();

        // The artist-centric Lidarr walk decorates the album titles collected above. Quick
        // against force is reflected in the requested title set, and the walk widens the unit
        // of work from the title to the artist, so it is also told to keep its writes inside
        // the titles it was given. Otherwise a gap-fill scan re-syncs whole discographies;
        // see syncLidarrArtists(). Lidarr exposes no per-album update watermark, so there is
        // nothing else to diff against.
        foreach ($lidarrBuckets as $bucket) {
            $progress->note('loading Lidarr artists');
            $bucketTitles = $bucket['titles'];
            // The walk of this connection is timed, so the next scan's bar prices its owed reads
            // at its own pace. See MediaManagerReadPaces.
            $timing = $this->owedReads->paces()->startPass();
            if ($allowTargetedLookup && !$preferBulkPathLookup) {
                $bucketTitles = $this->syncLidarrAlbumsUnderKnownArtists(
                    $bucket['context'],
                    $bucketTitles,
                    $stats,
                    $syncedTitleIds,
                    $unansweredTitleIds,
                    $progress,
                    $processed,
                    $total,
                    restrictToRequestedTitles: !$forceCompare,
                    writtenConnectionIds: $writtenConnectionIds,
                    timing: $timing,
                );
                if ($bucketTitles === []) {
                    $this->owedReads->paces()->record($bucket['context']->getDbId() ?? 0, $timing);
                    continue;
                }
            }
            $outsideCatalog = array_filter($bucketTitles, static fn(array $bucketTitle): bool => !$catalogFence->holds((string) ($bucketTitle['title_path'] ?? '')));
            if ($outsideCatalog !== []) {
                // The full walk downloads Lidarr's whole artist list, which a scan over selected
                // paths does for the libraries it holds whole alone, so the other albums stay
                // owed for the next scan of their library.
                $this->logger->verbose(sprintf(
                    'Left %s for the next scan of their library, because a scan over selected paths downloads no artist list.',
                    CountFormatter::withNoun(count($outsideCatalog), 'album', 'albums'),
                ), LogCategory::forClass(self::class));
                foreach ($outsideCatalog as $bucketTitle) {
                    $unansweredTitleIds[(int) $bucketTitle['id']] = true;
                }
                $bucketTitles = array_values(array_diff_key($bucketTitles, $outsideCatalog));
            }
            if ($bucketTitles === []) {
                $this->owedReads->paces()->record($bucket['context']->getDbId() ?? 0, $timing);
                continue;
            }
            $bucketFailuresBefore = $this->fetchFailures->count();
            $unmatchedBefore = count($unmatchedTitleIds);
            $this->syncLidarrArtists(
                $bucket['context'],
                $bucketTitles,
                $stats,
                $syncedTitleIds,
                $progress,
                $processed,
                $total,
                restrictToRequestedTitles: !$forceCompare,
                unmatchedTitleIds: $unmatchedTitleIds,
                unplacedTitleIds: $unplacedTitleIds,
                writtenConnectionIds: $writtenConnectionIds,
                heldElsewhereTitleIds: $heldElsewhereTitleIds,
                timing: $timing,
            );
            // An album whose artist is gone from Lidarr is let go by the second full sync in a row
            // that finds neither. A walk with a failed fetch says nothing about it.
            $kept = [];
            if ($this->fetchFailures->count() === $bucketFailuresBefore) {
                $departed = $this->lidarrArtistResolver->settleAlbumsOfDeletedArtists(
                    $bucket['context'],
                    fn(): ServarrCatalog => $this->servarrBulkClient->getAllItemsByPath($bucket['context']),
                    array_column($bucketTitles, 'id'),
                    $syncedTitleIds,
                    $forceCompare && $outsideCatalog === []
                        ? fn(int $titleId, string $titlePath): bool => isset($handedTitleIds[$titleId]) || $this->servarrContextProcessor->create($titlePath)?->getDbId() !== $bucket['context']->getDbId()
                        : null,
                );
                $letGo = $departed['letGo'] ?? [];
                $kept = $departed['kept'] ?? [];
                $unmatchedTitleIds = [...array_diff($unmatchedTitleIds, $kept, $letGo), ...$letGo];
                $unplacedTitleIds = [...array_diff($unplacedTitleIds, $letGo), ...$kept];
                $stats->forgetUnplacedTitles($letGo);
            }
            $albumFolders = array_column($bucketTitles, 'title_path', 'id');
            foreach (array_slice($unmatchedTitleIds, $unmatchedBefore) as $albumTitleId) {
                $albumFolder = (string) ($albumFolders[$albumTitleId] ?? '');
                $stats->noteNotListed(basename($albumFolder), self::connectionLabel($bucket['context']), leavesLibraryOpen: false, libraryFolder: self::libraryFolderOf($albumFolder, $libraryFolders));
                $releasedConnectionOf[$albumTitleId] = $bucket['context']->getDbId() ?? 0;
                $releasingContexts[$bucket['context']->getDbId() ?? 0] = $bucket['context'];
            }
            // An album kept for the next full sync is one Lidarr does not have all the same, so the
            // closing line counts it as it counts the one let go.
            foreach ($kept as $albumTitleId) {
                $albumFolder = (string) ($albumFolders[$albumTitleId] ?? '');
                $stats->noteNotListed(basename($albumFolder), self::connectionLabel($bucket['context']), leavesLibraryOpen: false, libraryFolder: self::libraryFolderOf($albumFolder, $libraryFolders));
            }
            // The walk answers for an artist's albums together, so a failed fetch anywhere in
            // it leaves every album of the bucket unanswered, and a walk that failed keeps no
            // pace, because the failure's wait is not the connection's pace.
            if ($this->fetchFailures->count() !== $bucketFailuresBefore) {
                $answeredInPart[$bucket['context']->getDbId() ?? 0] = true;
                foreach ($bucketTitles as $bucketTitle) {
                    $unansweredTitleIds[(int) ($bucketTitle['id'] ?? 0)] = true;
                }
            } else {
                $this->owedReads->paces()->record($bucket['context']->getDbId() ?? 0, $timing);
            }
        }
        foreach ($lidarrBuckets as $bucket) {
            $this->lidarrArtistResolver->restartCountOfFoundAlbums($bucket['context'], $syncedTitleIds);
            $titleVerdicts[$bucket['context']->getDbId() ?? 0] = self::albumVerdicts($bucket, $unmatchedTitleIds, $syncedTitleIds + $heldElsewhereTitleIds, $unansweredTitleIds, $libraryFolders);
        }
        unset($bucket, $lidarrBuckets);
        [$warnedNoMatch, $heldUnderAnotherPath] = $this->warnIfNoTitleMatched($titleVerdicts, $libraryFolders, $stats);
        unset($titleVerdicts);
        $this->servarrBulkClient->clearCache();

        // Each tag's title count reads `tags_json`, which the loops above rewrote title by
        // title, so the counts are taken once every title of the pass is written. A pass that
        // wrote no title for a connection recounts nothing, and a pass that wrote any title
        // recounts that connection, a quick pass included, so a newly found title's tags are
        // counted now rather than at the next force pass.
        foreach (array_keys($writtenConnectionIds) as $catalogConnectionId) {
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
        $matchedTitleIds = array_values(array_unique(array_merge($matchedTitleIds, array_keys($syncedTitleIds), $unplacedTitleIds)));
        if ($matchedTitleIds !== []) {
            $this->mediaManagerTitleAbsenceRepository->forget($matchedTitleIds)
                ->log($this->resultHandler, __METHOD__);
        }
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
            $releasing = array_filter(
                $releasedConnectionOf,
                static fn(int $connectionId, int $titleId): bool => $connectionId > 0 && !isset($syncedTitleIds[$titleId]) && !isset($answeredInPart[$connectionId])
                    && !isset($heldUnderAnotherPath[$titleId]),
                ARRAY_FILTER_USE_BOTH,
            );
            foreach ($this->releaseTitles($releasing, $releasingContexts, $stats, $warnedNoMatch) as $releasedTitleId) {
                $syncedTitleIds[$releasedTitleId] = true;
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
        if ($heldElsewhereTitleIds !== []) {
            $this->mediaManagerTitleAbsenceRepository->recordHeldElsewhere($heldElsewhereTitleIds, DbClock::now())
                ->log($this->resultHandler, __METHOD__);
            $this->logger->verbose(sprintf(
                'Recorded %s whose Lidarr album another folder holds.',
                CountFormatter::withNoun(count($heldElsewhereTitleIds), 'album title', 'album titles'),
            ), LogCategory::forClass(self::class));
        }
        $unplaced = count($stats->getUnplacedTitleIds());
        if ($unplaced > 0) {
            $this->logger->verbose(sprintf(
                'Left %s with no Lidarr artist and no probe answer unrecorded, so a later pass looks for them again.',
                CountFormatter::withNoun($unplaced, 'album title', 'album titles'),
            ), LogCategory::forClass(self::class));
        }

        // Materialize the canonical columns from the satellites through the precedence merge,
        // or hand the titles to the caller's final merge. The merge is deterministic, local
        // and idempotent, so re-running reproduces the values.
        if ($syncedTitleIds !== []) {
            MergeProgress::mergeTitlesOrDefer($this->metadataMergeService, array_keys($syncedTitleIds), $progress, $deferredMerge, $stats->changedRows())
                ->log($this->resultHandler, __METHOD__);
        }

        $this->logger->verbose(sprintf(
            'Done. Total=%s Updated=%d Unchanged=%d Skipped=%d Failed=%s NotListed=%s Files=%d/%d matched',
            CountFormatter::format($total),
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
        $this->warnOfUnansweredLookups($unansweredLookups);

        // The read retires the owed read of every title it answered for and holds the rest back,
        // so a title it could not answer for is read again on a later scan.
        $this->owedReads->settle(array_values(array_filter(
            $readTitleIds,
            static fn(int $titleId): bool => !isset($unansweredTitleIds[$titleId]),
        )));

        return $stats;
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
        $name = $context !== null ? self::connectionName($context) : 'Connection ' . $connectionId;
        $stats->unlisted()->noteNone($context !== null ? self::connectionLabel($context) : $name);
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

    /** The connection's own name, or its type's label when it has none. */
    private static function connectionLabel(ServarrContext $context): string
    {
        return $context->getConnectionName() !== '' ? $context->getConnectionName() : ConnectionTypeCatalog::label($context->getType());
    }

    /**
     * Writes one connection's tag catalog in its own transaction and logs a failed write,
     * which leaves the catalog as it was without failing the sync.
     *
     * @param array<int, array<string, mixed>> $tags
     */
    private function writeTagCatalog(int $connectionId, array $tags, MediaManagerSyncStats $stats): void
    {
        $held = $this->mediaManagerSatelliteRepository->mediaTagNames($connectionId);
        $written = $this->mediaWriteTransaction->run(
            fn(): Result => $this->mediaManagerSatelliteRepository->upsertMediaTags($connectionId, $tags),
        );
        if ($written instanceof Result) {
            $written->log($this->resultHandler, __METHOD__);
            if ($written->isSuccess()) {
                $stats->recordRenamedTags($connectionId, self::renamedIds($held, $tags, 'label'));
            }
            return;
        }
        $this->logger->warning('The tag catalog of connection ' . $connectionId . ' could not be written.', LogCategory::forClass(self::class));
    }

    /**
     * The ids of a catalog whose stored name differs from the one the service just listed.
     *
     * @param array<int, string> $held the stored names by id
     * @param array<array-key, array<string, mixed>> $listed
     * @return list<int>
     */
    private static function renamedIds(array $held, array $listed, string $nameKey): array
    {
        $renamed = [];
        foreach ($listed as $item) {
            $id = Cast::toInt($item['id'] ?? 0);
            $name = trim(Cast::toString($item[$nameKey] ?? ''));
            if ($name !== '' && isset($held[$id]) && $held[$id] !== $name) {
                $renamed[] = $id;
            }
        }

        return $renamed;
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
     * translates a title's folder and not its files, and a file the manager lists that this app
     * has not indexed yet.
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
                '%s from Sonarr/Radarr/Lidarr name a file that moved, was renamed or was removed here since the media manager last rescanned it.',
                CountFormatter::withNoun($stale, 'file record', 'file records'),
            ), LogCategory::forClass(self::class));
        }

        $fetched = $stats->getFilesFetched() - $stale;
        if ($fetched < 1 || $stats->getFilesMatched() > 0) {
            return;
        }

        $this->logger->warning(sprintf(
            'None of %s from Sonarr/Radarr/Lidarr matches an indexed file. '
            . 'No quality, custom-format, or release-group data is stored. '
            . 'The usual cause is a missing or wrong path mapping. The connection reports paths '
            . 'from its own machine, which need translation to the paths Tabularr indexes. Check '
            . SettingsPath::Connections->then('Path Mappings') . '. The debug log lists each path checked.',
            CountFormatter::withNoun($fetched, 'file record', 'file records'),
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
     * {@see judgeTitlesWithoutAMatch()} tells three cases apart. Where the connection has such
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
     * @param list<string> $libraryFolders
     * @return array{array<int, true>, array<int, array{int, int}>} The connections whose titles need
     *         no further word when they are all kept, by connection, and for each title a connection
     *         has under another path, that connection and its own ID of the item, by title.
     */
    private function warnIfNoTitleMatched(array $titleVerdicts, array $libraryFolders, MediaManagerSyncStats $stats): array
    {
        $quiet = [];
        $heldElsewhere = [];
        foreach ($titleVerdicts as $connectionId => $verdicts) {
            $context = $verdicts['context'];
            $label = self::connectionLabel($context);
            $judged = $verdicts['judged'] ?? $this->judgeTitlesWithoutAMatch($verdicts, $libraryFolders, null);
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

    /**
     * Whether the connection has none of the titles of the pass, and the library folders of which
     * it has none, each with its titles, and for both which of those titles it has under another
     * path, by {@see ServarrTitlesElsewhere}. That needs the connection's catalog, so a connection
     * whose catalog was not read, as Lidarr's is not, and the folders of a connection that has none
     * of any title, which its own verdict answers for, are asked nothing more.
     *
     * A connection has none of the titles of the pass where the pass asked it about at least
     * {@see SettingsRegistry::SERVARR_NO_MATCH_WARNING_TITLES} titles, or about every one of the
     * two or more titles it holds, which {@see releaseTitles()} then keeps all of, so a small
     * connection tells the same three cases.
     *
     * @param TitleVerdicts $verdicts
     * @param list<string> $libraryFolders
     * @return TitlesJudged
     */
    private function judgeTitlesWithoutAMatch(array $verdicts, array $libraryFolders, ?ServarrCatalog $catalog): array
    {
        $none = $verdicts['matched'] === 0 && $verdicts['failed'] === 0 && $verdicts['unmatched'] !== []
            && (count($verdicts['unmatched']) >= SettingsRegistry::SERVARR_NO_MATCH_WARNING_TITLES || $this->listsNoneItHolds($verdicts));
        $context = $verdicts['context'];
        $found = $none && $catalog !== null ? $this->titlesElsewhere->find($context, $this->pathMapperFor($context), $catalog, $verdicts['unmatched']) : null;
        $folders = [];
        foreach ($this->foldersWithoutAMatch($verdicts, $libraryFolders) as $folder => $titles) {
            $folders[$folder] = ['titles' => $titles, 'found' => match (true) {
                $catalog === null => null,
                !$none => $this->titlesElsewhere->find($context, $this->pathMapperFor($context), $catalog, $titles),
                $found === null => null,
                default => array_intersect_key($found, $titles),
            }];
        }

        return ['none' => $none, 'found' => $found, 'folders' => $folders];
    }

    /**
     * Whether the pass asked the connection about every one of the two or more titles it holds,
     * which is when {@see releaseTitles()} keeps all of them.
     *
     * @param TitleVerdicts $verdicts
     */
    private function listsNoneItHolds(array $verdicts): bool
    {
        $connectionId = $verdicts['context']->getDbId() ?? 0;
        if ($connectionId < 1 || count($verdicts['unmatched']) < 2) {
            return false;
        }
        $held = $this->servarrTitleRepository->heldTitleIds($connectionId)->log($this->resultHandler, __METHOD__);

        return $held->isSuccess() && count($held->getValue()) > 1 && array_diff_key(array_fill_keys($held->getValue(), true), $verdicts['unmatched']) === [];
    }

    /** @param string $titles the titles the connection has none of, such as "the 12 titles in /media/Movies" */
    private function warnOfAPathMapping(ServarrContext $context, string $titles): void
    {
        $this->logger->warning(sprintf(
            '%s matched none of %s. It answered every request, '
            . 'so the usual cause is a missing or wrong path mapping. The connection reports paths from its '
            . 'own machine, which need translation to the paths Tabularr indexes. Check '
            . SettingsPath::Connections->then('Path Mappings') . '.',
            self::connectionName($context),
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
            LogText::name(self::connectionName($context)),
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
     * The library folders of at least {@see SettingsRegistry::SERVARR_NO_MATCH_WARNING_TITLES}
     * titles this pass read whole and of which the connection has none, with their titles. A pass
     * over some titles, as a plain scan makes for the ones it found changed, reads a folder whole
     * only where it asked about every title there that has a file.
     *
     * @param TitleVerdicts $verdicts
     * @param list<string> $libraryFolders
     * @return array<string, array<int, string>> the title paths of each folder, by title
     */
    private function foldersWithoutAMatch(array $verdicts, array $libraryFolders): array
    {
        /** @var array<string, array<int, string>> $asked */
        $asked = [];
        foreach ($verdicts['unmatched'] as $titleId => $titlePath) {
            $asked[self::libraryFolderOf($titlePath, $libraryFolders)][$titleId] = $titlePath;
        }
        $folders = [];
        foreach ($asked as $folder => $titles) {
            $folder = (string) $folder;
            if ($folder === '' || isset($verdicts['others'][$folder]) || count($titles) < SettingsRegistry::SERVARR_NO_MATCH_WARNING_TITLES) {
                continue;
            }
            $titlePaths = array_fill_keys(array_map(PathNormalizer::normalize(...), $titles), true);
            $there = $this->mediaManagerSatelliteRepository->titlePathsWithFilesUnder($folder)->log($this->resultHandler, __METHOD__);
            if ($there->isFailure() || array_any($there->getValue(), static fn(string $titlePath): bool => !isset($titlePaths[$titlePath]) && self::libraryFolderOf($titlePath, $libraryFolders) === $folder)) {
                continue;
            }
            $folders[$folder] = $titles;
        }

        return $folders;
    }

    /**
     * The verdicts of the albums one Lidarr was asked about, in the shape of the ones the loop over
     * series and movies makes. An album whose fetch failed, and one no answer placed or ruled out,
     * counts as failed, because Lidarr may have it.
     *
     * @param array{context: ServarrContext, titles: list<MediaTitleRow>} $bucket
     * @param list<int> $unmatchedTitleIds
     * @param array<int, mixed> $matchedTitleIds
     * @param array<int, true> $unansweredTitleIds
     * @param list<string> $libraryFolders
     * @return TitleVerdicts
     */
    private static function albumVerdicts(array $bucket, array $unmatchedTitleIds, array $matchedTitleIds, array $unansweredTitleIds, array $libraryFolders): array
    {
        $verdicts = ['context' => $bucket['context'], 'matched' => 0, 'failed' => 0, 'unmatched' => [], 'others' => []];
        $unmatched = array_fill_keys($unmatchedTitleIds, true);
        foreach ($bucket['titles'] as $title) {
            if (isset($unmatched[$title['id']]) && !isset($unansweredTitleIds[$title['id']])) {
                $verdicts['unmatched'][$title['id']] = $title['title_path'];
                continue;
            }
            $verdicts[isset($matchedTitleIds[$title['id']]) ? 'matched' : 'failed']++;
            $verdicts['others'][self::libraryFolderOf($title['title_path'], $libraryFolders)] = true;
        }

        return $verdicts;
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
     * The library folder that holds the title, or '' where none of them does.
     *
     * @param list<string> $libraryFolders the longest first, as {@see libraryFolders()} gives them
     */
    private static function libraryFolderOf(string $titlePath, array $libraryFolders): string
    {
        return array_find($libraryFolders, static fn(string $folder): bool => PathNormalizer::isDescendantOrSelf($titlePath, $folder)) ?? '';
    }

    /**
     * Warns once per unmatched title folder that the service holds items strictly below.
     *
     * Such a folder, `TV/Kids` holding the series `TV/Kids/Bluey`, holds titles of its own that
     * the path's Title Folders setting read as one title, and a Title Folder Exception fixes it.
     * A title is unmatched only after its connection's bulk map answered, so a connection whose
     * map failed or was never loaded has no unmatched titles and stays quiet.
     *
     * @param array<int, TitleVerdicts> $titleVerdicts
     * @param array<string, ServarrCatalog> $bulkMaps typeKey to that connection's catalog
     * @param array<string, bool> $bulkMapFailed
     */
    private function warnIfItemsSitBelowATitle(array $titleVerdicts, array $bulkMaps, array $bulkMapFailed): void
    {
        /** @var array<string, true> $warned */
        $warned = [];
        foreach ($titleVerdicts as $verdicts) {
            $context = $verdicts['context'];
            $typeKey = $context->getType() . '|' . $context->getBaseUrl();
            $bulkMap = $bulkMaps[$typeKey] ?? null;
            if ($verdicts['unmatched'] === [] || $bulkMap === null || count($bulkMap) === 0 || ($bulkMapFailed[$typeKey] ?? true)) {
                continue;
            }

            $below = self::itemsBelowEachFolder($bulkMap);
            foreach ($verdicts['unmatched'] as $titlePath) {
                foreach ($this->pathMapperFor($context)->toRemoteCandidates($titlePath) as $candidate) {
                    $key = PathNormalizer::servicePathKey($candidate);
                    if (!isset($below[$key]) || isset($warned[$typeKey . '|' . $key])) {
                        continue;
                    }
                    $warned[$typeKey . '|' . $key] = true;

                    [$count, $exampleKey] = $below[$key];
                    $label = $context->getEntityLabel();
                    $this->logger->warning(sprintf(
                        '%s holds %s below %s, such as %s, and Tabularr reads that folder as one title. '
                        . 'Set where its titles are with a Title Folder Exception on its library path, under '
                        . NameMark::of(SettingsPath::Libraries->value) . '.',
                        self::connectionName($context),
                        CountFormatter::withNoun($count, $label, $label === 'series' ? $label : $label . 's'),
                        LogText::path(PathNormalizer::normalize($titlePath)),
                        LogText::path(self::pathBelow(Cast::toString($bulkMap->get($exampleKey)['path'] ?? ''), PathNormalizer::normalize($candidate))),
                    ), LogCategory::forClass(self::class));
                    break;
                }
            }
        }
    }

    /**
     * Each folder above an item of the bulk map, keyed as the map is, with how many items sit
     * below it and the key of the first one.
     *
     * @return array<string, array{int, string}>
     */
    private static function itemsBelowEachFolder(ServarrCatalog $bulkMap): array
    {
        $below = [];
        foreach ($bulkMap->pathKeys() as $itemKey) {
            $folder = $itemKey;
            while (($cut = strrpos($folder, '/')) !== false && $cut > 0) {
                $folder = substr($folder, 0, $cut);
                $below[$folder] ??= [0, $itemKey];
                $below[$folder][0]++;
            }
        }

        return $below;
    }

    /** The part of a service path below `$root`, or the whole path when it lies elsewhere. */
    private static function pathBelow(string $path, string $root): string
    {
        $path = PathNormalizer::normalize($path);
        $root = rtrim($root, '/');

        return PathNormalizer::isUnderRemoteRoot($path, $root) && strlen($path) > strlen($root)
            ? substr($path, strlen($root) + 1)
            : $path;
    }

    /** The connection's own name, or its type when it has none. */
    /** The plural of what the connection holds, such as movies, series, or artists. */
    private static function pluralEntity(ServarrContext $context): string
    {
        $label = $context->getEntityLabel();

        return $label === 'series' ? $label : $label . 's';
    }

    private static function connectionName(ServarrContext $context): string
    {
        return $context->getConnectionName() !== '' ? $context->getConnectionName() : ucfirst($context->getType());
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
            $folder = self::libraryFolderOf($titlePath, $libraryFolders);
            $roots[$folder !== '' ? $folder : PathNormalizer::normalize(dirname($titlePath))] = true;
        }
        $roots = array_map(strval(...), array_keys($roots));
        sort($roots);

        return $roots;
    }

    /**
     * Logs at verbose how many titles of each connection start at each lookup route. A stored
     * id or a folder id that misses falls through to the next route, so the counts are where
     * each title starts rather than where it matched.
     *
     * @param list<MediaTitleRow> $titles
     * @param array<int, ServarrContext> $contextsByTitleId
     */
    private function logLookupRoutes(array $titles, array $contextsByTitleId): void
    {
        /** @var array<string, array{int, int, int}> $routes typeKey to its stored id, folder id and catalog counts */
        $routes = [];
        foreach ($titles as $titleRow) {
            $context = $contextsByTitleId[$titleRow['id']] ?? null;
            if ($context === null || $context->isLidarr()) {
                continue;
            }
            $typeKey = $context->getType() . '|' . $context->getBaseUrl();
            $routes[$typeKey] ??= [0, 0, 0];
            $route = match (true) {
                self::storedRemoteId($titleRow, $context) > 0 => 0,
                $this->servarrContextProcessor->extractExternalId($titleRow['title_path'], $context->getIdType()) !== null => 1,
                default => 2,
            };
            $routes[$typeKey][$route]++;
        }

        foreach ($routes as $typeKey => [$byStoredId, $byFolderId, $byCatalog]) {
            $this->logger->verbose(sprintf(
                'Lookup routes for %s: %s by stored ID, %s by folder ID, %s by catalog.',
                $typeKey,
                CountFormatter::format($byStoredId),
                CountFormatter::format($byFolderId),
                CountFormatter::format($byCatalog),
            ), LogCategory::forClass(self::class));
        }
    }

    /**
     * The remote id the title's own connection stored, or 0. The stored id is the winning
     * satellite row's, which is the lowest connection id's, and an id another connection of
     * the same type stored names an item on that server.
     *
     * @param MediaTitleRow $titleRow
     */
    private static function storedRemoteId(array $titleRow, ServarrContext $context): int
    {
        $remoteId = (int) ($titleRow['remote_id'] ?? 0);
        $connectionId = $context->getDbId();

        return $connectionId !== null && $remoteId > 0 && $titleRow['connection_id'] === $connectionId ? $remoteId : 0;
    }

    /**
     * Writes the album titles whose Lidarr artist is already known, by walking only those artists,
     * and returns the titles it did not write, which the caller hands to the full walk.
     *
     * The full walk downloads Lidarr's whole artist list for any album title in a pass, which
     * took 28 seconds for 3,177 artists on a production server, because an album folder carries
     * no id and the artist list is where the resolver nominates candidates. An album's artist is
     * known in two ways that cost no list. The Lidarr row an earlier read wrote for the album
     * holds the artist the album was found under, which is how a changed file of an album
     * Tabularr already knows finds its artist, and the record of the import that wrote a new
     * album's track files names the artist. Lidarr's history is read only when some title has no
     * stored artist, and once it is read it nominates for every title, so a title can be walked
     * under both artists, because the nominations are a union as the resolver's tiers are. Each
     * artist is read by its id and walked as the full walk walks it, so the title gets the same
     * rows, decided by the same exact join of Lidarr's track file paths to the title's files.
     *
     * A title no artist is known for, an artist Lidarr no longer holds or that cannot be read, a
     * folder the history names under two artists, and a title the walk of its artists did not
     * write, as when Lidarr now holds the album under another artist, are returned. The walk
     * records nothing about a title it did not write, so the full walk still decides whether
     * Lidarr holds it. A failed fetch in the walk leaves the titles it wrote unanswered, as the
     * caller's bracket around the full walk does for that walk's titles.
     *
     * @param list<MediaTitleRow> $titles
     * @param array<int, true> $syncedTitleIds
     * @param array<int, true> $unansweredTitleIds
     * @param array<int, true> $writtenConnectionIds
     * @return list<MediaTitleRow>
     */
    private function syncLidarrAlbumsUnderKnownArtists(
        ServarrContext        $context,
        array                 $titles,
        MediaManagerSyncStats $stats,
        array                 &$syncedTitleIds,
        array                 &$unansweredTitleIds,
        WorkProgressListener  $progress,
        int                   &$processed,
        int                   $total,
        bool                  $restrictToRequestedTitles,
        array                 &$writtenConnectionIds,
        ?MediaManagerPassTiming $timing = null,
    ): array {
        /** @var array<int, array<int, MediaTitleRow>> $titlesByArtistId artist id to the titles nominated under it, by title id */
        $titlesByArtistId = [];
        /** @var array<int, bool> $nominatedByStoredArtist title id to whether its stored artist nominated it */
        $nominatedByStoredArtist = [];
        foreach ($titles as $titleRow) {
            $artistId = self::storedArtistId($titleRow, $context);
            if ($artistId > 0) {
                $titlesByArtistId[$artistId][$titleRow['id']] = $titleRow;
                $nominatedByStoredArtist[$titleRow['id']] = true;
            }
        }

        if (count($nominatedByStoredArtist) < count($titles)) {
            $imports = $this->historyLookup->recentImports($context);
            $pathMapper = $this->pathMapperFor($context);
            foreach ($imports->isEmpty() ? [] : $titles as $titleRow) {
                $artistId = $imports->soleItemUnder($pathMapper->toRemoteCandidates($titleRow['title_path']));
                if ($artistId > 0) {
                    $titlesByArtistId[$artistId][$titleRow['id']] = $titleRow;
                    $nominatedByStoredArtist[$titleRow['id']] ??= false;
                }
            }
        }
        if ($titlesByArtistId === []) {
            return $titles;
        }

        /** @var array<int, array{artist: array<string, mixed>, titles: list<MediaTitleRow>}> $artists */
        $artists = [];
        /** @var array<int, MediaTitleRow> $placed */
        $placed = [];
        foreach ($titlesByArtistId as $artistId => $artistTitles) {
            $read = $this->servarrItemClient->findItem($context, $artistId)->log($this->resultHandler, __METHOD__);
            if (!$read->isSuccess()) {
                continue;
            }
            $artists[$artistId] = ['artist' => $read->getValue(), 'titles' => array_values($artistTitles)];
            $placed += $artistTitles;
        }
        if ($artists === []) {
            return $titles;
        }

        $walkFailuresBefore = $this->fetchFailures->count();
        $walked = 0;
        $this->syncLidarrArtists(
            $context,
            array_values($placed),
            $stats,
            $syncedTitleIds,
            new NullWorkProgress(),
            $walked,
            count($placed),
            $restrictToRequestedTitles,
            writtenConnectionIds: $writtenConnectionIds,
            knownArtists: $artists,
            timing: $timing,
        );
        $walkFailed = $this->fetchFailures->count() !== $walkFailuresBefore;

        $left = [];
        $foundByStoredArtist = 0;
        $foundInHistory = 0;
        foreach ($titles as $titleRow) {
            if (!isset($syncedTitleIds[$titleRow['id']])) {
                $left[] = $titleRow;
                continue;
            }
            if ($nominatedByStoredArtist[$titleRow['id']] ?? false) {
                $foundByStoredArtist++;
            } else {
                $foundInHistory++;
            }
            $processed++;
            if ($walkFailed) {
                $unansweredTitleIds[$titleRow['id']] = true;
            }
        }
        $progress->advance($processed, $total, 'Lidarr albums found under their known artists');
        $this->logger->verbose(self::knownArtistSentence(
            self::connectionName($context),
            $foundByStoredArtist,
            $foundInHistory,
            count($artists),
            count($left),
        ), LogCategory::forClass(self::class));

        return $left;
    }

    /**
     * The Lidarr artist id an earlier read of the title's own connection stored, or 0. As with
     * {@see storedRemoteId()}, an id another connection stored names an artist on that server.
     *
     * @param MediaTitleRow $titleRow
     */
    private static function storedArtistId(array $titleRow, ServarrContext $context): int
    {
        $artistId = (int) ($titleRow['artist_remote_id'] ?? 0);
        $connectionId = $context->getDbId();

        return $connectionId !== null && $artistId > 0 && $titleRow['connection_id'] === $connectionId ? $artistId : 0;
    }

    /**
     * The verbose line that says how many album titles their known artists placed, by which
     * way each artist was known, and whether the artist list was still needed.
     */
    private static function knownArtistSentence(string $connectionName, int $byStoredArtist, int $inHistory, int $artists, int $left): string
    {
        if ($byStoredArtist + $inHistory === 0) {
            $pronoun = $left === 1 ? 'it' : 'them';
            return sprintf(
                'The %s known for %s of %s did not hold %s, so the artist list is downloaded for %s.',
                CountFormatter::withNoun($artists, 'artist', 'artists'),
                CountFormatter::withNoun($left, 'album title', 'album titles'),
                $connectionName,
                $pronoun,
                $pronoun,
            );
        }
        $ways = [];
        if ($byStoredArtist > 0) {
            $ways[] = $byStoredArtist . ' by the artist an earlier read stored for the album';
        }
        if ($inHistory > 0) {
            $ways[] = $inHistory . ' by the artist named in its history';
        }

        return sprintf(
            'Found %s of %s under %s%s, %s.',
            CountFormatter::withNoun($byStoredArtist + $inHistory, 'album title', 'album titles'),
            $connectionName,
            CountFormatter::withNoun($artists, 'artist', 'artists'),
            $ways === [] ? '' : ', ' . implode(' and ', $ways),
            $left === 0
                ? 'so the artist list was not downloaded'
                : 'and the artist list is downloaded for the other ' . CountFormatter::withNoun($left, 'album title', 'album titles'),
        );
    }

    /**
     * Fetches every episode from Sonarr for the given series and upserts them into the
     * mediamanager_entries satellite, creating the canonical volume and entry ordinals when they
     * do not exist.
     *
     * Creating them is the point. An unaired or not-yet-downloaded episode has no file and
     * therefore no entry, and without one the Entries Missing and Completion columns have
     * nothing to subtract from. {@see MediaManagerSatelliteRepository::upsertEpisode()} says why this
     * is scoped to Sonarr.
     *
     * An episode Sonarr lists no longer keeps its row and loses the record of its file, because
     * TheTVDB can give an episode another number, and Sonarr then has the file on the new one.
     *
     * The videos a scan found named in absolute numbers before these episodes carried them join them
     * once they are written, see {@see AbsoluteEpisodeLinks}.
     */
    private function syncEpisodes(ServarrContext $context, int $mediaTitleId, int $servarrSeriesId, MediaManagerSyncStats $stats): void
    {
        $connectionId = $context->getDbId();
        if ($connectionId === null || $connectionId < 1) {
            return;
        }

        $episodes = $this->sonarrEpisodeClient->getEpisodes($context, $servarrSeriesId);
        if ($episodes === []) {
            return;
        }
        $now = DbClock::now();

        // One transaction for the whole series' episodes, so the commit count is one rather
        // than one per episode.
        $this->mediaWriteTransaction->run(function () use ($episodes, $mediaTitleId, $connectionId, $now, $stats): bool {
            foreach ($episodes as $ep) {
                /** @var ServarrEpisodeItem $ep */
                $absoluteNumber = isset($ep['absoluteEpisodeNumber']) && (int) $ep['absoluteEpisodeNumber'] > 0
                    ? (int) $ep['absoluteEpisodeNumber']
                    : null;
                $stats->changedRows()->entry($this->mediaManagerSatelliteRepository->upsertEpisode($mediaTitleId, $connectionId, [
                    'remote_id' => (int) ($ep['id'] ?? 0) ?: null,
                    'season'             => isset($ep['seasonNumber']) ? (int) $ep['seasonNumber'] : null,
                    'episode'            => isset($ep['episodeNumber']) ? (int) $ep['episodeNumber'] : null,
                    'name'               => ($ep['title'] ?? '') !== '' ? (string) $ep['title'] : null,
                    // Sonarr reports whole minutes and this stores seconds.
                    'duration'           => Cast::toInt($ep['runtime'] ?? null) > 0 ? Cast::toFloat($ep['runtime'] ?? null) * 60.0 : null,
                    // The broadcast day in the network's own calendar, which TheTVDB and the
                    // media servers show. `airDateUtc` is an instant whose UTC day is often the
                    // day before or after.
                    'air_date'           => ($ep['airDate'] ?? '') !== '' ? (string) $ep['airDate'] : null,
                    'monitored'          => isset($ep['monitored']) ? (bool) $ep['monitored'] : null,
                    'absolute_number'    => $absoluteNumber,
                    'summary'            => ($ep['overview'] ?? '') !== '' ? (string) $ep['overview'] : null,
                    // The record of the file Sonarr has on the episode, 0 where it has none, which
                    // places a file Sonarr manages on the episode Sonarr links it to.
                    'remote_file_id'     => Cast::toInt($ep['episodeFileId'] ?? null),
                ], $now, true));
            }
            $dropped = $this->mediaManagerSatelliteRepository->dropFileRecordsExcept($mediaTitleId, $connectionId, array_values(array_filter(array_map(
                static fn(array $ep): string => isset($ep['seasonNumber'], $ep['episodeNumber']) ? Cast::toInt($ep['seasonNumber']) . ':' . Cast::toInt($ep['episodeNumber']) : '',
                $episodes,
            ))), $now);
            if ($dropped->isFailure()) {
                $this->resultHandler->log($dropped, __METHOD__);

                return false;
            }
            foreach ($dropped->getValue() as $entryId) {
                $stats->changedRows()->entry($entryId);
            }
            $linked = $this->absoluteLinks->linkTitle($mediaTitleId, $now);
            if ($linked->isFailure()) {
                $this->resultHandler->log($linked, __METHOD__);

                return false;
            }
            foreach ($linked->getValue() as $entryId) {
                $stats->changedRows()->entry($entryId);
            }
            return true;
        });
    }

    /**
     * Upserts the mediamanager_volumes satellite from the Sonarr series payload's `seasons[]`,
     * with each season's `monitored` flag, its number, and three figures of its `statistics`,
     * creating the canonical media_volumes row when the season has none yet. The series payload
     * carries all of it, so no read is added.
     *
     * Sonarr-only, as its caller is. {@see syncEpisodes()} runs first and has created a
     * volume for every season that has episodes, so this adds the season Sonarr lists with no
     * episode records, an announced but empty season, which otherwise has nothing to hang its
     * `monitored` flag on.
     *
     * @param ServarrApiItem $apiItem
     */
    private function syncSeasons(ServarrContext $context, int $mediaTitleId, array $apiItem, MediaManagerSyncStats $stats): void
    {
        $connectionId = $context->getDbId();
        if ($connectionId === null || $connectionId < 1) {
            return;
        }
        $seasons = $apiItem['seasons'] ?? null;
        if (!is_array($seasons)) {
            return;
        }
        $now = DbClock::now();
        $this->mediaWriteTransaction->run(function () use ($seasons, $mediaTitleId, $connectionId, $now, $stats): bool {
            foreach ($seasons as $season) {
                if (!is_array($season) || !isset($season['seasonNumber'])) {
                    continue;
                }
                $volumeId = $this->mediaManagerSatelliteRepository->findOrCreateVolumeId(
                    $mediaTitleId,
                    (int) $season['seasonNumber'],
                    $now,
                );
                if ($volumeId < 1) {
                    continue;
                }
                $statistics = is_array($season['statistics'] ?? null) ? $season['statistics'] : [];
                $written = $this->mediaManagerSatelliteRepository->upsertVolume(
                    $volumeId,
                    $connectionId,
                    isset($season['monitored']) ? (bool) $season['monitored'] : null,
                    $now,
                    [
                        'volume_number'       => (int) $season['seasonNumber'],
                        'episode_file_count'  => Cast::toIntOrNull($statistics['episodeFileCount'] ?? null),
                        'total_episode_count' => Cast::toIntOrNull($statistics['totalEpisodeCount'] ?? null),
                        'size_on_disk'        => Cast::toIntOrNull($statistics['sizeOnDisk'] ?? null),
                    ],
                );
                if ($written) {
                    $stats->changedRows()->volume($volumeId);
                }
            }
            return true;
        });
    }

    /**
     * Looks a local title path up in a bulk catalog keyed by the service's paths.
     *
     * The translation runs on the one path being asked about rather than on the catalog. A
     * full Radarr pull is tens of thousands of items, 38,000 on the production server, and
     * re-keying that into local paths builds a second index over the whole library to answer
     * one question per title. Mapping the question costs one pass over the rules.
     *
     * Without it the bulk map is pure cost on a mapped setup: the local title path can never
     * equal a remote key, so every title falls through to a per-title lookup call, 1019 of
     * them in the measured pass, after paying for the bulk pull.
     *
     * @return array<string, mixed>|null
     */
    private function findInBulkMap(ServarrCatalog $bulkMap, ServarrContext $context, string $titlePath): ?array
    {
        foreach ($this->pathMapperFor($context)->toRemoteCandidates($titlePath) as $candidate) {
            $item = $bulkMap->get(PathNormalizer::servicePathKey($candidate));
            if ($item !== null) {
                return $item;
            }
        }

        return null;
    }

    /**
     * Whether a title the service holds only in another spelling leaves the item to a title
     * that stands at the service's own spelling.
     *
     * The path keys compose to NFC, so on Linux and Windows a folder copied from a Mac in
     * decomposed form matches the series Sonarr holds at the composed folder beside it. Both
     * titles would carry one series id, and removing the copy from Sonarr would remove the
     * series. The title at the exact spelling keeps the item, and the other goes unmatched.
     *
     * @param array<string, mixed> $apiItem
     */
    private function yieldsToTitleAtServiceSpelling(ServarrContext $context, array $apiItem, string $titlePath): bool
    {
        $servicePath = Cast::toString($apiItem['path'] ?? '');
        if ($servicePath === '') {
            return false;
        }
        $spellings = $this->titlePathFor($context)->otherSpellingsOf($servicePath, $titlePath);
        if ($spellings === []) {
            return false;
        }

        $held = $this->mediaManagerSatelliteRepository->holdsTitleAmongPaths($spellings);
        $this->resultHandler->log($held, __METHOD__);
        if (!$held->isSuccess() || $held->getValue() !== true) {
            return false;
        }

        $this->logger->debug(sprintf(
            '%s holds %s at %s, where another title stands, so this title in another spelling stays unmatched.',
            self::connectionName($context),
            Cast::toString($apiItem['title'] ?? ''),
            LogText::path($servicePath),
        ), LogCategory::forClass(self::class));

        return true;
    }

    /**
     * The external-id fallback, refused for an item the service holds at another path.
     *
     * The id comes from the title's own folder name, `{tvdb-N}` or `{tmdb-N}`, and the service
     * answers with whatever item carries it, which need not be an item it holds under this
     * folder. A Sonarr pointed at one root adopted a title in another library that merely
     * carries the same tag, and the lab measured the same shape on the Plex side, where two
     * shows both bound to a family Plex has never scanned.
     *
     * The answer itself says where the service holds the item, so it is the answer this checks.
     * {@see ServarrTitlePath::serviceHoldsTitleAt()} requires the item's own path to translate to this title
     * path, which is the same statement the bulk path match makes, reached by the id rather
     * than by the path. A series or movie the service does not hold and only finds in its
     * metadata service is no item of its, as {@see ServarrLookupClient::getCatalogItem()} says,
     * so its title goes on to the catalog, as a title without an id in its folder name does.
     *
     * The path-mapping test above is unchanged and still refuses a title outside the
     * connection's mapped roots before any call is made.
     *
     * The record is the library's own where the client can ask for it, so a Sonarr series
     * read here carries its alternate titles; see {@see ServarrLookupClient::getCatalogItem()}.
     *
     * A Radarr that cannot reach TMDB answers each lookup by TMDB ID with an error after about
     * five seconds, which on lab guest 649 on 2026-11-30 cost a first scan 11 minutes over 112
     * movies, so the first lookup a connection does not answer turns its lookups off for the rest
     * of the pass, and the log says so once. The other titles go straight to the history and the
     * catalog, which answer without TMDB, and `$skipped` tells the caller that a title was not
     * asked, so one that neither of those finds stays owed rather than recorded as unmatched.
     *
     * @param array<string, int> $unansweredLookups counts each lookup the service did not answer, by connection
     * @param array<string, true> $lookupsOff the connections this pass asks no more lookups, by name
     * @param bool $skipped set to true when the lookup was not asked because its connection's lookups are off
     * @return array<string, mixed>|null
     */
    private function lookupByExternalId(ServarrContext $context, string $titlePath, array &$unansweredLookups, array &$lookupsOff, bool &$skipped): ?array
    {
        $skipped = false;
        $externalId = $this->servarrContextProcessor->extractExternalId($titlePath, $context->getIdType());
        if ($externalId === null) {
            return null;
        }
        $name = self::connectionLabel($context);
        if (isset($lookupsOff[$name])) {
            $skipped = true;
            return null;
        }

        if (!$this->pathMapperFor($context)->coversLocalPath($titlePath)) {
            $this->logger->debug(
                'External ID ' . $externalId . ' found in a path this connection does not map, treating as unmatched: '
                . LogText::name(basename($titlePath)),
                LogCategory::forClass(self::class),
            );
            return null;
        }

        $failuresBefore = $this->fetchFailures->count();
        $apiItem = $this->servarrLookupClient->getCatalogItem($context, $externalId, LogLevel::Notice);
        if ($apiItem === null) {
            if ($this->fetchFailures->count() !== $failuresBefore) {
                $unansweredLookups[$name] = ($unansweredLookups[$name] ?? 0) + 1;
                $lookupsOff[$name] = true;
                $idLabel = ServarrLookupClient::idLabel($context->getIdType());
                $this->logger->notice(sprintf(
                    '%s did not answer a lookup by %s ID, so this pass asks it no more lookups by %s ID and looks for the other %s in its history and its catalog.',
                    LogText::name($name),
                    LogText::name($idLabel),
                    LogText::name($idLabel),
                    self::pluralEntity($context),
                ), LogCategory::forClass(self::class));
            }

            return null;
        }

        $servicePath = Cast::toString($apiItem['path'] ?? '');
        if ($servicePath === '' || !$this->titlePathFor($context)->serviceHoldsTitleAt($servicePath, $titlePath)) {
            $this->logger->debug(
                'External ID ' . $externalId . ' names an item this connection holds at ' . ($servicePath !== '' ? LogText::path($servicePath) : 'no folder')
                . ', not at this title, treating as unmatched: ' . LogText::name(basename($titlePath)),
                LogCategory::forClass(self::class),
            );
            return null;
        }

        $this->logger->debug('External ID fallback match for: ' . LogText::name(basename($titlePath)), LogCategory::forClass(self::class));

        return $apiItem;
    }

    /**
     * The item the connection's recent history names under this title's folder, read by its id,
     * or null when the history names no item there, names more than one, or names one the
     * service no longer holds at this folder.
     *
     * The id comes from the record of the import that wrote the title's files, which
     * {@see ServarrHistoryImports} indexes by every folder above each file. The item is read
     * again by its id, so it is the record the service holds now, and it is believed only
     * when its own path translates to this title, the test {@see lookupByExternalId()} makes
     * of an id taken from a folder name. A series moved since its import, or deleted and added
     * again under another id, is therefore left to the catalog, which the caller downloads.
     *
     * @return array<string, mixed>|null
     */
    private function lookupInHistory(ServarrHistoryImports $imports, ServarrContext $context, string $titlePath): ?array
    {
        $itemId = $imports->soleItemUnder($this->pathMapperFor($context)->toRemoteCandidates($titlePath));
        if ($itemId < 1) {
            return null;
        }

        $read = $this->servarrItemClient->findItem($context, $itemId)->log($this->resultHandler, __METHOD__);
        if (!$read->isSuccess()) {
            return null;
        }
        $apiItem = $read->getValue();
        $servicePath = Cast::toString($apiItem['path'] ?? '');
        if ($servicePath === '' || !$this->titlePathFor($context)->serviceHoldsTitleAt($servicePath, $titlePath)) {
            $this->logger->debug(
                'The history names ' . LogText::name($context->getEntityLabel()) . ' ' . $itemId . ' under ' . LogText::name(basename($titlePath))
                . ', which the service now holds at ' . ($servicePath !== '' ? LogText::path($servicePath) : 'no folder') . ', so the catalog decides.',
                LogCategory::forClass(self::class),
            );
            return null;
        }

        $this->logger->debug('History match for: ' . LogText::name(basename($titlePath)), LogCategory::forClass(self::class));

        return $apiItem;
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

    /**
     * Reads GET /customformat once per connection, upserts id, name and the rename flag, and
     * prunes the ids the connection no longer lists.
     *
     * A failure is logged and the file walk still runs. Stored flags keep their last value.
     * The file-embedded arrays that follow omit the flag so they cannot reset it to 0.
     */
    private function syncCustomFormatCatalog(ServarrContext $context, MediaManagerSyncStats $stats): void
    {
        $connectionId = $context->getDbId() ?? 0;
        if ($connectionId < 1) {
            return;
        }

        $listed = $this->customFormatClient->list($context)->log($this->resultHandler, __METHOD__);
        if ($listed->isFailure()) {
            return;
        }

        $payload = [];
        foreach ($listed->getValue() as $format) {
            $id = Cast::toInt($format['id'] ?? 0);
            $name = trim(Cast::toString($format['name'] ?? ''));
            if ($id <= 0 || $name === '') {
                continue;
            }
            $payload[] = [
                'id' => $id,
                'name' => $name,
                'include_when_renaming' => Cast::toBool($format['includeCustomFormatWhenRenaming'] ?? false) ? 1 : 0,
            ];
        }
        $held = $this->mediaManagerSatelliteRepository->customFormatNames($connectionId);
        // The catalog answered in full, so an id it left out is gone from this connection.
        // Copies made for a second connection of the same type are pruned here too.
        $written = $this->mediaWriteTransaction->run(function () use ($connectionId, $payload): bool {
            $this->mediaManagerSatelliteRepository->upsertServarrCustomFormats($connectionId, $payload);
            $this->mediaManagerSatelliteRepository->pruneServarrCustomFormats(
                $connectionId,
                array_map(static fn(array $format): int => $format['id'], $payload),
            );
            return true;
        });
        if ($written === true) {
            $stats->recordRenamedCustomFormats($connectionId, self::renamedIds($held, $payload, 'name'));
        }
    }

    /**
     * Syncs fetched file rows or reads them from the manager, matching files by mapped paths.
     *
     * A file row that changed is recorded in `$stats` and marks its title updated. The title is
     * `$titleIdByRemoteFileId` for the record's remote id, else `$mediaTitleId`.
     *
     * @param array<int, array<string, mixed>>|null $filePayload Lidarr rows already fetched for this artist.
     * @param array<int, int> $titleIdByRemoteFileId remote file id to media_title_id, for Lidarr's artist-wide files.
     * @param list<int> $spellingTitleIds the titles a letter-case lookup searches, the artist's for Lidarr, else the record's own.
     * @param array<string, TitleFileSpellings> $spellings title files the caller already read for that lookup.
     * @return array{files: list<int>, records: list<string>, whole: bool}|null The media file ids of the
     *         files the service listed and the ids of every file record it listed, or null when the read
     *         or the write failed. `whole` is false when a file record was not looked up, as an excluded
     *         one is not, so the list may lack a file. A record Tabularr has no live file at the path of, as one Sonarr
     *         renamed or moved since the last library scan, is among the records, so the file row it
     *         has under its old path stays.
     */
    private function syncFiles(
        ServarrContext   $context,
        int              $servarrItemId,
        MediaManagerSyncStats $stats,
        ?array           $filePayload = null,
        int              $mediaTitleId = 0,
        array            $titleIdByRemoteFileId = [],
        array            $spellingTitleIds = [],
        array            $spellings = [],
    ): ?array {
        $failuresBefore = $this->fetchFailures->count();
        $files = $filePayload === null
            ? $this->servarrFilesClient->getFiles($context, $servarrItemId)
            : $this->servarrFilesClient->hydrateFiles($context, $filePayload);
        if ($this->fetchFailures->count() !== $failuresBefore) {
            return null;
        }
        $records = array_values(array_unique(array_map(static fn(ServarrApiFile $file): string => (string) $file->id, $files)));
        if ($files === []) {
            return ['files' => [], 'records' => [], 'whole' => true];
        }

        // Collect and bulk-upsert the custom format definitions.
        $customFormatsToUpsert = [];
        foreach ($files as $file) {
            foreach ($file->customFormats as $cf) {
                $cfId = (int) ($cf['id'] ?? 0);
                $cfName = (string) ($cf['name'] ?? '');
                if ($cfId > 0 && $cfName !== '') {
                    $customFormatsToUpsert[$cfId] = ['id' => $cfId, 'name' => $cfName];
                }
            }
        }
        // Targets are resolved and payloads built, reading only, before the write
        // transaction.
        $pathMapper = $this->pathMapperFor($context);
        $now = DbClock::now();
        /** @var list<array{id: int, size: int, title_id: int, data: array<string, mixed>}> $fileWrites */
        $fileWrites = [];
        $whole = true;
        foreach ($files as $file) {
            $filePath = $file->path;
            if ($filePath === '') {
                continue;
            }

            // The service's own path, translated into every local path it could name here.
            // Computed before the exclusion test, because that test is written against local
            // paths, and matching an exclusion rule against the remote path asks the question
            // in the wrong vocabulary, so a mapped setup answers not-excluded to every rule
            // the user wrote.
            $mapped = $pathMapper->localCandidatesOf($filePath)->log($this->resultHandler, __METHOD__);
            if ($mapped->isFailure()) {
                $whole = false;
                continue;
            }
            $localCandidates = $mapped->getValue();

            // Tier B, meaning index but never enrich, is checked before the lookup rather
            // than after, because the point is that this file gets no mediamanager_files row and
            // asking the database for its id first buys a query to throw away.
            $suppressedPath = null;
            foreach ($localCandidates as $candidate) {
                if ($this->exclusionPolicyFactory->current()->suppressesEnrichment($candidate)) {
                    $suppressedPath = $candidate;
                    break;
                }
            }
            if ($suppressedPath !== null) {
                $this->logger->debug('Enrichment suppressed by library exclusion rule: ' . LogText::path($suppressedPath), LogCategory::forClass(self::class));
                // The file is never looked up, so the list of listed files may lack a file that has a row.
                $whole = false;
                continue;
            }

            $stats->incrementFilesFetched();
            $result = $this->mediaManagerSatelliteRepository->findMediaFileIdAmongPaths($localCandidates);
            $whole = $whole && $result->isSuccess();
            $mediaFileId = $result->isSuccess() ? $result->getValue() : 0;
            // Before the retired-file test, because a retired row at the old spelling would
            // otherwise mark the live file under the new spelling as stale.
            if ($mediaFileId === 0 && $result->isSuccess()) {
                $titleIds = $spellingTitleIds !== [] ? $spellingTitleIds : [$titleIdByRemoteFileId[$file->id] ?? $mediaTitleId];
                $spelled = $this->findFileBySpelling($filePath, $localCandidates, $titleIds, $spellings);
                $mediaFileId = $spelled['media_file_id'] ?? 0;
            }
            if ($mediaFileId === 0 && $result->isSuccess() && $this->namesRetiredFile($localCandidates)) {
                $stats->incrementFilesStale();
                $this->logger->debug(
                    'File record ' . LogText::path($filePath) . ' names a file Tabularr indexed and saw leave. The media manager updates it at its next rescan.',
                    LogCategory::forClass(self::class),
                );
                continue;
            }
            if ($mediaFileId === 0) {
                // Both halves of the question, because the answer is usually a path mapping
                // that is missing or wrong and the remote path alone does not show that: it
                // looks reasonable, and so does the library.
                $this->logger->debug(sprintf(
                    'No media_file match for %s — looked for %s.',
                    LogText::path($filePath),
                    implode(', ', $localCandidates),
                ), LogCategory::forClass(self::class));
                continue;
            }

            // Only the language names are stored.
            $languageNames = [];
            foreach ($file->languages as $lang) {
                $name = (string) ($lang['name'] ?? '');
                if ($name !== '') {
                    $languageNames[] = $name;
                }
            }

            // Only the custom format ids are stored.
            $customFormatIds = [];
            foreach ($file->customFormats as $cf) {
                $cfId = (int) ($cf['id'] ?? 0);
                if ($cfId > 0) {
                    $customFormatIds[] = $cfId;
                }
            }

            $fileWrites[] = ['id' => $mediaFileId, 'size' => $file->size, 'title_id' => $titleIdByRemoteFileId[$file->id] ?? $mediaTitleId, 'data' => [
                'remote_file_id'         => (string) $file->id,
                'remote_added_at'        => $this->normalizeProviderInstant(
                    $file->dateAdded ?: null,
                    'mediamanager_files.remote_added_at',
                ),
                'languages'              => $languageNames,
                'custom_formats'         => $customFormatIds,
                'custom_format_score'    => $file->customFormatScore,
                'quality_cutoff_not_met' => $file->qualityCutoffNotMet,
                ...ServarrFileReleaseMapper::map($file),
            ]];
        }

        $fileWrites = $this->withoutRecordsOfOtherFiles($context, $fileWrites);
        if ($fileWrites === null) {
            return null;
        }
        $listed = ['files' => array_values(array_unique(array_column($fileWrites, 'id'))), 'records' => $records, 'whole' => $whole];
        if ($customFormatsToUpsert === [] && $fileWrites === []) {
            return $listed;
        }

        $connectionId = $context->getDbId() ?? 0;
        if ($connectionId < 1) {
            return null;
        }

        // One transaction for this title's custom-format definitions and all its
        // mediamanager_files rows. A retried transaction starts its change list again.
        /** @var array<int, int> $changedFiles media_file_id to the media_title_id it is counted under */
        $changedFiles = [];
        $written = $this->mediaWriteTransaction->run(function () use ($connectionId, $customFormatsToUpsert, $fileWrites, $now, &$changedFiles): bool {
            $changedFiles = [];
            if ($customFormatsToUpsert !== []) {
                $this->mediaManagerSatelliteRepository->upsertServarrCustomFormats(
                    $connectionId,
                    array_values($customFormatsToUpsert),
                );
            }
            foreach ($fileWrites as $fileWrite) {
                if ($this->mediaManagerSatelliteRepository->upsertFile($fileWrite['id'], $connectionId, $fileWrite['data'], $now)) {
                    $changedFiles[$fileWrite['id']] = $fileWrite['title_id'];
                }
            }
            return true;
        });
        if ($written !== true) {
            $this->logger->error(
                'File metadata write failed for connection ' . $connectionId . '. No files are recorded as upserted.',
                LogCategory::forClass(self::class),
            );
            $stats->incrementFailed();
            return null;
        }

        // Stats are recorded after the commit, so a retry on a locked database cannot
        // double-count.
        foreach ($fileWrites as $fileWrite) {
            $stats->recordUpsertedFile($fileWrite['id']);
        }
        foreach ($changedFiles as $changedFileId => $changedTitleId) {
            $stats->recordChangedFile($changedFileId, $changedTitleId);
        }
        foreach ($fileWrites as $fileWrite) {
            if ($stats->carriesRenamedCustomFormat($connectionId, Cast::toPositiveIntList($fileWrite['data']['custom_formats'] ?? null))) {
                $stats->changedRows()->file($fileWrite['id']);
            }
        }

        return $listed;
    }

    /**
     * Leaves out the files whose path Sonarr still lists for the file that was there before a rename
     * outside Sonarr, see {@see SonarrFilePlacer::withAnotherFilesRecord()}, so nothing takes that
     * record for theirs until Sonarr has read the folder again. Null when the database did not say which
     * files those are, so no file is put on an episode by a record that may be another file's.
     *
     * @param list<array{id: int, size: int, title_id: int, data: array<string, mixed>}> $fileWrites
     * @return list<array{id: int, size: int, title_id: int, data: array<string, mixed>}>|null
     */
    private function withoutRecordsOfOtherFiles(ServarrContext $context, array $fileWrites): ?array
    {
        $others = $context->isSonarr() ? $this->filePlacer->withAnotherFilesRecord(array_column($fileWrites, 'size', 'id'))->log($this->resultHandler, __METHOD__) : null;
        if ($others?->isFailure() === true) {
            return null;
        }
        if ($others === null || $others->getValue() === []) {
            return $fileWrites;
        }
        $this->logger->verbose(sprintf(
            'Sonarr has not read %s since a rename outside Sonarr, so each goes by its own name until then.',
            CountFormatter::withNoun(count($others->getValue()), 'file', 'files'),
        ), LogCategory::forClass(self::class));

        return array_values(array_filter($fileWrites, static fn(array $write): bool => !in_array($write['id'], $others->getValue(), true)));
    }

    /**
     * Puts the files this read of Sonarr found on the episodes Sonarr has them on, {@see SonarrFilePlacer},
     * and records what moved, so the merge after the sync matches the series again.
     *
     * @param list<int> $fileIds
     */
    private function placeFiles(int $mediaTitleId, string $titlePath, array $fileIds, MediaManagerSyncStats $stats): void
    {
        $placed = $this->filePlacer->place($mediaTitleId, $titlePath, $fileIds)->log($this->resultHandler, __METHOD__);
        if ($placed->isFailure()) {
            return;
        }
        foreach ($placed->getValue()['files'] as $fileId) {
            $stats->recordChangedFile($fileId, $mediaTitleId);
        }
        foreach ($placed->getValue()['entries'] as $entryId) {
            $stats->changedRows()->entry($entryId);
        }
    }

    /**
     * Deletes the file rows of a series that Sonarr no longer lists, after a read of the series
     * whole, so a file whose record Sonarr dropped while the file stays on disk is one Sonarr does
     * not manage again: its own file name is its evidence, and Choose Episodes offers it. A row whose
     * file record Sonarr still lists stays, whatever path Sonarr gives it, because Sonarr keeps a
     * record's ID when it renames or moves the file and the library scan sees the new path later.
     * Each file counts as changed, so the merge after the sync matches the series again. Only the
     * `mediamanager_files` rows go.
     *
     * @param array{files: list<int>, records: list<string>, whole: bool} $listed The media file ids of the files Sonarr
     *        listed and the ids of every file record it listed.
     * @param string $folderName The series folder's name, for the log.
     */
    private function dropFilesNoLongerListed(int $mediaTitleId, int $connectionId, array $listed, MediaManagerSyncStats $stats, string $folderName): void
    {
        $dropped = null;
        $written = $this->mediaWriteTransaction->run(function () use ($mediaTitleId, $connectionId, $listed, &$dropped): bool {
            $dropped = $this->mediaManagerSatelliteRepository->deleteFileRowsOfTitleExcept($mediaTitleId, $connectionId, $listed['files'], $listed['records'])->log($this->resultHandler, __METHOD__);

            return $dropped->isSuccess();
        });
        if ($written !== true || $dropped === null || $dropped->isFailure()) {
            return;
        }
        foreach ($dropped->getValue() as $fileId) {
            $stats->recordChangedFile($fileId, $mediaTitleId);
        }
        if ($dropped->getValue() !== []) {
            $one = count($dropped->getValue()) === 1;
            $this->logger->info(sprintf(
                'Sonarr no longer lists %s in %s, so Tabularr no longer counts %s.',
                CountFormatter::withNoun(count($dropped->getValue()), 'file', 'files'),
                LogText::name($folderName),
                $one ? 'it as a file Sonarr manages' : 'them as files Sonarr manages',
            ), LogCategory::forClass(self::class));
        }
    }

    /**
     * Whether the row for this title and connection already holds `$data` and its freshness
     * stamp. A failed read answers false, so the title counts as changed rather than hiding one.
     *
     * @param MediaManagerTitleData $data
     */
    private function holdsTitleRow(int $mediaTitleId, int $connectionId, array $data): bool
    {
        if ($mediaTitleId < 1 || $connectionId < 1) {
            return false;
        }
        $held = $this->servarrTitleRepository->holdsTitle($mediaTitleId, $connectionId, $data);
        $this->resultHandler->log($held, __METHOD__);

        return $held->isSuccess() && $held->getValue() === true;
    }

    /**
     * Whether a path a file record maps to is a file this app indexed and has since seen leave.
     *
     * Such a record is stale rather than mismapped. The mapping found the place the app
     * indexed, the file moved, was renamed or was removed there, and the media manager has
     * not rescanned the title since. A failed read answers false, so the record counts toward
     * the path mapping warning.
     *
     * @param list<string> $localCandidates
     */
    private function namesRetiredFile(array $localCandidates): bool
    {
        $retired = $this->mediaManagerSatelliteRepository->holdsRetiredFileAmongPaths($localCandidates);
        $this->resultHandler->log($retired, __METHOD__);

        return $retired->isSuccess() && $retired->getValue() === true;
    }

    /**
     * The live file of the given titles that a file record names in another letter case or
     * another Unicode form, for a record whose exact path matched nothing.
     *
     * Another letter case names the file only on a case-insensitive host. Another Unicode
     * form names it on every host, because a service builds a series folder from its composed
     * title while the disk may hold it decomposed. `$spellings` keeps each title set's files
     * for the rest of one sync call.
     *
     * @param list<string> $localCandidates
     * @param list<int> $titleIds
     * @param array<string, TitleFileSpellings> $spellings
     * @return array{media_file_id: int, media_title_id: int, file_path: string}|null
     */
    private function findFileBySpelling(string $remotePath, array $localCandidates, array $titleIds, array &$spellings): ?array
    {
        $titleIds = array_values(array_filter($titleIds, static fn(int $id): bool => $id > 0));
        if ($titleIds === []) {
            return null;
        }

        $setKey = implode(',', $titleIds);
        if (!isset($spellings[$setKey])) {
            $files = $this->mediaManagerSatelliteRepository->liveFilesOfTitles($titleIds);
            $this->resultHandler->log($files, __METHOD__);
            $spellings[$setKey] = TitleFileSpellings::fromFiles($files->isSuccess() ? $files->getValue() : [], $this->hostPlatform);
        }

        $found = $spellings[$setKey]->find($localCandidates);
        if ($found !== null) {
            $this->logger->debug(
                'File record ' . LogText::path($remotePath) . ' matches ' . LogText::path($found['file_path']) . ' in another spelling.',
                LogCategory::forClass(self::class),
            );
        }

        return $found;
    }

    /**
     * The media_title_id each Lidarr track file is counted under, through its album.
     *
     * @param array<int|string, mixed> $trackFiles Lidarr track files keyed by their id.
     * @param array<int, int> $albumToTitleId
     * @return array<int, int>
     */
    private function titleIdsByTrackFile(array $trackFiles, array $albumToTitleId): array
    {
        $titleIds = [];
        foreach ($trackFiles as $trackFile) {
            if (!is_array($trackFile)) {
                continue;
            }
            $titleId = $albumToTitleId[Cast::toInt($trackFile['albumId'] ?? 0)] ?? 0;
            $fileId = Cast::toInt($trackFile['id'] ?? 0);
            if ($titleId > 0 && $fileId > 0) {
                $titleIds[$fileId] = $titleId;
            }
        }

        return $titleIds;
    }

    /**
     * An artist's track files whose album reaches one of the given titles.
     *
     * A first fill writes the rows of the titles it was handed. One artist can hold 17,000 track
     * files, and the rows of its other albums were filled by the scans that found them.
     *
     * @param array<int, array<string, mixed>> $trackFiles Lidarr track files keyed by their id.
     * @param array<int, array<int, int>> $albumTitleFiles albumId to media_title_id to its track file count
     * @param array<int, true> $titleIds
     * @return array<int, array<string, mixed>>
     */
    private static function trackFilesOfTitles(array $trackFiles, array $albumTitleFiles, array $titleIds): array
    {
        $albums = array_filter($albumTitleFiles, static fn(array $files): bool => array_intersect_key($files, $titleIds) !== []);

        return array_filter(
            $trackFiles,
            static fn(array $file): bool => isset($albums[Cast::toInt($file['albumId'] ?? 0)]),
        );
    }

    /**
     * Counts each title once per artist bucket it is a candidate in, and marks it placed, so a
     * title completes only after its last candidate artist is walked.
     *
     * @param array<int, array{artist: array<string, mixed>, titles: list<MediaTitleRow>}> $buckets
     * @param array<int, int> $remainingCandidateCounts
     * @param array<int, true> $placedTitleIds
     */
    private static function countLidarrCandidates(array $buckets, array &$remainingCandidateCounts, array &$placedTitleIds): void
    {
        foreach ($buckets as $bucket) {
            $bucketTitleIds = [];
            foreach ($bucket['titles'] as $titleRow) {
                if ($titleRow['id'] > 0) {
                    $bucketTitleIds[$titleRow['id']] = true;
                }
            }
            foreach (array_keys($bucketTitleIds) as $titleId) {
                $remainingCandidateCounts[$titleId] = ($remainingCandidateCounts[$titleId] ?? 0) + 1;
                $placedTitleIds[$titleId] = true;
            }
        }
    }

    /**
     * Picks the title each Lidarr album's row goes to, and records every other title its track
     * files reached as held at that title.
     *
     * Lidarr keeps one album per release group, so one album's track files can sit in two
     * local folders. The title that already holds the album keeps it, else the one holding
     * most of its track files, else the first one reached.
     *
     * @param array<int, array<int, int>> $albumTitleFiles albumId to media_title_id to its track file count
     * @param array<int, int> $heldElsewhere media_title_id to the title holding its album, appended to
     * @return array<int, int> albumId to media_title_id
     */
    private function placeLidarrAlbums(int $connectionId, array $albumTitleFiles, array &$heldElsewhere): array
    {
        $albumToTitleId = [];
        foreach ($albumTitleFiles as $albumId => $fileCounts) {
            $titleIds = array_keys($fileCounts);
            $holder = $titleIds[0] ?? 0;
            if (count($titleIds) > 1) {
                $held = $this->servarrTitleRepository->findHolderAmong($connectionId, (string) $albumId, $titleIds)
                    ->log($this->resultHandler, __METHOD__);
                $holder = $held->isSuccess() ? $held->getValue() : 0;
                if ($holder < 1) {
                    $most = 0;
                    foreach ($fileCounts as $titleId => $count) {
                        if ($count > $most) {
                            $holder = $titleId;
                            $most = $count;
                        }
                    }
                }
                foreach ($titleIds as $titleId) {
                    if ($titleId !== $holder) {
                        $heldElsewhere[$titleId] = $holder;
                    }
                }
            }
            if ($holder > 0) {
                $albumToTitleId[$albumId] = $holder;
            }
        }

        return $albumToTitleId;
    }

    /**
     * The artist-centric Lidarr sync. One Lidarr artist spans many album titles, where the
     * Sonarr and Radarr path is title-centric, so this runs seven steps. It bulk-loads
     * /artist keyed by path. It hands the album titles to
     * {@see \App\Connections\Servarr\Resolution\LidarrArtistResolver}, which returns them bucketed under
     * every artist that might own them. It fetches trackfiles once per bucket. It joins each
     * trackfile.path to a local media_title, grouped by albumId, which is the join that
     * decides, because album folder names drift and file paths do not. It fetches those
     * albums by id. It upserts mediamanager_titles, mediamanager_volumes and mediamanager_entries for albums
     * with at least one matched local file, and the mediamanager_files through the generic file
     * path. And it records the synced title ids, so the caller's mergeTitles() materializes
     * the canonical columns. It decorates only, so an album with no matched local file gets
     * no row.
     *
     * Step 2 nominates and step 4 decides. The resolver returns a candidate set, and a title
     * may sit in two buckets, because the step-4 join is exact path equality, so a wrongly
     * nominated artist matches nothing rather than writing something wrong. A bare
     * `$artistMap[dirname($titlePath)]` lookup instead skips every artist whose Lidarr
     * `path`, which is a naming intent rather than a location, disagrees with the on-disk
     * layout, covering 11.4% of the reference library's album titles. It must not collapse
     * back to one artist per folder: one artist owns many folders, and one folder holds
     * several artists.
     *
     * $restrictToRequestedTitles is what makes a plain scan a first fill rather than a
     * refresh. The artist walk widens the unit of work from the title to the artist, and
     * widening the writes with it makes one album title with `remote_updated_at IS NULL` pull
     * its artist's entire discography back through upsertTitle, the volumes and a per-album
     * track fetch, so a plain scan refreshes everything Lidarr knows about every artist it
     * touched, which belongs to Scan and Update alone. Quick mode writes only the titles the
     * caller handed over and their albums' files, under whichever artist's track files reach
     * them, and force mode passes every title in scope anyway.
     *
     * Each walk records the folders its track files live in, so the resolver's probe skips
     * the artists the walk reads. A placed title no walk reached goes to a second round, which
     * walks the artists the resolver finds for it. The titles no walk wrote and no answer placed
     * are handed back to the resolver afterwards, which answers them once every artist has been
     * read. A placed title no round reached is recorded as not in Lidarr only when every artist
     * with files was read, so a no match is always an answer.
     *
     * @param list<MediaTitleRow> $titles
     * @param array<int, true> $syncedTitleIds
     * @param list<int> $unmatchedTitleIds Appended to for albums Lidarr answered about and does not have.
     * @param list<int> $unplacedTitleIds Appended to for albums a complete resolution neither placed
     *        nor ruled out.
     * @param array<int, true> $writtenConnectionIds Connection ids a title write lands in, keyed for the caller's tag recount.
     * @param array<int, int> $heldElsewhereTitleIds Appended to for album titles whose track files belong to
     *        an album another title holds, valued by that title.
     * @param array<int, array{artist: array<string, mixed>, titles: list<MediaTitleRow>}>|null $knownArtists
     *        The artists already known for these titles, stored by an earlier read or named in the history, from
     *        {@see syncLidarrAlbumsUnderKnownArtists()}. The walk then reads only them, without the artist list or
     *        the resolver, and settles nothing about a title it does not write, because a title they did not place
     *        is left to the full walk.
     */
    private function syncLidarrArtists(
        ServarrContext       $context,
        array                $titles,
        MediaManagerSyncStats     $stats,
        array                &$syncedTitleIds,
        WorkProgressListener $progress,
        int                  &$processed,
        int                  $total,
        bool                 $restrictToRequestedTitles,
        array                &$unmatchedTitleIds = [],
        array                &$unplacedTitleIds = [],
        array                &$writtenConnectionIds = [],
        array                &$heldElsewhereTitleIds = [],
        ?array               $knownArtists = null,
        ?MediaManagerPassTiming $timing = null,
    ): void {
        $connectionId = $context->getDbId();
        if ($connectionId === null || $connectionId < 1) {
            foreach ($titles as $_unused) {
                $stats->incrementFailed();
            }
            $processed += count($titles);
            $progress->advance($processed, $total, 'Lidarr connection unavailable');
            return;
        }

        // The tag catalog is read once per connection, as the generic path reads it.
        $this->writeTagCatalog($connectionId, $this->servarrTagClient->getAllTags($context), $stats);

        // A bulk artist map keyed by Lidarr's path, because ServarrBulkClient keys any item by
        // the service path key of its `path`. A walk of the artists already known needs none.
        $artistMap = ServarrCatalog::fromItems([]);
        $resolveFailuresBefore = $this->fetchFailures->count();
        if ($knownArtists === null) {
            $listStarted = $timing?->mark() ?? 0.0;
            $artistMap = $this->servarrBulkClient->getAllItemsByPath($context);
            $timing?->artistListRead($listStarted);
        }
        if ($knownArtists === null) {
            $this->logger->verbose(sprintf('Artist map loaded: %s.', CountFormatter::withNoun(count($artistMap), 'artist', 'artists')), LogCategory::forClass(self::class));
        }
        $artistListWasRead = $this->fetchFailures->count() === $resolveFailuresBefore;

        // Nominate the artists each album title might belong to. It is a candidate set rather
        // than a winner, because the album-to-title join below is exact path equality, so a
        // wrong nomination yields no match rather than a wrong row; see LidarrArtistResolver.
        // `artist.path` alone is not enough, because it is where Lidarr would file the artist
        // rather than where the files are.
        //
        // $restrictToRequestedTitles marks a first fill, which reads the artist-folder cache
        // and probes every artist without a fresh probe for what it left unplaced. A force
        // pass bypasses the cache and probes up to the cap. See
        // docs/LIBRARY_SCAN_CONTRACT.md "Tier T3 of the Lidarr artist resolver".
        //
        // The resolution is bracketed, the artist list included, because it touches the network
        // and an album left unresolved because Lidarr did not answer must not be recorded as an
        // album Lidarr does not have.
        $pathMapper = $this->pathMapperFor($context);
        $resolution = $knownArtists !== null
            ? ['byArtist' => $knownArtists, 'unresolvedTitleIds' => [], 'unansweredTitleIds' => []]
            : $this->lidarrArtistResolver->resolve(
                $context,
                $artistMap,
                $titles,
                bypassCache: !$restrictToRequestedTitles,
                progress: $progress,
                pathMapper: $pathMapper,
            );
        /** @var array<int, true> $unansweredUnplaced */
        $unansweredUnplaced = array_fill_keys($resolution['unansweredTitleIds'], true);
        // A walk of the artists already known is not a complete resolution, so it starts no
        // second round and records no answer about a title it does not write.
        $resolutionWasComplete = $knownArtists === null && $this->fetchFailures->count() === $resolveFailuresBefore;

        // Skip accounting happens once, after the walk, because a title can be a candidate
        // under two artists, so counting it per bucket double-counts it and can count it both
        // skipped and updated. $requestedTitleIds is the ledger of everything handed over,
        // and $failedTitleIds keeps a title whose write failed from also being counted
        // skipped. When a later candidate artist succeeds it counts updated, and the earlier
        // failed increment stands for the attempt that failed.
        /** @var array<int, true> $requestedTitleIds */
        $requestedTitleIds = [];
        foreach ($titles as $titleRow) {
            $requestedTitleIds[(int) ($titleRow['id'] ?? 0)] = true;
        }
        /** @var array<int, true> $failedTitleIds */
        $failedTitleIds = [];
        // An album skipped by the walk is an answer only when every candidate artist's fetch
        // succeeded and none of its track files reached the album. A title any track file
        // reached is one Lidarr has, and a title under a failed fetch may belong to the artist
        // that did not answer, so neither is recorded as unmatched.
        /** @var array<int, true> $trackMatchedTitleIds */
        $trackMatchedTitleIds = [];
        /** @var array<int, true> $unansweredTitleIds */
        $unansweredTitleIds = [];
        // The artists whose track files this walk read without a failure. Each one's folders
        // are recorded, so the resolver can answer for the titles no walk reached.
        /** @var array<int, true> $walkedArtistIds */
        $walkedArtistIds = [];
        /** @var array<int, int> $heldElsewhere media_title_id to the title holding its album */
        $heldElsewhere = [];

        // A title can be nominated under several candidate artists, and it is complete only
        // after the last candidate has been walked. Counting the first nomination reports
        // 100% while a later candidate still has API work to do.
        /** @var array<int, int> $remainingCandidateCounts */
        $remainingCandidateCounts = [];
        /** @var array<int, true> $placedTitleIds titles a walk is asked about */
        $placedTitleIds = [];
        self::countLidarrCandidates($resolution['byArtist'], $remainingCandidateCounts, $placedTitleIds);

        /** @var array<int, true> $completedTitleIds */
        $completedTitleIds = [];
        foreach ($resolution['unresolvedTitleIds'] as $titleId) {
            if ($titleId > 0 && isset($requestedTitleIds[$titleId])) {
                $completedTitleIds[$titleId] = true;
                $processed++;
            }
        }
        if ($completedTitleIds !== []) {
            $progress->advance($processed, $total, 'resolved Lidarr album ownership');
        }

        $artistTotal = count($resolution['byArtist']);
        $artistsProcessed = 0;
        $rounds = [$resolution['byArtist']];
        for ($round = 0; $round < count($rounds); $round++) {
            foreach ($rounds[$round] as $artistId => $bucket) {
                $artist = $bucket['artist'];
                $artistTitles = $bucket['titles'];
                $timing?->artistWalked();
                $progress->note(sprintf(
                    'syncing Lidarr artists: %d of %s',
                    $artistsProcessed,
                    CountFormatter::format($artistTotal),
                ));

                // Trackfiles come first, in one call of at most 200 KB for the largest artist.
                // They carry the albumId of everything on disk, which bounds the album fetch.
                $bucketFailuresBefore = $this->fetchFailures->count();
                $bucketLookupFailed = false;
                $trackFiles = $this->lidarrTrackFileClient->getTrackFiles($context, $artistId); // fileId => trackfile
                if ($this->fetchFailures->count() === $bucketFailuresBefore) {
                    $this->lidarrArtistResolver->recordWalkedArtist($context, $artistId, $trackFiles, $pathMapper);
                    $walkedArtistIds[$artistId] = true;
                }

                // The shared fetch supplies both album ownership and file decoration.
                // Without its paths, every candidate album keeps its retry through stamp withdrawal.
                if ($this->fetchFailures->count() !== $bucketFailuresBefore) {
                    $this->withdrawStampsIfFetchFailed(
                        array_values(array_unique(array_map(
                            static fn(array $title): int => (int) ($title['id'] ?? 0),
                            $artistTitles,
                        ))),
                        $connectionId,
                        $bucketFailuresBefore,
                        'Lidarr artist ' . $artistId,
                    );
                }

                // The join that decides: trackfile.path to a local media_title, grouped by
                // albumId. A title is looked up once per folder of an album, because Lidarr keeps
                // one album per release group and its track files can sit in two local folders.
                /** @var array<int, array<int, int>> $albumTitleFiles albumId to media_title_id to its track file count */
                $albumTitleFiles = [];
                /** @var array<int, array<string, int>> $albumFolderTitles albumId to folder to media_title_id */
                $albumFolderTitles = [];
                $pathsSeen = 0;
                $samplePath = '';
                $artistTitleIds = array_map(static fn(array $title): int => (int) ($title['id'] ?? 0), $artistTitles);
                /** @var array<string, TitleFileSpellings> $spellings */
                $spellings = [];
                foreach ($trackFiles as $trackFile) {
                    if (!is_array($trackFile)) {
                        continue;
                    }
                    $albumId = Cast::toInt($trackFile['albumId'] ?? 0);
                    if ($albumId < 1) {
                        continue;
                    }
                    $path = PathNormalizer::normalize(Cast::toString($trackFile['path'] ?? ''));
                    if ($path === '') {
                        continue;
                    }
                    $folder = dirname($path);
                    $knownTitleId = $albumFolderTitles[$albumId][$folder] ?? 0;
                    if ($knownTitleId > 0) {
                        $albumTitleFiles[$albumId][$knownTitleId]++;
                        continue;
                    }
                    $localCandidates = $this->pathMapperFor($context)->toLocalCandidates($path);
                    $titleIdResult = $this->mediaManagerSatelliteRepository->findTitleIdAmongFilePaths($localCandidates);
                    $bucketLookupFailed = $bucketLookupFailed || $titleIdResult->isFailure();
                    $mediaTitleId = $titleIdResult->isSuccess() ? $titleIdResult->getValue() : 0;
                    if ($mediaTitleId === 0 && $titleIdResult->isSuccess()) {
                        $spelled = $this->findFileBySpelling($path, $localCandidates, $artistTitleIds, $spellings);
                        $mediaTitleId = $spelled['media_title_id'] ?? 0;
                    }
                    if ($mediaTitleId > 0) {
                        $albumFolderTitles[$albumId][$folder] = $mediaTitleId;
                        $albumTitleFiles[$albumId][$mediaTitleId] = ($albumTitleFiles[$albumId][$mediaTitleId] ?? 0) + 1;
                        $trackMatchedTitleIds[$mediaTitleId] = true;
                    } elseif ($titleIdResult->isSuccess() && $this->namesRetiredFile($localCandidates)) {
                        // A track file this app saw leave says nothing about Lidarr's paths.
                        continue;
                    }
                    $pathsSeen++;
                    $samplePath = $samplePath !== '' ? $samplePath : $path;
                }
                $albumToTitleId = $this->placeLidarrAlbums($connectionId, $albumTitleFiles, $heldElsewhere);

                // The album-to-title join is exact path equality, because Lidarr reports the same
                // absolute paths this app indexes and there is no mapping layer. When that stops
                // being true, through Lidarr being remounted elsewhere or a library moving, every
                // album of every artist skips and the music sync does nothing. An artist whose
                // files all failed to match is the signal, said out loud once per artist.
                //
                // The resolver nominates artists it cannot fully verify, so one missing artist is
                // the candidate-set design working. Only a repeat across many artists means what
                // this warning describes.
                if ($pathsSeen > 0 && $albumToTitleId === []) {
                    $this->logger->warning(sprintf(
                        'None of %s for artist %d matches an indexed file. One artist without a match is normal because a nominated candidate can fail to match. If this repeats across many artists, Lidarr\'s paths no longer match the indexed paths, such as "%s".',
                        CountFormatter::withNoun($pathsSeen, 'track file path', 'track file paths'),
                        $artistId,
                        LogText::path($samplePath),
                    ), LogCategory::forClass(self::class));
                }

                // A first fill writes only what the caller asked for, under whichever artist's
                // track files reach it, because the resolver skips the walked artists when it
                // probes. See the method docblock.
                if ($restrictToRequestedTitles) {
                    $inScope = array_filter(
                        $albumToTitleId,
                        static fn(int $mediaTitleId): bool => isset($requestedTitleIds[$mediaTitleId]),
                    );
                    if (count($inScope) !== count($albumToTitleId)) {
                        $this->logger->debug(sprintf(
                            'First fill scope: %s of %s requested for artist %d.',
                            CountFormatter::format(count($inScope)),
                            CountFormatter::withNoun(count($albumToTitleId), 'matched album', 'matched albums'),
                            $artistId,
                        ), LogCategory::forClass(self::class));
                    }
                    $albumToTitleId = $inScope;
                }
                $fileRecords = $restrictToRequestedTitles
                    ? self::trackFilesOfTitles($trackFiles, $albumTitleFiles, $requestedTitleIds)
                    : $trackFiles;

                // Only the albums that survived the join and the scope filter are fetched,
                // because /album?artistId= returns the artist's whole known discography.
                $albums = $this->lidarrAlbumClient->getAlbumsByIds($context, array_keys($albumToTitleId));
                if ($bucketLookupFailed || $this->fetchFailures->count() !== $bucketFailuresBefore) {
                    foreach ($artistTitles as $titleRow) {
                        $unansweredTitleIds[(int) ($titleRow['id'] ?? 0)] = true;
                    }
                }

                $albumIds = array_keys($albumToTitleId);
                $albumsStarted = $timing?->mark() ?? 0.0;
                $this->warmLidarrTracks($context, $artist, $artistId, $albumIds);
                $timing?->albumsRead(count($albumIds), $albumsStarted);
                $albumAddedAt = self::earliestTrackFileAddedByAlbum($trackFiles);

                // The same track-file response decorates files through ServarrFilesClient's hydration and field-drift handling.
                // Artists with no matched album have no file pass. It runs before the albums, because
                // syncLidarrTracks() finds each track's entry through the file rows it writes.
                if ($albumToTitleId !== []) {
                    $this->syncFiles(
                        $context,
                        $artistId,
                        $stats,
                        $fileRecords,
                        titleIdByRemoteFileId: $this->titleIdsByTrackFile($fileRecords, $albumToTitleId),
                        spellingTitleIds: $artistTitleIds,
                        spellings: $spellings,
                    );
                }

                // Each matched album's satellites are upserted.
                foreach ($albumToTitleId as $albumId => $mediaTitleId) {
                    // A title reachable from two candidate artists, in a folder holding albums by
                    // several artists, is written once, because mediamanager_titles holds one row per
                    // (media_title_id, connection_id), so the first match wins and the stats stay
                    // accurate. Whichever artist's track files reached it first is as good an
                    // answer as the other, because both own files there.
                    if (isset($syncedTitleIds[$mediaTitleId])) {
                        continue;
                    }

                    $album = $albums[$albumId] ?? null;
                    if (!is_array($album)) {
                        $this->logger->debug('albumId ' . $albumId . ' matched a file but is absent from /album; skipping.', LogCategory::forClass(self::class));
                        continue;
                    }

                    $servarrTitleData = $this->mapLidarrAlbumToTitleData($context, $artist, $album, $albumAddedAt[$albumId] ?? null);
                    if ($stats->carriesRenamedTag($connectionId, Cast::toPositiveIntList($artist['tags'] ?? null))) {
                        $stats->changedRows()->title($mediaTitleId);
                    }

                    // Lidarr exposes no per-album change watermark, so the album is compared with
                    // its stored row instead. One that already holds this data and a freshness
                    // stamp is not written again and counts unchanged. A failed read writes.
                    if ($this->holdsTitleRow($mediaTitleId, $connectionId, $servarrTitleData)) {
                        $this->logger->debug('No source diff detected: ' . Cast::toString($album['title'] ?? ('albumId ' . $albumId)), LogCategory::forClass(self::class));
                        $stats->recordSyncedTitle($mediaTitleId, false);
                    } else {
                        $now = DbClock::now();
                        $ok = $this->mediaWriteTransaction->run(function () use ($mediaTitleId, $connectionId, $servarrTitleData, $now): bool {
                            $result = $this->servarrTitleRepository->upsertTitle($mediaTitleId, $connectionId, $servarrTitleData, $now);
                            $this->resultHandler->log($result, __METHOD__);
                            return !$result->isFailure();
                        });
                        if ($ok !== true) {
                            $this->logger->error('Album title write failed: media_title_id=' . $mediaTitleId, LogCategory::forClass(self::class));
                            $stats->noteFailure(Cast::toString($album['title'] ?? ('album ' . $albumId)), 'Tabularr could not save what it read, which the line above names');
                            $failedTitleIds[$mediaTitleId] = true;
                            continue;
                        }
                        $stats->recordSyncedTitle($mediaTitleId, true);
                    }

                    $syncedTitleIds[$mediaTitleId] = true;
                    $writtenConnectionIds[$connectionId] = true;

                    // The generic path's contract holds here: the stamp is written, so a failed
                    // track fetch from here withdraws it. That is the case in the runbook's
                    // troubleshooting list where mediamanager_entries is missing on an album whose
                    // title row looks fresh.
                    $fetchFailuresBefore = $this->fetchFailures->count();
                    $this->syncLidarrMedia($album, $mediaTitleId, $connectionId, $stats);
                    $this->syncLidarrTracks($context, $albumId, $mediaTitleId, $connectionId, $album, $stats);
                    $this->withdrawStampIfFetchFailed(
                        $mediaTitleId,
                        $connectionId,
                        $fetchFailuresBefore,
                        Cast::toString($album['title'] ?? ('albumId ' . $albumId)),
                    );
                }

                // This artist's client caches are evicted. Each artist is visited once, so the
                // caches never get a second hit, and left in place they accumulate every album,
                // track and trackfile payload of a walk over more than 3,000 artists, about 300k
                // files, in memory for the whole run.
                $this->lidarrTrackClient->clear();
                $this->lidarrAlbumClient->invalidate($context, array_keys($albums));
                $this->lidarrTrackFileClient->invalidate($context, $artistId);
                $this->servarrFilesClient->invalidate($context, $artistId);
                unset($trackFiles, $fileRecords);

                $bucketTitleIds = [];
                foreach ($artistTitles as $titleRow) {
                    $titleId = (int) ($titleRow['id'] ?? 0);
                    if ($titleId > 0) {
                        $bucketTitleIds[$titleId] = true;
                    }
                }
                foreach (array_keys($bucketTitleIds) as $titleId) {
                    $remainingCandidateCounts[$titleId]--;
                    if ($remainingCandidateCounts[$titleId] > 0 || isset($completedTitleIds[$titleId])) {
                        continue;
                    }
                    $completedTitleIds[$titleId] = true;
                    $processed++;
                }
                $artistsProcessed++;
                $progress->advance(
                    $processed,
                    $total,
                    sprintf('Lidarr artists synced: %d of %s', $artistsProcessed, CountFormatter::format($artistTotal)),
                );
            }

            // The placed titles the first round answered nothing for go to a second round,
            // under the artists not walked yet that may own files in their folders.
            if ($round > 0 || !$resolutionWasComplete) {
                continue;
            }
            $unreached = [];
            foreach ($titles as $titleRow) {
                $titleId = $titleRow['id'];
                if (isset($placedTitleIds[$titleId], $requestedTitleIds[$titleId])
                    && !isset($syncedTitleIds[$titleId]) && !isset($failedTitleIds[$titleId])
                    && !isset($trackMatchedTitleIds[$titleId]) && !isset($unansweredTitleIds[$titleId])) {
                    $unreached[] = $titleRow;
                }
            }
            if ($unreached === []) {
                continue;
            }
            $roundFailuresBefore = $this->fetchFailures->count();
            $more = $this->lidarrArtistResolver->placeUnreached($context, $artistMap, $unreached, $walkedArtistIds, $progress, $pathMapper);
            if ($this->fetchFailures->count() !== $roundFailuresBefore) {
                foreach ($unreached as $titleRow) {
                    $unansweredTitleIds[$titleRow['id']] = true;
                }
            }
            if ($more !== []) {
                $rounds[] = $more;
                $artistTotal += count($more);
                self::countLidarrCandidates($more, $remainingCandidateCounts, $placedTitleIds);
            }
        }

        // Every requested title completes even when a malformed resolver result omitted it
        // from both output collections.
        foreach (array_keys($requestedTitleIds) as $titleId) {
            if ($titleId < 1 || isset($completedTitleIds[$titleId])) {
                continue;
            }
            $completedTitleIds[$titleId] = true;
            $processed++;
        }
        $progress->advance($processed, $total, 'finished Lidarr artists');

        // The unplaced titles no walk wrote. Every artist the walk read has recorded its
        // folders, so the resolver can now say which of them Lidarr holds no file for. An artist
        // list that could not be read is empty, which would answer that no artist has them.
        /** @var array<int, MediaTitleRow> $unsettled */
        $unsettled = [];
        foreach ($titles as $titleRow) {
            $titleId = (int) ($titleRow['id'] ?? 0);
            if (isset($unansweredUnplaced[$titleId]) && !isset($syncedTitleIds[$titleId]) && !isset($failedTitleIds[$titleId])) {
                $unsettled[$titleId] = $titleRow;
            }
        }
        if ($unsettled !== [] && $artistListWasRead) {
            $settled = $this->lidarrArtistResolver->settleUnanswered($context, $artistMap, array_values($unsettled), $walkedArtistIds);
            foreach ($settled as $titleId) {
                unset($unansweredUnplaced[$titleId]);
            }
        }

        // One skip pass over the whole walk rather than one per artist bucket. A title can be
        // a candidate under several artists, so per-bucket counting reports the same title
        // skipped more than once, and counts it skipped under one artist while another is
        // updating it. A title is skipped exactly when nothing wrote it and nothing failed
        // writing it, because a failed title is already counted failed.
        //
        // A skipped title is also this walk's verdict when Lidarr answered, either listing no
        // track file in the album folder under any candidate artist or, through a probe of
        // every artist, owning no artist for it. Then it is recorded and its owed read is
        // retired. Only when the resolution and every fetch it depended on were
        // complete; see the brackets above. An album no artist was found for and no probe
        // answered was never asked about, so it holds no row and the next pass looks again.
        //
        // A placed album no round reached is recorded only when every artist with files was
        // read, because only then does the cache name every artist with files in its folder.
        // An album whose track files belong to an album another title holds is answered as
        // held at that title.
        $skipped = 0;
        $everyFolderAnswered = null;
        $unanswerable = 0;
        foreach ($knownArtists === null ? array_keys($requestedTitleIds) : [] as $titleId) {
            if ($titleId > 0 && !isset($syncedTitleIds[$titleId]) && !isset($failedTitleIds[$titleId])) {
                $stats->incrementSkipped();
                $skipped++;
                if (isset($unansweredUnplaced[$titleId])) {
                    $stats->recordUnplacedTitle($titleId);
                    // A resolution that lost a fetch may hide the answer, so the row stays.
                    if ($resolutionWasComplete) {
                        $unplacedTitleIds[] = $titleId;
                    }
                    continue;
                }
                if (isset($heldElsewhere[$titleId]) && $resolutionWasComplete && !isset($unansweredTitleIds[$titleId])) {
                    $heldElsewhereTitleIds[$titleId] = $heldElsewhere[$titleId];
                    continue;
                }
                if (!$resolutionWasComplete || isset($unansweredTitleIds[$titleId]) || isset($trackMatchedTitleIds[$titleId])) {
                    continue;
                }
                if (isset($placedTitleIds[$titleId])
                    && !($everyFolderAnswered ??= $this->lidarrArtistResolver->answersEveryFolder($context, $artistMap, $walkedArtistIds))) {
                    $unanswerable++;
                    continue;
                }
                $unmatchedTitleIds[] = $titleId;
            }
        }
        if ($unanswerable > 0) {
            $this->logger->verbose(sprintf(
                'Left %s unrecorded, because an artist with files has not answered within the TTL. The next scan asks again.',
                CountFormatter::withNoun($unanswerable, 'placed album title', 'placed album titles'),
            ), LogCategory::forClass(self::class));
        }
        if ($skipped > 0) {
            $this->logger->debug(sprintf(
                '%d of %s undecorated this pass '
                . '(%d could not be placed with any Lidarr artist, %d of them unanswered; the rest matched an artist but no track file).',
                $skipped,
                CountFormatter::withNoun(count($requestedTitleIds), 'album title', 'album titles'),
                count($resolution['unresolvedTitleIds']),
                count($unansweredUnplaced),
            ), LogCategory::forClass(self::class));
        }
    }

    /**
     * Decides between one artist-wide track pull and N per-album ones, and performs the bulk
     * pull when it wins (the caller's {@see syncLidarrTracks()} then reads it straight out of
     * {@see LidarrTrackClient}'s per-album cache).
     *
     * `GET /track?artistId=` returns the artist's whole known discography rather than the
     * tracks on disk, so the trade runs both ways: 110 tracks in 50 KB in 0.2 s instead of 11
     * round trips for an ordinary artist, and 124,000 tracks in 62 MB in 62 s for J. S. Bach
     * against 199 files. The artist's `statistics.totalTrackCount`, already in hand from the
     * bulk artist map at no extra call, is the guard, paired with a floor on how many albums
     * make the single call worth it.
     *
     * @param array<string, mixed> $artist
     * @param list<int> $albumIds
     */
    private function warmLidarrTracks(ServarrContext $context, array $artist, int $artistId, array $albumIds): void
    {
        if ($this->bulkTrackFetchWins($artist, $artistId, count($albumIds))
            && $this->lidarrTrackClient->warmArtistCache($context, $artistId, $albumIds)) {
            $this->logger->debug(sprintf(
                'Bulk track fetch for artist %d: 1 call covering %s.',
                $artistId,
                CountFormatter::withNoun(count($albumIds), 'album', 'albums'),
            ), LogCategory::forClass(self::class));
            return;
        }

        // Per-album fetches run concurrently rather than one at a time. They are the
        // requests the syncLidarrTracks() loop below would make itself, and going through the
        // cache overlaps their latency. An album the batch could not fetch is not cached, so
        // that loop makes its own call for it.
        $seeded = $this->lidarrTrackClient->warmAlbumCache($context, $albumIds);
        if ($seeded > 0) {
            $this->logger->debug(sprintf(
                'Concurrent per-album track fetch for artist %d: %d of %s prefetched.',
                $artistId,
                $seeded,
                CountFormatter::withNoun(count($albumIds), 'album', 'albums'),
            ), LogCategory::forClass(self::class));
        }
    }

    /**
     * Whether one artist-wide track pull beats N per-album ones for this artist.
     *
     * Both branches are concurrent-capable, so the choice is one big response against several
     * small ones rather than bulk against a slow serial walk, and the response size decides
     * it.
     *
     * @param array<string, mixed> $artist
     */
    private function bulkTrackFetchWins(array $artist, int $artistId, int $albumCount): bool
    {
        if ($albumCount < SettingsRegistry::LIDARR_TRACK_BULK_MIN_ALBUMS) {
            return false;
        }

        $statistics = is_array($artist['statistics'] ?? null) ? $artist['statistics'] : [];
        $knownTracks = Cast::toInt($statistics['totalTrackCount'] ?? 0);
        if ($knownTracks < 1 || $knownTracks > SettingsRegistry::LIDARR_TRACK_BULK_MAX_KNOWN_TRACKS) {
            $this->logger->debug(sprintf(
                'Per-album track fetch for artist %d: %s over the %d bulk ceiling.',
                $artistId,
                CountFormatter::withNoun($knownTracks, 'known track', 'known tracks'),
                SettingsRegistry::LIDARR_TRACK_BULK_MAX_KNOWN_TRACKS,
            ), LogCategory::forClass(self::class));
            return false;
        }

        return true;
    }

    /**
     * Upserts mediamanager_volumes, one per Lidarr medium or disc, for a matched album. It matches
     * existing canonical media_volumes only, through findVolumeId by mediumNumber, and like
     * syncSeasons it never creates identity rows. Lidarr has no per-medium monitored flag, so
     * the album-level monitored value rides each disc.
     *
     * @param array<string, mixed> $album
     */
    private function syncLidarrMedia(array $album, int $mediaTitleId, int $connectionId, MediaManagerSyncStats $stats): void
    {
        $media = is_array($album['media'] ?? null) ? $album['media'] : [];
        if ($media === []) {
            return;
        }
        $monitored = isset($album['monitored']) ? (bool) $album['monitored'] : null;
        $now = DbClock::now();

        $this->mediaWriteTransaction->run(function () use ($media, $mediaTitleId, $connectionId, $monitored, $now, $stats): bool {
            foreach ($media as $medium) {
                if (!is_array($medium) || !isset($medium['mediumNumber'])) {
                    continue;
                }
                $volumeId = $this->mediaManagerSatelliteRepository->findVolumeId($mediaTitleId, Cast::toInt($medium['mediumNumber']));
                if ($volumeId < 1) {
                    continue;
                }
                $figures = ['volume_number' => Cast::toInt($medium['mediumNumber'])];
                if ($this->mediaManagerSatelliteRepository->upsertVolume($volumeId, $connectionId, $monitored, $now, $figures)) {
                    $stats->changedRows()->volume($volumeId);
                }
            }
            return true;
        });
    }

    /**
     * Fetches the album's tracks and upserts mediamanager_entries for each, with the music-only
     * entry columns musicbrainz_track_id, musicbrainz_recording_id and explicit. Lidarr has no
     * per-track monitored flag, so the album's monitored value rides each track.
     *
     * A track joins the entry of the file Lidarr links to it by `trackFileId`, which the file
     * pass matched by exact path, so a song numbered differently from Lidarr's release still
     * gets its own track's data. A track with no file writes nothing, because its number can
     * name another song's entry. The pass then drops this connection's rows on the album's
     * entries it did not write, such as a track an earlier number join left.
     *
     * It matches only. Unlike the Sonarr episode sync, it must not mint canonical entries for
     * tracks with no local file, because a discography would add an entry for every track of
     * every album the artist released, which is a much larger dataset than the episodes of a
     * followed show. See {@see MediaManagerSatelliteRepository::upsertEpisode()}.
     *
     * @param array<string, mixed> $album
     */
    private function syncLidarrTracks(ServarrContext $context, int $albumId, int $mediaTitleId, int $connectionId, array $album, MediaManagerSyncStats $stats): void
    {
        $tracks = $this->lidarrTrackClient->getTracks($context, $albumId);
        if ($tracks === []) {
            return;
        }
        $albumMonitored = isset($album['monitored']) ? (bool) $album['monitored'] : null;
        $now = DbClock::now();
        $entryIdsByFile = $this->mediaManagerSatelliteRepository->trackEntryIdsByRemoteFileId($mediaTitleId, $connectionId);

        $this->mediaWriteTransaction->run(function () use ($tracks, $mediaTitleId, $connectionId, $albumMonitored, $now, $entryIdsByFile, $stats): bool {
            /** @var array<int, array<array-key, mixed>> $placed entry id to the Lidarr track written there */
            $placed = [];
            foreach ($tracks as $track) {
                if (!is_array($track)) {
                    continue;
                }
                // A file Lidarr links that sits in another folder, or that the app does not
                // track, has no entry here, and its number would name another song's.
                $entryId = $entryIdsByFile[(string) Cast::toInt($track['trackFileId'] ?? 0)] ?? 0;
                if ($entryId > 0) {
                    $placed[$entryId] = $track;
                }
            }
            foreach ($placed as $entryId => $track) {
                if (($this->mediaManagerSatelliteRepository->upsertTrack($entryId, $connectionId, self::lidarrTrackData($track, $albumMonitored), $now) ?? 0) > 0) {
                    $stats->changedRows()->entry($entryId);
                }
            }
            if ($this->mediaManagerSatelliteRepository->deleteTrackRowsExcept($mediaTitleId, $connectionId, array_keys($placed)) > 0) {
                $stats->changedRows()->title($mediaTitleId);
            }
            return true;
        });
    }

    /**
     * One Lidarr track as a `mediamanager_entries` row.
     *
     * @param array<array-key, mixed> $track
     * @return array<string, mixed>
     */
    private static function lidarrTrackData(array $track, ?bool $albumMonitored): array
    {
        $durationMs = Cast::toInt($track['duration'] ?? 0);
        $absoluteTrackNumber = Cast::toInt($track['absoluteTrackNumber'] ?? 0);

        return [
            'remote_id'                => Cast::toInt($track['id'] ?? 0) ?: null,
            'name'                     => ($track['title'] ?? '') !== '' ? Cast::toString($track['title']) : null,
            // Lidarr reports milliseconds, and every one of them is kept.
            'duration'                 => $durationMs > 0 ? $durationMs / 1000.0 : null,
            'monitored'                => $albumMonitored,
            'absolute_number'          => $absoluteTrackNumber > 0 ? $absoluteTrackNumber : null,
            // Lidarr's own disc and track number. A vinyl side's track number such as A1 is no
            // number, so it stays empty.
            'volume_number'            => Cast::toIntOrNull($track['mediumNumber'] ?? null),
            'entry_number'             => ctype_digit(Cast::toString($track['trackNumber'] ?? '')) ? Cast::toInt($track['trackNumber']) : null,
            'musicbrainz_track_id'     => ($track['foreignTrackId'] ?? '') !== '' ? Cast::toString($track['foreignTrackId']) : null,
            'musicbrainz_recording_id' => ($track['foreignRecordingId'] ?? '') !== '' ? Cast::toString($track['foreignRecordingId']) : null,
            'explicit'                 => isset($track['explicit']) ? (bool) $track['explicit'] : null,
        ];
    }

    /**
     * The earliest `dateAdded` of each album's track files, keyed by album id, in the database's
     * canonical UTC form. Lidarr's album resource has no added date of its own, so the day its
     * first track file arrived is the day the album arrived. A malformed date is skipped.
     *
     * @param array<int|string, mixed> $trackFiles Lidarr track files keyed by their id.
     * @return array<int, string>
     */
    private static function earliestTrackFileAddedByAlbum(array $trackFiles): array
    {
        $earliest = [];
        foreach ($trackFiles as $trackFile) {
            if (!is_array($trackFile)) {
                continue;
            }
            $albumId = Cast::toInt($trackFile['albumId'] ?? 0);
            $added = DbClock::parse(Cast::toString($trackFile['dateAdded'] ?? ''));
            if ($albumId < 1 || $added === null) {
                continue;
            }
            $earliest[$albumId] = min($earliest[$albumId] ?? $added, $added);
        }

        return array_map(static fn(int $timestamp): string => DbClock::fromTimestamp($timestamp), $earliest);
    }

    /**
     * Maps a Lidarr artist and album pair to the mediamanager_titles satellite shape. Album fields
     * win where present, and the artist's genres, tags and quality profile fill the rest. The
     * genres are the album's and the artist's, de-duplicated.
     *
     * The added date is the album's own, the earliest of its track files, because the artist's
     * date would date every album of the artist to the day the artist was added. The status stays
     * empty, because Lidarr keeps a status for an artist and none for an album.
     *
     * @param array<string, mixed> $artist
     * @param array<string, mixed> $album
     * @param string|null $addedAt the album's earliest track file date, canonical UTC
     * @return MediaManagerTitleData
     */
    private function mapLidarrAlbumToTitleData(ServarrContext $context, array $artist, array $album, ?string $addedAt): array
    {
        $stringList = static function (mixed $raw): array {
            $items = is_array($raw) ? $raw : [];
            return array_values(array_filter(
                array_map(static fn(mixed $v): string => Cast::toString($v), $items),
                static fn(string $v): bool => $v !== '',
            ));
        };

        // Genres take the album's first, then the artist's that are not present.
        $genres = array_values(array_unique(array_merge($stringList($album['genres'] ?? null), $stringList($artist['genres'] ?? null))));

        // Tags are the artist's tag ids, which the mediamanager_tags catalog names.
        $tags = array_values(array_filter(
            array_map(static fn(mixed $t): int => Cast::toInt($t), is_array($artist['tags'] ?? null) ? $artist['tags'] : []),
            static fn(int $t): bool => $t > 0,
        ));

        $ratings = is_array($album['ratings'] ?? null) ? $album['ratings'] : [];
        $durationMs = Cast::toInt($album['duration'] ?? 0);

        $releaseDate = self::lidarrReleaseDate($album);
        $year = ($releaseDate !== null && preg_match('/^(\d{4})/', $releaseDate, $m) === 1) ? (int) $m[1] : null;

        $profileId = Cast::toInt($artist['qualityProfileId'] ?? 0);
        $qualityProfile = $profileId > 0
            ? ($this->servarrQualityProfileClient->getQualityProfile($context, $profileId)?->name ?: null)
            : null;

        return [
            'artwork_flags'     => (isset($album['images']) || isset($artist['images']))
                ? ArtworkFlags::fromLidarrImages(
                    is_array($album['images'] ?? null) ? $album['images'] : [],
                    is_array($artist['images'] ?? null) ? $artist['images'] : [],
                )
                : null,
            'remote_id'         => Cast::toInt($album['id'] ?? 0) ?: null,
            'title'             => ($album['title'] ?? '') !== '' ? Cast::toString($album['title']) : null,
            'slug'              => null,
            'status'            => null,
            'year'              => $year,
            'release_date'      => $this->normalizeProviderInstant($releaseDate, 'mediamanager_titles.release_date'),
            'duration'          => $durationMs > 0 ? $durationMs / 1000.0 : null,
            'certification'     => null,
            'genres'            => $genres,
            'tags'              => $tags,
            'studio'            => null,
            'original_language' => null,
            'summary'           => ($album['overview'] ?? '') !== '' ? Cast::toString($album['overview']) : null,
            'monitored'         => isset($album['monitored']) ? (bool) $album['monitored'] : null,
            'quality_profile'   => $qualityProfile,
            'rating_community'  => Cast::toFloatOrNull($ratings['value'] ?? null),
            'remote_added_at'   => $addedAt,
            // Music-specific columns.
            'sub_type'          => ($album['albumType'] ?? '') !== '' ? Cast::toString($album['albumType']) : null,
            'artist_title'      => ($artist['artistName'] ?? '') !== '' ? Cast::toString($artist['artistName']) : null,
            'artist_remote_id'  => Cast::toInt($artist['id'] ?? 0) ?: null,
            // Lidarr's foreignAlbumId is the MusicBrainz release-group id, because a Lidarr
            // album carries its releases, each with its own foreignReleaseId.
            'musicbrainz_release_group_id' => ($album['foreignAlbumId'] ?? '') !== '' ? Cast::toString($album['foreignAlbumId']) : null,
            'musicbrainz_artist_id' => ($artist['foreignArtistId'] ?? '') !== '' ? Cast::toString($artist['foreignArtistId']) : null,
        ];
    }

    /**
     * The album's release date as Lidarr sends it, or null when it has none. Lidarr sends
     * `0001-01-01T00:00:00Z` for an album with no release date, so a year below 1000 is no date.
     *
     * @param array<string, mixed> $album
     */
    private static function lidarrReleaseDate(array $album): ?string
    {
        $raw = Cast::toString($album['releaseDate'] ?? '');
        if ($raw === '' || preg_match('/^(\d{4})/', $raw, $m) !== 1 || (int) $m[1] < 1000) {
            return null;
        }

        return $raw;
    }

    /**
     * Maps a raw Sonarr or Radarr API item array to the shared diff shape and the
     * source-satellite mapping. Canonical materialization happens in the merge service.
     *
     * @param ServarrApiItem $apiItem
     * @return MappedTitleData
     */
    private function mapApiItemToTitleData(ServarrContext $context, array $apiItem): array
    {
        $tagIds = [];
        foreach ((array) ($apiItem['tags'] ?? []) as $tagId) {
            $id = (int) $tagId;
            if ($id > 0) {
                $tagIds[] = $id;
            }
        }
        $tagIds = array_values(array_unique($tagIds));
        sort($tagIds);

        $genres = [];
        foreach ((array) ($apiItem['genres'] ?? []) as $genre) {
            $name = trim((string) $genre);
            if ($name !== '') {
                $genres[] = $name;
            }
        }
        $genres = array_values(array_unique($genres));
        sort($genres, SORT_NATURAL | SORT_FLAG_CASE);

        $releaseDate = self::dateOf($apiItem, $context->getReleaseDateField());

        return [
            'connection_id'     => $context->getDbId(),
            'remote_id'         => isset($apiItem['id']) ? (int) $apiItem['id'] : null,
            'tags'              => $tagIds,
            'title'             => ($apiItem['title'] ?? '') !== '' ? (string) $apiItem['title'] : null,
            'release_date'      => $releaseDate,
            'release_year'      => isset($apiItem['year']) && (int) $apiItem['year'] > 0 ? (int) $apiItem['year'] : null,
            'original_language' => (string) (($apiItem['originalLanguage'] ?? [])['name'] ?? ''),
            'status'            => ($apiItem['status'] ?? '') !== '' ? (string) $apiItem['status'] : null,
            'duration'          => Cast::toInt($apiItem['runtime'] ?? null) > 0 ? Cast::toFloat($apiItem['runtime'] ?? null) * 60.0 : null,
            // A Sonarr that serves another source's data answers stand-ins TheTVDB never issued.
            'tvdb_id'           => TvdbId::of($apiItem['tvdbId'] ?? null),
            'tmdb_id'           => isset($apiItem['tmdbId']) && (int) $apiItem['tmdbId'] > 0 ? (int) $apiItem['tmdbId'] : null,
            'imdb_id'           => ($apiItem['imdbId'] ?? '') !== '' ? (string) $apiItem['imdbId'] : null,
            // Sonarr only. It answers 0 for a series with no TVmaze match.
            'tvmaze_id'         => Cast::toInt($apiItem['tvMazeId'] ?? null) > 0 ? Cast::toInt($apiItem['tvMazeId'] ?? null) : null,
            'slug'              => ($apiItem['titleSlug'] ?? '') !== '' ? (string) $apiItem['titleSlug'] : null,
            'certification'     => ($apiItem['certification'] ?? '') !== '' ? (string) $apiItem['certification'] : null,
            'genres'            => $genres,
        ];
    }

    /**
     * Maps a Sonarr or Radarr API item to the mediamanager_titles satellite shape.
     *
     * It extends the canonical mapping with the Servarr-only fields studio, network,
     * overview, monitored and added, the sort title and the other names, Sonarr 5's episode
     * order and metadata language, and the provider ratings. Radarr supplies imdb, tmdb,
     * metacritic and Rotten Tomatoes, and `rating_community` comes from Sonarr's single
     * ratings.value and Radarr's ratings.trakt.value. Radarr's Rotten Tomatoes value is
     * already a whole percent, 97 for Zulu, and is stored as it arrives, in the 0 to 100 unit
     * the Plex mapper produces from Plex's 0 to 10.
     *
     * @param ServarrApiItem $apiItem
     * @param MappedTitleData $mappedData
     * @return MediaManagerTitleData
     */
    private function mapApiItemToServarrTitleData(ServarrContext $context, array $apiItem, array $mappedData): array
    {
        $ratings = is_array($apiItem['ratings'] ?? null) ? $apiItem['ratings'] : [];

        // Radarr nests per-provider ratings, as in `{imdb:{value},…}`, and Sonarr has one
        // flat value.
        $imdb = is_array($ratings['imdb'] ?? null) ? Cast::toFloatOrNull($ratings['imdb']['value'] ?? null) : null;
        $tmdb = is_array($ratings['tmdb'] ?? null) ? Cast::toFloatOrNull($ratings['tmdb']['value'] ?? null) : null;
        $metacriticRaw = is_array($ratings['metacritic'] ?? null) ? Cast::toIntOrNull($ratings['metacritic']['value'] ?? null) : null;
        $rtRaw = is_array($ratings['rottenTomatoes'] ?? null) ? Cast::toFloatOrNull($ratings['rottenTomatoes']['value'] ?? null) : null;
        // Sonarr answers one flat `ratings.value`, the TVDB community score. Radarr has no
        // flat value, so reading only that stores NULL for every movie and leaves the
        // Community field and the `rating_community` column empty across the movie library.
        // Radarr's community score is `ratings.trakt`, measured present on 94.2% of a
        // production catalog of 37,000 movies, and it is the only rating key Radarr returns
        // that no other column consumes, because imdb, tmdb, metacritic and rottenTomatoes
        // each have their own.
        $community = $context->isSonarr()
            ? Cast::toFloatOrNull($ratings['value'] ?? null)
            : (is_array($ratings['trakt'] ?? null) ? Cast::toFloatOrNull($ratings['trakt']['value'] ?? null) : null);

        $studio = ($apiItem['studio'] ?? '') !== ''
            ? (string) $apiItem['studio']
            : (($apiItem['network'] ?? '') !== '' ? (string) $apiItem['network'] : null);

        // The quality profile name comes from the id on the item. The client caches per
        // (baseUrl, profileId) for the run, and a fetch failure degrades to NULL, logging its
        // own warning, and never fails the sync.
        $profileId = Cast::toInt($apiItem['qualityProfileId'] ?? 0);
        $qualityProfile = $profileId > 0
            ? ($this->servarrQualityProfileClient->getQualityProfile($context, $profileId)?->name ?: null)
            : null;

        return [
            'artwork_flags'     => is_array($apiItem['images'] ?? null)
                ? ArtworkFlags::fromServarrImages($apiItem['images'])
                : null,
            'remote_id'         => $mappedData['remote_id'],
            'title'             => $mappedData['title'],
            'slug'              => $mappedData['slug'],
            // The title variants. Both types answer `sortTitle`. Radarr and Sonarr 5 answer
            // `originalTitle`, the title in its original language, and Sonarr 4 has none, so
            // its series store NULL there. The original title is also one of the `names`.
            'title_sort'        => ($apiItem['sortTitle'] ?? '') !== '' ? (string) $apiItem['sortTitle'] : null,
            'original_title'    => ($apiItem['originalTitle'] ?? '') !== '' ? (string) $apiItem['originalTitle'] : null,
            'collection'        => self::collectionOf($apiItem['collection'] ?? null),
            'names'             => ServarrTitleNames::fromApiItem($apiItem, $mappedData['title']),
            'series_type'        => SonarrSeriesFields::seriesType($apiItem)?->value,
            'episode_order'      => SonarrSeriesFields::episodeOrder($apiItem),
            'episode_order_name' => SonarrSeriesFields::episodeOrderName($apiItem),
            'metadata_language'  => SonarrSeriesFields::metadataLanguage($apiItem),
            'status'            => $mappedData['status'],
            'year'              => $mappedData['release_year'],
            'release_date'      => $mappedData['release_date'],
            'home_release_date' => self::dateOf($apiItem, $context->getHomeReleaseDateField()),
            'duration'          => $mappedData['duration'],
            'tvdb_id'           => $mappedData['tvdb_id'],
            'tmdb_id'           => $mappedData['tmdb_id'],
            'imdb_id'           => $mappedData['imdb_id'],
            'tvmaze_id'         => $mappedData['tvmaze_id'],
            'certification'     => $mappedData['certification'],
            'genres'            => $mappedData['genres'],
            'tags'              => $mappedData['tags'],
            'studio'            => $studio,
            'original_language' => $mappedData['original_language'] !== '' ? $mappedData['original_language'] : null,
            'summary'           => ($apiItem['overview'] ?? '') !== '' ? (string) $apiItem['overview'] : null,
            'monitored'         => isset($apiItem['monitored']) ? (bool) $apiItem['monitored'] : null,
            'quality_profile'   => $qualityProfile,
            'rating_imdb'       => $imdb,
            'rating_tmdb'       => $tmdb,
            'rating_metacritic' => $metacriticRaw,
            'rating_rt_critic'  => $rtRaw !== null ? (int) round($rtRaw) : null,
            'rating_community'  => $community,
            'remote_added_at'   => $this->normalizeProviderInstant(
                ($apiItem['added'] ?? '') !== '' ? (string) $apiItem['added'] : null,
                'mediamanager_titles.remote_added_at',
            ),
        ];
    }

    /**
     * The name of the collection Radarr puts a movie in. The bulk catalog holds the name alone, and a
     * targeted answer is `{title, tmdbId}`, whose title may be left out.
     */
    private static function collectionOf(mixed $collection): ?string
    {
        $name = is_array($collection) ? $collection['title'] ?? $collection[0] ?? null : $collection;
        $name = is_string($name) ? trim($name) : '';

        return $name === '' ? null : $name;
    }

    /**
     * The calendar day of an item's date field, or null when the field is empty or not named.
     * Sonarr and Radarr send a day as midnight UTC, so its first ten characters are the day.
     *
     * @param ServarrApiItem $apiItem
     */
    private static function dateOf(array $apiItem, string $field): ?string
    {
        $raw = $field !== '' ? ($apiItem[$field] ?? null) : null;

        return is_string($raw) && $raw !== '' ? substr($raw, 0, 10) : null;
    }

    /**
     * Converts a source API instant, normally ISO-8601 with a `Z`, to the database's
     * canonical naive-UTC representation. A malformed provider value is omitted and reported
     * rather than putting a second shape into a sortable datetime column.
     */
    private function normalizeProviderInstant(?string $value, string $field): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        $timestamp = DbClock::parse($value);
        if ($timestamp === null) {
            $this->logger->warning(sprintf(
                'Ignoring invalid %s timestamp: %s',
                $field,
                $value,
            ), LogCategory::forClass(self::class));
            return null;
        }

        return DbClock::fromTimestamp($timestamp);
    }

    //    /**
    //     * Returns true if any mapped API field differs from what is currently in the DB row.
    //     * Only compares fields that the Servarr sync controls.
    //     *
    //     * @param array<string, mixed> $titleRow
    //     * @param array<string, mixed> $mappedData
    //     */
    //    private function titleDataHasChanged(array $titleRow, array $mappedData): bool
    //    {
    //        return $this->getChangedTitleDiffs($titleRow, $mappedData) !== [];
    //    }

    //    /**
    //     * Returns the field names that differ between DB row and mapped API data.
    //     *
    //     * @param array<string, mixed> $titleRow
    //     * @param array<string, mixed> $mappedData
    //     * @return array<int, string>
    //     */
    //    private function getChangedTitleFields(array $titleRow, array $mappedData): array
    //    {
    //        return array_keys($this->getChangedTitleDiffs($titleRow, $mappedData));
    //    }

    /**
     * Returns field-level diffs between DB row and mapped API data.
     *
     * @param MediaTitleRow $titleRow
     * @param MappedTitleData $mappedData
     * @return array<string, array{old:mixed,new:mixed}>
     */
    private function getChangedTitleDiffs(array $titleRow, array $mappedData): array
    {
        $compareFields = [
            'connection_id', 'remote_id', 'title', 'release_date', 'release_year',
            'original_language', 'status',
            'duration', 'tvdb_id', 'tmdb_id', 'imdb_id', 'tvmaze_id', 'slug', 'certification',
        ];

        $changedFields = [];

        foreach ($compareFields as $field) {
            $dbValue = $titleRow[$field] ?? null;
            $newValue = $mappedData[$field] ?? null;

            // The comparison is loose, because the database may return strings for integers.
            // phpcs:ignore SlevomatCodingStandard.Operators.DisallowEqualOperators
            if ($dbValue != $newValue) {
                $changedFields[$field] = ['old' => $dbValue, 'new' => $newValue];
            }
        }

        // Tags are compared as normalized integer arrays, so a difference of order or type
        // does not trigger a write.
        $dbTagsRaw = $titleRow['tags'] ?? null;
        $jsonError = null;
        $dbTags = is_string($dbTagsRaw) ? Json::decodeValue($dbTagsRaw, $jsonError) : null;
        if ($jsonError !== null) {
            $this->logger->warning(StoredJsonProblem::row('mediamanager_titles', 'tags_json', 'media_title_id=' . RowCast::int($titleRow['id'] ?? null) . ':connection_id=' . RowCast::int($titleRow['connection_id'] ?? null), $jsonError, 'no tags'), LogCategory::forClass(self::class));
        }
        $newTags = $mappedData['tags'] ?? [];

        if (!is_array($dbTags)) {
            $dbTags = [];
        }
        if (!is_array($newTags)) {
            $newTags = [];
        }

        $dbTags = array_values(array_unique(array_map(static fn(mixed $id): int => Cast::toInt($id), $dbTags)));
        $newTags = array_values(array_unique(array_map(static fn(mixed $id): int => Cast::toInt($id), $newTags)));
        $dbTags = array_values(array_filter($dbTags, static fn(int $id): bool => $id > 0));
        $newTags = array_values(array_filter($newTags, static fn(int $id): bool => $id > 0));
        sort($dbTags);
        sort($newTags);

        if ($dbTags !== $newTags) {
            $changedFields['tags'] = ['old' => $dbTags, 'new' => $newTags];
        }

        // Genres are compared as normalized string arrays, so noise in order or casing does
        // not trigger a write.
        $dbGenresRaw = $titleRow['genres'] ?? null;
        $jsonError = null;
        $dbGenres = is_string($dbGenresRaw) ? Json::decodeValue($dbGenresRaw, $jsonError) : null;
        if ($jsonError !== null) {
            $this->logger->warning(StoredJsonProblem::row('mediamanager_titles', 'genres_json', 'media_title_id=' . RowCast::int($titleRow['id'] ?? null) . ':connection_id=' . RowCast::int($titleRow['connection_id'] ?? null), $jsonError, 'no genres'), LogCategory::forClass(self::class));
        }
        $newGenres = $mappedData['genres'] ?? [];

        if (!is_array($dbGenres)) {
            $dbGenres = [];
        }
        if (!is_array($newGenres)) {
            $newGenres = [];
        }

        $normalizeGenreList = static function (array $values): array {
            $normalized = [];
            foreach ($values as $value) {
                $name = trim(Cast::toString($value));
                if ($name !== '') {
                    $normalized[] = $name;
                }
            }
            $normalized = array_values(array_unique($normalized));
            sort($normalized, SORT_NATURAL | SORT_FLAG_CASE);
            return $normalized;
        };

        $dbGenres = $normalizeGenreList($dbGenres);
        $newGenres = $normalizeGenreList($newGenres);

        if ($dbGenres !== $newGenres) {
            $changedFields['genres'] = ['old' => $dbGenres, 'new' => $newGenres];
        }

        return $changedFields;
    }

    /**
     * @param array<string, array{old:mixed,new:mixed}> $changedDiffs
     */
    private function formatChangedFieldDiffs(array $changedDiffs): string
    {
        if ($changedDiffs === []) {
            return 'none';
        }

        $parts = [];
        foreach ($changedDiffs as $field => $diff) {
            $parts[] = $field . '['
                . $this->formatScalarForLog($diff['old'] ?? null)
                . ' => '
                . $this->formatScalarForLog($diff['new'] ?? null)
                . ']';
        }

        return implode('; ', $parts);
    }

    private function formatScalarForLog(mixed $value): string
    {
        if (is_array($value)) {
            $encoded = Json::encodeDisplayValue($value);
            return $encoded === null ? '[array]' : $this->truncateForLog($encoded);
        }

        if ($value === null) {
            return 'null';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return $this->truncateForLog(Cast::toString($value));
    }

    private function truncateForLog(string $value): string
    {
        $max = 140;
        if (mb_strlen($value) <= $max) {
            return $value;
        }

        return mb_substr($value, 0, $max) . '...';
    }
}
