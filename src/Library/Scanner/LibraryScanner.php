<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Config\Registry\LibraryRegistry;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Progress\StageSnapshot;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Contracts\LibraryScannerInterface;
use App\Library\Contracts\ScanProgressListener;
use App\Library\Factories\LibraryOptionsFactory;
use App\Library\Files\MediaFileRepository;
use App\Library\Identity\EmptiedTitleHandover;
use App\Library\Identity\TitleKindFill;
use App\Library\Identity\TitleMerges;
use App\Library\Libraries\LibraryFirstScans;
use App\Library\Models\EnrichmentOutcome;
use App\Library\Models\ScanStats;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanPhase;
use App\Library\ValueObjects\ScanScope;
use App\Library\ValueObjects\ScanStart;
use App\Library\ValueObjects\UnreachableDirectory;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSource;
use App\Nfo\Scan\NfoForcedRead;
use App\Nfo\Scan\NfoReadPass;

/**
 * Orchestrates a library scan. It validates the requested gates, prepares the per-scan options
 * and parser, delegates the work to two collaborators, and publishes the resulting row updates.
 *
 * {@see ScannedFilePipeline} owns the reconcile phase between disk and database, which walks the
 * scope, diffs each file against the live snapshot, applies the mutation and soft-deletes what
 * is missing. {@see CompanionItemReclaimer} closes the one order dependency that phase has, for
 * a sidecar walked before the media it names. {@see ScanEnrichmentRunner} owns the gated
 * post-reconcile phases for mediainfo, Servarr and Plex.
 *
 * The scanner keeps only the settable per-scan runtime state, the row-update publisher and the
 * progress callback that the CLI or task runner installs, and threads it into the collaborators
 * at scan time.
 */
class LibraryScanner implements LibraryScannerInterface
{
    private RowUpdatePublisher $rowUpdatePublisher;

    private ScanProgressListener $progressListener;

    /**
     * The running scan's reporter, or null between scans.
     *
     * It is per-run state on a long-lived object, so it is set at the top of {@see scan()} and
     * cleared in its `finally` rather than left behind for the next scan to be described by.
     */
    private ?ScanProgressReporter $progress = null;

    /** @var list<string> */
    private array $lastChangedTitlePaths = [];

    /** @var list<string> */
    private array $lastSidecarOnlyTitlePaths = [];

    /** @var array<string, list<string>> */
    private array $lastMoveDestinations = [];

    /** @var list<string> */
    private array $lastHeldMoveDestinations = [];

    /** @var list<string> */
    private array $lastGoneFiles = [];

    public function __construct(
        private readonly LoggerInterface            $logger,
        private readonly LibraryOptionsFactory $libraryOptionsFactory,
        private readonly ScanTitlePathCache         $scanTitlePathCache,
        private readonly ScannedFilePipeline        $scannedFilePipeline,
        private readonly ScanEnrichmentRunner       $scanEnrichmentRunner,
        private readonly ScanProgressReporterFactory $scanProgressReporterFactory,
        private readonly ScanScopeResolver          $scanScopeResolver,
        private readonly LibraryRootWait            $libraryRootWait,
        private readonly UnreadableScanPathRepository $unreadableScanPaths,
        private readonly CompanionItemReclaimer     $companionItemReclaimer,
        private readonly ScanPlannerStatistics      $scanPlannerStatistics,
        private readonly ResultHandler              $resultHandler,
        private readonly LibraryRegistry            $libraryRegistry,
        private readonly LibraryFirstScans          $libraryFirstScans,
        private readonly TitleMerges                    $titleMerges,
        private readonly ScanMediaInfoSwitch        $mediaInfoSwitch,
        // Every required dependency goes above this line, because PHP-DI does not autowire a
        // parameter that has a default and anything added after it arrives null.
        ?RowUpdatePublisher                         $rowUpdatePublisher = null,
        private readonly ?NfoReadPass               $nfoReadPass = null,
        private readonly ?NfoForcedRead             $nfoForcedRead = null,
        private readonly ?TitleKindFill             $titleKindFill = null,
        private readonly ?ScanOwedTitleReads        $owedTitleReads = null,
        private readonly ?EmptiedTitleHandover      $emptiedTitleHandover = null,
        /** Reads whether a title folder files went to held files before. Without it, none did. */
        private readonly ?MediaFileRepository       $mediaFiles = null,
    ) {
        $this->rowUpdatePublisher = $rowUpdatePublisher ?? new NullRowUpdatePublisher();
        $this->progressListener = new NullScanProgressListener();
    }

