<?php

declare(strict_types=1);

namespace App\MediaServer\Sync;

use App\Config\Model\MediaKind;
use App\Config\Model\PathMapper;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionOutage;
use App\Connections\Registry\ConnectionReach;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionRunWatch;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Progress\LineChange;
use App\Core\Progress\NullWorkProgress;
use App\Core\Progress\WorkProgressListener;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\FolderRoots;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Identity\MusicTagIdentityRefiner;
use App\Library\Libraries\LibraryPathCache;
use App\Library\Merge\DeferredMerge;
use App\Library\Merge\MergeProgress;
use App\Library\Merge\MetadataMergeService;
use App\Library\Scanner\FolderIdParser;
use App\Library\Scanner\ScanFence;
use App\MediaServer\MediaServerPause;
use App\MediaServer\MediaServerService;
use App\MediaServer\MusicSectionMode;
use App\MediaServer\Repositories\MediaServerLibraryRepository;
use App\MediaServer\Repositories\MediaServerOwedReadRepository;
use App\MediaServer\Repositories\MediaServerSweepRepository;
use App\MediaServer\Repositories\MediaServerTagRepository;
use App\MediaServer\Repositories\MediaServerTargetRepository;
use App\MediaServer\Repositories\MediaServerUnmatchedSyncRepository;
use App\MediaServer\Support\MediaServerOverlapDiagnostic;
use App\MediaServer\Support\MediaServerPathPolicy;
use App\MediaServer\Support\MediaServerScopeCost;
use App\MediaServer\Support\MediaServerScopeDispatch;
use App\MediaServer\Support\MediaServerSyncStats;
use App\MediaServer\Support\MediaServerTitleLocation;
use App\MediaServer\ValueObjects\MediaServerLibraryState;

/**
 * Syncs media-server metadata into the `mediaserver_*` satellites and merges the canonical
 * columns, for any server a {@see MediaServerSyncAdapter} speaks. The adapter supplies the
 * API; this class owns the order of work and every rule that keeps a partial pass from
 * deleting real data. {@see MediaServerSync} is the entry point that picks the adapter.
 *
 * Flow per enabled connection of the adapter's service:
 *   1. List the libraries and refresh their display names.
 *   2. Skip a library of an unsupported kind, one held for the music split, one that
 *      overlaps no app library path, and one outside a scoped pass's paths.
 *   3. On a plain scan, skip a library whose stored watermark still matches what the server
 *      reports, unless the app tracked new files under it since its last walk. See
 *      docs/MEDIA_SERVERS.md "How the app reads a server".
 *   4. Let the adapter walk it. A complete walk with no failed page advances the watermark,
 *      and on a pass that does not sweep, a walk that proved it saw the whole library has that
 *      library's stale rows removed first; see {@see MediaServerLibraryWalk}.
 *   5. Prune registry rows of libraries the server no longer reports.
 *   6. On a force pass that fetched every page, sweep the rows the pass did not restamp.
 *   7. Merge the titles the pass touched or swept.
 *
 * A scoped pass first fetches the titles it already knows by remote id, when that is
 * estimated cheaper than walking their libraries, and walks only for the rest; see
 * {@see syncScopedForPaths()} and {@see MediaServerScopeCost}.
 *
 * @phpstan-import-type MediaServerInScopeTitle from MediaServerTargetRepository
 * @phpstan-import-type MediaServerFetchedItem from MediaServerSyncAdapter
 * @phpstan-import-type MediaServerLocateTitle from MediaServerSyncAdapter
 * @phpstan-type MediaServerLibraryMark = array{mark: string, scan: string, title_paths: list<string>, walked_through: ?int, walked_mark: string, state_read: bool}
 */
final class MediaServerSyncPipeline
{
    /**
     * The kinds whose titles can be fetched by id.
     *
     * Music is absent on every server. The canonical music title is the album, and a
     * targeted fetch keys a leaf's title off its grandparent, the artist, so it could never
     * map back to the album's canonical title. Music therefore always walks, which the
     * per-library watermark keeps cheap. A null or unknown `library_type` falls to the walk
     * too, because guessing wrong fetches nothing.
     */
    private const array TARGETABLE_KINDS = [MediaKind::Movie, MediaKind::Series];

    public function __construct(
        private readonly ConnectionRegistry           $connectionRegistry,
        private readonly ConnectionRepository         $connectionRepository,
        private readonly LibraryPathCache             $libraryPathCache,
        private readonly MediaServerLibraryRepository $libraryRepository,
        private readonly MediaServerSweepRepository   $sweepRepository,
        private readonly MediaServerTargetRepository  $targetRepository,
        private readonly MetadataMergeService         $metadataMergeService,
        private readonly ResultHandler                $resultHandler,
        private readonly LoggerInterface              $logger,
        private readonly MediaServerUnmatchedSyncRepository $unmatchedSyncs,
        private readonly MediaServerOwedReadRepository $owedReads,
        private readonly MusicTagIdentityRefiner      $musicTagIdentityRefiner,
        private readonly MediaServerTagRepository     $tagRepository,
        private readonly MediaServerPause             $pause,
        private readonly ?ConnectionReach             $reach = null,
        /**
         * The open run's watch, which a scan holds, so the scan's closing line names each server
         * this pipeline could not read or left out. Optional for the tests, and the container names it.
         */
        private readonly ?ConnectionRunWatch          $runWatch = null,
    ) {}

    /**
     * Walks every enabled connection of one service across its whole library set. The
     * defaults are a full sync with the stale sweep. Returns a per-connection stats summary.
     *
     * @template TOptions of object
     * @template TSession of object
     * @param MediaServerSyncAdapter<TOptions, TSession> $adapter
     * @param TOptions $options
     * @return array<string, MediaServerSyncStats>
     */
    public function syncAll(
        MediaServerSyncAdapter $adapter,
        MediaServerService     $service,
        object                 $options,
        bool                   $sweep = true,
        bool                   $respectWatermark = false,
        ?WorkProgressListener  $progress = null,
        MusicSectionMode       $musicSections = MusicSectionMode::Include,
    ): array {
        $out = [];
        $outages = $this->reach?->outages($this->connectionRegistry->getEnabledConnections($service->value)) ?? [];
        foreach ($this->connectionRegistry->getEnabledConnections($service->value) as $connection) {
            $out[$connection->id] = isset($outages[$connection->id])
                ? self::leftOut($outages[$connection->id])
                : $this->syncConnection($adapter, $connection, $options, null, $sweep, $respectWatermark, $progress, $musicSections);
        }
        if ($out === []) {
            $this->logger->debug('No enabled ' . LogText::name($service->label()) . ' connections configured.', LogCategory::forClass(self::class));
        }
        $this->noteNotRead($service, $out);

        return $out;
    }

    /**
     * Keeps on the stats the kind of a failed request, when the failure carries one, so a task
     * can say why the server did not answer.
     *
     * @param Result<mixed> $failed
     */
    private static function keepFailure(MediaServerSyncStats $stats, Result $failed): void
    {
        $failure = ConnectionFailure::of($failed);
        if ($failure !== null) {
            $stats->recordFailure($failure);
        }
    }

    /** The stats of a run left out because the connection monitor holds its server unavailable. */
    private static function leftOut(ConnectionOutage $outage): MediaServerSyncStats
    {
        $stats = new MediaServerSyncStats();
        $stats->leaveOut($outage);

        return $stats;
    }

    /**
     * Seconds a scoped pass is expected to take across every enabled connection of one service,
     * each over its own paths in `$scopeByConnection`, for a scan's progress bar. It reads what
     * the pass reads to choose, and syncs nothing.
     *
     * Each connection is priced as {@see MediaServerScopeDispatch} would choose. A fetch by id
     * costs its estimate. A walk costs every file of the in-scope titles' libraries at the
     * type's {@see \App\Connections\Registry\ConnectionScopeCosts::$scanWalkFileMicroseconds},
     * and a split costs its fetch alone, because the libraries it walks are found during the
     * pass. A title the connection has never synced names no library and adds nothing.
     *
     * @param array<string, list<string>> $scopeByConnection paths keyed by connection config key
     */
    public function estimateScopedSeconds(MediaServerService $service, array $scopeByConnection): float
    {
        if ($scopeByConnection === []) {
            return 0.0;
        }
        $costs = $service->scopeCosts();
        $policy = $this->libraryPathPolicy(__METHOD__);
        if ($policy === null) {
            return 0.0;
        }
        $microseconds = 0;
        foreach ($this->connectionRegistry->getEnabledConnections($service->value) as $connection) {
            $scopePaths = self::cleanPaths($scopeByConnection[$connection->id] ?? []);
            if ($scopePaths === []) {
                continue;
            }
            $connectionId = $this->resolveConnectionId($connection);
            $allowedScope = $connectionId < 1 ? [] : $policy->filterScope($connectionId, $scopePaths);
            if ($allowedScope === []) {
                continue;
            }
            $inScope = $this->targetRepository->resolveInScopeTitles($connectionId, $service, $allowedScope);
            $cost = MediaServerScopeCost::measured(
                $costs,
                fn(array $libraryIds): array => $this->targetRepository->libraryFileCounts($connectionId, $libraryIds),
            );
            $dispatch = MediaServerScopeDispatch::decide($inScope, self::targetableTypes(), $cost, $allowedScope);
            if ($dispatch->strategy === MediaServerScopeDispatch::STRATEGY_NONE) {
                continue;
            }
            if ($dispatch->strategy !== MediaServerScopeDispatch::STRATEGY_WALK) {
                $microseconds += ($dispatch->targetedEstimateMs ?? 0) * 1_000;
                continue;
            }
            $libraryIds = [];
            foreach ($inScope as $title) {
                foreach ($title['remote_items'] as $item) {
                    if ($item['remote_library_id'] !== null) {
                        $libraryIds[$item['remote_library_id']] = true;
                    }
                }
            }
            $files = array_sum($cost->libraryFiles(array_map(strval(...), array_keys($libraryIds))));
            $microseconds += $files * $costs->scanWalkFileMicroseconds + count($libraryIds) * $costs->targetedItemMicroseconds;
        }

        return $microseconds / 1_000_000;
    }

