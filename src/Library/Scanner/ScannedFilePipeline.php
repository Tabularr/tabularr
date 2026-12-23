<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Config\LibraryPathMatcher;
use App\Config\Model\LibraryPath;
use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Core\Files\ConfiguredMounts;
use App\Core\Files\DiskOps;
use App\Core\Files\FileExtension;
use App\Core\Files\FilesystemLink;
use App\Core\Files\FileTypeService;
use App\Core\Files\FolderListing;
use App\Core\Files\OrphanedOutputTempSweeper;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\PathReachability;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Cleanup\BulkDeletionAssessment;
use App\Library\Cleanup\MissingFilesConfirmation;
use App\Library\Cleanup\MissingFilesGuard;
use App\Library\Cleanup\MissingFilesMarkedInTurns;
use App\Library\Cleanup\RegenerableFileDataCleaner;
use App\Library\Exclusions\ScanExclusionPolicy;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Files\DeleteReason;
use App\Library\Files\LiveFileSnapshotRepository;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRemovalRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaWriteTransaction;
use App\Library\FileUse\FileStillWritten;
use App\Library\Identity\LeftTitleRepository;
use App\Library\Identity\MediaIdentityPurgeRepository;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\MediaItemIdentityResolver;
use App\Library\Identity\MovedTitleClaims;
use App\Library\Identity\OwedHandoverRepository;
use App\Library\Identity\PathsGoneFromTheDisk;
use App\Library\Identity\ReturnedTitle;
use App\Library\Identity\TitleMakingFileRule;
use App\Library\Identity\UntitledFileAdopter;
use App\Library\Libraries\LibraryFirstScans;
use App\Library\Libraries\TitleFolderEvidenceRepository;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Release\MediaFileReleaseRepository;
use App\Library\Rename\UnfinishedTradeFiles;
use App\Library\Scanner\Progress\WalkStep;
use App\Library\Services\LiveFileRegistrar;
use App\Library\ValueObjects\LostRootReason;
use App\Library\ValueObjects\RegisteredFileRow;
use App\Library\ValueObjects\ScanPhase;
use App\Library\ValueObjects\ScanScope;
use App\Library\ValueObjects\ScanStart;
use App\Library\ValueObjects\TitleMetadata;
use App\Library\ValueObjects\TitleResolution;
use App\Library\ValueObjects\UnreachableDirectory;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\History\MediaInfoHistory;
use App\MediaManager\MediaManagerOwedReads;
use App\MediaProcessing\Subtitles\Checks\EmbeddedTrackChecks;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSource;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use App\MediaServer\Sync\MediaServerLibraryFills;
use App\MetadataProvider\EpisodeMap\RenumberedFileAnswers;
use App\Nfo\Scan\NfoWalkFactory;

/**
 * The reconcile engine between disk and database. It walks the configured scope, diffs each
 * scanned file against the live snapshot, applies the resulting mutation, which is a fast-path
 * skip, a restore, a rename or move, a relink or a new insert, and ends the phase by
 * soft-deleting the files that vanished from disk.
 *
 * It owns the per-file decision tree, where {@see LibraryScanner} is left with phase
 * orchestration.
 *
 * The {@see RowUpdatePublisher} and {@see ScanProgressReporter} are per-scan runtime state, and
 * the scanner sets the publisher at request time. {@see reconcile()} receives them and stores
 * them for the duration of the pass.
 */
class ScannedFilePipeline
{
    /**
     * Report reconcile progress every N files. The downstream task reporter coalesces writes
     * on a time cadence, so this only caps the cost of formatting a message during a walk of
     * several hundred thousand files.
     */
    private const int PROGRESS_EVERY_FILES = 50;

    /**
     * Report missing-path confirmation every N paths. It is coarser than the walk above
     * because each unit here is a `file_exists()`, which is a round trip on a network mount
     * rather than a string compare, so the interval buys proportionally more per tick.
     */
    private const int MISSING_PROGRESS_EVERY = 200;

    private RowUpdatePublisher $rowUpdatePublisher;

    private ScanProgressReporter $progress;

    /**
     * Per-pass runtime state, as the two above are. It is resolved once in {@see reconcile()}
     * so a compiled policy is not rebuilt per file, and it is never read outside a pass. The
     * walk applies Tier A before anything reaches this class, so the pipeline is left with the
     * two things the walk cannot do: retiring rows a Tier-A rule now covers, and keeping Tier-B
     * files out of the mediainfo queue.
     */
    private ScanExclusionPolicy $exclusions;

    /** @var array<string, true> The files of this pass a watcher's events named, by stored path. */
    private array $watchedFiles = [];

    /**
     * The library paths on which no library scan has recorded the start of a first scan, read
     * when this pass begins. Each is recorded and dropped once the pass indexes a file there.
     *
     * @var array<int, array{id: int, path: string}>
     */
    private array $unstartedPaths = [];

    /**
     * The library paths whose first scan has not finished, read when this pass begins. A
     * file found there is no new subtitle, because an existing library starts the New
     * Subtitles page with the subtitles that arrive after its first scan.
     *
     * @var list<string>
     */
    private array $unstampedPaths = [];

    /**
     * Whom the New Subtitles page says a subtitle this pass finds came from. It is a scan's
     * unless the run that started the pass says otherwise through {@see listNewSubtitlesAs()}.
     */
    private NewSubtitleSource $newSubtitleSource = NewSubtitleSource::Scan;

    /**
     * The New Subtitles rows of the subtitles a scan listed as Bazarr's downloads whose arrival
     * raises the toast, which the run that started the scan takes through
     * {@see takeBazarrArrivals()} and raises once the scan ends.
     *
     * @var list<int>
     */
    private array $bazarrArrivals = [];

    /**
     * The new files this pass found and has not written yet, which {@see writeNewFiles()} writes
     * together in one transaction.
     *
     * @var list<ScannedFile>
     */
    private array $pendingNewFiles = [];

    /**
     * The new files of titles whose folder the walk had not read whole when it met them, in the
     * order it met them, which {@see writeHeldNewFiles()} writes after the walk's last piece, see
     * {@see PathsGoneFromTheDisk}.
     *
     * @var list<ScannedFile>
     */
    private array $heldNewFiles = [];

    private readonly VolumeSettleWait $volumeSettleWait;

    public function __construct(
        private readonly LoggerInterface            $logger,
        private readonly FileSearch                 $fileSearch,
        private readonly MediaTypeClassifier        $mediaTypeClassifier,
        private readonly MediaFileRepository        $mediaFileRepository,
        private readonly MediaFileLifecycleRepository $mediaFileLifecycleRepository,
        private readonly MediaFileRemovalRepository $mediaFileRemovalRepository,
        private readonly MediaItemIdentityResolver  $mediaItemIdentityResolver,
        private readonly LiveFileSnapshotRepository  $liveFileSnapshotRepository,
        private readonly MediaWriteTransaction      $mediaWriteTransaction,
        private readonly ScanTitlePathCache         $scanTitlePathCache,
        private readonly TitleMetadataParser        $titleMetadataParser,
        private readonly MediaInfoRepository        $mediainfoRepository,
        private readonly RegenerableFileDataCleaner $regenerableCleaner,
        private readonly LiveFileRegistrar          $liveFileRegistrar,
        private readonly FileChangeClassifier       $classifier,
        private readonly UnreadableFileRecord       $unreadableFiles,
        private readonly FollowedLinkRecord         $followedLinkRecord,
        private readonly LibraryRegistry            $libraryRegistry,
        private readonly MediaKindEntryParsers      $mediaKindEntryParsers,
        private readonly ScanSlicePlanner           $scanSlicePlanner,
        ScanProgressReporterFactory                 $scanProgressReporterFactory,
        private readonly ScanExclusionPolicyFactory $exclusionPolicyFactory,
        private readonly OrphanedOutputTempSweeper  $orphanedOutputTempSweeper,
        private readonly MissingFilesGuard          $missingFilesGuard,
        private readonly DirectoryNameIndex         $directoryNames,
        private readonly MediaIdentityRepository    $mediaIdentityRepository,
        private readonly MediaIdentityPurgeRepository $mediaIdentityPurgeRepository,
        private readonly TitleFolderEvidenceRepository $titleFolderEvidence,
        private readonly ResultHandler              $resultHandler,
        private readonly MediaInfoHistory           $mediaInfoHistory,
        private readonly ShareMountPoints           $shareMounts,
        private readonly MediaManagerOwedReads      $owedReads,
        private readonly MediaServerLibraryFills    $mediaServerLibraryFills,
        private readonly MovedTitleClaims           $movedTitleClaims,
        private readonly EdgeHashFillPassFactory    $edgeHashFillPassFactory,
        private readonly TitleMakingFileRule        $titleMakingFileRule,
        private readonly UntitledFileAdopter        $untitledFileAdopter,
        private readonly MissingFilesMarkedInTurns  $markedInTurns,
        private readonly ?MediaFileReleaseRepository $mediaFileReleaseRepository = null,
        ?VolumeSettleWait $volumeSettleWait = null,
        private readonly ?NfoWalkFactory $nfoWalkFactory = null,
        private readonly ?LibraryFirstScans $firstScans = null,
        private readonly ?SubtitleChecks $subtitleChecks = null,
        private readonly ?EmbeddedTrackChecks $embeddedTrackChecks = null,
        private readonly ?OwedHandoverRepository $owedHandovers = null,
        private readonly ?LeftTitleRepository $leftTitles = null,
        private readonly ?FileNameIndexPause $fileNameIndexPause = null,
        private readonly ?RenumberedFileAnswers $renumberedAnswers = null,
        private readonly ?FileStillWritten $stillWritten = null,
        private readonly ?ReturnedTitle $returnedTitle = null,
        private readonly ?UnfinishedTradeFiles $unfinishedTrades = null,
        private readonly ?RunHeldFolders $runHeldFolders = null,
        private readonly ?PathsGoneFromTheDisk $goneFromTheDisk = null,
        /** Asks the disk whether a held file is still there, see {@see writeHeldNewFiles()}. Optional for the tests that build the pipeline without it, and the container names it. */
        private readonly ?UnreachableRootGuard $rootGuard = null,
    ) {
        $this->volumeSettleWait = $volumeSettleWait ?? VolumeSettleWait::system();
        $this->rowUpdatePublisher = new NullRowUpdatePublisher();
        $this->progress = $scanProgressReporterFactory->inert();
        $this->exclusions = ScanExclusionPolicy::none();
    }

    /**
     * Sets whom the New Subtitles page says the subtitles the following passes find came from.
     * A Library Scan that a Bazarr trigger started finds the subtitle Bazarr just downloaded,
     * because Bazarr 1.5 names only the video's folder when it calls, so that run lists what it
     * finds as Bazarr's and sets the scan's own source back when it ends.
     */
    public function listNewSubtitlesAs(NewSubtitleSource $source): void
    {
        $this->newSubtitleSource = $source;
    }

    /**
     * The New Subtitles rows of the Bazarr downloads the scans listed since the last call, whose
     * toast the run raises, and forgets them.
     *
     * @return list<int>
     */
    public function takeBazarrArrivals(): array
    {
        $rows = $this->bazarrArrivals;
        $this->bazarrArrivals = [];

        return $rows;
    }