    public function setRowUpdatePublisher(RowUpdatePublisher $publisher): void
    {
        $this->rowUpdatePublisher = $publisher;
    }

    /**
     * Installs the observer for this scan's phase progress.
     *
     * It is per-scan runtime state, set by whoever launched the scan, and the task runner
     * installs the adapter that drives the dashboard. A scan that sets none reports to the null
     * listener.
     */
    public function setProgressListener(ScanProgressListener $listener): void
    {
        $this->progressListener = $listener;
    }

    /**
     * Sets whom the New Subtitles page says the subtitles the following scans find came from,
     * which is per-scan runtime state like the progress listener. See
     * {@see ScannedFilePipeline::listNewSubtitlesAs()}.
     */
    public function listNewSubtitlesAs(NewSubtitleSource $source): void
    {
        $this->scannedFilePipeline->listNewSubtitlesAs($source);
    }

    /**
     * The New Subtitles rows of the Bazarr downloads the scans listed since the last call. See
     * {@see ScannedFilePipeline::takeBazarrArrivals()}.
     *
     * @return list<int>
     */
    public function takeBazarrArrivals(): array
    {
        return $this->scannedFilePipeline->takeBazarrArrivals();
    }

    /**
     * This scan's stage checklist, or an empty snapshot when no scan is running.
     *
     * It resolves through the live reporter on every call, which is why this accessor exists
     * rather than the task being handed a snapshot. The caller,
     * {@see \App\Tasks\Execution\Support\TaskProgressReporter}, asks only when it is about to
     * write, so the checklist is built at most once per coalescing window rather than once per
     * file. Capturing a value at wire-up time would freeze the checklist at the state before
     * anything started, and capturing the reporter at wire-up time is impossible, because it
     * does not exist until `scan()` builds it.
     */
    public function stageSnapshot(): StageSnapshot
    {
        return $this->progress?->snapshot() ?? StageSnapshot::empty();
    }

    /** @return array<string, list<string>> Title folders files left in the last successful scan => the title folders they went to. */
    public function moveDestinations(): array
    {
        return $this->lastMoveDestinations;
    }

    /**
     * The title folders of {@see moveDestinations()} that hold a file that did not arrive in the
     * last successful scan, so they were there with files before it, as a series folder another
     * program moved episodes into is. A folder that holds nothing but the files the scan added or
     * found moved in, such as a folder renamed whole, is not among them.
     *
     * @return list<string>
     */
    public function heldMoveDestinations(): array
    {
        return $this->lastHeldMoveDestinations;
    }

    /**
     * The files the last successful scan found gone and marked missing, which the media servers are
     * told of as a library scan of each one's title folder. They stay out of the changed-title
     * ledger, because a title that only lost files needs no source read again.
     *
     * @return list<string>
     */
    public function goneFiles(): array
    {
        return $this->lastGoneFiles;
    }

    /** @return list<string> Changed-title ledger from the last successful scan. */
    public function changedTitlePaths(): array
    {
        return $this->lastChangedTitlePaths;
    }

    /** @return list<string> The titles of the last successful scan's ledger and the folders files left in it, whose every changed or departed file is an NFO file, other text, or an image. */
    public function sidecarOnlyTitlePaths(): array
    {
        return $this->lastSidecarOnlyTitlePaths;
    }

    /**
     * The first three dropped paths of each reason and a count of the rest, with each distinct
     * reason stated once after the paths it explains.
     *
     * "Nothing to scan" is also the task's message, its Events row and its notification, so it
     * stays short. {@see logUnreachable()} names every path in the log.
     *
     * @param list<UnreachableDirectory> $directories
     */
    private static function describeUnreachable(array $directories): string
    {
        return UnreachableDirectory::describeAll($directories);
    }

    /**
     * Whether every dropped path lies in a folder the scan gave up on because it stayed silent.
     *
     * @param list<UnreachableDirectory> $directories
     * @param list<string> $silentFolders
     */
    private static function allInside(array $directories, array $silentFolders): bool
    {
        if ($directories === [] || $silentFolders === []) {
            return false;
        }
        foreach ($directories as $directory) {
            $inside = false;
            foreach ($silentFolders as $folder) {
                $inside = $inside || PathNormalizer::isAncestorOrEqualOnDisk($folder, $directory->path);
            }
            if (!$inside) {
                return false;
            }
        }

        return true;
    }