    /**
     * Syncs only the libraries that overlap the given local paths, which are a scan's
     * touched directories, across every enabled connection of one service.
     *
     * This is the library scanner's hook. `$sweep = true` is a force refresh: a walk of the
     * in-scope libraries plus the scoped stale sweep of exactly those libraries.
     * `$sweep = false` locates small sets of unresolved movie and series titles by folder.
     * A title absent from its folder stays pending. Larger or incomplete sets keep the walk.
     * `$respectWatermark` skips a walked library whose freshness watermark is unchanged.
     * Returns [] when no path is in scope or no connection of the service is enabled.
     *
     * For each connection it resolves the in-scope tracked titles, then lets
     * {@see MediaServerScopeDispatch} choose between fetching each by remote id and walking
     * its library, and logs the choice. The choice is per title rather than per connection.
     * Resolved titles are fetched by id. Eligible unresolved titles and gone items are located
     * together before any remaining fallback paths are walked. Force passes keep the dispatch.
     *
     * `$musicSections` splits the pass across the music boundary. {@see MusicSectionMode}
     * says why that split is per library rather than per title.
     *
     * @template TOptions of object
     * @template TSession of object
     * @param MediaServerSyncAdapter<TOptions, TSession> $adapter
     * @param TOptions $options
     * @param list<string> $scopePaths
     * @param DeferredMerge|null $deferredMerge Collects the titles to merge, for a scan that
     *        merges once after every source has finished. Null merges at once.
     * @param array<string, list<string>> $pendingTitlePaths Due owed-read titles keyed by
     *        connection config key. Each joins only its own connection's scope.
     * @param ?\Closure(): bool $mayGoOn asked before each connection after the first, before
     *        each library a walk opens after its first, and before each batch of a read by id
     *        after its first. When it says no, the pass stops there and its stats say so.
     * @param array<string, MediaServerFeedTitles> $feedTitles The titles each connection's change
     *        feed named, keyed by connection config key. Each joins only its own connection's
     *        scope, its library is walked whatever its stamp says, and the feed's item id stands
     *        in for the name search of a title whose stored id is gone or missing.
     * @param array<string, MediaServerWalkCover> $walkCovers What the change feed of each connection,
     *        read up to the present, lets its walk leave out of its checks for new files, keyed by
     *        connection config key. The pass adds the titles it walks without having asked the
     *        server about them, which the feed cannot speak for.
     * @param ScanFence|null $fence The fence of a scan over selected paths, or null for a pass
     *        that is not such a scan. Inside a fence that does not hold every library, the pass
     *        keeps only the scope paths, owed titles, and feed titles the fence holds, and reads
     *        each title by its stored id, then by the change feed's id, then by name, and a music
     *        album by its artist's name, and never walks, probes, or counts a library, through
     *        {@see syncInsideFence()}. docs/LIBRARY_SCAN_CONTRACT.md "A scan over selected paths
     *        stays inside them" states the rule.
     * @return array<string, MediaServerSyncStats>
     */
    public function syncScopedForPaths(
        MediaServerSyncAdapter $adapter,
        MediaServerService     $service,
        object                 $options,
        array                  $scopePaths,
        bool                   $sweep,
        bool                   $respectWatermark,
        ?WorkProgressListener  $progress,
        MusicSectionMode       $musicSections,
        ?DeferredMerge         $deferredMerge = null,
        array                  $pendingTitlePaths = [],
        ?\Closure              $mayGoOn = null,
        array                  $feedTitles = [],
        array                  $walkCovers = [],
        ?ScanFence             $fence = null,
    ): array {
        $fenced = $fence !== null && !$fence->coversEveryLibrary();
        $sharedScope = self::cleanPaths($scopePaths);
        if ($sharedScope === [] && $pendingTitlePaths === [] && $feedTitles === []) {
            return [];
        }
        $progress ??= new NullWorkProgress();

        $out = [];
        $outages = $this->reach?->outages($this->connectionRegistry->getEnabledConnections($service->value)) ?? [];
        foreach ($this->connectionRegistry->getEnabledConnections($service->value) as $connection) {
            $feed = $feedTitles[$connection->id] ?? new MediaServerFeedTitles();
            if ($fence !== null) {
                $feed = $feed->inside($fence);
            }
            $feedPaths = self::cleanPaths($feed->titlePaths);
            $scopePaths = self::cleanPaths([...$sharedScope, ...($pendingTitlePaths[$connection->id] ?? []), ...$feedPaths]);
            if ($fence !== null) {
                $scopePaths = $fence->keep($scopePaths);
            }
            if ($scopePaths === []) {
                continue;
            }
            // A server the connection monitor holds unavailable is asked nothing, because the
            // request cannot succeed, and its run counts as a failed read, so nothing is swept
            // and nothing it owes is settled.
            if (isset($outages[$connection->id])) {
                $out[$connection->id] = self::leftOut($outages[$connection->id]);
                continue;
            }
            if ($out !== [] && $mayGoOn !== null && !$mayGoOn()) {
                $stopped = new MediaServerSyncStats();
                $stopped->stopEarly();
                $out[$connection->id] = $stopped;
                continue;
            }
            $connectionId = $this->resolveConnectionId($connection);
            if ($connectionId < 1) {
                // No connections-table row yet. The walk emits the error and returns empty
                // stats, so this delegates to it for consistent logging.
                $out[$connection->id] = $this->syncConnection($adapter, $connection, $options, $scopePaths, $sweep, $respectWatermark, $progress, $musicSections, $deferredMerge, $mayGoOn, $feedPaths);
                continue;
            }

            // The media servers each path names, applied here as well as in the walk's
            // overlap gate, because the targeted path never opens a library listing and so
            // never reaches that gate.
            $policy = $this->libraryPathPolicy(__METHOD__);
            if ($policy === null) {
                $out[$connection->id] = $this->unreadPaths($connection);
                continue;
            }
            $allowedScope = $policy->filterScope($connectionId, $scopePaths);
            if ($allowedScope === []) {
                $this->logger->debug($connection->id . ': no scanned path is bound to this connection — nothing to do.', LogCategory::forClass(self::class));
                $out[$connection->id] = new MediaServerSyncStats();
                continue;
            }

            $inScope = $this->targetRepository->resolveInScopeTitles($connectionId, $service, $allowedScope);
            $cost = MediaServerScopeCost::measured(
                $service->scopeCosts(),
                fn(array $libraryIds): array => $this->targetRepository->libraryFileCounts($connectionId, $libraryIds),
            );
            $dispatch = MediaServerScopeDispatch::decide($inScope, self::targetableTypes(), $cost, $allowedScope);
            $this->logger->debug(sprintf(
                '%s%s scoped dispatch: %s',
                $connection->id,
                LogText::name($musicSections->logLabel()),
                $dispatch->describe(),
            ), LogCategory::forClass(self::class));

            if ($dispatch->strategy === MediaServerScopeDispatch::STRATEGY_NONE) {
                // The app tracks nothing under this scope for this connection.
                $out[$connection->id] = new MediaServerSyncStats();
                continue;
            }

            $paused = $this->confirmedPause($adapter, $connection, $service, $connectionId, $progress);
            if ($paused !== '') {
                $stats = new MediaServerSyncStats();
                $stats->pause($paused);
                $out[$connection->id] = $stats;
                continue;
            }
            $cover = $walkCovers[$connection->id] ?? null;
            $out[$connection->id] = $fenced && $fence !== null
                ? $this->syncFencedConnection($adapter, $connection, $service, $connectionId, $options, $inScope, $dispatch, $allowedScope, $sweep, $respectWatermark, $progress, $musicSections, $deferredMerge, $mayGoOn, $feed, $cover, $cost, $fence)
                : $this->syncDispatched($adapter, $connection, $service, $connectionId, $options, $inScope, $dispatch, $allowedScope, $sweep, $respectWatermark, $progress, $musicSections, $deferredMerge, $mayGoOn, $feed, $cover, $cost);
        }
        $this->noteNotRead($service, $out);

        return $out;
    }

    /**
     * Adds each server the pass left out, or could not read, to the open run's watch, which a scan
     * names in its closing line. A pass outside a run, such as the Sync task's, which names the
     * servers itself, adds nothing.
     *
     * @param array<string, MediaServerSyncStats> $out
     */
    private function noteNotRead(MediaServerService $service, array $out): void
    {
        $notRead = $this->runWatch?->notRead();
        if ($notRead === null || $out === []) {
            return;
        }
        foreach ($this->connectionRegistry->getEnabledConnections($service->value) as $connection) {
            if (isset($out[$connection->id])) {
                $out[$connection->id]->noteNotRead($connection, $notRead);
            }
        }
    }

    /**
     * One connection's pass for a scan over selected paths. The paths inside the libraries the
     * fence holds whole are read as a scan of every library reads them, through
     * {@see syncDispatched()}, so each server library that lies over them is counted, walked in
     * full when the count or a first fill asks for it, and swept, and the paths outside them are
     * read title by title through {@see syncInsideFence()}. Only the bookmarks of the server
     * libraries a walk read in full move. docs/LIBRARY_SCAN_CONTRACT.md "A scan of a whole
     * library" states the rule. When the fence holds every path of the scope whole, the titles
     * and the dispatch already decided for the scope are the ones the whole libraries need, so
     * they are used as they are rather than read from the database a second time.
     *
     * @template TOptions of object
     * @template TSession of object
     * @param MediaServerSyncAdapter<TOptions, TSession> $adapter
     * @param TOptions $options
     * @param array<int, MediaServerInScopeTitle> $inScope
     * @param list<string> $allowedScope
     * @param ?\Closure(): bool $mayGoOn
     */
    private function syncFencedConnection(
        MediaServerSyncAdapter $adapter,
        Connection             $connection,
        MediaServerService     $service,
        int                    $connectionId,
        object                 $options,
        array                  $inScope,
        MediaServerScopeDispatch $scopeDispatch,
        array                  $allowedScope,
        bool                   $sweep,
        bool                   $respectWatermark,
        WorkProgressListener   $progress,
        MusicSectionMode       $musicSections,
        ?DeferredMerge         $deferredMerge,
        ?\Closure              $mayGoOn,
        MediaServerFeedTitles  $feed,
        ?MediaServerWalkCover  $cover,
        MediaServerScopeCost   $cost,
        ScanFence              $fence,
    ): MediaServerSyncStats {
        $whole = $fence->wholeLibraries();
        $wholeScope = $whole->keep($allowedScope);
        if ($wholeScope === []) {
            return $this->syncInsideFence($adapter, $connection, $service, $connectionId, $options, $inScope, $allowedScope, $sweep, $progress, $musicSections, $deferredMerge, $mayGoOn, $feed);
        }
        $stats = new MediaServerSyncStats();
        if ($wholeScope === $allowedScope) {
            $wholeInScope = $inScope;
            $dispatch = $scopeDispatch;
        } else {
            $wholeInScope = $this->targetRepository->resolveInScopeTitles($connectionId, $service, $wholeScope);
            $dispatch = MediaServerScopeDispatch::decide($wholeInScope, self::targetableTypes(), $cost, $wholeScope);
            $this->logger->debug(sprintf(
                '%s%s dispatch for the libraries the scan holds whole: %s',
                $connection->id,
                LogText::name($musicSections->logLabel()),
                $dispatch->describe(),
            ), LogCategory::forClass(self::class));
        }
        if ($dispatch->strategy !== MediaServerScopeDispatch::STRATEGY_NONE) {
            $stats->absorb($this->syncDispatched($adapter, $connection, $service, $connectionId, $options, $wholeInScope, $dispatch, $wholeScope, $sweep, $respectWatermark, $progress, $musicSections, $deferredMerge, $mayGoOn, $feed->inside($whole), $cover, $cost, serverWide: false));
            if ($stats->stoppedEarly()) {
                return $stats;
            }
        }
        $restScope = array_values(array_filter($allowedScope, static fn(string $path): bool => !$whole->holds($path)));
        if ($restScope === []) {
            return $stats;
        }
        $restInScope = $this->targetRepository->resolveInScopeTitles($connectionId, $service, $restScope);
        if ($restInScope !== []) {
            $stats->absorb($this->syncInsideFence($adapter, $connection, $service, $connectionId, $options, $restInScope, $restScope, $sweep, $progress, $musicSections, $deferredMerge, $mayGoOn, $feed));
        }

        return $stats;
    }