    /**
     * Runs the reconcile phase. It walks the given scope, processes every scanned file against
     * the live snapshot, and soft-deletes the ones that vanished.
     *
     * The scope arrives as a {@see ScanScope} rather than being read back off Config, because
     * {@see LibraryScanner} may have dropped a configured directory that is not on disk. Reading
     * Config here would put that directory back into the live snapshot, and therefore into the
     * missing-path index, which is the row set that gets soft-deleted.
     *
     * @param ScanStart $start Who started the walk, which decides what its missing files are
     *        judged with. See {@see MissingFilesGuard}.
     * @param ?string $scanStartedAt When the scan this walk belongs to started, which its relinks
     *        write down for the hand-over of an emptied title's matches, or the walk's own start.
     * @return array{ScanState, array<int, string>, array<int, string>} [state, cleanupDirs, cleanupFiles]
     */
    public function reconcile(
        RowUpdatePublisher   $rowUpdatePublisher,
        ScanProgressReporter $progress,
        ScanScope            $scope,
        bool                 $reparseAbsoluteNumbers = false,
        ScanStart            $start = ScanStart::Automatic,
        ?string              $scanStartedAt = null,
    ): array {
        // A walk that adds many files sets the index of the file names aside and builds it once
        // when it ends, here, however it ends. One that died left it set aside, and this one
        // builds it first. See FileNameIndexPause.
        $this->fileNameIndexPause?->beginWalk()->log($this->resultHandler, __METHOD__);
        // The paths of the live files the walk does not find, which give a new file the line of a
        // file that is gone, are kept while the walk runs and forgotten however it ends.
        $this->goneFromTheDisk?->begin();
        try {
            return $this->walkAndReconcile($rowUpdatePublisher, $progress, $scope, $reparseAbsoluteNumbers, $start, $scanStartedAt);
        } finally {
            $this->goneFromTheDisk?->end();
            $this->heldNewFiles = [];
            if ($this->fileNameIndexPause?->isSetAside() === true) {
                $progress->writeNextLine();
                $progress->note('building the index of the file names');
            }
            $this->fileNameIndexPause?->endWalk()->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * The walk and comparison of {@see reconcile()}.
     *
     * @return array{ScanState, array<int, string>, array<int, string>} [state, cleanupDirs, cleanupFiles]
     */
    private function walkAndReconcile(
        RowUpdatePublisher   $rowUpdatePublisher,
        ScanProgressReporter $progress,
        ScanScope            $scope,
        bool                 $reparseAbsoluteNumbers,
        ScanStart            $start,
        ?string              $scanStartedAt,
    ): array {
        $walkBegan = DbClock::now();
        $this->rowUpdatePublisher = $rowUpdatePublisher;
        $this->progress = $progress;
        $this->exclusions = $this->exclusionPolicyFactory->current();

        // The directory listings are read once each and answer the classifier during the walk
        // and the missing filter after it. They are per-pass, so a second scan in the same
        // worker reads them again rather than trusting what the first one saw.
        $this->directoryNames->forgetAll();

        $dirs = $scope->directories;
        $files = $scope->files;
        $this->watchedFiles = [];
        $this->unstartedPaths = $this->readUnstartedPaths();
        $this->unstampedPaths = $this->readUnstampedPaths();
        foreach ($scope->watchedFiles as $watched) {
            $this->watchedFiles[PathNormalizer::normalize($watched)] = true;
        }

        // A share mounted inside a library by hand or by a systemd unit is in the mount table
        // only while it is mounted, so the mounts the walk is about to reach are recorded now.
        // An empty folder there later reads as a share that is away. See ShareMountPoints.
        $mountLibraries = $this->libraryRegistry->getLibrariesAndWorkFolders();
        $this->shareMounts->recordSeen(
            $dirs === [] && $files === [] ? self::libraryPathsOf($mountLibraries) : [...$dirs, ...array_map(dirname(...), $files)],
            $mountLibraries,
        )->log($this->resultHandler, __METHOD__);

        // Deduplicate first, and once for the whole scope. It runs in SQL and costs little
        // memory, and running it before any snapshot is materialized is the ordering that stops
        // two library-sized snapshots being alive together when duplicates exist.
        $dedupeResult = $this->mediaFileRemovalRepository->dedupeDuplicateLivePathsInScope(
            $dirs,
            $files,
            DbClock::now(),
        );
        $this->resultHandler->log($dedupeResult, __METHOD__);
        $dedupedAtStart = $dedupeResult->isFailure() ? ['count' => 0, 'purged_ids' => []] : $dedupeResult->getValue();
        if ($dedupedAtStart['count'] > 0) {
            $this->logger->warning(sprintf(
                'Removed %s at scan start, file %s %s. The line before names its path and the file that stays.',
                CountFormatter::withNoun($dedupedAtStart['count'], 'duplicate live row', 'duplicate live rows'),
                CountFormatter::noun(count($dedupedAtStart['purged_ids']), 'id', 'ids'),
                ListWords::firstAndMore(array_map(strval(...), $dedupedAtStart['purged_ids'])),
            ), LogChannel::LIBRARY_SCAN);
            if ($dedupedAtStart['purged_ids'] !== []) {
                $purgeResult = $this->regenerableCleaner->purgeByMediaFileIds($dedupedAtStart['purged_ids']);
                if ($purgeResult->isFailure()) {
                    $this->logger->warning('Dedupe purge failed: ' . $purgeResult->getMessage(), LogChannel::LIBRARY_SCAN);
                }
            }
        }

        // The scope is walked in bounded batches, so the walk list, the live snapshot and the
        // missing-path index are proportional to a slice rather than to the library. A single
        // slice is the unsliced scan, and the planner returns one whenever the scope is small,
        // unsplittable or not yet in the database.
        $slices = $this->scanSlicePlanner->plan($dirs, $files);
        $sliceCount = count($slices);
        $estimatedTotal = 0;
        foreach ($slices as $slice) {
            $estimatedTotal += $slice->estimatedFiles;
        }

        $libraries = $this->libraryRegistry->getLibrariesAndWorkFolders();
        $normalizedDirectories = ScanScopeNormalizer::normalizeDirectories($libraries, $dirs);
        // A sliced walk meets its later slices' files only as it reaches them, and the planner
        // counts only the files the database holds. The media servers' count of the scope's
        // unscanned folders sizes the rest before the first slice is walked.
        $expectedNewFiles = $sliceCount > 1 ? $this->progress->expectWalkIn($normalizedDirectories) : 0;
        // A forced pass reads every title in scope, so Scan & Update's bar counts them first.
        $this->progress->countTitlesIn($normalizedDirectories);
        // A root the scan cannot open, or that is gone, holds no library's first fill back, as
        // ScanStats::getRootsThatReleaseTheFill() says, so the price counts its library's reads.
        $this->progress->walksIn($normalizedDirectories === [] ? [] : array_values(array_unique([
            ...$normalizedDirectories,
            ...array_map(static fn(UnreachableDirectory $root): string => $root->path, $scope->unavailableDirectories),
            ...$scope->vanishedDirectories,
        ])), $scope->givenNoPaths);
        $normalizedFiles = ScanScopeNormalizer::normalizeFiles($libraries, $files);
        // What the scan covers and the pieces it reads, so a new file of a title whose folder the walk
        // has not read whole waits for the last piece, see insertNewFile().
        $this->heldNewFiles = [];
        $this->goneFromTheDisk?->cover($normalizedDirectories, $normalizedFiles);
        foreach ($slices as $slice) {
            $this->goneFromTheDisk?->willWalk([...$slice->directories, ...$slice->files]);
        }
        // With no configured scope the cleanup scope is derived from what the walk found, so it
        // is accumulated across slices rather than read off one file list.
        $deriveCleanupFromWalk = $normalizedDirectories === [] && $normalizedFiles === [];
        /** @var array<string, true> $derivedCleanupDirectories */
        $derivedCleanupDirectories = [];

        $state = new ScanState([], $scanStartedAt ?? $walkBegan);
        $edgeHashFills = $this->edgeHashFillPassFactory->create();
        // Null while no library path reads its NFO files, and then the walk notes none.
        $nfoWalk = $this->nfoWalkFactory?->create();
        // Files the walk has produced so far. See progressTotal() for why the planner's
        // estimate alone is not a denominator anyone can read.
        $walkedTotal = 0;
        // Directories the walk could not open, accumulated across slices. A scan that stepped
        // over one of these saw less than its configured scope, and says so rather than
        // reporting a clean count.
        /** @var array<string, true> $unreadableDirectories */
        $unreadableDirectories = [];
        // The subset of those whose reason is that the filesystem showed one directory under
        // two spellings, mapped to the spelling that was indexed.
        /** @var array<string, string> $collidedDirectories */
        $collidedDirectories = [];
        // The linked folders the walk entered, and the symbolic links whose target is gone,
        // accumulated across slices. See docs/LIBRARY_SCAN_CONTRACT.md "A linked folder is
        // walked under one path".
        /** @var array<string, string> $followedLinks */
        $followedLinks = [];
        /** @var array<string, true> $danglingLinks */
        $danglingLinks = [];

        // A walk of an earlier scan in this process that ended early leaves its waits, which
        // are not this scan's.
        $this->fileSearch->takeWaits();
        $this->fileSearch->takeGivenUpRoots();
        foreach ($slices as $sliceIndex => $slice) {
            // The directory walk is uncounted work that can run for minutes on a large
            // library, so the line says so rather than sitting on whatever the previous step
            // wrote.
            $this->progress->note($this->buildingFileListNote($sliceIndex, $sliceCount));
            // The note above is set once, and the walk beneath it is one uninterrupted call
            // that takes minutes on a large library at the start of the scan. Without this tick
            // it is the longest stretch a healthy scan spends emitting nothing, and the
            // reporter's liveness suffix cannot cover it, because that suffix re-renders only
            // when something publishes.
            $onWalkProgress = function (int $seen) use ($sliceIndex, $sliceCount): void {
                $this->progress->note($this->buildingFileListNote($sliceIndex, $sliceCount, $seen));
            };
            // Set per slice, because clear() below drops it with the rest of the walk's state.
            // A share that is away is left unopened too, so nothing written into its bare
            // mount point is indexed.
            $this->fileSearch->skipSilentFolders($scope->unopenedFolders());
            $this->fileSearch->noteNfoFiles($nfoWalk?->paths());
            // While the walk asks whether a silent library path answers, the line says so.
            $this->fileSearch->onWaitMessage(function (string $message): void {
                $this->progress->note($message);
            });
            // A one-slice plan is the unsliced scan, so it walks through the same entry point.
            // search() resolves the configured scope itself, including the run-all library
            // expansion, and routing it through searchScope() would swap that resolution for the
            // planner's normalized copy.
            //
            // A narrowed scope is the one case that cannot go through search(), because it would
            // re-resolve the configured scope and walk back into the directory LibraryScanner
            // dropped. Walking the narrowed roots explicitly yields the same files, because a
            // missing directory contributes none.
            //
            // The walk leaves its unreadable folders to this pipeline, which reports them once it
            // knows which lie on a share that stopped answering.
            if ($sliceCount === 1 && !$scope->isNarrowed()) {
                $this->fileSearch->search($onWalkProgress, callerReportsUnreadable: true, holdsIndexedFiles: $this->mediaFileRepository->holdsLiveFileUnder(...));
            } else {
                $this->fileSearch->searchScope($slice->directories, $slice->files, $onWalkProgress, callerReportsUnreadable: true, holdsIndexedFiles: $this->mediaFileRepository->holdsLiveFileUnder(...));
            }
            $scannedFiles = $this->fileSearch->getFiles();
            $nfoFiles = $this->fileSearch->getNfoFiles();
            $walkedTotal += count($scannedFiles);
            // Read before clear() below, which empties these along with the file list.
            foreach ($this->fileSearch->getUnreadableDirectories() as $unreadable) {
                $unreadableDirectories[$unreadable] = true;
            }
            foreach ($this->fileSearch->getCollidedDirectories() as $skipped => $indexed) {
                $collidedDirectories[$skipped] = $indexed;
            }
            foreach ($this->fileSearch->getFollowedLinks() as $link => $target) {
                $followedLinks[$link] = $target;
            }
            foreach ($this->fileSearch->getDanglingLinks() as $dangling) {
                $danglingLinks[$dangling] = true;
            }
            // The backstop for an output temp whose ledger row was never written. It is bounded
            // by the number of `.tmp/` directories the walk met, which is zero on a healthy
            // install, so it cannot turn a one-minute scan into a fifty-minute one. It belongs
            // to the walk phase rather than to an enrichment phase.
            $this->orphanedOutputTempSweeper->sweep($this->fileSearch->getOutputTempDirectories());
            // The local list is kept for this pass and is not also retained in the long-lived
            // search service while the snapshot and later phases run.
            $this->fileSearch->clear();
            $this->logger->verbose(sprintf(
                'Files to scan (batch %d/%s): %s',
                $sliceIndex + 1,
                CountFormatter::format($sliceCount),
                CountFormatter::format(count($scannedFiles)),
            ), LogChannel::LIBRARY_SCAN);

            $snapshot = $this->liveFileSnapshotRepository->getLiveFileSnapshotForScope(
                $slice->directories,
                $slice->files,
            );
            $this->logger->verbose('Live database paths in batch scope: ' . $snapshot->count(), LogChannel::LIBRARY_SCAN);
            // The walk's new files and titles size a plain scan's bar in time.
            $laterSlices = array_slice($slices, $sliceIndex + 1);
            $laterSliceFiles = 0;
            $emptyLaterSlices = 0;
            foreach ($laterSlices as $laterSlice) {
                $laterSliceFiles += $laterSlice->estimatedFiles;
                $emptyLaterSlices += $laterSlice->estimatedFiles === 0 ? 1 : 0;
            }
            $this->progress->sizeWalk($scannedFiles, $snapshot, $laterSliceFiles, count($laterSlices), $emptyLaterSlices);
            $state->beginSlice($snapshot->pathToIdMap());
            // The slice's live rows the walk did not find are recorded before any new file of the
            // slice is written, so a new version continues the line of the file it replaced, but for
            // the rows finalizeMissingFiles() keeps without asking the disk, which stay live.
            $this->goneFromTheDisk?->add(array_keys(array_diff_key($snapshot->pathToIdMap(), array_flip($scannedFiles))), [
                ...array_keys($unreadableDirectories),
                ...array_keys($danglingLinks),
                ...$scope->unopenedFolders(),
                ...$this->fileSearch->givenUpRoots(),
            ]);
            $this->goneFromTheDisk?->walked([...$slice->directories, ...$slice->files]);
            $this->claimMovedTitles($scannedFiles, $snapshot, $state);

            $progressTotal = $this->progressTotal($estimatedTotal + ($laterSlices === [] ? 0 : $expectedNewFiles), $walkedTotal, $state);
            $this->progress->advance(
                $state->getTotalScanned(),
                $progressTotal,
                'comparing against the database',
            );

            // A slice's media is processed before its companions, each in the walk's order. A
            // companion finds its episode and never creates one, and the walk sorts
            // `Show - S01E01.en.srt` before `Show - S01E01.mkv`. In that order the subtitle
            // created the title's item and the companion pass emptied it, 58 times on
            // a large library's first scan. A slice never splits a folder's own files, so a first
            // scan places every companion at its first resolve.
            foreach ([true, false] as $mediaPass) {
                foreach ($scannedFiles as $filePath) {
                    if (self::carriesMedia($filePath) !== $mediaPass) {
                        continue;
                    }
                    if ($deriveCleanupFromWalk) {
                        $derivedCleanupDirectories[dirname($filePath)] = true;
                    }
                    $this->processFile(
                        $filePath,
                        $progressTotal,
                        $state,
                        $snapshot,
                        $edgeHashFills,
                        $reparseAbsoluteNumbers,
                    );
                    $this->recordFirstScanStart($filePath);
                }
                // The slice's companions find their episode among its media, and the next slice
                // starts from what this one wrote.
                $this->writeNewFiles($state);
            }

            // Hand the slice's unseen paths to the cross-slice ledger and drop everything else
            // it built. Only the paths that vanished survive, which is near zero on a healthy
            // scan, so the snapshot's strings die with the slice rather than accumulating into a
            // library-sized index.
            $state->deferOutstandingMissingPaths();
            $nfoWalk?->noteSlice($slice->directories, $slice->files, $nfoFiles, $scannedFiles, $files);
            unset($scannedFiles, $snapshot, $nfoFiles);
        }
        $this->writeHeldNewFiles($state);
        $edgeHashFills->finish($this->logger);
        $this->carryRenumberedAnswers($state);

        // The walk steps over an unreadable directory rather than throwing on the first one
        // and taking the whole scan with it. A scan that stepped over a share and still printed
        // a tidy count would be the worse of the two failures. Mixed ownership is the normal
        // state of a NAS, so this is a warning about scope rather than a failure.
        //
        // It is recorded unconditionally and before the branch below, because a run that found
        // nothing unreadable has to say so too, or the record in
        // {@see \App\Library\Scanner\UnreadableScanPathRepository} can fill and never
        // empty. What is recorded is what the walk visited, which is not the configured scope.
        // See ScanStats::$walkedRoots.
        $state->recordWalkedRoots($this->walkedRoots($normalizedDirectories, $normalizedFiles));
        $state->recordWalkWaits(self::addedWaits($scope->openWaits, $this->fileSearch->takeWaits()));
        $state->recordStartWaits($scope->startWaits);
        // A linked folder the walk could not open is remembered with the files it could not
        // stat, so it warns once per state of the link rather than on every scan.
        $unopenedLinks = self::unopenedLinks(array_keys($unreadableDirectories), array_keys($danglingLinks));
        $reportedLinks = $this->reportUnopenedLinks($unopenedLinks);
        $this->warnAboutLinksToOneFolder($followedLinks);
        // A share that unmounts during the walk leaves folders the walk listed and could not
        // open. Their storage went, so they are reported with the lost paths rather than as a
        // permissions fault. Measured on Debian 13 on 2026-11-11: a CIFS share unmounted 60 ms
        // into a walk named 51 of its folders under "Check ownership and permissions".
        $storageGone = array_merge(
            $scope->awayShares,
            array_fill_keys($scope->silentShares, LostRootReason::SilentShare),
            // A library path the walk gave up on, because its server stayed silent after the walk
            // waited long in it, keeps its rows as a share found silent before the walk does.
            array_fill_keys($this->fileSearch->takeGivenUpRoots(), LostRootReason::SilentShare),
            $this->storageGoneUnderUnreadable(array_keys($unreadableDirectories)),
        );
        // A link the walk could not open keeps its row, so the watcher adds it back when its
        // target returns.
        $this->followedLinkRecord->replaceUnder(
            $state->stats()->getWalkedRoots(),
            $followedLinks,
            array_merge(array_keys($unreadableDirectories), array_keys($danglingLinks)),
        )->log($this->resultHandler, __METHOD__);

        $reportedUnreadable = array_values(array_filter(
            array_keys($unreadableDirectories),
            static fn(string $path): bool => !self::isBeneathAny($path, array_keys($storageGone)),
        ));
        if ($reportedUnreadable !== []) {
            $paths = $reportedUnreadable;
            // This says it where a user is looking rather than only in the log, which is read
            // by nobody who is not already debugging. On the TrueNAS install that found this,
            // the scan stepped over the one library root it could not open and closed saying no
            // files were found in the selected location, with Status reporting no problems.
            // Handing the paths to the run's stats is what lets the closing sentence in
            // {@see ScanOutcomeSentence} and the Status row in
            // {@see \App\Library\Scanner\UnreadableLibraryPathHealthCheck} say
            // otherwise. This is the state reconcile() returns, so the record survives the
            // rebinding in LibraryScanner::scan().
            $state->recordUnreadableDirectories($paths);
            // The subset whose reason is a name rather than a permission, so the closing
            // sentence does not send someone to check the mode bits of a folder that is
            // perfectly readable and merely spelled twice.
            $state->recordCollidedDirectories($collidedDirectories);
            // The subset macOS refused under its privacy controls, whose fix is a switch in
            // System Settings rather than the mode bits. It is empty on every other platform.
            $privacyRefused = array_values(array_filter(
                $paths,
                static fn(string $path): bool => PathReachability::isPrivacyRefusal($path),
            ));
            $state->recordPrivacyRefusedDirectories($privacyRefused);
            // The subset whose path is longer than Linux opens, whose fix is a shorter name.
            $tooLong = array_values(array_filter($paths, FileChangeClassifier::isLinuxPathTooLong(...)));
            $state->recordPathTooLongDirectories($tooLong);
            // The closing sentence and the warning name three of each list, so the log names
            // every one at notice, which stays off the Events page.
            $this->logger->notice(sprintf(
                '%s could not be read: %s',
                CountFormatter::withNoun(count($paths), 'folder', 'folders'),
                implode(', ', array_map(LogText::path(...), $paths)),
            ), LogChannel::LIBRARY_SCAN);
            if ($collidedDirectories !== []) {
                $pairs = [];
                foreach ($collidedDirectories as $skipped => $indexed) {
                    $pairs[] = '"' . $indexed . '" and "' . $skipped . '"';
                }
                $this->logger->notice(sprintf(
                    '%s listed under two spellings, each indexed under the first: %s',
                    CountFormatter::withNoun(count($collidedDirectories), 'folder', 'folders'),
                    implode(', ', $pairs),
                ), LogChannel::LIBRARY_SCAN);
            }
            if ($privacyRefused !== []) {
                $this->logger->warning(sprintf(
                    'Scanned less than the configured scope: %s could not be read and %s '
                    . 'contents were skipped: %s. %s',
                    CountFormatter::withNoun(count($privacyRefused), 'folder', 'folders'),
                    count($privacyRefused) === 1 ? 'its' : 'their',
                    ListWords::firstAndMore($privacyRefused),
                    PathReachability::privacyAdvice($privacyRefused[0], count($privacyRefused)),
                ), LogChannel::LIBRARY_SCAN);
            }
            if ($tooLong !== []) {
                $this->logger->warning(sprintf(
                    'Scanned less than the configured scope: %s could not be read because %s path is %s bytes or longer, the most Linux opens: %s. Shorten the folder names.',
                    CountFormatter::withNoun(count($tooLong), 'folder', 'folders'),
                    count($tooLong) === 1 ? 'its' : 'their',
                    CountFormatter::format(FileChangeClassifier::LINUX_PATH_MAX),
                    ListWords::firstAndMore($tooLong),
                ), LogChannel::LIBRARY_SCAN);
            }
            // A linked folder whose target is gone has its own line, which warns once.
            $paths = array_values(array_diff($paths, $unopenedLinks, $privacyRefused, $tooLong));
            if ($paths !== []) {
                $this->logger->warning(sprintf(
                    'Scanned less than the configured scope: %s could not be read and %s '
                    . 'contents were skipped. Check ownership and permissions for: %s',
                    CountFormatter::withNoun(count($paths), 'folder', 'folders'),
                    count($paths) === 1 ? 'its' : 'their',
                    ListWords::firstAndMore($paths),
                ), LogChannel::LIBRARY_SCAN);
            }
        }

        [$cleanupDirectories, $cleanupFiles] = $this->resolveCleanupScope(
            $normalizedDirectories,
            $normalizedFiles,
            $deriveCleanupFromWalk ? array_keys($derivedCleanupDirectories) : [],
        );
        $this->logger->debug(sprintf(
            'MediaInfo cleanup scope: directories=%s files=%s',
            CountFormatter::format(count($cleanupDirectories)),
            CountFormatter::format(count($cleanupFiles)),
        ), LogChannel::LIBRARY_SCAN);

        $scannedTotal = $state->getTotalScanned();
        $this->progress->advance($scannedTotal, $scannedTotal, 'removing files that vanished from disk');
        // A symbolic link whose target is gone may have named a folder, so the rows below it are
        // kept as the rows below an unreadable directory are.
        $this->finalizeMissingFiles(
            $cleanupDirectories,
            $cleanupFiles,
            $state,
            $start,
            $walkBegan,
            $deriveCleanupFromWalk || $scope->coversEveryLibrary,
            array_merge(array_keys($unreadableDirectories), array_keys($danglingLinks)),
            $deriveCleanupFromWalk,
            $reportedLinks,
            $storageGone,
        );
        $this->reportUnreadableFiles($state, $unopenedLinks);
        $this->recordTaggedSubfolders($state);
        $nfoWalk?->finish([
            ...$state->getLeftFolders(),
            ...array_keys($unreadableDirectories),
            ...array_keys($danglingLinks),
            ...array_keys($storageGone),
            ...$state->stats()->getRootsLostDuringScan(),
        ], $state->stats()->getRefusedMissing() > 0);

        return [$state, $cleanupDirectories, $cleanupFiles];
    }

    /**
     * The library paths whose first scan no library scan has started yet, or none when there is
     * no record to keep or the read failed, because a start that is not recorded only makes the
     * watcher, the triggers, and the schedules wait longer.
     *
     * @return array<int, array{id: int, path: string}>
     */
    private function readUnstartedPaths(): array
    {
        if ($this->firstScans === null) {
            return [];
        }
        $paths = $this->firstScans->unstartedPathIds()->log($this->resultHandler, __METHOD__);

        return $paths->isSuccess() ? $paths->getValue() : [];
    }

    /**
     * Records the start of the first scan of each library path that holds `$filePath`, once
     * this pass has indexed the file, so a scan stopped after its first file has started the
     * path and one stopped before it has not. A file that a task registers never comes here,
     * which is why it starts no library's first scan. See docs/LIBRARY_SCAN_CONTRACT.md "First
     * scan".
     */
    private function recordFirstScanStart(string $filePath): void
    {
        if ($this->unstartedPaths === [] || $this->firstScans === null) {
            return;
        }
        $indexed = null;
        foreach ($this->unstartedPaths as $index => $path) {
            if (!PathNormalizer::isAncestorOrEqualOnDisk($path['path'], $filePath)) {
                continue;
            }
            // A row the database did not answer about starts nothing, so the next pass that
            // indexes a file there records the start.
            if ($indexed === null) {
                $read = $this->mediaFileRepository->findLiveFileByPath($filePath)->log($this->resultHandler, __METHOD__);
                $indexed = $read->isSuccess() && $read->getValue() !== null;
            }
            if (!$indexed) {
                return;
            }
            $recorded = $this->firstScans->recordStarted($path['id'])->log($this->resultHandler, __METHOD__);
            if ($recorded->isSuccess()) {
                unset($this->unstartedPaths[$index]);
            }
        }
    }

    /**
     * The library paths whose first scan has not finished, or none when there is no record or
     * the read failed, because then a subtitle found there is only listed on the New Subtitles
     * page, where a person can mark it as checked.
     *
     * @return list<string>
     */
    private function readUnstampedPaths(): array
    {
        if ($this->firstScans === null || $this->subtitleChecks === null) {
            return [];
        }
        $paths = $this->firstScans->unstampedPaths()->log($this->resultHandler, __METHOD__);

        return $paths->isSuccess() ? array_column($paths->getValue(), 'path') : [];
    }

    /**
     * Tells the subtitle checks about a file this scan gave a new row: a subtitle file may be
     * new or a new name of one the New Subtitles page holds, and a video may have replaced its
     * media item's video from outside Tabularr. A renamed or moved video, whose earlier row is
     * `$earlierFileId`, takes the rows of its tracks along, and so does a video that changed at
     * its own path, whose earlier row is `$changedFileId`, when it holds the same bytes, as
     * after its date was set. The tracks of any other video are listed once MediaInfo has read
     * them. Nothing is said about a file in a library path whose first scan has not finished.
     * See docs/SUBTITLE_MANAGER.md "Subtitle checks".
     */
    private function followSubtitleChecks(int $mediaFileId, ScannedFile $scanned, ScanState $state, ?int $earlierFileId = null, ?int $changedFileId = null): void
    {
        if ($this->subtitleChecks === null || $mediaFileId <= 0) {
            return;
        }
        $category = FileTypeService::getCategory($scanned->fileExtension);
        if ($category !== FileTypeService::CATEGORY_SUBTITLE && $category !== FileTypeService::CATEGORY_VIDEO) {
            return;
        }
        foreach ($this->unstampedPaths as $path) {
            if (PathNormalizer::isAncestorOrEqualOnDisk($path, $scanned->filePath)) {
                return;
            }
        }
        if ($category === FileTypeService::CATEGORY_SUBTITLE) {
            $arrival = $this->subtitleChecks->subtitleArrived($mediaFileId, $this->newSubtitleSource, $earlierFileId)->log($this->resultHandler, __METHOD__);
            $row = $arrival->isSuccess() && $arrival->getValue()->raisesToast() ? $arrival->getValue()->newSubtitleId : null;
            if ($this->newSubtitleSource === NewSubtitleSource::Bazarr && $row !== null) {
                $this->bazarrArrivals[] = $row;
            }

            return;
        }
        $this->subtitleChecks->videoArrived($mediaFileId)->log($this->resultHandler, __METHOD__);
        if ($this->embeddedTrackChecks === null) {
            return;
        }
        if ($earlierFileId !== null) {
            $this->embeddedTrackChecks->videoMoved($earlierFileId, $mediaFileId)->log($this->resultHandler, __METHOD__);

            return;
        }
        if ($changedFileId !== null) {
            $unchanged = $this->embeddedTrackChecks->videoUnchanged($changedFileId, $mediaFileId)->log($this->resultHandler, __METHOD__);
            if ($unchanged->isSuccess() && $unchanged->getValue()) {
                return;
            }
        }
        $state->noteVideoForSubtitleTracks($mediaFileId);
    }

    /**
     * Moves each title whose media manager now lists it at a folder of this slice that no title
     * holds, before the slice's files resolve their titles. The folders are those of the files
     * the database does not hold. The check asks the network, so it runs here, outside every
     * write transaction. See {@see MovedTitleClaims}.
     *
     * @param array<string> $scannedFiles
     */
    private function claimMovedTitles(array $scannedFiles, LiveFileSnapshot $snapshot, ScanState $state): void
    {
        /** @var array<string, string> $firstFiles a file of each folder, by title path */
        $firstFiles = [];
        foreach ($scannedFiles as $filePath) {
            // A file that makes no title claims no folder, so a new artist.nfo asks no media manager.
            if ($snapshot->mediaFileIdForPath($filePath) !== null) {
                continue;
            }
            $titlePath = $this->scanTitlePathCache->resolve($filePath);
            if (!$this->titleMakingFileRule->makesTitleAt($filePath, $titlePath)) {
                continue;
            }
            if ($titlePath !== '' && !isset($firstFiles[$titlePath]) && $state->getCachedTitleId($titlePath) === null) {
                $firstFiles[$titlePath] = $filePath;
            }
        }
        $firstFiles = array_filter($firstFiles, fn(string $filePath): bool => !$this->leavesToARun($filePath, $state));
        if ($firstFiles !== []) {
            $this->movedTitleClaims->claim($firstFiles, DbClock::now());
        }
    }

    /**
     * Whether a running run takes files from the folder of this path or puts files into it, which is
     * asked once the disk was read. A folder the database did not answer about is left too, and the
     * next scan reads it. See {@see RunHeldFolders}.
     */
    public function leavesToARun(string $path, ScanState $state): bool
    {
        $left = $this->runHeldFolders?->leave($path)->log($this->resultHandler, __METHOD__);
        if ($left === null) {
            return false;
        }
        $folder = $left->isSuccess() ? $left->getValue() : null;
        if ($folder !== null) {
            $state->noteLeftFolder($folder);
        }

        return $left->isFailure() || $folder !== null;
    }

    /**
     * Whether the file carries media rather than accompanying it, as the identity resolver
     * decides it. A file with no extension counts as media there, so it does here.
     */
    private static function carriesMedia(string $filePath): bool
    {
        $extension = FileExtension::of($filePath);

        return $extension === '' || FileTypeService::isPrimaryMediaExtension($extension);
    }

    /**
     * The denominator the reconcile bar counts against.
     *
     * There are three candidates and the largest wins. A slice that finds more files than the
     * estimate counted raises the total.
     *
     * | Candidate | What it is |
     * |---|---|
     * | estimate | The planner's live-row count, the only figure available before anything is walked, and within a rounding error of the truth on a repeat scan. While slices are left to walk it adds the new files the media servers count in the scope's unscanned folders. |
     * | walked | What the walk has produced so far, which is exact for every slice already walked and therefore exact for the whole scan on a one-slice plan. |
     * | scanned | What has been scanned, as the floor that keeps the fraction at or below 1. |
     *
     * The walked count is here because the estimate is zero on a library that is not in the
     * database yet, which is the first scan of a new library and the longest scan there is. An
     * estimate of 0 collapses this to the scanned count over itself, and production showed
     * "13,000 of 13,000 files" climb through both numbers at once while the bar sat pinned at
     * the reconcile boundary from the first file onwards. A one-slice plan, which is what the
     * planner returns for a scope it has no rows for, knows the real total the moment the walk
     * returns, so that case reports it exactly.
     */
    private function progressTotal(int $estimatedTotal, int $walkedTotal, ScanState $state): int
    {
        return max($estimatedTotal, $walkedTotal, $state->getTotalScanned());
    }

    /**
     * @param int $seen Files the walk has produced so far, or 0 before it has started. There
     *        is no denominator to offer, because the only way to know how many files a directory
     *        tree holds is to finish walking it, and pre-counting would double the cost this
     *        line exists to make bearable. A rising count with no total is the honest shape.
     */
    private function buildingFileListNote(int $sliceIndex, int $sliceCount, int $seen = 0): string
    {
        $suffix = $seen > 0 ? sprintf(': %s files', CountFormatter::format($seen)) : '';

        if ($sliceCount <= 1) {
            return 'building file list…' . $suffix;
        }

        return sprintf('building file list… (batch %d of %s)%s', $sliceIndex + 1, CountFormatter::format($sliceCount), $suffix);
    }

    private function processFile(
        string           $filePath,
        int              $totalFiles,
        ScanState        $state,
        LiveFileSnapshot $snapshot,
        EdgeHashFillPass $edgeHashFills,
        bool             $reparseAbsoluteNumbers,
    ): void {
        $state->incrementScanned($filePath);
        $this->progress->countFile(WalkStep::isAudio($filePath));

        if ($state->getTotalScanned() % self::PROGRESS_EVERY_FILES === 0) {
            // $totalFiles is progressTotal() for the whole scan rather than this slice's
            // count, because the bar spans the reconcile phase rather than one batch.
            $this->progress->advance(
                $state->getTotalScanned(),
                max($totalFiles, $state->getTotalScanned()),
                basename($filePath),
            );
        }

        $classification = $this->classifier->classify($filePath, $snapshot, $edgeHashFills, isset($this->watchedFiles[$filePath]));

        switch ($classification->class) {
            case FileClass::Unreadable:
                // Counted rather than only logged. The walk found this file and the scan then
                // indexed one fewer than it saw, and without a count that difference shows up
                // nowhere a user looks. See ScanOutcomeSentence.
                // It is reported after reconcile, which knows whether its share stopped answering.
                $state->incrementUnreadableFiles(FileChangeClassifier::isLongSharePath($filePath));
                $state->noteUnreadableFile($filePath, $classification->reason, $snapshot->mediaFileIdForPath($filePath) !== null);
                return;

            case FileClass::Unanswered:
                // The classifier logged the failed read. The file was counted as seen above, so
                // its row is not marked missing, and the next scan classifies it again.
                $this->logger->verbose('Left as it is, because the database did not answer about it: ' . LogText::path($filePath), LogChannel::LIBRARY_SCAN);
                return;

            case FileClass::InTrade:
                $this->logger->verbose('Left as it is, because it is trading file names with another file: ' . LogText::path($filePath), LogChannel::LIBRARY_SCAN);
                return;

            case FileClass::Held:
                \assert($classification->leftFolder !== null);
                $state->noteLeftFolder($classification->leftFolder);
                $this->logger->verbose(sprintf('Left as it is, because task #%d moves files in its folder: %s', $classification->leftFolder->jobId, LogText::path($filePath)), LogChannel::LIBRARY_SCAN);
                return;

            case FileClass::FastPath:
                $state->incrementFastPathHits();
                if ($reparseAbsoluteNumbers) {
                    $mediaFileId = $snapshot->mediaFileIdForPath($filePath);
                    if ($mediaFileId !== null) {
                        $this->reparseAbsoluteNumbers($filePath, $mediaFileId);
                    }
                }
                $this->logger->debug('Fast path hit (unchanged): ' . LogText::name(basename($filePath)), LogChannel::LIBRARY_SCAN);
                return;

            case FileClass::Restored:
                \assert($classification->restoredId !== null);
                $this->writeNewFiles($state);
                $state->incrementSlowPathChecks();
                $this->logger->verbose('Slow path for: ' . LogText::path($filePath), LogChannel::LIBRARY_SCAN);
                $restoredId = $classification->restoredId;
                $this->logger->info('File restored from deleted state: ' . LogText::path($filePath), LogChannel::LIBRARY_SCAN);

                $restoredTitlePath = $this->scanTitlePathCache->resolve($filePath);
                $this->openMediaServerFill($filePath, $state);

                // A media_item_id nulled by a Tier-2 purge is re-resolved here, and a file
                // without a title keeps none while no title holds its folder.
                $hasTitle = $this->relinkRestoredFileIfNeeded($filePath, $restoredId, $state);
                $this->subtitleChecks?->videoCameBack($restoredId)->log($this->resultHandler, __METHOD__);

                $state->unseePath($filePath);
                $state->queueLiveInsert($restoredId);
                if ($hasTitle) {
                    $restoredCategory = ScanPhase::changedFileCategory(FileExtension::of($filePath));
                    if (ScanPhase::mediaManagersRead($restoredCategory)) {
                        $this->oweMediaManagerRead($restoredTitlePath, $state);
                    }
                    $state->noteChangedTitlePath($restoredTitlePath, $restoredCategory);
                }
                return;

            default:
                break;
        }

        // The slow path, for a renamed, moved, relinked, changed or new file.
        $state->incrementSlowPathChecks();
        $this->logger->verbose('Slow path for: ' . LogText::path($filePath), LogChannel::LIBRARY_SCAN);

        \assert($classification->scannedFile !== null);
        if ($this->leavesWhileWritten($classification->class, $filePath, $state)) {
            return;
        }
        // A rename, move, relink, or change can name a title or an item a pending new file
        // creates, so those files are written first. See writeNewFiles().
        if ($classification->class !== FileClass::New) {
            $this->writeNewFiles($state);
        }

        // This is the one refusal point for every disposition that can mint identity.
        //
        // An empty title path means no configured library owns this file and there is no
        // identity to give it. resolveTitle() would mint a title with an empty path, and because
        // the path is the title's key, every such file collapses onto that one nameless row. A
        // stale LibraryRegistry did that to 4,496 files across eight scans, invisible in the UI,
        // unenrichable and reported as success, because noteChangedTitlePath('') does nothing,
        // leaves the ledger empty and skips Servarr and all three media-server phases.
        //
        // The guard covers every disposition rather than the insert alone. All four mint
        // identity, and the one an unowned path produces on an install that already has rows is
        // a relink: a library that stops matching, because it was removed, re-cased or given a
        // title_depth edit, makes every existing file classify as the same file under a
        // different title_path, so the whole library would be relinked onto the nameless title
        // one file at a time. A rename or move is worse, because it soft-deletes the live row
        // first and mints inside the same write transaction.
        //
        // Refusing here is the recoverable outcome and it is safe for every disposition, because
        // incrementScanned() above has already cleared this path from both missing-path maps, so
        // a refused file is not then soft-deleted for having vanished. Any row keeps the identity
        // it has, the file stays untracked, and the next scan indexes it once the library
        // resolves.
        if ($classification->scannedFile->titlePath === '') {
            $this->refuseUnownedFile($filePath, $state);
            return;
        }

        $scanned = $this->withParsedMetadata($classification->scannedFile, $state);
        self::noteTaggedSubfolder($filePath, $scanned->titlePath, $state);
        // A media manager reads videos and audio, so a sidecar alone owes it no read.
        if (ScanPhase::mediaManagersRead(ScanPhase::changedFileCategory($scanned->fileExtension)) && !$this->staysWithoutTitle($scanned, $state)) {
            $this->oweMediaManagerRead($scanned->titlePath, $state);
        }
        $this->openMediaServerFill($filePath, $state);

        // matchedLive is non-null only for the rename, move, relink and change classes. A new file
        // carries null and falls through to insertNewFile().
        if ($classification->class === FileClass::Renamed || $classification->class === FileClass::Moved) {
            \assert($classification->matchedLive !== null);
            if (!$this->moveSourceStorageAnswers($scanned->filePath, $classification->matchedLive['file_path'], $state)) {
                // The match is kept, so the old title merges into the new one once its library
                // path is removed, when every one of its files matched. See TitleMerges.
                $state->noteAwayMatch($classification->matchedLive['media_file_id'], $scanned->titlePath);
                $this->insertNewFile($scanned, $state);
                return;
            }
            $this->applyRenameOrMove($scanned, $classification->matchedLive, $classification->class, $state);
            return;
        }

        if ($classification->class === FileClass::Relinked) {
            \assert($classification->matchedLive !== null);
            $this->applyRelink($scanned, $classification->matchedLive, $state);
            return;
        }

        if ($classification->class === FileClass::Changed) {
            \assert($classification->matchedLive !== null);
            $cameFrom = $classification->cameFrom;
            if ($cameFrom !== null && $this->moveSourceStorageAnswers($scanned->filePath, $cameFrom['file_path'], $state)) {
                $class = PathNormalizer::sameFolder($cameFrom['file_path'], $scanned->filePath) ? FileClass::Renamed : FileClass::Moved;
                $this->applyRenameOrMove($scanned, $cameFrom, $class, $state, $classification->matchedLive);
                return;
            }
            $this->applyChange($scanned, $classification->matchedLive, $state);
            return;
        }

        $this->insertNewFile($scanned, $state);
    }

    /**
     * Whether a new or changed file is left as it is, because it is still being written, as a
     * task defers such a file. A file copied over a library file keeps its row, so a player open
     * on it plays on, and a new one gets no row yet. The path was counted as seen, so no row is
     * marked missing, and the scan after the write reads the file as new or changed.
     */
    private function leavesWhileWritten(FileClass $class, string $filePath, ScanState $state): bool
    {
        if ($this->stillWritten === null || ($class !== FileClass::New && $class !== FileClass::Changed)) {
            return false;
        }
        $verdict = $this->stillWritten->check($filePath);
        if ($verdict === null) {
            return false;
        }
        $state->incrementStillWritten($filePath);
        $this->logger->info('Left as it is until it is written, because it is ' . $verdict->describe() . ': ' . LogText::path($filePath), LogChannel::LIBRARY_SCAN);

        return true;
    }

    /**
     * Owes a media manager read of the title folder before this scan's first write to it, so a
     * scan that stops before its media manager phases leaves the debt for the next scan that
     * covers the folder. See {@see MediaManagerOwedReads}.
     */
    private function oweMediaManagerRead(string $titlePath, ScanState $state): void
    {
        if ($state->claimOwedTitlePath($titlePath)) {
            $this->owedReads->owe([$titlePath]);
        }
    }

    /**
     * Whether the file makes no title and no title holds its title path, so it is registered
     * without one and no source is asked about its folder. See {@see TitleMakingFileRule}. A read
     * the database does not answer decides nothing here, so the file takes the title path's own
     * resolution, which refuses it.
     */
    private function staysWithoutTitle(ScannedFile $scanned, ScanState $state): bool
    {
        if ($this->titleMakingFileRule->makesTitle($scanned->mediaKind, $scanned->fileExtension, $scanned->filePath, $scanned->titlePath)
            || $state->getCachedTitleId($scanned->titlePath) !== null) {
            return false;
        }
        $titleId = $this->mediaItemIdentityResolver->findTitleId($scanned->titlePath)->log($this->resultHandler, __METHOD__);

        return $titleId->isSuccess() && $titleId->getValue() === 0;
    }

    /**
     * Opens the media-server fill record of the file's library before this scan's first write
     * there, so a scan that stops before its media-server settle leaves the next scan the files
     * it added and no other library open. See {@see MediaServerLibraryFills}.
     */
    private function openMediaServerFill(string $filePath, ScanState $state): void
    {
        if (!$state->claimMediaServerFillRoot($this->libraryRegistry->findLibraryOrWorkFolderPathForPath($filePath)?->path)) {
            return;
        }
        $state->noteMediaServerFillsOpened($this->mediaServerLibraryFills->openLibraryOf($filePath));
    }

    /**
     * Removes each recorded tagged subfolder that no longer holds a live file, then records
     * the ones this scan noted, for the title folder warning. The prune runs first, so a title
     * folder whose one example lost its files takes the one this scan found.
     */
    private function recordTaggedSubfolders(ScanState $state): void
    {
        $this->titleFolderEvidence->pruneTaggedSubfolders()->log($this->resultHandler, __METHOD__);
        $noted = $state->getTaggedSubfolders();
        if ($noted !== []) {
            $this->titleFolderEvidence->noteTaggedSubfolders($noted, DbClock::now())->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * Notes the folder directly below the file's title folder when that folder carries an id
     * tag and the title folder carries none, which is how a folder of titles read as one title
     * looks. See docs/LIBRARY_SCAN_CONTRACT.md "Title folder exceptions".
     */
    private static function noteTaggedSubfolder(string $filePath, string $titlePath, ScanState $state): void
    {
        $filePath = PathNormalizer::normalize($filePath);
        if (!str_starts_with($filePath, $titlePath . '/')) {
            return;
        }
        $slash = strpos($filePath, '/', strlen($titlePath) + 1);
        if ($slash === false) {
            return;
        }
        $subfolder = substr($filePath, 0, $slash);
        if (FolderIdParser::carriesId($subfolder) && !FolderIdParser::carriesId($titlePath)) {
            $state->noteTaggedSubfolder($titlePath, $subfolder);
        }
    }

    /**
     * Warns about each folder two entered links lead to. One walk enters only the first link to a
     * folder, so two links reach here only from two slices, and the folder's files are then
     * indexed under both paths.
     *
     * @param array<string, string> $followedLinks Each entered link mapped to its target.
     */
    private function warnAboutLinksToOneFolder(array $followedLinks): void
    {
        /** @var array<string, list<string>> $linksByTarget */
        $linksByTarget = [];
        foreach ($followedLinks as $link => $target) {
            // A target the filesystem did not resolve is the link's own path, and no other link shares it.
            $linksByTarget[PathNormalizer::onDiskKey($target)][] = $link;
        }
        foreach ($linksByTarget as $links) {
            if (count($links) < 2) {
                continue;
            }
            $this->logger->warning(sprintf(
                '%s link to one folder, "%s", so its files are indexed under each of them.',
                implode(', ', array_map(static fn(string $link): string => '"' . $link . '"', $links)),
                $followedLinks[$links[0]],
            ), LogChannel::LIBRARY_SCAN);
        }
    }

    /**
     * Reports the files this run found and could not stat, once reconcile has named the shares
     * that stopped answering.
     *
     * A file on a share that stopped answering gets one line per share, naming the share and
     * why, and counts as kept there rather than unreadable. Measured on Windows 11 on
     * 2026-11-11, a share dropped 2 s into a rescan failed 919 files one line each, every line
     * blaming a removal or permissions. A file whose share still answers is reported as before.
     * A share path too long for PHP keeps its own sentence.
     *
     * @param list<string> $unopenedLinks Linked folders this run could not open, which the
     *        unreadable record keeps with the files.
     */
    private function reportUnreadableFiles(ScanState $state, array $unopenedLinks): void
    {
        $reasons = $state->getUnreadableFileReasons();
        $stats = $state->stats();
        $lostRoots = $stats->getRootsLostDuringScan();
        $rootReasons = $stats->getLostRootReasons();

        $candidates = array_values(array_filter(
            array_map('strval', array_keys($reasons)),
            static fn(string $path): bool => !FileChangeClassifier::isLongSharePath($path),
        ));
        $outside = array_values(array_filter(
            $candidates,
            static fn(string $path): bool => !self::isBeneathAny($path, $lostRoots),
        ));
        $newRoots = [];
        if ($outside !== []) {
            // A share can drop after the walk listed its files and before reconcile missed any,
            // so no lost root names it yet. Its folders are asked as an unreadable folder is.
            $gone = $this->storageGoneUnderUnreadable(array_values(array_unique(array_map(
                static fn(string $path): string => PathNormalizer::normalize(dirname($path)),
                $outside,
            ))));
            $newRoots = array_values(array_filter(
                self::outermost(array_keys($gone)),
                static fn(string $root): bool => !self::isBeneathAny($root, $lostRoots),
            ));
            $rootReasons += array_intersect_key($gone, array_flip($newRoots));
            $lostRoots = self::outermost([...$lostRoots, ...$newRoots]);
        }

        $candidateSet = array_flip($candidates);
        /** @var array<string, int> $unreadByRoot */
        $unreadByRoot = [];
        $perFile = [];
        foreach ($reasons as $path => $reason) {
            $path = (string) $path;
            $root = isset($candidateSet[$path]) ? self::rootHolding($path, $lostRoots) : null;
            if ($root === null) {
                $perFile[$path] = $reason;
                continue;
            }
            $unreadByRoot[$root] = ($unreadByRoot[$root] ?? 0) + 1;
        }

        $perFile = $this->noteReplacedDuringWalk($state, $perFile);

        foreach ($unreadByRoot as $root => $count) {
            $this->logger->warning(sprintf(
                'Could not read %s the walk found, because %s. Each keeps its indexed row, and none was marked missing. Scan again once it is back.',
                CountFormatter::withNoun($count, 'file', 'files'),
                LostRootReason::describe([$root], $rootReasons),
            ), LogChannel::LIBRARY_SCAN);
        }
        if ($unreadByRoot !== []) {
            $state->keepUnreadOnLostRoots(
                array_values(array_filter($newRoots, static fn(string $root): bool => isset($unreadByRoot[$root]))),
                array_intersect_key($rootReasons, $unreadByRoot),
                array_sum($unreadByRoot),
            );
        }

        foreach ($perFile as $path => $reason) {
            $this->reportUnreadableFile($path, $reason);
        }
        // A row under a walked folder that this run did not report is a file that was fixed or
        // removed, so it warns again if it breaks again.
        $this->unreadableFiles->forgetUnreported(
            $stats->getWalkedRoots(),
            [...array_keys($perFile), ...$unopenedLinks],
        )->log($this->resultHandler, __METHOD__);
    }

    /**
     * Takes out of `$perFile` each file whose folder now lists without it, and returns the rest.
     *
     * Such a file was replaced or removed between the walk's listing and its stat, which Sonarr
     * and Radarr do when they upgrade a file. It counts gone rather than unreadable, and its title
     * folder is noted so the scan walks it again and indexes what replaced it. A file the folder
     * still lists, and a folder that cannot be listed, stay unreadable.
     *
     * The files total loses a gone file no row holds here. A gone file a row holds stays in it
     * until the walk taken in marks the row missing, because a same-name replacement keeps it.
     *
     * @param array<string, string> $perFile
     * @return array<string, string>
     */
    private function noteReplacedDuringWalk(ScanState $state, array $perFile): array
    {
        $gone = 0;
        $unindexed = 0;
        foreach (array_keys($perFile) as $path) {
            if (FileChangeClassifier::isLongSharePath($path)) {
                continue;
            }
            $folder = PathNormalizer::normalize(dirname($path));
            $names = @FolderListing::scan(WindowsLongPath::forPhp($folder));
            if ($names === false || in_array(basename($path), $names, true)) {
                continue;
            }
            unset($perFile[$path]);
            $gone++;
            if ($state->isUnindexedUnreadable($path)) {
                $unindexed++;
            }
            $titlePath = $this->scanTitlePathCache->resolve($path);
            $state->noteGoneFolder($titlePath !== '' ? $titlePath : $folder);
            $this->logger->info(LogText::path($path) . ' was replaced or removed after the walk listed it.', LogChannel::LIBRARY_SCAN);
        }
        $state->stats()->countUnreadableAsGone($gone, $unindexed);

        return $perFile;
    }

    /**
     * The lost root holding `$path`, or null.
     *
     * @param list<string> $roots
     */
    private static function rootHolding(string $path, array $roots): ?string
    {
        foreach ($roots as $root) {
            if (self::isBeneathAny($path, [$root])) {
                return $root;
            }
        }

        return null;
    }

    /**
     * Logs a file the walk found and could not stat. It warns the first time and again once
     * what `lstat()` says about the file changes, and logs at info on the scans between, so a
     * dangling link is one Events row rather than one per scan.
     */
    private function reportUnreadableFile(string $filePath, string $reason): void
    {
        $remembered = $this->unreadableFiles->remember($filePath, UnreadableFileRecord::signatureOf($filePath))
            ->log($this->resultHandler, __METHOD__);
        // A record that cannot be read says nothing about earlier scans, so the line warns.
        $isNews = $remembered->isFailure() || $remembered->getValue() === true;

        $this->logger->log(
            $isNews ? LogLevel::Warning : LogLevel::Info,
            'Cannot read file stats, skipping: ' . LogText::path($filePath) . ($reason === '' ? '' : ': ' . $reason),
            LogChannel::LIBRARY_SCAN,
        );
    }


    /**
     * The seconds each library path held the scan, the resolver's openings and the walk's own
     * waits added together.
     *
     * @param array<string, float> $opening
     * @param array<string, float> $walking
     * @return array<string, float>
     */
    private static function addedWaits(array $opening, array $walking): array
    {
        foreach ($walking as $path => $seconds) {
            $opening[$path] = ($opening[$path] ?? 0.0) + $seconds;
        }

        return $opening;
    }
    /**
     * The symbolic links whose target is gone, and the unreadable directories that are links,
     * such as a junction whose target is gone.
     *
     * @param list<string> $unreadableDirectories
     * @param list<string> $danglingLinks
     * @return list<string>
     */
    private static function unopenedLinks(array $unreadableDirectories, array $danglingLinks): array
    {
        $links = $danglingLinks;
        foreach ($unreadableDirectories as $directory) {
            if (FilesystemLink::isLink($directory)) {
                $links[] = $directory;
            }
        }

        return array_values(array_unique($links));
    }

    /**
     * Logs each link the walk could not open, to a folder or to a file, because a link whose
     * target is gone does not say which it was. It warns the first time and again once
     * what `lstat()` says about the link changes, and logs at info on the scans between, as
     * {@see reportUnreadableFile()} does. A dangling link whose name the file filter accepts
     * was reported as an unreadable file already, in the same record, so it logs at info here.
     *
     * @param list<string> $links
     * @return list<string> The links an earlier report already named in this state.
     */
    private function reportUnopenedLinks(array $links): array
    {
        $reported = [];
        foreach ($links as $link) {
            $remembered = $this->unreadableFiles->remember($link, UnreadableFileRecord::signatureOf($link))
                ->log($this->resultHandler, __METHOD__);
            $isNews = $remembered->isFailure() || $remembered->getValue() === true;
            if (!$isNews) {
                $reported[] = $link;
            }
            $this->logger->log(
                $isNews ? LogLevel::Warning : LogLevel::Info,
                'Cannot open the link ' . $link . ', because what it links to is gone or cannot be read.'
                . ' The files indexed through it are kept until it opens again.',
                LogChannel::LIBRARY_SCAN,
            );
        }

        return $reported;
    }

    /**
     * Records a file no configured library owns, by warning and counting it.
     *
     * It logs at warning rather than debug, and per file rather than once, because the count is
     * the symptom. It is counted rather than only logged, because a per-file warning reaches
     * only someone already reading the log. The count is what carries the refusal into the
     * task's result counts and its closing sentence in {@see ScanOutcomeSentence}, so a run that
     * indexed none of what it walked stops looking like an ordinary success.
     *
     * @param string $consequence What was declined, in the voice of the sentence it completes.
     *        The disposition differs between a file that was never indexed and a live row left
     *        pointing where it already pointed, and saying which is what makes the log line
     *        explain the library rather than repeat it.
     */
    private function refuseUnownedFile(string $filePath, ScanState $state, string $consequence = 'not indexing'): void
    {
        $this->logger->warning(
            'No configured library owns this path, so it has no title to belong to: '
            . $consequence . ': ' . LogText::path($filePath),
            LogChannel::LIBRARY_SCAN,
        );
        $state->incrementUnownedFiles();
    }

    private function withParsedMetadata(
        ScannedFile   $scanned,
        ScanState     $state,
    ): ScannedFile {
        // Title metadata is a function of title_path, so each distinct title is parsed once
        // per scan and reused for every file under that title.
        $titleMetadata = $state->getCachedTitleMetadata($scanned->titlePath);
        if ($titleMetadata === null) {
            // The file path is passed so a title path that is this file, which happens for a
            // loose file at title depth, is parsed as a filename. Caching stays keyed on
            // title_path alone and stays correct, because that case resolves a title path unique
            // to this one file, and for a directory title no sibling's path can equal it.
            $titleMetadata = $this->titleMetadataParser->parse($scanned->titlePath, $scanned->filePath);
            $state->rememberTitleMetadata($scanned->titlePath, $titleMetadata);
        }
        $mediaKind = $this->mediaTypeClassifier->getMediaKind($scanned->filePath);
        $entries = $this->mediaKindEntryParsers->parse($mediaKind, $scanned->filePath);

        if ($mediaKind === null) {
            $this->logger->debug('Unknown media type for file, storing as unknown: ' . LogText::path($scanned->filePath), LogChannel::LIBRARY_SCAN);
        }

        return $scanned->withParsedMetadata(
            $titleMetadata,
            $mediaKind,
            $entries->volumeNumber,
            $entries->entryNumbers,
            DbClock::now(),
            $entries->absoluteNumbers,
        );
    }

    /**
     * Re-reads one unchanged filename for the explicit absolute-number backfill.
     *
     * Only a kind whose names carry absolute numbers answers with any, which today is a series.
     */
    private function reparseAbsoluteNumbers(string $filePath, int $mediaFileId): void
    {
        $parsed = $this->mediaKindEntryParsers->parse($this->mediaTypeClassifier->getMediaKind($filePath), $filePath);
        $episodeNumbers = $parsed->entryNumbers;
        $absoluteNumbers = $parsed->absoluteNumbers;
        if ($episodeNumbers === [] || count($episodeNumbers) !== count($absoluteNumbers)) {
            return;
        }

        $entryResult = $this->mediaIdentityRepository->findMediaEntriesForFile($mediaFileId);
        if ($entryResult->isFailure()) {
            $this->logger->warning($entryResult->getMessage(), LogChannel::LIBRARY_SCAN);
            return;
        }
        $entries = $entryResult->getValue();
        if (count($entries) !== count($episodeNumbers)) {
            return;
        }

        foreach ($entries as $position => $entry) {
            if ($entry['number'] !== $episodeNumbers[$position]) {
                return;
            }
        }

        foreach ($entries as $position => $entry) {
            $write = $this->mediaIdentityRepository->setMediaEntryAbsoluteNumber(
                $entry['id'],
                $absoluteNumbers[$position],
                true,
            );
            if ($write->isFailure()) {
                $this->logger->warning($write->getMessage(), LogChannel::LIBRARY_SCAN);
            }
        }
    }

    /**
     * Whether the storage under a move's old path still answers, so its file can be gone rather
     * than away. The library path owning it lists an entry and no mount point holding it has
     * nothing mounted on it, the rules the missing reconcile keeps rows by. A file matching a row
     * on storage that went is a copy, and that row stays live for the reconcile to keep. A path
     * no library owns answers yes, as the reconcile leaves it to the file check.
     */
    private function moveSourceStorageAnswers(string $newPath, string $oldPath, ScanState $state): bool
    {
        $folder = PathNormalizer::normalize(dirname($oldPath));
        $answers = $state->moveSourceStorageAnswered($folder);
        if ($answers === null) {
            $owner = LibraryPathMatcher::match($this->libraryRegistry->getLibrariesAndWorkFolders(), $oldPath);
            $answers = $owner === null
                || (self::stillHoldsEntries(PathNormalizer::normalize($owner->path))
                    && $this->shareMounts->unmountedHolding([$oldPath], false) === []);
            $state->rememberMoveSourceStorage($folder, $answers);
        }
        if (!$answers) {
            $this->logger->info(sprintf(
                'Indexed %s as a new file, though it matches the indexed %s, because the storage holding that file lists nothing.'
                . ' The indexed file is kept until its storage is back.',
                LogText::path($newPath),
                LogText::path($oldPath),
            ), LogChannel::LIBRARY_SCAN);
        }

        return $answers;
    }

    /**
     * Applies a rename or move. It soft-deletes the old row, creates a new row at the new path
     * and relinks the old row's mediainfo to it. FileChangeClassifier has already performed the
     * edge-hash mismatch check.
     *
     * `$displaced` is the live row of another file that was at the new path, as where two files swapped
     * their names. It is closed as replaced, and its file is met at its own new path. An old row marked
     * `replaced` is such a file: the scan closed the row when it met another file at its path, and the
     * row takes the reason its file left with now.
     *
     * @param array{media_file_id: int, file_path: string, title_path?: string, media_item_id?: int, replaced?: bool} $matchedLive
     * @param array{media_file_id: int, file_path: string, title_path?: string}|null $displaced
     */
    private function applyRenameOrMove(
        ScannedFile $scanned,
        array       $matchedLive,
        FileClass   $class,
        ScanState   $state,
        ?array      $displaced = null,
    ): void {
        $reason = $class === FileClass::Renamed ? DeleteReason::RENAMED : DeleteReason::MOVED;

        $this->logger->verbose(sprintf(
            'File %s detected: "%s" → "%s"',
            $reason,
            LogText::name(basename($matchedLive['file_path'])),
            LogText::name(basename($scanned->filePath)),
        ), LogChannel::LIBRARY_SCAN);

        $superseded = $this->supersedeLiveRow($scanned, $matchedLive, $reason, true, $state, $displaced);
        if ($superseded === null) {
            return;
        }
        // The title the file left may now be holding nothing, which the counters cannot say and
        // the closing sentence can.
        $state->noteLeftTitle($superseded['leftTitleId']);

        $newMediaFileId = $superseded['newMediaFileId'];
        $relinkedRows = $superseded['relinkedRows'];
        // The rows of the tracks of a replaced file went with its MediaInfo, so its tracks are listed again
        // as those of a file that changed at its path.
        $wasReplaced = isset($matchedLive['replaced']);
        $this->followSubtitleChecks($newMediaFileId, $scanned, $state, $wasReplaced ? null : (int) $matchedLive['media_file_id'], $wasReplaced ? (int) $matchedLive['media_file_id'] : null);
        $this->logger->debug(sprintf(
            'MediaInfo relink old_media_file_id=%d new_media_file_id=%d rows=%d',
            (int) $matchedLive['media_file_id'],
            $newMediaFileId,
            $relinkedRows,
        ), LogChannel::LIBRARY_SCAN);
        if ($relinkedRows === 0) {
            $this->queueMediaInfoUnlessSuppressed($state, $newMediaFileId, $scanned->filePath);
        }

        // The destination title only. The source title lost a file, its own metadata is
        // unchanged, and the old row's regenerable data is purged, so re-fetching it from
        // Servarr or Plex would buy nothing. A file that arrived without a title changed none.
        if (!$superseded['untitled']) {
            $category = ScanPhase::changedFileCategory($scanned->fileExtension);
            $state->noteChangedTitlePath($scanned->titlePath, $category);
            $sourceTitle = $matchedLive['title_path'] ?? '';
            if ($sourceTitle !== $scanned->titlePath) {
                $state->noteTitleMove($sourceTitle, $scanned->titlePath, $category, $newMediaFileId);
            }
        }

        if ($reason === DeleteReason::RENAMED) {
            $this->logger->info('Renamed file added: ' . LogText::path($scanned->filePath), LogChannel::LIBRARY_SCAN);
            $state->incrementRenamed();
        } else {
            $this->logger->info('Moved file added: ' . LogText::path($scanned->filePath), LogChannel::LIBRARY_SCAN);
            $state->incrementMoved();
        }
    }

    /**
     * Takes a person's choice of a file's episode along with each file this walk found under a name
     * of another episode, once every file of the walk is in its place, because files can swap their
     * names.
     * See docs/MEDIA_IDENTITY.md "A file renamed to another episode".
     */
    private function carryRenumberedAnswers(ScanState $state): void
    {
        foreach ($state->getRenumberedFiles() as $titleId => $files) {
            $this->renumberedAnswers?->carryPlaced($titleId, $files)->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * Applies a relink, where the file on disk is unchanged in path, size and mtime but the
     * resolved title_path has changed, as it does after a title_depth fix. The file's line goes to
     * the title of its path now, and it soft-deletes nothing and creates no new row.
     *
     * @param array{media_file_id: int, file_path: string, title_path?: string} $matchedLive
     */
    private function applyRelink(
        ScannedFile $scanned,
        array       $matchedLive,
        ScanState   $state,
    ): void {
        \assert($scanned->now !== null);
        \assert($scanned->titleMetadata !== null);

        $oldMediaFileId = (int) $matchedLive['media_file_id'];

        $this->logger->debug(sprintf(
            'Relinking file to corrected title_path: %s (id=%d)',
            LogText::name(basename($scanned->filePath)),
            $oldMediaFileId,
        ), LogChannel::LIBRARY_SCAN);

        // The title the file is in now, which may hold no file once its line leaves it.
        $heldItem = $this->mediaFileRepository->findItemIdOfFile($oldMediaFileId)->log($this->resultHandler, __METHOD__);
        $fromItem = $heldItem->isSuccess() ? (int) $heldItem->getValue() : 0;
        $leftTitle = $this->mediaItemIdentityResolver->titleIdOfItem($fromItem)->log($this->resultHandler, __METHOD__);

        // Only the title of the file changed, so it stays on the episodes Sonarr or a person put it on.
        $placed = $this->mediaItemIdentityResolver->placedNumbers($fromItem, $scanned->filePath)->log($this->resultHandler, __METHOD__);
        if ($heldItem->isFailure() || $leftTitle->isFailure() || $placed->isFailure()) {
            return;
        }
        $kept = $placed->getValue();
        $fromTitle = $leftTitle->getValue();

        $title = $this->resolveTitle(
            $scanned->titlePath,
            $scanned->titleMetadata,
            $scanned->now,
            $state,
            $this->titleMakingFileRule->makesTitle($scanned->mediaKind, $scanned->fileExtension, $scanned->filePath, $scanned->titlePath),
        );
        if ($title->withheld) {
            $this->leaveWithoutTitle($oldMediaFileId, $scanned, $state);
            return;
        }

        // A relink that takes the line to another title writes that down in the same transaction, so the
        // hand-over of an emptied title's matches finds it even when this scan is killed before it. See
        // EmptiedTitleHandover.
        // A run that was stopped recorded the moves of its files and never gave the title its new folder, so
        // such a file lies outside the folder of its title, and that is written down too. See LeftTitleRepository.
        $fromFolder = $fromTitle < 1 || $fromTitle === $title->id ? Result::successWithString('') : $this->mediaItemIdentityResolver->titlePathOfItem($fromItem)->log($this->resultHandler, __METHOD__);
        if ($fromFolder->isFailure()) {
            return;
        }
        $hasMoved = $fromFolder->getValue() !== '' && !PathNormalizer::isDescendantOrSelf($scanned->filePath, $fromFolder->getValue());
        $relinkResult = $this->mediaWriteTransaction->run(function () use ($oldMediaFileId, $title, $fromTitle, $fromItem, $kept, $scanned, $state, $hasMoved): Result {
            $line = $this->mediaItemIdentityResolver->resolveItemIdForEntries(
                $title->id,
                $scanned->mediaKind,
                $kept['season'] ?? $scanned->volumeNumber,
                $kept['episodes'] ?? $scanned->entryNumbers,
                (string) $scanned->now,
                $scanned->fileExtension,
                $kept === null ? $scanned->absoluteNumbers : [],
                $scanned->filePath,
                $scanned->titlePath,
                $oldMediaFileId,
            );
            if ($line < 1) {
                return Result::databaseFailure('The file has no line in its new title.')->withCategory(LogChannel::LIBRARY_SCAN);
            }
            $relinked = $line === $fromItem ? Result::success('', LogLevel::Debug) : $this->mediaFileLifecycleRepository->relinkMediaFileItem($oldMediaFileId, $line);
            $noted = $relinked->isFailure() || $this->owedHandovers === null || $fromTitle < 1 || $fromTitle === $title->id
                ? $relinked
                : $this->owedHandovers->note($fromTitle, $line, $state->scanStartedAt());
            if ($noted->isSuccess() && $hasMoved && $this->leftTitles !== null) {
                $noted = $this->leftTitles->note($fromTitle, $line, $oldMediaFileId, (string) $scanned->now);
            }

            return $noted->isFailure() ? $noted : Result::success((string) $line, LogLevel::Debug);
        }) ?? Result::databaseFailure('The relink transaction returned nothing.');

        if ($relinkResult->isFailure()) {
            $this->logger->error('Relink failed: ' . $relinkResult->getMessage(), LogChannel::LIBRARY_SCAN);
            return;
        }

        $state->unseePath($scanned->filePath);
        $state->queueLiveInsert($oldMediaFileId);
        $state->noteChangedTitlePath($scanned->titlePath, ScanPhase::changedFileCategory($scanned->fileExtension));
        $state->incrementRelinked();
        if ($fromTitle !== $title->id) {
            $state->noteTitleLeftByRelink($fromTitle);
        }

        $this->rowUpdatePublisher->publishFileUpdated($oldMediaFileId);
        $this->logger->debug('Relinked media_file ' . $oldMediaFileId . ' → media_item ' . $relinkResult->getMessage(), LogChannel::LIBRARY_SCAN);
    }

    /**
     * Applies a relink whose new title path no title holds, for a file that makes no title. A row
     * on a title loses its item and joins none. A row already without one is unchanged, and so is
     * a row the database did not answer about, whose failure is logged.
     */
    private function leaveWithoutTitle(int $mediaFileId, ScannedFile $scanned, ScanState $state): void
    {
        $state->unseePath($scanned->filePath);
        $read = $this->mediaFileRepository->findFileById($mediaFileId)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure() || ($read->getValue()->mediaItemId ?? 0) < 1) {
            return;
        }

        $leftTitle = $this->mediaItemIdentityResolver->titleIdOfItem($read->getValue()->mediaItemId ?? 0)->log($this->resultHandler, __METHOD__);
        $unlinked = $this->mediaFileLifecycleRepository->relinkMediaFileItem($mediaFileId, null);
        if ($unlinked->isFailure()) {
            $this->logger->error('Relink failed: ' . $unlinked->getMessage(), LogChannel::LIBRARY_SCAN);
            return;
        }
        $state->queueLiveInsert($mediaFileId);
        $state->incrementRelinked();
        $state->noteTitleLeftByRelink($leftTitle->isSuccess() ? $leftTitle->getValue() : 0);
        $this->rowUpdatePublisher->publishFileUpdated($mediaFileId);
        $this->logger->verbose('No title holds the new title path, so the file has none now: ' . LogText::path($scanned->filePath), LogChannel::LIBRARY_SCAN);
    }

    /**
     * Applies a file that changed at its own path. The old row is soft-deleted as changed and
     * the file gets a new row, which keeps the item's identity. The old MediaInfo described the
     * old bytes, so it is purged with the old row and the new row is read again.
     *
     * @param array{media_file_id: int, file_path: string, title_path?: string} $matchedLive
     */
    private function applyChange(
        ScannedFile $scanned,
        array       $matchedLive,
        ScanState   $state,
    ): void {
        $superseded = $this->supersedeLiveRow($scanned, $matchedLive, DeleteReason::CHANGED, false, $state);
        if ($superseded === null) {
            return;
        }

        $this->queueMediaInfoUnlessSuppressed($state, $superseded['newMediaFileId'], $scanned->filePath);
        $this->followSubtitleChecks($superseded['newMediaFileId'], $scanned, $state, null, (int) $matchedLive['media_file_id']);
        if (!$superseded['untitled']) {
            $state->noteChangedTitlePath($scanned->titlePath, ScanPhase::changedFileCategory($scanned->fileExtension));
        }
        $state->incrementChanged();

        $this->logger->info('Changed file added: ' . LogText::path($scanned->filePath), LogChannel::LIBRARY_SCAN);
    }

    /**
     * Replaces a live row with a new row for the scanned file, in one write transaction. The old
     * row is soft-deleted with `$reason`, its release facts are carried to the new row, and its
     * regenerable data is purged unless `$relinkMediaInfo` carries the mediainfo across first.
     * Facts that could not be carried stay with the old row. `$displaced`, the row of another file that
     * was at the path, is closed as replaced in the same transaction, and keeps its release facts for
     * the new row of its file.
     *
     * @param array{media_file_id: int, file_path: string, title_path?: string, replaced?: bool} $matchedLive
     * @param array{media_file_id: int, file_path: string, title_path?: string}|null $displaced
     * @return array{newMediaFileId: int, relinkedRows: int, untitled: bool, leftTitleId: int}|null Null when the write failed, which is logged.
     */
    private function supersedeLiveRow(
        ScannedFile $scanned,
        array       $matchedLive,
        string      $reason,
        bool        $relinkMediaInfo,
        ScanState   $state,
        ?array      $displaced = null,
    ): ?array {
        \assert($scanned->now !== null);
        \assert($scanned->titleMetadata !== null);

        $oldFileId = (int) $matchedLive['media_file_id'];
        $writeResult = $this->mediaWriteTransaction->run(function () use (
            $matchedLive,
            $oldFileId,
            $scanned,
            $reason,
            $relinkMediaInfo,
            $state,
            $displaced,
        ): array|Result {
            $deleted = isset($matchedLive['replaced'])
                ? $this->mediaFileLifecycleRepository->replacedFileWasMoved($oldFileId, $reason)
                : $this->mediaFileLifecycleRepository->softDeleteFile($oldFileId, $scanned->now, $reason);
            if ($displaced !== null && $deleted->isSuccess()) {
                $deleted = $this->mediaFileLifecycleRepository->softDeleteFile($displaced['media_file_id'], $scanned->now, DeleteReason::CHANGED);
            }
            $this->resultHandler->log($deleted, __METHOD__);
            if ($deleted->isFailure()) {
                return $deleted;
            }
            $inserted = $this->liveFileRegistrar->insertNewFileRow(
                $scanned,
                $state->getCachedTitleId($scanned->titlePath),
                $oldFileId,
            );

            $this->resultHandler->log($inserted, __METHOD__);
            if ($inserted->isFailure()) {
                return $inserted;
            }
            $registered = $inserted->getValue();

            $factsCarried = true;
            if ($this->mediaFileReleaseRepository !== null) {
                $releaseResult = $this->mediaFileReleaseRepository->carryOverAndMerge(
                    $oldFileId,
                    $registered->mediaFileId,
                    basename($matchedLive['file_path']),
                    $scanned->filename,
                    $scanned->now,
                );
                $this->resultHandler->log($releaseResult, __METHOD__);
                $factsCarried = $releaseResult->isSuccess();
            }

            $relinkedRows = 0;
            if ($relinkMediaInfo) {
                $relinked = $this->mediainfoRepository->relinkMediaFileId($oldFileId, $registered->mediaFileId);
                $this->resultHandler->log($relinked, __METHOD__);
                if ($relinked->isFailure()) {
                    return $relinked;
                }
                $relinkedRows = $relinked->getValue();
            }

            return [
                'newMediaFileId'     => $registered->mediaFileId,
                'relinkedRows'       => $relinkedRows,
                'factsCarried'       => $factsCarried,
                'titleId'            => $registered->titleId,
                'movedEpisodes'      => $registered->movedEpisodes,
                'leftTitleId'        => $registered->leftTitleId,
                'titleExistedBefore' => $registered->titleExistedBefore,
                'adoptedFileIds'     => $registered->adoptedFileIds,
            ];
        });

        if ($writeResult instanceof Result) {
            $this->resultHandler->log($writeResult, __METHOD__);
            return null;
        }
        if ($writeResult === null) {
            return null;
        }
        if ($writeResult['titleExistedBefore']) {
            $state->rememberTitleId($scanned->titlePath, $writeResult['titleId']);
        }

        if ($writeResult['movedEpisodes'] !== null) {
            $state->noteRenumberedFile($writeResult['newMediaFileId'], $writeResult['movedEpisodes']);
        }

        // A file that changed at its path keeps the MediaInfo of its old bytes for a compare.
        // A relocation relinked its MediaInfo to the new row, so there is nothing to keep.
        if (!$relinkMediaInfo) {
            $this->mediaInfoHistory->keepReplaced($oldFileId)->log($this->resultHandler, __METHOD__);
        }
        if ($displaced !== null) {
            $this->closeDisplacedRow($displaced['media_file_id']);
        }

        // Tier 1 purges the old row's regenerable data: its mediamanager_files rows, and the
        // mediainfo that described its bytes when nothing relinked it.
        $purgeResult = $this->regenerableCleaner->purgeReplaced($oldFileId, $writeResult['factsCarried']);
        if ($purgeResult->isFailure()) {
            $this->logger->warning('Purge failed for superseded file ' . $oldFileId . ': ' . $purgeResult->getMessage(), LogChannel::LIBRARY_SCAN);
        }

        $state->queueLiveInsert($writeResult['newMediaFileId']);
        $this->rowUpdatePublisher->publishFileRemoved($oldFileId, dirname($matchedLive['file_path']));
        $this->publishAdoptedFiles($writeResult['adoptedFileIds']);
        // Another file is at the path of a replaced row, which that file's own row answers for.
        if (!isset($matchedLive['replaced'])) {
            $state->unseePath($matchedLive['file_path']);
        }

        return [
            'newMediaFileId' => $writeResult['newMediaFileId'],
            'relinkedRows'   => $writeResult['relinkedRows'],
            'untitled'       => $writeResult['titleId'] < 1,
            'leftTitleId'    => $writeResult['leftTitleId'],
        ];
    }

    /**
     * Keeps the MediaInfo of a file that another file replaced at its path, and drops the rest of its
     * regenerable data. Its release facts stay for the new row of the file, which the scan writes once
     * it meets the file at its new path.
     */
    private function closeDisplacedRow(int $mediaFileId): void
    {
        $this->mediaInfoHistory->keepReplaced($mediaFileId)->log($this->resultHandler, __METHOD__);
        $this->regenerableCleaner->purgeReplaced($mediaFileId, false)->log($this->resultHandler, __METHOD__);
        $this->rowUpdatePublisher->publishFileRemoved($mediaFileId);
    }

    /**
     * @param ScannedFile $scanned Carries a non-empty title path, because {@see processFile()}
     *        refuses an unowned file for every slow-path disposition, this one included.
     */
    /**
     * Records a missing-file reconcile that stopped rather than wrote, and runs the tail the
     * write path runs.
     *
     * The path index is dropped because nothing will consume it, and the progress note is
     * cleared because it is sticky and would otherwise hand the next phase a line about vanished
     * files. It publishes no removal events, because nothing was removed.
     *
     * @param int $liveTotal Live rows the refusal was measured against, 0 when the count
     *                       could not be read.
     * @param int $earlier   Files automatic scans marked missing that it was measured with.
     */
    private function refuseMissingReconcile(ScanState $state, int $refused, int $liveTotal, int $earlier = 0): void
    {
        $state->recordRefusedMissing($refused, $liveTotal, $earlier);
        $state->clearMissingPaths();
        $this->progress->note('');
    }

    /**
     * What a scan read, for the guard to settle a refusal with, or null when none awaits it. A
     * library path that lists nothing was not read, whatever its rows say.
     *
     * @param array<int, string>|null $folders The folders scanned, or null for every library.
     * @param list<string> $unread
     * @param iterable<\App\Config\Model\Library> $libraries
     */
    private function readingOf(ScanStart $start, string $walkBegan, ?array $folders, array $unread, iterable $libraries): ?MissingFilesConfirmation
    {
        $awaited = $this->missingFilesGuard->awaitsReading($start);
        $this->resultHandler->log($awaited, __METHOD__);
        if ($awaited->isFailure() || !$awaited->getValue()) {
            return null;
        }

        $everyLibrary = $folders === null;
        $folders = self::outermost(array_values($folders ?? []));
        if (!$everyLibrary && $folders === []) {
            return null;
        }
        // Only a library path this scan read is opened, and none its walk found gone, because a
        // silent share holds the call for its timeout.
        $libraryPaths = array_values(array_filter(
            self::libraryPathsOf($libraries),
            static fn(string $path): bool => !self::isBeneathAny($path, $unread)
                && ($everyLibrary || array_any($folders, static fn(string $folder): bool => PathNormalizer::pathsOverlap($path, $folder))),
        ));

        return new MissingFilesConfirmation(
            $walkBegan,
            $folders,
            self::outermost(array_values([...$unread, ...self::anchorsNoLongerHolding($libraryPaths, $libraries)])),
        );
    }

    /**
     * The folders a refused scan is reported by: those of `$scope` that hold its files, or the
     * library paths that do when it read every library or too many folders to keep.
     *
     * @param list<string> $missingPaths
     * @param array<int, string> $scope
     * @param iterable<\App\Config\Model\Library> $libraries
     * @return list<string>
     */
    private static function refusedFolders(array $missingPaths, array $scope, iterable $libraries): array
    {
        $folders = count($scope) > SettingsRegistry::BULK_DELETE_GUARD_CONFIRMED_FOLDERS ? [] : self::outermost(array_values($scope));
        $holding = self::foldersHolding($missingPaths, $folders);
        if ($holding === [] || count($holding) > SettingsRegistry::BULK_DELETE_GUARD_REFUSED_FOLDERS) {
            $holding = self::foldersHolding($missingPaths, self::outermost(self::libraryPathsOf($libraries)));
        }

        return $holding;
    }

    /**
     * @param list<string> $files
     * @param list<string> $folders
     * @return list<string>
     */
    private static function foldersHolding(array $files, array $folders): array
    {
        return array_values(array_filter(
            $folders,
            static fn(string $folder): bool => array_any($files, static fn(string $file): bool => self::isBeneathAny($file, [$folder])),
        ));
    }

    /**
     * Stops a pass whose share of the library could not be counted. The count is the only thing
     * between a mis-scoped reconcile and the library, so a database that will not answer is not
     * permission to proceed.
     */
    private function refuseUnmeasuredMissing(ScanState $state, int $files, string $reason): void
    {
        $this->logger->error(sprintf(
            'Stopped before marking %s missing: the live-file count could not be'
            . ' read, so this pass cannot tell a routine cleanup from the whole library.'
            . ' Nothing was marked. Error: %s',
            CountFormatter::withNoun($files, 'file', 'files'),
            $reason,
        ), LogChannel::LIBRARY_SCAN);
        $this->refuseMissingReconcile($state, $files, 0);
    }

    /**
     * Stops a pass past the limit, and reports it at warning, because a scan that declined the
     * thing it was asked to do with no symptom is its own kind of failure.
     *
     * An automatic scan stopped by the ones before it reports at info while an earlier refusal
     * stands, because every small scan after the first would add an Events row.
     *
     * @param list<string> $paths The folders that hold the files. No path means every library.
     * @param list<string> $unread The folders the scan could not read.
     */
    private function refuseMissing(ScanState $state, BulkDeletionAssessment $assessment, ScanStart $start, array $paths, array $unread): void
    {
        $news = true;
        $recorded = $this->mediaWriteTransaction->run(fn(): Result => $this->missingFilesGuard->recordRefusal($assessment, $start, $paths, $unread));
        if ($recorded instanceof Result) {
            $this->resultHandler->log($recorded, __METHOD__);
            $news = $start === ScanStart::Person || $recorded->isFailure() || $recorded->getValue() === true;
        }
        $this->logger->log($news || $assessment->tripsAlone() ? LogLevel::Warning : LogLevel::Info, sprintf(
            'Stopped before marking files missing: this scan would have soft-deleted %s.'
            . ' Nothing was marked. Check that every library path is mounted and spelled'
            . ' as this machine sees it. If the files really are gone, %s',
            ($assessment->tripsAlone() ? $assessment->alone() : $assessment)->describe(),
            $assessment->tripsAlone()
                ? NameMark::fromStars('raise *Bulk Delete Guard* in ') . NameMark::of(SettingsPath::Scanning->value) . ' and scan again.'
                : 'scan the libraries yourself to confirm it.',
        ), LogChannel::LIBRARY_SCAN);
        $this->refuseMissingReconcile(
            $state,
            $assessment->affected,
            $assessment->liveTotal,
            $assessment->tripsAlone() ? 0 : $assessment->earlier,
        );
    }

    private function insertNewFile(ScannedFile $scanned, ScanState $state): void
    {
        \assert($scanned->titlePath !== '', 'processFile() refuses an unowned file before dispatch');

        $this->logger->verbose('New file: ' . LogText::path($scanned->filePath), LogChannel::LIBRARY_SCAN);

        // A file that is its own title, a film kept loose, is written at once, because the next
        // part of the same film finds its title through this file's row. See LooseSideFileTitles.
        if ($scanned->titlePath === PathNormalizer::normalize($scanned->filePath)) {
            $this->writeNewFiles($state);
            $this->writeNewFileAlone($scanned, $state);

            return;
        }
        // A file of a title whose folder the walk has not read whole is written after the last piece,
        // because a live file of its episode that a later piece, or no piece of a narrowed scan,
        // finds gone would otherwise count as there, and the new version would start a line of its
        // own. Nothing shows the file before then, so nothing shows it on a line it leaves.
        if ($this->goneFromTheDisk?->isKept() === true && !$this->goneFromTheDisk->hasWalkedAllOf($scanned->titlePath)) {
            $this->heldNewFiles[] = $scanned;

            return;
        }
        $this->queueNewFile($scanned, $state);
    }

    private function queueNewFile(ScannedFile $scanned, ScanState $state): void
    {
        $this->pendingNewFiles[] = $scanned;
        if (count($this->pendingNewFiles) >= SettingsRegistry::SCAN_NEW_FILES_PER_WRITE) {
            $this->writeNewFiles($state);
        }
    }

    /**
     * Writes the new files {@see insertNewFile()} held for the end of the walk, the videos and songs
     * first and then their side files, as each piece writes its own, so a subtitle finds its video.
     * The walk has read every piece by now, so a live file of a held file's title that is not in the
     * scan's record of gone files is on the disk wherever the scan covers it, and lineOf asks the
     * disk only about the live files outside what the scan covers.
     *
     * A held file waited for the rest of the walk, which can take hours, so each is asked about again
     * first, through {@see UnreachableRootGuard} so a share that stopped answering holds nothing, and
     * one the disk no longer holds, or whose share gives no answer, is not written. The next scan reads
     * it where it is then.
     */
    private function writeHeldNewFiles(ScanState $state): void
    {
        $held = $this->stillThere($this->heldNewFiles);
        $this->heldNewFiles = [];
        foreach ([true, false] as $mediaPass) {
            foreach ($held as $scanned) {
                if (self::carriesMedia($scanned->filePath) === $mediaPass) {
                    $this->queueNewFile($scanned, $state);
                }
            }
            $this->writeNewFiles($state);
        }
    }

    /**
     * Those of `$files` that the disk still holds, each asked about through the guard where there is one.
     *
     * @param list<ScannedFile> $files
     * @return list<ScannedFile>
     */
    private function stillThere(array $files): array
    {
        if ($files === []) {
            return [];
        }
        if ($this->rootGuard === null) {
            return array_values(array_filter($files, static fn(ScannedFile $file): bool => file_exists(WindowsLongPath::forPhp($file->filePath))));
        }
        $answers = $this->rootGuard->ask(array_map(static fn(ScannedFile $file): array => [DiskOps::STAT, $file->filePath], $files));

        return array_values(array_filter($files, static fn(ScannedFile $file, int $index): bool => array_key_exists($index, $answers) && $answers[$index] !== false, ARRAY_FILTER_USE_BOTH));
    }

    /**
     * Writes the new files the pass has found and not written yet, each with its title, volume,
     * entry, and item rows, in one {@see MediaWriteTransaction}.
     *
     * Each new file once took a transaction of its own, so each commit wrote again the index
     * pages the next file of the same folder wrote too: a first scan on a lab guest wrote 207 KB
     * for each file it found and waited on those writes, and 2,000 files committed one at a time
     * took 761 ms against 320 ms committed 20 at a time. The rows of one file are always written
     * in one transaction, so the identity chain is never written in part. A batch that fails is
     * rolled back whole and its files are written again one at a time, so one file that cannot be
     * written keeps none of the others out. A title created in the batch is cached for the rest of
     * the scan only once the batch has committed, as {@see resolveTitle()} says.
     *
     * The pass writes its pending files before any other write about a file, because a renamed,
     * moved, relinked, changed, or restored file can name a title or an item one of them creates,
     * and before a slice's companions, which find their episode among the slice's media.
     */
    private function writeNewFiles(ScanState $state): void
    {
        $batch = $this->pendingNewFiles;
        $this->pendingNewFiles = [];
        if ($batch === []) {
            return;
        }

        $this->fileNameIndexPause?->beforeNewFiles($state->stats()->getNewFiles(), count($batch));
        $registered = [];
        $written = count($batch) === 1 ? null : $this->mediaWriteTransaction->run(function () use ($batch, $state, &$registered): Result {
            // A retry after a busy database runs this again from the first file.
            $registered = [];
            foreach ($batch as $scanned) {
                $inserted = $this->liveFileRegistrar->insertNewFileRow($scanned, $state->getCachedTitleId($scanned->titlePath));
                if ($inserted->isFailure()) {
                    return $inserted;
                }
                $registered[] = $inserted->getValue();
            }

            return Result::success('Wrote ' . CountFormatter::withNoun(count($batch), 'new file', 'new files') . ' together.', LogLevel::Debug);
        });
        if ($written instanceof Result && $written->isSuccess() && count($registered) === count($batch)) {
            foreach ($batch as $index => $scanned) {
                $this->afterNewFileWritten($scanned, $registered[$index], $state);
            }

            return;
        }
        if ($written !== null) {
            $this->logger->verbose(sprintf(
                'The %s of this batch were not written together (%s), so each is written alone.',
                CountFormatter::withNoun(count($batch), 'new file', 'new files'),
                $written instanceof Result ? $written->getMessage() : 'the transaction failed',
            ), LogChannel::LIBRARY_SCAN);
        }
        foreach ($batch as $scanned) {
            $this->writeNewFileAlone($scanned, $state);
        }
    }

    /** Writes one new file in a transaction of its own. */
    private function writeNewFileAlone(ScannedFile $scanned, ScanState $state): void
    {
        $inserted = $this->mediaWriteTransaction->run(
            fn(): Result => $this->liveFileRegistrar->insertNewFileRow(
                $scanned,
                $state->getCachedTitleId($scanned->titlePath),
            ),
        );
        if ($inserted === null) {
            $this->logger->error(NameMark::fromStars('*New file* insert transaction failed: ') . LogText::path($scanned->filePath), LogChannel::LIBRARY_SCAN);
            return;
        }

        $this->resultHandler->log($inserted, __METHOD__);
        if ($inserted->isFailure()) {
            return;
        }
        $this->afterNewFileWritten($scanned, $inserted->getValue(), $state);
    }

    /** What follows a new file's rows once they have committed. */
    private function afterNewFileWritten(ScannedFile $scanned, RegisteredFileRow $registered, ScanState $state): void
    {
        $this->cacheTitleIfCommitted($scanned->titlePath, $registered, $state);
        // The pass asked when it met the file, before the file's row was written.
        $this->recordFirstScanStart($scanned->filePath);
        $this->followSubtitleChecks($registered->mediaFileId, $scanned, $state);
        $this->queueMediaInfoUnlessSuppressed($state, $registered->mediaFileId, $scanned->filePath);
        $state->queueLiveInsert($registered->mediaFileId, added: true);
        // Each row above is committed, so an open Media page is told in steps while the walk
        // still runs. A first scan of a large library walks for an hour, and the page showed
        // an empty table for all of it. LibraryScanner announces the rest after the walk.
        if ($state->queuedLiveInsertCount() >= SettingsRegistry::SCAN_WALK_ROW_ANNOUNCE_FILES) {
            $this->rowUpdatePublisher->publishFilesInserted($state->drainNewRowIds());
        }
        $this->publishAdoptedFiles($registered->adoptedFileIds);
        if (!$registered->isUntitled()) {
            $state->noteChangedTitlePath($scanned->titlePath, ScanPhase::changedFileCategory($scanned->fileExtension));
        }

        $this->logger->info(NameMark::fromStars('*New file* added: ') . LogText::path($scanned->filePath), LogChannel::LIBRARY_SCAN);
        $state->incrementNewFiles();
    }

    /**
     * Announces the rows of the files without a title that joined a title this scan created,
     * because their title columns changed after the write committed.
     *
     * @param list<int> $mediaFileIds
     */
    private function publishAdoptedFiles(array $mediaFileIds): void
    {
        foreach ($mediaFileIds as $mediaFileId) {
            $this->rowUpdatePublisher->publishFileUpdated($mediaFileId);
        }
    }

    /**
     * Queues a freshly registered file for mediainfo, unless a Tier-B rule says this install
     * never wants a probe spent on it.
     *
     * This is the cheap half of Tier B, because the path is already in hand and the decision
     * costs a hash lookup. The other half lives in SQL, because the scan's mediainfo gap-fill
     * re-asks on every run which live files have no mediainfo row, and a file that is never
     * probed never leaves that set. See
     * {@see \App\MediaInfo\Database\MediaInfoRepository::getLiveMediaFileIdsWithoutMediaInfo()}.
     * Skipping only here would leave the candidates coming back forever, which is the failure
     * `docs/LIBRARY_SCAN_CONTRACT.md` is written about.
     */
    private function queueMediaInfoUnlessSuppressed(ScanState $state, int $mediaFileId, string $filePath): void
    {
        if ($this->exclusions->suppressesEnrichment($filePath)) {
            $this->logger->debug('Enrichment suppressed by library exclusion rule: ' . LogText::path($filePath), LogChannel::LIBRARY_SCAN);
            return;
        }

        $state->queueMediaInfo($mediaFileId, WalkStep::isAudio($filePath));
    }

    /**
     * The roots this run's walk visited.
     *
     * It is asked of {@see FileSearch} rather than re-derived, and only when the scope is empty,
     * which is the one-slice `search()` branch above where FileSearch resolves the configured
     * scope itself, including the run-all library expansion. Re-deriving that expansion here
     * would be a second copy of the rule, and the two would drift the first time either
     * changed.
     *
     * @param list<string> $normalizedDirectories
     * @param list<string> $normalizedFiles
     * @return list<string>
     */
    private function walkedRoots(array $normalizedDirectories, array $normalizedFiles): array
    {
        if ($normalizedDirectories !== []) {
            return $normalizedDirectories;
        }

        // A files-only scope walks no directories, so it has learned nothing about any
        // root's readability and must not be reported as having covered one.
        if ($normalizedFiles !== []) {
            return [];
        }

        return ScanScopeNormalizer::normalizeDirectories(
            $this->libraryRegistry->getLibrariesAndWorkFolders(),
            $this->fileSearch->resolvedScopeDirectories(),
        );
    }

    /**
     * Drops the rows no library path holds while a library path names no folder,
     * because such a path may stand for theirs and no walk looked for them.
     *
     * @param list<string> $missingPaths
     * @return list<string>
     */
    private function withoutUnheldRows(array $missingPaths): array
    {
        if ($missingPaths === [] || !$this->libraryRegistry->refusesAPath()) {
            return $missingPaths;
        }
        $roots = [];
        foreach ($this->libraryRegistry->getLibrariesAndWorkFolders() as $library) {
            array_push($roots, ...array_map(static fn(LibraryPath $path): string => $path->path, $library->paths));
        }

        return array_values(array_filter(
            $missingPaths,
            static fn(string $path): bool => array_any($roots, static fn(string $root): bool => PathNormalizer::isAncestorOrEqualOnDisk($root, $path)),
        ));
    }

    /**
     * The missing paths of a library-wide run, less every row inside a work folder.
     *
     * A library-wide run walks library roots alone, while its snapshot holds every live row,
     * so each work folder file reads as unseen. Reconciling them would scan the work folder,
     * which a library scan never does: a file still on disk would cost a stat and a Warning
     * on every scan, and a file gone from it would be soft-deleted by a scan of something
     * else. The comparison is case-folded where the filesystem is and never stats.
     *
     * @param list<string> $missingPaths
     * @return list<string>
     */
    private function withoutWorkFolderRows(array $missingPaths): array
    {
        $roots = [];
        foreach ($this->libraryRegistry->getWorkFolders() as $workFolder) {
            foreach ($workFolder->paths as $workFolderPath) {
                $roots[] = $workFolderPath->path;
            }
        }
        if ($roots === [] || $missingPaths === []) {
            return $missingPaths;
        }

        $kept = 0;
        $reconciled = [];
        foreach ($missingPaths as $path) {
            foreach ($roots as $root) {
                if (PathNormalizer::isAncestorOrEqualOnDisk($root, $path)) {
                    $kept++;
                    continue 2;
                }
            }
            $reconciled[] = $path;
        }

        if ($kept > 0) {
            $this->logger->debug(sprintf(
                'Left %s alone, because a library scan does not reconcile work folders.',
                CountFormatter::withNoun($kept, 'work folder file', 'work folder files'),
            ), LogChannel::LIBRARY_SCAN);
        }

        return $reconciled;
    }

    /**
     * The library paths owning these missing files that no longer hold anything: gone, an
     * empty directory where a mount was, or a share that will not list. Each one asked costs
     * one open and one read. A row no library owns has no storage to ask about and is left to
     * the file check.
     *
     * @param list<string> $missingPaths
     * @param iterable<\App\Config\Model\Library> $libraries
     * @return list<string>
     */
    private static function anchorsNoLongerHolding(array $missingPaths, iterable $libraries): array
    {
        /** @var array<string, true> $anchors */
        $anchors = [];
        foreach ($missingPaths as $path) {
            $owner = LibraryPathMatcher::match($libraries, $path);
            if ($owner !== null) {
                $anchors[PathNormalizer::normalize($owner->path)] = true;
            }
        }

        $lost = [];
        foreach (array_keys($anchors) as $anchor) {
            if (!self::stillHoldsEntries($anchor)) {
                $lost[] = $anchor;
            }
        }

        return $lost;
    }

    /**
     * The paths not inside another of them, so a library path and the mount point holding it
     * are named once.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    private static function outermost(array $paths): array
    {
        $paths = array_values(array_unique($paths));

        return array_values(array_filter(
            $paths,
            static fn(string $path): bool => !self::isBeneathAny($path, array_values(array_filter(
                $paths,
                static fn(string $other): bool => $other !== $path,
            ))),
        ));
    }

    /**
     * The Mac libraries under `/Volumes` that stop listing while the scan watches them, which
     * a silent share's cache hides for a while. See {@see VolumeSettleWait}.
     *
     * @param list<string> $missingPaths
     * @param iterable<\App\Config\Model\Library> $libraries
     * @return list<string>
     */
    private function stoppedListingWhileWatched(array $missingPaths, iterable $libraries): array
    {
        $watched = $this->volumeSettleWait->watchedLibraryPaths($missingPaths, $libraries);
        if ($watched === []) {
            return [];
        }

        $this->progress->writeNextLine();
        $this->progress->note('waiting for a network volume to settle');
        $this->logger->info(sprintf(
            'Files missing under %s sit in folders that list nothing, which a silent share also shows.'
            . ' Asking the library folder again for up to %s before marking them missing.',
            ListWords::firstAndMore($watched),
            DurationFormatter::words((int) VolumeSettleWait::PATIENCE_SECONDS),
        ), LogChannel::LIBRARY_SCAN);

        return $this->volumeSettleWait->stoppedListing($watched);
    }

    /**
     * The mount points with nothing mounted on them that hold any of these paths, each with
     * why a share belongs there. It runs after the walk, so an automount the walk opened and
     * could not mount counts. See {@see ShareMountPoints}.
     *
     * @param list<string> $paths
     * @return array<string, LostRootReason>
     */
    private function unmountedMountsHolding(array $paths): array
    {
        return $this->shareMounts->unmountedHolding($paths, true);
    }

    /**
     * Every configured path of these libraries and work folders, normalized.
     *
     * @param iterable<\App\Config\Model\Library> $libraries
     * @return list<string>
     */
    private static function libraryPathsOf(iterable $libraries): array
    {
        $paths = [];
        foreach ($libraries as $library) {
            foreach ($library->paths as $path) {
                $paths[] = PathNormalizer::normalize($path->path);
            }
        }

        return $paths;
    }

    /**
     * The paths whose storage went from under these unreadable directories, each with why: an
     * owning library path that is gone or lists nothing, and a mount point with nothing on it.
     *
     * A library path that is there and will not open is not one of them. That is the
     * permissions fault the unreadable report exists for, or on a Mac a privacy refusal.
     *
     * @param list<string> $directories
     * @return array<string, LostRootReason>
     */
    private function storageGoneUnderUnreadable(array $directories): array
    {
        if ($directories === []) {
            return [];
        }

        $libraries = $this->libraryRegistry->getLibrariesAndWorkFolders();
        /** @var array<string, true> $anchors */
        $anchors = [];
        foreach ($directories as $directory) {
            $owner = LibraryPathMatcher::match($libraries, $directory);
            if ($owner !== null) {
                $anchors[PathNormalizer::normalize($owner->path)] = true;
            }
        }

        $gone = [];
        foreach (array_keys($anchors) as $anchor) {
            $native = WindowsLongPath::forPhp($anchor);
            if (!is_dir($native) || (is_readable($native) && !self::stillHoldsEntries($anchor))) {
                $gone[$anchor] = LostRootReason::StoppedAnswering;
            }
        }

        return array_merge($gone, $this->unmountedMountsHolding($directories));
    }

    /**
     * The storage a missing file is judged against: the library or work folder path that owns
     * it, or the folder holding it when none does.
     *
     * It is the owning path rather than the walked root, because a walked root is often a
     * title folder, and a title folder emptied by a delete and one whose share dropped look
     * the same from inside. The library path above it tells them apart, which is the rule
     * {@see ScanScopeResolver} applies before the walk.
     *
     * @param iterable<\App\Config\Model\Library> $libraries
     */
    private static function anchorOf(string $path, iterable $libraries): string
    {
        $owner = LibraryPathMatcher::match($libraries, $path);

        return PathNormalizer::normalize($owner !== null ? $owner->path : dirname($path));
    }

    /** Whether a directory opens and lists at least one entry. */
    private static function stillHoldsEntries(string $directory): bool
    {
        $handle = @opendir(WindowsLongPath::forPhp($directory));
        if ($handle === false) {
            return false;
        }

        try {
            while (($entry = FolderListing::read($handle)) !== false) {
                if ($entry !== '.' && $entry !== '..') {
                    return true;
                }
            }
        } finally {
            closedir($handle);
        }

        return false;
    }

    /**
     * Whether `$path` sits inside one of `$directories`.
     *
     * A directory is its own descendant here, because an unreadable library root and a file
     * indexed directly under it are the same question.
     *
     * @param list<string> $directories
     */
    private static function isBeneathAny(string $path, array $directories): bool
    {
        if ($directories === []) {
            return false;
        }

        // Both sides go through PathNormalizer rather than being trusted to agree. They do
        // agree in production, because the walk emits UNIX_PATHS and stored paths carry one
        // separator by migration, and a prefix test that assumes it fails with no symptom when
        // that is ever untrue. This one decides whether files are deleted.
        $needle = PathNormalizer::normalize($path);
        foreach ($directories as $directory) {
            $root = PathNormalizer::normalize($directory);
            if ($root !== '' && ($needle === $root || str_starts_with($needle, $root . '/'))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, string> $cleanupDirectories
     * @param array<int, string> $cleanupFiles
     * @param list<string> $unreadableDirectories Directories the walk could not open. A row
     *        indexed beneath one of them is kept rather than reconciled. See the filter.
     * @param bool $libraryWide The run named no scope, so its snapshot held every live row.
     *        A work folder row is then kept. See {@see withoutWorkFolderRows()}.
     * @param list<string> $reportedLinks Linked folders an earlier scan already warned about in
     *        this state. Rows kept only beneath them are counted at info.
     * @param array<string, LostRootReason> $storageGone Paths whose storage went while the walk
     *        was in them, from {@see storageGoneUnderUnreadable()}. Rows kept beneath them count as lost.
     */
    private function finalizeMissingFiles(
        array     $cleanupDirectories,
        array     $cleanupFiles,
        ScanState $state,
        ScanStart $start,
        string    $walkBegan,
        bool      $readsEveryLibrary,
        array     $unreadableDirectories = [],
        bool      $libraryWide = false,
        array     $reportedLinks = [],
        array     $storageGone = [],
    ): void {
        $missingPaths = $state->getMissingPaths();
        if ($libraryWide) {
            $missingPaths = $this->withoutUnheldRows($this->withoutWorkFolderRows($missingPaths));
        }
        // Asked before the disk is, because the files of a trade that ends in between are then found there.
        $missingPaths = $this->unfinishedTrades?->without($missingPaths) ?? $missingPaths;

        // A path the walk did not produce is one of three things.
        //
        // | Case | What the scan does |
        // |---|---|
        // | Gone from disk | Soft-delete it with the reason 'missing'. |
        // | Still there, out of scope | Leave it alone, because a slice boundary or a sibling scan explains it. |
        // | Still there, covered by a Tier-A exclusion rule | Soft-delete it with the reason `DeleteReason::EXCLUDED`. |
        //
        // Without the third case a newly excluded extension is indistinguishable from the
        // second: the rows stay live forever while the walk never offers them again, and every
        // future scan logs the whole set as still existing on disk. Retiring them is a soft
        // delete, so identity is untouched and removing the rule brings each row back through
        // the restore path with its media_item, its history and its id intact. It is not the
        // user-confirmed purge, which is the only thing in this app that deletes identity.
        //
        // Every path here costs a `file_exists()`, which on a network mount is a round trip. A
        // big cleanup, after a library moved or a mount came back late, puts tens of thousands
        // through this filter. The count is known up front, so this is one of the few stretches
        // that can show a denominator.
        $missingTotal = count($missingPaths);
        $candidatePaths = $missingPaths;
        $checked = 0;
        // Library paths a file check found failing as storage. See anchorOf(). A share the
        // scan found silent before the walk starts the list, so no file under it is asked: a
        // file check there waits in the kernel for as long as the share is silent. Measured on
        // macOS 27 on 2026-11-11, the first file_exists() under a dropped share held the scan
        // until the share answered again.
        $lostRoots = array_keys(array_filter(
            $storageGone,
            static fn(LostRootReason $reason): bool => $reason === LostRootReason::SilentShare,
        ));
        $libraries = $this->libraryRegistry->getLibrariesAndWorkFolders();

        $excludedPaths = [];
        $falsePositives = [];
        $behindUnreadable = [];
        // The spellings the walk used. They are where the listing walk below stops, because a
        // root's casing is the library configuration's to give and the disk's to accept.
        $walkedRoots = $state->stats()->getWalkedRoots();
        // Read once, so a host with no automount reads the mount table once per scan.
        /** @var array<string, LostRootReason> $automountsFailed */
        $automountsFailed = [];
        $automountPoints = $missingPaths === [] ? [] : $this->shareMounts->automountPoints();
        $missingPaths = array_filter($missingPaths, function (string $path) use (
            &$falsePositives,
            &$excludedPaths,
            &$behindUnreadable,
            &$checked,
            &$lostRoots,
            &$automountsFailed,
            $missingTotal,
            $unreadableDirectories,
            $walkedRoots,
            $libraries,
            $automountPoints
        ): bool {
            $checked++;
            if (self::isBeneathAny($path, $lostRoots)) {
                return false;
            }
            if ($checked % self::MISSING_PROGRESS_EVERY === 0) {
                $this->progress->note(sprintf(
                    'confirming files that vanished: %s/%s',
                    CountFormatter::format($checked),
                    CountFormatter::format($missingTotal),
                ));
            }

            // This runs ahead of file_exists(), because on these paths file_exists() is wrong.
            // A directory the walk could not open answers EACCES, and PHP reports that as the
            // file not existing, which is indistinguishable from a file that is gone. A share
            // whose group ownership changed had every file under it soft-deleted by the next
            // scan, while the run's own closing sentence promised that rows indexed there were
            // kept. Measured on Debian 13, OS_TESTING_MATRIX M8.
            //
            // Keeping them is the rule the pre-flight applies one level up to a configured root
            // it cannot open, in {@see ScanScopeResolver}. The app cannot see the files, and not
            // being able to see a file is not the file being gone.
            if (self::isBeneathAny($path, $unreadableDirectories)) {
                $behindUnreadable[] = $path;
                return false;
            }

            if (!file_exists(WindowsLongPath::forPhp($path))) {
                // The question just asked had systemd mount any automounted share holding the
                // file. A point still idle is a share that failed to mount, and asking every
                // file under it would ask for a mount each time, which trips systemd's start
                // limit. Its files are kept unasked, as under a silent share.
                $automount = ConfiguredMounts::deepestCovering($automountPoints, $path) === null
                    ? null
                    : $this->shareMounts->idleAutomountCovering($path);
                if ($automount !== null) {
                    $lostRoots[] = $automount;
                    $automountsFailed[$automount] = LostRootReason::AutomountFailed;
                    return false;
                }
                // A file the storage could not answer for is not a file that is gone. The first
                // one marks its library path, and every row under it is kept unasked, because
                // a silent share costs a timeout per question.
                if (PathReachability::storageFailed(WindowsLongPath::forPhp($path))) {
                    $lostRoots[] = $this->shareMounts->narrowestMountWithin(self::anchorOf($path, $libraries), $path);
                    return false;
                }

                return true;
            }

            // A folding mount answers file_exists() from whichever spelling it holds, so a row
            // whose file or whose folder was renamed by case alone says yes under a name
            // nothing lists any more. Every component below the walked root is asked, because
            // renaming a folder leaves each basename beneath it exactly as it was. That row is
            // gone, not a false positive, and soft-deleting it is what leaves one live row for
            // one file. The case below this one is untouched: a file outside this scan's scope
            // is still listed under its own spelling, and so is every folder above it.
            if ($this->directoryNames->omitsUnder($path, $walkedRoots)) {
                return true;
            }

            if ($this->exclusions->isIgnored($path)) {
                $excludedPaths[] = $path;
                return false;
            }

            $falsePositives[] = $path;
            return false;
        });
        $missingPaths = array_values($missingPaths);

        // A file is missing only while the library path that owns it still holds entries, the
        // rule ScanScopeResolver applies before the walk. A share that stops answering mid-walk
        // ends the listing early with no error PHP reports, and the client can then unmount
        // it, so file_exists() above answers a true "no such file" for every file after the
        // cut. Measured on macOS 27 on 2026-11-11: an SMB share silenced 0.4 s into a rescan of
        // 2,008 files was unmounted after 30 s, and the scan found 1,642 missing. A root that
        // drops after the pre-flight and before the walk reaches it yields no file at all, and
        // a single file scanned on its own has no walked root, so the owning path is asked of
        // every missing file. It is asked after the files, so a drop during the checks above
        // is caught too.
        // A mount point with nothing mounted on it is gone storage too, though it can list
        // entries another program wrote into it while the share was away. Each keeps why, for
        // the warning below and the run's closing sentence.
        $unmountedHolding = $this->unmountedMountsHolding($missingPaths);
        $reasons = array_merge($storageGone, $unmountedHolding, $automountsFailed);
        $lostRoots = self::outermost(array_merge(
            $lostRoots,
            array_keys($storageGone),
            self::anchorsNoLongerHolding($missingPaths, $libraries),
            array_keys($unmountedHolding),
        ));
        $lostRoots = self::outermost([...$lostRoots, ...$this->stoppedListingWhileWatched(
            array_values(array_filter($missingPaths, static fn(string $path): bool => !self::isBeneathAny($path, $lostRoots))),
            $libraries,
        )]);
        if ($lostRoots !== []) {
            $stillMissing = array_values(array_filter(
                $missingPaths,
                static fn(string $path): bool => !self::isBeneathAny($path, $lostRoots),
            ));
            $kept = count(array_filter(
                array_diff($candidatePaths, $excludedPaths, $falsePositives),
                static fn(string $path): bool => self::isBeneathAny($path, $lostRoots),
            ));
            $behindUnreadable = array_values(array_filter(
                $behindUnreadable,
                static fn(string $path): bool => !self::isBeneathAny($path, $lostRoots),
            ));
            $missingPaths = $stillMissing;
            $rootReasons = array_intersect_key($reasons, array_flip($lostRoots));
            $state->recordRootsLostDuringScan($lostRoots, $kept, $rootReasons);
            $retire = LostRootReason::retireAdvice($lostRoots, $rootReasons, self::libraryPathsOf($libraries));
            $this->logger->warning(sprintf(
                'Kept %s, because %s. Nothing there was marked missing. Scan again once %s back.%s',
                CountFormatter::withNoun($kept, 'indexed file', 'indexed files'),
                LostRootReason::describe($lostRoots, $rootReasons),
                count($lostRoots) === 1 ? 'it is' : 'they are',
                $retire === '' ? '' : ' ' . $retire,
            ), LogChannel::LIBRARY_SCAN);
        }

        // A file that a running run moved away is not missing. Its row goes along when the run writes its
        // new path, and the scan after the run reads the folder.
        $missingPaths = array_values(array_filter($missingPaths, fn(string $path): bool => !$this->leavesToARun($path, $state)));

        $this->retireExcludedPaths($excludedPaths, $state);
        $state->noteFoundMissing($missingPaths);

        if ($behindUnreadable !== []) {
            // This logs at warning rather than debug, because the run is about to report
            // success over a library it only partly saw, and this count says how much of it was
            // left standing rather than reconciled away. Rows kept only below linked folders an
            // earlier scan warned about are counted at info, because the link's own line said it.
            $alreadyReported = array_filter(
                $behindUnreadable,
                static fn(string $path): bool => self::isBeneathAny($path, $reportedLinks),
            );
            $this->logger->log(count($alreadyReported) === count($behindUnreadable) ? LogLevel::Info : LogLevel::Warning, sprintf(
                'Kept %s under a folder this scan could not read.'
                . ' Unreadable is not deleted, so nothing beneath it was marked missing.',
                CountFormatter::withNoun(count($behindUnreadable), 'indexed file', 'indexed files'),
            ), LogChannel::LIBRARY_SCAN);
        }

        if (!empty($falsePositives)) {
            $this->logger->info('Files still present on disk are kept in the index.', LogChannel::LIBRARY_SCAN);
            $this->logger->debug('Files kept outside the scan scope: ' . count($falsePositives), LogChannel::LIBRARY_SCAN);
            foreach ($falsePositives as $fp) {
                $this->logger->debug('Skipped (still exists): ' . $fp, LogChannel::LIBRARY_SCAN);
            }
        }

        if (!empty($missingPaths)) {
            $this->logger->verbose('Missing files to soft-delete: ' . count($missingPaths), LogChannel::LIBRARY_SCAN);
            foreach ($missingPaths as $mp) {
                $this->logger->debug('Missing: ' . $mp, LogChannel::LIBRARY_SCAN);
            }
        }

        // The proportional stop. Everything above rules out a shape it can recognize: a root
        // that is absent, one that is empty while the ledger says otherwise, a directory that
        // would not open, a file that is still there. What is left is the reconcile being right
        // about every path it was given while the paths themselves are wrong, after a path
        // mapping moved, a parent was renamed by case, or a mount came back at a different
        // point. None of those look like a fault from here. They look like a library that
        // vanished, which is also what a library that vanished looks like.
        //
        // The last question is therefore not what happened but how much of the library it would
        // take. Past the limit this stops, having written nothing, and says the number. An
        // automatic scan is asked it together with the automatic scans before it.

        // A run that named no folder cleans up where its walk found a file. A folder whose every
        // file it just hid has none, and neither has one that is gone with its files.
        $purgeDirectories = $libraryWide
            ? array_values(array_unique([...$cleanupDirectories, ...array_map(dirname(...), [...$excludedPaths, ...$missingPaths])]))
            : $cleanupDirectories;
        $read = $this->readingOf($start, $walkBegan, $readsEveryLibrary ? null : $cleanupDirectories, [...$unreadableDirectories, ...$lostRoots], $libraries);
        $unmeasured = null;
        $unsettled = null;
        $judgedAgain = 0;
        do {
            $judgment = null;
            if ($missingPaths !== [] && $this->missingFilesGuard->isEnabled()) {
                $judged = $this->missingFilesGuard->judge($missingPaths, $start);
                if ($judged->isFailure()) {
                    $this->refuseUnmeasuredMissing($state, count($missingPaths), $judged->getMessage());

                    return;
                }
                $judgment = $judged->getValue();
                // Other scans that keep marking files as this one is judged leave its sum
                // unsettled, and a sum that cannot be settled does not pass.
                $refused = match (true) {
                    $judgment->assessment->trips() => $judgment->assessment,
                    $judgedAgain >= SettingsRegistry::BULK_DELETE_GUARD_REJUDGES => $unsettled,
                    default => null,
                };
                if ($refused instanceof BulkDeletionAssessment) {
                    $this->refuseMissing($state, $refused, $start, self::refusedFolders(
                        $missingPaths,
                        $readsEveryLibrary ? [] : [...$cleanupDirectories, ...$cleanupFiles],
                        $libraries,
                    ), self::outermost(array_values([...$unreadableDirectories, ...$lostRoots])));

                    return;
                }
            }

            // The soft-delete and the scoped regenerable purge run a piece of folders at a time, each
            // transaction a few pieces, with the lock free between two of them. Both are uncounted
            // and the purge walks the cleanup scope, so the line names the step rather than sitting
            // on the last confirmation count.
            $this->progress->writeNextLine();
            $this->progress->note('cleaning up removed files');

            $marked = $this->markedInTurns->markAndPurge($missingPaths, $purgeDirectories, $cleanupFiles, function () use ($missingPaths, $judgment, $start, $read, &$unmeasured, &$unsettled): Result {
                $unmeasured = null;
                $unsettled = null;
                if ($judgment !== null) {
                    $now = $this->missingFilesGuard->withMarkedSince($judgment, $start);
                    if ($now->isFailure()) {
                        $unmeasured = $now->getMessage();

                        return $now;
                    }
                    if ($now->getValue()->trips()) {
                        $unsettled = $now->getValue();

                        return Result::successWithString('', 'The scan judges its gone files again.', LogLevel::Debug);
                    }
                }
                $markedAt = $this->missingFilesGuard->beginMarking($start, count($missingPaths), $judgment, $read);
                $this->resultHandler->log($markedAt, __METHOD__);

                return $markedAt;
            });
            $judgedAgain++;
        } while ($unsettled !== null);
        if (is_string($unmeasured)) {
            $this->refuseUnmeasuredMissing($state, count($missingPaths), $unmeasured);

            return;
        }
        $this->resultHandler->log($marked, __METHOD__);
        if ($marked->isFailure() || $marked->getValue() === null) {
            return;
        }
        $state->addMissing($marked->getValue()->rows);

        foreach ($marked->getValue()->paths as $missingPath) {
            // These are not entered in the changed-title ledger. A title that only lost files
            // needs no fresh remote metadata, because its own fields are unchanged and the
            // vanished rows' regenerable data was purged above. Adding it would cost a
            // title-path resolve per missing file, which is thousands on a big cleanup, and
            // would widen the Plex scope to buy nothing. The path is kept for the media servers,
            // which are sent a library scan of the title folder it was in, found from the path
            // alone at the scan's end.
            $missingMediaFileId = $state->getMissingMediaFileId($missingPath);
            if ($missingMediaFileId > 0) {
                $state->noteMarkedMissing($missingMediaFileId, $missingPath);
                $this->rowUpdatePublisher->publishFileRemoved($missingMediaFileId, dirname($missingPath));
            }
        }

        // Individual unsets preserve a large PHP array's allocated hash table. The missing-path
        // index has no consumers once the removal events have published.
        $state->clearMissingPaths();

        // Every note above describes work that is over, and a note is sticky because advance()
        // carries the last detail forward. Leaving one set would hand the next phase a line
        // about vanished files.
        $this->progress->note('');

        $this->countTitlesEmptiedByMoves($state);
        $this->countTitlesLeftWithoutFiles($state);

        $this->logger->verbose(sprintf(
            'Scan write phases completed. Total=%s FastPath=%d SlowPath=%d New=%d Renamed=%d Moved=%d Relinked=%d Changed=%d Missing=%d',
            CountFormatter::format($state->stats()->getTotalScanned()),
            $state->stats()->getFastPathHits(),
            $state->stats()->getSlowPathChecks(),
            $state->stats()->getNewFiles(),
            $state->stats()->getRenamed(),
            $state->stats()->getMoved(),
            $state->stats()->getRelinked(),
            $state->stats()->getChanged(),
            $state->stats()->getMissing(),
        ), LogChannel::LIBRARY_SCAN);
    }

    /**
     * Counts the titles this run's moves left holding nothing, for the closing sentence.
     *
     * It asks only about the titles the run's own relocated rows belonged to, not about the
     * library. A standing count would be reported by every scan forever, which turns the one
     * sentence a user reads into noise, and what is worth saying is what this run just did.
     *
     * Two bounded queries, and only when the run relocated something. A scan that moved
     * nothing, which is almost every scan, pays neither.
     *
     * Nothing is removed here. Identity is durable and the user asked for the files to move,
     * not for the names to go, so this counts and says so. The removal is the confirmed action
     * in {@see \App\Library\Cleanup\LibraryDataPurger::purgeTitlesEmptiedByMoves()}.
     */
    private function countTitlesEmptiedByMoves(ScanState $state): void
    {
        $titleIds = $state->getLeftTitleIds();
        if ($titleIds === []) {
            return;
        }

        // A title can keep the rows of a file that was renamed before, or hold no row at all now.
        $emptied = $this->mediaIdentityPurgeRepository->countTitlesEmptiedByMoves($titleIds)->log($this->resultHandler, __METHOD__);
        $bare = $this->mediaIdentityPurgeRepository->collectTitleIdsWithoutFileRowsAmong($titleIds)->log($this->resultHandler, __METHOD__);
        if ($emptied->isFailure() || $bare->isFailure()) {
            return;
        }

        $state->recordTitlesEmptiedByMoves($emptied->getValue() + count($bare->getValue()));
    }

    /**
     * Counts the titles this run's relinks left with no file row at all, for the closing
     * sentence, which says where a person removes them.
     *
     * Like the count above it asks only about the titles the run's own relinks left, and a
     * scan that relinked nothing pays no query. Nothing is removed here, because identity is
     * durable, and Remove Empty Titles is the confirmed action that takes them.
     */
    private function countTitlesLeftWithoutFiles(ScanState $state): void
    {
        $left = $state->getTitlesLeftByRelinks();
        if ($left === []) {
            return;
        }
        $titles = $this->mediaIdentityPurgeRepository->collectTitleIdsWithoutFileRowsAmong($left);
        $this->resultHandler->log($titles, __METHOD__);
        if ($titles->isFailure()) {
            return;
        }

        $state->recordTitlesLeftWithoutFiles(count($titles->getValue()));
    }

    /**
     * Hides rows a Tier-A rule now covers, and says so where it will be noticed.
     *
     * It logs at info and with a count, because this is the one moment the feature changes
     * something a user did not ask for file by file: they typed an extension into a settings
     * field, and 4,000 rows left the library. The line names the reversal, so the task log
     * carries the answer next to the event itself.
     *
     * The regenerable `mediainfo_*` and `mediamanager_files` rows for these files are purged by the
     * scoped cleanup that runs for genuinely missing files, because those tables are regenerable
     * and a restore re-derives them.
     *
     * @param list<string> $excludedPaths
     */
    private function retireExcludedPaths(array $excludedPaths, ScanState $state): void
    {
        if ($excludedPaths === []) {
            return;
        }

        foreach ($excludedPaths as $path) {
            $this->logger->debug('Retiring indexed file covered by an exclusion rule: ' . LogText::path($path), LogChannel::LIBRARY_SCAN);
        }

        $retired = $this->mediaWriteTransaction->run(fn(): Result => $this->liveFileSnapshotRepository->markMissingLivePathsDeleted(
            $excludedPaths,
            DbClock::now(),
            DeleteReason::EXCLUDED,
        ));
        if ($retired === null) {
            return;
        }
        $this->resultHandler->log($retired, __METHOD__);
        if ($retired->isFailure()) {
            return;
        }
        $retiredCount = $retired->getValue();

        $this->logger->info(sprintf(
            'Hid %s now covered by a library exclusion rule or by a folder no scan'
            . ' reads, such as a NAS recycle bin. They are soft-deleted (reason "excluded"), not purged,'
            . ' and a rescan restores those whose rule is removed.',
            CountFormatter::withNoun($retiredCount, 'already-indexed file', 'already-indexed files'),
        ), LogChannel::LIBRARY_SCAN);
    }

    /**
     * Finds or creates the media_item_id for an already-parsed file. The relink paths that
     * insert no new row use it. Title resolution and the episode-aware item rules live in
     * {@see MediaItemIdentityResolver}, and the insert paths reach the same rules through
     * {@see LiveFileRegistrar::insertNewFileRow()}. A file with a line of its own, whose row is
     * `$ownFileId`, goes on with it.
     *
     * @param list<int> $entryNumbers
     * @param list<int> $absoluteNumbers
     */
    private function resolveItemIdentity(
        string        $filePath,
        string        $titlePath,
        TitleMetadata $titleMetadata,
        ?MediaKind    $mediaKind,
        ?int          $volumeNumber,
        array         $entryNumbers,
        string        $now,
        ScanState     $state,
        string        $fileExtension = '',
        array         $absoluteNumbers = [],
        ?int          $ownFileId = null,
    ): ?int {
        $title = $this->resolveTitle(
            $titlePath,
            $titleMetadata,
            $now,
            $state,
            $this->titleMakingFileRule->makesTitle($mediaKind, $fileExtension, $filePath, $titlePath),
        );
        if ($title->withheld) {
            return null;
        }

        return $this->mediaItemIdentityResolver->resolveItemIdForEntries(
            $title->id,
            $mediaKind,
            $volumeNumber,
            $entryNumbers,
            $now,
            $fileExtension,
            $absoluteNumbers,
            $filePath,
            $titlePath,
            $ownFileId,
        );
    }

    /**
     * Finds or creates the media_title_id for a title_path, using the per-scan cache so the
     * same title is not re-queried for every file under it.
     *
     * Only an existing title id is cached, because a title created here lives inside the
     * caller's write transaction and would become a dangling cache entry if that transaction
     * rolled back. A later file re-queries once, finds the committed row and caches it from
     * there. A title created here takes the files without a title waiting in its folder.
     */
    private function resolveTitle(
        string        $titlePath,
        TitleMetadata $titleMetadata,
        string        $now,
        ScanState     $state,
        bool          $mayCreate,
    ): TitleResolution {
        $cachedTitleId = $state->getCachedTitleId($titlePath);
        if ($cachedTitleId !== null) {
            return new TitleResolution($cachedTitleId, true);
        }

        $resolution = $this->mediaItemIdentityResolver->resolveTitleId($titlePath, $titleMetadata, $now, $mayCreate);
        $this->cacheTitleIfCommitted($titlePath, $resolution, $state);
        if ($resolution->isNew()) {
            $adopted = $this->untitledFileAdopter->adopt($resolution->id, $titlePath, $now);
            $this->resultHandler->log($adopted, __METHOD__);
            if ($adopted->isSuccess()) {
                $this->publishAdoptedFiles($adopted->getValue());
            }
        }

        return $resolution;
    }

    /**
     * Caches a resolved title id for the rest of the scan, and only when it already existed,
     * never a title freshly created inside a write transaction that is still open and may roll
     * back.
     */
    private function cacheTitleIfCommitted(string $titlePath, RegisteredFileRow|TitleResolution $title, ScanState $state): void
    {
        [$id, $existedBefore] = $title instanceof RegisteredFileRow
            ? [$title->titleId, $title->titleExistedBefore]
            : [$title->id, $title->existedBefore];

        if ($existedBefore) {
            $state->rememberTitleId($titlePath, $id);
        }
    }

    /**
     * Re-resolves the identity of a file revived from a soft-deleted state and relinks it, when
     * its media_item_id is NULL after an earlier Tier-2 library or path-deletion purge, or when a
     * newer file that continued its line took the line to another title meanwhile. The title of a
     * link that a plain 'missing' revive leaves follows to the file's title folder first by
     * {@see ReturnedTitle}, and a link to the title of that folder is left alone.
     *
     * It answers false only for a row left without a title, which a file that makes no title
     * keeps while no title holds its folder.
     */
    private function relinkRestoredFileIfNeeded(
        string        $filePath,
        int           $restoredId,
        ScanState     $state,
    ): bool {
        // A row the database did not answer about keeps its link, and the failure is logged.
        $read = $this->mediaFileRepository->findFileById($restoredId)->log($this->resultHandler, __METHOD__);
        $fileRow = $read->isFailure() ? null : $read->getValue();
        if ($fileRow === null) {
            return true;
        }

        $titlePath = $this->scanTitlePathCache->resolve($filePath);
        if ($fileRow->mediaItemId > 0 && $state->claimReturnedTitlePath($titlePath)) {
            $this->returnedTitle?->follow($fileRow->mediaItemId, $titlePath);
        }
        $held = $this->mediaItemIdentityResolver->titlePathOfItem($fileRow->mediaItemId)->log($this->resultHandler, __METHOD__);
        if ($held->isFailure() || ($fileRow->mediaItemId > 0 && $held->getValue() === $titlePath)) {
            return true; // Already linked.
        }

        $this->logger->debug(sprintf(
            'Restored file has no item in its title. Re-resolving identity for: %s (id=%d)',
            LogText::name(basename($filePath)),
            $restoredId,
        ), LogChannel::LIBRARY_SCAN);

        // The restore path mints identity too, and it is the one that does not pass through
        // processFile()'s slow-path guard, because the classifier has already un-deleted the row
        // by the time this is reached and a restored file returns before the dispatch below.
        // Left unguarded, a library that stopped matching would file every file it restores
        // under the same nameless title.
        //
        // The row keeps the NULL media_item_id it has, which is the recoverable state the guard
        // exists to preserve, rather than being linked to an identity that would have to be
        // untangled later.
        if ($titlePath === '') {
            $this->refuseUnownedFile($filePath, $state, 'leaving the restored row unlinked');
            return true;
        }

        $titleMetadata = $this->titleMetadataParser->parse($titlePath, $filePath);
        $mediaKind = $this->mediaTypeClassifier->getMediaKind($filePath);
        $entries = $this->mediaKindEntryParsers->parse($mediaKind, $filePath);

        $now = DbClock::now();
        $mediaItemId = $this->resolveItemIdentity(
            $filePath,
            $titlePath,
            $titleMetadata,
            $mediaKind,
            $entries->volumeNumber,
            $entries->entryNumbers,
            $now,
            $state,
            FileExtension::of($filePath),
            $entries->absoluteNumbers,
            $fileRow->mediaItemId > 0 ? $restoredId : null,
        );

        if ($mediaItemId === null) {
            $this->logger->verbose('Restored file stays without a title: ' . LogText::path($filePath), LogChannel::LIBRARY_SCAN);
            return false;
        }

        $relinkResult = $mediaItemId === $fileRow->mediaItemId ? Result::success('', LogLevel::Debug) : $this->mediaFileLifecycleRepository->relinkMediaFileItem($restoredId, $mediaItemId);
        if ($relinkResult->isFailure()) {
            $this->logger->warning(sprintf(
                'Failed to relink restored file %d → media_item %d: %s',
                $restoredId,
                $mediaItemId,
                $relinkResult->getMessage(),
            ), LogChannel::LIBRARY_SCAN);

            return true;
        }

        $this->logger->verbose('Restored file linked to its media entry: ' . LogText::path($filePath), LogChannel::LIBRARY_SCAN);
        return true;
    }

    /**
     * The scope the regenerable-data cleanup and the mediainfo gap-fill run against. It is the
     * configured scope when there is one, and otherwise the distinct parent directories of
     * everything the walk found.
     *
     * The derived form is accumulated during the walk rather than recomputed from a file list,
     * because with slicing no single list of every scanned file exists, which is the point of
     * slicing. The result is the same either way, the same distinct dirnames.
     *
     * @param array<int, string> $normalizedDirectories
     * @param array<int, string> $normalizedFiles
     * @param list<string> $walkedDirectories Non-empty only when the scope was unconfigured.
     * @return array{0:array<int, string>,1:array<int, string>}
     */
    private function resolveCleanupScope(
        array $normalizedDirectories,
        array $normalizedFiles,
        array $walkedDirectories,
    ): array {
        if ($normalizedDirectories === [] && $normalizedFiles === []) {
            return [array_values(array_unique($walkedDirectories)), []];
        }

        return [$normalizedDirectories, $normalizedFiles];
    }
}