    /**
     * Logs every dropped path with its reason at notice, so a log reader grepping for one
     * finds it, while the Events page shows the short sentence alone.
     *
     * @param list<UnreachableDirectory> $directories
     * @param bool $foldersBelowLibraryPaths Whether the scan was given only folders inside its libraries
     */
    private function logUnreachable(array $directories, bool $foldersBelowLibraryPaths): void
    {
        $this->logger->notice(sprintf(
            '%s could not be opened: %s',
            self::pathCount(count($directories), $foldersBelowLibraryPaths),
            UnreachableDirectory::describeAll($directories, PHP_INT_MAX),
        ), LogChannel::LIBRARY_SCAN);
    }

    /**
     * The paths a scan could not open, counted as library paths, or as folders when the scan was
     * given only folders inside its libraries, such as a title folder the watcher named.
     */
    private static function pathCount(int $count, bool $foldersBelowLibraryPaths): string
    {
        return $foldersBelowLibraryPaths
            ? CountFormatter::withNoun($count, 'folder', 'folders')
            : CountFormatter::withNoun($count, 'library path', 'library paths');
    }

    private function gatesToLogString(ScanGates $gates): string
    {
        $parts = [];
        if ($gates->reconcileFiles) {
            $parts[] = 'reconcileFiles';
        }
        if ($gates->populateMediaInfo) {
            $parts[] = 'populateMediaInfo';
        }
        if ($gates->forcePopulateMediaInfo) {
            $parts[] = 'forcePopulateMediaInfo';
        }
        if ($gates->populateServarr) {
            $parts[] = 'populateServarr';
        }
        if ($gates->forcePopulateServarr) {
            $parts[] = 'forcePopulateServarr';
        }
        if ($gates->populatePlex) {
            $parts[] = 'populatePlex';
        }
        if ($gates->forcedMediaServers !== []) {
            $parts[] = 'forcedMediaServers(' . implode(', ', $gates->forcedMediaServers) . ')';
        }
        if ($gates->reparseAbsoluteNumbers) {
            $parts[] = 'reparseAbsoluteNumbers';
        }
        if ($gates->forceReadNfo) {
            $parts[] = 'forceReadNfo';
        }
        return implode(', ', $parts);
    }