    /**
     * One connection's pass over its in-scope titles as the dispatch chose to read them, which
     * is how a scan of every library reads every library and a scan over selected paths reads
     * the libraries it holds whole: the titles with a stored id by that id, the titles the change
     * feed placed by the feed's id, the others by name, and a walk of each server library the
     * dispatch or a title that could not be found sends it to.
     *
     * @template TOptions of object
     * @template TSession of object
     * @param MediaServerSyncAdapter<TOptions, TSession> $adapter
     * @param TOptions $options
     * @param array<int, MediaServerInScopeTitle> $inScope
     * @param list<string> $allowedScope
     * @param ?\Closure(): bool $mayGoOn
     * @param bool $serverWide whether the walk also does what concerns the whole server, see
     *        {@see syncConnection()}, which a pass over the libraries a scan holds whole does not
     */
    private function syncDispatched(
        MediaServerSyncAdapter   $adapter,
        Connection               $connection,
        MediaServerService       $service,
        int                      $connectionId,
        object                   $options,
        array                    $inScope,
        MediaServerScopeDispatch $dispatch,
        array                    $allowedScope,
        bool                     $sweep,
        bool                     $respectWatermark,
        WorkProgressListener     $progress,
        MusicSectionMode         $musicSections,
        ?DeferredMerge           $deferredMerge,
        ?\Closure                $mayGoOn,
        MediaServerFeedTitles    $feed,
        ?MediaServerWalkCover    $cover,
        MediaServerScopeCost     $cost,
        bool                     $serverWide = true,
    ): MediaServerSyncStats {
        // Targeted first, then the narrowed walk, which is the order
        // MediaServerScopeDispatch documents, so a title both passes cover carries the
        // walk's stamp and its library-scoped sweep cannot delete what the targeted pass
        // wrote. Music is never targetable, so a music-only pass goes straight to the walk.
        $targetedAllowed = $musicSections !== MusicSectionMode::Only;
        $stats = new MediaServerSyncStats();
        if ($sweep && $targetedAllowed && $dispatch->hasTargeted() && !$dispatch->hasWalk()) {
            $this->refreshLibraryNamesForTargetedPass($adapter, $connection, $service, $connectionId, $progress);
        }
        $walkPaths = $dispatch->fallbackPaths;
        // The titles the walk carries that the server was asked about in no other way, which
        // the cover cannot leave out, see MediaServerWalkCover. Until the search below says
        // otherwise, that is every title with no stored id. A title with one is read by its id
        // or walked by the dispatch, and either asks the server about it.
        $unresolvedTitles = MediaServerScopeDispatch::unresolvedTitles($inScope, self::targetableTypes());
        $unasked = self::titlePaths($unresolvedTitles);
        $gone = [];
        if ($targetedAllowed && $dispatch->hasTargeted()) {
            $targeted = $this->syncTargetedTitles($adapter, $connection, $service, $connectionId, $options, $dispatch->targeted, $allowedScope, $sweep, $progress, $deferredMerge, $mayGoOn);
            $stats->absorb($targeted);
            if ($targeted->stoppedEarly()) {
                return $stats;
            }
            if ($targeted->getFiles() > 0) {
                $this->unmatchedSyncs->clear($connection->id)->log($this->resultHandler, __METHOD__);
            }
            if (!$sweep) {
                $gone = array_intersect_key($dispatch->targeted, array_flip($targeted->getGoneTitleIds()));
                $walkPaths = array_values(array_unique([...$walkPaths, ...self::titlePaths($gone)]));
            }
        }
        // A dispatch that walks rather than read the titles by id leaves the titles with no
        // stored id to the walk. A plain pass whose walk carries a cover still searches for
        // those titles by name, and for no other, because the cover leaves out a new file
        // whose title the feed did not name only when the server was asked about that title,
        // and the walk keeps its scope. When the dispatch reads every title it resolved by id,
        // the titles it did not resolve are the ones not read by id.
        $dispatchWalks = $dispatch->resolvedCount !== count($dispatch->targeted);
        if (!$sweep && $targetedAllowed && (!$dispatchWalks || $cover !== null)) {
            $unresolved = $unresolvedTitles;
            $candidates = array_filter($unresolved, static fn(array $title): bool => MediaKind::fromTitleKind($title['kind']) !== MediaKind::Music) + $gone;
            $placed = $this->syncFeedPlacedTitles($adapter, $connection, $service, $connectionId, $options, $candidates, $feed->itemIds, $allowedScope, $progress, $deferredMerge, $mayGoOn);
            if ($placed !== null) {
                $stats->absorb($placed[1]);
                if ($placed[1]->stoppedEarly()) {
                    return $stats;
                }
                // A title the feed's id read needs neither the search nor the walk.
                $walkPaths = array_values(array_diff($walkPaths, self::titlePaths(array_intersect_key($candidates, $placed[0]))));
                $unresolved = array_diff_key($unresolved, $placed[0]);
                $candidates = array_diff_key($candidates, $placed[0]);
                $unasked = array_values(array_diff($unasked, self::titlePaths($placed[0] === [] ? [] : array_intersect_key($inScope, $placed[0]))));
                if ($placed[1]->getFiles() > 0) {
                    $this->unmatchedSyncs->clear($connection->id)->log($this->resultHandler, __METHOD__);
                }
            }
            $locatable = self::locatableTitles($candidates);
            $walkFolders = [];
            $locatedStats = $locatable === []
                ? null
                : $this->syncLocatedTitles($adapter, $connection, $service, $connectionId, $options, $candidates, $locatable, $allowedScope, $progress, $deferredMerge, $cost, $mayGoOn, walkFolders: $walkFolders);
            if ($locatedStats !== null) {
                $stats->absorb($locatedStats);
                if ($locatedStats->stoppedEarly()) {
                    return $stats;
                }
                // A title that could not be searched for keeps the walk for itself, and a
                // gone one among them is walked at its folder, as it is when nothing is searched
                // for. A gone title the feed's id read is not among them.
                $remaining = array_diff_key($unresolved, $locatable) + array_diff_key($gone, $locatable, $placed[0] ?? []);
                // The titles of a library walked in place of their searches ride the walk, and the
                // server was asked about them in no other way.
                $walked = $walkFolders === [] ? [] : array_filter($locatable, static fn(array $title): bool => self::liesInAny($title['title_path'], $walkFolders));
                $unasked = [...self::titlePaths($remaining), ...array_values(array_column($walked, 'title_path'))];
                if (!$dispatchWalks) {
                    $walkPaths = count(self::titlePaths($remaining)) === count($remaining)
                        ? array_values(array_unique([...self::titlePaths($remaining), ...$walkFolders]))
                        // A remaining title with no path can be walked only by the full scope.
                        : $dispatch->fallbackPaths;
                }
                if ($locatedStats->getFiles() > 0) {
                    $this->unmatchedSyncs->clear($connection->id)->log($this->resultHandler, __METHOD__);
                }
            }
        }
        if ($walkPaths !== []) {
            $stats->absorb($this->syncConnection($adapter, $connection, $options, $walkPaths, $sweep, $respectWatermark, $progress, $musicSections, $deferredMerge, $mayGoOn, self::cleanPaths($feed->titlePaths), $cover?->withUnasked($unasked), serverWide: $serverWide, feedItemIds: $feed->itemIds));
        } elseif ($musicSections === MusicSectionMode::Only) {
            // Every tracked title under this scope was targetable, so there is no music
            // library to walk and the pass is empty.
            $this->logger->debug($connection->id . ': music-only pass with no music library in scope.', LogCategory::forClass(self::class));
        }
        return $stats;
    }

    /**
     * One connection's pass for a scan over selected paths, which reads the titles in those paths
     * and nothing else. A title with a stored id is read by that id, whatever the count of its
     * items, because the fence keeps the count small and a walk would read the whole library. A
     * title with no stored id, or whose id the server no longer holds, is read by an id the
     * change feed gave it, else searched for by name at its folder. A music album is read by its
     * artist's name, through a walk the run marks as fenced, so the adapter reads that artist or
     * nothing and never counts or walks the library. A title none of these finds is read by no
     * request, and its changed files stay owed for the next run that covers them, through the
     * misses the scan records. docs/LIBRARY_SCAN_CONTRACT.md "A scan over selected paths stays
     * inside them" states the rule.
     *
     * @template TOptions of object
     * @template TSession of object
     * @param MediaServerSyncAdapter<TOptions, TSession> $adapter
     * @param TOptions $options
     * @param array<int, MediaServerInScopeTitle> $inScope
     * @param list<string> $allowedScope
     * @param ?\Closure(): bool $mayGoOn
     */
    private function syncInsideFence(
        MediaServerSyncAdapter $adapter,
        Connection             $connection,
        MediaServerService     $service,
        int                    $connectionId,
        object                 $options,
        array                  $inScope,
        array                  $allowedScope,
        bool                   $sweep,
        WorkProgressListener   $progress,
        MusicSectionMode       $musicSections,
        ?DeferredMerge         $deferredMerge,
        ?\Closure              $mayGoOn,
        MediaServerFeedTitles  $feed,
    ): MediaServerSyncStats {
        $stats = new MediaServerSyncStats();
        $unresolved = MediaServerScopeDispatch::unresolvedTitles($inScope, self::targetableTypes());
        $resolved = array_diff_key($inScope, $unresolved);
        $music = array_filter($unresolved, static fn(array $title): bool => MediaKind::fromTitleKind($title['kind']) === MediaKind::Music);
        $candidates = array_diff_key($unresolved, $music);
        $readsTitles = $musicSections !== MusicSectionMode::Only;
        if ($readsTitles && $resolved !== []) {
            $targeted = $this->syncTargetedTitles($adapter, $connection, $service, $connectionId, $options, $resolved, $allowedScope, $sweep, $progress, $deferredMerge, $mayGoOn);
            $stats->absorb($targeted);
            if ($targeted->stoppedEarly()) {
                return $stats;
            }
            $candidates += array_intersect_key($resolved, array_flip($targeted->getGoneTitleIds()));
        }
        $notFound = [];
        if ($readsTitles && $candidates !== []) {
            $placed = $this->syncFeedPlacedTitles($adapter, $connection, $service, $connectionId, $options, $candidates, $feed->itemIds, $allowedScope, $progress, $deferredMerge, $mayGoOn);
            if ($placed !== null) {
                $stats->absorb($placed[1]);
                if ($placed[1]->stoppedEarly()) {
                    return $stats;
                }
                $candidates = array_diff_key($candidates, $placed[0]);
            }
            $locatable = self::locatableTitles($candidates, byProviderIds: true);
            if ($locatable !== []) {
                $located = $this->syncLocatedTitles($adapter, $connection, $service, $connectionId, $options, $candidates, $locatable, $allowedScope, $progress, $deferredMerge, MediaServerScopeCost::measured($service->scopeCosts(), static fn(array $libraryIds): array => []), $mayGoOn, fenced: true);
                if ($located !== null) {
                    $stats->absorb($located);
                    if ($located->stoppedEarly()) {
                        return $stats;
                    }
                }
            }
            $notFound = array_diff_key($candidates, $locatable);
        }
        if ($musicSections->allows(MediaKind::Music) && $music !== []) {
            $stats->absorb($this->syncConnection($adapter, $connection, $options, self::titlePaths($music), $sweep, false, $progress, $musicSections, $deferredMerge, $mayGoOn, fenced: true, feedItemIds: $feed->itemIds));
        }
        if ($notFound !== []) {
            $this->logger->verbose(sprintf(
                '%s: %s in the scanned folders %s no kind or folder that a search could use, so this scan reads %s from no library, and the next run that covers %s reads %s.',
                LogText::name($connection->name),
                CountFormatter::withNoun(count($notFound), 'title', 'titles'),
                count($notFound) === 1 ? 'has' : 'have',
                count($notFound) === 1 ? 'it' : 'them',
                count($notFound) === 1 ? 'it' : 'them',
                count($notFound) === 1 ? 'it' : 'them',
            ), LogCategory::forClass(self::class));
        }

        return $stats;
    }

    /**
     * Each library of the connection that holds one of `$titlePaths`, keyed by remote library
     * id, with its freshness mark and the paths it holds. Null when the server could not list
     * its libraries. A path no library holds is in no entry, and a path two libraries hold is
     * in both.
     *
     * The mark is the reported stamp tuple and the scan stamp as one string, compared only for
     * equality, and any move of it is worth a read. It is empty when the server gave no stamp.
     * `scan` is the adapter's {@see MediaServerSyncAdapter::libraryScanStamp()}, whose move alone
     * is a full scan. `walked_through` is the adapter's
     * {@see MediaServerSyncAdapter::libraryScannedThrough()} of the state the library's last
     * complete walk stored, or null when none is stored. It is the walk's time rather than the
     * server's now, because the stored rows say what that walk listed. `walked_mark` is the mark
     * of that stored state, empty when none is stored, so a file newer than the walk can wait on
     * what the walk saw. `state_read` is false when
     * the server failed to give the library's state, which is not the same as a state with no time.
     * The read lists the libraries once and takes one state per library that holds a path, which
     * costs a request on the Jellyfin family, plus one scan stamp request per run there.
     *
     * @template TOptions of object
     * @template TSession of object
     * @param MediaServerSyncAdapter<TOptions, TSession> $adapter
     * @param list<string> $titlePaths
     * @return array<string, MediaServerLibraryMark>|null
     */
    public function libraryMarks(MediaServerSyncAdapter $adapter, Connection $connection, array $titlePaths): ?array
    {
        $service = MediaServerService::tryFrom($connection->type);
        $paths = self::cleanPaths($titlePaths);
        if ($service === null || $paths === []) {
            return $paths === [] ? [] : null;
        }
        $stats = new MediaServerSyncStats();
        $run = $this->openRun($adapter, $connection, $service, $stats, new NullWorkProgress(), $paths, false, true, MusicSectionMode::Include);
        if ($run === null) {
            return null;
        }
        $libraries = $adapter->listLibraries($run)->log($this->resultHandler, __METHOD__);
        if ($libraries->isFailure()) {
            return null;
        }

        $stored = $this->libraryRepository->getLibraryStates($run->connectionId);
        $marks = [];
        foreach ($libraries->getValue() as $library) {
            if ($library->id === '' || $library->kind === null) {
                continue;
            }
            $folders = self::libraryFolders($library, $run->pathMapper);
            $held = array_values(array_filter($paths, static fn(string $path): bool => $folders->overlaps($path)));
            if ($held !== []) {
                $state = $adapter->libraryState($run, $library);
                $scan = $state === null ? '' : $adapter->libraryScanStamp($run, $state);
                $walked = $stored[$library->id] ?? null;
                $marks[$library->id] = [
                    'mark'            => self::libraryMarkOf($state, $scan),
                    'scan'            => $scan,
                    'title_paths'     => $held,
                    'walked_through'  => $walked === null ? null : $adapter->libraryScannedThrough($walked),
                    'walked_mark'     => $walked === null ? '' : self::libraryMarkOf($walked, $adapter->libraryScanStamp($run, $walked)),
                    'state_read'      => $state !== null,
                ];
            }
        }

        return $marks;
    }

    /** The state's stamp tuple and the scan stamp as one string, or empty when neither is given. */
    private static function libraryMarkOf(?MediaServerLibraryState $state, string $scan): string
    {
        $stamp = self::markOf($state);

        return $stamp === '' && $scan === '' ? '' : $stamp . '|' . $scan;
    }

    /** The state's stamp tuple as one string, or empty when it carries no stamp. */
    private static function markOf(?MediaServerLibraryState $state): string
    {
        if ($state === null || !$state->hasFreshnessSignal()) {
            return '';
        }

        return implode('|', [
            $state->uuid ?? '',
            (string) ($state->remoteUpdatedAt ?? ''),
            (string) ($state->remoteScannedAt ?? ''),
            (string) ($state->remoteContentChangedAt ?? ''),
        ]);
    }

    /**
     * The non-blank paths, trimmed and without repeats.
     * @param list<string> $paths
     * @return list<string>
     */
    private static function cleanPaths(array $paths): array
    {
        return array_values(array_unique(array_filter(array_map('trim', $paths), static fn(string $p): bool => $p !== '')));
    }

    /**
     * The canonical paths available for a fallback walk.
     * @param array<int, MediaServerInScopeTitle> $titles
     * @return list<string>
     */
    private static function titlePaths(array $titles): array
    {
        $paths = [];
        foreach ($titles as $title) {
            $path = $title['title_path'];
            if ($path !== null && trim($path) !== '') {
                $paths[] = trim($path);
            }
        }
        return $paths;
    }

