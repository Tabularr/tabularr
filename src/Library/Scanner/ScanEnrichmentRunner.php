<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Config\Cli\RunOptions;
use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionRole;
use App\Core\Files\FileTypeService;
use App\Core\Files\PathAnswerWait;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Logging\TaskLogCapture;
use App\Core\Models\LogLevel;
use App\Core\Progress\ProgressCount;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Artwork\PosterSavesOwed;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Identity\ChangedRows;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\MusicTagIdentityRefiner;
use App\Library\Identity\PeopleCreditRouter;
use App\Library\Merge\DeferredMerge;
use App\Library\Merge\MediaTitleOwedMerges;
use App\Library\Merge\MergeProgress;
use App\Library\Merge\MetadataMergeService;
use App\Library\Merge\ScanOwedMergeRepository;
use App\Library\Models\EnrichmentOutcome;
use App\Library\Models\ScanStats;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\Parallel\EnrichmentLane;
use App\Library\Scanner\Parallel\LaneInbox;
use App\Library\Scanner\Parallel\LaneServerReads;
use App\Library\Scanner\Parallel\LaneSupervisor;
use App\Library\Scanner\Parallel\ParallelEnrichmentCoordinator;
use App\Library\Scanner\Parallel\ParallelEnrichmentPlan;
use App\Library\Scanner\Parallel\WaveTwoPass;
use App\Library\Scanner\Parallel\WaveTwoPassKind;
use App\Library\Scanner\Progress\MediaInfoStep;
use App\Library\Scanner\Progress\MediaServerStep;
use App\Library\Scanner\Progress\MergeStep;
use App\Library\Scanner\Progress\MetadataProviderStep;
use App\Library\TitleTags\ChangedTitleTagQueue;
use App\Library\TitleTags\Sync\TagSyncTrigger;
use App\Library\TitleTags\TitleTagInboundSync;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanPhase;
use App\Library\ValueObjects\ScanStart;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaInfo\Services\SilentShareBudget;
use App\MediaManager\HeldBackAlbums;
use App\MediaManager\MediaManagerLibraryFills;
use App\MediaManager\MediaManagerScanCoverage;
use App\MediaManager\MediaManagerScanSync;
use App\MediaManager\MediaManagerScanSyncs;
use App\MediaManager\MediaManagerSyncStats;
use App\MediaManager\UnlistedFileRescans;
use App\MediaProcessing\Subtitles\Checks\EmbeddedTrackChecks;
use App\MediaProcessing\Subtitles\Inventory\TracksATaskAdded;
use App\MediaServer\MediaServerScanCoverage;
use App\MediaServer\MediaServerService;
use App\MediaServer\MusicSectionMode;
use App\MediaServer\Support\MediaServerSyncStats;
use App\MediaServer\Sync\MediaServerFeedTitles;
use App\MediaServer\Sync\MediaServerLibraryFills;
use App\MediaServer\Sync\MediaServerOwedReadBatch;
use App\MediaServer\Sync\MediaServerOwedReads;
use App\MediaServer\Sync\MediaServerScanFill;
use App\MediaServer\Sync\MediaServerSync;
use App\MediaServer\Sync\MediaServerSyncRequest;
use App\MediaServer\Sync\MediaServerWalkCover;
use App\MetadataProvider\MetadataProviderDueTitles;
use App\MetadataProvider\MetadataProviderScanPhases;
use App\MetadataProvider\MetadataProviderSyncStats;

/**
 * The post-reconcile enrichment phases: populate mediainfo, sync each media manager, and
 * decorate with media-server metadata. Each is gated by {@see ScanGates} and each is
 * best-effort, so a remote-service failure never fails the scan.
 *
 * It names no connection type. Each connection phase of {@see ScanPhase} is one type, and the
 * phase reaches that type's sync through {@see MediaManagerScanSyncs} or
 * {@see MediaServerSync}.
 *
 * The scanner keeps reconcile and orchestration. The {@see RowUpdatePublisher} is per-scan
 * runtime state, and {@see run()} receives it and stores it for the pass.
 */
class ScanEnrichmentRunner
{
    /** Report row-update publishing every N files. See {@see publishServarrUpdates()}. */
    private const int PUBLISH_PROGRESS_EVERY = 250;

    private RowUpdatePublisher $rowUpdatePublisher;

    private ScanProgressReporter $progress;

    /**
     * Collects the lane children's progress, or null when no lanes are running.
     *
     * It is per-run state, as {@see $progress} and {@see $rowUpdatePublisher} above are. It is
     * set for the duration of one parallel enrichment and cleared in its `finally`, and it is
     * never carried between scans on a long-lived worker.
     *
     * {@see SettingsRegistry::SCAN_LANE_DRAIN_INTERVAL_SECONDS} paces it.
     */
    private ?\Closure $laneDrain = null;

    /** Whether a wave 2 lane did not complete, which sends the final merge over the whole library as a wave 1 lane's does. */
    private bool $waveTwoLaneIncomplete = false;

    private float $lastLaneDrainAt = 0.0;

    /**
     * The titles this run's syncs wrote and did not merge, for {@see runFinalMerge()}. It is
     * per-run state, replaced at the start of each {@see run()}.
     */
    private DeferredMerge $deferredMerge;

    /** Who started the scan that runs now. */
    private ScanStart $start = ScanStart::Automatic;

    /**
     * Title paths resolved from the scan's directories, so the force Servarr phase and the
     * final merge resolve each directory once. Per-run state, like the fields above.
     *
     * @var array<string, string>
     */
    private array $resolvedTitlePaths = [];

    /**
     * The media info phase's count of files read and its total, so the pass over files a walk
     * took in during the scan continues the count rather than starting again. Per-run state.
     */
    private int $mediaInfoCounted = 0;

    private int $mediaInfoTotal = 0;

    /**
     * The rows this run changed, which the browser is told about after the final merge, because
     * a row reads canonical values only the merge writes. Per-run state, like the field above.
     */
    private ChangedRows $changedRows;

    /**
     * The earlier scans that died owing a canonical merge, as the number of the owed work ledger's
     * write that recorded each, by job id, read at the start of the run. When there are any, this run's final merge covers the whole library and settles them.
     *
     * @var array<int, int>
     */
    private array $abandonedOwedMerges = [];

    /**
     * The lanes whose titles this run merges once all of them have exited while media info still
     * has files to read, or null when that merge has run or is not due. Per-run state, like the
     * fields above. See {@see mergeWhatTheLanesFinished()}.
     */
    private ?LaneSupervisor $earlyMergeLanes = null;

    /**
     * The ids of the albums wave 1 held back, which that merge leaves for the final one.
     *
     * @var array<int, true>
     */
    private array $earlyMergeHeldTitleIds = [];

    /** The run's stats, where each phase records what it did. Per-run state, like the fields above. */
    private ScanStats $stats;

    /**
     * The fence of a scan over `$folders`, or of every library. Each folder or file below a title
     * brings the title folder that holds it, so a scan of one season folder reads its show and
     * nothing else, while a library root that holds a scanned folder stays outside the fence. A
     * run with no folders covers every library, as the walk does. The fence holds whole each
     * library whose every path the folders hold, and the scan reads that library as a scan of
     * every library does. See {@see ScanFence}.
     *
     * @param list<string> $folders the scanned folders and files
     */
    private function fenceOf(array $folders, bool $coversEveryLibrary): ScanFence
    {
        if ($coversEveryLibrary || $folders === []) {
            return ScanFence::everyLibrary();
        }
        $paths = [];
        foreach ($folders as $folder) {
            $paths[] = $folder;
            $titlePath = $this->resolveTitlePath($folder);
            if ($titlePath !== '') {
                $paths[] = $titlePath;
            }
        }

        return ScanFence::selected($paths, $this->libraryRegistry === null ? [] : ScanFence::librariesOf($this->libraryRegistry));
    }

    /**
     * Whether a forced media manager pass looks its titles up in the downloaded catalog first, as
     * a scan of every library does. A scan over selected paths does so when it holds a library
     * whole, and the pass then does it only when every folder it reads lies in such a library,
     * see {@see ScanFence::wholeLibraries()}. Every other run chooses as `$coversEveryLibrary`
     * says.
     */
    private function prefersBulkServarrLookup(bool $coversEveryLibrary): bool
    {
        return $coversEveryLibrary || (!$this->fence->coversEveryLibrary() && $this->fence->holdsAWholeLibrary());
    }

    /**
     * The pending media-server reads due when this run started, which its media-server passes
     * read beside the ledger. Per-run state, like the fields above.
     */
    private MediaServerOwedReadBatch $owedReadBatch;

    /**
     * The config keys of the media-server connections whose pass carrying the due reads read
     * every page. A connection missing here counts no read. Per-run state, like the fields above.
     *
     * @var list<string>
     */
    private array $owedReadKeys = [];

    /** @var list<string> The media manager and media server types this run left out of its plan. */
    private array $leftOutTypes = [];

    /**
     * What this run owes the media servers for the libraries it fills, see
     * {@see MediaServerOwedReads::openScan()}. Per-run state, like the fields above.
     */
    private MediaServerScanFill $scanFill;

    /**
     * The config keys of the media servers a pass in this process read in full, and of those a
     * pass failed to read, which decide whose fill record the settle closes. Per-run state, like
     * the fields above.
     *
     * @var array<string, true>
     */
    private array $mediaServerReadKeys = [];

    /** @var array<string, true> */
    private array $mediaServerFailedKeys = [];

    /**
     * The folders on this machine of the libraries whose read failed a page, by the config key of
     * each failed connection, or null for a connection with a failed page that lies in no one
     * library, so the settle keeps only those libraries open. Per-run state, like the fields above.
     *
     * @var array<string, list<string>|null>
     */
    private array $mediaServerFailedFolders = [];

    /**
     * The folders on this machine of the server libraries each media server's passes read, by
     * config key, so the settle closes a first fill only where a server library lies over the
     * library's folders. Per-run state, like the fields above.
     *
     * @var array<string, list<string>>
     */
    private array $mediaServerReadFolders = [];

    /**
     * The media manager types whose forced pass ran in this process, each true when no title
     * failed. Per-run state, like the fields above.
     *
     * @var array<string, bool>
     */
    private array $forcedServarrReads = [];

    /**
     * Whether this run's gates read each media server's change feed before reading the server,
     * which a plain scan, a scan of selected paths, and Scan & Update do, and Deep Scan & Update
     * does not. A dry run reads none either, which {@see readsChangeFeeds()} asks live. Per-run
     * state, like the fields above.
     */
    private bool $changeFeedGates = false;

    /**
     * Whether this run rechecks, as Deep Scan & Update does, so each media server's outcome counts
     * the titles whose stored rows its pass corrected beside those it read. Per-run state, like the
     * fields above.
     */
    private bool $recheck = false;

    /**
     * The folders this run may read from the media servers, the media managers, and the
     * metadata providers, which every pass hands on with its work. A scan of every library holds
     * them all. Per-run state, like the fields above. See {@see ScanFence}.
     */
    private ScanFence $fence;