    /**
     * @param list<string> $watchedFiles The files a watcher's events named, whose edge hash the
     *                                   walk reads when they kept their row's size and time
     * @param array<string, array<string, list<string>>> $feedItemIds The ids each media server's change gave
     *                                   the folders Get Recent Changes from Managers and Servers queued the
     *                                   scan for, by connection config key and then by title folder, which
     *                                   the scan fetches those titles by
     * @return Result<ScanStats>
     */
    #[\Override]
    public function scan(ScanGates $gates, ScanStart $start = ScanStart::Automatic, array $watchedFiles = [], array $feedItemIds = []): Result
    {
        // Every caller's gates pass the switch here, so no entry point can read MediaInfo that
        // Read MediaInfo in Library Scans leaves out.
        $gates = $this->mediaInfoSwitch->apply($gates);
        $this->lastChangedTitlePaths = [];
        $this->lastSidecarOnlyTitlePaths = [];
        $this->lastMoveDestinations = [];
        $this->lastHeldMoveDestinations = [];
        $this->lastGoneFiles = [];

        if (!$gates->hasAnyGateEnabled()) {
            return Result::invalidArgumentFailure(
                'No scan action specified. At least one gate must be enabled.',
                LogLevel::Warning,
            )->withCategory(LogChannel::LIBRARY_SCAN);
        }

        // Every folder the resolver is about to open answers first. Its first stat of a folder
        // on a silent hard mount waits in the kernel, where the scan cannot say what it is
        // waiting for. See LibraryRootWait.
        // A folder silent past the limit is handed to the resolver, which refuses it unopened.
        // A share mounted inside one of those folders is asked with them, because the walk opens
        // it in this process. One that stays silent is left unopened and its rows are kept.
        $roots = $this->scanScopeResolver->roots();
        $rootWait = $this->libraryRootWait->awaitRoots(
            [...$roots, ...$this->scanScopeResolver->sharesMountedInside($roots)],
            $this->progressListener,
        );
        $silentFolders = $rootWait['givenUp'];

        // The scope is resolved before anything is walked, because a directory that is not on
        // disk is not a scope that finds nothing. It is a scope whose live rows would all read
        // as vanished. See ScanScope for why the two cannot be told apart here.
        $scope = $this->scanScopeResolver->resolve($silentFolders, $rootWait['marked'])->withWatchedFiles($watchedFiles)->withStartWaits($rootWait['waits']);
        if ($scope->hasUnavailableDirectories()) {
            $this->logUnreachable($scope->unavailableDirectories, $scope->namedOnlyBelowLibraryRoots);
        }
        if ($scope->isFullyUnavailable()) {
            // Each path carries what was wrong with that path, so the message names the cause
            // rather than listing every candidate cause at once. It is a notice, because the
            // cause is the storage rather than the app, and the task's failed event carries
            // this sentence as the run's one Events row. A run that named only folders inside
            // its libraries gets the scan's only file-not-found failure, which
            // LibraryScanSummary::isNothingToOpen() reads to close it completed. A run that
            // named a library path itself, or every library, fails as a filesystem failure.
            $sentence = 'Nothing to scan. None of these paths could be opened: '
                . self::describeUnreachable($scope->unavailableDirectories)
                . ' No files were indexed and nothing was removed from the library.';

            // A run whose every path was given up because its server stayed silent ends the
            // same way whether it named a title folder or a library path, because in both the
            // storage did not answer, which the Status page's checks own, so a targeted run
            // closes completed with the sentence and raises no failed-task alert.
            return ($scope->namedOnlyBelowLibraryRoots || self::allInside($scope->unavailableDirectories, $silentFolders)
                ? Result::fileNotFoundFailure($sentence, LogLevel::Notice)
                : Result::fileSystemFailure($sentence, LogLevel::Notice)
            )->withCategory(LogChannel::LIBRARY_SCAN);
        }
        if ($scope->hasUnavailableDirectories()) {
            // This logs at warning rather than debug, because the run is about to report
            // success over a library the user believes it covered. Naming the paths is what
            // tells a healthy scan apart from a mount that is down.
            $one = count($scope->unavailableDirectories) === 1;
            $this->logger->warning(sprintf(
                'Skipping %s that could not be opened. %s indexed'
                . ' files are left untouched rather than treated as deleted: %s',
                self::pathCount(count($scope->unavailableDirectories), $scope->namedOnlyBelowLibraryRoots),
                $one ? 'Its' : 'Their',
                self::describeUnreachable($scope->unavailableDirectories),
            ), LogChannel::LIBRARY_SCAN);
        }
        if ($scope->hasVanishedDirectories()) {
            // This logs at notice rather than warning, because it is the scan doing its job
            // rather than a fault. It names every folder, because the closing sentence names
            // three. It also explains the walk's invalid directory for the same path, since
            // FileSearch does not know the absence was expected.
            $one = count($scope->vanishedDirectories) === 1;
            $this->logger->notice(sprintf(
                '%s this scan was given %s, though %s, so the files indexed under %s count as missing: %s',
                CountFormatter::withNoun(count($scope->vanishedDirectories), 'folder', 'folders'),
                $one ? 'no longer exists' : 'no longer exist',
                $one ? 'its library path does' : 'their library paths do',
                $one ? 'it' : 'them',
                implode(', ', array_map(LogText::path(...), $scope->vanishedDirectories)),
            ), LogChannel::LIBRARY_SCAN);
        }

        $dirs = $scope->directories;
        $files = $scope->files;

        // The reconcile and mediainfo phases discover files through FileSearch, which reads
        // the scope from Config. The force mediainfo and Servarr phases need explicit
        // directories to know which files and titles to process, unless reconcile already ran
        // and provided cleanup directories.
        $needsExplicitScope = ($gates->forcePopulateMediaInfo || $gates->forcePopulateServarr || $gates->forceReadNfo || $gates->hasAnyForceMediaServer())
            && !$gates->reconcileFiles;
        if ($needsExplicitScope && $dirs === [] && $files === []) {
            return Result::invalidArgumentFailure(
                'Scope is required. Folders or files must be set on Config when using force-populate gates without reconcile.',
                LogLevel::Warning,
            )->withCategory(LogChannel::LIBRARY_SCAN);
        }

        // Setup, which runs on every scan.
        $options = $this->libraryOptionsFactory->create();

        $this->logger->verbose('Starting library scan. Gates: ' . $this->gatesToLogString($gates), LogChannel::LIBRARY_SCAN);
        $this->logger->debug('Scope: directories=' . count($dirs) . ' files=' . count($files), LogChannel::LIBRARY_SCAN);
        $this->logger->debug('Episode range pattern: ' . $options->getEpisodeRangePattern(), LogChannel::LIBRARY_SCAN);

        // Each scan starts with a clean title-path memo, because in worker mode the resolver
        // is long-lived and the config may have changed since the last scan. It runs even when
        // reconcile is skipped, so the enrichment phase's title-path resolution never reuses a
        // stale memo from an earlier scan.
        $this->scanTitlePathCache->reset();

        $libraries = $this->libraryRegistry->getLibrariesAndWorkFolders();
        $cleanupDirectories = ScanScopeNormalizer::normalizeDirectories($libraries, $dirs);
        $cleanupFiles = ScanScopeNormalizer::normalizeFiles($libraries, $files);
        $state = new ScanState([]);
        // The titles made from here on are the ones this scan made.
        $scanStartedAt = DbClock::now();
        $reconcileCleanupDirs = $cleanupDirectories;
        $reconcileCleanupFiles = $cleanupFiles;

        // The phase signature of this scan: which passes the gates imply, and how the 0 to 100
        // band divides between them. It is built once and shared by every phase, so a
        // Servarr-only run owns the whole bar as a full scan does.
        $progress = $this->scanProgressReporterFactory->create($gates, $this->progressListener);
        // Published for the duration of the scan so {@see stageSnapshot()} answers from the
        // live state. The `finally` below clears it, because a worker runs many scans and a
        // reporter left behind would keep serving the previous run's checklist.
        $this->progress = $progress;

        $owedTitles = ScanOwedTitleTake::none();
        try {
            if ($gates->reconcileFiles) {
                $progress->beginPhase(ScanPhase::reconcile(), 0, 'building file list…');
                [$state, $reconcileCleanupDirs, $reconcileCleanupFiles] = $this->scannedFilePipeline->reconcile(
                    $this->rowUpdatePublisher,
                    $progress,
                    $scope,
                    $gates->reparseAbsoluteNumbers,
                    $start,
                    $scanStartedAt,
                );
                $progress->endPhase();
                if ($gates->recheck) {
                    $state->stats()->recordRecheck();
                }

                // Reconcile is what fills the tables on a first scan, so every later pass plans
                // from the counts it left rather than from a database that was empty.
                $this->scanPlannerStatistics->refreshOutgrown();
                $this->fillTitleKinds([...$reconcileCleanupDirs, ...$reconcileCleanupFiles], $state);
                // A title a relink left with no file, as a new title depth leaves an artist folder's
                // title, hands its matches to the titles the scan that relinked its files made,
                // before the connections read those titles. The relinks are written down, so this
                // also finishes the hand-over a killed scan left. See EmptiedTitleHandover.
                $isLeft = fn(string $titlePath): bool => $this->scannedFilePipeline->leavesToARun($titlePath, $state);
                $this->emptiedTitleHandover?->handOverOwed(DbClock::now(), $isLeft)
                    ->log($this->resultHandler, __METHOD__);
                // A title whose files moved to another title's folder, as a copy then a delete
                // leaves it, merges into that title before the connections read it, and the kept
                // title is read again by this scan. See TitleMerges.
                $merged = $this->titleMerges->settle($state->getMarkedMissingFileIds(), $state->getAwayMatches(), DbClock::now(), $isLeft)
                    ->log($this->resultHandler, __METHOD__);
                foreach ($merged->isSuccess() ? $merged->getValue() : [] as $keptPath) {
                    $state->noteChangedTitlePath($keptPath);
                }
                $owedTitles = $this->takeOwedTitleReads($gates, $scope, $state);

                // A companion file may find the episode or track it names and may never create
                // one, so one indexed before its media joins the title's own item. Reconcile
                // walks a slice's media first, so that takes an earlier scan, such as a
                // subtitle's own watch scan. This asks again over the changed-title ledger and
                // nothing wider. See CompanionItemReclaimer and docs/LIBRARY_SCAN_CONTRACT.md.
                // It is a phase of its own, because on a first scan every title is in the ledger.
                $changedTitlePaths = $state->getChangedTitlePaths();
                $progress->beginPhase(ScanPhase::companions(), 0, 'finding the changed titles');
                $this->companionItemReclaimer->reclaim($changedTitlePaths, $progress)
                    ->log($this->resultHandler, __METHOD__);
                $progress->endPhase(skipped: $changedTitlePaths === []);
                $this->readNfo($progress, $cleanupDirectories, $cleanupFiles, $scope, $state, $gates->recheck);

                // Announce the rows reconcile created before enrichment runs. Reconcile
                // finishes in seconds where enrichment is the long pass, so publishing only
                // after enrichment left an open /media page showing nothing for the whole scan
                // and then everything at once. On a 600-file scan the rows existed in the
                // database at 2.8 s and the browser was not told until 141 s of a 148 s run.
                // The enrichment pass then sends its own `replace` per file, which fills
                // mediainfo into a row already on screen.
                $this->publishRowUpdates($state);
            }

            if ($gates->forceReadNfo) {
                $this->readNfoAgain($progress, $scope, $state);
            }

            // Enrichment, in the order mediainfo, then Servarr, then Plex.
            $this->scanEnrichmentRunner->run(
                $gates,
                $dirs,
                $reconcileCleanupDirs,
                $reconcileCleanupFiles,
                $state,
                $this->rowUpdatePublisher,
                $progress,
                $scope->coversEveryLibrary,
                $scope->givenNoPaths,
                $feedItemIds,
                $start,
            );

            // The final merge writes the titles' ids, the MusicBrainz ones among them, and adds
            // no row. Statistics taken before it describe those indexes as empty, and the next
            // scan's reads would then plan against empty indexes.
            $this->scanPlannerStatistics->refreshOutgrown();

            // Anything enrichment queued on top of reconcile's set, such as a Servarr upsert
            // or a restored row. The drain above already took reconcile's ids, so this never
            // re-announces a row the browser has had since the reconcile phase.
            $this->publishRowUpdates($state);
            $this->owedTitleReads?->settle($owedTitles);
            // A relink that waits on a title that still holds a file is settled once a walk has
            // reached the end of its folder, because that walk relinked every file it would.
            if ($gates->reconcileFiles) {
                $this->emptiedTitleHandover?->forgetWaitingUnder($state->stats()->getFinishedWalkRoots(), fn(string $titlePath): bool => $this->scannedFilePipeline->leavesToARun($titlePath, $state))
                    ->log($this->resultHandler, __METHOD__);
            }
        } catch (\Throwable $throwable) {
            $this->logger->error('Exception during scan: ' . $throwable->getMessage(), LogChannel::LIBRARY_SCAN);
            return Result::runtimeFailure($throwable->getMessage());
        } finally {
            // The batched row-update bucket is drained on every exit path, including the
            // exception above, which skips publishRowUpdates(). flush() is idempotent and does
            // nothing when the bucket is empty.
            $this->rowUpdatePublisher->flush();
            // The scan is over, so it stops answering checklist questions from its reporter.
            // The terminal emit always flushes and has already persisted the final snapshot, so
            // nothing is lost by dropping it here.
            $this->progress = null;
        }

        // This is stamped on whatever state the run ended with rather than on the one created
        // above, because `reconcile()` hands back a ScanState of its own and rebinds $state, so
        // a value recorded before it is discarded on every run that reconciles, which is every
        // ordinary scan. The finding itself comes from the pre-flight, long before this point.
        //
        // It is carried at all because a skipped root leaves its indexed rows untouched, which
        // is the behavior that stops an offline mount emptying a library, so the run finishes
        // with numbers indistinguishable from a healthy scan of a smaller library. Only the
        // closing sentence can say otherwise, because the warning logged above is read only by
        // someone already debugging.
        $state->recordSkippedRoots($scope->unavailableDirectories);
        // The same stamping rule applies for the same reason, and more so here, because the
        // run this describes leaves no other evidence that it happened. A deleted folder walks
        // zero files, so every counter on these stats is zero whether it reconciled six hundred
        // rows or none.
        // A folder a running run moves away is not a deleted one.
        $state->recordVanishedRoots(array_values(array_filter(
            $scope->vanishedDirectories,
            fn(string $folder): bool => !$this->scannedFilePipeline->leavesToARun($folder, $state),
        )));
        // A force-populate run reports titles rather than files, and its closing sentence
        // needs to know the file counters are zero because nothing was walked.
        if (!$gates->reconcileFiles) {
            $state->stats()->recordEnrichmentOnly($this->scanProgressReporterFactory->missingApiKeys($gates));
        }
        // This is the third surface of the same finding and the only one that outlives the
        // run, because the Settings Status page asks whether anything is wrong long after the
        // closing sentence has scrolled off the dashboard. It is written here rather than read
        // at page load because these are library roots, and a status page may not stat a network
        // mount. See {@see \App\Library\Scanner\UnreadableScanPathRepository}.
        //
        // It is gated on the walk having happened, because a force-Servarr or force-Plex run
        // opens no directories, has learned nothing about readability, and must not clear a
        // record it did not re-test.
        if ($gates->reconcileFiles) {
            // These are the roots the walk visited rather than the configured scope. A
            // run-all scan from bin/library-scan.php arrives with an empty scope and expands
            // the libraries inside FileSearch, so reading $scope->directories here recorded that
            // nothing was walked on the runs that walked everything, and the record then neither
            // filled nor cleared on that entry point. See ScanStats::$walkedRoots.
            $this->unreadableScanPaths->recordScanResult(
                $state->stats()->getWalkedRoots(),
                $state->stats()->getUnreadableDirectories(),
            )->log($this->resultHandler, __METHOD__);
            // A path whose walk reached its end has had its first scan. A root lost partway or
            // gone from disk has not, so it keeps warning until a later walk finishes it.
            $this->libraryFirstScans->recordWalked($state->stats()->getFinishedWalkRoots())->log($this->resultHandler, __METHOD__);
            // A scan never probes whether it can write here. A scan only reads, and a test
            // file in a library root is a change every watcher on it sees: this app's own
            // enqueued the next scan, and a Plex autoscan rescanned the section, every few
            // seconds. The write verdict is taken when a library path is saved.
        }
        $this->lastChangedTitlePaths = $state->getChangedTitlePaths();
        $this->lastSidecarOnlyTitlePaths = $state->sidecarOnlyTitlePaths();
        $this->lastMoveDestinations = $state->getMoveDestinations();
        $this->lastHeldMoveDestinations = $this->heldBefore($this->lastMoveDestinations, $state->arrivedFileIds());
        $this->lastGoneFiles = $state->getGoneFiles();

        return Result::successWithObject($state->stats(), 'Scan complete.', LogLevel::Debug)->withCategory(LogChannel::LIBRARY_SCAN);
    }