    /**
     * The titles a name search can look for, which are those with a path and a movie or series
     * kind. Each is searched for under the name Tabularr stores for it, and a title with no stored
     * name under its folder's name, through {@see MediaServerTitleLocation::searchName()}. A title
     * that lacks a kind or a path is left out alone, so it keeps the walk for itself and the
     * others are still searched for.
     *
     * With `$byProviderIds`, as a scan over selected paths asks, each title also carries the
     * TheTVDB and TMDB ids Tabularr stores for it, else the ones its folder's name gives, which
     * the adapter searches for before the name.
     *
     * @param array<int, MediaServerInScopeTitle> $titles
     * @return array<int, MediaServerLocateTitle>
     */
    private static function locatableTitles(array $titles, bool $byProviderIds = false): array
    {
        $out = [];
        foreach ($titles as $id => $title) {
            $kind = $title['kind'];
            $path = $title['title_path'];
            if ($kind === null || !in_array(MediaKind::fromTitleKind($kind), self::TARGETABLE_KINDS, true)
                || $path === null || PathNormalizer::normalize($path) === '') {
                continue;
            }
            $name = MediaServerTitleLocation::searchName($title['title'], $path);
            if ($name === null) {
                continue;
            }
            // The TMDB id Tabularr stores, or the one the folder names, which Emby is asked by
            // before the name, see JellyfinFamilySyncService::locateByProviderIds().
            $folder = FolderIdParser::parse($path);
            $out[$id] = ['title' => $name, 'kind' => $kind, 'title_path' => $path, 'tmdb_id' => $title['tmdb_id'] ?? $folder['tmdb']];
            if ($byProviderIds) {
                $ids = array_filter([
                    'tvdb' => (string) ($title['tvdb_id'] ?? $folder['tvdb'] ?? ''),
                    'tmdb' => (string) ($title['tmdb_id'] ?? $folder['tmdb'] ?? ''),
                ], static fn(string $id): bool => $id !== '' && $id !== '0');
                if ($ids !== []) {
                    $out[$id]['provider_ids'] = $ids;
                }
            }
        }
        return $out;
    }

    /**
     * Searches for the titles by name in batches of
     * {@see SettingsRegistry::MEDIASERVER_MAX_LOCATED_TITLES} and fetches the items each batch
     * finds before the next batch is searched for, without making a library-wide verdict. A
     * title in a server library that costs less to walk, see {@see libraryWalksThatCostLess()},
     * is not searched for, and that library's folders go into `$walkFolders` for the caller's
     * walk. It returns null, and searches for nothing, when the searches pass the item ceiling,
     * so the caller keeps the walk of every library. A pass inside a fence never walks, so it
     * searches whatever the price. `$mayGoOn` is asked before each batch after the first, and
     * when it says no the stats say the pass stopped early.
     * @template TOptions of object
     * @template TSession of object
     * @param MediaServerSyncAdapter<TOptions, TSession> $adapter
     * @param TOptions $options
     * @param array<int, MediaServerInScopeTitle> $candidates
     * @param array<int, MediaServerLocateTitle> $titles
     * @param list<string> $scopePaths
     * @param ?\Closure(): bool $mayGoOn
     * @param list<string> $walkFolders
     */
    private function syncLocatedTitles(MediaServerSyncAdapter $adapter, Connection $connection, MediaServerService $service, int $connectionId, object $options, array $candidates, array $titles, array $scopePaths, WorkProgressListener $progress, ?DeferredMerge $deferredMerge, MediaServerScopeCost $cost, ?\Closure $mayGoOn = null, bool $fenced = false, array &$walkFolders = []): ?MediaServerSyncStats
    {
        $stats = new MediaServerSyncStats();
        $run = $this->openRun($adapter, $connection, $service, $stats, $progress, $scopePaths, false, false, MusicSectionMode::Exclude, $connectionId, fenced: $fenced);
        if ($run === null) {
            return $stats;
        }
        if (!$fenced) {
            $walks = $this->libraryWalksThatCostLess($adapter, $connection, $run, $titles, $cost, $scopePaths);
            if ($walks === null) {
                return null;
            }
            $walkFolders = $walks;
            if ($walks !== []) {
                $titles = array_filter($titles, static fn(array $title): bool => !self::liesInAny($title['title_path'], $walks));
            }
        }
        $notLocated = 0;
        foreach (array_chunk($titles, SettingsRegistry::MEDIASERVER_MAX_LOCATED_TITLES, true) as $index => $batch) {
            if ($index > 0 && $mayGoOn !== null && !$mayGoOn()) {
                $this->logger->verbose(sprintf('%s: the pass stopped between two batches of name searches, because its caller said to stop.', LogText::name($connection->name)), LogCategory::forClass(self::class));
                $stats->stopEarly();
                break;
            }
            $items = $adapter->locateTitles($run, $batch);
            $notLocated += count($batch) - count($items);
            $resolved = [];
            foreach ($items as $id => $titleItems) {
                $resolved[$id] = [...$candidates[$id], 'remote_items' => $titleItems];
            }
            if ($resolved !== []) {
                $stats->absorb($this->syncTargetedTitles($adapter, $connection, $service, $connectionId, $options, $resolved, $scopePaths, false, $progress, $deferredMerge, $mayGoOn));
                if ($stats->stoppedEarly()) {
                    break;
                }
            }
        }
        if ($notLocated > 0 && $stats->getPagesFailed() === 0 && !$stats->stoppedEarly()) {
            $this->logger->info(self::notLocatedLine((string) $connection->id, $notLocated), LogCategory::forClass(self::class));
        }
        return $stats;
    }

    /**
     * The folders, inside the scope, of each server library that costs less to walk than to
     * search for the titles whose folders it holds, priced library by library through
     * {@see MediaServerScopeCost::walkCostsLess()}, or null when the searches pass the item
     * ceiling and every library that holds a title is walked. The server lists its libraries once
     * for this, because a title with no stored id names no library. A library's size is the one an
     * earlier read stored, or, when no read stored one, the count of the files Tabularr indexes in
     * its folders, which the first fill of a library has just indexed. So the first fill of a
     * library walks it and stores its row, and a scan that adds a few titles to a library whose
     * size is stored searches for them. A listing that fails prices nothing, so the search goes on
     * and counts the failure itself. docs/LIBRARY_SCAN_CONTRACT.md "A first fill walks the
     * library" states the rule.
     * @template TOptions of object
     * @template TSession of object
     * @param MediaServerSyncAdapter<TOptions, TSession> $adapter
     * @param array<int, MediaServerLocateTitle> $titles
     * @param list<string> $scopePaths
     * @return list<string>|null
     */
    private function libraryWalksThatCostLess(MediaServerSyncAdapter $adapter, Connection $connection, MediaServerSyncRun $run, array $titles, MediaServerScopeCost $cost, array $scopePaths): ?array
    {
        if ($cost->searchesPassTheCeiling(count($titles))) {
            $this->logger->debug(sprintf(
                '%s: searching for %s titles by name costs more than walking the libraries that hold their folders, so the libraries are walked.',
                $connection->id,
                CountFormatter::format(count($titles)),
            ), LogCategory::forClass(self::class));

            return null;
        }
        $listing = $adapter->listLibraries($run)->log($this->resultHandler, __METHOD__);
        if ($listing->isFailure()) {
            return [];
        }
        $paths = array_values(array_column($titles, 'title_path'));
        $libraries = [];
        foreach ($listing->getValue() as $library) {
            if ($library->id !== '' && $library->kind !== null && self::overlapsAnyPath($library->locations, $run->pathMapper, $paths)) {
                $libraries[$library->id] = $library;
            }
        }
        if ($libraries === []) {
            return [];
        }
        $stored = $cost->libraryFiles(array_map(strval(...), array_keys($libraries)));
        $walkFolders = [];
        foreach ($libraries as $id => $library) {
            $folders = self::foldersInsideScope(self::localFolders($library->locations, $run->pathMapper), $scopePaths);
            if ($folders === []) {
                continue;
            }
            $inside = count(array_filter($paths, static fn(string $path): bool => self::liesInAny($path, $folders)));
            $files = $stored[$id] ?? $this->targetRepository->liveFileCount($folders);
            if (!$cost->walkCostsLess($inside, $files)) {
                continue;
            }
            $walkFolders = [...$walkFolders, ...$folders];
            $this->logger->debug(sprintf(
                '%s library "%s": walking its %s costs less than searching for %s by name, so the library is walked.',
                $connection->id,
                LogText::name($library->label),
                isset($stored[$id]) ? CountFormatter::withNoun($files, 'stored file', 'stored files') : CountFormatter::withNoun($files, 'indexed file', 'indexed files'),
                CountFormatter::withNoun($inside, 'title', 'titles'),
            ), LogCategory::forClass(self::class));
        }

        return array_values(array_unique($walkFolders));
    }

    /**
     * The part of each folder that lies inside the scope: a scope path inside the folder, or the
     * folder itself when a scope path holds it. A walk of those keeps to the scope, as a walk of
     * the dispatch's own paths does.
     *
     * @param list<string> $folders
     * @param list<string> $scopePaths
     * @return list<string>
     */
    private static function foldersInsideScope(array $folders, array $scopePaths): array
    {
        $inside = [];
        foreach ($folders as $folder) {
            foreach ($scopePaths as $scope) {
                if (PathNormalizer::isAncestorOrEqualOnDisk($folder, $scope)) {
                    $inside[PathNormalizer::normalize($scope)] = true;
                } elseif (PathNormalizer::isAncestorOrEqualOnDisk($scope, $folder)) {
                    $inside[PathNormalizer::normalize($folder)] = true;
                }
            }
        }
        unset($inside['']);

        return array_map(strval(...), array_keys($inside));
    }

    /** @param list<string> $folders */
    private static function liesInAny(string $path, array $folders): bool
    {
        return array_any($folders, static fn(string $folder): bool => PathNormalizer::isAncestorOrEqualOnDisk($folder, $path));
    }

    /**
     * Fetches by the ids a change feed gave each candidate title it named, which stand in for the
     * name search, so a movie whose file was replaced under a new item id is read with one
     * request. Every id the feed gave a title is fetched, because a movie folder that holds two
     * release files is two movie items on Jellyfin and Emby, and a fetch of one of them would
     * leave the other file with no row while the title counts as read. The ids belong to the one
     * library of the title's kind whose folders hold the
     * title, and a title with two such libraries, or none, is left to the search, because the
     * library of the id cannot be told. A title with no kind, which a library path with no media
     * type and no media manager gives, takes the kind of the one server library of any kind that
     * holds its folder, when that kind is one a read by id fetches. When two libraries hold the
     * folder, or none does, its kind cannot be told, so the title is left to the walk, because the
     * search by name needs a kind as well. Null means no candidate had an id. Otherwise the answer
     * holds the titles the fetch read, which leave the search, and the fetch's stats. A title
     * whose id the server no longer holds stays a candidate.
     *
     * @template TOptions of object
     * @template TSession of object
     * @param MediaServerSyncAdapter<TOptions, TSession> $adapter
     * @param TOptions $options
     * @param array<int, MediaServerInScopeTitle> $candidates
     * @param array<string, list<string>> $itemIds the feed's ids of a title, by title folder
     * @param list<string> $scopePaths
     * @return array{0: array<int, true>, 1: MediaServerSyncStats}|null
     */
    private function syncFeedPlacedTitles(MediaServerSyncAdapter $adapter, Connection $connection, MediaServerService $service, int $connectionId, object $options, array $candidates, array $itemIds, array $scopePaths, WorkProgressListener $progress, ?DeferredMerge $deferredMerge, ?\Closure $mayGoOn): ?array
    {
        /** @var array<string, list<string>> $byPath */
        $byPath = [];
        foreach ($itemIds as $path => $ids) {
            $ids = array_values(array_unique(array_filter($ids, static fn(string $id): bool => $id !== '')));
            if ($ids !== []) {
                $normalized = PathNormalizer::normalize((string) $path);
                $byPath[$normalized] = array_values(array_unique([...$byPath[$normalized] ?? [], ...$ids]));
            }
        }
        $wanted = [];
        foreach ($candidates as $titleId => $title) {
            $path = $title['title_path'];
            $kind = MediaKind::fromTitleKind($title['kind']);
            $ids = $path === null ? null : $byPath[PathNormalizer::normalize($path)] ?? null;
            if ($ids !== null && ($title['kind'] === null || in_array($kind, self::TARGETABLE_KINDS, true))) {
                $wanted[$titleId] = [$ids, $kind];
            }
        }
        if ($wanted === []) {
            return null;
        }

        $stats = new MediaServerSyncStats();
        $run = $this->openRun($adapter, $connection, $service, $stats, $progress, $scopePaths, false, false, MusicSectionMode::Exclude, $connectionId);
        if ($run === null) {
            return [[], $stats];
        }
        $libraries = $adapter->listLibraries($run)->log($this->resultHandler, __METHOD__);
        if ($libraries->isFailure()) {
            $stats->incrementPagesFailed();
            self::keepFailure($stats, $libraries);

            return [[], $stats];
        }
        $resolved = [];
        $libraryFolders = [];
        foreach ($libraries->getValue() as $library) {
            $libraryFolders[$library->id] = self::libraryFolders($library, $run->pathMapper);
        }
        foreach ($wanted as $titleId => [$ids, $kind]) {
            $path = (string) $candidates[$titleId]['title_path'];
            $holding = array_values(array_filter(
                $libraries->getValue(),
                static fn(MediaServerLibrary $library): bool => $library->id !== '' && ($kind === null || $library->kind === $kind)
                    && $libraryFolders[$library->id]->overlaps($path),
            ));
            $libraryKind = count($holding) === 1 ? $holding[0]->kind : null;
            if ($libraryKind !== null && in_array($libraryKind, self::TARGETABLE_KINDS, true)) {
                $resolved[$titleId] = [...$candidates[$titleId], 'remote_items' => array_map(static fn(string $id): array => [
                    'remote_id' => $id,
                    'library_type' => $libraryKind->titleKind(),
                    'remote_library_id' => $holding[0]->id,
                ], $ids)];
            }
        }
        if ($resolved === []) {
            return [[], $stats];
        }
        $this->logger->debug(sprintf(
            '%s: %s %s fetched by the ID the change feed gave, with no search by name.',
            $connection->id,
            CountFormatter::withNoun(count($resolved), 'title', 'titles'),
            count($resolved) === 1 ? 'is' : 'are',
        ), LogCategory::forClass(self::class));
        $fetched = $this->syncTargetedTitles($adapter, $connection, $service, $connectionId, $options, $resolved, $scopePaths, false, $progress, $deferredMerge, $mayGoOn);
        $stats->absorb($fetched);

        return [array_fill_keys(array_keys(array_diff_key($resolved, array_flip($fetched->getGoneTitleIds()))), true), $stats];
    }