    /**
     * The folders this run could open, or every library when it opened them all, which decide the
     * libraries a forced pass may record as read in full. It differs from {@see $fence} only for
     * a run that was given no paths and could not open a library path, which reads as a scan of
     * every library and still records no full read of the library it could not open. Per-run
     * state, like the fields above.
     */
    private ScanFence $openedFence;

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        private readonly RunOptions          $runOptions,
        private readonly LoggerInterface     $logger,
        private readonly TitlePathResolver   $titlePathResolver,
        private readonly MediaFileRepository $mediaFileRepository,
        private readonly ScanTitlePathCache  $scanTitlePathCache,
        private readonly MediaInfoRepository $mediainfoRepository,
        private readonly MediaInfoService    $mediainfoService,
        private readonly MediaManagerScanSyncs $mediaManagerScanSyncs,
        private readonly MediaServerSync     $mediaServerSync,
        private readonly MusicTagIdentityRefiner $musicTagIdentityRefiner,
        private readonly PeopleCreditRouter  $peopleCreditRouter,
        private readonly MetadataMergeService $metadataMergeService,
        private readonly ChangedTitleTagQueue $changedTitleTagQueue,
        private readonly ResultHandler       $resultHandler,
        private readonly MediaIdentityRepository $mediaIdentityRepository,
        private readonly ParallelEnrichmentCoordinator $parallelEnrichmentCoordinator,
        private readonly TaskLogCapture      $taskLogCapture,
        private readonly ScanOwedMergeRepository $scanOwedMergeRepository,
        ScanProgressReporterFactory          $scanProgressReporterFactory,
        private readonly ?TitleTagInboundSync $titleTagInboundSync = null,
        private readonly ?TagSyncTrigger $tagSyncTrigger = null,
        private readonly ?MediaServerOwedReads $mediaServerOwedReads = null,
        private readonly ?UnlistedFileRescans $unlistedFileRescans = null,
        private readonly ?MetadataProviderScanPhases $metadataProviderPhases = null,
        private readonly ?MediaTitleOwedMerges $mediaTitleOwedMerges = null,
        private readonly ?ScanPlannerStatistics $scanPlannerStatistics = null,
        private readonly ?ScanChangeAbsorber $scanChangeAbsorber = null,
        private readonly ?MediaServerLibraryFills $mediaServerLibraryFills = null,
        private readonly ?MediaManagerLibraryFills $mediaManagerLibraryFills = null,
        private readonly ?MediaManagerScanCoverage $mediaManagerScanCoverage = null,
        private readonly ?MediaServerScanCoverage $mediaServerScanCoverage = null,
        private readonly ?MetadataProviderDueTitles $metadataProviderDueTitles = null,
        private readonly ?EmbeddedTrackChecks $embeddedTrackChecks = null,
        private readonly ?ScanChangeFeedStep $scanChangeFeedStep = null,
        private readonly ?MediaFileScopeRepository $mediaFileScopeRepository = null,
        private readonly ?LibraryRegistry $libraryRegistry = null,
        private readonly ?PosterSavesOwed $posterSaves = null,
    ) {
        $this->rowUpdatePublisher = new NullRowUpdatePublisher();
        $this->progress = $scanProgressReporterFactory->inert();
        $this->deferredMerge = new DeferredMerge();
        $this->owedReadBatch = MediaServerOwedReadBatch::empty();
        $this->scanFill = MediaServerScanFill::everyLibraryFilled();
        $this->fence = ScanFence::everyLibrary();
        $this->openedFence = ScanFence::everyLibrary();
    }

    /**
     * Runs the gated enrichment phases in order: mediainfo, Servarr, then the media servers.
     *
     * Each phase brackets its work with `beginPhase` and `endPhase`, so it owns a real slice of
     * the progress bar. The bracketing stays symmetric with what
     * {@see \App\Library\ValueObjects\ScanPlan::fromGates()} predicts from the same gates,
     * because a phase that runs without being in the plan, or the reverse, makes the percent jump
     * or stall.
     *
     * @param string[] $rawDirs                          Raw Config directories, empty when none are configured.
     * @param array<int, string> $reconcileCleanupDirs   Cleanup scope from the reconcile phase.
     * @param array<int, string> $reconcileCleanupFiles  Cleanup file scope from the reconcile phase.
     * @param bool $givenNoPaths                         Whether the run named no folder and no file, see
     *                                                   {@see \App\Library\ValueObjects\ScanScope::$givenNoPaths}.
     * @param array<string, array<string, list<string>>> $feedItemIds The ids the run carries for the folders it was
     *                                                   queued for, by connection config key and then by title folder,
     *                                                   see {@see ScanChangeFeedStep::begin()}.
     * @param ScanStart $start                           Who started the scan, which says whether the posters it
     *                                                   owes wait for the end of the startup wait.
     */
    public function run(
        ScanGates            $gates,
        array                $rawDirs,
        array                $reconcileCleanupDirs,
        array                $reconcileCleanupFiles,
        ScanState            $state,
        RowUpdatePublisher   $rowUpdatePublisher,
        ScanProgressReporter $progress,
        bool                 $coversEveryLibrary,
        bool                 $givenNoPaths = false,
        array                $feedItemIds = [],
        ScanStart            $start = ScanStart::Automatic,
    ): void {
        $this->start = $start;
        $this->rowUpdatePublisher = $rowUpdatePublisher;
        $this->progress = $progress;
        $this->stats = $state->stats();
        // Reset alongside the two above, because a worker runs many scans and a drain left over
        // from the previous one points at children that no longer exist.
        $this->laneDrain = null;
        $this->waveTwoLaneIncomplete = false;
        $this->lastLaneDrainAt = 0.0;
        $this->deferredMerge = new DeferredMerge();
        $this->resolvedTitlePaths = [];
        $this->mediaInfoCounted = 0;
        $this->mediaInfoTotal = 0;
        $this->changedRows = new ChangedRows();
        $this->earlyMergeLanes = null;
        $this->earlyMergeHeldTitleIds = [];
        $this->leftOutTypes = [];
        $scannedFolders = array_values([...($rawDirs !== [] ? $rawDirs : $reconcileCleanupDirs), ...$reconcileCleanupFiles]);
        // A run that was given no paths is a scan of every library, and it stays one when a
        // library path could not be opened, because the person chose no paths. Only the record
        // of which libraries a forced pass read in full follows the folders the run could open.
        $this->fence = $this->fenceOf($scannedFolders, $coversEveryLibrary || $givenNoPaths);
        $this->openedFence = $this->fenceOf($scannedFolders, $coversEveryLibrary);
        // Before the due reads are taken, so a server left out keeps its rows as they are.
        $this->leaveOutServersOutsideTheScan($scannedFolders, $coversEveryLibrary);
        $this->changeFeedGates = $gates->reconcileFiles && !$gates->fullMediaServerWalk;
        $this->recheck = $gates->recheck;
        $this->scanChangeFeedStep?->begin($this->fence, $feedItemIds);
        $this->owedReadBatch = $this->dueMediaServerOwedReads();
        $this->owedReadKeys = [];
        $this->mediaServerReadKeys = [];
        $this->mediaServerFailedKeys = [];
        $this->mediaServerFailedFolders = [];
        $this->mediaServerReadFolders = [];
        $this->forcedServarrReads = [];
        $this->scanFill = $this->openScanFill($gates, $state);
        $this->openMediaManagerFills($gates);
        if ($scannedFolders !== []) {
            // Each spelling of the scope and every changed title, which is what the passes read.
            $this->leaveOutManagersOutsideTheScan(
                $gates,
                array_values(array_unique([...$rawDirs, ...$reconcileCleanupDirs, ...$reconcileCleanupFiles, ...$state->getChangedTitlePaths()])),
                $state,
                $coversEveryLibrary,
            );
        }
        $this->openOwedMerge();

        // The gap fill runs here rather than inside the media-info phase because both the phase
        // and the parallel-enrichment decision need its answer, and the query walks every live
        // file in scope, so running it twice would double the cost of the most expensive lookup
        // in the scan. It only queues ids, and the phase still owns the work.
        $this->queueGapFillMediaInfo($reconcileCleanupDirs, $reconcileCleanupFiles, $state, $gates);
        $this->skipMediaInfoOnLostShares($state);
        $this->expectProviderFetches($gates, $state);

        // Everything below this block is the sequential path, which is the fallback. The
        // coordinator declines parallel enrichment for a scan too small to be worth two spawns,
        // for a disabled setting and for a failed spawn.
        if ($this->runParallel($gates, $rawDirs, $reconcileCleanupDirs, $reconcileCleanupFiles, $state, $coversEveryLibrary)) {
            $this->startTagSyncAfterAppSync($gates);
            return;
        }

        if ($gates->forcePopulateMediaInfo) {
            $this->progress->beginPhase(ScanPhase::mediaInfo(), 0, 'collecting files to refresh');
            $this->runForceMediaInfoPhase($reconcileCleanupDirs, $state);
            $this->absorbChangesDuringScan($gates, $state, $rawDirs, $reconcileCleanupDirs, $reconcileCleanupFiles, $coversEveryLibrary);
            $this->progress->note('');
            $this->progress->endPhase();
        } elseif ($gates->shouldPopulateMediaInfo()) {
            $this->progress->beginPhase(ScanPhase::mediaInfo(), 0, 'finding files without MediaInfo');
            $this->runPopulateMediaInfoPhase($reconcileCleanupDirs, $reconcileCleanupFiles, $state, $gates);
            // The titles the walk changes join the ledger, which the phases below read.
            $this->absorbChangesDuringScan($gates, $state, $rawDirs, $reconcileCleanupDirs, $reconcileCleanupFiles, $coversEveryLibrary);
            // A note is sticky, so the phase's last one is cleared before the phase ends.
            $this->progress->note('');
            $this->progress->endPhase();
        } elseif ($gates->leavesGapFillUnread()) {
            // The folders that changed while the scan ran are walked all the same, with no
            // media info phase around them, and their files wait as the walk's own do.
            $this->absorbChangesDuringScan($gates, $state, $rawDirs, $reconcileCleanupDirs, $reconcileCleanupFiles, $coversEveryLibrary);
            $this->leaveMediaInfoUnread($state);
        }

        // The raw Config directories are preferred when there are any, because they match what
        // the caller configured. The reconcile cleanup directories are the fallback, for when no
        // explicit scope was set on Config.
        $servarrDirs = $rawDirs !== [] ? $rawDirs : $reconcileCleanupDirs;

        // A plain scan enriches what it found rather than the whole scanned tree, which is the
        // distinction between a scan and Scan & Update. See docs/LIBRARY_SCAN_CONTRACT.md. The
        // changed-title ledger is that scope, and an empty ledger means this scan discovered
        // nothing, so there is nothing to enrich and both remote phases are skipped rather than
        // walking a library-sized set of titles to conclude the same thing slowly. Each source
        // takes the ledger's titles a file kind it reads changed.

        // One bracket per media manager, as the media servers below have, so each row counts
        // its own titles. A type with no usable connection is not in the plan and costs nothing.
        foreach (ScanPhase::mediaManagers() as $managerPhase) {
            if (!$this->progress->plan()->includes($managerPhase)) {
                continue;
            }
            if ($gates->forcePopulateServarr) {
                $this->progress->beginPhase($managerPhase, 0, 'resolving titles');
                $this->runForceServarrPhase($servarrDirs, $managerPhase, $this->prefersBulkServarrLookup($coversEveryLibrary));
                $this->progress->endPhase();
            } elseif ($gates->shouldPopulateServarr()) {
                $this->progress->beginPhase($managerPhase, 0, 'resolving titles');
                // A manager reads again only the titles a file kind it reads changed.
                $nothingToSync = $this->runQuickServarrPhase($state->changedTitlePathsReading($managerPhase->changedFileCategories()), $managerPhase);
                $this->progress->endPhase(skipped: $nothingToSync);
            }
        }

        // Each media server type owns a separate bracket. A combined bracket restarts the same
        // libraries counter for each server, which makes progress move backwards and hides
        // distinct operations behind one step label.
        $forceMediaServers = $gates->hasAnyForceMediaServer();
        $sweep = $forceMediaServers;
        $respectWatermark = !$forceMediaServers;

        foreach (ScanPhase::mediaServers() as $serverPhase) {
            $this->runNamedMediaServerPhase(
                $serverPhase,
                array_values($forceMediaServers ? $servarrDirs : $state->changedTitlePathsReading($serverPhase->changedFileCategories())),
                $sweep,
                $respectWatermark,
                $gates->fullMediaServerWalk,
            );
        }
        $this->closeForcedFills($gates, $servarrDirs, $coversEveryLibrary);
        $this->scanPlannerStatistics?->refreshOutgrown();
        $this->runUnlistedPhase($state);
        $this->runMetadataProviderPhases($gates, $state);

        // Every pass of every source has reported now, so each row of a recheck may say what it corrected.
        $this->progress->showCorrections();
        $this->runFinalMerge($gates, $rawDirs, $state);
        $this->publishChangedRows();

        // The rules run over the titles this scan changed, and no wider.
        $this->queueAndReconcileChangedTitles($state->getChangedTitlePaths());
        $this->startTagSyncAfterAppSync($gates);
    }

    /**
     * The pending media-server reads due now, with those whose library a server has scanned
     * since, for the media-server phases this run plans. A run with no media-server phase
     * takes none, so they wait for one that reads them, as a server left out of the scan does.
     */
    private function dueMediaServerOwedReads(): MediaServerOwedReadBatch
    {
        if ($this->mediaServerOwedReads === null || $this->plannedMediaServers() === []) {
            return MediaServerOwedReadBatch::empty();
        }

        $leftOut = array_values(array_filter(array_map(MediaServerService::tryFrom(...), $this->leftOutTypes)));

        return $this->mediaServerOwedReads->dueForScan($this->fence, $leftOut);
    }

    /**
     * What this run owes the media servers for the libraries it fills. A run without a reconcile
     * changes no file and owes nothing, and a dry run reads the record without writing it. The
     * roots the walk finished decide which libraries' first fills this run takes up, because a
     * first scan cut off after its walk began is read by the scan that walks it to the end. A root
     * the scan could not open, or found gone, decides it too, so a folder that stays unreachable
     * does not hold its library's fill back, see {@see ScanStats::getRootsThatReleaseTheFill()}.
     */
    private function openScanFill(ScanGates $gates, ScanState $state): MediaServerScanFill
    {
        if ($this->mediaServerOwedReads === null || !$gates->reconcileFiles) {
            return MediaServerScanFill::everyLibraryFilled();
        }

        return $this->mediaServerOwedReads->openScan(
            $this->fence,
            $state->getChangedFileIds(),
            !$this->runOptions->isDryRun(),
            $state->getMediaServerOpenedFills(),
            $state->stats()->getRootsThatReleaseTheFill(),
        );
    }

    /**
     * Notes which connections a pass carrying due reads read in full, for the settle.
     *
     * @param array<string, list<string>> $pendingTitlePaths
     * @param array<string, MediaServerSyncStats> $statsByConnection
     */
    private function noteMediaServerOwedReads(array $pendingTitlePaths, array $statsByConnection): void
    {
        if ($pendingTitlePaths !== []) {
            $this->owedReadKeys = [...$this->owedReadKeys, ...MediaServerOwedReads::readKeysOf($statsByConnection)];
        }
    }

    /**
     * Reads, once per scan, one part of the change feed of each connection of the phase's media
     * server that the scan asks, and gives the titles it named by connection config key, which
     * join that connection's passes. See {@see ScanChangeFeedStep} and docs/LIBRARY_SCAN_CONTRACT.md
     * "A scan reads what each media server says changed before it reads the server".
     *
     * @return array<string, MediaServerFeedTitles>
     */
    private function readChangeFeed(ScanPhase $phase): array
    {
        $service = self::mediaServerOf($phase);
        if (!$this->readsChangeFeeds() || $this->scanChangeFeedStep === null || $service === null || !$this->progress->plan()->includes($phase)) {
            return [];
        }
        $this->scanChangeFeedStep->read($service);
        // A row waiting on a library scan of a server whose feed was read up to the present is
        // read when the feed named its title, rather than because its library moved.
        $named = $this->scanChangeFeedStep->namedUpToPresent($service);
        if ($named !== [] && $this->mediaServerOwedReads !== null) {
            $this->owedReadBatch = $this->mediaServerOwedReads->heedFeeds($this->owedReadBatch, $named);
        }

        return $this->scanChangeFeedStep->titlesFor($service);
    }

    /**
     * {@see readChangeFeed()} for a scan in lanes, whose server's segment of the progress line
     * says the feed is read while the read waits, which can last up to 30 seconds a server, and
     * drops the note once the read has answered.
     */
    private function readChangeFeedInItsLane(ScanPhase $phase): void
    {
        $noted = $this->readsChangeFeeds() && $this->progress->plan()->includes($phase);
        if ($noted) {
            $this->progress->noteLane($phase, 'reading what the server says changed');
        }
        $this->readChangeFeed($phase);
        if ($noted) {
            $this->progress->noteLane($phase, '');
        }
    }

    /**
     * What the change feed of each connection of `$service` that this scan read up to the present
     * lets that connection's walk leave out of its checks for new files, keyed by connection
     * config key, with the library roots the scan fills for the first time on that connection,
     * which keep their checks whole. See {@see MediaServerWalkCover} and
     * docs/LIBRARY_SCAN_CONTRACT.md "A file the feed does not name is not on the server yet".
     *
     * @return array<string, MediaServerWalkCover>
     */
    private function walkCoversFor(MediaServerService $service): array
    {
        if (!$this->readsChangeFeeds() || $this->scanChangeFeedStep === null) {
            return [];
        }
        $fills = $this->scanFill->scopePathsFor($service);
        $covers = [];
        foreach ($this->scanChangeFeedStep->coversFor($service) as $key => $cover) {
            $covers[$key] = $cover->withFirstFills($fills[$key] ?? []);
        }

        return $covers;
    }

    /**
     * Saves the change feed cursor of each connection of the phase's media server whose titles
     * every pass of this scan read, once those passes are done.
     */
    private function finishChangeFeed(ScanPhase $phase): void
    {
        $service = self::mediaServerOf($phase);
        if ($this->readsChangeFeeds() && $service !== null) {
            $this->scanChangeFeedStep?->finish($service);
        }
    }

    /** Whether this run reads the media servers' change feeds, which a dry run never does, because it writes nothing. */
    private function readsChangeFeeds(): bool
    {
        return $this->changeFeedGates && $this->scanChangeFeedStep !== null && !$this->runOptions->isDryRun();
    }

    /**
     * The titles due for an owed read on each connection of a media-server phase, with the
     * paths the connection reads for the libraries it has not settled, keyed by connection
     * config key and kept inside the fence, which the phase's pass reads through
     * {@see MediaServerSync::syncForScan()}. See {@see MediaServerSync::pendingTitlePaths()}.
     *
     * @return array<string, list<string>>
     */
    private function pendingTitlePathsFor(ScanPhase $phase): array
    {
        $service = self::mediaServerOf($phase);

        return $service === null ? [] : MediaServerSync::pendingTitlePaths($service, $this->owedReadBatch, $this->scanFill, $this->fence);
    }

    /**
     * Notes which connections a pass read in full and which it failed to read. A type whose pass
     * threw failed every connection of it that serves a library.
     *
     * @param array<string, MediaServerSyncStats>|null $statsByConnection null when the pass threw
     */
    private function noteMediaServerReads(MediaServerService $service, ?array $statsByConnection): void
    {
        if ($statsByConnection === null) {
            foreach ($this->scanFill->keysOf($service) as $key) {
                $this->mediaServerFailedKeys[$key] = true;
                $this->mediaServerFailedFolders[$key] = null;
            }
            return;
        }
        $this->noteConnectionReads(LaneServerReads::fromStats($statsByConnection));
    }

    /**
     * Notes what a pass read of each connection, in this process or in a lane, as
     * {@see noteMediaServerReads()} describes.
     */
    private function noteConnectionReads(LaneServerReads $reads): void
    {
        foreach ($reads->byConnection as $key => $read) {
            $this->mediaServerReadFolders[$key] = array_values(array_unique([...$this->mediaServerReadFolders[$key] ?? [], ...$read['read']]));
            if ($read['pagesFailed'] === 0) {
                $this->mediaServerReadKeys[$key] = true;
                continue;
            }
            $this->mediaServerFailedKeys[$key] = true;
            $folders = $read['failedFolders'];
            $before = array_key_exists($key, $this->mediaServerFailedFolders) ? $this->mediaServerFailedFolders[$key] : [];
            $this->mediaServerFailedFolders[$key] = $folders === null || $before === null ? null : array_values(array_unique([...$before, ...$folders]));
        }
    }

    /**
     * The media manager connections wave 1 read in a full sync but for the albums it held back, so
     * wave 2, which reads those, completes it. A lane that failed or was stopped read none in full.
     *
     * @return list<int>
     */
    private static function fullSyncsOf(LaneSupervisor $started): array
    {
        $fullSyncs = [];
        foreach ($started->outcomes() as $outcome) {
            $fullSyncs = [...$fullSyncs, ...($outcome['ok'] ? $outcome['fullSyncs'] : [])];
        }

        return $fullSyncs;
    }

    /**
     * Notes what each media server's lane read, which the lane's summary carried, so the settle
     * closes a first fill only where the lane read a server library, and keeps open the library
     * whose read failed, as it does for a pass in this process. A lane that did not complete
     * failed every connection of its type that serves a library, as a pass that threw does.
     */
    private function noteLaneServerReads(LaneSupervisor $started): void
    {
        foreach ($started->outcomes() as $outcome) {
            $service = self::mediaServerOf($outcome['lane']->phase());
            if ($service === null) {
                continue;
            }
            if (!$outcome['ok']) {
                $this->noteMediaServerReads($service, null);
                continue;
            }
            $this->noteConnectionReads($outcome['serverReads']);
        }
    }

    /**
     * The folders of the libraries each failed connection's pages lie in, for each connection
     * whose every failed page lies in a library, as the settle takes them.
     *
     * @return array<string, list<string>>
     */
    private function mediaServerFailedFolders(): array
    {
        return array_filter($this->mediaServerFailedFolders, static fn(?array $folders): bool => $folders !== null);
    }

    /**
     * Owes each media manager a read of the titles of each library it serves and has never
     * been asked about, before the media manager phases, so a manager added after a library's
     * first scan fills it in this scan. See {@see MediaManagerLibraryFills}.
     */
    private function openMediaManagerFills(ScanGates $gates): void
    {
        if ($this->mediaManagerLibraryFills !== null && $gates->shouldPopulateServarr() && !$gates->forcePopulateServarr) {
            $this->mediaManagerLibraryFills->oweFirstFills(!$this->runOptions->isDryRun(), $this->fence);
        }
    }

    /**
     * Leaves each media manager the scanned folders are not assigned to out of the plan, before
     * any media manager runs, so neither a lane nor the sequential path asks it. A scan of every
     * library keeps them all. A plain scan decides only for a manager that has something to
     * read. A forced scan that leaves them all out warns. See docs/LIBRARY_SCAN_CONTRACT.md "A
     * scan asks only the media managers its folders are assigned to".
     *
     * @param list<string> $folders the scanned folders, files, and changed title folders
     */
    private function leaveOutManagersOutsideTheScan(ScanGates $gates, array $folders, ScanState $state, bool $coversEveryLibrary): void
    {
        if ($this->mediaManagerScanCoverage === null || $coversEveryLibrary) {
            return;
        }

        $phasesByType = [];
        foreach (ScanPhase::mediaManagers() as $phase) {
            $type = $phase->mediaManagerType();
            if ($type === null || !$this->progress->plan()->includes($phase)) {
                continue;
            }
            $hasWork = $gates->forcePopulateServarr
                || $state->getChangedTitlePaths() !== []
                || ($this->mediaManagerSyncOf($phase)?->countOwedTitles($type, $this->fence) ?? 0) > 0;
            if ($hasWork) {
                $phasesByType[$type] = $phase;
            }
        }
        if ($phasesByType === []) {
            return;
        }

        $this->leaveOut($phasesByType, $this->mediaManagerScanCoverage->typesLeftOut(array_keys($phasesByType), $folders));
        if ($gates->forcePopulateServarr && array_diff(array_keys($phasesByType), $this->leftOutTypes) === []) {
            $this->mediaManagerScanCoverage->warnNothingAssigned($folders);
        }
    }

    /**
     * Leaves each media server type out of the plan when no library path over the scanned
     * folders names one of its connections, before any media server runs and before the due
     * reads are taken. A scan of every library keeps them all. See docs/LIBRARY_SCAN_CONTRACT.md
     * "A scan asks only the media servers its folders name".
     *
     * @param list<string> $folders the scanned folders and files
     */
    private function leaveOutServersOutsideTheScan(array $folders, bool $coversEveryLibrary): void
    {
        if ($this->mediaServerScanCoverage === null || $coversEveryLibrary || $folders === []) {
            return;
        }

        $phasesByType = [];
        foreach (ScanPhase::mediaServers() as $phase) {
            $type = $phase->mediaServerType();
            if ($type !== null && $this->progress->plan()->includes($phase)) {
                $phasesByType[$type] = $phase;
            }
        }
        if ($phasesByType !== []) {
            $this->leaveOut($phasesByType, $this->mediaServerScanCoverage->typesLeftOut(array_keys($phasesByType), $folders));
        }
    }

    /**
     * Drops the phases of `$types` from the plan and records the types it dropped.
     *
     * @param array<string, ScanPhase> $phasesByType
     * @param list<string> $types
     */
    private function leaveOut(array $phasesByType, array $types): void
    {
        $phases = array_intersect_key($phasesByType, array_fill_keys($types, true));
        $this->progress->leaveOut(array_values($phases));
        foreach ($phases as $type => $phase) {
            if (!$this->progress->plan()->includes($phase)) {
                $this->leftOutTypes[] = $type;
                $this->stats->addPhaseLeftOut($phase);
            }
        }
    }

    /**
     * Records each library a forced pass read in full as settled with each connection that read
     * it, for a run that changed no file, such as Get Latest from Plex. A run that reconciled files
     * settles its media-server record at the end. A run whose lanes read the servers leaves the
     * record to the next plain scan, because their reads are not seen here.
     *
     * @param string[] $servarrDirs
     */
    private function closeForcedFills(ScanGates $gates, array $servarrDirs, bool $coversEveryLibrary): void
    {
        if ($this->runOptions->isDryRun()) {
            return;
        }
        if (!$gates->reconcileFiles && $gates->hasAnyForceMediaServer() && $this->mediaServerLibraryFills !== null) {
            $this->mediaServerLibraryFills->closeReadUnder(
                array_keys($this->mediaServerReadKeys),
                array_keys($this->mediaServerFailedKeys),
                $this->openedFence,
                $this->mediaServerFailedFolders(),
            );
        }
        if ($gates->forcePopulateServarr && $this->mediaManagerLibraryFills !== null) {
            $this->mediaManagerLibraryFills->closeReadUnder(array_keys(array_filter($this->forcedServarrReads)), $this->openedFence);
        }
    }

    /**
     * Retires the owed reads this run made and records the changed files a media server it
     * read has not listed, with the files an earlier scan left unsettled. The follow-up duty
     * reads them again when they fall due. A run that plans no unlisted phase settles the reads
     * it took and records no miss.
     *
     * It runs once the media-server phases are done at both arrangements, in this process,
     * because the changed files and the due rows live here. A run that changed no file and
     * had nothing due issues no statement.
     */
    private function settleMediaServerOwedReads(ScanState $state, bool $recordMisses = true): void
    {
        if ($this->mediaServerOwedReads === null) {
            return;
        }

        $changed = $state->getChangedFileIds();
        $fill = $this->scanFill->afterReads(
            array_keys($this->mediaServerReadKeys),
            array_keys($this->mediaServerFailedKeys),
            $this->plannedMediaServers(),
            $this->mediaServerFailedFolders(),
            $this->mediaServerReadFolders,
        );
        $this->mediaServerOwedReads->settle($this->owedReadBatch, $this->owedReadKeys);
        if ($recordMisses) {
            $this->mediaServerOwedReads->recordMisses($changed, $this->plannedMediaServers(), false, $fill);
        }
        $this->mediaServerOwedReads->closeScan($fill, $changed);
        $this->owedReadBatch = MediaServerOwedReadBatch::empty();
        $this->owedReadKeys = [];
        $this->scanFill = MediaServerScanFill::everyLibraryFilled();
    }

    /**
     * The unlisted-file phase: the changed files a media manager or a media server read did
     * not list, after every one of those reads, at both arrangements. It runs in this process,
     * because the changed files live here.
     *
     * It is a phase of its own because it can take hours on a first scan, where every file
     * changed. A large library's ran 3 h 17 min under no phase, shown under Emby's name.
     */
    private function runUnlistedPhase(ScanState $state): void
    {
        if (!$this->progress->plan()->includes(ScanPhase::unlisted())) {
            $this->settleMediaServerOwedReads($state, recordMisses: false);
            return;
        }
        $this->progress->beginPhase(ScanPhase::unlisted(), 0, 'finding the changed files the media managers did not list');
        $this->requestMediaManagerRescans($state);
        $this->progress->writeNextLine();
        $this->progress->note('finding the changed files the media servers did not list');
        $this->settleMediaServerOwedReads($state);
        $this->progress->note('');
        $this->progress->endPhase(skipped: $state->getChangedFileIds() === []);
    }

    /**
     * Keeps owed each title this run changed a file of that its media manager's read did not
     * list, and asks for the rescans that are due. See {@see UnlistedFileRescans}.
     */
    private function requestMediaManagerRescans(ScanState $state): void
    {
        if ($this->unlistedFileRescans === null || $this->runOptions->isDryRun()) {
            return;
        }

        $types = [];
        foreach (ScanPhase::mediaManagers() as $phase) {
            if ($this->progress->plan()->includes($phase)) {
                $types[] = $phase->value;
            }
        }

        $this->unlistedFileRescans->request($state->getChangedFileIds(), $types, $this->progress);
    }

    /**
     * The media servers whose phase this run's plan holds.
     *
     * @return list<MediaServerService>
     */
    private function plannedMediaServers(): array
    {
        $services = [];
        foreach (ScanPhase::mediaServers() as $phase) {
            $service = self::mediaServerOf($phase);
            if ($service !== null && $this->progress->plan()->includes($phase)) {
                $services[] = $service;
            }
        }

        return $services;
    }

    private static function mediaServerOf(ScanPhase $phase): ?MediaServerService
    {
        $type = $phase->mediaServerType();

        return $type === null ? null : MediaServerService::tryFrom($type);
    }

    /** The scan sync of a media manager phase's type, or null when no module serves it. */
    private function mediaManagerSyncOf(ScanPhase $phase): ?MediaManagerScanSync
    {
        $type = $phase->mediaManagerType();

        return $type === null ? null : $this->mediaManagerScanSyncs->forType($type);
    }

    /**
     * Queues the tag sync of each connection that syncs with its app, after a force pass
     * synced that app.
     *
     * The media manager and media server phases of Scan & Update are those apps' own sync. A
     * plain scan's gap fill is not, so a scan that raised no force gate queues nothing and reads
     * no tag. The force media manager pass syncs every media manager type, and a forced media
     * server only its own type. A type left out of the scan was not synced. The sync runs as
     * its own task, because it walks whole satellite tables.
     */
    private function startTagSyncAfterAppSync(ScanGates $gates): void
    {
        $types = $gates->forcePopulateServarr ? ConnectionRole::MediaManager->types() : [];
        $types = array_values(array_diff([...$types, ...$gates->forcedMediaServers], $this->leftOutTypes));
        if ($types === [] || $this->tagSyncTrigger === null) {
            return;
        }

        $this->tagSyncTrigger->afterAppSync($types)->log($this->resultHandler, __METHOD__);
    }

    /**
     * Hands the run's changed-title ledger to the rule queue, then reconciles those same
     * titles' inbound tag mappings.
     *
     * The mapping sweep is scoped to the ledger, which is what makes it legal on the scan path
     * under LIBRARY_SCAN_CONTRACT. A scan that found nothing new hands over an empty ledger and
     * issues no statement at all. Unscoped it would walk whole satellite tables, which is the
     * reconcile task's job and must never ride a plain scan.
     *
     * Without this a Sonarr mapping never converges on its own, because nothing seeds or
     * enqueues Sync Title Tags, so a fresh install's mappings stay stale until the
     * user finds the task and schedules it by hand.
     *
     * @param list<string> $changedTitlePaths
     */
    private function queueAndReconcileChangedTitles(array $changedTitlePaths): void
    {
        $queued = $this->changedTitleTagQueue->queueChangedTitlePaths($changedTitlePaths)
            ->log($this->resultHandler, __METHOD__);
        if ($queued->isFailure()) {
            return;
        }
        $titleIds = $queued->getValue()['title_ids'];
        if ($titleIds === []) {
            return;
        }

        // The pulled app tags first, because a rule can match on a tag an app gave the title.
        $this->titleTagInboundSync?->readTags($titleIds)->log($this->resultHandler, __METHOD__);
        if ($queued->getValue()['rules'] > 0) {
            $this->changedTitleTagQueue->applyToChangedTitles($titleIds)->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * Enriches with the satellites running alongside the media-info phase rather than after it,
     * and reports whether that happened.
     *
     * The shape is two waves, and the split is a correctness boundary rather than a tuning
     * choice.
     *
     * In wave 1 this process runs the media-info phase as the sequential path does, while child
     * processes run Sonarr and Radarr, and Plex, Jellyfin and Emby, over everything except the
     * deferred set. None of that work reads anything media info writes, because Servarr matches
     * on the external-id token in the title path and a normalized-path bulk map, and the media
     * servers match on file paths, rating keys and GUIDs.
     *
     * In wave 2, once the lanes have joined, this process enriches the deferred albums, which is
     * Lidarr plus the media servers' track attach, anything media info newly touched, and the
     * owed read pass. Lidarr's artist resolution reads the merged MusicBrainz id that media-info
     * extraction produces, and concluding there is no match before it exists persists a probe
     * row that retires that title's owed read for good.
     *
     * The deferred set is the albums this scan is still reading rather than all the music. An
     * album with no pending file had its tags read by an earlier scan and rides wave 1.
     *
     * It returns false when the scan should run sequentially, having done no work, and the
     * caller then proceeds as before.
     *
     * @param string[] $rawDirs
     * @param array<int, string> $reconcileCleanupDirs
     * @param array<int, string> $reconcileCleanupFiles
     */
    private function runParallel(
        ScanGates $gates,
        array     $rawDirs,
        array     $reconcileCleanupDirs,
        array     $reconcileCleanupFiles,
        ScanState $state,
        bool      $coversEveryLibrary,
    ): bool {
        $ledger = $state->getChangedTitlePaths();
        $servarrDirs = array_values($rawDirs !== [] ? $rawDirs : $reconcileCleanupDirs);

        $plan = $this->parallelEnrichmentCoordinator->plan(
            $gates,
            $ledger,
            // The real ids rather than an estimate. The gap fill has already been queued, so
            // this is what the media-info phase is about to process, and the deferred set is
            // computed from it.
            $gates->shouldPopulateMediaInfo() ? $state->getPendingMediaInfoIds() : [],
            $this->progress->plan()->phases,
            $servarrDirs,
            $this->prefersBulkServarrLookup($coversEveryLibrary),
        );
        if (!$plan->enabled) {
            // The providers then run as phases of their own after everything else.
            MetadataProviderStep::runAsLanes($this->progress, []);
            $this->logger->verbose('Running enrichment sequentially: ' . $plan->reason . '.', LogChannel::PARALLEL_ENRICHMENT);
            $this->recordEnrichmentShape('Enrichment runs sequentially: ' . $plan->reason . '.');
            return false;
        }
        $titlePathsByLane = self::laneTitlePathsReading($plan, $state);
        $started = $this->parallelEnrichmentCoordinator->start(
            $plan,
            $servarrDirs,
            $this->currentJobId(),
            $coversEveryLibrary,
            $titlePathsByLane,
            $this->filesTheScanHolds($state),
            $this->fence,
        );
        if ($started === null) {
            MetadataProviderStep::runAsLanes($this->progress, []);
            $this->recordEnrichmentShape('Enrichment runs sequentially because the lane processes could not be started.');
            return false;
        }
        $this->recordEnrichmentShape(sprintf(
            'Enrichment runs in %s alongside media info (%s). Media managers %s, media servers %s. %s in lane scope, %s held for wave 2.',
            CountFormatter::withNoun(count($plan->lanes), 'lane', 'lanes'),
            implode(', ', array_map(static fn(EnrichmentLane $lane): string => $lane->label(), $plan->lanes)),
            $plan->servarrForce ? 'force' : 'gap-fill',
            $plan->mediaServerForce ? 'force' : 'gap-fill',
            CountFormatter::withNoun(count($plan->laneTitlePaths), 'title', 'titles'),
            CountFormatter::withNoun(count($plan->deferredMusicTitlePaths), 'album', 'albums'),
        ));
        $limitNote = $started->limitNote();
        if ($limitNote !== '') {
            $this->recordEnrichmentShape($limitNote);
        }

        $progress = $this->progress;
        $coordinator = $this->parallelEnrichmentCoordinator;
        // A metadata provider's lane shows on the bar as its stage still to come, and its last
        // count is kept for that stage. Each other lane's end tells the providers' lanes that a
        // source answered.
        /** @var array<string, array{int, int, string}> $providerCounts */
        $providerCounts = [];
        $onEvent = static function (
            EnrichmentLane $lane,
            ScanPhase      $phase,
            string         $type,
            int            $done,
            int            $total,
            string         $note,
            float          $unitFraction,
            ?ProgressCount $count = null,
        ) use ($coordinator, $progress, $started, &$providerCounts): void {
            if ($lane->isMetadataProvider()) {
                if ($type === 'advance') {
                    $providerCounts[$lane->value] = [$done, $total, $note];
                    MetadataProviderStep::in($progress, $phase)?->advanceLane($done, $total);
                } elseif ($type === 'changed') {
                    MetadataProviderStep::in($progress, $phase)?->countChanges($done, $total);
                } elseif ($type === 'ended') {
                    MetadataProviderStep::in($progress, $phase)?->endLane();
                }

                return;
            }
            if ($type === 'end') {
                $started->post(LaneInbox::SOURCES);
            }
            $coordinator->forwardEvent($progress, $phase, $type, $done, $total, $note, $unitFraction, $count);
        };
        $forward = static function () use ($started, $onEvent): void {
            $started->drain($onEvent);
        };
        $sources = static fn(EnrichmentLane $lane): bool => !$lane->isMetadataProvider();
        $providerLanes = array_values(array_filter($plan->lanes, static fn(EnrichmentLane $lane): bool => $lane->isMetadataProvider()));
        // The ledger the providers' lanes hold, so each later post names only what is new.
        $toldTitlePaths = array_fill_keys($plan->laneTitlePaths, true);
        $closedForProviders = false;

        // Publish the drain to the whole pass, paced by
        // SettingsRegistry::SCAN_LANE_DRAIN_INTERVAL_SECONDS.
        $this->laneDrain = $forward;
        $this->lastLaneDrainAt = $this->monotonicClock->now();
        $this->earlyMergeLanes = $started;
        $this->earlyMergeHeldTitleIds = array_fill_keys($plan->deferredMusicTitleIds, true);

        // It also hangs off the reporter's own publish, so any line this process emits is also
        // the lanes' turn to be heard.
        //
        // Wiring individual call sites covers only the call sites someone thought of, and the
        // longest stretch is not among them. Wave 2's satellite walks go through sync services
        // that hold the reporter as a plain WorkProgressListener and know nothing about lanes,
        // and they run for many minutes with live children writing progress nobody reads.
        // Attaching to the publish makes the coverage structural rather than a list to keep up
        // to date.
        $this->progress->setPublishHeartbeat(function (): void {
            $this->drainLaneEventsIfDue();
        });

        try {
            // One open group covers media info, the lanes and both waves. They report into
            // it, so the bar reflects three real workloads at once and never rewinds when one of
            // them speaks after another.
            //
            // It takes enrichmentPhases() rather than the full plan, because the phases before
            // it are finished and those after it run as phases of their own once it closes. See
            // that method for why.
            $this->progress->beginConcurrentGroup(
                $this->progress->plan()->enrichmentPhases(),
                ScanPhase::mediaInfo(),
                'starting',
            );
            $this->holdSatelliteLanesForWaveTwo($plan);
            MetadataProviderStep::runAsLanes($this->progress, array_map(static fn(EnrichmentLane $lane): ScanPhase => $lane->phase(), $providerLanes));
            // The servers' lanes run beside media info for as long as the largest of their own lists.
            $serverTitles = null;
            foreach ($plan->lanes as $lane) {
                if ($lane->phase()->mediaServerType() !== null) {
                    $serverTitles = max($serverTitles ?? 0, count($titlePathsByLane[$lane->value] ?? $plan->laneTitlePaths));
                }
            }
            if ($serverTitles !== null) {
                MediaInfoStep::in($this->progress)?->sizeServerLanes($serverTitles);
            }
            // The media server phases start with their lanes, so each server's change feed is read
            // now, and its titles ride the parent's wave 2 pass, because a lane reads the ledger
            // alone. The read is inside the open group, so the server's segment of the progress
            // line says what the scan waits for.
            foreach (ScanPhase::mediaServers() as $serverPhase) {
                $this->readChangeFeedInItsLane($serverPhase);
            }

            // Wave 1, this process's share. It is the variant the sequential ladder would pick
            // from the same gates, and `advance()` and `note()` inside it route to the
            // media-info lane, so the phase bodies are untouched.
            if ($gates->forcePopulateMediaInfo) {
                $this->runForceMediaInfoPhase($reconcileCleanupDirs, $state);
            } elseif ($gates->shouldPopulateMediaInfo()) {
                $this->runPopulateMediaInfoPhase(
                    $reconcileCleanupDirs,
                    $reconcileCleanupFiles,
                    $state,
                    $gates,
                    // Through the due-guard rather than raw, because this fires once per file
                    // and a drain is file I/O.
                    function (): void {
                        $this->drainLaneEventsIfDue();
                    },
                );
            }
            $absorbedTitlePaths = $this->absorbChangesDuringScan(
                $gates,
                $state,
                $rawDirs,
                $reconcileCleanupDirs,
                $reconcileCleanupFiles,
                $coversEveryLibrary,
                function (): void {
                    $this->drainLaneEventsIfDue();
                },
            );
            if ($gates->leavesGapFillUnread()) {
                $this->leaveMediaInfoUnread($state);
            }
            // A note is sticky, so the lane's last one is cleared before the lane ends.
            $this->progress->note('');
            $this->progress->endLane(ScanPhase::mediaInfo());
            $this->tellProviderLanes($started, $state, $toldTitlePaths);

            // Join. The lanes usually finish first on a large scan, where media info is the
            // long pole, and last on a repeat scan, which is the case this exists for. The
            // providers' lanes run on through wave 2 and the unlisted check.
            $this->progress->waitForLanes();
            $started->join($onEvent, null, $sources);
            $this->logLaneOutcomes($started, $sources);
            $this->noteLaneServerReads($started);

            // Wave 2's passes answer for titles as they go, so an ended provider lane sweeps meanwhile.
            $started->sourcesWorking(true);
            try {
                $this->runWaveTwo($plan, $state, $servarrDirs, $absorbedTitlePaths, self::fullSyncsOf($started));
            } finally {
                $started->sourcesWorking(false);
            }
            $this->tellProviderLanes($started, $state, $toldTitlePaths);
            // The media-manager and media-server passes fill their satellite tables on a first
            // scan, and every pass after this one reads them.
            $this->scanPlannerStatistics?->refreshOutgrown();
            $closedForProviders = $providerLanes !== [];
        } finally {
            // This runs before shutdown, or the drain outlives the children it reads for. Both
            // handles are dropped here for the same reason. The heartbeat is a closure onto this
            // object's drain, so leaving it attached would have the next scan's reporter calling
            // into a pass that is over.
            $this->laneDrain = null;
            $this->earlyMergeLanes = null;
            $this->progress->setPublishHeartbeat(null);
            if (!$closedForProviders) {
                $started->shutdown();
            }
            $this->progress->endConcurrentGroup();
        }

        if ($closedForProviders) {
            // The providers' lanes run on through the unlisted check, whose answers their last round reads.
            try {
                $this->runUnlistedPhase($state);
                $this->finishProviderLanes($started, $state, $toldTitlePaths, $providerLanes, $providerCounts);
            } finally {
                $started->shutdown();
            }
        } else {
            $this->runUnlistedPhase($state);
        }
        $this->runMetadataProviderPhases($gates, $state, array_map(static fn(EnrichmentLane $lane): ScanPhase => $lane->phase(), $providerLanes));
        $outcomes = $started->outcomes();

        $laneIncomplete = $this->waveTwoLaneIncomplete;
        foreach ($outcomes as $outcome) {
            $laneIncomplete = $laneIncomplete || !$outcome['ok'];
            $laneOutcome = EnrichmentOutcome::fromLaneCounts($outcome['lane']->phase(), $outcome['counts']);
            // A media server lane counts what it read, so a recheck counts what it corrected here.
            if ($this->recheck && $outcome['lane']->phase()->mediaServerType() !== null) {
                $laneOutcome = new EnrichmentOutcome($laneOutcome->phase, $laneOutcome->refreshed, $laneOutcome->failed, $this->correctedTitles($outcome['changedRows']), unreadPages: $laneOutcome->unreadPages);
            }
            $this->addOutcome($laneOutcome);
            $this->deferredMerge->owe($outcome['mergeTitleIds']);
            $this->changedRows->absorb($outcome['changedRows']);
        }
        // Every pass of every source has reported now, so each row of a recheck may say what it corrected.
        $this->progress->showCorrections();
        $this->runFinalMerge($gates, $rawDirs, $state, $plan->deferredMusicTitlePaths, $laneIncomplete);
        $this->publishChangedRows();

        $this->queueAndReconcileChangedTitles($state->getChangedTitlePaths());

        return true;
    }

    /**
     * Tells the bar how much of each satellite phase wave 1 is going to cover, so the lanes
     * cannot claim the rest before wave 2 has walked it.
     *
     * The split is measured rather than estimated. Wave 1 gets `laneTitlePaths` and wave 2 gets
     * `deferredMusicTitlePaths`, and both counts are final by the time the group opens. A scan
     * with nothing deferred yields a share of 1.0 and the lanes behave as they do without a
     * hold.
     *
     * The case this exists for is the music library, where the ratio is 0 to 261. Without a hold
     * four lanes with no work each collected a full slice on exit, and the whole of wave 2, 89
     * minutes of Jellyfin and Emby section walks, ran behind five lanes reading done at 99%.
     * Media info is excluded because it has no wave 2.
     */
    private function holdSatelliteLanesForWaveTwo(ParallelEnrichmentPlan $plan): void
    {
        $waveOne = count($plan->laneTitlePaths);
        $waveTwo = count($plan->deferredMusicTitlePaths);
        if ($waveTwo === 0) {
            return;
        }

        $share = $waveOne / ($waveOne + $waveTwo);
        foreach ([...ScanPhase::mediaManagers(), ...ScanPhase::mediaServers()] as $phase) {
            $this->progress->holdLaneAt($phase, $share, $waveTwo);
        }
    }

    /**
     * Everything wave 1 could not safely do: the deferred albums, whatever media info newly
     * touched and the owed read pass.
     *
     * The Servarr scope differs by shape.
     *
     * | Shape | Scope |
     * |---|---|
     * | quick | The deferred albums and the ledger growth. A quick lane's scope was snapshotted at spawn, and the media-info phase entered a title for every file it gap-filled after that, so those titles have never been enriched by anything. |
     * | force | The deferred albums only. A force lane's scope is the scan's directories, which already contain any title the ledger could have grown by, and Sonarr and Radarr data does not depend on media-info output. Re-running the growth would be a second full pass for nothing. |
     *
     * Titles a walk took in during the scan join the scope of either shape, because the lanes
     * may have enriched them before the walk changed their files.
     *
     * Every pass is decided first, then the sources with sizable passes read side by side, each
     * in a lane of its own, while this process makes the rest, so wave 2 takes about as long as
     * its slowest source. Each media manager's owed read pass runs here after the lanes join. See
     * docs/LIBRARY_SCAN_CONTRACT.md "Wave 2 reads its sources side by side".
     *
     * @param string[] $servarrDirs
     * @param list<string> $absorbedTitlePaths See {@see absorbChangesDuringScan()}.
     * @param list<int> $fullSyncs See {@see fullSyncsOf()}.
     */
    private function runWaveTwo(ParallelEnrichmentPlan $plan, ScanState $state, array $servarrDirs, array $absorbedTitlePaths = [], array $fullSyncs = []): void
    {
        $covered = [];
        foreach ($plan->laneTitlePaths as $path) {
            $covered[$path] = true;
        }

        $ledgerGrowth = [];
        foreach ($state->getChangedTitlePaths() as $path) {
            if (!isset($covered[$path])) {
                $ledgerGrowth[] = $path;
            }
        }

        $waveTwoScope = array_values(array_unique(
            $plan->servarrForce
                ? array_merge($plan->deferredMusicTitlePaths, $absorbedTitlePaths)
                : array_merge($plan->deferredMusicTitlePaths, $ledgerGrowth, $absorbedTitlePaths),
        ));

        // Gated as the sequential path gates each manager's phase. A manager with no phase in the
        // plan has no usable connection, and the sequential scan would make none of these calls,
        // including the owed read pass, which lives inside that same gate there. Parallelism
        // changes when work happens, never what happens.
        $managers = [];
        foreach (ScanPhase::mediaManagers() as $managerPhase) {
            if (!$this->progress->plan()->includes($managerPhase)) {
                continue;
            }
            // The held albums wait for their audio, and the rest only for a file kind the manager reads.
            $reading = array_fill_keys($state->changedTitlePathsReading($managerPhase->changedFileCategories()), true);
            $held = array_fill_keys($plan->deferredMusicTitlePaths, true);
            $managers[] = [$managerPhase, $this->waveTwoMediaManagerPass($plan, $managerPhase, array_values(array_filter(
                $waveTwoScope,
                static fn(string $path): bool => isset($held[$path]) || isset($reading[$path]),
            )), $fullSyncs)];
        }
        $servers = $this->waveTwoMediaServerPasses(
            $plan,
            array_values(array_unique([...$ledgerGrowth, ...$absorbedTitlePaths])),
            $servarrDirs,
            $absorbedTitlePaths,
            $state,
        );

        $passesByLane = $this->waveTwoLanes($plan, $managers, $servers);
        $started = $passesByLane === [] ? null : $this->parallelEnrichmentCoordinator->startWaveTwo(
            $passesByLane,
            $this->currentJobId(),
            count(array_filter($plan->lanes, static fn(EnrichmentLane $lane): bool => $lane->isMetadataProvider())),
            $this->filesTheScanHolds($state),
            $this->fence,
        );
        if ($started === null) {
            $passesByLane = [];
        }
        [$lanes, $atOnce] = $started ?? [null, 1];
        $waveOneDrain = $this->laneDrain;
        $progress = $this->progress;
        $coordinator = $this->parallelEnrichmentCoordinator;
        $onEvent = static function (
            EnrichmentLane $lane,
            ScanPhase      $phase,
            string         $type,
            int            $done,
            int            $total,
            string         $note,
            float          $unitFraction,
            ?ProgressCount $count = null,
        ) use ($coordinator, $progress): void {
            $coordinator->forwardEvent($progress, $phase, $type, $done, $total, $note, $unitFraction, $count);
        };
        if ($lanes !== null) {
            $inProcess = count($managers) + count($servers) > count($passesByLane) ? 1 : 0;
            $this->progress->waveTwoRunsAtOnce(min($atOnce, count($passesByLane)) + $inProcess);
            $this->recordEnrichmentShape(sprintf(
                'Wave 2 reads %s in lanes of their own, %d at once, beside what this process reads.',
                implode(', ', array_map(static fn(string $lane): string => EnrichmentLane::tryFrom($lane)?->label() ?? $lane, array_keys($passesByLane))),
                min($atOnce, count($passesByLane)),
            ));
            // Every drain from here on hears the wave 2 lanes too, the publish heartbeat's included.
            $this->laneDrain = static function () use ($waveOneDrain, $lanes, $onEvent): void {
                if ($waveOneDrain !== null) {
                    $waveOneDrain();
                }
                $lanes->drain($onEvent);
            };
        }

        try {
            foreach ($managers as [$managerPhase, $pass]) {
                if (!isset($passesByLane[EnrichmentLane::forPhase($managerPhase)->value ?? ''])) {
                    $this->runWaveTwoMediaManager($plan, $managerPhase, $pass);
                }
            }
            foreach ($servers as [$serverPhase, $passes]) {
                if (!isset($passesByLane[EnrichmentLane::forPhase($serverPhase)->value ?? ''])) {
                    $this->runWaveTwoMediaServer($serverPhase, $passes);
                }
            }
            if ($lanes !== null) {
                $lanes->join($onEvent, $waveOneDrain);
                $this->logLaneOutcomes($lanes, static fn(EnrichmentLane $lane): bool => true);
                $this->keepWaveTwoLaneBooks($lanes, $managers, $servers);
            }
        } finally {
            if ($lanes !== null) {
                $this->laneDrain = $waveOneDrain;
                $lanes->shutdown();
            }
        }
    }

    /**
     * The sources whose wave 2 passes are each big enough to be worth a process of their own,
     * keyed by lane value, when at least two are, and none otherwise, because one source alone in
     * a lane only adds the cost of starting it. A pass is big enough when it walks the albums
     * wave 1 held back, as Lidarr's sync and each media server's music pass do, or reads at least
     * {@see SettingsRegistry::SCAN_PARALLEL_MIN_QUICK_TITLES} titles, as wave 1's lanes are
     * sized.
     *
     * @param list<array{ScanPhase, WaveTwoPass|null}> $managers
     * @param list<array{ScanPhase, list<WaveTwoPass>}> $servers
     * @return array<string, list<WaveTwoPass>>
     */
    private function waveTwoLanes(ParallelEnrichmentPlan $plan, array $managers, array $servers): array
    {
        $sizable = static function (WaveTwoPass $pass) use ($plan): bool {
            $titles = count($pass->scopePaths);
            foreach ($pass->pendingTitlePaths as $paths) {
                $titles += count($paths);
            }
            foreach ($pass->feedTitles as $feed) {
                $titles += count($feed->titlePaths);
            }

            return ($pass->walksHeldWork && $plan->hasDeferredMusic())
                || $titles >= SettingsRegistry::SCAN_PARALLEL_MIN_QUICK_TITLES;
        };
        $lanes = [];
        foreach ($managers as [$phase, $pass]) {
            $lane = EnrichmentLane::forPhase($phase);
            if ($lane !== null && $pass !== null && $sizable($pass)) {
                $lanes[$lane->value] = [$pass];
            }
        }
        foreach ($servers as [$phase, $passes]) {
            $lane = EnrichmentLane::forPhase($phase);
            if ($lane !== null && array_filter($passes, $sizable) !== []) {
                $lanes[$lane->value] = $passes;
            }
        }

        return count($lanes) >= 2 ? $lanes : [];
    }

    /**
     * One media manager's scoped wave 2 sync over its titles among the deferred albums and the
     * ledger growth, or null when it makes none. The owed read pass always follows it, so it is
     * one of two passes left on the lane's row.
     *
     * A force shape's wave 2 scope is the deferred albums alone, which only the media manager
     * that syncs music albums can own, so the others skip that sync rather than read the album
     * paths for nothing.
     *
     * @param list<string> $waveTwoScope
     * @param list<int> $fullSyncs See {@see fullSyncsOf()}.
     */
    private function waveTwoMediaManagerPass(ParallelEnrichmentPlan $plan, ScanPhase $phase, array $waveTwoScope, array $fullSyncs): ?WaveTwoPass
    {
        if ($phase->mediaManagerType() === null || $this->mediaManagerSyncOf($phase) === null) {
            return null;
        }
        if ($waveTwoScope === [] || ($plan->servarrForce && !$phase->syncsMusicAlbums())) {
            return null;
        }
        $this->logger->verbose(sprintf(
            'Wave 2 %s %s sync for %s (%s held back).',
            LogText::name($phase->shortLabel()),
            $plan->servarrForce ? 'force' : 'quick',
            CountFormatter::withNoun(count($waveTwoScope), 'title folder', 'title folders'),
            CountFormatter::withNoun(count($plan->deferredMusicTitlePaths), 'album', 'albums'),
        ), LogChannel::PARALLEL_ENRICHMENT);

        return new WaveTwoPass(
            WaveTwoPassKind::ManagerScoped,
            $phase->syncsMusicAlbums() ? 'held albums and new titles' : 'titles media info added',
            2,
            $phase->syncsMusicAlbums(),
            $waveTwoScope,
            force: $plan->servarrForce,
            preferBulkPathLookup: $plan->preferBulkServarrLookup,
            heldBack: $plan->servarrForce ? new HeldBackAlbums($plan->deferredMusicTitleIds, $fullSyncs) : null,
        );
    }

    /**
     * One media manager's share of wave 2 in this process: its scoped sync when it makes one, then
     * its owed read pass, reported under its own phase.
     */
    private function runWaveTwoMediaManager(ParallelEnrichmentPlan $plan, ScanPhase $phase, ?WaveTwoPass $pass): void
    {
        $type = $phase->mediaManagerType();
        $sync = $this->mediaManagerSyncOf($phase);
        if ($type === null || $sync === null) {
            $this->progress->endLane($phase);
            return;
        }
        if ($pass === null) {
            $this->runMediaManagerOwedPass($phase, 'titles not yet answered', 1);
            return;
        }

        // Wave 1's lane was the first pass, the scoped sync is the next, and the owed read pass
        // is always the last.
        $this->progress->setParentLane($phase, $pass->name, $pass->passesLeft, $pass->walksHeldWork);
        // Verdicts are live here, because this is the post-mediainfo pass the deferred set was
        // waiting for and a match clears any stale absence row.
        $paths = $this->fence->select($pass->scopePaths);
        $stats = $pass->force
            ? $sync->syncForceForScan($type, $paths, $plan->preferBulkServarrLookup, $this->progress, deferredMerge: $this->deferredMerge, heldBack: $pass->heldBack)
            : $sync->syncChangedTitlesForScan($type, $paths, $this->progress, $this->deferredMerge);
        $this->publishServarrUpdates($stats, $phase);
        $this->runMediaManagerOwedPass($phase, 'titles not yet answered');
    }

    /**
     * A media manager's owed read pass, the last of its wave 2 passes, which always runs in this
     * process after the lanes join. It is unscoped by kind, so it belongs here and nowhere else. A
     * probe row is a permanent verdict, and one concluded before media info ran would be wrong for
     * every deferred album it touched. It is a pass of its own, named on the lane's row, and
     * counts its own titles.
     */
    private function runMediaManagerOwedPass(ScanPhase $phase, string $name, int $passesLeft = 1): void
    {
        $type = $phase->mediaManagerType();
        $sync = $this->mediaManagerSyncOf($phase);
        if ($type === null || $sync === null) {
            $this->progress->endLane($phase);
            return;
        }
        $this->progress->setParentLane($phase, $name, $passesLeft);
        $recoveryStats = $sync->syncOwedTitles($type, $this->fence, $this->progress, $this->deferredMerge);
        $this->publishServarrUpdates($recoveryStats, $phase);
        $recovered = $recoveryStats->getUpdated() + $recoveryStats->getUnchanged() + $recoveryStats->getFailed() + $recoveryStats->unlisted()->total();
        if ($recovered > 0) {
            $this->logger->verbose(sprintf(
                '%s owed reads covered %s a previous scan left unanswered.',
                LogText::name($phase->shortLabel()),
                CountFormatter::withNoun($recovered, 'title', 'titles'),
            ), LogChannel::PARALLEL_ENRICHMENT);
        }
        $this->progress->endLane($phase);
    }

    /**
     * The media-server half of wave 2, which is two passes per server that must not be conflated.
     *
     * The first pass walks the music sections the lane skipped, with the lane's own force flags.
     * The lane left their watermarks untouched, through {@see MusicSectionMode}, and this is the
     * pass that advances them. The second pass covers the ledger growth on a quick shape, the
     * titles media info entered after the lane snapshotted its scope, which no pass has covered
     * yet.
     *
     * The two overlap, and the second must not re-walk what the first did. Every deferred album
     * is in the ledger growth by construction, because it owns a file in the media-info queue, so
     * populating it enters its title path into the ledger and the lane's snapshot never contained
     * it. On a `scan-all` job over 138,000 files both passes reported `in_scope=4600`, the same
     * 4,600 album paths twice.
     *
     * It cost about 5 s there only because the music pass had advanced each music section's watermark
     * and the growth pass found them fresh, which is the lucky case. A single failed page
     * anywhere in the music walk withholds that watermark by design, so the next scan re-walks
     * it, and the growth pass would then re-walk the whole music library immediately in the same
     * run, 2 hours 42 minutes of exact duplicate, defeating the deferral it protects.
     *
     * Excluding music from the growth pass is lossless rather than a narrowing, because the only
     * music paths the ledger can have grown by are deferred albums and the music pass walks whole
     * sections, so it covered every album in them regardless of scope. Non-music growth still
     * gets its full pass, so no title loses coverage.
     *
     * The due owed reads ride the growth pass, because the lanes snapshotted the ledger alone.
     * The feed was read as the lanes started, and its titles ride both passes as the owed reads
     * do, which the feed decides first.
     *
     * @param list<string> $ledgerGrowth
     * @param string[] $servarrDirs
     * @param list<string> $absorbedTitlePaths Titles a walk took in during the scan, which a
     *        force shape's growth pass covers, because its lanes may have read them before.
     * @return list<array{ScanPhase, list<WaveTwoPass>}> Each planned server's passes, in order.
     */
    private function waveTwoMediaServerPasses(ParallelEnrichmentPlan $plan, array $ledgerGrowth, array $servarrDirs, array $absorbedTitlePaths = [], ?ScanState $state = null): array
    {
        $musicScope = $plan->mediaServerForce ? array_values($servarrDirs) : $plan->deferredMusicTitlePaths;
        $walkMusic = $plan->hasDeferredMusic() && $musicScope !== [];
        $changedScope = $plan->mediaServerForce ? $absorbedTitlePaths : $ledgerGrowth;

        $servers = [];
        foreach (ScanPhase::mediaServers() as $phase) {
            $service = self::mediaServerOf($phase);
            if ($service === null || !$this->progress->plan()->includes($phase)) {
                continue;
            }
            // A server reads again only the titles a file kind it reads changed.
            $reading = $state === null ? null : array_fill_keys($state->changedTitlePathsReading($phase->changedFileCategories()), true);
            $growthScope = $reading === null ? $changedScope : array_values(array_filter($changedScope, static fn(string $path): bool => isset($reading[$path])));
            $feedTitles = $this->readChangeFeed($phase);
            $pendingTitlePaths = $this->pendingTitlePathsFor($phase);
            $walkGrowth = $growthScope !== [] || $pendingTitlePaths !== [] || $feedTitles !== [];
            $walkCovers = $this->walkCoversFor($service);
            // Wave 1's lane was the first pass. Each pass below counts its own work on the
            // lane's row under its own name.
            $count = 1 + ($walkMusic ? 1 : 0) + ($walkGrowth ? 1 : 0);
            $number = 1;
            $passes = [];
            if ($walkMusic) {
                $number++;
                $passes[] = new WaveTwoPass(
                    WaveTwoPassKind::ServerMusic,
                    'music',
                    $count - $number + 1,
                    true,
                    $musicScope,
                    force: $plan->mediaServerForce,
                    respectWatermark: !$plan->mediaServerForce,
                    fullWalk: $plan->mediaServerForce && $plan->fullMediaServerWalk,
                    musicSections: MusicSectionMode::Only,
                    feedTitles: $feedTitles,
                    walkCovers: $walkCovers,
                );
            }
            if ($walkGrowth) {
                $number++;
                $passes[] = new WaveTwoPass(
                    WaveTwoPassKind::ServerGrowth,
                    'titles read during the scan',
                    $count - $number + 1,
                    false,
                    $growthScope,
                    // The music sections in this scope were walked by the pass above, over a scope
                    // that contains all of them. See this method's docblock for why re-offering
                    // them is redundant at best and a full duplicate walk at worst.
                    musicSections: $walkMusic ? MusicSectionMode::Exclude : MusicSectionMode::Include,
                    pendingTitlePaths: $pendingTitlePaths,
                    feedTitles: $feedTitles,
                    walkCovers: $walkCovers,
                );
            }
            $servers[] = [$phase, $passes];
        }

        return $servers;
    }

    /**
     * One media server's wave 2 passes in this process, each under its own name on the lane's
     * row, then the save of its change feed's cursor.
     *
     * @param list<WaveTwoPass> $passes
     */
    private function runWaveTwoMediaServer(ScanPhase $phase, array $passes): void
    {
        foreach ($passes as $pass) {
            $this->progress->setParentLane($phase, $pass->name, $pass->passesLeft, $pass->walksHeldWork);
            $stats = $this->runMediaServerPhase(
                $pass->scopePaths,
                $pass->force,
                $pass->respectWatermark,
                $pass->fullWalk,
                $phase,
                $pass->musicSections,
                $pass->kind === WaveTwoPassKind::ServerGrowth,
                $pass->feedTitles,
            );
            $this->keepMediaServerPassBooks($phase, $pass, $stats);
        }
        $this->finishChangeFeed($phase);
        $this->progress->endLane($phase);
    }

    /**
     * What the scanning process notes after one media server pass, made here or in a lane: the
     * owed reads the growth pass read, the pass in the job log, and its counts in the outcome.
     *
     * @param array<string, MediaServerSyncStats> $statsByConnection
     */
    private function keepMediaServerPassBooks(ScanPhase $phase, WaveTwoPass $pass, array $statsByConnection): void
    {
        if ($pass->kind === WaveTwoPassKind::ServerGrowth) {
            $this->noteMediaServerOwedReads($pass->pendingTitlePaths, $statsByConnection);
        }
        $this->recordMediaServerPass(
            $phase,
            $pass->kind === WaveTwoPassKind::ServerMusic ? 'held-back music sections' : 'titles media info entered during wave 1',
            $statsByConnection,
        );
        $this->recordMediaServerOutcome($phase, $statsByConnection);
    }

    /**
     * Keeps the books on each wave 2 lane's passes, in the order this process keeps them for its
     * own: a media manager's sync, then its owed read pass here, and a media server's passes,
     * then the save of its change feed's cursor.
     *
     * A lane that did not complete is taken up as a wave 1 lane that died is: its titles are
     * merged by the whole-library merge, a media server's pass it did not finish reads as one
     * that failed every connection, so the libraries it fills and the reads it owes stay open and
     * its change feed's cursor is not saved, and a media manager's titles wait for the next
     * scan's ledger as they do today.
     *
     * @param list<array{ScanPhase, WaveTwoPass|null}> $managers
     * @param list<array{ScanPhase, list<WaveTwoPass>}> $servers
     */
    private function keepWaveTwoLaneBooks(LaneSupervisor $lanes, array $managers, array $servers): void
    {
        $outcomes = [];
        foreach ($lanes->outcomes() as $outcome) {
            $outcomes[$outcome['lane']->value] = $outcome;
            $this->deferredMerge->owe($outcome['mergeTitleIds']);
            $this->waveTwoLaneIncomplete = $this->waveTwoLaneIncomplete || !$outcome['ok'];
        }

        foreach ($managers as [$phase, $pass]) {
            $outcome = $outcomes[EnrichmentLane::forPhase($phase)->value ?? ''] ?? null;
            if ($outcome === null) {
                continue;
            }
            $stats = $outcome['waveTwo'][0]->managerStats ?? null;
            if ($stats !== null) {
                $this->publishServarrUpdates($stats, $phase);
            }
            $this->runMediaManagerOwedPass($phase, 'titles not yet answered');
        }

        foreach ($servers as [$phase, $passes]) {
            $outcome = $outcomes[EnrichmentLane::forPhase($phase)->value ?? ''] ?? null;
            $service = self::mediaServerOf($phase);
            if ($outcome === null || $service === null) {
                continue;
            }
            foreach ($passes as $index => $pass) {
                $stats = $outcome['waveTwo'][$index]->serverStats ?? null;
                $this->noteMediaServerReads($service, $stats);
                if ($pass->feedTitles !== []) {
                    $this->scanChangeFeedStep?->noteRead($service, $stats);
                }
                $this->keepMediaServerPassBooks($phase, $pass, $stats ?? []);
            }
            $this->finishChangeFeed($phase);
            $this->progress->endLane($phase);
        }
    }

    /**
     * Writes one wave-2 media-server pass into the job log, where it outlives the scan.
     *
     * What it adds over the services' own lines is which pass they belong to, which no log
     * plumbing supplies. Wave 2 calls each service twice, once for the held-back music sections
     * and once for the ledger growth, and the services' own summaries are identical in shape, so
     * a reader sees four Plex passes with no way to tell which is which. That ambiguity is the
     * whole question of whether the second walk repeated the first.
     *
     * It also does not depend on how the levels are set. Those service summaries are at info and
     * the runner's own recaps are at verbose, so a deployment running `task_log_level: info`,
     * which production does, keeps the first and drops the second. `appendJobLogLine()` writes
     * verbatim past both thresholds, into a per-job store that does not rotate.
     *
     * @param array<string, MediaServerSyncStats> $statsByConnection
     */
    private function recordMediaServerPass(ScanPhase $phase, string $what, array $statsByConnection): void
    {
        if ($statsByConnection === []) {
            return;
        }

        $clauses = [];
        foreach ($statsByConnection as $connectionId => $stats) {
            $clauses[] = sprintf(
                '%s titles=%s files=%d fresh=%d skipped=%d',
                $connectionId,
                CountFormatter::format($stats->getTitles()),
                $stats->getFiles(),
                $stats->getSectionsFresh(),
                $stats->getSectionsSkipped(),
            );
        }

        $this->recordEnrichmentShape(sprintf(
            'Wave 2 %s pass over %s: %s.',
            $phase->shortLabel(),
            $what,
            implode('; ', $clauses),
        ));
    }

    /**
     * Runs each metadata provider phase the plan holds that no lane ran, in this process.
     *
     * Without lanes a provider reads the ids every media manager and media server wrote this
     * scan, so it runs after their phases, and it hands its titles to the final merge as they
     * do. See docs/LIBRARY_SCAN_CONTRACT.md "Metadata providers".
     *
     * @param list<ScanPhase> $laned The provider phases whose lane ran.
     */
    private function runMetadataProviderPhases(ScanGates $gates, ScanState $state, array $laned = []): void
    {
        foreach (ScanPhase::metadataProviders() as $phase) {
            $type = $phase->metadataProviderType();
            $kind = $type === null ? null : $gates->metadataProviderPass($type);
            if ($type === null || $kind === null || !$this->progress->plan()->includes($phase) || in_array($phase, $laned, true)) {
                continue;
            }

            $this->progress->beginPhase($phase, 0, 'resolving titles');
            $statsByConnection = $this->metadataProviderPhases?->run(
                $type,
                $kind,
                $this->fence->select($state->getChangedTitlePaths()),
                $this->fence,
                $this->progress,
                $gates->recheck,
            ) ?? [];

            $titles = 0;
            foreach ($statsByConnection as $stats) {
                $titles += $stats->titles;
                $this->deferredMerge->owe($stats->writtenTitleIds());
                $this->deferredMerge->owe($stats->failedTitleIds());
                $this->changedRows->titles($stats->changedTitleIds());
                $checked = MetadataProviderSyncStats::checkedTitles($stats->titles, $stats->fetched, $stats->unchanged, $stats->withoutId, $stats->failed, $stats->refused);
                $this->addOutcome(new EnrichmentOutcome($phase, $checked, $stats->failed, $stats->changed(), $stats->endedBy));
                $this->recordEnrichmentShape($stats->summary($phase->shortLabel()));
            }
            $this->progress->endPhase(skipped: $titles === 0);
        }
    }

    /**
     * Each media manager's and media server's lane scope: the lanes' titles a file kind it reads
     * changed. A metadata provider's lane takes every one.
     *
     * @return array<string, list<string>> Keyed by lane value.
     */
    private static function laneTitlePathsReading(ParallelEnrichmentPlan $plan, ScanState $state): array
    {
        $out = [];
        foreach ($plan->lanes as $lane) {
            if ($lane->isMetadataProvider()) {
                continue;
            }
            $reading = array_fill_keys($state->changedTitlePathsReading($lane->phase()->changedFileCategories()), true);
            $out[$lane->value] = array_values(array_filter($plan->laneTitlePaths, static fn(string $path): bool => isset($reading[$path])));
        }

        return $out;
    }

    /**
     * Counts each metadata provider's fetches before its pass, so the bar sizes the pass by them
     * rather than by the walk's new titles. See {@see MetadataProviderDueTitles}.
     */
    private function expectProviderFetches(ScanGates $gates, ScanState $state): void
    {
        if ($this->metadataProviderDueTitles === null) {
            return;
        }
        foreach (ScanPhase::metadataProviders() as $phase) {
            $type = $phase->metadataProviderType();
            $kind = $type === null ? null : $gates->metadataProviderPass($type);
            if ($type === null || $kind === null || !$this->progress->plan()->includes($phase)) {
                continue;
            }
            $count = $this->metadataProviderDueTitles->count($type, $kind, $this->fence->select($state->getChangedTitlePaths()), $this->fence);
            if ($count === null) {
                continue;
            }
            MetadataProviderStep::in($this->progress, $phase)?->expectFetches($count['titles'], $count['due'], $count['dueSeries']);
            $this->logger->verbose(self::owesLine($phase->shortLabel(), $count['due'], $count['titles'], $count['dueSeries']), LogChannel::LIBRARY_SCAN);
        }
    }

    /**
     * Tells the providers' lanes about the titles the scan found since it last told them, and
     * that a source answered, so each lane reads its titles' anchors again.
     *
     * @param array<string, true> $toldTitlePaths The ledger the lanes hold, which this extends.
     */
    private function tellProviderLanes(LaneSupervisor $started, ScanState $state, array &$toldTitlePaths): void
    {
        $new = [];
        foreach ($state->getChangedTitlePaths() as $titlePath) {
            if (!isset($toldTitlePaths[$titlePath])) {
                $toldTitlePaths[$titlePath] = true;
                $new[] = $titlePath;
            }
        }
        if ($new !== []) {
            $started->post(LaneInbox::TITLES, $new);
        }
        $started->post(LaneInbox::SOURCES);
    }

    /**
     * Tells the providers' lanes that every source has answered, and waits for each in its own
     * phase, where the bar spends what is left of its pass: the titles the sources named last,
     * those whose anchor a source moved, and the searches by name. See
     * docs/LIBRARY_SCAN_CONTRACT.md "Metadata providers".
     *
     * @param array<string, true> $toldTitlePaths
     * @param list<EnrichmentLane> $providerLanes
     * @param array<string, array{int, int, string}> $providerCounts Each lane's last count, by lane.
     */
    private function finishProviderLanes(LaneSupervisor $started, ScanState $state, array &$toldTitlePaths, array $providerLanes, array &$providerCounts): void
    {
        $this->tellProviderLanes($started, $state, $toldTitlePaths);
        $started->post(LaneInbox::DONE);
        foreach ($providerLanes as $lane) {
            if (!$this->progress->plan()->includes($lane->phase())) {
                continue;
            }
            $this->progress->beginPhase($lane->phase(), 0, 'finishing the titles the sources answered last');
            if (isset($providerCounts[$lane->value])) {
                [$done, $total, $note] = $providerCounts[$lane->value];
                $this->progress->advance($done, $total, $note);
            }
            $started->join(
                function (EnrichmentLane $from, ScanPhase $phase, string $type, int $done, int $total, string $note) use ($lane, &$providerCounts): void {
                    if ($type === 'changed') {
                        MetadataProviderStep::in($this->progress, $phase)?->countChanges($done, $total);

                        return;
                    }
                    if ($from !== $lane) {
                        // Another provider's lane runs on, and its stage starts from its last count.
                        if ($type === 'advance') {
                            $providerCounts[$from->value] = [$done, $total, $note];
                            MetadataProviderStep::in($this->progress, $phase)?->advanceLane($done, $total);
                        }

                        return;
                    }
                    match ($type) {
                        'advance' => $this->progress->advance($done, $total, $note),
                        'note' => $this->progress->note($note),
                        default => null,
                    };
                },
                null,
                static fn(EnrichmentLane $candidate): bool => $candidate === $lane,
            );
            $this->progress->note('');
            $this->progress->endPhase();
        }
        $this->logLaneOutcomes($started, static fn(EnrichmentLane $lane): bool => $lane->isMetadataProvider());
        // A lane that died, or missed what the scan told it, may have owed none of the titles the
        // scan found, and a later plain scan does not find them again.
        foreach ($started->outcomes() as $outcome) {
            $type = $outcome['lane']->phase()->metadataProviderType();
            if ($type !== null && !$outcome['ok']) {
                $this->metadataProviderPhases?->oweFound($type, $state->getChangedTitlePaths());
            }
        }
    }

    /**
     * Records that this run owes a canonical merge, and reads which earlier scans died owing
     * one. It runs before the first satellite write. See {@see ScanOwedMergeRepository}.
     */
    private function openOwedMerge(): void
    {
        $jobId = $this->currentJobId();
        $abandoned = $this->scanOwedMergeRepository->findAbandoned($jobId)->log($this->resultHandler, __METHOD__);
        $this->abandonedOwedMerges = $abandoned->isSuccess() ? $abandoned->getValue() : [];
        if ($this->abandonedOwedMerges !== []) {
            $this->logger->verbose(self::abandonedMergesLine(count($this->abandonedOwedMerges)), LogChannel::LIBRARY_SCAN);
        }

        $this->scanOwedMergeRepository->record($jobId)->log($this->resultHandler, __METHOD__);
        $this->expectOwedMerges();
    }

    /**
     * Tells the bar how many titles the merge step repays besides its own, see
     * {@see mergeAfterProviderRemoval()}. A connection turned on or off is recorded alone, so its
     * titles are owed first, and the count holds them.
     */
    private function expectOwedMerges(): void
    {
        $this->mediaTitleOwedMerges?->oweRecordedConnections()->log($this->resultHandler, __METHOD__);
        $owed = $this->mediaTitleOwedMerges?->owedTitles()->log($this->resultHandler, __METHOD__);
        if ($owed !== null && $owed->isSuccess()) {
            MergeStep::in($this->progress)?->expectOwed($owed->getValue());
        }
    }

    /**
     * The scan's one canonical merge, after every source has written its satellite rows.
     *
     * {@see MetadataMergeService} reads every satellite outside its write transaction and
     * writes in a later one. When sources run in parallel, a merge that reads before another
     * source's satellite write, and commits after that source's own merge, writes canonical
     * values from a stale snapshot. The syncs therefore hand their titles to
     * {@see $deferredMerge} rather than merging, and this pass merges once, with no source
     * left writing. It costs about 0.3 ms per title, about 4 s for a 13,800-title library.
     *
     * The scope is every title a sync wrote, the changed-title ledger and the deferred albums,
     * and on a force pass every title under the scan's directories. It is the whole library
     * when a force pass has no directories, when a lane died before reporting its titles, or
     * when an earlier scan died owing a merge. Only a committed merge settles this run's debt,
     * so a failed or interrupted one leaves it for the next scan.
     *
     * It is the plan's last phase, counting the titles merged of the titles owed. A merge that
     * commits owes the posters of the titles the scan fetched to {@see PosterSavesOwed}, which the Save
     * Posters task saves after the scan, so the first page that shows them finds them saved.
     * A merge over the whole library owes only the titles a sync wrote.
     *
     * @param string[] $rawDirs
     * @param list<string> $deferredTitlePaths
     */
    private function runFinalMerge(
        ScanGates $gates,
        array     $rawDirs,
        ScanState $state,
        array     $deferredTitlePaths = [],
        bool      $laneIncomplete = false,
    ): void {
        $bracketed = $this->progress->plan()->includes(ScanPhase::merge());
        if ($bracketed) {
            // A title a source changed costs the merge its files too, so the bar prices it apart.
            MergeStep::in($this->progress)?->expectChanged(count($this->changedRows->titleIds()));
            // A provider's fetch that deleted a title's data owed its merge while the scan ran.
            $this->expectOwedMerges();
            $this->progress->beginPhase(ScanPhase::merge(), 0, 'finding the titles to merge');
        }
        $merged = $this->mergeOwedTitles($gates, $rawDirs, $state, $deferredTitlePaths, $laneIncomplete);
        if ($bracketed) {
            $this->progress->note('');
            $this->progress->endPhase(skipped: !$merged);
        }
    }

    /**
     * The merge itself, reporting whether it had titles to merge.
     *
     * @param string[] $rawDirs
     * @param list<string> $deferredTitlePaths
     */
    private function mergeOwedTitles(
        ScanGates $gates,
        array     $rawDirs,
        ScanState $state,
        array     $deferredTitlePaths,
        bool      $laneIncomplete,
    ): bool {
        $forcePass = $gates->forcePopulateMediaInfo || $gates->forcePopulateServarr || $gates->hasAnyForceMediaServer();

        if ($this->abandonedOwedMerges !== [] || $laneIncomplete || ($forcePass && $rawDirs === [])) {
            $this->logger->verbose('Final merge over the whole library.', LogChannel::LIBRARY_SCAN);
            $merged = MergeProgress::mergeAsPhase($this->metadataMergeService, null, $this->progress, $this->changedRows)
                ->log($this->resultHandler, __METHOD__);
            if ($merged->isSuccess()) {
                $this->mergeAfterProviderRemoval();
                $this->settleOwedMerges();
                $this->posterSaves?->owe($this->deferredMerge->titleIds(), $this->start === ScanStart::Person);
            }
            return true;
        }

        $titlePaths = array_merge($state->getChangedTitlePaths(), $deferredTitlePaths);
        $directories = [];
        if ($forcePass) {
            foreach ($rawDirs as $rawDir) {
                $directories[] = $rawDir;
                // A directory below a title, such as a season folder, does not contain the
                // title's own path, so its title is added by path as the force syncs add it.
                $titlePath = $this->resolveTitlePath($rawDir);
                if ($titlePath !== '') {
                    $titlePaths[] = $titlePath;
                }
            }
        }

        $identities = $this->mediaIdentityRepository->findTitleIdentitiesByPaths(array_values(array_unique($titlePaths)))
            ->log($this->resultHandler, __METHOD__);
        $underDirectories = $this->mediaIdentityRepository->findTitleIdsUnderPaths($directories)
            ->log($this->resultHandler, __METHOD__);
        if ($identities->isFailure() || $underDirectories->isFailure()) {
            // The debt stays, and the next scan merges the whole library.
            return false;
        }

        $titleIds = $this->deferredMerge->titleIds();
        foreach ($identities->getValue() as $identity) {
            $titleIds[] = $identity['id'];
        }
        foreach ($underDirectories->getValue() as $titleId) {
            $titleIds[] = $titleId;
        }
        $titleIds = array_values(array_unique($titleIds));
        if ($titleIds === []) {
            // A scan that changed no title still merges the titles it owes, because owed work never
            // waits for an unrelated change, and one that read NFO files repays even with none owed,
            // because the people of an album join its artist's files then.
            $repaid = ($this->progress->plan()->includes(ScanPhase::nfo()) || $this->owesMerges()) && $this->mergeAfterProviderRemoval();
            $this->settleOwedMerges();
            return $repaid;
        }

        $this->logger->verbose('Final merge over ' . CountFormatter::withNoun(count($titleIds), 'title', 'titles') . '.', LogChannel::LIBRARY_SCAN);
        $merged = MergeProgress::mergeAsPhase($this->metadataMergeService, $titleIds, $this->progress, $this->changedRows)
            ->log($this->resultHandler, __METHOD__);
        if ($merged->isSuccess()) {
            $this->mergeAfterProviderRemoval();
            $this->settleOwedMerges();
            $this->posterSaves?->owe($titleIds, $this->start === ScanStart::Person);
        }

        return true;
    }

    /**
     * Merges the titles the connection lanes wrote once every lane has exited, while media info
     * still has files to read. Nothing writes a satellite meanwhile, because the lanes have
     * exited and media info waits between two of its chunks in this process. The held albums
     * wait for the final merge, and no debt is settled here. What the media servers show waits for it
     * too, because this run has not recorded yet which renamed files it awaits on them, and the final
     * merge covers every title of this one. See docs/LIBRARY_SCAN_CONTRACT.md "A merge when the
     * connection lanes finish".
     */
    private function mergeWhatTheLanesFinished(): void
    {
        $lanes = $this->earlyMergeLanes;
        if ($lanes === null || $this->laneDrain === null) {
            return;
        }
        $this->lastLaneDrainAt = $this->monotonicClock->now();
        ($this->laneDrain)();
        // The providers' lanes run on, and the final merge covers what they write.
        if ($lanes->hasRunningChildren(static fn(EnrichmentLane $lane): bool => !$lane->isMetadataProvider())) {
            return;
        }
        $this->earlyMergeLanes = null;
        // A lane writes its summary just before it exits, and the drain that saw it exit may
        // have read the file before that line landed.
        ($this->laneDrain)();

        $titleIds = [];
        $changedRows = new ChangedRows();
        foreach ($lanes->outcomes() as $outcome) {
            if ($outcome['lane']->isMetadataProvider()) {
                continue;
            }
            array_push($titleIds, ...$outcome['mergeTitleIds']);
            $changedRows->absorb($outcome['changedRows']);
        }
        $heldIds = $this->earlyMergeHeldTitleIds;
        $titleIds = array_values(array_filter(
            array_unique($titleIds),
            static fn(int $titleId): bool => !isset($heldIds[$titleId]),
        ));
        if ($titleIds === []) {
            return;
        }

        $startedAt = $this->monotonicClock->now();
        $merged = MergeProgress::mergeTitles($this->metadataMergeService, $titleIds, $this->progress, 'merging the titles the connections finished', $changedRows, judgeServers: false)
            ->log($this->resultHandler, __METHOD__);
        if ($merged->isFailure()) {
            return;
        }
        $this->recordEnrichmentShape(self::earlyMergeLine(count($titleIds), DurationFormatter::measuredWords($this->monotonicClock->now() - $startedAt)));
        // Published apart from the run's own set, which holds titles media info owes the final merge.
        $this->publishRowUpdates($changedRows, $heldIds);
    }

    /**
     * Merges once more every title whose metadata provider data was deleted, or whose NFO files this
     * scan read, and any an earlier sweep or scan left owed, so a value only the deleted data supplied
     * does not stay in a canonical column. A failure leaves the rest owed for the next run.
     *
     * @return bool Whether a title was owed.
     */
    private function mergeAfterProviderRemoval(): bool
    {
        $repaid = $this->mediaTitleOwedMerges?->repay(function (int $titles): bool {
            MergeStep::in($this->progress)?->advanceOwed($titles);
            $this->progress->note('Tabularr merges again the titles whose sources changed during the scan.');

            return true;
        }, $this->changedRows)->log($this->resultHandler, __METHOD__);

        return $repaid !== null && $repaid->isSuccess() && $repaid->getValue() > 0;
    }

    /**
     * Whether a title is owed a merge, or a connection turned on or off waits for its titles to be
     * owed one, read with one lookup of the owed work ledger. A failed read owes nothing now, and
     * the next scan asks again.
     */
    private function owesMerges(): bool
    {
        $owed = $this->mediaTitleOwedMerges?->anyOwed()->log($this->resultHandler, __METHOD__);

        return $owed !== null && $owed->isSuccess() && $owed->getValue() === true;
    }

    private function resolveTitlePath(string $directory): string
    {
        return $this->resolvedTitlePaths[$directory] ??= $this->titlePathResolver->getTitlePath($directory);
    }

    private function settleOwedMerges(): void
    {
        $this->scanOwedMergeRepository->settle($this->abandonedOwedMerges, $this->currentJobId())
            ->log($this->resultHandler, __METHOD__);
        $this->abandonedOwedMerges = [];
    }

    /**
     * Records each lane's outcome in the order the lanes finished, with how long each ran, so
     * the job log names the provider that set the enrichment's wall time.
     *
     * @param \Closure(EnrichmentLane): bool $which The lanes whose outcome is recorded now.
     */
    private function logLaneOutcomes(LaneSupervisor $started, \Closure $which): void
    {
        $outcomes = array_values(array_filter($started->outcomes(), static fn(array $outcome): bool => $which($outcome['lane'])));
        usort($outcomes, static fn(array $a, array $b): int => $a['seconds'] <=> $b['seconds']);
        foreach ($outcomes as $outcome) {
            $counts = [];
            foreach ($outcome['counts'] as $key => $value) {
                $counts[] = $key . '=' . $value;
            }
            // What a media server lane read reached its row as a `read` event when its summary
            // arrived, see LaneSupervisor::applyEvent(), so it is not recorded again here.
            if ($outcome['ok']) {
                $line = sprintf(
                    '%s lane finished after %s. %s',
                    $outcome['lane']->label(),
                    DurationFormatter::measuredWords((float) $outcome['seconds']),
                    $counts === [] ? 'No counts reported.' : implode(' ', $counts),
                );
                $this->logger->verbose($line, LogChannel::PARALLEL_ENRICHMENT);
                $this->recordEnrichmentShape($line);
                continue;
            }

            $this->recordEnrichmentShape(sprintf(
                '%s lane did not complete (exit %d). The next scan recovers it.',
                $outcome['lane']->label(),
                $outcome['exitCode'],
            ));

            // This is degraded rather than failed, because what the lane missed is re-found by
            // Part B's probe predicate and the media-server watermarks on the next scan, which
            // is why those exist.
            $this->logger->warning(sprintf(
                '%s lane did not complete (exit %d). The scan continues and the next one recovers it. %s',
                LogText::name($outcome['lane']->label()),
                $outcome['exitCode'],
                $outcome['message'],
            ), LogChannel::PARALLEL_ENRICHMENT);
        }
    }

    /**
     * Records how this scan's enrichment ran, where the record survives the scan.
     *
     * The `[ParallelEnrichment]` lines in app.log stay at verbose, because they are diagnostics
     * and promoting them would put per-scan noise in front of every operator. app.log rotates
     * faster than a long scan runs, because a debug-level scan writes tens of megabytes an hour,
     * so a once-per-scan decision logged only there is in a `.gz` before the scan it describes
     * has finished, and the question of whether the scan parallelized becomes unanswerable when
     * it is asked.
     *
     * The job log has neither problem, because it is per-job, it does not rotate, and it is where
     * the task monitor looks. `appendJobLogEvent()` bypasses both verbosity thresholds, so this
     * record does not depend on how the user has their levels set.
     *
     * It is written as an event rather than as a raw line. `appendJobLogLine()` writes verbatim,
     * which is right for a {@see \App\Tasks\Logging\FileLogMarker} or an already-captured
     * per-file block, and this is neither. It is a sentence in a file where every other line
     * carries a level and a timestamp, and without one it reads as a line that escaped the
     * logging convention rather than as a record.
     *
     * It is logged at info, because it is one decision per scan and an answer rather than a
     * warning, whichever way it went.
     */
    private function recordEnrichmentShape(string $line): void
    {
        $this->taskLogCapture->appendJobLogEvent(LogLevel::Info, $line);
    }

    /**
     * Answers how many files this scan holds and merges, which is what the memory kept for the
     * scanning process grows with.
     *
     * The walk's own count is too small for a scan that continues an interrupted one, because
     * such a scan walks few files or none and still reads the media info the earlier scan left
     * unread, and merges the whole library when it takes up that scan's merge. Automatic would
     * then keep only the base of the memory for the scanning process and give the rest to lanes.
     */
    private function filesTheScanHolds(ScanState $state): int
    {
        $files = max($state->getTotalScanned(), count($state->getPendingMediaInfoIds()));
        if ($this->abandonedOwedMerges === [] || $this->mediaFileScopeRepository === null) {
            return $files;
        }
        $library = $this->mediaFileScopeRepository->countLiveFiles()->log($this->resultHandler, __METHOD__);

        return $library->isSuccess() ? max($files, $library->getValue()) : $files;
    }

    /**
     * Queues every live file in scope that has no media info yet. These are the files a previous
     * run never reached, whether it was canceled, OOM-killed or interrupted.
     *
     * It sits outside {@see runPopulateMediaInfoPhase()} so it happens once per scan, because the
     * parallel-enrichment decision needs to know how much media-info work is pending and this
     * query walks every live file under the scan's scope. Calling it from both places would
     * double the cost of the scan's widest lookup, and the unit suite pins that it is called
     * once.
     *
     * @param array<int, string> $cleanupDirectories
     * @param array<int, string> $cleanupFiles
     */
    private function queueGapFillMediaInfo(
        array     $cleanupDirectories,
        array     $cleanupFiles,
        ScanState $state,
        ScanGates $gates,
    ): void {
        // The force path re-reads everything by directory, so it has no gap to fill.
        if ($gates->forcePopulateMediaInfo || !$gates->shouldPopulateMediaInfo()) {
            return;
        }

        $missingMediaInfoIds = $this->mediainfoRepository->getLiveMediaFileIdsWithoutMediaInfo(
            $cleanupDirectories,
            $cleanupFiles,
        );
        if ($missingMediaInfoIds !== []) {
            $this->logger->verbose('Gap-fill: ' . CountFormatter::withNoun(count($missingMediaInfoIds), 'live file', 'live files') . ' missing MediaInfo from a previous run. Adding to population queue.', LogChannel::LIBRARY_SCAN);
        }
        // A Scan & Update also reads once more the files whose reads timed out, which a plain
        // scan skips until they change, because a share that stalled on a file may serve it now.
        if ($gates->readsTimedOutFilesOnceMore()) {
            $timedOutIds = $this->mediainfoRepository->getLiveMediaFileIdsMarkedTimedOut($cleanupDirectories, $cleanupFiles);
            if ($timedOutIds !== []) {
                $this->logger->info(sprintf(
                    'MediaInfo reads %s once more whose earlier reads timed out.',
                    CountFormatter::withNoun(count($timedOutIds), 'file', 'files'),
                ), LogChannel::LIBRARY_SCAN);
                $missingMediaInfoIds = array_values(array_unique([...$missingMediaInfoIds, ...$timedOutIds]));
            }
        }
        if ($missingMediaInfoIds === []) {
            return;
        }

        // The walk queued its own files with their class. A file it did not queue, which an
        // earlier scan left unread, is classed by its stored extension, or a resumed first scan
        // earns its audio at the video cost and the bar runs ahead.
        $unqueued = [];
        foreach ($missingMediaInfoIds as $missingId) {
            if (!$state->queuesMediaInfo($missingId)) {
                $unqueued[] = $missingId;
            }
        }
        $audio = array_fill_keys(
            $this->mediainfoRepository->filterMediaFileIdsByExtension($unqueued, FileTypeService::extensionsIn(FileTypeService::CATEGORY_AUDIO)),
            true,
        );
        foreach ($unqueued as $missingId) {
            $state->queueMediaInfo($missingId, isset($audio[$missingId]));
        }
    }

    /**
     * Leaves out of this scan's media info reads every queued file under a share the scan
     * found lost. Nothing is written for them, so the next scan's gap fill queues them again.
     *
     * A read under a share that stopped answering waits for it with no limit, as
     * {@see PathAnswerWait} intends. Measured on Windows 11 on 2026-11-11, a share dropped 2 s
     * into a rescan of 1,000 files held the walk 83 s and the media info pass 6.5 minutes more,
     * until the share came back.
     */
    private function skipMediaInfoOnLostShares(ScanState $state): void
    {
        $roots = $state->stats()->getRootsLostDuringScan();
        if ($roots === [] || !$state->hasPendingMediaInfo()) {
            return;
        }

        $skipped = [];
        foreach (array_chunk($state->getPendingMediaInfoIds(), SettingsRegistry::LOST_SHARE_MEDIAINFO_ID_CHUNK) as $chunk) {
            // A chunk whose paths cannot be read is logged and read as it is, because the media
            // info pass bounds its wait on each file.
            $paths = $this->mediaFileRepository->findFilePathsByIds($chunk)->log($this->resultHandler, __METHOD__);
            foreach ($paths->isSuccess() ? $paths->getValue() : [] as $mediaFileId => $filePath) {
                foreach ($roots as $root) {
                    if (PathNormalizer::isDescendantOrSelf($filePath, $root)) {
                        $skipped[] = $mediaFileId;
                        break;
                    }
                }
            }
        }
        if ($skipped === []) {
            return;
        }

        $state->dropPendingMediaInfo($skipped);
        $one = count($roots) === 1;
        $this->logger->info(sprintf(
            'Media info skips %s under %s, because the scan found %s lost. The next scan that reaches %s reads %s.',
            CountFormatter::withNoun(count($skipped), 'file', 'files'),
            ListWords::firstAndMore($roots),
            $one ? 'it' : 'them',
            $one ? 'it' : 'them',
            count($skipped) === 1 ? 'it' : 'them',
        ), LogChannel::LIBRARY_SCAN);
    }

    /**
     * The silent-share budget of this scan's media info phase. It holds the roots the scan
     * found lost from the start, so neither the gap fill nor a forced refresh reads under them,
     * and it puts the folder it waits for on the phase's progress line.
     */
    private function mediaInfoShares(ScanState $state): SilentShareBudget
    {
        $progress = $this->progress;

        return new SilentShareBudget(
            lostRoots: $state->stats()->getRootsLostDuringScan(),
            onWaiting: static function (string $line) use ($progress): void {
                $progress->note($line);
            },
        );
    }

    private function currentJobId(): int
    {
        return (int) trim((string) getenv('TASK_JOB_ID'));
    }

    /**
     * Runs one connected media server type under its own monotonic progress bracket. A type
     * omitted from the runtime plan has no enabled connection and is discounted completely, with
     * no placeholder step and no service call.
     *
     * The phase first reads the server's change feed, which decides which owed reads join it,
     * and then takes the due owed reads, {@see pendingTitlePathsFor()}.
     *
     * @param list<string> $scopePaths
     */
    private function runNamedMediaServerPhase(
        ScanPhase $phase,
        array     $scopePaths,
        bool      $sweep,
        bool      $respectWatermark,
        bool      $fullWalk,
    ): void {
        if (!$this->progress->plan()->includes($phase)) {
            return;
        }

        $this->progress->beginPhase($phase, 0, 'contacting server');
        if ($this->readsChangeFeeds()) {
            $this->progress->writeNextLine();
            $this->progress->note('reading what the server says changed');
        }
        $feedTitles = $this->readChangeFeed($phase);
        $pendingTitlePaths = $this->pendingTitlePathsFor($phase);
        if ($scopePaths === [] && $pendingTitlePaths === [] && $feedTitles === []) {
            $this->finishChangeFeed($phase);
            $this->logger->verbose(LogText::name($phase->label()) . ': nothing changed in this scan, so there is no work to do.', LogChannel::LIBRARY_SCAN);
            $this->progress->note('nothing changed, skipping');
            // The phase was reached and had nothing to do. It says so explicitly rather than
            // leaving it to be inferred, because the checklist must not check a box for work that
            // never happened and this method is the only place that knows the scope was empty.
            $this->progress->endPhase(skipped: true);
            return;
        }

        $stats = $this->runMediaServerPhase(
            $scopePaths,
            $sweep,
            $respectWatermark,
            $fullWalk,
            $phase,
            carriesOwedReads: true,
            feedTitles: $feedTitles,
        );
        $this->finishChangeFeed($phase);
        $this->noteMediaServerOwedReads($pendingTitlePaths, $stats);
        $this->recordMediaServerOutcome($phase, $stats);
        $this->progress->endPhase();
    }

    /**
     * @param array<int, string> $cleanupDirectories
     */
    private function runForceMediaInfoPhase(array $cleanupDirectories, ScanState $state): void
    {
        $this->logger->verbose('Force-populating MediaInfo for scope: ' . CountFormatter::withNoun(count($cleanupDirectories), 'folder', 'folders') . '.', LogChannel::LIBRARY_SCAN);
        $shares = $this->mediaInfoShares($state);
        $stats = $this->mediainfoService->populateForLibraryForceRefresh($cleanupDirectories, $this->progress, $shares, $state->statisticsWriterRun());
        // A forced read names no file it read, so every owed listing is tried, and the videos
        // whose MediaInfo is still missing are owed again.
        $this->reportSubtitleTracks($state->takeSubtitleTrackVideos(), $state, $this->owedTrackListings(null));
        $shares->report($this->logger, LogChannel::LIBRARY_SCAN, true);
        $this->logger->verbose(sprintf(
            'Force mediainfo: Processed=%d Refreshed=%d Skipped=%d Failed=%d Gone=%d',
            $stats['processed'],
            $stats['refreshed'],
            $stats['skipped'],
            $stats['failed'],
            $stats['gone'],
        ), LogChannel::LIBRARY_SCAN);
        $state->stats()->addMediaInfoFailures($stats['failed']);
        $this->progress->recordProblems(ScanPhase::mediaInfo(), $stats['failed'], false);
        $state->stats()->addMediaInfoGone($stats['gone']);
        $state->stats()->addEnrichmentOutcome(new EnrichmentOutcome(
            ScanPhase::mediaInfo(),
            refreshed: $stats['refreshed'],
            failed: $stats['failed'],
        ));

        // The force path re-populates by directory rather than by id, so it sweeps the whole
        // library for music tracks whose tags now imply a different identity and then routes
        // their credits. Both are cheap when idle. Both sweeps walk the whole library by keyset
        // page, so both report their position rather than sitting on one line.
        $this->progress->writeNextLine();
        $this->progress->note('reconciling music tags');
        $this->musicTagIdentityRefiner->sweepAll(
            function (int $examined): void {
                $this->noteExamined('reconciling music tags', $examined);
            },
        )->log($this->resultHandler, __METHOD__);
        $this->progress->writeNextLine();
        $this->progress->note('reading the credits in music tags');
        $this->peopleCreditRouter->sweepAll(
            function (int $examined): void {
                $this->noteExamined('reading the credits in music tags', $examined);
            },
        )->log($this->resultHandler, __METHOD__);
        // No merge runs here. A force pass re-reads mediainfo for its whole scope, so a title's
        // canonical music columns can change without its disc and track identity needing
        // reconciliation, which is why runFinalMerge() covers every title under the scan's
        // directories on a force pass.
    }

    /**
     * Walks the folders that changed while this scan ran and reads media info for the files the
     * walk queued, and returns every title the walk changed, those already in the ledger too.
     *
     * It runs at the end of the media info pass, inside its bracket, so the count continues
     * and the phases after it take the titles in. A title the walk replaced a file of is usually
     * in the ledger and in wave 1's lane scope already, so wave 2 reads it again for the new
     * file. Only a run that does what a plain scan does walks them, because a queued watch scan
     * is a plain scan. See {@see ScanChangeAbsorber}.
     *
     * @param string[] $rawDirs
     * @param array<int, string> $cleanupDirectories
     * @param array<int, string> $cleanupFiles
     * @param (callable(): void)|null $onTick
     * @return list<string>
     */
    private function absorbChangesDuringScan(
        ScanGates $gates,
        ScanState $state,
        array     $rawDirs,
        array     $cleanupDirectories,
        array     $cleanupFiles,
        bool      $coversEveryLibrary,
        ?callable $onTick = null,
    ): array {
        if ($this->scanChangeAbsorber === null || !$gates->covers(ScanGates::scan())) {
            return [];
        }

        $scopeRoots = $coversEveryLibrary ? [] : array_values($rawDirs !== [] ? $rawDirs : $cleanupDirectories);
        // The walk shows on a Changed Folders row of its own, and media info waits for it.
        $newPending = $this->scanChangeAbsorber->absorb($state, $scopeRoots, $this->rowUpdatePublisher, $this->currentJobId(), $this->progress);
        $added = $state->drainNewRowIds();
        if ($added !== []) {
            $this->rowUpdatePublisher->publishFilesInserted($added);
        }
        if ($newPending !== [] && $gates->shouldPopulateMediaInfo()) {
            $this->runPopulateMediaInfoPhase($cleanupDirectories, $cleanupFiles, $state, $gates, $onTick, $newPending);
        }

        return $state->getTakenInTitlePaths();
    }

    /**
     * Says in the scan's log how many files the walk left without MediaInfo, while Read MediaInfo
     * in Library Scans is off, and owes the listing of the videos it noted for the New Subtitles
     * page, because the note lives only as long as this scan and their tracks are listed once
     * Read Missing MediaInfo or a later scan reads them.
     */
    private function leaveMediaInfoUnread(ScanState $state): void
    {
        $left = count($state->getPendingMediaInfoIds());
        $this->logger->info(sprintf(
            NameMark::fromStars('*Read MediaInfo in Library Scans* is off, so this scan read no MediaInfo, and %s found or changed %s for *Read Missing MediaInfo* or a later scan.'),
            CountFormatter::withNoun($left, 'file it', 'files it'),
            $left === 1 ? 'waits' : 'wait',
        ), LogChannel::LIBRARY_SCAN);
        $this->reportSubtitleTracks($state->takeSubtitleTrackVideos(), $state);
    }

    /**
     * Lists on the New Subtitles page the subtitle tracks of each video the scan found new or
     * changed, now that MediaInfo has read them. MediaInfo is read only while List New Subtitles
     * and List Embedded Subtitles are both on, because only then is a track that arrives listed.
     * A video whose MediaInfo is missing, because its read failed, is owed to a later scan,
     * whose gap fill reads it and lists its tracks then.
     *
     * @param list<int> $noted The videos this scan noted, whose MediaInfo it just read.
     * @param array<int, TracksATaskAdded> $owed The videos an earlier scan owed, with the tracks a task added since.
     */
    private function reportSubtitleTracks(array $noted, ScanState $state, array $owed = []): void
    {
        $mediaFileIds = [...$noted, ...array_keys($owed)];
        if ($this->embeddedTrackChecks === null || $mediaFileIds === [] || !$this->embeddedTrackChecks->listsArrivingTracks()) {
            return;
        }
        $unread = [];
        foreach (array_values(array_unique($mediaFileIds)) as $mediaFileId) {
            $record = $this->mediainfoRepository->findRecordByMediaFileId($mediaFileId)->log($this->resultHandler, __METHOD__);
            if ($record->isFailure() || $record->getValue() === null) {
                $unread[] = $mediaFileId;
                continue;
            }
            if ($record->getValue()->textTracks === []) {
                continue;
            }
            $this->embeddedTrackChecks->videoFound($mediaFileId, $record->getValue()->textTracks, $owed[$mediaFileId] ?? new TracksATaskAdded())->log($this->resultHandler, __METHOD__);
        }
        $this->embeddedTrackChecks->oweListing($unread, $owed)->log($this->resultHandler, __METHOD__);
    }

    /**
     * The videos among these, or every video when none are given, whose subtitle tracks an
     * earlier scan owed a listing, taken so they are listed once, with the tracks a task added to each.
     *
     * @param list<int>|null $mediaFileIds
     * @return array<int, TracksATaskAdded>
     */
    private function owedTrackListings(?array $mediaFileIds): array
    {
        if ($this->embeddedTrackChecks === null) {
            return [];
        }
        $taken = $this->embeddedTrackChecks->takeOwedListings($mediaFileIds)->log($this->resultHandler, __METHOD__);

        return $taken->isFailure() ? [] : $taken->getValue();
    }

    /**
     * Notes the title folder of each file that was replaced or removed before its media info
     * was read, so the scan walks those folders again before it ends.
     *
     * @param list<int> $goneFileIds
     */
    private function noteGoneFolders(array $goneFileIds, ScanState $state): void
    {
        if ($goneFileIds === []) {
            return;
        }
        // Paths that cannot be read are logged, and their folders wait for the next scan.
        $paths = $this->mediaFileRepository->findFilePathsByIds($goneFileIds)->log($this->resultHandler, __METHOD__);
        foreach ($paths->isSuccess() ? $paths->getValue() : [] as $filePath) {
            $titlePath = $this->scanTitlePathCache->resolve($filePath);
            $state->noteGoneFolder($titlePath !== '' ? $titlePath : PathNormalizer::normalize(dirname($filePath)));
        }
    }

    /**
     * @param array<int, string> $cleanupDirectories
     * @param array<int, string> $cleanupFiles
     * @param (callable(): void)|null $onTick Called once per file. The parallel path uses it to
     *        drain its lane children's progress without a supervision loop of its own.
     * @param list<int>|null $onlyIds The files to read, or null for every file the scan queued.
     */
    private function runPopulateMediaInfoPhase(
        array     $cleanupDirectories,
        array     $cleanupFiles,
        ScanState $state,
        ScanGates $gates,
        ?callable $onTick = null,
        ?array    $onlyIds = null,
    ): void {
        $pendingIds = $onlyIds ?? $state->getPendingMediaInfoIds();
        if ($pendingIds === []) {
            return;
        }

        $this->logger->verbose('Populating MediaInfo for ' . CountFormatter::withNoun(count($pendingIds), 'file', 'files') . ' after scan completion.', LogChannel::LIBRARY_SCAN);

        $rowPublisher = $this->rowUpdatePublisher;
        $scanTitlePathCache = $this->scanTitlePathCache;
        $mediainfoService = $this->mediainfoService;
        // What the step last said about the number of reads at once, while MediaInfo Workers
        // is Automatic. It is said again whenever it changes, and at the start of each chunk,
        // because the music steps between two chunks put their own words in its place.
        $readPaceNote = null;

        // One budget for every chunk, so a share that stopped answering costs the phase its
        // silent-share budget once, and is named in one line at the end.
        $shares = $this->mediaInfoShares($state);

        // The 'before' stage fires once per file, so it doubles as this phase's unit counter and
        // MediaInfoService needs no extra hook.
        //
        // A file gone before its read leaves the count and the total, so the phase ends at its
        // total rather than short of it.
        $progress = $this->progress;
        $pendingTotal = $this->mediaInfoTotal + count($pendingIds);
        // Detailed MediaInfo on Automatic lets a scan that reads few files read them in detail
        // itself, counted over every call of this phase in the scan, so the files the walk took
        // in late join the count, and a scan that reads more reads them all fast.
        $inDetail = $gates->readsMediaInfoInDetail($pendingTotal);
        $populated = $this->mediaInfoCounted;
        // The bar sizes media info by its files' classes and earns each file at its class's cost.
        [$audioFiles, $otherFiles] = $state->mediaInfoMix($pendingIds);
        MediaInfoStep::in($progress)?->size($audioFiles, $otherFiles, $inDetail);
        // The phase opened with a detail about finding files without mediainfo, and that search
        // is over because the list is in hand. Clearing it matters, because advance() carries the
        // previous detail forward and nothing else in this phase replaces it unless the library
        // contains music, so an all-series scan carried that detail from the first file to the
        // last. The counter is the description from here on.
        $progress->note('');
        $progress->advance($populated, $pendingTotal);
        // Before the first read ends there is no file to count, while the files are checked by
        // their size and modified time, which takes seconds for each batch on a slow share. The
        // line says so with the count checked, until the first file is counted.
        $countedBefore = $populated;
        $checking = false;
        $onChecked = static function (int $checked) use ($progress, &$populated, $countedBefore, &$checking, &$pendingTotal): void {
            if ($populated !== $countedBefore) {
                return;
            }
            $checking = true;
            $progress->note(sprintf('checking %s of %s files before they are read', CountFormatter::format(min($checked, $pendingTotal)), CountFormatter::format($pendingTotal)));
        };

        // Everything file-scale in this phase is per chunk: the candidate rows MediaInfoService
        // hydrates, the map from id to path that findFilePathsByIds() returns, and the resolved
        // title paths. A post-purge rescan queues the whole library here, and the unchunked form
        // held all three at library scale at once.
        //
        // Two things survive the loop, because the tail of this method needs both and neither is
        // row-shaped. $allTouchedFileIds is a packed int list at roughly 16 bytes an entry, so
        // the Mercure emits stay after the Servarr decision below, which is what makes a row
        // update carry the inline sync's data rather than only the mediainfo write.
        // $touchedTitlePathSet is title-scale, and the inline Servarr sync has to see the whole
        // union in one pass, because its bulk-map setup and tag-catalog pull are per pass rather
        // than per title. See LIBRARY_SCAN_CONTRACT.
        /** @var list<int> $allTouchedFileIds */
        $allTouchedFileIds = [];
        /** @var array<string, true> $touchedTitlePathSet */
        $touchedTitlePathSet = [];
        $mediainfoStats = ['processed' => 0, 'skipped' => 0, 'refreshed' => 0, 'failed' => 0, 'gone' => 0];

        // This batch stays larger than MediaInfoService's own populate chunk, or the worker pool
        // drains to empty at every seam. The service chunks by MEDIAINFO_POPULATE_CHUNK_SIZE and
        // hands those chunks to the pool through a producer, so the pool pulls the next one the
        // instant a slot frees. Batching here by the same constant hands it one chunk per call,
        // which exhausts the producer on its first pull and means the refill never runs on a real
        // scan. See SettingsRegistry::MEDIAINFO_SCAN_BOOKKEEPING_CHUNKS for the measurement.
        $bookkeepingBatchSize = SettingsRegistry::MEDIAINFO_POPULATE_CHUNK_SIZE
            * SettingsRegistry::MEDIAINFO_SCAN_BOOKKEEPING_CHUNKS;

        foreach (array_chunk($pendingIds, $bookkeepingBatchSize) as $chunkIndex => $pendingChunk) {
            // Between two chunks no read is in flight and no write is open, so the titles the
            // lanes finished are merged here while media info still has files to read.
            if ($chunkIndex > 0) {
                $this->mergeWhatTheLanesFinished();
            }

            /** @var list<int> $chunkTouchedFileIds */
            $chunkTouchedFileIds = [];
            /** @var list<int> $chunkGoneFileIds */
            $chunkGoneFileIds = [];
            $readPaceNote = null;

            $chunkStats = $this->mediainfoService->populateForMediaFileIds(
                $pendingChunk,
                static function (int $mediaFileId, string $stage) use (
                    $rowPublisher,
                    $progress,
                    $state,
                    &$pendingTotal,
                    $onTick,
                    &$populated,
                    &$chunkTouchedFileIds,
                    &$chunkGoneFileIds,
                    $mediainfoService,
                    &$readPaceNote,
                    &$checking
                ): void {
                    if ($stage === 'before') {
                        if ($checking) {
                            $checking = false;
                            $progress->note('');
                        }
                        $rowPublisher->publishFileScanning($mediaFileId);
                        $note = $mediainfoService->readPaceNote();
                        if ($note !== null && $note !== $readPaceNote) {
                            $readPaceNote = $note;
                            $progress->note($note);
                            // Once Automatic has settled, the bar prices the files left with
                            // the number of reads in use rather than the most it may use.
                            $settled = $mediainfoService->settledReadsAtOnce();
                            if ($settled !== null) {
                                MediaInfoStep::in($progress)?->useReads($settled);
                            }
                        }
                        $populated++;
                        $progress->countFile($state->isAudioMediaInfo($mediaFileId));
                        $progress->advance($populated, $pendingTotal);
                        if ($onTick !== null) {
                            $onTick();
                        }
                        return;
                    }
                    if ($stage === 'after') {
                        $chunkTouchedFileIds[] = $mediaFileId;
                        $rowPublisher->queueStatus($mediaFileId, RowUpdatePublisher::STATUS_COMPLETED);
                        return;
                    }
                    if ($stage === 'skipped') {
                        $rowPublisher->queueStatus($mediaFileId, RowUpdatePublisher::STATUS_NO_RESULT);
                        return;
                    }
                    if ($stage === 'failed') {
                        $rowPublisher->queueStatus($mediaFileId, RowUpdatePublisher::STATUS_FAILED);
                        return;
                    }
                    if ($stage === 'gone') {
                        $chunkGoneFileIds[] = $mediaFileId;
                        $rowPublisher->queueStatus($mediaFileId, RowUpdatePublisher::STATUS_NO_RESULT);
                        $populated--;
                        $pendingTotal--;
                        $progress->advance($populated, $pendingTotal);
                    }
                },
                $shares,
                $inDetail ? $pendingChunk : [],
                $gates->readsTimedOutFilesOnceMore(),
                $onChecked,
                $state->statisticsWriterRun(),
            );
            foreach ($chunkStats as $statKey => $statValue) {
                $mediainfoStats[$statKey] += $statValue;
            }
            $this->noteGoneFolders($chunkGoneFileIds, $state);
            // The videos this scan noted, and those an earlier scan noted and could not read,
            // whose MediaInfo this chunk just filled in.
            $this->reportSubtitleTracks($state->takeSubtitleTrackVideos($chunkTouchedFileIds), $state, $this->owedTrackListings($chunkTouchedFileIds));
            $this->mediaInfoCounted = $populated;
            $this->mediaInfoTotal = $pendingTotal;

            if ($chunkTouchedFileIds === []) {
                continue;
            }

            // Tags are authoritative, so disc and track identity is reconciled for the files
            // just tagged, scoped to those ids, which does nothing for a non-music file or an
            // already-linked track. Their people credits are then routed onto the now-linked
            // entries.
            //
            // Refining before routing is load-bearing and holds within a chunk, because the
            // router sees only entry-linked files and every id it is given was refined one line
            // above.
            $this->musicTagIdentityRefiner->refineFiles($chunkTouchedFileIds)->log($this->resultHandler, __METHOD__);
            $this->peopleCreditRouter->routeForFiles($chunkTouchedFileIds)->log($this->resultHandler, __METHOD__);

            // A tags-only music title has no Servarr or Plex sync to name it, and mediainfo is a
            // first-class merge source, so the titles whose files gained music tags are owed a
            // merge. The list is empty on a non-music scan.
            $musicTitleIds = $this->musicTagIdentityRefiner->titleIdsForFiles($chunkTouchedFileIds);
            $this->deferredMerge->owe($musicTitleIds);
            $this->changedRows->titles($musicTitleIds);

            // This chunk's paths are resolved in one query rather than one findFileById() call
            // per file, because a large populate run touches thousands of files. Paths that
            // cannot be read are logged, so a title whose file gained media info and that
            // stays out of the ledger is seen on the Events page.
            $touchedPaths = $this->mediaFileRepository->findFilePathsByIds($chunkTouchedFileIds)->log($this->resultHandler, __METHOD__);
            $touchedFilePaths = $touchedPaths->isSuccess() ? $touchedPaths->getValue() : [];
            foreach ($chunkTouchedFileIds as $touchedFileId) {
                $touchedFilePath = $touchedFilePaths[$touchedFileId] ?? '';
                if ($touchedFilePath === '') {
                    continue;
                }
                $touchedTitlePath = $scanTitlePathCache->resolve($touchedFilePath);
                if ($touchedTitlePath !== '') {
                    $touchedTitlePathSet[$touchedTitlePath] = true;
                }
            }
            unset($touchedFilePaths);

            foreach ($chunkTouchedFileIds as $touchedFileId) {
                $allTouchedFileIds[] = $touchedFileId;
            }
            unset($chunkTouchedFileIds);
        }

        $this->logger->verbose(sprintf(
            'MediaInfo populate: Processed=%d Refreshed=%d Skipped=%d Failed=%d Gone=%d',
            $mediainfoStats['processed'],
            $mediainfoStats['refreshed'],
            $mediainfoStats['skipped'],
            $mediainfoStats['failed'],
            $mediainfoStats['gone'],
        ), LogChannel::LIBRARY_SCAN);
        // Carried into the run's stats so the closing sentence can say it. A file that is
        // indexed and has no media info is a hole in the library with no symptom, and the verbose
        // line above is read only by someone already debugging.
        $state->stats()->addMediaInfoFailures($mediainfoStats['failed']);
        // A read that failed ends the MediaInfo step with errors, because its check mark says every file was read.
        $this->progress->recordProblems(ScanPhase::mediaInfo(), $mediainfoStats['failed'], false);
        $state->stats()->addMediaInfoGone($mediainfoStats['gone']);
        $shares->report($this->logger, LogChannel::LIBRARY_SCAN, false);
        // A noted video this phase queued and could not read is owed to a later scan, because
        // the note lives only as long as this scan.
        $this->reportSubtitleTracks($state->takeSubtitleTrackVideos($pendingIds), $state);

        if ($allTouchedFileIds === []) {
            return;
        }

        if ($touchedTitlePathSet !== []) {
            // When populateServarr or forcePopulateServarr is also on, the inline sync is
            // deferred to the quick-sync or force-sync phase, which runs after this one and
            // covers these paths.
            if (!$gates->populateServarr && !$gates->forcePopulateServarr) {
                $this->logger->verbose('Inline media manager force sync for ' . CountFormatter::withNoun(count($touchedTitlePathSet), 'touched title folder', 'touched title folders') . '.', LogChannel::LIBRARY_SCAN);
                // One pass per media manager type, each limited to that type's titles.
                foreach ($this->mediaManagerScanSyncs->types() as $managerType) {
                    $this->mediaManagerScanSyncs->forType($managerType)?->syncForceForScan(
                        $managerType,
                        $this->fence->select(array_map(strval(...), array_keys($touchedTitlePathSet))),
                        deferredMerge: $this->deferredMerge,
                    );
                }
            } else {
                // The quick phase's scope is the changed-title ledger, so a title that just
                // gained mediainfo is entered into it, or deferring to that phase would drop
                // it.
                foreach (array_keys($touchedTitlePathSet) as $touchedTitlePath) {
                    $state->noteChangedTitlePath($touchedTitlePath);
                }
            }
        }

        foreach ($allTouchedFileIds as $touchedFileId) {
            $this->rowUpdatePublisher->publishFileUpdated($touchedFileId);
        }
    }

    /**
     * Collects the lane children's progress when enough time has passed, and otherwise returns
     * immediately. It does nothing when no lanes are running, which covers the sequential path
     * and every phase outside the parallel block, so the phase bodies call it unconditionally.
     *
     * The guard is a monotonic clock compare and an early return, the shape
     * {@see \App\Tasks\Execution\Support\TaskProgressReporter}'s cadence check downstream uses
     * for the same reason. It uses no timers, no sleeping and nothing that can block the work.
     */
    private function drainLaneEventsIfDue(): void
    {
        if ($this->laneDrain === null) {
            return;
        }

        $now = $this->monotonicClock->now();
        if (($now - $this->lastLaneDrainAt) < SettingsRegistry::SCAN_LANE_DRAIN_INTERVAL_SECONDS) {
            return;
        }

        $this->lastLaneDrainAt = $now;
        ($this->laneDrain)();
    }

    /**
     * The note shape every uncountable sweep uses: a label and a rising count of what it has
     * looked at, with no denominator.
     *
     * The missing denominator is the honest half of this. These sweeps keyset-paginate a
     * predicate, and the only way to put a total on the line is to count that predicate first,
     * which a scan may not do to describe itself. See docs/LIBRARY_SCAN_CONTRACT.md. A count of
     * what has been examined, moving, is a true statement about a live pass, where a fraction
     * bought with a second full scan of the same tables misstates what the scan costs.
     *
     * It is a plain `note()`, because the lane drain rides the publish itself through
     * {@see ScanProgressReporter::setPublishHeartbeat()}, so no call site has to remember to pair
     * the two. That pairing was a method here, and it covered only the callers that knew to use
     * it.
     */
    private function noteExamined(string $label, int $examined): void
    {
        $this->progress->note(sprintf('%s: %s examined', $label, CountFormatter::format($examined)));
    }

    /**
     * Force-refreshes one media manager's data for every title in the given directories,
     * comparing every row against the live API.
     *
     * @param string[] $rawDirs
     */
    private function runForceServarrPhase(array $rawDirs, ScanPhase $phase, bool $preferBulkServarrLookup): void
    {
        $type = $phase->mediaManagerType();
        $sync = $this->mediaManagerSyncOf($phase);
        if ($type === null || $sync === null) {
            return;
        }

        $titlePaths = [];
        // Resolving a title path hits the path cache and, on a miss, the database. A force pass
        // is handed the whole cleanup scope, so this loop alone is minutes of silence before the
        // sync it prepares for has started.
        $resolveTotal = count($rawDirs);
        $resolvedCount = 0;
        foreach ($rawDirs as $rawDir) {
            $resolvedCount++;
            if ($resolvedCount % self::PUBLISH_PROGRESS_EVERY === 0) {
                $this->progress->note(sprintf(
                    'resolving title paths: %s/%s',
                    CountFormatter::format($resolvedCount),
                    CountFormatter::format($resolveTotal),
                ));
            }
            $resolvedPath = $this->resolveTitlePath($rawDir);
            if ($resolvedPath !== '') {
                $titlePaths[$resolvedPath] = true;
                $this->logger->debug(sprintf(
                    'Servarr force sync: resolved dir="%s" → title_path="%s"',
                    LogText::path($rawDir),
                    LogText::path($resolvedPath),
                ), LogChannel::LIBRARY_SCAN);
            } else {
                $this->logger->debug(sprintf(
                    'Servarr force sync: could not resolve title_path for dir="%s", falling back to raw path',
                    LogText::path($rawDir),
                ), LogChannel::LIBRARY_SCAN);
                $titlePaths[$rawDir] = true;
            }
        }
        $titlePathList = array_keys($titlePaths);

        $this->logger->verbose(sprintf(
            '%s force sync: running for %s (from %s), strategy=%s.',
            LogText::name($phase->shortLabel()),
            CountFormatter::withNoun(count($titlePathList), 'title folder', 'title folders'),
            CountFormatter::withNoun(count($rawDirs), 'scanned folder', 'scanned folders'),
            $preferBulkServarrLookup ? 'bulk-first' : 'targeted-first',
        ), LogChannel::LIBRARY_SCAN);
        $syncStats = $sync->syncForceForScan(
            $type,
            $this->fence->select(array_map(strval(...), $titlePathList)),
            $preferBulkServarrLookup,
            $this->progress,
            deferredMerge: $this->deferredMerge,
        );

        $this->forcedServarrReads[$type] = $syncStats->settledEveryTitle();
        $this->progress->writeNextLine();
        $this->progress->note('publishing updates');
        $this->publishServarrUpdates($syncStats, $phase);
    }

    /**
     * Gap-fills Servarr data for the titles this scan changed.
     *
     * The scope is the changed-title ledger rather than the scanned directories. Passing the
     * directories here made a plain scan a library-wide gap fill, because every title that had
     * ever failed to sync came back on every run: 3,559 of them on a large library,
     * including 687 under `Trash/` that can never resolve to a Servarr connection and 2,848 music
     * titles that dragged in a 500-call Lidarr artist probe each time. None of that is new, and
     * refreshing it belongs to Scan & Update. See docs/LIBRARY_SCAN_CONTRACT.md.
     *
     * It makes one `syncChangedTitles()` pass over the whole ledger rather than one
     * `syncQuick()` per path, because the bulk-map setup and the tag-catalog pull are per pass,
     * so a scan touching 50 titles would otherwise repeat them 50 times.
     *
     * The owed-read pass runs even when nothing changed. A scan interrupted before this phase, by
     * a cancel from the UI, an OOM kill or a reboot, leaves its titles with no satellite row and
     * the next plain scan's ledger empty. The walk owed each of those titles a read before it
     * wrote the file, so the second pass of a scan of every library reads them whatever folders
     * this scan walked, and the pass of a scan over selected paths reads those in its paths. An answer
     * retires each debt, so the pass costs one indexed read of an empty table once nothing is
     * owed. See {@see MediaManagerScanSync::syncOwedTitles()}.
     *
     * It runs once per media manager, limited to that manager's titles.
     *
     * @param list<string> $changedTitlePaths
     * @return bool True when the phase was reached and found nothing to do, which is the
     *         checklist's skipped state and which the caller can learn only from here. Returning
     *         it rather than inferring it upstream is the rule the media-server phases follow,
     *         because the code that looked is the only honest source for there being nothing
     *         here, and a checklist that guesses checks boxes for work that never happened.
     */
    private function runQuickServarrPhase(array $changedTitlePaths, ScanPhase $phase): bool
    {
        $type = $phase->mediaManagerType();
        $sync = $this->mediaManagerSyncOf($phase);
        if ($type === null || $sync === null) {
            $this->progress->note('nothing changed, skipping');
            return true;
        }
        if ($changedTitlePaths === []) {
            $this->logger->verbose(LogText::name($phase->shortLabel()) . ' quick sync: nothing changed in this scan.', LogChannel::LIBRARY_SCAN);
        } else {
            $this->logger->verbose(sprintf(
                '%s quick sync for %s.',
                LogText::name($phase->shortLabel()),
                CountFormatter::withNoun(count($changedTitlePaths), 'changed title folder', 'changed title folders'),
            ), LogChannel::LIBRARY_SCAN);
            $syncStats = $sync->syncChangedTitlesForScan($type, $this->fence->select($changedTitlePaths), $this->progress, $this->deferredMerge);
            $this->publishServarrUpdates($syncStats, $phase);
        }

        $recoveryStats = $sync->syncOwedTitles($type, $this->fence, $this->progress, $this->deferredMerge);
        $this->publishServarrUpdates($recoveryStats, $phase);

        $recovered = $recoveryStats->getUpdated() + $recoveryStats->getUnchanged() + $recoveryStats->getFailed() + $recoveryStats->unlisted()->total();
        if ($changedTitlePaths === [] && $recovered === 0) {
            $this->progress->note('nothing changed, skipping');
            return true;
        }

        if ($recovered > 0) {
            $this->logger->verbose(sprintf(
                '%s owed reads covered %s a previous scan left unanswered.',
                LogText::name($phase->shortLabel()),
                CountFormatter::withNoun($recovered, 'title', 'titles'),
            ), LogChannel::LIBRARY_SCAN);
        }

        return false;
    }

    /**
     * Queues the rows a Servarr sync changed and adds its counts to the run's outcome. The rows
     * are announced after the final merge, because a row reads canonical values only the merge
     * writes.
     */
    private function publishServarrUpdates(MediaManagerSyncStats $syncStats, ScanPhase $phase): void
    {
        $this->changedRows->absorb($syncStats->changedRows());
        $this->stats->noteUnplacedAlbums($phase->shortLabel(), $syncStats->getUnplacedTitleIds(), $syncStats->getSyncedTitleIds());
        $this->addOutcome(new EnrichmentOutcome(
            $phase,
            refreshed: $syncStats->getUpdated() + $syncStats->getUnchanged(),
            failed: $syncStats->getFailed(),
            changed: $syncStats->getUpdated(),
            unlisted: $syncStats->unlisted(),
        ));
    }

    /**
     * The titles whose stored rows a pass changed. A pass records a changed row at its own level,
     * so the titles behind the changed seasons, episodes, and files count with the changed titles.
     */
    private function correctedTitles(ChangedRows $changed): int
    {
        if ($changed->volumeIds() === [] && $changed->entryIds() === [] && $changed->fileIds() === []) {
            return count(array_unique($changed->titleIds()));
        }
        $owners = $this->mediaFileRepository->titleIdsOfRows($changed->volumeIds(), $changed->entryIds(), $changed->fileIds())
            ->log($this->resultHandler, __METHOD__);

        return count(array_unique([...$changed->titleIds(), ...($owners->isSuccess() ? $owners->getValue() : [])]));
    }

    /**
     * Adds one pass's outcome to the run's, notes on its row what it could not do, and on a recheck the titles it corrected to its row of
     * the task monitor, with the ones it could not check and whether its source stopped answering,
     * so a person sees each source come back clean, with what it mended, or short of its titles.
     */
    private function addOutcome(EnrichmentOutcome $outcome): void
    {
        $this->stats->addEnrichmentOutcome($outcome);
        // A pass that could not do some of its work, or whose source stopped answering, ends its
        // row with errors on every scan, because a check mark says every check ran without a problem.
        if ($outcome->failed > 0 || $outcome->unreadPages > 0 || $outcome->endedBy !== null) {
            $this->progress->recordProblems($outcome->phase, $outcome->failed + $outcome->unreadPages, $outcome->endedBy !== null);
        }
        if ($this->recheck && $outcome->changed !== null && $outcome->phase !== ScanPhase::mediaInfo()) {
            $this->progress->recordCorrected($outcome->phase, $outcome->changed, $outcome->refreshed + $outcome->failed, $outcome->failed, $outcome->endedBy !== null);
        }
    }

    /**
     * Adds a media server pass's counts to the run's outcome, and its changed rows to the ones
     * announced after the final merge.
     *
     * @param array<string, MediaServerSyncStats> $statsByConnection
     */
    private function recordMediaServerOutcome(ScanPhase $phase, array $statsByConnection): void
    {
        $titles = 0;
        $files = 0;
        $unreadPages = 0;
        $changed = new ChangedRows();
        foreach ($statsByConnection as $stats) {
            $titles += $stats->getTitles();
            $files += $stats->getFiles();
            $unreadPages += $stats->getPagesFailed();
            $this->changedRows->absorb($stats->changedRows());
            $changed->absorb($stats->changedRows());
        }
        $this->addOutcome(new EnrichmentOutcome($phase, refreshed: $titles, changed: $this->recheck ? $this->correctedTitles($changed) : null, unreadPages: $unreadPages));
        MediaServerStep::in($this->progress, $phase)?->recordRead($titles, $files);
    }

    private function publishChangedRows(): void
    {
        $changedRows = $this->changedRows;
        $this->changedRows = new ChangedRows();
        $this->publishRowUpdates($changedRows);
    }

    /**
     * Tells the browser about every live file whose row shows something that changed: each file
     * given, and each live file of the titles, volumes, and entries given, a page at a time, so a
     * merge of a whole library never holds all of its file ids. When those files cannot be read,
     * the failure is logged, and the changed files themselves were announced first, which changes
     * nothing the scan wrote.
     *
     * @param array<int, true> $heldTitleIds titles the final merge announces instead
     */
    private function publishRowUpdates(ChangedRows $changedRows, array $heldTitleIds = []): void
    {
        if ($changedRows->titleIds() !== [] || $changedRows->volumeIds() !== [] || $changedRows->entryIds() !== [] || $changedRows->fileIds() !== []) {
            $this->stats->recordRowsChanged();
        }
        // A force pass or a merge of a whole library hands this hundreds of thousands of files,
        // read a page at a time, so the note counts the files announced so far and has no total.
        $published = 0;
        $announced = $changedRows->eachLiveFilePage($this->mediaFileRepository, function (array $fileIds) use (&$published): void {
            foreach ($fileIds as $fileId) {
                $this->rowUpdatePublisher->publishFileUpdated($fileId);
                $published++;
                if ($published % self::PUBLISH_PROGRESS_EVERY === 0) {
                    $this->progress->note(sprintf('publishing updates: %s files', CountFormatter::format($published)));
                }
            }
        }, $heldTitleIds)->log($this->resultHandler, __METHOD__);
        if ($published === 0) {
            return;
        }
        $this->progress->note('');
        $this->logger->verbose(sprintf(
            'Enrichment changed %s, %s, %s, and %s, so %s %s to open pages.',
            CountFormatter::withNoun(count(array_diff_key(array_fill_keys($changedRows->titleIds(), true), $heldTitleIds)), 'title', 'titles'),
            CountFormatter::withNoun(count($changedRows->volumeIds()), 'volume', 'volumes'),
            CountFormatter::withNoun(count($changedRows->entryIds()), 'entry row', 'entry rows'),
            CountFormatter::withNoun(count($changedRows->fileIds()), 'file row', 'file rows'),
            $announced->isSuccess() ? 'Tabularr announced' : 'before a read failed, Tabularr announced',
            CountFormatter::withNoun($published, 'live file', 'live files'),
        ), LogChannel::LIBRARY_SCAN);
    }

    /**
     * Decorates the scanned paths with one media server type's metadata, scoped to the
     * libraries that overlap them, through {@see MediaServerSync}.
     *
     * `$sweep` true is the force refresh, a full walk plus the scoped stale sweep, and `$sweep`
     * false is a plain scan's scoped pass with no sweep. `$respectWatermark` true, which is the
     * plain scan, also skips libraries whose freshness watermark is unchanged since the last
     * walk, so a basic scan populates new content and does not re-refresh unchanged libraries.
     * See docs/LIBRARY_SCAN_CONTRACT.md.
     *
     * The Jellyfin-family watermark is a probe rather than a free header. With
     * `$respectWatermark` on, {@see \App\Connections\Jellyfin\Services\JellyfinFamilySyncService}
     * spends one sorted-descending `Limit=1` request per overlapping library to learn whether
     * anything was added. That is the whole cost of an unchanged library, and it is why the
     * plain scan stays a one-minute scan.
     *
     * `$fullWalk` is a third axis and is not the same as `$sweep`. `$sweep` says what happens
     * after the walk, and `$fullWalk` says how much of the library crosses the wire during it.
     * The force pass, with `$sweep` true, is incremental by default, resuming from each library's
     * watermark and reconciling the item count, because refreshing every row never required
     * re-downloading every row. Only the explicit deep tier raises `$fullWalk`, which is the
     * Jellyfin and Emby force actions and the Deep Scan & Update preset in
     * `ScanGates::deepScanAndUpdate()`. A library the incremental path cannot validate falls back
     * to a full walk on its own, so this flag is an override rather than the mechanism.
     *
     * Every sync is best-effort and independently guarded, because a Jellyfin outage must not
     * cost the scan its Plex decoration and none of them may fail the scan itself.
     *
     * The caller gives each selected type its own progress bracket. A plain scan selects every
     * configured type, and an explicit force action selects only the named type, so the shared
     * satellite tables cannot cause a cross-service refresh. The request never asks Plex for its
     * file checks, which belong to the Plex sync task.
     *
     * It returns each contacted connection's stats, keyed by connection id, so a caller that
     * needs a durable record of the pass can write one. See {@see recordMediaServerPass()}. It is
     * empty when the scope resolved to nothing and no service was called.
     *
     * Every read goes through {@see MediaServerSync::syncForScan()} with the run's fence, so a
     * scan over selected paths reads only the titles inside them, see {@see ScanFence}.
     *
     * @param string[] $rawDirs
     * @param bool $carriesOwedReads Whether the pass also reads the run's due owed reads and the
     *        libraries it fills, see {@see pendingTitlePathsFor()}.
     * @param array<string, MediaServerFeedTitles> $feedTitles See {@see readChangeFeed()}.
     * @return array<string, MediaServerSyncStats>
     */
    private function runMediaServerPhase(
        array            $rawDirs,
        bool             $sweep,
        bool             $respectWatermark,
        bool             $fullWalk,
        ScanPhase        $phase,
        MusicSectionMode $musicSections = MusicSectionMode::Include,
        bool             $carriesOwedReads = false,
        array            $feedTitles = [],
    ): array {
        // The raw scanned directories are the scope. The adapter resolves them to the in-scope
        // tracked titles and, when each already holds a stored item id, fetches each title
        // directly rather than walking its whole library. See docs/MEDIA_SERVERS.md "How the
        // app reads a server". It falls back to the library walk when a title
        // is unresolved or the scope is too broad, so no per-title resolution is needed here.
        $scopePaths = array_values(array_filter(array_map('trim', $rawDirs), static fn(string $p): bool => $p !== ''));
        $service = self::mediaServerOf($phase);
        $pendingTitlePaths = $carriesOwedReads ? $this->pendingTitlePathsFor($phase) : [];
        if (($scopePaths === [] && $pendingTitlePaths === [] && $feedTitles === []) || $service === null) {
            return [];
        }

        // Each type has its own try and catch, because an Emby outage must not discard the
        // Jellyfin decoration that already succeeded. A type with no enabled connection returns
        // an empty array without a single request.
        try {
            $statsByConnection = $this->mediaServerSync->syncForScan($service, $this->fence->select($scopePaths), new MediaServerSyncRequest(
                sweep            : $sweep,
                respectWatermark : $respectWatermark,
                fullWalk         : $fullWalk,
                checkFiles       : false,
                musicSections    : $musicSections,
                progress         : $this->progress,
                deferredMerge    : $this->deferredMerge,
                feedTitles       : $feedTitles,
                walkCovers       : $this->walkCoversFor($service),
                // A plain pass removes the stale rows of the shows a Jellyfin or Emby TV library's
                // count check read again, and of any other library whose count check started a full
                // walk that saw every item the server counts, as Get Recent Changes from Managers
                // and Servers does. docs/LIBRARY_SCAN_CONTRACT.md "A differing count reads only the
                // shows that differ" and "A plain scan removes the stale rows of a library its
                // count check walked in full" hold the rules, and a sweeping pass needs no such ask.
                sweepsAfterCountCheck: !$sweep,
            ), $carriesOwedReads ? $this->owedReadBatch : MediaServerOwedReadBatch::empty(), $carriesOwedReads ? $this->scanFill : MediaServerScanFill::everyLibraryFilled());
        } catch (\Throwable $throwable) {
            // Best-effort, because the scan must not fail on a media server outage.
            $this->logger->warning(LogText::name($phase->shortLabel()) . ' phase failed (continuing scan): ' . $throwable->getMessage(), LogChannel::LIBRARY_SCAN);
            $this->noteMediaServerReads($service, null);
            if ($feedTitles !== []) {
                $this->scanChangeFeedStep?->noteRead($service, null);
            }
            return [];
        }
        $this->noteMediaServerReads($service, $statsByConnection);
        if ($feedTitles !== []) {
            $this->scanChangeFeedStep?->noteRead($service, $statsByConnection);
        }

        foreach ($statsByConnection as $connectionId => $stats) {
            $this->logger->verbose(sprintf(
                '%s %s pass (%s): titles=%d members=%s files=%d fresh=%d swept=%d',
                LogText::name($phase->shortLabel()),
                $sweep ? 'force' : 'scoped',
                $connectionId,
                $stats->getTitles(),
                CountFormatter::format($stats->getMembers()),
                $stats->getFiles(),
                $stats->getSectionsFresh(),
                $stats->getSwept(),
            ), LogChannel::LIBRARY_SCAN);
        }

        return $statsByConnection;
    }

    /** The line of the titles a pass owes a fetch, of the titles it counts, and the series among them. */
    private static function owesLine(string $phase, int $due, int $titles, int $dueSeries): string
    {
        return sprintf(
            '%s owes %s of the %s of its pass. Of what it owes, %s.',
            LogText::name($phase),
            CountFormatter::format($due),
            CountFormatter::withNoun($titles, 'title', 'titles'),
            CountFormatter::withNoun($dueSeries, 'title is a series', 'titles are series'),
        );
    }

    /** The line of the earlier scans that stopped before their canonical merge. */
    private static function abandonedMergesLine(int $scans): string
    {
        return sprintf('%s stopped before %s canonical merge; this scan merges the whole library.', CountFormatter::withNoun($scans, 'earlier scan', 'earlier scans'), CountFormatter::noun($scans, 'its', 'their'));
    }

    /** The line of the titles merged early, which the final merge covers again. */
    private static function earlyMergeLine(int $titles, string $took): string
    {
        return sprintf(
            'Merged %s the connection lanes finished in %s, before media info ended. The final merge covers %s again.',
            CountFormatter::withNoun($titles, 'title', 'titles'),
            $took,
            CountFormatter::noun($titles, 'it', 'them'),
        );
    }
}