    /**
     * The title folders files went to that hold a live file whose row did not arrive in this scan.
     *
     * @param array<string, list<string>> $destinations
     * @param array<int, true> $arrived
     * @return list<string>
     */
    private function heldBefore(array $destinations, array $arrived): array
    {
        if ($this->mediaFiles === null || $destinations === []) {
            return [];
        }
        $held = [];
        foreach (array_unique(array_merge(...array_values($destinations))) as $folder) {
            if ($this->mediaFiles->holdsLiveFileOtherThan($folder, $arrived)) {
                $held[] = $folder;
            }
        }

        return $held;
    }

    /**
     * Reads the NFO files the walk found new or changed, once every title of the walk has its row.
     * A plan with no phase for them has no library path that reads them.
     *
     * @param array<array-key, string> $directories
     * @param array<array-key, string> $files
     */
    /**
     * Gives each title without a kind under the scanned folders the kind of its Movie or Series
     * path, as a path first scanned as Other and set to Movie or Series leaves them, and enters
     * those titles in the changed-title ledger, so every source and the matching with TMDB and
     * TheTVDB read them in this scan. See {@see TitleKindFill}.
     *
     * @param list<string> $folders
     */
    private function fillTitleKinds(array $folders, ScanState $state): void
    {
        if ($this->titleKindFill === null || $folders === []) {
            return;
        }
        $filled = $this->titleKindFill->fill($folders, DbClock::now(), fn(string $titlePath): bool => $this->scannedFilePipeline->leavesToARun($titlePath, $state))->log($this->resultHandler, __METHOD__);
        if ($filled->isFailure()) {
            return;
        }
        foreach ($filled->getValue() as $titlePath) {
            $state->noteChangedTitlePath($titlePath);
        }
    }