    /**
     * Walks one connection's libraries.
     *
     * @template TOptions of object
     * @template TSession of object
     * @param MediaServerSyncAdapter<TOptions, TSession> $adapter
     * @param TOptions $options
     * @param list<string>|null $scopePaths when non-null, only libraries overlapping one of
     *        these local paths are walked. Null walks the whole app-overlapping library set.
     * @param bool $sweep whether to run the scoped stale sweep after a complete run. False
     *        for a plain scan's pass, which never sweeps.
     * @param bool $respectWatermark whether to skip a library whose freshness watermark is
     *        unchanged. A force refresh or a full sync passes false and always walks, and
     *        still advances the watermark after each complete walk.
     * @param DeferredMerge|null $deferredMerge See {@see syncScopedForPaths()}.
     * @param ?\Closure(): bool $mayGoOn asked before each library this pass walks after its
     *        first. When it says no, the pass walks no further library and its stats say so.
     * @param list<string> $feedTitlePaths titles a change feed named, whose library is walked
     *        whatever its stamp says, because Jellyfin and Emby stamp a library with its newest
     *        item, which an edit of an item already there leaves as it was.
     * @param MediaServerWalkCover|null $cover what the connection's change feed, read up to the
     *        present, lets the walk leave out of its checks for new files, see
     *        {@see MediaServerWalkCover}. Null keeps those checks whole.
     * @param bool $serverWide whether the pass also does what concerns every library of the
     *        server: forgetting the records of the libraries it no longer lists, removing their
     *        rows in a sweep, and judging whether the server matches Tabularr's libraries. A
     *        pass over the libraries a scan over selected paths holds whole does none of it,
     *        because it reads only those libraries.
     * @param array<string, list<string>> $feedItemIds every id the change feed gave a title, by
     *        title folder, which a music read asks the server for by album, as Plex's read of
     *        named albums does.
     */
    public function syncConnection(
        MediaServerSyncAdapter $adapter,
        Connection             $connection,
        object                 $options,
        ?array                 $scopePaths,
        bool                   $sweep,
        bool                   $respectWatermark,
        ?WorkProgressListener  $progress,
        MusicSectionMode       $musicSections,
        ?DeferredMerge         $deferredMerge = null,
        ?\Closure              $mayGoOn = null,
        array                  $feedTitlePaths = [],
        ?MediaServerWalkCover  $cover = null,
        bool                   $fenced = false,
        bool                   $serverWide = true,
        array                  $feedItemIds = [],
    ): MediaServerSyncStats {
        $stats = new MediaServerSyncStats();
        $progress ??= new NullWorkProgress();

        // The service is read off the connection rather than passed beside it. The `service`
        // stamped on every satellite row comes from the same field that selected the
        // connection, so an Emby connection cannot be walked into `service = 'jellyfin'` rows
        // by a caller that got an argument wrong.
        $service = MediaServerService::tryFrom($connection->type);
        if ($service === null || !in_array($service->value, $adapter->types(), true)) {
            $stats->incrementPagesFailed();
            $this->logger->error('Connection ' . $connection->id . ' has type "' . $connection->type . '", which this sync does not support.', LogCategory::forClass(self::class));
            return $stats;
        }

        $run = $this->openRun($adapter, $connection, $service, $stats, $progress, $scopePaths, $sweep, $respectWatermark, $musicSections, cover: $cover, fenced: $fenced, feedItemIds: $feedItemIds);
        if ($run === null) {
            return $stats;
        }
        $connectionId = $run->connectionId;

        $session = $adapter->openWalk($run, $options);

        $librariesResult = $adapter->listLibraries($run);
        $this->resultHandler->log($librariesResult, __METHOD__);
        if ($librariesResult->isFailure()) {
            $stats->incrementPagesFailed();
            self::keepFailure($stats, $librariesResult);
            $this->logger->error('Library listing failed for ' . $connection->id . ': ' . $librariesResult->getMessage(), LogCategory::forClass(self::class));
            return $stats;
        }

        // Libraries this run walked completely, which is the sweep scope. A scoped pass walks
        // a subset, and the sweep must not delete a library it did not touch.
        /** @var list<string> $walkedLibraryIds */
        $walkedLibraryIds = [];
        // Every library the server reports, of every kind and whatever the scope, which
        // drives the registry prune.
        /** @var list<string> $reportedLibraryIds */
        $reportedLibraryIds = [];
        // Titles that lost rows to the sweep of one library a pass that does not sweep proved
        // it saw in full, for the merge.
        /** @var list<int> $provenSweptTitleIds */
        $provenSweptTitleIds = [];
        // The folders of the libraries the server answered for in full, for the renamed files it gave
        // no answer for before.
        /** @var list<string> $answeredFolders */
        $answeredFolders = [];
        // Read on every pass. The force pass never consults the freshness gate, and the
        // Jellyfin family still needs each library's incremental baseline from it.
        $storedStates = $this->libraryRepository->getLibraryStates($connectionId);

        // Libraries are the unit of progress. They are the only granularity known before a
        // library is opened, and a long pass needs the bar to move per library. Only a library
        // of a supported kind on this side of the music split counts, so a music pass spends its
        // whole share on the music sections rather than on libraries it skips at once.
        $libraries = $librariesResult->getValue();
        $this->refreshLibraryNames($connectionId, $libraries, $run->runNow);
        $libraryTotal = 0;
        foreach ($libraries as $library) {
            if ($library->id !== '' && $library->kind !== null && $musicSections->allows($library->kind)) {
                $libraryTotal++;
            }
        }
        $librariesSeen = 0;
        $progress->advance(0, $libraryTotal);

        /** @var array<string, list<string>> $overlapMisses library label to its reported locations */
        $overlapMisses = [];
        // Libraries that overlap an app library path, whatever this pass then did with them,
        // for the match verdict. See recordMatchVerdict().
        $overlapping = 0;
        // Whether a library was walked, so the caller's check is asked only between two walks.
        $walkedOne = false;

        foreach ($libraries as $library) {
            if ($library->id === '') {
                continue;
            }
            $reportedLibraryIds[] = $library->id;

            if ($library->kind === null) {
                $this->logger->debug('Skipping unsupported library type "' . $library->type . '" (' . LogText::name($library->label) . ').', LogCategory::forClass(self::class));
                $stats->incrementSectionsSkipped();
                continue;
            }

            // The music split is taken before the freshness probe and the walk, so a skipped
            // library's watermark and incremental baseline are left as they were. Stamping
            // either here would let a deferred library look covered to every later scan.
            if (!$musicSections->allows($library->kind)) {
                $this->logger->debug(sprintf('library "%s": held for the music-library split — skipped, watermark untouched.', LogText::name($library->label)), LogCategory::forClass(self::class));
                $stats->incrementSectionsSkipped();
                if (self::overlapsAppLibrary($library, $run)) {
                    $overlapping++;
                }
                continue;
            }

            // Reported before walking: `$librariesSeen` libraries are finished and this one
            // is being opened now.
            $progress->advance($librariesSeen, $libraryTotal, $run->progressName($library->name));
            $librariesSeen++;

            // Decorate the app's own library only.
            if (!self::overlapsAppLibrary($library, $run)) {
                $this->logger->debug(sprintf('library "%s": no app-library overlap — skipped.', LogText::name($library->label)), LogCategory::forClass(self::class));
                // Kept so a connection that skipped every library can say why once, in the
                // vocabulary of the comparison. See MediaServerOverlapDiagnostic.
                $overlapMisses[$library->label] = $library->locations;
                $stats->incrementSectionsSkipped();
                continue;
            }
            $overlapping++;
            if ($scopePaths !== null && !self::overlapsAnyPath($library->locations, $run->pathMapper, $scopePaths)) {
                // Counted and logged rather than a bare `continue`. A pass that skipped every
                // library here would otherwise summarize as `libraries_walked=0
                // libraries_fresh=0 libraries_skipped=0` and read like a broken run.
                $this->logger->debug(sprintf('library "%s": outside the scanned scope — skipped.', LogText::name($library->label)), LogCategory::forClass(self::class));
                $stats->incrementSectionsOutOfScope();
                continue;
            }
            // The pass reads this library from here on, by its stamp or by a walk, which a scan's
            // settle needs to close a first fill, see MediaServerLibraryFills::close().
            $stats->noteReadFolders(self::readFoldersOf($library, $run->pathMapper));

            // A library that holds a title the change feed named is read as Get Recent Changes
            // from Managers and Servers reads it, with no regard to its stamp.
            $heedStamp = $respectWatermark && ($feedTitlePaths === [] || !self::overlapsAnyPath($library->locations, $run->pathMapper, $feedTitlePaths));
            // A fenced pass asks nothing about a whole library, so it reads no stamp.
            $reportedState = $fenced ? null : $adapter->reportedState($session, $run, $library, $heedStamp);
            $stored = $storedStates[$library->id] ?? null;

            // The freshness gate runs on a plain scan only. New satellite data can exist only
            // when the server itself changed, so an unchanged library has nothing to fill.
            // `hasFreshnessSignal()` keeps two all-null tuples from comparing fresh forever,
            // which would pin a library to never being re-walked.
            if ($heedStamp && $reportedState !== null && $reportedState->hasFreshnessSignal()
                && $stored !== null && $stored->isFreshAgainst($reportedState)) {
                // The app's tracked scope can grow under an unchanged library, through a new
                // library path or a scan that registered files the server indexed long ago.
                // Those titles are decorated only during a walk.
                if (!$this->appScopeGrewSince($library, $run, $stored->lastWalkedAt)) {
                    $this->logger->debug(sprintf('library "%s": watermark unchanged — walk skipped.', LogText::name($library->label)), LogCategory::forClass(self::class));
                    $stats->incrementSectionsFresh();
                    continue;
                }
                $this->logger->debug(sprintf('library "%s": watermark unchanged but Tabularr tracked new files since the last walk — walking.', LogText::name($library->label)), LogCategory::forClass(self::class));
            }

            if ($walkedOne && $mayGoOn !== null && !$mayGoOn()) {
                $this->logger->verbose(sprintf('%s: the pass stopped before library "%s", because its caller said to stop.', LogText::name($connection->name), LogText::name($library->label)), LogCategory::forClass(self::class));
                $stats->stopEarly();
                break;
            }
            $walkedOne = true;

            // The watermark advances only when no page of this library failed, so a
            // mid-walk failure leaves it unchanged and the next scan re-walks.
            $pagesFailedBefore = $stats->getPagesFailed();
            $unplacedBefore = $stats->getEntriesUnplaced();
            $walk = $adapter->walkLibrary($session, $run, $library, $stored, $reportedState);
            // A page this walk failed belongs to this library, so a scan keeps open the record of
            // this library alone and closes those of the libraries the pass read in full.
            $stats->placeFailedPages($stats->getPagesFailed() - $pagesFailedBefore, self::localFolders($library->locations, $run->pathMapper));
            $unplaced = $stats->getEntriesUnplaced() - $unplacedBefore;
            if ($unplaced > 0) {
                $this->logger->info(self::unplacedLine($connection->name, $library->label, $unplaced, $service->label()), LogCategory::forClass(self::class));
            }
            // A check of each show that read every show it had to stores the library's stamps
            // and keeps the time of the last full walk, see MediaServerLibraryWalk::checked().
            if ($walk->checkedStamps !== null && !$fenced && $stats->getPagesFailed() === $pagesFailedBefore) {
                $this->libraryRepository->updateCheckedStamps($connectionId, $walk->checkedStamps, $run->runNow)
                    ->log($this->resultHandler, __METHOD__);
            }
            // A walk that answered every change of the library up to its start and read every page
            // is noted, which Get Recent Changes from Managers and Servers relies on to read a
            // library at most once a run, see RecentChangesSync::readAndAct() and
            // MediaServerLibraryWalk.
            if ($walk->answeredEveryChange && !$fenced && $stats->getPagesFailed() === $pagesFailedBefore) {
                $stats->noteWalkedFolders(self::localFolders($library->locations, $run->pathMapper));
            }
            if (($walk->complete || $walk->answeredEveryChange) && !$fenced && $stats->getPagesFailed() === $pagesFailedBefore) {
                $answeredFolders = [...$answeredFolders, ...self::localFolders($library->locations, $run->pathMapper)];
            }
            // A fenced pass reads part of a library at most, so no walk of it is complete and no
            // stamp of the library moves.
            if (!$walk->complete || $fenced) {
                continue;
            }
            $walkedLibraryIds[] = $library->id;
            if ($walk->watermark !== null && $stats->getPagesFailed() === $pagesFailedBefore) {
                $state = $walk->watermark;
                if ($walk->sweptWatermark !== null && !$sweep) {
                    $provenSweptTitleIds = [...$provenSweptTitleIds, ...$this->sweepProvenLibrary($run, $connection, $library, $stats, $progress)];
                    // The baseline describes the library as the walk saw it only once no stale
                    // row is left, so a sweep that failed in part keeps the stored one.
                    if (!$this->sweepRepository->hasStaleRows($connectionId, $run->runNow, $library->id)) {
                        $state = $walk->sweptWatermark;
                    }
                }
                $this->libraryRepository->upsertLibraryState($connectionId, $service, $state, $run->runNow)
                    ->log($this->resultHandler, __METHOD__);
            }
        }

        $progress->advance($libraryTotal, $libraryTotal, 'finishing up');

        $adapter->finishWalks($session, $run);

        // A song the server numbers differently from its track was attached to the track it
        // sits on alone, and its album is decided again with the server's numbers in hand.
        // The albums it relinks are touched already, so the merge below covers them.
        $renumberedAlbumIds = $stats->getRenumberedAlbumIds();
        if ($renumberedAlbumIds !== []) {
            $this->musicTagIdentityRefiner->refineTitles($renumberedAlbumIds)->log($this->resultHandler, __METHOD__);
        }

        // The complete reported list drives the prune, so it is correct on a scoped pass
        // that walked only some libraries. A fenced pass moves no record of a library, and a
        // pass over the libraries a scan holds whole leaves the records of the others.
        if (!$fenced && $serverWide) {
            $this->libraryRepository->pruneLibrariesNotIn($connectionId, $reportedLibraryIds)->log($this->resultHandler, __METHOD__);
        }

        // The stale sweep deletes rows this run did not see, and only when the run fetched
        // every page. A failed fetch leaves rows unseen that the server still has, and
        // sweeping then mass-deletes real data. Titles that lose rows have changed too,
        // so they join the merge scope, collected before the deletes, which is the only
        // moment they are still identifiable.
        $sweptTitleIds = [];
        if ($stats->getPagesFailed() > 0) {
            // The Events page shows this line to a person, so it names the connection as the
            // Connections page does and says what the next run does. A page counts here when the
            // server did not answer it, a write of it failed, or its listing changed twice.
            $this->logger->warning(sprintf(
                'Tabularr could not finish %s of the pages it read from %s in this run, so it removed nothing it could not check, and it did not mark the libraries of those pages as read, so the next run reads them again.',
                CountFormatter::format($stats->getPagesFailed()),
                ConnectionTypeCatalog::displayName($connection->name, $connection->type),
            ), LogCategory::forClass(self::class));
        } elseif (!$sweep || $fenced) {
            $this->logger->debug($connection->id . ' scoped incremental pass — stale sweep skipped by design.', LogCategory::forClass(self::class));
        } else {
            // Named, because this runs after the page counter has stopped moving and can take
            // minutes on a large connection.
            LineChange::before($progress);
            $progress->note('forgetting the items the server no longer lists');
            // A library removed on the server is never walked again, so its rows join the
            // sweep here, and none of them was seen, so all of them go. A pass over the
            // libraries a scan holds whole cannot tell which library a removed one served, so
            // it leaves them to a scan of every library.
            $removedLibraryIds = $serverWide ? $this->sweepRepository->removedLibraryIds($connectionId, $reportedLibraryIds) : [];
            if ($removedLibraryIds !== []) {
                $this->logger->info(sprintf(
                    '%s no longer lists %s, so Tabularr removes the details it kept from %s.',
                    ConnectionTypeCatalog::displayName($connection->name, $connection->type),
                    CountFormatter::withNoun(count($removedLibraryIds), 'library that it listed before', 'libraries that it listed before'),
                    count($removedLibraryIds) === 1 ? 'that library' : 'those libraries',
                ), LogCategory::forClass(self::class));
            }
            $sweepScope = [...$walkedLibraryIds, ...$removedLibraryIds];
            $sweptTitleIds = $this->sweepRepository->titleIdsWithStaleRows($connectionId, $run->runNow, $sweepScope);
            $sweepResult = $this->sweepRepository->sweepStale($connectionId, $run->runNow, $sweepScope);
            $this->resultHandler->log($sweepResult, __METHOD__);
            $stats->setSwept($sweepResult->isSuccess() ? $sweepResult->getValue() : 0);
            $stats->changedRows()->titles($sweptTitleIds);
        }
        $this->sweepRepository->forgetSeenRows($connectionId, $run->runNow)->log($this->resultHandler, __METHOD__);
        $this->recountLabels($connectionId, $stats);

        // The merge covers the titles this run touched or swept rather than the connection's
        // whole decorated set, so a plain scan that changes three titles does not
        // re-materialize 47k. A run that walked nothing merges nothing.
        // A series whose renamed files the server gave no answer for before joins it, because its marks
        // stood still until this read.
        $answeredTitleIds = $this->answered($connectionId, [], FolderRoots::of($answeredFolders), $run->runNow);
        $mergeScope = array_values(array_unique(array_merge($stats->getTouchedTitleIds(), $sweptTitleIds, $provenSweptTitleIds, $answeredTitleIds)));
        if ($mergeScope === []) {
            $this->logger->debug($connection->id . ' — no titles touched or swept; merge skipped.', LogCategory::forClass(self::class));
        } else {
            MergeProgress::mergeTitlesOrDefer($this->metadataMergeService, $mergeScope, $progress, $deferredMerge, $stats->changedRows())
                ->log($this->resultHandler, __METHOD__);
        }

        $this->logger->verbose(sprintf(
            'Finished syncing %s: read %d libraries, found %d fresh libraries, skipped %d libraries and left %s libraries outside the scope. Read %d titles, %s volumes, %s entries and %d files. Found %d unmatched files and %d paths outside the library. Removed %d stale records, linked %d people and enriched %d titles, %d entries and %d files, with %d page fetch failures.',
            LogText::name($connection->name),
            count($walkedLibraryIds),
            $stats->getSectionsFresh(),
            $stats->getSectionsSkipped(),
            CountFormatter::format($stats->getSectionsOutOfScope()),
            $stats->getTitles(),
            CountFormatter::format($stats->getGroups()),
            CountFormatter::format($stats->getMembers()),
            $stats->getFiles(),
            $stats->getUnmatchedFiles(),
            $stats->getFilesOutsidePaths(),
            $stats->getSwept(),
            $stats->getPeopleLinks(),
            $stats->getTitlesEnriched(),
            $stats->getEntriesEnriched(),
            $stats->getFilesEnriched(),
            $stats->getPagesFailed(),
        ), LogCategory::forClass(self::class));

        // Nothing walked, nothing fresh and every library rejected by the overlap gate means
        // this connection cannot decorate anything as configured, and the per-library debug
        // lines that explain why are off by default.
        if ($walkedLibraryIds === [] && $stats->getSectionsFresh() === 0 && $overlapMisses !== []) {
            $this->logger->warning(MediaServerOverlapDiagnostic::message(
                ConnectionTypeCatalog::displayName($connection->name, $connection->type),
                $overlapMisses,
                $run->pathMapper,
                $run->servedPaths->paths,
            ), LogCategory::forClass(self::class));
        }

        // A fenced pass, and a pass over the libraries a scan holds whole, read too little of the
        // server to say whether it matches Tabularr's libraries.
        if (!$fenced && $serverWide) {
            $this->recordMatchVerdict($connection, $connectionId, $run->servedPaths->paths !== [], $stats, $overlapping, count($walkedLibraryIds), $overlapMisses !== [], $run->runNow);
        }

        return $stats;
    }

    /**
     * Removes the stale rows of one library on a pass that does not sweep, after a walk of it
     * proved it saw every item the server counts, and returns the titles that lost rows, for the
     * merge. Only the adapter's walk decides that a library may be swept this way; see
     * {@see MediaServerLibraryWalk::completeAndSweepable()}. A failed page in another library does
     * not stop it, because this sweep reaches only the library the walk proved.
     *
     * @return list<int>
     */
    private function sweepProvenLibrary(MediaServerSyncRun $run, Connection $connection, MediaServerLibrary $library, MediaServerSyncStats $stats, WorkProgressListener $progress): array
    {
        LineChange::before($progress);
        $progress->note(sprintf('forgetting the items no longer listed in %s', $run->progressName($library->name)));
        $titleIds = $this->sweepRepository->titleIdsWithStaleRows($run->connectionId, $run->runNow, [$library->id]);
        $swept = $this->sweepRepository->sweepStale($run->connectionId, $run->runNow, [$library->id]);
        $this->resultHandler->log($swept, __METHOD__);
        $removed = $swept->isSuccess() ? $swept->getValue() : 0;
        $stats->setSwept($stats->getSwept() + $removed);
        $stats->changedRows()->titles($titleIds);
        $this->logger->info(sprintf(
            '%s library "%s": the full walk the count check started saw every item the server counts, so it removed %s of items the server no longer lists.',
            LogText::name($connection->name),
            LogText::name($library->label),
            CountFormatter::withNoun($removed, 'row', 'rows'),
        ), LogCategory::forClass(self::class));

        return $titleIds;
    }

    /**
     * Records whether this run showed the connection matching no file at all, for
     * {@see \App\MediaServer\Health\MediaServerNoMatchHealthCheck}. Any pass, scoped or full,
     * records what it read, so Scan & Update raises and clears it without a walk of its own.
     *
     * Any matched file clears the record, and so does a connection bound to no library path.
     * A run with a failed page leaves it as it was. A miss needs one of two facts that hold
     * for the whole connection. Either no library the server lists overlaps an app library
     * path, which the complete listing shows whatever the scope. Or every overlapping library
     * was read completely in this run and none of its files matched. A library outside the
     * scope, fresh, held for the music split or read narrowed leaves that second fact unknown.
     * A recorded miss ends the connection's owed reads, because no read of it lists a file
     * until the check clears.
     */
    private function recordMatchVerdict(
        Connection           $connection,
        int                  $connectionId,
        bool                 $bound,
        MediaServerSyncStats $stats,
        int                  $overlapping,
        int                  $walkedComplete,
        bool                 $overlapMissed,
        string               $now,
    ): void {
        if ($stats->getFiles() > 0 || !$bound) {
            $this->unmatchedSyncs->clear($connection->id)->log($this->resultHandler, __METHOD__);
            return;
        }
        if ($stats->getPagesFailed() > 0) {
            return;
        }
        $nothingOverlapped = $overlapping === 0 && $overlapMissed;
        $nothingMatched = $overlapping > 0 && $walkedComplete === $overlapping && $stats->getUnmatchedFiles() > 0;
        if ($nothingOverlapped || $nothingMatched) {
            $this->unmatchedSyncs->recordMiss($connection->id, $now)->log($this->resultHandler, __METHOD__);
            $ended = $this->owedReads->forgetConnection($connectionId)->log($this->resultHandler, __METHOD__);
            // A walk that matched nothing proves no file absent, so the absences go with the reads.
            $this->targetRepository->forgetFileAbsences($connectionId)->log($this->resultHandler, __METHOD__);
            if ($ended->isSuccess() && $ended->getValue() > 0) {
                $this->logger->verbose(sprintf(
                    '%s matched no file, so its %s ended until it matches one.',
                    $connection->id,
                    CountFormatter::withNoun($ended->getValue(), 'owed read', 'owed reads'),
                ), LogCategory::forClass(self::class));
            }
        }
    }