    /**
     * Enters in the changed-title ledger the titles Read Missing MediaInfo changed after the scan
     * that found them, inside this scan's folders, so the media managers and the media servers
     * read them in this scan, as they read a title whose file this scan's MediaInfo step read. A
     * scan that reads neither takes none, so a later one reads them. See {@see ScanOwedTitleReads}.
     */
    private function takeOwedTitleReads(ScanGates $gates, ScanScope $scope, ScanState $state): ScanOwedTitleTake
    {
        if ($this->owedTitleReads === null || (!$gates->populateServarr && !$gates->forcePopulateServarr && !$gates->populatePlex)) {
            return ScanOwedTitleTake::none();
        }

        return $this->owedTitleReads->takeInto($state, $scope);
    }

    /**
     * Reads the NFO files of the folders and the files the scan reconciled.
     *
     * @param array<string> $directories
     * @param array<string> $files
     */
    private function readNfo(ScanProgressReporter $progress, array $directories, array $files, ScanScope $scope, ScanState $state, bool $recheck = false): void
    {
        if ($this->nfoReadPass === null || !$progress->plan()->includes(ScanPhase::nfo())) {
            return;
        }
        $progress->beginPhase(ScanPhase::nfo(), 0, 'finding the NFO files to read');
        $unread = self::unreadStorage($scope, $state);
        $read = $this->nfoReadPass->run($directories, $files, $state->getChangedTitlePaths(), $unread, $progress)
            ->log($this->resultHandler, __METHOD__);
        $count = $read->isFailure() ? 0 : $read->getValue();
        $state->stats()->recordNfoRead($count);
        // Deep Scan & Update also reads every file the walk had no reason to read, and writes
        // again only one whose content changed while its size and modification time did not.
        $checked = 0;
        if ($recheck) {
            $progress->writeNextLine();
            $progress->note('rechecking every NFO file');
            $rechecked = $this->nfoReadPass->recheck($directories, $files, $unread, $progress)->log($this->resultHandler, __METHOD__);
            $counts = $rechecked->isFailure() ? ['checked' => 0, 'corrected' => 0] : $rechecked->getValue();
            $checked = $counts['checked'];
            $state->stats()->addEnrichmentOutcome(new EnrichmentOutcome(ScanPhase::nfo(), $counts['checked'], 0, $counts['corrected']));
            $progress->recordCorrected(ScanPhase::nfo(), $counts['corrected'], $counts['checked']);
        }
        $progress->endPhase(skipped: $count === 0 && $checked === 0);
    }