    /**
     * Syncs a small set of already-synced titles by fetching each remote item by its stored
     * remote id rather than walking the library that holds it, then sweeps and merges them.
     *
     * An item whose fetch fails increments `pagesFailed` and drops out of the swept set. The
     * force pass's sweep runs only when nothing failed and reaches only the libraries each
     * title was fetched from, the plain pass never sweeps, and the merge covers the cleanly
     * fetched titles. Library watermarks are untouched, because a targeted fetch never walks
     * a library end to end.
     *
     * The titles are fetched in batches of about
     * {@see SettingsRegistry::MEDIASERVER_TARGETED_STOP_BATCH_SECONDS} each, and `$mayGoOn` is
     * asked before each batch after the first, so a caller with a time limit learns within one
     * batch that the limit passed. A read that stops there keeps
     * what it fetched and says so in its stats. The progress the adapter reports for each batch
     * is counted onto the whole read, so the line counts up to every title rather than to one
     * batch.
     *
     * @template TOptions of object
     * @template TSession of object
     * @param MediaServerSyncAdapter<TOptions, TSession> $adapter
     * @param TOptions $options
     * @param array<int, MediaServerInScopeTitle> $resolved keyed by media_title_id
     * @param list<string> $scopePaths the scanned paths, as context for logs
     */
    private function syncTargetedTitles(
        MediaServerSyncAdapter $adapter,
        Connection             $connection,
        MediaServerService     $service,
        int                    $connectionId,
        object                 $options,
        array                  $resolved,
        array                  $scopePaths,
        bool                   $sweep,
        WorkProgressListener   $progress,
        ?DeferredMerge         $deferredMerge,
        ?\Closure              $mayGoOn = null,
    ): MediaServerSyncStats {
        $stats = new MediaServerSyncStats();
        $batches = self::targetedBatches($resolved, $service);
        $batchProgress = new MediaServerBatchProgress($progress->advance(...), $progress->note(...), array_sum(array_map(static fn(array $title): int => count($title['remote_items']), $resolved)));
        $run = $this->openRun($adapter, $connection, $service, $stats, $batchProgress, $scopePaths, $sweep, false, MusicSectionMode::Exclude, $connectionId);
        if ($run === null) {
            return $stats;
        }

        $fetched = [];
        foreach ($batches as $index => $batch) {
            if ($index > 0 && $mayGoOn !== null && !$mayGoOn()) {
                $this->logger->verbose(sprintf(
                    '%s: the read by ID stopped after %s of %s titles, because its caller said to stop.',
                    LogText::name($connection->name),
                    CountFormatter::format(count(self::fetchedTitleIds($fetched))),
                    CountFormatter::format(count($resolved)),
                ), LogCategory::forClass(self::class));
                $stats->stopEarly();
                break;
            }
            $batchProgress->nextBatch();
            array_push($fetched, ...$adapter->syncTargetedTitles($run, $batch, $options));
        }
        $fetchedTitleIds = self::fetchedTitleIds($fetched);
        $sweepable = self::sweepablePairs($fetched);
        // A title the server answered for by its ID is a read of the server library that holds it,
        // which a scan's settle needs to close a first fill, see MediaServerLibraryFills::close().
        $stats->noteReadFolders(array_values(array_filter(array_map(
            static fn(int $titleId): string => trim((string) ($resolved[$titleId]['title_path'] ?? '')),
            array_diff($fetchedTitleIds, $stats->getGoneTitleIds()),
        ), static fn(string $path): bool => $path !== '')));

        // A title row whose id the server answered it no longer holds goes now, in a plain pass
        // too, because a full pass may be far off and every read of the title would ask for the
        // gone id again. An adapter records a gone id only from such an answer, never from a
        // request that failed, so a timeout or a server that is down removes nothing.
        $goneRows = $this->sweepRepository->removeGoneTitleRows($connectionId, $stats->getGoneRemoteIds());
        $this->resultHandler->log($goneRows, __METHOD__);
        $swept = $goneRows->isSuccess() ? $goneRows->getValue() : 0;
        if ($swept > 0) {
            $stats->setSwept($swept);
            $stats->changedRows()->titles($stats->getGoneTitleIds());
            $this->logger->verbose(sprintf(
                '%s no longer holds the item of %s it was asked for by ID, so Tabularr removed %s.',
                LogText::name($connection->name),
                CountFormatter::withNoun(count($stats->getGoneTitleIds()), 'title', 'titles'),
                CountFormatter::withNoun($swept, 'row', 'rows'),
            ), LogCategory::forClass(self::class));
        }

        if ($stats->getPagesFailed() > 0) {
            // Shown on the Events page, as the walk's line is. A title left out of what was
            // fetched is read again by the next pass that names it, so the sentence promises no more.
            $name = ConnectionTypeCatalog::displayName($connection->name, $connection->type);
            $this->logger->warning(sprintf(
                'Tabularr could not finish %s of the requests for the titles it read from %s by themselves in this run, so it removed nothing it could not check, and it did not mark those titles as read, so a later read of them asks %s again.',
                CountFormatter::format($stats->getPagesFailed()),
                LogText::name($name),
                LogText::name($name),
            ), LogCategory::forClass(self::class));
        } elseif (!$sweep) {
            $this->logger->debug($connection->id . ' targeted plain pass — stale sweep skipped by design.', LogCategory::forClass(self::class));
        } elseif ($sweepable !== []) {
            $sweepResult = $this->sweepRepository->sweepStaleForTitleLibraries($connectionId, $run->runNow, $sweepable);
            $this->resultHandler->log($sweepResult, __METHOD__);
            $sweptStale = $sweepResult->isSuccess() ? $sweepResult->getValue() : 0;
            $swept += $sweptStale;
            $stats->setSwept($swept);
            if ($sweptStale > 0) {
                // The sweep counts its rows and names no title, so every title it covered counts.
                $stats->changedRows()->titles($fetchedTitleIds);
            }
        }
        $this->sweepRepository->forgetSeenRows($connectionId, $run->runNow)->log($this->resultHandler, __METHOD__);
        $this->recountLabels($connectionId, $stats);

        // A series whose renamed files the server gave no answer for before is judged again by its merge.
        $answeredTitleIds = $this->answered($connectionId, $fetchedTitleIds, FolderRoots::of([]), $run->runNow);
        if ($stats->getTitles() === 0 && $stats->getMembers() === 0 && $stats->getFiles() === 0 && $swept === 0 && $answeredTitleIds === []) {
            $this->logger->debug($connection->id . ' targeted pass — nothing upserted/swept; merge skipped.', LogCategory::forClass(self::class));
        } else {
            MergeProgress::mergeTitlesOrDefer($this->metadataMergeService, $fetchedTitleIds, $progress, $deferredMerge, $stats->changedRows())
                ->log($this->resultHandler, __METHOD__);
        }

        $this->logger->verbose(sprintf(
            'Finished targeted sync for %s across %s folders: fetched %d titles and %s items. Read %d titles, %s volumes, %s entries and %d files. Found %d unmatched files and %d paths outside the library. Removed %d stale records and linked %d people, with %d page fetch failures.',
            LogText::name($connection->name),
            CountFormatter::format(count($scopePaths)),
            count($fetchedTitleIds),
            CountFormatter::format(count($fetched)),
            $stats->getTitles(),
            CountFormatter::format($stats->getGroups()),
            CountFormatter::format($stats->getMembers()),
            $stats->getFiles(),
            $stats->getUnmatchedFiles(),
            $stats->getFilesOutsidePaths(),
            $stats->getSwept(),
            $stats->getPeopleLinks(),
            $stats->getPagesFailed(),
        ), LogCategory::forClass(self::class));

        return $stats;
    }

    /**
     * The series whose renamed files the server gave no answer for before, and answered in this pass,
     * see {@see MediaServerOwedReadRepository::answered()}.
     *
     * @param list<int> $titleIds
     * @return list<int>
     */
    private function answered(int $connectionId, array $titleIds, FolderRoots $folders, string $startedAt): array
    {
        $answered = $this->owedReads->answered($connectionId, $titleIds, $folders, $startedAt)->log($this->resultHandler, __METHOD__);

        return $answered->isSuccess() ? $answered->getValue() : [];
    }

    /**
     * The titles of a read by id in batches of about
     * {@see SettingsRegistry::MEDIASERVER_TARGETED_STOP_BATCH_SECONDS} each, at the service's
     * measured cost of fetching one item by id, so a caller with a time limit is asked about
     * as often on every server. A title is never split between two batches.
     *
     * @param array<int, MediaServerInScopeTitle> $resolved
     * @return list<array<int, MediaServerInScopeTitle>>
     */
    private static function targetedBatches(array $resolved, MediaServerService $service): array
    {
        $most = SettingsRegistry::MEDIASERVER_TARGETED_STOP_BATCH_SECONDS * 1_000_000;
        $itemCost = max(1, $service->scopeCosts()->targetedItemMicroseconds);
        $batches = [];
        $batch = [];
        $cost = 0;
        foreach ($resolved as $mediaTitleId => $title) {
            $batch[$mediaTitleId] = $title;
            $cost += max(1, count($title['remote_items'])) * $itemCost;
            if ($cost >= $most) {
                $batches[] = $batch;
                $batch = [];
                $cost = 0;
            }
        }
        if ($batch !== []) {
            $batches[] = $batch;
        }

        return $batches;
    }

    /**
     * Recounts the titles carrying each label of the connection once a run wrote or swept a
     * title row, because a label's count reads every title's `labels_json`. It runs after the
     * sweep, so a deleted title leaves the counts it carried.
     */
    private function recountLabels(int $connectionId, MediaServerSyncStats $stats): void
    {
        if ($stats->getTitles() === 0 && $stats->getSwept() === 0) {
            return;
        }
        $this->tagRepository->refreshLabelTitleCounts($connectionId)->log($this->resultHandler, __METHOD__);
    }

    /**
     * The `library_type` values of {@see TARGETABLE_KINDS}, which a title row stores as its
     * kind's title kind.
     *
     * @return list<string>
     */
    private static function targetableTypes(): array
    {
        return array_map(static fn(MediaKind $kind): string => $kind->titleKind(), self::TARGETABLE_KINDS);
    }

    /**
     * The distinct title ids of the fetched items, in fetch order, which is the merge scope.
     *
     * @param list<MediaServerFetchedItem> $fetched
     * @return list<int>
     */
    private static function fetchedTitleIds(array $fetched): array
    {
        $ids = [];
        foreach ($fetched as $item) {
            $ids[$item['media_title_id']] = true;
        }

        return array_keys($ids);
    }

    /**
     * The fetched items that name a library, which are the only ones the title-scoped sweep
     * may reach.
     *
     * @param list<MediaServerFetchedItem> $fetched
     * @return list<array{media_title_id: int, remote_library_id: string}>
     */
    private static function sweepablePairs(array $fetched): array
    {
        $pairs = [];
        foreach ($fetched as $item) {
            if ($item['remote_library_id'] !== null) {
                $pairs[] = ['media_title_id' => $item['media_title_id'], 'remote_library_id' => $item['remote_library_id']];
            }
        }

        return $pairs;
    }

    /**
     * Builds the run for one connection pass, or returns null after logging why it cannot
     * start: no `connections` row yet, no base URL or token, or a server paused by {@see MediaServerPause}.
     *
     * @template TOptions of object
     * @template TSession of object
     * @param MediaServerSyncAdapter<TOptions, TSession> $adapter
     * @param list<string>|null $scopePaths
     * @param array<string, list<string>> $feedItemIds every id the change feed gave a title, by title folder
     */
    private function openRun(
        MediaServerSyncAdapter $adapter,
        Connection            $connection,
        MediaServerService    $service,
        MediaServerSyncStats  $stats,
        WorkProgressListener  $progress,
        ?array                $scopePaths,
        bool                  $sweep,
        bool                  $respectWatermark,
        MusicSectionMode      $musicSections,
        ?int                  $connectionId = null,
        ?MediaServerWalkCover $cover = null,
        bool                  $fenced = false,
        array                 $feedItemIds = [],
    ): ?MediaServerSyncRun {
        // A connection saved without its API key is not a server that failed, so the pass ends
        // here as a paused one ends, and the sync task says what is missing and where to add it.
        // The placeholder older templates shipped is no key either, as Settings, Status says.
        if ($connection->requiresApiKey() && !$connection->hasUsableApiKey()) {
            $this->pauseForMissingKey($stats, $connection);
            return null;
        }
        $connectionId ??= $this->resolveConnectionId($connection);
        if ($connectionId < 1) {
            $stats->incrementPagesFailed();
            $this->logger->error('No connections-table ID for ' . LogText::name($service->label()) . ' connection ' . $connection->id . ' (run a connection sync first).', LogCategory::forClass(self::class));
            return null;
        }

        $baseUrl = $this->connectionRegistry->buildConnectionBaseUrl($connection);
        $token = trim($connection->apiKey);
        if ($baseUrl === '' || $token === '') {
            $stats->incrementPagesFailed();
            $this->logger->error('Missing base URL or API key for ' . LogText::name($service->label()) . ' connection ' . $connection->id . '.', LogCategory::forClass(self::class));
            return null;
        }

        // One lane walks every connection of a service in turn, so with two Plex
        // connections a bare library name does not say which server is being read.
        $namesConnection = count($this->connectionRegistry->getEnabledConnections($service->value)) > 1;

        // Library paths that cannot be read are not paths that name no server, so the pass
        // ends here, before it reads the server, writes a row, or judges the match, with the
        // sentence the sync task shows for it.
        $servedPaths = $this->servedPaths($connectionId);
        if ($servedPaths === null) {
            $this->pauseForUnreadPaths($stats, $connection);
            return null;
        }

        $run = MediaServerSyncRun::start($connection, $connectionId, $service, $baseUrl, $token, $stats, $progress, $scopePaths, $sweep, $respectWatermark, $musicSections, $servedPaths, $this->resultHandler, $namesConnection, $cover, $fenced, $feedItemIds);
        $adapter->confirmServer($run);
        $paused = $this->pause->reason($connectionId, $connection->name);
        if ($paused !== '') {
            $stats->pause($paused);
            $this->logger->notice($paused, LogCategory::forClass(self::class));
            return null;
        }
        // A pass whose record cannot open still runs and fills, and its sweep refuses.
        $this->sweepRepository->openSeenRows($connectionId, $run->runNow)->log($this->resultHandler, __METHOD__);

        return $run;
    }

    /**
     * Asks the connection's server for its id, and returns why the connection is paused, or ''.
     * A connection with no base URL or token is left to {@see openRun()}, which says so.
     *
     * @template TOptions of object
     * @template TSession of object
     * @param MediaServerSyncAdapter<TOptions, TSession> $adapter
     */
    private function confirmedPause(MediaServerSyncAdapter $adapter, Connection $connection, MediaServerService $service, int $connectionId, WorkProgressListener $progress): string
    {
        $baseUrl = $this->connectionRegistry->buildConnectionBaseUrl($connection);
        $token = trim($connection->apiKey);
        if ($baseUrl === '' || $token === '') {
            return '';
        }
        $adapter->confirmServer(MediaServerSyncRun::start($connection, $connectionId, $service, $baseUrl, $token, new MediaServerSyncStats(), $progress, null, false, false, MusicSectionMode::Include, [], $this->resultHandler));
        $paused = $this->pause->reason($connectionId, $connection->name);
        if ($paused !== '') {
            $this->logger->notice($paused, LogCategory::forClass(self::class));
        }

        return $paused;
    }

    /**
     * Refreshes library names for a force pass that stays entirely on the targeted path and
     * would therefore never list the libraries through {@see syncConnection()}.
     *
     * @template TOptions of object
     * @template TSession of object
     * @param MediaServerSyncAdapter<TOptions, TSession> $adapter
     */
    private function refreshLibraryNamesForTargetedPass(MediaServerSyncAdapter $adapter, Connection $connection, MediaServerService $service, int $connectionId, WorkProgressListener $progress): void
    {
        $baseUrl = $this->connectionRegistry->buildConnectionBaseUrl($connection);
        $token = trim($connection->apiKey);
        if ($baseUrl === '' || $token === '') {
            return;
        }
        $servedPaths = $this->servedPaths($connectionId);
        if ($servedPaths === null) {
            return;
        }
        $run = MediaServerSyncRun::start($connection, $connectionId, $service, $baseUrl, $token, new MediaServerSyncStats(), $progress, null, false, false, MusicSectionMode::Include, $servedPaths, $this->resultHandler);

        $librariesResult = $adapter->listLibraries($run);
        $librariesResult->log($this->resultHandler, __METHOD__);
        if ($librariesResult->isFailure()) {
            $this->logger->warning('Library-name refresh failed for ' . $connection->id . ': ' . $librariesResult->getMessage(), LogCategory::forClass(self::class));
            return;
        }

        $this->refreshLibraryNames($connectionId, $librariesResult->getValue(), $run->runNow);
    }

    /**
     * Applies the listing's display fields to registry rows that already have a completed
     * walk. A new row still belongs to the full-walk upsert.
     *
     * @param list<MediaServerLibrary> $libraries
     */
    private function refreshLibraryNames(int $connectionId, array $libraries, string $now): void
    {
        foreach ($libraries as $library) {
            if ($library->listingState === null) {
                continue;
            }
            $this->libraryRepository->updateLibraryDisplayMetadata($connectionId, $library->listingState, $now)
                ->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * The library paths that name this connection, which bound every write of its run, or null
     * when the library paths cannot be read.
     *
     * @return list<string>|null
     */
    private function servedPaths(int $connectionId): ?array
    {
        return $this->libraryPathPolicy(__METHOD__)?->pathsFor($connectionId);
    }

    /** The stats of a pass that did not run because the library paths could not be read. */
    private function unreadPaths(Connection $connection): MediaServerSyncStats
    {
        $stats = new MediaServerSyncStats();
        $this->pauseForUnreadPaths($stats, $connection);

        return $stats;
    }

    /**
     * Ends a pass whose library paths could not be read before it reads anything, as a paused
     * one ends, so the sync task says why the server was not read rather than that it could not
     * be read completely, and the next sync, which reads the paths again, reads it.
     */
    private function pauseForUnreadPaths(MediaServerSyncStats $stats, Connection $connection): void
    {
        $why = sprintf('Tabularr could not read its library paths, so it did not read %s this time.', $connection->name);
        $stats->pause($why);
        $this->logger->error($why, LogCategory::forClass(self::class));
    }

    /**
     * Ends the pass of a connection that has no API key before it asks the server, as a paused
     * one ends, so the sync task names the missing key and where to add it rather than saying the
     * server could not be read completely. The line is a warning, because the connection cannot
     * be read until a person adds the key.
     */
    private function pauseForMissingKey(MediaServerSyncStats $stats, Connection $connection): void
    {
        $why = sprintf(
            '%s has no API key, so Tabularr did not read it. Add its API key to the connection on the %s page.',
            $connection->name,
            SettingsPath::Connections->value,
        );
        $stats->pause($why);
        $this->logger->warning($why, LogCategory::forClass(self::class));
    }

    /**
     * Resolves a connection's `connections`-table integer id from its config key, or 0 when
     * the connection has no row yet.
     */
    private function resolveConnectionId(Connection $connection): int
    {
        $connectionIdResult = $this->connectionRepository->getIdByConfigKey($connection->id);
        $this->resultHandler->log($connectionIdResult, __METHOD__);

        return $connectionIdResult->isSuccess() ? $connectionIdResult->getValue() : 0;
    }

    /**
     * Whether any of the library's locations overlaps an active app `library_path` bound to
     * this connection. With no overlap the library is server-only content the app does not
     * track, and it is never walked. An empty library set is no overlap.
     */
    private static function overlapsAppLibrary(MediaServerLibrary $library, MediaServerSyncRun $run): bool
    {
        // Only the paths that name this connection reach its overlap test, so a path bound
        // to other servers is invisible to it.
        return self::overlapsAnyPath($library->locations, $run->pathMapper, $run->servedPaths->paths);
    }

    /**
     * The folders a read of the library notes, see {@see MediaServerSyncStats::noteReadFolders()}:
     * its folders on this machine, or {@see MediaServerSyncStats::EVERY_FOLDER} for a library at
     * the root of a filesystem, which {@see localFolders()} gives no folder for.
     *
     * @return list<string>
     */
    public static function readFoldersOf(MediaServerLibrary $library, PathMapper $pathMapper): array
    {
        $folders = self::localFolders($library->locations, $pathMapper);

        return $folders === [] && $library->locations !== [] ? [MediaServerSyncStats::EVERY_FOLDER] : $folders;
    }

    /**
     * Every folder on this machine that `$locations` reach, normalized, by every route the path
     * mappings give, as {@see overlapsAnyPath()} compares them. A location that is the root of a
     * filesystem normalizes to nothing and could hold any library, so then no folder is given,
     * which keeps every library of the connection open when the walk failed a page.
     *
     * @param list<string> $locations
     * @return list<string>
     */
    public static function localFolders(array $locations, PathMapper $pathMapper): array
    {
        $folders = [];
        foreach ($locations as $location) {
            foreach ($pathMapper->toLocalCandidates($location) as $candidate) {
                $local = PathNormalizer::normalize($candidate);
                if ($local === '') {
                    return [];
                }
                $folders[$local] = true;
            }
        }

        return array_map(strval(...), array_keys($folders));
    }

    /**
     * The library's folders on this machine, as {@see overlapsAnyPath()} compares them, keyed once so a
     * caller can ask about many title paths at the cost of a few lookups each. Asking
     * {@see overlapsAnyPath()} about each path maps and spells every location again for each one, which
     * made a lab scan's library marks for one Jellyfin take minutes with 25 library folders.
     */
    public static function libraryFolders(MediaServerLibrary $library, PathMapper $pathMapper): FolderRoots
    {
        $folders = [];
        foreach ($library->locations as $location) {
            foreach ($pathMapper->toLocalCandidates($location) as $candidate) {
                $local = PathNormalizer::normalize($candidate);
                // A location at the root of a filesystem normalizes to nothing and overlaps no
                // path, as in overlapsAnyPath().
                if ($local !== '') {
                    $folders[] = $local;
                }
            }
        }

        return FolderRoots::of($folders);
    }

    /**
     * Whether any of `$locations`, mapped to local paths, overlaps any of `$targetPaths`. The
     * prefix match runs in either direction, a target under a location or a location under a
     * target, in both slash styles. It compares as this host's filesystem compares names, so
     * a Windows server's `D:\Media` holds a library path configured as `d:/media/tv`.
     *
     * @param list<string> $locations
     * @param list<string> $targetPaths
     */
    public static function overlapsAnyPath(array $locations, PathMapper $pathMapper, array $targetPaths): bool
    {
        $normTargets = [];
        foreach ($targetPaths as $target) {
            $norm = PathNormalizer::normalize($target);
            if ($norm !== '') {
                $normTargets[] = $norm;
            }
        }
        if ($normTargets === []) {
            return false;
        }

        foreach ($locations as $location) {
            // Every route this machine has to the location rather than the first. One
            // server library may be reachable here through two mapped drives and a UNC
            // share, and it overlaps the app library when any of them lands inside it.
            foreach ($pathMapper->toLocalCandidates($location) as $candidate) {
                $local = PathNormalizer::normalize($candidate);
                if ($local === '') {
                    continue;
                }
                foreach ($normTargets as $target) {
                    if (PathNormalizer::isAncestorOrEqualOnDisk($target, $local)
                        || PathNormalizer::isAncestorOrEqualOnDisk($local, $target)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Whether any live media_file under the library's mapped locations and the run's served
     * paths was created after its last complete walk, which is the app-side half of the
     * freshness gate. A missing `$lastWalkedAt` counts as grown, so an unstamped library gets
     * one walk and a stamp. A file under a path that does not name the connection is never
     * decorated, so it does not count as growth.
     *
     * When the scan read the server's change feed up to the present, the run's
     * {@see MediaServerWalkCover} leaves out a file whose title the feed did not name, because
     * the server has not scanned it yet, so a walk cannot find it. A library the scan fills for
     * the first time on this server keeps every file.
     */
    private function appScopeGrewSince(MediaServerLibrary $library, MediaServerSyncRun $run, ?string $lastWalkedAt): bool
    {
        if ($lastWalkedAt === null || $lastWalkedAt === '') {
            return true;
        }
        foreach ($library->locations as $location) {
            foreach ($run->pathMapper->toLocalCandidates($location) as $candidate) {
                foreach ($run->servedPaths->within($candidate) as $local) {
                    $cover = $run->walkCover;
                    $counts = $cover === null || $cover->fills($local) ? null : $cover->counts(...);
                    if ($this->targetRepository->hasLiveFilesAddedSince($local, $lastWalkedAt, $counts)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * The media servers each library path names, or null when the library paths cannot be
     * read, which is logged.
     */
    private function libraryPathPolicy(string $origin): ?MediaServerPathPolicy
    {
        $read = $this->libraryPathCache->getAll()->log($this->resultHandler, $origin);

        return $read->isFailure() ? null : MediaServerPathPolicy::fromLibraryPathRows($read->getValue());
    }

    /** The line of the titles a server read did not find at their folders, so it read no library. */
    private static function notLocatedLine(string $connection, int $titles): string
    {
        return sprintf(
            '%s: %s %s not located at %s, so no library was read.',
            $connection,
            CountFormatter::withNoun($titles, 'title', 'titles'),
            $titles === 1 ? 'was' : 'were',
            CountFormatter::noun($titles, 'its folder', 'their folders'),
        );
    }

    /** The line of the episodes and tracks of a library that name a number no file of theirs holds. */
    private static function unplacedLine(string $connection, string $library, int $unplaced, string $service): string
    {
        return sprintf(
            '%s library "%s": %s %s a number no file of %s holds, so %s no %s data.',
            LogText::name($connection),
            LogText::name($library),
            CountFormatter::withNoun($unplaced, 'episode or track', 'episodes and tracks'),
            $unplaced === 1 ? 'names' : 'name',
            CountFormatter::noun($unplaced, 'its own', 'their own'),
            CountFormatter::noun($unplaced, 'it carries', 'they carry'),
            LogText::name($service),
        );
    }
}