    /**
     * What the scan could not read: the shares and folders that do not answer, the folders it could
     * not open, and the library paths it lost.
     *
     * @return list<string>
     */
    private static function unreadStorage(ScanScope $scope, ScanState $state): array
    {
        return array_values([
            ...$scope->unopenedFolders(),
            ...array_map(static fn(UnreachableDirectory $directory): string => $directory->path, $scope->unavailableDirectories),
            ...$state->stats()->getUnreadableDirectories(),
            ...$state->stats()->getRootsLostDuringScan(),
        ]);
    }

    /** Reads every NFO file of the scope again, for Get Latest from NFO Files. */
    private function readNfoAgain(ScanProgressReporter $progress, ScanScope $scope, ScanState $state): void
    {
        if ($this->nfoForcedRead === null || !$progress->plan()->includes(ScanPhase::nfo())) {
            $state->stats()->recordNfoRead(0);

            return;
        }
        $progress->beginPhase(ScanPhase::nfo(), 0, 'finding the NFO files');
        $read = $this->nfoForcedRead->run($scope, self::unreadStorage($scope, $state), $progress)->log($this->resultHandler, __METHOD__);
        $state->stats()->recordNfoRead($read->isFailure() ? 0 : $read->getValue());
        $progress->endPhase();
    }

    private function publishRowUpdates(ScanState $state): void
    {
        // Handed over together, so a first scan's files leave in batches from the first one.
        $added = $state->drainNewRowIds();
        if ($added !== []) {
            $this->rowUpdatePublisher->publishFilesInserted($added);
        }

        // The batched status bucket is drained once in scan()'s finally block, which also
        // covers the exception path, so nothing is flushed here.
    }
}
