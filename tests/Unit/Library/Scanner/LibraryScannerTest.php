<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Core\Files\OrphanedOutputTempSweeper;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\RegenerableFileDataCleaner;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Factories\EpisodeParserFactory;
use App\Library\Factories\LibraryOptionsFactory;
use App\Library\Files\LiveFileSnapshotRepository;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRemovalRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\FilePlace;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\MediaItemIdentityResolver;
use App\Library\Identity\MusicTagIdentityRefiner;
use App\Library\Identity\PeopleCreditRouter;
use App\Library\Merge\MetadataMergeService;
use App\Library\Models\MediaFile;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\EdgeHashProcessor;
use App\Library\Scanner\EdgeHashReader;
use App\Library\Scanner\EpisodeParser;
use App\Library\Scanner\FileChangeClassifier;
use App\Library\Scanner\FileSearch;
use App\Library\Scanner\FilmFileRoleParser;
use App\Library\Scanner\LibraryScanner;
use App\Library\Scanner\LiveFileSnapshot;
use App\Library\Scanner\LiveFileSnapshotBuilder;
use App\Library\Scanner\MediaKindEntryParsers;
use App\Library\Scanner\RowUpdatePublisher;
use App\Library\Scanner\ScanEnrichmentRunner;
use App\Library\Scanner\ScannedFilePipeline;
use App\Library\Scanner\ScanScopeNormalizer;
use App\Library\Scanner\ScanTitlePathCache;
use App\Library\Scanner\SeriesEntryParser;
use App\Library\Scanner\TitleMetadataParser;
use App\Library\Services\LiveFileRegistrar;
use App\Library\ValueObjects\EpisodeParseResult;
use App\Library\ValueObjects\LibraryScanOptions;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\TitleMetadata;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaManager\MediaManagerSyncStats;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FileLookup;
use Tests\Support\Files\FileRowLookup;
use Tests\Support\Library\BuildsTitleMakingFileRules;
use Tests\Support\Scanner\BuildsMissingFilesGuards;
use Tests\Support\Scanner\BuildsScanProgressReporterFactories;
use Tests\Support\Scanner\ForwardingMediaManagerScanSync;
use Tests\Support\Scanner\ForwardingMediaServerSync;
use Tests\Support\Scanner\JellyfinFamilyScanCalls;
use Tests\Support\Scanner\MediaManagerScanCalls;
use Tests\Support\Scanner\PlexScanCalls;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Temp\CreatesTemporaryDirectories;

#[AllowMockObjectsWithoutExpectations]
final class LibraryScannerTest extends TestCase
{
    use BuildsTitleMakingFileRules;

    use BuildsMissingFilesGuards;
    use BuildsScanProgressReporterFactories;
    use CreatesTemporaryDirectories;

    private string $tempDir;
    /** @var \PHPUnit\Framework\MockObject\MockObject&RegenerableFileDataCleaner */
    private RegenerableFileDataCleaner $regenerableCleaner;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('library-scanner');
        $this->regenerableCleaner = $this->createMock(RegenerableFileDataCleaner::class);
    }

    /**
     * Builds a live snapshot whose entries never satisfy the fast path (size and
     * mtime are sentinel -1), so every scanned file falls to the slow path. The
     * in-memory equivalent of the old `hasLiveExactPathSizeMtime() is false` mock.
     * The map value seeds each path's media_file_id for missing-file detection.
     *
     * @param array<string, int|bool> $pathToId file_path => media_file_id
     */
    private function slowPathSnapshot(array $pathToId): LiveFileSnapshot
    {
        $builder = new LiveFileSnapshotBuilder();
        foreach ($pathToId as $path => $id) {
            $builder->add((string) $path, (int) $id, -1, -1, null);
        }
        return $builder->build();
    }

    /**
     * Builds a live snapshot containing a single unchanged file. Matching size,
     * mtime and title_path. So it is classified as a fast-path hit.  The
     * in-memory equivalent of the old `hasLiveExactPathSizeMtime() is true` mock.
     */
    /**
     * A scan of the library root and of one title folder inside it that is gone, which held a
     * file the database indexed when `$heldAFile` is true, and its stats.
     */
    private function scanWithADeletedFolder(bool $heldAFile): \App\Library\Models\ScanStats
    {
        $filePath = $this->tempDir . '/Anne with an E (2017) - S01E01 - Episode.txt';
        file_put_contents($filePath, 'unchanged');
        $fileSize = filesize($filePath);
        $fileMtime = filemtime($filePath);
        self::assertNotFalse($fileSize);
        self::assertNotFalse($fileMtime);

        // The library root is on disk, this machine can read the storage, and one title
        // folder inside it is not. That pairing is the whole disambiguator.
        $deleted = $this->tempDir . '/Second Time is a Charm (2019)';
        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('getDirectories')->willReturn([$this->tempDir, $deleted]);
        $runOptions->method('getFiles')->willReturn([]);

        $registry = self::createStub(\App\Config\Registry\LibraryRegistry::class);
        $configured = [
            new \App\Config\Model\Library('lib', 'Series', '', [
                new \App\Config\Model\LibraryPath($this->tempDir, 'series', 1, null, false),
            ]),
        ];
        $registry->method('getLibraries')->willReturn($configured);
        $registry->method('getLibrariesAndWorkFolders')->willReturn($configured);

        $logger = self::createStub(LoggerInterface::class);
        $fileSearch = self::createStub(FileSearch::class);
        $optionsFactory = self::createStub(LibraryOptionsFactory::class);
        $episodeParserFactory = self::createStub(EpisodeParserFactory::class);
        $mediaRepository = self::createStub(MediaFileRepository::class);
        // No live row lists a path, as a new file's insert first asks.
        $mediaRepository->method('liveRowOfPath')->willReturn(FileRowLookup::found(null));
        $mediaRepository->method('findReplacedFileByEdgeHashAndSize')->willReturn(Result::success());
        $mediaLifecycleRepository = self::createStub(MediaFileLifecycleRepository::class);
        $mediaRemovalRepository = self::createStub(MediaFileRemovalRepository::class);
        $liveFileSnapshotRepository = self::createStub(LiveFileSnapshotRepository::class);
        $liveFileSnapshotRepository->method('missingButReplaced')->willReturn(\App\Core\Models\Result::successWithArray([]));
        $mediaWriteTransaction = self::createStub(MediaWriteTransaction::class);
        $edgeHashProcessor = self::edgeHashes();
        $scanTitlePathCache = self::createStub(ScanTitlePathCache::class);
        $mediainfoRepository = self::createStub(MediaInfoRepository::class);
        $classifier = new FileChangeClassifier($logger, $mediaRepository, $mediaLifecycleRepository, $edgeHashProcessor, $scanTitlePathCache, new ResultHandler($logger), new \App\Library\Scanner\DirectoryNameIndex(), self::titleMakingFileRule());

        $optionsFactory->method('create')
            ->willReturn(new LibraryScanOptions('/S(?P<season>\d{2})E(?P<start>\d{2})/i'));
        $episodeParserFactory->method('create')->willReturn(self::createStub(EpisodeParser::class));
        $fileSearch->method('search');
        $fileSearch->method('searchScope');
        $fileSearch->method('getFiles')->willReturn([$filePath]);
        $scanTitlePathCache->method('resolve')->willReturn($this->tempDir);
        $snapshot = new LiveFileSnapshotBuilder();
        $snapshot->add($filePath, 1, $fileSize, $fileMtime, $this->tempDir);
        if ($heldAFile) {
            $snapshot->add(PathNormalizer::normalize($deleted) . '/Second Time is a Charm (2019) - S01E01.mkv', 2, 10, $fileMtime, PathNormalizer::normalize($deleted));
        }
        $liveFileSnapshotRepository->method('getLiveFileSnapshotForScope')->willReturn($snapshot->build());
        $mediaRemovalRepository->method('dedupeDuplicateLivePathsInScope')
            ->willReturn(\App\Core\Models\Result::successWithArray(['count' => 0, 'purged_ids' => []]));
        $mediaWriteTransaction->method('run')
            ->willReturnCallback(static fn(callable $operation) => $operation());
        $liveFileSnapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->regenerableCleaner->method('purgeByScope')
            ->willReturn(Result::successWithArray(['mediainfo' => 0, 'mediamanager' => 0]));
        $mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([]);

        $scanner = $this->assembleScanner(
            $runOptions,
            $logger,
            $fileSearch,
            self::createStub(MediaTypeClassifier::class),
            self::createStub(TitlePathResolver::class),
            $optionsFactory,
            $episodeParserFactory,
            $mediaRepository,
            $mediaLifecycleRepository,
            $mediaRemovalRepository,
            self::createStub(MediaIdentityRepository::class),
            $liveFileSnapshotRepository,
            $mediaWriteTransaction,
            $scanTitlePathCache,
            self::createStub(TitleMetadataParser::class),
            self::createStub(MediaManagerScanCalls::class),
            $mediainfoRepository,
            self::createStub(MediaInfoService::class),
            $this->regenerableCleaner,
            $classifier,
            plexSyncService: self::createStub(PlexScanCalls::class),
            libraryRegistry: $registry,
        );

        $statsResult = $scanner->scan(ScanGates::scan());

        self::assertTrue($statsResult->isSuccess(), 'a deleted folder is work to do, not a failure: ' . $statsResult->getMessage());
        $stats = $statsResult->getValue();
        self::assertInstanceOf(\App\Library\Models\ScanStats::class, $stats);

        return $stats;
    }

    private function fastPathSnapshot(string $path, int $id, int $size, int $mtime, string $titlePath): LiveFileSnapshot
    {
        $builder = new LiveFileSnapshotBuilder();
        $builder->add($path, $id, $size, $mtime, $titlePath);
        return $builder->build();
    }

    /** The edge hash every file of these tests reads as. */
    private const string EDGE_HASH = 'sixteen-byte-sig';

    private static function edgeHashes(): EdgeHashProcessor&Stub
    {
        $processor = self::createStub(EdgeHashProcessor::class);
        $processor->method('calculate')->willReturn(Result::successWithString(self::EDGE_HASH));

        return $processor;
    }

    /**
     * Builds a LibraryScanner wired with the *real* collaborators ({@see
     * ScannedFilePipeline} + {@see ScanEnrichmentRunner}, each in turn holding the real
     * {@see MediaItemIdentityResolver} + {@see LiveFileRegistrar}) constructed from the
     * same mocks, so expectations set on $mediaIdentityRepository / $mediaRepository /
     * etc. still hold. The scanner now reaches the reconcile and enrichment logic through
     * those collaborators instead of its own inlined methods. The argument list mirrors
     * the scanner's former constructor so existing call sites are unchanged. The
     * registrar's EdgeHashProcessor is a throwaway: the scanner never calls
     * register()/computeEdgeHash (edge hashes come from the classifier onto the
     * ScannedFile), so it is never exercised here.
     */
    private function assembleScanner(
        RunOptions                 $runOptions,
        LoggerInterface            $logger,
        FileSearch                 $fileSearch,
        MediaTypeClassifier        $mediaTypeClassifier,
        TitlePathResolver          $titlePathResolver,
        LibraryOptionsFactory $optionsFactory,
        EpisodeParserFactory       $episodeParserFactory,
        // A doubled repository, which every caller already hands in, because the factory
        // answers two reads on it below and a bare MediaFileRepository has no method().
        MediaFileRepository&Stub   $mediaRepository,
        MediaFileLifecycleRepository&Stub $mediaLifecycleRepository,
        MediaFileRemovalRepository&Stub $mediaRemovalRepository,
        MediaIdentityRepository&Stub $mediaIdentityRepository,
        LiveFileSnapshotRepository $liveFileSnapshotRepository,
        MediaWriteTransaction      $mediaWriteTransaction,
        ScanTitlePathCache          $scanTitlePathCache,
        TitleMetadataParser        $titleMetadataParser,
        MediaManagerScanCalls         $servarrSyncService,
        MediaInfoRepository        $mediainfoRepository,
        MediaInfoService           $mediainfoService,
        RegenerableFileDataCleaner $regenerableCleaner,
        FileChangeClassifier       $classifier,
        ?RowUpdatePublisher        $rowUpdatePublisher = null,
        ?PlexScanCalls           $plexSyncService = null,
        ?JellyfinFamilyScanCalls       $jellyfinSyncService = null,
        // Only the deleted-folder tests need a real one: the resolver asks it whether a
        // configured library path owns a missing directory, and a bare mock owns nothing,
        // so every other test keeps the plain "missing means unavailable" behavior.
        ?\App\Config\Registry\LibraryRegistry $libraryRegistry = null,
        // The record of files a scan could not stat. The default calls every such file news.
        ?\App\Library\Scanner\UnreadableFileRecord $unreadableFiles = null,
        // The pairs a copy then a delete left. The default records none.
        ?\App\Library\Identity\TitleMerges $titleMerges = null,
        // The statistics refresher. The default finds no table outgrown.
        ?\App\Core\Database\PlannerStatisticsRefresher $plannerStatisticsRefresher = null,
        // The title reads Read Missing MediaInfo owed the next scan. The default has none.
        ?\App\Library\Scanner\ScanOwedTitleReads $owedTitleReads = null,
    ): LibraryScanner {
        // One instance, so the episode parser factory is asked once whichever path reads a name.
        $entryParsers = new MediaKindEntryParsers(new SeriesEntryParser(
            $episodeParserFactory,
            $optionsFactory,
            self::createStub(\App\Config\Registry\LibraryRegistry::class),
            self::createStub(\App\Library\Paths\TitlePathResolver::class),
            $logger,
        ));
        $resolver = new MediaItemIdentityResolver(
            $mediaIdentityRepository,
            $mediaTypeClassifier,
            $entryParsers,
            new FilmFileRoleParser(),
            new \App\Library\Identity\FilmPartStacks($mediaIdentityRepository, new FilmFileRoleParser(), new \App\Library\Scanner\MediaPartParser(), new \App\Library\Identity\PartsReadAgain($mediaIdentityRepository, new \App\Library\Scanner\MediaPartParser(), $logger), $logger),
            new \App\Library\Identity\EntryPartStacks($mediaIdentityRepository, new \App\Library\Scanner\MediaPartParser(), new \App\Library\Identity\PartsReadAgain($mediaIdentityRepository, new \App\Library\Scanner\MediaPartParser(), $logger), $logger),
            $logger,
        );
        $registrar = new LiveFileRegistrar(
            $mediaRepository,
            $mediaLifecycleRepository,
            $resolver,
            $titleMetadataParser,
            new EdgeHashReader(self::edgeHashes(), new ResultHandler($logger)),
            $mediaWriteTransaction,
            $logger,
            new ResultHandler($logger),
            self::titleMakingFileRule(),
            self::idleUntitledFileAdopter(),
        );

        // The closing sentence's emptied-title count asks these two after a run that
        // relocated something. A doubled repository cannot invent a Result, which is final, so
        // both are answered here as "no title was emptied", which is what these tests measure.
        $mediaIdentityPurgeRepository = self::createStub(\App\Library\Identity\MediaIdentityPurgeRepository::class);
        $mediaIdentityPurgeRepository->method('countTitlesEmptiedByMoves')->willReturn(Result::successWithInt(0));

        if ($unreadableFiles === null) {
            $unreadableFiles = self::createStub(\App\Library\Scanner\UnreadableFileRecord::class);
            $unreadableFiles->method('remember')->willReturn(Result::successWithBool(true));
            $unreadableFiles->method('forgetUnreported')->willReturn(Result::successWithInt(0));
        }

        $pipeline = new ScannedFilePipeline(
            $logger,
            $fileSearch,
            $mediaTypeClassifier,
            $mediaRepository,
            $mediaLifecycleRepository,
            $mediaRemovalRepository,
            $resolver,
            $liveFileSnapshotRepository,
            $mediaWriteTransaction,
            $scanTitlePathCache,
            $titleMetadataParser,
            $mediainfoRepository,
            $regenerableCleaner,
            $registrar,
            $classifier,
            $unreadableFiles,
            self::followedLinkRecordStub(),
            self::createStub(\App\Config\Registry\LibraryRegistry::class),
            $entryParsers,
            new \App\Library\Scanner\ScanSlicePlanner($liveFileSnapshotRepository, $logger, self::createStub(\App\Config\Registry\LibraryRegistry::class)),
            self::buildScanProgressReporterFactory(StubConnectionRegistry::allScanProviders()->providers(), $logger),
            self::createStub(ScanExclusionPolicyFactory::class),
            self::createStub(OrphanedOutputTempSweeper::class),
            // 100 is the documented off switch. This suite is about phase orchestration,
            // and a guard that could stop the reconcile would be a second reason for a
            // count to be zero in tests written before it existed.
            self::missingFilesGuardAt(100, self::createStub(MediaFileScopeRepository::class)),
            new \App\Library\Scanner\DirectoryNameIndex(),
            $mediaIdentityRepository,
            $mediaIdentityPurgeRepository,
            self::titleFolderEvidenceStub(),
            new \App\Core\Utils\ResultHandler($logger),
            new \Tests\Support\MediaInfo\RecordingMediaInfoHistory(),
            \Tests\Support\Files\InMemoryMountPointRecord::noShares(self::createStub(MediaFileScopeRepository::class)),
            self::createStub(\App\MediaManager\MediaManagerOwedReads::class),
            self::createStub(\App\MediaServer\Sync\MediaServerLibraryFills::class),
            self::createStub(\App\Library\Identity\MovedTitleClaims::class),
            new \App\Library\Scanner\EdgeHashFillPassFactory(
                new \App\Library\Scanner\EdgeHashFiller(self::edgeHashes(), $mediaLifecycleRepository, new ResultHandler($logger)),
                new \App\Core\Utils\SystemMonotonicClock(),
            ),
            self::titleMakingFileRule(),
            self::idleUntitledFileAdopter(),
            new \App\Library\Cleanup\MissingFilesMarkedInTurns(
                $mediaWriteTransaction,
                $liveFileSnapshotRepository,
                new \Tests\Support\MediaInfo\RecordingMediaInfoHistory(),
                $regenerableCleaner,
                new \App\Core\Database\WriteLockTurns(new \App\Core\Utils\SystemMonotonicClock()),
                new ResultHandler($logger),
                $logger,
            ),
        );

        $refiner = self::createStub(MusicTagIdentityRefiner::class);
        $refiner->method('refineFiles')->willReturn(Result::successWithInt(0));
        $refiner->method('titleIdsForFiles')->willReturn([]);
        $peopleRouter = self::createStub(PeopleCreditRouter::class);
        $peopleRouter->method('routeForFiles')->willReturn(Result::successWithInt(0));
        $mergeService = self::createStub(MetadataMergeService::class);
        $mergeService->method('mergeAll')->willReturn(Result::successWithInt(0));
        $mergeService->method('mergeTitles')->willReturn(Result::successWithInt(0));
        $enrichment = new ScanEnrichmentRunner(
            new \App\Core\Utils\SystemMonotonicClock(),
            $runOptions,
            $logger,
            $titlePathResolver,
            $mediaRepository,
            $scanTitlePathCache,
            $mediainfoRepository,
            $mediainfoService,
            ForwardingMediaManagerScanSync::registry($servarrSyncService),
            new ForwardingMediaServerSync(
                // Plex phase is not exercised by most of these scanner tests; a bare mock's
                // syncScopedForPaths() returns [] so runPlexPhase is a no-op. Tests that
                // assert on the Plex phase pass their own.
                $plexSyncService ?? self::createStub(PlexScanCalls::class),
                // Same rationale for Jellyfin: a bare mock's syncScopedForPaths() returns [],
                // so the media-server phase's Jellyfin half is inert unless a test supplies one.
                $jellyfinSyncService ?? self::createStub(JellyfinFamilyScanCalls::class),
            ),
            $refiner,
            $peopleRouter,
            $mergeService,
            self::createConfiguredStub(\App\Library\TitleTags\ChangedTitleTagQueue::class, [
                'queueChangedTitlePaths' => Result::successWithArray(
                    ['rules' => 0, 'titles' => 0, 'title_ids' => []],
                ),
            ]),
            new ResultHandler($logger),
            self::createConfiguredStub(\App\Library\Identity\MediaIdentityRepository::class, [
                'findTitleIdentitiesByPaths' => Result::successWithArray([]),
                'findTitleIdsUnderPaths' => Result::successWithArray([]),
            ]),
            // Sequential by default: the coordinator is asked and declines, so these
            // scanner tests keep asserting against the phase order they were written for.
            self::createConfiguredStub(\App\Library\Scanner\Parallel\ParallelEnrichmentCoordinator::class, [
                'plan' => \App\Library\Scanner\Parallel\ParallelEnrichmentPlan::sequential('unit test'),
            ]),
            new \App\Core\Logging\TaskLogCapture(),
            self::createConfiguredStub(\App\Library\Merge\ScanOwedMergeRepository::class, [
                'findAbandoned' => Result::successWithArray([]),
                'record' => Result::successWithInt(1),
                'settle' => Result::successWithInt(1),
            ]),
            self::buildScanProgressReporterFactory(StubConnectionRegistry::allScanProviders()->providers(), $logger),
        );

        // The reclaim step asks the identity repository for the ledger's title ids, and Result
        // is final, so a bare double cannot generate a return value and every scan dies on it.
        // An empty map means no changed title resolved, which is what these tests want unless
        // they say otherwise. It is registered here, after the test body, so a test that
        // configures the lookup itself still wins: PHPUnit uses the first matching handler.
        $mediaIdentityRepository->method('findTitleIdentitiesByPaths')->willReturn(Result::successWithArray([]));

        return new LibraryScanner(
            $logger,
            $optionsFactory,
            $scanTitlePathCache,
            $pipeline,
            $enrichment,
            self::buildScanProgressReporterFactory(StubConnectionRegistry::allScanProviders()->providers(), $logger),
            // The scope pre-flight reads the same RunOptions mock these tests already stub,
            // so a test that points getDirectories() at its real $tempDir passes it unchanged.
            new \App\Library\Scanner\ScanScopeResolver(
                $runOptions,
                $libraryRegistry ?? self::createStub(\App\Config\Registry\LibraryRegistry::class),
                $logger,
                // The empty-root rule's ledger half, answering "no rows indexed here" so it
                // never fires: these tests point at real temp directories they filled
                // themselves, and the rule is covered where it belongs, in
                // Tests\Unit\Library\Scanner\ScanScopeResolverTest.
                self::mediaFileRepositoryWithNoIndexedRows(),
                \Tests\Support\Files\InMemoryMountPointRecord::noShares(self::mediaFileRepositoryWithNoIndexedRows()),
            ),
            // Every root answers at once. A root that does not is LibraryRootWaitTest's.
            new \App\Library\Scanner\LibraryRootWait(new \App\Core\Files\PathAnswerWait(new \Tests\Support\Files\HeldPathAnswerProbe(), $logger)),
            // The unreadable-path record: written at the end of a reconcile so Settings  to
            // Status can name a folder the scan could not open long after the run's
            // closing sentence has scrolled away. Mocked here. The record's own behavior
            // is asserted in Tests\Integration\Library\Scanner.
            $this->unreadableScanPaths(),
            // A real one, over the same mocks the pipeline uses, because the order it exists
            // for is the order the walk produces and a stub would assert nothing about it.
            new \App\Library\Scanner\CompanionItemReclaimer(
                $mediaRepository,
                $mediaLifecycleRepository,
                $mediaIdentityRepository,
                $resolver,
                $logger,
                new \Tests\Support\Identity\CueSheetsReadNothing(),
            ),
            new \App\Library\Scanner\ScanPlannerStatistics(
                $plannerStatisticsRefresher ?? self::outgrowsNothing(),
                self::createStub(\App\Config\Cli\RunOptions::class),
                new \App\Core\Utils\ResultHandler($logger),
            ),
            new \App\Core\Utils\ResultHandler($logger),
            $libraryRegistry ?? self::createStub(\App\Config\Registry\LibraryRegistry::class),
            \Tests\Support\Library\InMemoryLibraryFirstScans::none(),
            $titleMerges ?? self::createConfiguredStub(\App\Library\Identity\TitleMerges::class, ['settle' => Result::successWithArray([])]),
            new \App\Library\Scanner\ScanMediaInfoSwitch(self::createConfiguredStub(\App\Config\Config::class, ['settingBool' => true])),
            $rowUpdatePublisher,
            owedTitleReads: $owedTitleReads,
        );
    }

    /** @return \App\Library\Scanner\UnreadableScanPathRepository&Stub */
    private function unreadableScanPaths(): \App\Library\Scanner\UnreadableScanPathRepository
    {
        $repository = self::createStub(\App\Library\Scanner\UnreadableScanPathRepository::class);
        $repository->method('recordScanResult')->willReturn(
            \App\Core\Models\Result::success('recorded.', \App\Core\Models\LogLevel::Debug)
                ->withCategory('UnreadableScanPathRepository'),
        );

        return $repository;
    }

    /**
     * The library scan contract, end-to-end through the real reconcile. Enrichment
     * wiring: a plain scan that finds every file unchanged does no remote work.
     *
     * This is the regression that took `system-library-scan` from ~1 minute to ~50
     * minutes on the reference library. The scan was correct the whole time. `new=0`,
     * nothing to do, but its Servarr and Plex phases were scoped to the scanned
     * *directories* rather than to what the scan changed, so every run re-examined
     * 3,559 titles that could never sync and paid a 500-call Lidarr artist probe to
     * re-learn what the previous run already knew.
     *
     * Asserted at the scanner level rather than on ScanEnrichmentRunner alone because
     * the claim is about the *ledger being empty in the first place*: a fast-path hit
     * must record nothing. See docs/LIBRARY_SCAN_CONTRACT.md.
     */
    public function testPlainScanWithNoChangesDoesNoServarrOrPlexWork(): void
    {
        $filePath = $this->tempDir . '/Anne with an E (2017) - S01E01 - Episode.txt';
        file_put_contents($filePath, 'unchanged');
        $fileSize = filesize($filePath);
        $fileMtime = filemtime($filePath);
        self::assertNotFalse($fileSize);
        self::assertNotFalse($fileMtime);

        $titlePath = $this->tempDir;

        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('getDirectories')->willReturn([$this->tempDir]);
        $runOptions->method('getFiles')->willReturn([]);

        $logger = self::createStub(LoggerInterface::class);
        $fileSearch = self::createStub(FileSearch::class);
        $mediaTypeClassifier = self::createStub(MediaTypeClassifier::class);
        $titlePathResolver = self::createStub(TitlePathResolver::class);
        $optionsFactory = self::createStub(LibraryOptionsFactory::class);
        $episodeParserFactory = self::createStub(EpisodeParserFactory::class);
        $mediaRepository = self::createStub(MediaFileRepository::class);
        // No live row lists a path, as a new file's insert first asks.
        $mediaRepository->method('liveRowOfPath')->willReturn(FileRowLookup::found(null));
        $mediaRepository->method('findReplacedFileByEdgeHashAndSize')->willReturn(Result::success());
        $mediaRepository->method('findFileById')->willReturn(FileLookup::found(null));
        $mediaLifecycleRepository = self::createStub(MediaFileLifecycleRepository::class);
        $mediaRemovalRepository = self::createStub(MediaFileRemovalRepository::class);
        $mediaIdentityRepository = self::createStub(MediaIdentityRepository::class);
        $liveFileSnapshotRepository = self::createStub(LiveFileSnapshotRepository::class);
        $liveFileSnapshotRepository->method('missingButReplaced')->willReturn(\App\Core\Models\Result::successWithArray([]));
        $mediaWriteTransaction = self::createStub(MediaWriteTransaction::class);
        $edgeHashProcessor = self::edgeHashes();
        $scanTitlePathCache = self::createStub(ScanTitlePathCache::class);
        $titleMetadataParser = self::createStub(TitleMetadataParser::class);
        $servarrSyncService = $this->createMock(MediaManagerScanCalls::class);
        $plexSyncService = $this->createMock(PlexScanCalls::class);
        $jellyfinSyncService = self::createStub(JellyfinFamilyScanCalls::class);
        $jellyfinCalls = [];
        $jellyfinSyncService->method('syncScopedForPaths')->willReturnCallback(
            static function (\App\MediaServer\MediaServerService $service, array $paths) use (&$jellyfinCalls): array {
                $jellyfinCalls[] = [$service, $paths];
                return [];
            },
        );
        $mediainfoRepository = self::createStub(MediaInfoRepository::class);
        $mediainfoService = $this->createMock(MediaInfoService::class);
        $episodeParser = self::createStub(EpisodeParser::class);
        $classifier = new FileChangeClassifier($logger, $mediaRepository, $mediaLifecycleRepository, $edgeHashProcessor, $scanTitlePathCache, new ResultHandler($logger), new \App\Library\Scanner\DirectoryNameIndex(), self::titleMakingFileRule());

        $optionsFactory->method('create')
            ->willReturn(new LibraryScanOptions('/S(?P<season>\d{2})E(?P<start>\d{2})/i'));
        $episodeParserFactory->method('create')->willReturn($episodeParser);
        $fileSearch->method('search');
        $fileSearch->method('getFiles')->willReturn([$filePath]);
        // Must agree with the snapshot's title_path, or the classifier reads this as a
        // relink (a real change) rather than the unchanged file the test is about.
        $scanTitlePathCache->method('resolve')->willReturn($titlePath);
        $liveFileSnapshotRepository->method('getLiveFileSnapshotForScope')
            ->willReturn($this->fastPathSnapshot($filePath, 1, $fileSize, $fileMtime, $titlePath));
        $mediaRemovalRepository->method('dedupeDuplicateLivePathsInScope')
            ->willReturn(\App\Core\Models\Result::successWithArray(['count' => 0, 'purged_ids' => []]));
        $mediaWriteTransaction->method('run')
            ->willReturnCallback(static fn(callable $operation) => $operation());
        $liveFileSnapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->regenerableCleaner->method('purgeByScope')
            ->willReturn(Result::successWithArray(['mediainfo' => 0, 'mediamanager' => 0]));
        // No gap: nothing to populate, so nothing enters the ledger from mediainfo either.
        $mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([]);
        $mediainfoService->expects($this->never())->method('populateForMediaFileIds');

        // The contract. Not "fewer calls". None.
        $servarrSyncService->expects($this->never())->method('syncQuick');
        $servarrSyncService->expects($this->never())->method('syncChangedTitles');
        $servarrSyncService->expects($this->never())->method('syncForce');
        $servarrSyncService->expects($this->never())->method('syncForceForDirectories');
        $plexSyncService->expects($this->never())->method('syncScopedForPaths');

        $scanner = $this->assembleScanner(
            $runOptions,
            $logger,
            $fileSearch,
            $mediaTypeClassifier,
            $titlePathResolver,
            $optionsFactory,
            $episodeParserFactory,
            $mediaRepository,
            $mediaLifecycleRepository,
            $mediaRemovalRepository,
            $mediaIdentityRepository,
            $liveFileSnapshotRepository,
            $mediaWriteTransaction,
            $scanTitlePathCache,
            $titleMetadataParser,
            $servarrSyncService,
            $mediainfoRepository,
            $mediainfoService,
            $this->regenerableCleaner,
            $classifier,
            plexSyncService: $plexSyncService,
            jellyfinSyncService: $jellyfinSyncService,
        );

        $ledger = new \ReflectionProperty(LibraryScanner::class, 'lastChangedTitlePaths');
        $ledger->setValue($scanner, ['/previous/scan/title']);

        $statsResult = $scanner->scan(ScanGates::scan());

        self::assertTrue($statsResult->isSuccess(), 'Scan should succeed: ' . $statsResult->getMessage());
        $stats = $statsResult->getValue();
        self::assertInstanceOf(\App\Library\Models\ScanStats::class, $stats);
        self::assertSame(1, $stats->getFastPathHits(), 'the file was unchanged');
        self::assertSame(0, $stats->getNewFiles());
        self::assertSame([[], []], [$scanner->changedTitlePaths(), $jellyfinCalls]);
    }

    /**
     * A title Read Missing MediaInfo changed after the scan that found it is read by the next
     * plain scan over it, from the media managers and the media servers, as a title the scan's
     * own MediaInfo step changed, and the scan ends the debt once it finished.
     */
    public function testAPlainScanReadsTheTitlesReadMissingMediaInfoChangedAndSettlesThem(): void
    {
        $filePath = $this->tempDir . '/Anne with an E (2017) - S01E01 - Episode.txt';
        file_put_contents($filePath, 'unchanged');
        $fileSize = filesize($filePath);
        $fileMtime = filemtime($filePath);
        self::assertNotFalse($fileSize);
        self::assertNotFalse($fileMtime);

        $titlePath = $this->tempDir;

        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('getDirectories')->willReturn([$this->tempDir]);
        $runOptions->method('getFiles')->willReturn([]);

        $logger = self::createStub(LoggerInterface::class);
        $fileSearch = self::createStub(FileSearch::class);
        $mediaTypeClassifier = self::createStub(MediaTypeClassifier::class);
        $titlePathResolver = self::createStub(TitlePathResolver::class);
        $optionsFactory = self::createStub(LibraryOptionsFactory::class);
        $episodeParserFactory = self::createStub(EpisodeParserFactory::class);
        $mediaRepository = self::createStub(MediaFileRepository::class);
        // No live row lists a path, as a new file's insert first asks.
        $mediaRepository->method('liveRowOfPath')->willReturn(FileRowLookup::found(null));
        $mediaRepository->method('findReplacedFileByEdgeHashAndSize')->willReturn(Result::success());
        $mediaRepository->method('findFileById')->willReturn(FileLookup::found(null));
        $mediaLifecycleRepository = self::createStub(MediaFileLifecycleRepository::class);
        $mediaRemovalRepository = self::createStub(MediaFileRemovalRepository::class);
        $mediaIdentityRepository = self::createStub(MediaIdentityRepository::class);
        $liveFileSnapshotRepository = self::createStub(LiveFileSnapshotRepository::class);
        $liveFileSnapshotRepository->method('missingButReplaced')->willReturn(\App\Core\Models\Result::successWithArray([]));
        $mediaWriteTransaction = self::createStub(MediaWriteTransaction::class);
        $edgeHashProcessor = self::edgeHashes();
        $scanTitlePathCache = self::createStub(ScanTitlePathCache::class);
        $titleMetadataParser = self::createStub(TitleMetadataParser::class);
        $servarrSyncService = $this->createMock(MediaManagerScanCalls::class);
        $plexSyncService = $this->createMock(PlexScanCalls::class);
        $jellyfinSyncService = self::createStub(JellyfinFamilyScanCalls::class);
        $jellyfinCalls = [];
        $jellyfinSyncService->method('syncScopedForPaths')->willReturnCallback(
            static function (\App\MediaServer\MediaServerService $service, array $paths) use (&$jellyfinCalls): array {
                $jellyfinCalls[] = [$service, $paths];
                return [];
            },
        );
        $mediainfoRepository = self::createStub(MediaInfoRepository::class);
        $mediainfoService = $this->createMock(MediaInfoService::class);
        $episodeParser = self::createStub(EpisodeParser::class);
        $classifier = new FileChangeClassifier($logger, $mediaRepository, $mediaLifecycleRepository, $edgeHashProcessor, $scanTitlePathCache, new ResultHandler($logger), new \App\Library\Scanner\DirectoryNameIndex(), self::titleMakingFileRule());

        $optionsFactory->method('create')
            ->willReturn(new LibraryScanOptions('/S(?P<season>\d{2})E(?P<start>\d{2})/i'));
        $episodeParserFactory->method('create')->willReturn($episodeParser);
        $fileSearch->method('search');
        $fileSearch->method('getFiles')->willReturn([$filePath]);
        // Must agree with the snapshot's title_path, or the classifier reads this as a
        // relink (a real change) rather than the unchanged file the test is about.
        $scanTitlePathCache->method('resolve')->willReturn($titlePath);
        $liveFileSnapshotRepository->method('getLiveFileSnapshotForScope')
            ->willReturn($this->fastPathSnapshot($filePath, 1, $fileSize, $fileMtime, $titlePath));
        $mediaRemovalRepository->method('dedupeDuplicateLivePathsInScope')
            ->willReturn(\App\Core\Models\Result::successWithArray(['count' => 0, 'purged_ids' => []]));
        $mediaWriteTransaction->method('run')
            ->willReturnCallback(static fn(callable $operation) => $operation());
        $liveFileSnapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->regenerableCleaner->method('purgeByScope')
            ->willReturn(Result::successWithArray(['mediainfo' => 0, 'mediamanager' => 0]));
        // No gap: nothing to populate, so nothing enters the ledger from mediainfo either.
        $mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([]);
        $mediainfoService->expects($this->never())->method('populateForMediaFileIds');

        $owedTitlePath = $this->tempDir . '/3OH!3/NEED';
        $owedTitles = $this->createMock(\App\Library\Scanner\ScanOwedTitleReads::class);
        $owedTitles->expects(self::once())->method('takeInto')->willReturnCallback(
            static function (\App\Library\Scanner\ScanState $state) use ($owedTitlePath): \App\Library\Scanner\ScanOwedTitleTake {
                $state->noteChangedTitlePath($owedTitlePath, \App\Core\Files\FileTypeService::CATEGORY_AUDIO);

                return new \App\Library\Scanner\ScanOwedTitleTake([$owedTitlePath], 7);
            },
        );
        $owedTitles->expects(self::once())->method('settle')->with(new \App\Library\Scanner\ScanOwedTitleTake([$owedTitlePath], 7));

        $scanner = $this->assembleScanner(
            $runOptions,
            $logger,
            $fileSearch,
            $mediaTypeClassifier,
            $titlePathResolver,
            $optionsFactory,
            $episodeParserFactory,
            $mediaRepository,
            $mediaLifecycleRepository,
            $mediaRemovalRepository,
            $mediaIdentityRepository,
            $liveFileSnapshotRepository,
            $mediaWriteTransaction,
            $scanTitlePathCache,
            $titleMetadataParser,
            $servarrSyncService,
            $mediainfoRepository,
            $mediainfoService,
            $this->regenerableCleaner,
            $classifier,
            plexSyncService: $plexSyncService,
            jellyfinSyncService: $jellyfinSyncService,
            owedTitleReads: $owedTitles,
        );

        $ledger = new \ReflectionProperty(LibraryScanner::class, 'lastChangedTitlePaths');
        $ledger->setValue($scanner, ['/previous/scan/title']);

        $statsResult = $scanner->scan(ScanGates::scan());

        self::assertTrue($statsResult->isSuccess(), 'Scan should succeed: ' . $statsResult->getMessage());
        $stats = $statsResult->getValue();
        self::assertInstanceOf(\App\Library\Models\ScanStats::class, $stats);
        self::assertSame(1, $stats->getFastPathHits(), 'the file was unchanged');
        self::assertSame(0, $stats->getNewFiles());
        self::assertSame([$owedTitlePath], $scanner->changedTitlePaths(), 'the scan read the owed title as a title it changed');
        self::assertNotSame([], $jellyfinCalls);
        self::assertSame([[$owedTitlePath]], array_values(array_unique(array_column($jellyfinCalls, 1), SORT_REGULAR)), 'Jellyfin and Emby read it');
    }

    /**
     *  A root the scan could not open reaches the run's own stats, and therefore its
     * closing sentence.
     *
     * The pre-flight drops such a root and leaves its indexed rows alone. The behavior
     * that stops an offline mount emptying a library ({@see ScanScopeResolver}), and that
     * safety is exactly what makes the run silent: it walks what is left and succeeds with
     * numbers indistinguishable from a healthy scan of a smaller library. The warning it
     * logs is read by nobody who is not already debugging.
     *
     * Asserted here rather than on {@see ScanOutcomeSentence} alone because the claim is
     * about the WIRING: the resolver's finding has to survive into `ScanStats`, and that
     * hand-off is the link that would break silently and leave the sentence permanently
     * empty while every unit test around it still passed.
     */
    public function testARootItCouldNotOpenIsCarriedIntoTheStatsAndTheClosingSentence(): void
    {
        $filePath = $this->tempDir . '/Anne with an E (2017) - S01E01 - Episode.txt';
        file_put_contents($filePath, 'unchanged');
        $fileSize = filesize($filePath);
        $fileMtime = filemtime($filePath);
        self::assertNotFalse($fileSize);
        self::assertNotFalse($fileMtime);

        // One reachable root and one that is not. A NAS asleep, or a drive only the
        // user's own login session can see. A fully-unavailable scope is a different
        // outcome entirely (a hard failure) and is not what this covers.
        $offline = $this->tempDir . '/on-a-sleeping-nas';
        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('getDirectories')->willReturn([$this->tempDir, $offline]);
        $runOptions->method('getFiles')->willReturn([]);

        $logger = self::createStub(LoggerInterface::class);
        $fileSearch = self::createStub(FileSearch::class);
        $optionsFactory = self::createStub(LibraryOptionsFactory::class);
        $episodeParserFactory = self::createStub(EpisodeParserFactory::class);
        $mediaRepository = self::createStub(MediaFileRepository::class);
        // No live row lists a path, as a new file's insert first asks.
        $mediaRepository->method('liveRowOfPath')->willReturn(FileRowLookup::found(null));
        $mediaRepository->method('findReplacedFileByEdgeHashAndSize')->willReturn(Result::success());
        $mediaLifecycleRepository = self::createStub(MediaFileLifecycleRepository::class);
        $mediaRemovalRepository = self::createStub(MediaFileRemovalRepository::class);
        $liveFileSnapshotRepository = self::createStub(LiveFileSnapshotRepository::class);
        $liveFileSnapshotRepository->method('missingButReplaced')->willReturn(\App\Core\Models\Result::successWithArray([]));
        $mediaWriteTransaction = self::createStub(MediaWriteTransaction::class);
        $edgeHashProcessor = self::edgeHashes();
        $scanTitlePathCache = self::createStub(ScanTitlePathCache::class);
        $mediainfoRepository = self::createStub(MediaInfoRepository::class);
        $classifier = new FileChangeClassifier($logger, $mediaRepository, $mediaLifecycleRepository, $edgeHashProcessor, $scanTitlePathCache, new ResultHandler($logger), new \App\Library\Scanner\DirectoryNameIndex(), self::titleMakingFileRule());

        $optionsFactory->method('create')
            ->willReturn(new LibraryScanOptions('/S(?P<season>\d{2})E(?P<start>\d{2})/i'));
        $episodeParserFactory->method('create')->willReturn(self::createStub(EpisodeParser::class));
        $fileSearch->method('search');
        $fileSearch->method('getFiles')->willReturn([$filePath]);
        $scanTitlePathCache->method('resolve')->willReturn($this->tempDir);
        $liveFileSnapshotRepository->method('getLiveFileSnapshotForScope')
            ->willReturn($this->fastPathSnapshot($filePath, 1, $fileSize, $fileMtime, $this->tempDir));
        $mediaRemovalRepository->method('dedupeDuplicateLivePathsInScope')
            ->willReturn(\App\Core\Models\Result::successWithArray(['count' => 0, 'purged_ids' => []]));
        $mediaWriteTransaction->method('run')
            ->willReturnCallback(static fn(callable $operation) => $operation());
        $liveFileSnapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->regenerableCleaner->method('purgeByScope')
            ->willReturn(Result::successWithArray(['mediainfo' => 0, 'mediamanager' => 0]));
        $mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([]);

        $scanner = $this->assembleScanner(
            $runOptions,
            $logger,
            $fileSearch,
            self::createStub(MediaTypeClassifier::class),
            self::createStub(TitlePathResolver::class),
            $optionsFactory,
            $episodeParserFactory,
            $mediaRepository,
            $mediaLifecycleRepository,
            $mediaRemovalRepository,
            self::createStub(MediaIdentityRepository::class),
            $liveFileSnapshotRepository,
            $mediaWriteTransaction,
            $scanTitlePathCache,
            self::createStub(TitleMetadataParser::class),
            self::createStub(MediaManagerScanCalls::class),
            $mediainfoRepository,
            self::createStub(MediaInfoService::class),
            $this->regenerableCleaner,
            $classifier,
            plexSyncService: self::createStub(PlexScanCalls::class),
        );

        $statsResult = $scanner->scan(ScanGates::scan());

        // The run still succeeds. The reachable root was scanned, and that is right.
        self::assertTrue($statsResult->isSuccess(), 'Scan should succeed: ' . $statsResult->getMessage());
        $stats = $statsResult->getValue();
        self::assertInstanceOf(\App\Library\Models\ScanStats::class, $stats);
        self::assertSame(
            [$offline],
            \App\Library\ValueObjects\UnreachableDirectory::paths($stats->getSkippedRoots()),
        );

        // …and says so, instead of closing bare over a library it never looked at, with
        // WHY it could not be opened, which is the reader's next question every time. The
        // fixture is a real missing folder under a real temp directory, so the reason is
        // the one that distinguishes a name from a mount.
        $sentence = (string) \App\Library\Scanner\ScanOutcomeSentence::forStats($stats);
        self::assertStringContainsString('1 configured path was skipped', $sentence);
        self::assertStringContainsString($offline, $sentence);
        self::assertStringContainsString('the folder above it', $sentence);
    }

    /**
     * The mirror of the test above, for the classification's other half: a folder the
     * user deleted from inside a library that is still mounted.
     *
     *  Asserted on the WIRING for a sharper reason than its neighbor. A skipped root at
     * least leaves the rest of the run's numbers meaning something; this run walks
     * nothing at all, so `Scanned=0` and every counter at zero is what it reports whether
     * it reconciled the whole folder or was refused outright. The resolver's finding
     * surviving into `ScanStats` is the only thing standing between those two outcomes as
     * far as anybody reading the job history can tell, and it is a hand-off that would
     * break silently, leaving the sentence permanently empty while every unit test around
     * it still passed.
     *
     * It also pins the half that used to be a hard failure: the run SUCCEEDS. Before this,
     * a scan pointed at a deleted folder ended as
     * `Nothing to scan, none of these paths could be opened`, a red job for the most
     * ordinary thing a user can do to their library.
     */
    public function testADeletedFolderIsCarriedIntoTheStatsAndTheClosingSentence(): void
    {
        $stats = $this->scanWithADeletedFolder(heldAFile: true);
        // Normalized, unlike the skipped-root list above, and the asymmetry is the
        // point. A skipped root is only ever read by a human comparing config to mounts,
        // so it keeps the spelling they wrote. A vanished one is a working scope entry
        // whose whole job is to match STORED rows byte-wise. The fixture's tempDir mixes
        // separators the way a real Windows path does, and an entry that kept them would
        // reconcile nothing at all.
        $expected = PathNormalizer::normalize($this->tempDir . '/Second Time is a Charm (2019)');
        self::assertSame([$expected], $stats->getVanishedRoots());
        // Not skipped: the two lists are opposites, and landing in the wrong one would tell
        // the user their files were LEFT ALONE when they had just been marked missing.
        self::assertSame([], $stats->getSkippedRoots());

        $sentence = (string) \App\Library\Scanner\ScanOutcomeSentence::forStats($stats);
        self::assertStringContainsString('1 scanned folder is no longer on disk', $sentence);
        self::assertStringContainsString($expected, $sentence);
    }

    /**
     * A folder that is gone but held no file the database indexed, as the old folder of a title
     * the library already followed to its new folder, had nothing marked missing, so the closing
     * sentence says nothing of it rather than claim files were marked missing there.
     */
    public function testADeletedFolderThatHeldNoIndexedFileIsNotNamed(): void
    {
        $stats = $this->scanWithADeletedFolder(heldAFile: false);

        self::assertSame([PathNormalizer::normalize($this->tempDir . '/Second Time is a Charm (2019)')], $stats->getVanishedRoots(), 'A gone folder still releases its library\'s first fill.');
        self::assertSame([], $stats->getVanishedRootsThatHeldFiles());
        self::assertStringNotContainsString('no longer on disk', (string) \App\Library\Scanner\ScanOutcomeSentence::forStats($stats));
    }

    /**
     * A copy then a delete leaves two titles, so the scan that marks the old title's files
     * missing hands them to TitleMerges, and the title they merged into is read again by the
     * same scan. See docs/MEDIA_IDENTITY.md "A title whose folder moved merges by itself".
     */
    public function testTheFilesAScanMarksMissingAreAskedAboutAsAMove(): void
    {
        $merges = $this->createMock(\App\Library\Identity\TitleMerges::class);
        $merges->expects(self::once())->method('settle')->with([2], [], self::anything())->willReturn(Result::successWithArray(['/media/kept']));
        $scanner = $this->scannerThatMarksOneFileMissing($merges);

        $stats = $scanner->scan(ScanGates::scan());

        self::assertTrue($stats->isSuccess(), $stats->getMessage());
        self::assertContains('/media/kept', $scanner->changedTitlePaths(), 'The title kept is read again.');
    }

    /**
     * The merge runs after reconcile and before enrichment, so the connections read the title
     * kept with the choices it took. The statistics are refreshed after reconcile and again after
     * enrichment, and the merge needs no id the final merge writes.
     */
    public function testTheMergeRunsAfterReconcileAndBeforeEnrichment(): void
    {
        $refreshes = 0;
        $refresher = $this->createMock(\App\Core\Database\PlannerStatisticsRefresher::class);
        $refresher->expects(self::exactly(2))->method('refreshOutgrown')->willReturnCallback(static function () use (&$refreshes): Result {
            $refreshes++;

            return Result::successWithArray([]);
        });
        $merges = $this->createMock(\App\Library\Identity\TitleMerges::class);
        $merges->expects(self::once())->method('settle')->willReturnCallback(static function () use (&$refreshes): Result {
            self::assertSame(1, $refreshes, 'after reconcile and before enrichment');

            return Result::successWithArray([]);
        });

        $stats = $this->scannerThatMarksOneFileMissing($merges, $refresher)->scan(ScanGates::scan());

        self::assertTrue($stats->isSuccess(), $stats->getMessage());
    }

    /** A scan of one unchanged file that marks one file of another title missing. */
    private function scannerThatMarksOneFileMissing(\App\Library\Identity\TitleMerges $merges, ?\App\Core\Database\PlannerStatisticsRefresher $refresher = null): LibraryScanner
    {
        $filePath = $this->tempDir . '/Anne with an E (2017) - S01E01 - Episode.txt';
        file_put_contents($filePath, 'unchanged');
        $fileSize = filesize($filePath);
        $fileMtime = filemtime($filePath);
        self::assertNotFalse($fileSize);
        self::assertNotFalse($fileMtime);
        $gone = PathNormalizer::normalize($this->tempDir . '/Lab Show (2020)/Lab Show - S01E01.txt');

        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDirectories')->willReturn([$this->tempDir]);
        $runOptions->method('getFiles')->willReturn([]);
        $registry = self::createStub(\App\Config\Registry\LibraryRegistry::class);
        $configured = [new \App\Config\Model\Library('lib', 'Series', '', [new \App\Config\Model\LibraryPath($this->tempDir, 'series', 1, null, false)])];
        $registry->method('getLibraries')->willReturn($configured);
        $registry->method('getLibrariesAndWorkFolders')->willReturn($configured);

        $logger = self::createStub(LoggerInterface::class);
        $fileSearch = self::createStub(FileSearch::class);
        $optionsFactory = self::createStub(LibraryOptionsFactory::class);
        $episodeParserFactory = self::createStub(EpisodeParserFactory::class);
        $mediaRepository = self::createStub(MediaFileRepository::class);
        // No live row lists a path, as a new file's insert first asks.
        $mediaRepository->method('liveRowOfPath')->willReturn(FileRowLookup::found(null));
        $mediaRepository->method('findReplacedFileByEdgeHashAndSize')->willReturn(Result::success());
        $mediaLifecycleRepository = self::createStub(MediaFileLifecycleRepository::class);
        $mediaRemovalRepository = self::createStub(MediaFileRemovalRepository::class);
        $liveFileSnapshotRepository = self::createStub(LiveFileSnapshotRepository::class);
        $liveFileSnapshotRepository->method('missingButReplaced')->willReturn(\App\Core\Models\Result::successWithArray([]));
        $mediaWriteTransaction = self::createStub(MediaWriteTransaction::class);
        $scanTitlePathCache = self::createStub(ScanTitlePathCache::class);
        $mediainfoRepository = self::createStub(MediaInfoRepository::class);
        $classifier = new FileChangeClassifier($logger, $mediaRepository, $mediaLifecycleRepository, self::edgeHashes(), $scanTitlePathCache, new ResultHandler($logger), new \App\Library\Scanner\DirectoryNameIndex(), self::titleMakingFileRule());

        $optionsFactory->method('create')->willReturn(new LibraryScanOptions('/S(?P<season>\d{2})E(?P<start>\d{2})/i'));
        $episodeParserFactory->method('create')->willReturn(self::createStub(EpisodeParser::class));
        $fileSearch->method('getFiles')->willReturn([$filePath]);
        $scanTitlePathCache->method('resolve')->willReturn($this->tempDir);
        $builder = new LiveFileSnapshotBuilder();
        $builder->add($filePath, 1, $fileSize, $fileMtime, $this->tempDir);
        $builder->add($gone, 2, 10, 10, dirname($gone));
        $liveFileSnapshotRepository->method('getLiveFileSnapshotForScope')->willReturn($builder->build());
        $mediaRemovalRepository->method('dedupeDuplicateLivePathsInScope')->willReturn(Result::successWithArray(['count' => 0, 'purged_ids' => []]));
        $mediaWriteTransaction->method('run')->willReturnCallback(static fn(callable $operation) => $operation());
        $liveFileSnapshotRepository->method('markMissingLivePathsDeleted')->willReturn(Result::successWithInt(1));
        $this->regenerableCleaner->method('purgeByScope')->willReturn(Result::successWithArray(['mediainfo' => 0, 'mediamanager' => 0]));
        $mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([]);

        return $this->assembleScanner(
            $runOptions,
            $logger,
            $fileSearch,
            self::createStub(MediaTypeClassifier::class),
            self::createStub(TitlePathResolver::class),
            $optionsFactory,
            $episodeParserFactory,
            $mediaRepository,
            $mediaLifecycleRepository,
            $mediaRemovalRepository,
            self::createStub(MediaIdentityRepository::class),
            $liveFileSnapshotRepository,
            $mediaWriteTransaction,
            $scanTitlePathCache,
            self::createStub(TitleMetadataParser::class),
            self::createStub(MediaManagerScanCalls::class),
            $mediainfoRepository,
            self::createStub(MediaInfoService::class),
            $this->regenerableCleaner,
            $classifier,
            plexSyncService: self::createStub(PlexScanCalls::class),
            libraryRegistry: $registry,
            titleMerges: $merges,
            plannerStatisticsRefresher: $refresher,
        );

    }

    /**
     * The moved file is a `.txt` sidecar, so it also pins the companion rule through the
     * scanner: it names S01E01, the destination title holds no season 1 yet, and a file that
     * carries no media may never mint one. It joins the destination title's own item.
     */
    public function testMovedFileReusesExistingDestinationTitleInsteadOfUpdatingOldTitlePath(): void
    {
        $filePath = $this->tempDir . '/Anne with an E (2017) - S01E01 - Episode.txt';
        file_put_contents($filePath, 'moved subtitle');

        $fileSize = filesize($filePath);
        $fileMtime = filemtime($filePath);

        self::assertNotFalse($fileSize);
        self::assertNotFalse($fileMtime);

        $oldFilePath = '/media/Series/OLD/Anne with an E (2017) {tvdb-322971}/Season 01/Anne with an E (2017) - S01E01 - Episode.txt';
        $newTitlePath = '/media/Series/TV-MAIN/Anne with an E (2017) {tvdb-322971}';
        $titleMetadata = new TitleMetadata($newTitlePath, 'Anne with an E', 2017, 322971, null);

        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('getDirectories')->willReturn([]);
        $runOptions->method('getFiles')->willReturn([]);

        $logger = self::createStub(LoggerInterface::class);
        $fileSearch = $this->createMock(FileSearch::class);
        $mediaTypeClassifier = $this->createMock(MediaTypeClassifier::class);
        $titlePathResolver = self::createStub(TitlePathResolver::class);
        $optionsFactory = $this->createMock(LibraryOptionsFactory::class);
        $episodeParserFactory = $this->createMock(EpisodeParserFactory::class);
        $mediaRepository = $this->createMock(MediaFileRepository::class);
        // No live row lists a path, as a new file's insert first asks.
        $mediaRepository->method('liveRowOfPath')->willReturn(FileRowLookup::found(null));
        $mediaRepository->method('findReplacedFileByEdgeHashAndSize')->willReturn(Result::success());
        $mediaRepository->method('findFileById')->willReturn(FileLookup::found(null));
        $mediaRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $mediaLifecycleRepository = $this->createMock(MediaFileLifecycleRepository::class);
        $mediaLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $mediaRemovalRepository = $this->createMock(MediaFileRemovalRepository::class);
        $mediaIdentityRepository = $this->createMock(MediaIdentityRepository::class);
        $liveFileSnapshotRepository = $this->createMock(LiveFileSnapshotRepository::class);
        $liveFileSnapshotRepository->method('missingButReplaced')->willReturn(\App\Core\Models\Result::successWithArray([]));
        $mediaWriteTransaction = $this->createMock(MediaWriteTransaction::class);
        $edgeHashProcessor = self::edgeHashes();
        $scanTitlePathCache = $this->createMock(ScanTitlePathCache::class);
        $titleMetadataParser = $this->createMock(TitleMetadataParser::class);
        $servarrSyncService = $this->createMock(MediaManagerScanCalls::class);
        $mediainfoRepository = $this->createMock(MediaInfoRepository::class);
        $mediainfoService = $this->createMock(MediaInfoService::class);
        $episodeParser = $this->createMock(EpisodeParser::class);
        $classifier = new FileChangeClassifier($logger, $mediaRepository, $mediaLifecycleRepository, $edgeHashProcessor, $scanTitlePathCache, new ResultHandler($logger), new \App\Library\Scanner\DirectoryNameIndex(), self::titleMakingFileRule());

        $optionsFactory->expects($this->atLeastOnce())
            ->method('create')
            ->willReturn(new LibraryScanOptions('/S(?P<season>\d{2})E(?P<start>\d{2})/i'));

        $episodeParserFactory->expects($this->atMost(1))
            ->method('create')
            ->willReturn($episodeParser);

        $fileSearch->expects($this->once())->method('search');
        $fileSearch->expects($this->once())
            ->method('getFiles')
            ->willReturn([$filePath]);

        $liveFileSnapshotRepository->expects($this->once())
            ->method('getLiveFileSnapshotForScope')
            ->willReturn($this->slowPathSnapshot([$oldFilePath => true]));

        $mediaRemovalRepository->expects($this->once())
            ->method('dedupeDuplicateLivePathsInScope')
            ->willReturn(\App\Core\Models\Result::successWithArray(['count' => 0, 'purged_ids' => []]));

        // One more for the moved-title claim, which asks the title folder of each file the
        // database does not hold.
        $scanTitlePathCache->expects($this->exactly(2))
            ->method('resolve')
            ->with($filePath)
            ->willReturn($newTitlePath);

        $mediaRepository->expects($this->never())->method('hasLiveExactPathSizeMtime');

        $mediaRepository->expects($this->once())
            ->method('findLiveFileCandidatesByEdgeHashAndSize')
            ->with(self::EDGE_HASH, (int) $fileSize)
            ->willReturn(Result::successWithArray([[
                'media_file_id'  => 10,
                'edge_hash'      => self::EDGE_HASH,
                'file_path'      => $oldFilePath,
                'media_item_id'  => 10304,
                'media_title_id' => 101,
                'title_path'     => '/media/Series/OLD/Anne with an E (2017) {tvdb-322971}',
            ]]));

        $titleMetadataParser->expects($this->once())
            ->method('parse')
            ->with($newTitlePath)
            ->willReturn($titleMetadata);

        $mediaTypeClassifier->expects($this->once())
            ->method('getMediaKind')
            ->with($filePath)
            ->willReturn(MediaKind::Series);

        // The file is no video, so the start of its name is read too, for the video whose companion it is.
        $episodeParser->expects($this->exactly(2))
            ->method('parse')
            ->with(self::logicalOr(basename($filePath), 'Anne.mkv'))
            ->willReturn(new EpisodeParseResult(1, [1]));
        $mediaIdentityRepository->expects($this->once())->method('findLiveVideosNamed')->willReturn(Result::successWithArray([]));

        $mediaWriteTransaction->expects($this->exactly(2))
            ->method('run')
            ->willReturnCallback(static fn(callable $operation) => $operation());

        $mediaLifecycleRepository->expects($this->once())
            ->method('softDeleteFile')
            ->with(10, $this->isString(), 'moved')->willReturn(\App\Core\Models\Result::successWithInt(1));

        $mediaIdentityRepository->expects($this->once())
            ->method('findTitleByPath')
            ->with($newTitlePath)
            ->willReturn(Result::successWithArray(['id' => 200]));

        $mediaIdentityRepository->expects($this->never())
            ->method('createTitle');

        $mediaIdentityRepository->expects($this->once())
            ->method('findMediaVolume')
            ->with(200, 1)
            ->willReturn(Result::successWithNullableInt(null));

        $mediaIdentityRepository->expects($this->never())->method('findOrCreateMediaVolume');
        $mediaIdentityRepository->expects($this->never())->method('findOrCreateMediaEntry');

        // A text file is a side file, which names no video and holds no episode here.
        $mediaIdentityRepository->expects($this->once())
            ->method('lineOf')
            ->with(FilePlace::sideFile(200), $this->isString())
            ->willReturn(Result::successWithInt(400));

        $mediaLifecycleRepository->expects($this->once())
            ->method('insertMediaFile')
            ->with(400, $filePath, basename($filePath), 'txt', (int) $fileSize, self::EDGE_HASH, (int) $fileMtime, $this->isString())
            ->willReturn(\App\Core\Models\Result::successWithInt(500));

        $mediainfoRepository->expects($this->once())
            ->method('relinkMediaFileId')
            ->with(10, 500)
            ->willReturn(\App\Core\Models\Result::successWithInt(1));

        $this->regenerableCleaner->expects($this->once())
            ->method('purgeReplaced')
            ->with(10, true)
            ->willReturn(Result::successWithArray(['mediainfo' => 0, 'mediamanager' => 0]));

        $liveFileSnapshotRepository->expects($this->once())
            ->method('markMissingLivePathsDeleted')
            ->with([], $this->isString())
            ->willReturn(\App\Core\Models\Result::successWithInt(0));

        $this->regenerableCleaner->expects($this->once())
            ->method('purgeByScope')
            ->with([$this->tempDir], [])
            ->willReturn(Result::successWithArray(['mediainfo' => 0, 'mediamanager' => 0]));

        $mediainfoService->expects($this->never())
            ->method('populateForMediaFileIds');

        $servarrSyncService->expects($this->exactly(3))
            ->method('syncForceForDirectories')
            ->with([$this->tempDir], false)
            ->willReturn(new MediaManagerSyncStats());

        $scanner = $this->assembleScanner(
            $runOptions,
            $logger,
            $fileSearch,
            $mediaTypeClassifier,
            $titlePathResolver,
            $optionsFactory,
            $episodeParserFactory,
            $mediaRepository,
            $mediaLifecycleRepository,
            $mediaRemovalRepository,
            $mediaIdentityRepository,
            $liveFileSnapshotRepository,
            $mediaWriteTransaction,
            $scanTitlePathCache,
            $titleMetadataParser,
            $servarrSyncService,
            $mediainfoRepository,
            $mediainfoService,
            $this->regenerableCleaner,
            $classifier,
        );

        $statsResult = $scanner->scan(ScanGates::scanAndUpdate());
        $this->assertTrue($statsResult->isSuccess(), 'Scan should succeed: ' . $statsResult->getMessage());
        $stats = $statsResult->getValue();

        $this->assertSame(1, $stats->getMoved());
        $this->assertSame(1, $stats->getSlowPathChecks());
        $this->assertSame(1, $stats->getTotalScanned());
    }

    public function testEdgeHashMismatchDoesNotClassifyAsMovedOrRenamed(): void
    {
        $filePath = $this->tempDir . '/Pare Mahal Mo Raw Ako (2016) - copy.mkv';
        file_put_contents($filePath, str_repeat('A', 1024));

        $fileSize = filesize($filePath);
        $fileMtime = filemtime($filePath);

        self::assertNotFalse($fileSize);
        self::assertNotFalse($fileMtime);

        $oldFilePath = $this->tempDir . '/old/Pare Mahal Mo Raw Ako (2016).mkv';
        $newTitlePath = '/media/Videos/Filipino/Pare Mahal Mo Raw Ako (2016) {tmdb-401324}';
        $titleMetadata = new TitleMetadata($newTitlePath, 'Pare Mahal Mo Raw Ako', 2016, null, 401324);
        $newEdgeHash = str_repeat("\x11", 16);
        $oldEdgeHash = str_repeat("\x22", 16);

        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('getDirectories')->willReturn([]);
        $runOptions->method('getFiles')->willReturn([]);

        $logger = self::createStub(LoggerInterface::class);
        $fileSearch = $this->createMock(FileSearch::class);
        $mediaTypeClassifier = $this->createMock(MediaTypeClassifier::class);
        $titlePathResolver = self::createStub(TitlePathResolver::class);
        $optionsFactory = $this->createMock(LibraryOptionsFactory::class);
        $episodeParserFactory = $this->createMock(EpisodeParserFactory::class);
        $mediaRepository = $this->createMock(MediaFileRepository::class);
        // No live row lists a path, as a new file's insert first asks.
        $mediaRepository->method('liveRowOfPath')->willReturn(FileRowLookup::found(null));
        $mediaRepository->method('findReplacedFileByEdgeHashAndSize')->willReturn(Result::success());
        $mediaLifecycleRepository = $this->createMock(MediaFileLifecycleRepository::class);
        $mediaLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $mediaRemovalRepository = $this->createMock(MediaFileRemovalRepository::class);
        $mediaIdentityRepository = $this->createMock(MediaIdentityRepository::class);
        $liveFileSnapshotRepository = $this->createMock(LiveFileSnapshotRepository::class);
        $liveFileSnapshotRepository->method('missingButReplaced')->willReturn(\App\Core\Models\Result::successWithArray([]));
        $mediaWriteTransaction = $this->createMock(MediaWriteTransaction::class);
        $edgeHashProcessor = $this->createMock(EdgeHashProcessor::class);
        $scanTitlePathCache = $this->createMock(ScanTitlePathCache::class);
        $titleMetadataParser = $this->createMock(TitleMetadataParser::class);
        $servarrSyncService = $this->createMock(MediaManagerScanCalls::class);
        $mediainfoRepository = $this->createMock(MediaInfoRepository::class);
        $mediainfoService = $this->createMock(MediaInfoService::class);
        $episodeParser = $this->createMock(EpisodeParser::class);
        $classifier = new FileChangeClassifier($logger, $mediaRepository, $mediaLifecycleRepository, $edgeHashProcessor, $scanTitlePathCache, new ResultHandler($logger), new \App\Library\Scanner\DirectoryNameIndex(), self::titleMakingFileRule());

        $optionsFactory->expects($this->atLeastOnce())
            ->method('create')
            ->willReturn(new LibraryScanOptions('/S(?P<season>\d{2})E(?P<start>\d{2})/i'));

        $episodeParserFactory->expects($this->atMost(1))
            ->method('create')
            ->willReturn($episodeParser);

        $fileSearch->expects($this->once())->method('search');
        $fileSearch->expects($this->once())
            ->method('getFiles')
            ->willReturn([$filePath]);

        $liveFileSnapshotRepository->expects($this->once())
            ->method('getLiveFileSnapshotForScope')
            ->willReturn($this->slowPathSnapshot([$oldFilePath => true]));

        $mediaRemovalRepository->expects($this->once())
            ->method('dedupeDuplicateLivePathsInScope')
            ->willReturn(\App\Core\Models\Result::successWithArray(['count' => 0, 'purged_ids' => []]));

        // One more for the moved-title claim, which asks the title folder of each file the
        // database does not hold.
        $scanTitlePathCache->expects($this->exactly(2))
            ->method('resolve')
            ->with($filePath)
            ->willReturn($newTitlePath);

        $mediaRepository->expects($this->never())->method('hasLiveExactPathSizeMtime');

        $mediaRepository->expects($this->once())
            ->method('findLiveFileByPath')
            ->with($filePath)
            ->willReturn(FileRowLookup::found(null));

        $edgeHashProcessor->expects($this->once())
            ->method('calculate')
            ->with($filePath)
            ->willReturn(Result::successWithString($newEdgeHash));

        $mediaRepository->expects($this->once())
            ->method('findLiveFileCandidatesByEdgeHashAndSize')
            ->with($newEdgeHash, (int) $fileSize)
            ->willReturn(Result::successWithArray([[
                'media_file_id'  => 10,
                'file_path'      => $oldFilePath,
                'media_item_id'  => 10304,
                'media_title_id' => 101,
                'title_path'     => '/media/Videos/Filipino/OLD/Pare Mahal Mo Raw Ako (2016) {tmdb-401324}',
                'edge_hash'      => $oldEdgeHash,
            ]]));

        $titleMetadataParser->expects($this->once())
            ->method('parse')
            ->with($newTitlePath)
            ->willReturn($titleMetadata);

        $mediaTypeClassifier->expects($this->once())
            ->method('getMediaKind')
            ->with($filePath)
            ->willReturn(MediaKind::Movie);

        $episodeParser->expects($this->never())->method('parse');

        $mediaWriteTransaction->expects($this->exactly(2))
            ->method('run')
            ->willReturnCallback(static fn(callable $operation) => $operation());

        $mediaLifecycleRepository->expects($this->never())->method('softDeleteFile');
        $mediainfoRepository->expects($this->never())->method('relinkMediaFileId');

        $mediaIdentityRepository->expects($this->once())
            ->method('findTitleByPath')
            ->with($newTitlePath)
            ->willReturn(Result::successWithArray(['id' => 200]));

        $mediaIdentityRepository->expects($this->never())->method('createTitle');
        $mediaIdentityRepository->expects($this->never())->method('findOrCreateMediaVolume');

        $mediaIdentityRepository->expects($this->once())
            ->method('lineOf')
            ->with(FilePlace::film(200), $this->isString())
            ->willReturn(Result::successWithInt(400));

        $mediaLifecycleRepository->expects($this->once())
            ->method('insertMediaFile')
            ->with(400, $filePath, basename($filePath), 'mkv', (int) $fileSize, $newEdgeHash, (int) $fileMtime, $this->isString())
            ->willReturn(\App\Core\Models\Result::successWithInt(500));

        $liveFileSnapshotRepository->expects($this->once())
            ->method('markMissingLivePathsDeleted')
            ->with(
                $this->callback(static function (array $paths) use ($oldFilePath): bool {
                    return count($paths) === 1 && basename(Cast::toString($paths[0])) === basename($oldFilePath);
                }),
                $this->isString(),
            )
            ->willReturn(\App\Core\Models\Result::successWithInt(1));

        $this->regenerableCleaner->expects($this->once())
            ->method('purgeByScope')
            // The walk found no file in the missing file's folder, so the missing file names it.
            ->with([$this->tempDir, dirname($oldFilePath)], [])
            ->willReturn(Result::successWithArray(['mediainfo' => 0, 'mediamanager' => 0]));

        $mediainfoService->expects($this->once())
            ->method('populateForMediaFileIds')
            ->with([500])
            ->willReturn([
                'processed' => 1,
                'refreshed' => 1,
                'skipped'   => 0,
                'failed'    => 0,
                'gone'      => 0,
            ]);

        $servarrSyncService->expects($this->exactly(3))
            ->method('syncForceForDirectories')
            ->with([$this->tempDir], false)
            ->willReturn(new MediaManagerSyncStats());

        $scanner = $this->assembleScanner(
            $runOptions,
            $logger,
            $fileSearch,
            $mediaTypeClassifier,
            $titlePathResolver,
            $optionsFactory,
            $episodeParserFactory,
            $mediaRepository,
            $mediaLifecycleRepository,
            $mediaRemovalRepository,
            $mediaIdentityRepository,
            $liveFileSnapshotRepository,
            $mediaWriteTransaction,
            $scanTitlePathCache,
            $titleMetadataParser,
            $servarrSyncService,
            $mediainfoRepository,
            $mediainfoService,
            $this->regenerableCleaner,
            $classifier,
        );

        $statsResult = $scanner->scan(ScanGates::scanAndUpdate());
        $this->assertTrue($statsResult->isSuccess(), 'Scan should succeed: ' . $statsResult->getMessage());
        $stats = $statsResult->getValue();

        $this->assertSame(0, $stats->getMoved());
        $this->assertSame(0, $stats->getRenamed());
        $this->assertSame(1, $stats->getNewFiles());
        $this->assertSame(1, $stats->getSlowPathChecks());
        $this->assertSame(1, $stats->getTotalScanned());
    }

    public function testNewFileStoresOnlyLastDotSegmentAsFileExtension(): void
    {
        $filePath = $this->tempDir . '/Movie Title (2024).subtitle.en.srt';
        file_put_contents($filePath, 'subtitle payload');

        $fileSize = filesize($filePath);
        $fileMtime = filemtime($filePath);

        self::assertNotFalse($fileSize);
        self::assertNotFalse($fileMtime);

        $titlePath = '/media/Videos/Movie Title (2024) {tmdb-1234}';
        $titleMetadata = new TitleMetadata($titlePath, 'Movie Title', 2024, null, 1234);

        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('getDirectories')->willReturn([]);
        $runOptions->method('getFiles')->willReturn([]);

        $logger = self::createStub(LoggerInterface::class);
        $fileSearch = $this->createMock(FileSearch::class);
        $mediaTypeClassifier = $this->createMock(MediaTypeClassifier::class);
        $titlePathResolver = self::createStub(TitlePathResolver::class);
        $optionsFactory = $this->createMock(LibraryOptionsFactory::class);
        $episodeParserFactory = $this->createMock(EpisodeParserFactory::class);
        $mediaRepository = $this->createMock(MediaFileRepository::class);
        // No live row lists a path, as a new file's insert first asks.
        $mediaRepository->method('liveRowOfPath')->willReturn(FileRowLookup::found(null));
        $mediaRepository->method('findReplacedFileByEdgeHashAndSize')->willReturn(Result::success());
        $mediaLifecycleRepository = $this->createMock(MediaFileLifecycleRepository::class);
        $mediaLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $mediaRemovalRepository = $this->createMock(MediaFileRemovalRepository::class);
        $mediaIdentityRepository = $this->createMock(MediaIdentityRepository::class);
        $liveFileSnapshotRepository = $this->createMock(LiveFileSnapshotRepository::class);
        $liveFileSnapshotRepository->method('missingButReplaced')->willReturn(\App\Core\Models\Result::successWithArray([]));
        $mediaWriteTransaction = $this->createMock(MediaWriteTransaction::class);
        $edgeHashProcessor = self::edgeHashes();
        $scanTitlePathCache = $this->createMock(ScanTitlePathCache::class);
        $titleMetadataParser = $this->createMock(TitleMetadataParser::class);
        $servarrSyncService = $this->createMock(MediaManagerScanCalls::class);
        $mediainfoRepository = self::createStub(MediaInfoRepository::class);
        $mediainfoService = $this->createMock(MediaInfoService::class);
        $episodeParser = $this->createMock(EpisodeParser::class);
        $classifier = new FileChangeClassifier($logger, $mediaRepository, $mediaLifecycleRepository, $edgeHashProcessor, $scanTitlePathCache, new ResultHandler($logger), new \App\Library\Scanner\DirectoryNameIndex(), self::titleMakingFileRule());

        $optionsFactory->expects($this->atLeastOnce())
            ->method('create')
            ->willReturn(new LibraryScanOptions('/S(?P<season>\d{2})E(?P<start>\d{2})/i'));

        $episodeParserFactory->expects($this->atMost(1))
            ->method('create')
            ->willReturn($episodeParser);

        $fileSearch->expects($this->once())->method('search');
        $fileSearch->expects($this->once())
            ->method('getFiles')
            ->willReturn([$filePath]);

        $liveFileSnapshotRepository->expects($this->once())
            ->method('getLiveFileSnapshotForScope')
            ->willReturn($this->slowPathSnapshot([]));

        $mediaRemovalRepository->expects($this->once())
            ->method('dedupeDuplicateLivePathsInScope')
            ->willReturn(\App\Core\Models\Result::successWithArray(['count' => 0, 'purged_ids' => []]));

        // One more for the moved-title claim, which asks the title folder of each file the
        // database does not hold.
        $scanTitlePathCache->expects($this->exactly(2))
            ->method('resolve')
            ->with($filePath)
            ->willReturn($titlePath);

        $mediaRepository->expects($this->never())->method('hasLiveExactPathSizeMtime');

        $mediaRepository->expects($this->once())
            ->method('findLiveFileByPath')
            ->with($filePath)
            ->willReturn(FileRowLookup::found(null));

        $mediaRepository->expects($this->once())
            ->method('findLiveFileCandidatesByEdgeHashAndSize')
            ->with(self::EDGE_HASH, (int) $fileSize)
            ->willReturn(Result::successWithArray([]));

        $titleMetadataParser->expects($this->once())
            ->method('parse')
            ->with($titlePath)
            ->willReturn($titleMetadata);

        $mediaTypeClassifier->expects($this->once())
            ->method('getMediaKind')
            ->with($filePath)
            ->willReturn(MediaKind::Movie);

        $episodeParser->expects($this->never())->method('parse');

        $mediaWriteTransaction->expects($this->exactly(2))
            ->method('run')
            ->willReturnCallback(static fn(callable $operation) => $operation());

        $mediaIdentityRepository->expects($this->once())
            ->method('findTitleByPath')
            ->with($titlePath)
            ->willReturn(Result::successWithArray(['id' => 200]));

        $mediaIdentityRepository->expects($this->never())->method('createTitle');
        $mediaIdentityRepository->expects($this->never())->method('findOrCreateMediaVolume');

        $mediaIdentityRepository->method('findLiveVideosNamed')->willReturn(Result::successWithArray([]));
        // A movie's side file first asks for an extra its key extends, and this title has none, so
        // its line names no video and holds the film as a whole.
        $mediaIdentityRepository->expects($this->once())
            ->method('findExtraForCompanion')
            ->with(200, $this->isString())
            ->willReturn(Result::successWithNullableInt(null));
        $mediaIdentityRepository->expects($this->once())
            ->method('lineOf')
            ->with(FilePlace::sideFile(200), $this->isString())
            ->willReturn(Result::successWithInt(400));

        $mediaLifecycleRepository->expects($this->once())
            ->method('insertMediaFile')
            ->with(400, $filePath, basename($filePath), 'srt', (int) $fileSize, self::EDGE_HASH, (int) $fileMtime, $this->isString())
            ->willReturn(\App\Core\Models\Result::successWithInt(500));

        $liveFileSnapshotRepository->expects($this->once())
            ->method('markMissingLivePathsDeleted')
            ->with([], $this->isString())
            ->willReturn(\App\Core\Models\Result::successWithInt(0));

        $this->regenerableCleaner->expects($this->once())
            ->method('purgeByScope')
            ->with([$this->tempDir], [])
            ->willReturn(Result::successWithArray(['mediainfo' => 0, 'mediamanager' => 0]));

        $mediainfoService->expects($this->once())
            ->method('populateForMediaFileIds')
            ->with([500])
            ->willReturn([
                'processed' => 1,
                'refreshed' => 1,
                'skipped'   => 0,
                'failed'    => 0,
                'gone'      => 0,
            ]);

        $servarrSyncService->expects($this->exactly(3))
            ->method('syncForceForDirectories')
            ->with([$this->tempDir], false)
            ->willReturn(new MediaManagerSyncStats());

        $scanner = $this->assembleScanner(
            $runOptions,
            $logger,
            $fileSearch,
            $mediaTypeClassifier,
            $titlePathResolver,
            $optionsFactory,
            $episodeParserFactory,
            $mediaRepository,
            $mediaLifecycleRepository,
            $mediaRemovalRepository,
            $mediaIdentityRepository,
            $liveFileSnapshotRepository,
            $mediaWriteTransaction,
            $scanTitlePathCache,
            $titleMetadataParser,
            $servarrSyncService,
            $mediainfoRepository,
            $mediainfoService,
            $this->regenerableCleaner,
            $classifier,
        );

        $statsResult = $scanner->scan(ScanGates::scanAndUpdate());
        $this->assertTrue($statsResult->isSuccess(), 'Scan should succeed: ' . $statsResult->getMessage());
        $stats = $statsResult->getValue();

        $this->assertSame(1, $stats->getNewFiles());
        $this->assertSame(1, $stats->getSlowPathChecks());
        $this->assertSame(1, $stats->getTotalScanned());
    }

    public function testNormalScanFastPathSkipsAllWritesAndIncrementsFastPathHits(): void
    {
        $filePath = $this->tempDir . '/unchanged-file.mkv';
        file_put_contents($filePath, 'content that stays the same');

        $fileSize = filesize($filePath);
        $fileMtime = filemtime($filePath);

        self::assertNotFalse($fileSize);
        self::assertNotFalse($fileMtime);

        $titlePath = '/media/Videos/Some Movie (2024) {tmdb-1234}';

        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('getDirectories')->willReturn([]);
        $runOptions->method('getFiles')->willReturn([]);

        $logger = self::createStub(LoggerInterface::class);
        $fileSearch = $this->createMock(FileSearch::class);
        $mediaTypeClassifier = $this->createMock(MediaTypeClassifier::class);
        $titlePathResolver = self::createStub(TitlePathResolver::class);
        $optionsFactory = $this->createMock(LibraryOptionsFactory::class);
        $episodeParserFactory = $this->createMock(EpisodeParserFactory::class);
        $mediaRepository = $this->createMock(MediaFileRepository::class);
        // No live row lists a path, as a new file's insert first asks.
        $mediaRepository->method('liveRowOfPath')->willReturn(FileRowLookup::found(null));
        $mediaRepository->method('findReplacedFileByEdgeHashAndSize')->willReturn(Result::success());
        $mediaLifecycleRepository = $this->createMock(MediaFileLifecycleRepository::class);
        $mediaRemovalRepository = $this->createMock(MediaFileRemovalRepository::class);
        $mediaIdentityRepository = self::createStub(MediaIdentityRepository::class);
        $liveFileSnapshotRepository = $this->createMock(LiveFileSnapshotRepository::class);
        $liveFileSnapshotRepository->method('missingButReplaced')->willReturn(\App\Core\Models\Result::successWithArray([]));
        $mediaWriteTransaction = $this->createMock(MediaWriteTransaction::class);
        $edgeHashProcessor = $this->createMock(EdgeHashProcessor::class);
        $scanTitlePathCache = $this->createMock(ScanTitlePathCache::class);
        $titleMetadataParser = $this->createMock(TitleMetadataParser::class);
        $servarrSyncService = $this->createMock(MediaManagerScanCalls::class);
        $mediainfoRepository = $this->createMock(MediaInfoRepository::class);
        $mediainfoService = $this->createMock(MediaInfoService::class);
        $episodeParser = $this->createMock(EpisodeParser::class);
        $classifier = new FileChangeClassifier($logger, $mediaRepository, $mediaLifecycleRepository, $edgeHashProcessor, $scanTitlePathCache, new ResultHandler($logger), new \App\Library\Scanner\DirectoryNameIndex(), self::titleMakingFileRule());

        $optionsFactory->expects($this->atLeastOnce())
            ->method('create')
            ->willReturn(new LibraryScanOptions('/S(?P<season>\d{2})E(?P<start>\d{2})/i'));

        $episodeParserFactory->expects($this->atMost(1))
            ->method('create')
            ->willReturn($episodeParser);

        $fileSearch->expects($this->once())->method('search');
        $fileSearch->expects($this->once())
            ->method('getFiles')
            ->willReturn([$filePath]);

        $liveFileSnapshotRepository->expects($this->once())
            ->method('getLiveFileSnapshotForScope')
            ->willReturn($this->fastPathSnapshot($filePath, 1, (int) $fileSize, (int) $fileMtime, $titlePath));

        $mediaRemovalRepository->expects($this->once())
            ->method('dedupeDuplicateLivePathsInScope')
            ->willReturn(\App\Core\Models\Result::successWithArray(['count' => 0, 'purged_ids' => []]));

        $scanTitlePathCache->expects($this->once())
            ->method('resolve')
            ->with($filePath)
            ->willReturn($titlePath);

        $mediaRepository->expects($this->never())->method('hasLiveExactPathSizeMtime');

        $edgeHashProcessor->expects($this->never())->method('calculate');
        $titleMetadataParser->expects($this->never())->method('parse');
        $mediaTypeClassifier->expects($this->never())->method('getMediaKind');
        $episodeParser->expects($this->never())->method('parse');

        $mediaLifecycleRepository->expects($this->never())->method('softDeleteFile');
        $mediaLifecycleRepository->expects($this->never())->method('insertMediaFile');
        $mediaRepository->expects($this->never())->method('findLiveFileByPath');
        $mediaRepository->expects($this->never())->method('findLiveFileCandidatesByEdgeHashAndSize');
        $mediainfoRepository->expects($this->never())->method('relinkMediaFileId');

        $mediaWriteTransaction->expects($this->once())
            ->method('run')
            ->willReturnCallback(static fn(callable $operation) => $operation());

        $liveFileSnapshotRepository->expects($this->once())
            ->method('markMissingLivePathsDeleted')
            ->with([], $this->isString())
            ->willReturn(\App\Core\Models\Result::successWithInt(0));

        $this->regenerableCleaner->expects($this->once())
            ->method('purgeByScope')
            ->with([dirname($filePath)], [])
            ->willReturn(Result::successWithArray(['mediainfo' => 0, 'mediamanager' => 0]));

        $mediainfoRepository->expects($this->once())
            ->method('getLiveMediaFileIdsWithoutMediaInfo')
            ->willReturn([]);

        $mediainfoService->expects($this->never())
            ->method('populateForMediaFileIds');

        $servarrSyncService->expects($this->never())
            ->method('syncForceForDirectories');

        $scanner = $this->assembleScanner(
            $runOptions,
            $logger,
            $fileSearch,
            $mediaTypeClassifier,
            $titlePathResolver,
            $optionsFactory,
            $episodeParserFactory,
            $mediaRepository,
            $mediaLifecycleRepository,
            $mediaRemovalRepository,
            $mediaIdentityRepository,
            $liveFileSnapshotRepository,
            $mediaWriteTransaction,
            $scanTitlePathCache,
            $titleMetadataParser,
            $servarrSyncService,
            $mediainfoRepository,
            $mediainfoService,
            $this->regenerableCleaner,
            $classifier,
        );

        $statsResult = $scanner->scan(ScanGates::scan());
        $this->assertTrue($statsResult->isSuccess(), 'Scan should succeed. Failure: ' . ($statsResult->isFailure() ? $statsResult->getMessage() : 'none'));
        $stats = $statsResult->getValue();

        $this->assertSame(1, $stats->getTotalScanned());
        $this->assertSame(1, $stats->getFastPathHits());
        $this->assertSame(0, $stats->getSlowPathChecks());
        $this->assertSame(0, $stats->getNewFiles());
        $this->assertSame(0, $stats->getMoved());
        $this->assertSame(0, $stats->getRenamed());
    }

    /**
     * A row the scan just created must reach an open Media Table when it is
     * created, not when the whole scan finishes.
     *
     * Reconcile creates every new row in seconds; enrichment (mediainfo. Servarr  to
     * Plex) is the long pass after it. The scanner used to publish the `insert`
     * events for reconcile's rows only *after* enrichment returned, so a `/media`
     * page left open during a scan showed nothing at all until the run was over and
     * then filled in one jump. Measured on a lab guest with 600 new files: the rows
     * existed in the database at 2.8 s and the first row.mutation reached the
     * browser at 141 s of a 148 s run. 95% of the scan spent showing an empty
     * table. Seen on Windows as "live row inserts do not render", it is not
     * platform-specific, only a matter of how long enrichment runs.
     *
     * The ordering is the behavior. Asserting only that the events are published
     * eventually is exactly what let this through, so this test pins insert-before-
     * enrichment rather than insert-at-all.
     */
    public function testNewRowsArePublishedBeforeEnrichmentRunsNotAfterIt(): void
    {
        $filePath = $this->tempDir . '/restored-file.mkv';
        file_put_contents($filePath, 'content');

        /** @var list<string> $callOrder */
        $callOrder = [];

        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('getDirectories')->willReturn([]);
        $runOptions->method('getFiles')->willReturn([]);

        $logger = self::createStub(LoggerInterface::class);
        $fileSearch = self::createStub(FileSearch::class);
        $mediaTypeClassifier = self::createStub(MediaTypeClassifier::class);
        $titlePathResolver = self::createStub(TitlePathResolver::class);
        $optionsFactory = self::createStub(LibraryOptionsFactory::class);
        $episodeParserFactory = self::createStub(EpisodeParserFactory::class);
        $mediaRepository = self::createStub(MediaFileRepository::class);
        // No live row lists a path, as a new file's insert first asks.
        $mediaRepository->method('liveRowOfPath')->willReturn(FileRowLookup::found(null));
        $mediaRepository->method('findReplacedFileByEdgeHashAndSize')->willReturn(Result::success());
        $mediaRepository->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $mediaRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $mediaRepository->method('findFileById')->willReturn(FileLookup::found(null));
        $mediaLifecycleRepository = self::createStub(MediaFileLifecycleRepository::class);
        $mediaRemovalRepository = self::createStub(MediaFileRemovalRepository::class);
        $mediaIdentityRepository = self::createStub(MediaIdentityRepository::class);
        $liveFileSnapshotRepository = self::createStub(LiveFileSnapshotRepository::class);
        $liveFileSnapshotRepository->method('missingButReplaced')->willReturn(\App\Core\Models\Result::successWithArray([]));
        $mediaWriteTransaction = self::createStub(MediaWriteTransaction::class);
        $edgeHashProcessor = self::edgeHashes();
        $scanTitlePathCache = self::createStub(ScanTitlePathCache::class);
        $titleMetadataParser = self::createStub(TitleMetadataParser::class);
        $servarrSyncService = self::createStub(MediaManagerScanCalls::class);
        $mediainfoRepository = self::createStub(MediaInfoRepository::class);
        $mediainfoService = self::createStub(MediaInfoService::class);
        $episodeParser = self::createStub(EpisodeParser::class);
        $classifier = new FileChangeClassifier($logger, $mediaRepository, $mediaLifecycleRepository, $edgeHashProcessor, $scanTitlePathCache, new ResultHandler($logger), new \App\Library\Scanner\DirectoryNameIndex(), self::titleMakingFileRule());
        $rowUpdatePublisher = $this->createMock(RowUpdatePublisher::class);

        $optionsFactory->method('create')->willReturn(
            new LibraryScanOptions('/S(?P<season>\d{2})E(?P<start>\d{2})/i'),
        );
        $episodeParserFactory->method('create')->willReturn($episodeParser);

        $fileSearch->method('search');
        $fileSearch->method('getFiles')->willReturn([$filePath]);

        $liveFileSnapshotRepository->method('getLiveFileSnapshotForScope')
            ->willReturn($this->slowPathSnapshot([$filePath => 1]));
        $liveFileSnapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));

        $mediaRemovalRepository->method('dedupeDuplicateLivePathsInScope')
            ->willReturn(\App\Core\Models\Result::successWithArray(['count' => 0, 'purged_ids' => []]));
        $scanTitlePathCache->method('resolve')
            ->willReturn('/media/Videos/Restored Movie (2024) {tmdb-1234}');
        $edgeHashProcessor->method('calculate')
            ->willReturn(Result::successWithString('abc123def4567890'));
        $mediaLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::successWithInt(42));
        $mediaWriteTransaction->method('run')
            ->willReturnCallback(static fn(callable $operation) => $operation());
        $this->regenerableCleaner->method('purgeByScope')
            ->willReturn(Result::successWithArray(['mediainfo' => 0, 'mediamanager' => 0]));

        // The two marks whose order is the whole point: the row announcement, and
        // the enrichment pass that used to run before it.
        $rowUpdatePublisher->expects($this->once())
            ->method('publishFilesInserted')
            ->with([42])
            ->willReturnCallback(static function () use (&$callOrder): void {
                $callOrder[] = 'publishFilesInserted';
            });

        $mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')
            ->willReturnCallback(static function () use (&$callOrder): array {
                $callOrder[] = 'enrichment';
                return [];
            });

        $servarrSyncService->method('syncForceForDirectories')
            ->willReturnCallback(static function () use (&$callOrder): MediaManagerSyncStats {
                $callOrder[] = 'enrichment';
                return new MediaManagerSyncStats();
            });

        $scanner = $this->assembleScanner(
            $runOptions,
            $logger,
            $fileSearch,
            $mediaTypeClassifier,
            $titlePathResolver,
            $optionsFactory,
            $episodeParserFactory,
            $mediaRepository,
            $mediaLifecycleRepository,
            $mediaRemovalRepository,
            $mediaIdentityRepository,
            $liveFileSnapshotRepository,
            $mediaWriteTransaction,
            $scanTitlePathCache,
            $titleMetadataParser,
            $servarrSyncService,
            $mediainfoRepository,
            $mediainfoService,
            $this->regenerableCleaner,
            $classifier,
            $rowUpdatePublisher,
        );

        $statsResult = $scanner->scan(ScanGates::scanAndUpdate());
        self::assertTrue($statsResult->isSuccess(), 'Scan should succeed');

        self::assertContains('enrichment', $callOrder, 'Enrichment never ran — the ordering would be untested.');
        self::assertSame(
            'publishFilesInserted',
            $callOrder[0] ?? '(nothing was published)',
            'A row the scan created must be published before the enrichment pass, not after it: '
            . 'publishing after enrichment leaves an open /media page empty for the whole scan. '
            . 'Observed order: ' . implode(' → ', $callOrder),
        );
    }

    public function testRestoreFromDeletedPathQueuesForLiveUpdate(): void
    {
        $filePath = $this->tempDir . '/restored-file.mkv';
        file_put_contents($filePath, 'content');

        $fileSize = filesize($filePath);
        $fileMtime = filemtime($filePath);

        self::assertNotFalse($fileSize);
        self::assertNotFalse($fileMtime);

        $titlePath = '/media/Videos/Restored Movie (2024) {tmdb-1234}';
        $edgeHash = 'abc123def4567890';

        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('getDirectories')->willReturn([]);
        $runOptions->method('getFiles')->willReturn([]);

        $logger = self::createStub(LoggerInterface::class);
        $fileSearch = $this->createMock(FileSearch::class);
        $mediaTypeClassifier = $this->createMock(MediaTypeClassifier::class);
        $titlePathResolver = self::createStub(TitlePathResolver::class);
        $optionsFactory = $this->createMock(LibraryOptionsFactory::class);
        $episodeParserFactory = $this->createMock(EpisodeParserFactory::class);
        $mediaRepository = $this->createMock(MediaFileRepository::class);
        // No live row lists a path, as a new file's insert first asks.
        $mediaRepository->method('liveRowOfPath')->willReturn(FileRowLookup::found(null));
        $mediaRepository->method('findReplacedFileByEdgeHashAndSize')->willReturn(Result::success());
        $mediaRepository->method('findFileById')->willReturn(FileLookup::found(null));
        $mediaLifecycleRepository = $this->createMock(MediaFileLifecycleRepository::class);
        $mediaRemovalRepository = $this->createMock(MediaFileRemovalRepository::class);
        $mediaIdentityRepository = self::createStub(MediaIdentityRepository::class);
        $liveFileSnapshotRepository = $this->createMock(LiveFileSnapshotRepository::class);
        $liveFileSnapshotRepository->method('missingButReplaced')->willReturn(\App\Core\Models\Result::successWithArray([]));
        $mediaWriteTransaction = $this->createMock(MediaWriteTransaction::class);
        $edgeHashProcessor = $this->createMock(EdgeHashProcessor::class);
        $scanTitlePathCache = $this->createMock(ScanTitlePathCache::class);
        $titleMetadataParser = $this->createMock(TitleMetadataParser::class);
        $servarrSyncService = $this->createMock(MediaManagerScanCalls::class);
        $mediainfoRepository = $this->createMock(MediaInfoRepository::class);
        $mediainfoService = $this->createMock(MediaInfoService::class);
        $episodeParser = self::createStub(EpisodeParser::class);
        $classifier = new FileChangeClassifier($logger, $mediaRepository, $mediaLifecycleRepository, $edgeHashProcessor, $scanTitlePathCache, new ResultHandler($logger), new \App\Library\Scanner\DirectoryNameIndex(), self::titleMakingFileRule());
        $rowUpdatePublisher = $this->createMock(RowUpdatePublisher::class);

        $optionsFactory->expects($this->atLeastOnce())
            ->method('create')
            ->willReturn(new LibraryScanOptions('/S(?P<season>\d{2})E(?P<start>\d{2})/i'));

        $episodeParserFactory->expects($this->atMost(1))
            ->method('create')
            ->willReturn($episodeParser);

        $fileSearch->expects($this->once())->method('search');
        $fileSearch->expects($this->once())
            ->method('getFiles')
            ->willReturn([$filePath]);

        $liveFileSnapshotRepository->expects($this->once())
            ->method('getLiveFileSnapshotForScope')
            ->willReturn($this->slowPathSnapshot([$filePath => 1]));

        $mediaRemovalRepository->expects($this->once())
            ->method('dedupeDuplicateLivePathsInScope')
            ->willReturn(\App\Core\Models\Result::successWithArray(['count' => 0, 'purged_ids' => []]));

        // 2 = classifier + the changed-title ledger entry the restore earns.
        $scanTitlePathCache->expects($this->exactly(2))
            ->method('resolve')
            ->with($filePath)
            ->willReturn($titlePath);

        $mediaRepository->expects($this->never())->method('hasLiveExactPathSizeMtime');

        $edgeHashProcessor->expects($this->once())
            ->method('calculate')
            ->with($filePath)
            ->willReturn(Result::successWithString($edgeHash));

        $mediaLifecycleRepository->expects($this->once())
            ->method('tryRestoreDeletedFile')
            ->with($filePath, (int) $fileSize, (int) $fileMtime, $edgeHash)
            ->willReturn(Result::successWithInt(42));

        // Asked before the restore, because a deleted row is never restored over a live one.
        $mediaRepository->expects($this->once())->method('findLiveFileByPath')->with($filePath)->willReturn(FileRowLookup::found(null));
        // Asked before the restore too, because a live file of the same bytes was renamed, not brought back.
        $mediaRepository->expects($this->once())->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $titleMetadataParser->expects($this->never())->method('parse');
        $mediaTypeClassifier->expects($this->never())->method('getMediaKind');

        $mediaLifecycleRepository->expects($this->never())->method('softDeleteFile');
        $mediaLifecycleRepository->expects($this->never())->method('insertMediaFile');
        $mediainfoRepository->expects($this->never())->method('relinkMediaFileId');

        $mediaWriteTransaction->expects($this->once())
            ->method('run')
            ->willReturnCallback(static fn(callable $operation) => $operation());

        $liveFileSnapshotRepository->expects($this->once())
            ->method('markMissingLivePathsDeleted')
            ->with([], $this->isString())
            ->willReturn(\App\Core\Models\Result::successWithInt(0));

        $this->regenerableCleaner->expects($this->once())
            ->method('purgeByScope')
            ->with([dirname($filePath)], [])
            ->willReturn(Result::successWithArray(['mediainfo' => 0, 'mediamanager' => 0]));

        $mediainfoRepository->expects($this->once())
            ->method('getLiveMediaFileIdsWithoutMediaInfo')
            ->willReturn([]);

        $mediainfoService->expects($this->never())
            ->method('populateForMediaFileIds');

        $servarrSyncService->expects($this->exactly(3))
            ->method('syncForceForDirectories')
            ->with([$this->tempDir], false)
            ->willReturn(new MediaManagerSyncStats());

        $rowUpdatePublisher->expects($this->once())
            ->method('publishFilesInserted')
            ->with([42]);

        $rowUpdatePublisher->expects($this->once())
            ->method('flush');

        $scanner = $this->assembleScanner(
            $runOptions,
            $logger,
            $fileSearch,
            $mediaTypeClassifier,
            $titlePathResolver,
            $optionsFactory,
            $episodeParserFactory,
            $mediaRepository,
            $mediaLifecycleRepository,
            $mediaRemovalRepository,
            $mediaIdentityRepository,
            $liveFileSnapshotRepository,
            $mediaWriteTransaction,
            $scanTitlePathCache,
            $titleMetadataParser,
            $servarrSyncService,
            $mediainfoRepository,
            $mediainfoService,
            $this->regenerableCleaner,
            $classifier,
            $rowUpdatePublisher,
        );

        $statsResult = $scanner->scan(ScanGates::scanAndUpdate());
        $this->assertTrue($statsResult->isSuccess(), 'Scan should succeed: ' . $statsResult->getMessage());
        $stats = $statsResult->getValue();

        $this->assertSame(1, $stats->getTotalScanned());
        $this->assertSame(0, $stats->getFastPathHits());
        $this->assertSame(1, $stats->getSlowPathChecks());
        $this->assertSame(0, $stats->getNewFiles());
    }

    /**
     * When a restored file's media_item_id is NULL (after a Tier-2
     * library/path-deletion purge), the scanner must re-resolve identity
     * and relink the file to a new or existing media_item.
     */
    public function testRestoredFileWithNullItemIdTriggersRelinkAndIdentityResolution(): void
    {
        $filePath = $this->tempDir . '/show.mkv';
        $titlePath = $this->tempDir;

        // Create a real file so classifier can stat it.
        copy(__FILE__, $filePath);
        $fileSize = filesize($filePath);
        $fileMtime = filemtime($filePath);
        $edgeHash = 'abc123def4567890';
        $restoredId = 42;

        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('getDirectories')->willReturn([]);
        $runOptions->method('getFiles')->willReturn([]);

        $logger = self::createStub(LoggerInterface::class);
        $fileSearch = $this->createMock(FileSearch::class);
        $mediaTypeClassifier = $this->createMock(MediaTypeClassifier::class);
        $titlePathResolver = self::createStub(TitlePathResolver::class);
        $optionsFactory = $this->createMock(LibraryOptionsFactory::class);
        $episodeParserFactory = $this->createMock(EpisodeParserFactory::class);
        $mediaRepository = $this->createMock(MediaFileRepository::class);
        // No live row lists a path, as a new file's insert first asks.
        $mediaRepository->method('liveRowOfPath')->willReturn(FileRowLookup::found(null));
        $mediaRepository->method('findReplacedFileByEdgeHashAndSize')->willReturn(Result::success());
        $mediaRepository->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $mediaRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $mediaLifecycleRepository = $this->createMock(MediaFileLifecycleRepository::class);
        $mediaRemovalRepository = $this->createMock(MediaFileRemovalRepository::class);
        $mediaIdentityRepository = $this->createMock(MediaIdentityRepository::class);
        $liveFileSnapshotRepository = $this->createMock(LiveFileSnapshotRepository::class);
        $liveFileSnapshotRepository->method('missingButReplaced')->willReturn(\App\Core\Models\Result::successWithArray([]));
        $mediaWriteTransaction = $this->createMock(MediaWriteTransaction::class);
        $edgeHashProcessor = $this->createMock(EdgeHashProcessor::class);
        $scanTitlePathCache = $this->createMock(ScanTitlePathCache::class);
        $titleMetadataParser = $this->createMock(TitleMetadataParser::class);
        $servarrSyncService = $this->createMock(MediaManagerScanCalls::class);
        $mediainfoRepository = $this->createMock(MediaInfoRepository::class);
        $mediainfoService = $this->createMock(MediaInfoService::class);
        $episodeParser = $this->createMock(EpisodeParser::class);
        $classifier = new FileChangeClassifier($logger, $mediaRepository, $mediaLifecycleRepository, $edgeHashProcessor, $scanTitlePathCache, new ResultHandler($logger), new \App\Library\Scanner\DirectoryNameIndex(), self::titleMakingFileRule());
        $rowUpdatePublisher = $this->createMock(RowUpdatePublisher::class);

        $optionsFactory->expects($this->atLeastOnce())->method('create')
            ->willReturn(new LibraryScanOptions('/S(?P<season>\d{2})E(?P<start>\d{2})/i'));
        $episodeParserFactory->expects($this->atMost(1))->method('create')->willReturn($episodeParser);
        $fileSearch->expects($this->once())->method('search');
        $fileSearch->expects($this->once())->method('getFiles')->willReturn([$filePath]);

        $liveFileSnapshotRepository->expects($this->once())->method('getLiveFileSnapshotForScope')->willReturn($this->slowPathSnapshot([$filePath => 1]));
        $mediaRemovalRepository->expects($this->once())->method('dedupeDuplicateLivePathsInScope')
            ->willReturn(\App\Core\Models\Result::successWithArray(['count' => 0, 'purged_ids' => []]));
        // 3 = classifier + the relink's identity re-resolution + the changed-title ledger
        // entry a restored file earns (its regenerable data was purged on soft-delete).
        $scanTitlePathCache->expects($this->exactly(3))->method('resolve')->with($filePath)->willReturn($titlePath);
        $mediaRepository->expects($this->never())->method('hasLiveExactPathSizeMtime');
        $edgeHashProcessor->expects($this->once())->method('calculate')->with($filePath)
            ->willReturn(Result::successWithString($edgeHash));
        $mediaLifecycleRepository->expects($this->once())->method('tryRestoreDeletedFile')
            ->with($filePath, (int) $fileSize, (int) $fileMtime, $edgeHash)->willReturn(Result::successWithInt($restoredId));

        // Relink path: findFileById returns NULL media_item_id
        $mediaRepository->expects($this->once())->method('findFileById')
            ->with($restoredId)
            ->willReturn(FileLookup::found(MediaFile::fromRow(['id' => $restoredId, 'file_path' => $filePath, 'media_item_id' => null])));

        // Identity resolution must run.
        $titleMetadataParser->expects($this->once())->method('parse')->with($titlePath)
            ->willReturn(new TitleMetadata($titlePath, 'Test Show', null, null, null));
        $mediaTypeClassifier->expects($this->once())->method('getMediaKind')->with($filePath)->willReturn(MediaKind::Movie);
        $episodeParser->expects($this->never())->method('parse'); // Not a series.

        $mediaIdentityRepository->expects($this->once())->method('findTitleByPath')->with($titlePath)
            ->willReturn(Result::successWithArray(['id' => 200]));
        $mediaIdentityRepository->expects($this->never())->method('createTitle');
        $mediaIdentityRepository->expects($this->once())->method('lineOf')
            ->with(FilePlace::film(200), $this->isString())->willReturn(Result::successWithInt(400));

        // relinkMediaFileItem must be called.
        $mediaLifecycleRepository->expects($this->once())->method('relinkMediaFileItem')
            ->with($restoredId, 400)
            ->willReturn(Result::success());

        // Remaining scan setup
        $mediaLifecycleRepository->expects($this->never())->method('softDeleteFile');
        $mediaLifecycleRepository->expects($this->never())->method('insertMediaFile');
        $mediaWriteTransaction->expects($this->once())->method('run')
            ->willReturnCallback(static fn(callable $operation) => $operation());
        $liveFileSnapshotRepository->expects($this->once())->method('markMissingLivePathsDeleted')
            ->with([], $this->isString())->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->regenerableCleaner->expects($this->once())->method('purgeByScope')
            ->with([dirname($filePath)], [])
            ->willReturn(Result::successWithArray(['mediainfo' => 0, 'mediamanager' => 0]));
        $mediainfoRepository->expects($this->once())->method('getLiveMediaFileIdsWithoutMediaInfo')
            ->willReturn([]);
        $mediainfoService->expects($this->never())->method('populateForMediaFileIds');
        $servarrSyncService->expects($this->exactly(3))->method('syncForceForDirectories')->with([$this->tempDir], false)
            ->willReturn(new MediaManagerSyncStats());
        $rowUpdatePublisher->expects($this->once())->method('publishFilesInserted')->with([$restoredId]);
        $rowUpdatePublisher->expects($this->once())->method('flush');

        $scanner = $this->assembleScanner(
            $runOptions,
            $logger,
            $fileSearch,
            $mediaTypeClassifier,
            $titlePathResolver,
            $optionsFactory,
            $episodeParserFactory,
            $mediaRepository,
            $mediaLifecycleRepository,
            $mediaRemovalRepository,
            $mediaIdentityRepository,
            $liveFileSnapshotRepository,
            $mediaWriteTransaction,
            $scanTitlePathCache,
            $titleMetadataParser,
            $servarrSyncService,
            $mediainfoRepository,
            $mediainfoService,
            $this->regenerableCleaner,
            $classifier,
            $rowUpdatePublisher,
        );

        $statsResult = $scanner->scan(ScanGates::scanAndUpdate());
        $this->assertTrue($statsResult->isSuccess(), 'Scan should succeed. Failure: ' . ($statsResult->isFailure() ? $statsResult->getMessage() : 'none'));
    }

    /**
     * When a restored file's media_item_id is already non-null (a simple
     * 'missing' revive that never had a Tier-2 purge), the scanner must NOT
     * re-resolve identity or call relinkMediaFileItem.
     */
    public function testRestoredFileWithNonNullItemIdDoesNotRelink(): void
    {
        $filePath = $this->tempDir . '/show.mkv';
        $titlePath = $this->tempDir;

        copy(__FILE__, $filePath);
        $fileSize = filesize($filePath);
        $fileMtime = filemtime($filePath);
        $edgeHash = 'abc123def4567890';
        $restoredId = 42;

        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('getDirectories')->willReturn([]);
        $runOptions->method('getFiles')->willReturn([]);

        $logger = self::createStub(LoggerInterface::class);
        $fileSearch = $this->createMock(FileSearch::class);
        $mediaTypeClassifier = $this->createMock(MediaTypeClassifier::class);
        $titlePathResolver = self::createStub(TitlePathResolver::class);
        $optionsFactory = $this->createMock(LibraryOptionsFactory::class);
        $episodeParserFactory = $this->createMock(EpisodeParserFactory::class);
        $mediaRepository = $this->createMock(MediaFileRepository::class);
        // No live row lists a path, as a new file's insert first asks.
        $mediaRepository->method('liveRowOfPath')->willReturn(FileRowLookup::found(null));
        $mediaRepository->method('findReplacedFileByEdgeHashAndSize')->willReturn(Result::success());
        $mediaRepository->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $mediaRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $mediaLifecycleRepository = $this->createMock(MediaFileLifecycleRepository::class);
        $mediaRemovalRepository = $this->createMock(MediaFileRemovalRepository::class);
        $mediaIdentityRepository = $this->createMock(MediaIdentityRepository::class);
        $liveFileSnapshotRepository = $this->createMock(LiveFileSnapshotRepository::class);
        $liveFileSnapshotRepository->method('missingButReplaced')->willReturn(\App\Core\Models\Result::successWithArray([]));
        $mediaWriteTransaction = $this->createMock(MediaWriteTransaction::class);
        $edgeHashProcessor = $this->createMock(EdgeHashProcessor::class);
        $scanTitlePathCache = $this->createMock(ScanTitlePathCache::class);
        $titleMetadataParser = $this->createMock(TitleMetadataParser::class);
        $servarrSyncService = $this->createMock(MediaManagerScanCalls::class);
        $mediainfoRepository = $this->createMock(MediaInfoRepository::class);
        $mediainfoService = $this->createMock(MediaInfoService::class);
        $episodeParser = self::createStub(EpisodeParser::class);
        $classifier = new FileChangeClassifier($logger, $mediaRepository, $mediaLifecycleRepository, $edgeHashProcessor, $scanTitlePathCache, new ResultHandler($logger), new \App\Library\Scanner\DirectoryNameIndex(), self::titleMakingFileRule());
        $rowUpdatePublisher = $this->createMock(RowUpdatePublisher::class);

        $optionsFactory->expects($this->atLeastOnce())->method('create')
            ->willReturn(new LibraryScanOptions('/S(?P<season>\d{2})E(?P<start>\d{2})/i'));
        $episodeParserFactory->expects($this->atMost(1))->method('create')->willReturn($episodeParser);
        $fileSearch->expects($this->once())->method('search');
        $fileSearch->expects($this->once())->method('getFiles')->willReturn([$filePath]);

        $liveFileSnapshotRepository->expects($this->once())->method('getLiveFileSnapshotForScope')->willReturn($this->slowPathSnapshot([$filePath => 1]));
        $mediaRemovalRepository->expects($this->once())->method('dedupeDuplicateLivePathsInScope')
            ->willReturn(\App\Core\Models\Result::successWithArray(['count' => 0, 'purged_ids' => []]));
        // 3 = classifier + whether the line is in the title of the path + the changed-title ledger
        // entry the restore earns.
        $scanTitlePathCache->expects($this->exactly(3))->method('resolve')->with($filePath)->willReturn($titlePath);
        $mediaRepository->expects($this->never())->method('hasLiveExactPathSizeMtime');
        $edgeHashProcessor->expects($this->once())->method('calculate')->with($filePath)
            ->willReturn(Result::successWithString($edgeHash));
        $mediaLifecycleRepository->expects($this->once())->method('tryRestoreDeletedFile')
            ->with($filePath, (int) $fileSize, (int) $fileMtime, $edgeHash)->willReturn(Result::successWithInt($restoredId));

        // Relink path: findFileById returns NON-null media_item_id
        $mediaRepository->expects($this->once())->method('findFileById')
            ->with($restoredId)
            ->willReturn(FileLookup::found(MediaFile::fromRow(['id' => $restoredId, 'file_path' => $filePath, 'media_item_id' => 5])));

        // Its line is in the title of its path, so it stays there.
        $mediaIdentityRepository->expects($this->atLeastOnce())->method('findMediaItemById')->with(5)->willReturn(Result::successWithArray(['id' => 5, 'media_title_id' => 200]));
        $mediaIdentityRepository->expects($this->atLeastOnce())->method('findTitleById')->with(200)->willReturn(Result::successWithArray(['id' => 200, 'title_path' => $titlePath]));

        // Identity resolution must NOT run.
        $titleMetadataParser->expects($this->never())->method('parse');
        $mediaTypeClassifier->expects($this->never())->method('getMediaKind');
        $mediaIdentityRepository->expects($this->never())->method('findTitleByPath');

        // relinkMediaFileItem must NOT be called.
        $mediaLifecycleRepository->expects($this->never())->method('relinkMediaFileItem');

        // Remaining scan setup
        $mediaLifecycleRepository->expects($this->never())->method('softDeleteFile');
        $mediaLifecycleRepository->expects($this->never())->method('insertMediaFile');
        $mediaWriteTransaction->expects($this->once())->method('run')
            ->willReturnCallback(static fn(callable $operation) => $operation());
        $liveFileSnapshotRepository->expects($this->once())->method('markMissingLivePathsDeleted')
            ->with([], $this->isString())->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->regenerableCleaner->expects($this->once())->method('purgeByScope')
            ->with([dirname($filePath)], [])
            ->willReturn(Result::successWithArray(['mediainfo' => 0, 'mediamanager' => 0]));
        $mediainfoRepository->expects($this->once())->method('getLiveMediaFileIdsWithoutMediaInfo')
            ->willReturn([]);
        $mediainfoService->expects($this->never())->method('populateForMediaFileIds');
        $servarrSyncService->expects($this->exactly(3))->method('syncForceForDirectories')->with([$this->tempDir], false)
            ->willReturn(new MediaManagerSyncStats());
        $rowUpdatePublisher->expects($this->once())->method('publishFilesInserted')->with([$restoredId]);
        $rowUpdatePublisher->expects($this->once())->method('flush');

        $scanner = $this->assembleScanner(
            $runOptions,
            $logger,
            $fileSearch,
            $mediaTypeClassifier,
            $titlePathResolver,
            $optionsFactory,
            $episodeParserFactory,
            $mediaRepository,
            $mediaLifecycleRepository,
            $mediaRemovalRepository,
            $mediaIdentityRepository,
            $liveFileSnapshotRepository,
            $mediaWriteTransaction,
            $scanTitlePathCache,
            $titleMetadataParser,
            $servarrSyncService,
            $mediainfoRepository,
            $mediainfoService,
            $this->regenerableCleaner,
            $classifier,
            $rowUpdatePublisher,
        );

        $statsResult = $scanner->scan(ScanGates::scanAndUpdate());
        $this->assertTrue($statsResult->isSuccess(), 'Scan should succeed: ' . $statsResult->getMessage());
    }

    public function testRenamedFileSameDirectoryIncrementsRenamedCounter(): void
    {
        $filePath = $this->tempDir . '/Show (2020) - S01E02 - New Name.mkv';
        file_put_contents($filePath, 'renamed content');

        $fileSize = filesize($filePath);
        $fileMtime = filemtime($filePath);

        self::assertNotFalse($fileSize);
        self::assertNotFalse($fileMtime);

        $oldFilePath = $this->tempDir . '/Show (2020) - S01E02 - Old Name.mkv';
        $titlePath = '/media/Series/Show (2020) {tvdb-999}';
        $titleMetadata = new TitleMetadata($titlePath, 'Show', 2020, 999, null);

        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('getDirectories')->willReturn([]);
        $runOptions->method('getFiles')->willReturn([]);

        $logger = self::createStub(LoggerInterface::class);
        $fileSearch = $this->createMock(FileSearch::class);
        $mediaTypeClassifier = $this->createMock(MediaTypeClassifier::class);
        $titlePathResolver = self::createStub(TitlePathResolver::class);
        $optionsFactory = $this->createMock(LibraryOptionsFactory::class);
        $episodeParserFactory = $this->createMock(EpisodeParserFactory::class);
        $mediaRepository = $this->createMock(MediaFileRepository::class);
        // No live row lists a path, as a new file's insert first asks.
        $mediaRepository->method('liveRowOfPath')->willReturn(FileRowLookup::found(null));
        $mediaRepository->method('findReplacedFileByEdgeHashAndSize')->willReturn(Result::success());
        $mediaRepository->method('findFileById')->willReturn(FileLookup::found(null));
        $mediaLifecycleRepository = $this->createMock(MediaFileLifecycleRepository::class);
        $mediaLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $mediaRemovalRepository = $this->createMock(MediaFileRemovalRepository::class);
        $mediaIdentityRepository = $this->createMock(MediaIdentityRepository::class);
        $liveFileSnapshotRepository = $this->createMock(LiveFileSnapshotRepository::class);
        $liveFileSnapshotRepository->method('missingButReplaced')->willReturn(\App\Core\Models\Result::successWithArray([]));
        $mediaWriteTransaction = $this->createMock(MediaWriteTransaction::class);
        $edgeHashProcessor = self::edgeHashes();
        $scanTitlePathCache = $this->createMock(ScanTitlePathCache::class);
        $titleMetadataParser = $this->createMock(TitleMetadataParser::class);
        $servarrSyncService = $this->createMock(MediaManagerScanCalls::class);
        $mediainfoRepository = $this->createMock(MediaInfoRepository::class);
        $mediainfoService = $this->createMock(MediaInfoService::class);
        $episodeParser = $this->createMock(EpisodeParser::class);
        $classifier = new FileChangeClassifier($logger, $mediaRepository, $mediaLifecycleRepository, $edgeHashProcessor, $scanTitlePathCache, new ResultHandler($logger), new \App\Library\Scanner\DirectoryNameIndex(), self::titleMakingFileRule());

        $optionsFactory->expects($this->atLeastOnce())
            ->method('create')
            ->willReturn(new LibraryScanOptions('/S(?P<season>\d{2})E(?P<start>\d{2})/i'));

        $episodeParserFactory->expects($this->atMost(1))
            ->method('create')
            ->willReturn($episodeParser);

        $fileSearch->expects($this->once())->method('search');
        $fileSearch->expects($this->once())
            ->method('getFiles')
            ->willReturn([$filePath]);

        $liveFileSnapshotRepository->expects($this->once())
            ->method('getLiveFileSnapshotForScope')
            ->willReturn($this->slowPathSnapshot([$oldFilePath => 10]));

        $mediaRemovalRepository->expects($this->once())
            ->method('dedupeDuplicateLivePathsInScope')
            ->willReturn(\App\Core\Models\Result::successWithArray(['count' => 0, 'purged_ids' => []]));

        // One more for the moved-title claim, which asks the title folder of each file the
        // database does not hold.
        $scanTitlePathCache->expects($this->exactly(2))
            ->method('resolve')
            ->with($filePath)
            ->willReturn($titlePath);

        $mediaRepository->expects($this->never())->method('hasLiveExactPathSizeMtime');

        $mediaRepository->expects($this->once())
            ->method('findLiveFileByPath')
            ->with($filePath)
            ->willReturn(FileRowLookup::found(null));

        $mediaRepository->expects($this->once())
            ->method('findLiveFileCandidatesByEdgeHashAndSize')
            ->with(self::EDGE_HASH, (int) $fileSize)
            ->willReturn(Result::successWithArray([[
                'media_file_id'  => 10,
                'edge_hash'      => self::EDGE_HASH,
                'file_path'      => $oldFilePath,
                'media_item_id'  => 10304,
                'media_title_id' => 101,
                'title_path'     => $titlePath,
            ]]));

        $titleMetadataParser->expects($this->once())
            ->method('parse')
            ->with($titlePath)
            ->willReturn($titleMetadata);

        $mediaTypeClassifier->expects($this->once())
            ->method('getMediaKind')
            ->with($filePath)
            ->willReturn(MediaKind::Series);

        $episodeParser->expects($this->once())
            ->method('parse')
            ->with(basename($filePath))
            ->willReturn(new EpisodeParseResult(1, [2]));

        $mediaWriteTransaction->expects($this->exactly(2))
            ->method('run')
            ->willReturnCallback(static fn(callable $operation) => $operation());

        $mediaLifecycleRepository->expects($this->once())
            ->method('softDeleteFile')
            ->with(10, $this->isString(), 'renamed')->willReturn(\App\Core\Models\Result::successWithInt(1));

        $mediaIdentityRepository->expects($this->once())
            ->method('findTitleByPath')
            ->with($titlePath)
            ->willReturn(Result::successWithArray(['id' => 200]));

        $mediaIdentityRepository->expects($this->never())->method('createTitle');

        $mediaIdentityRepository->expects($this->once())
            ->method('findOrCreateMediaVolume')
            ->with(200, 1, $this->isString())
            ->willReturn(250);

        $mediaIdentityRepository->expects($this->once())
            ->method('findOrCreateMediaEntry')
            ->with(200, 250, 2, $this->isString())
            ->willReturn(300);

        $mediaIdentityRepository->expects($this->once())
            ->method('lineOf')
            ->with(FilePlace::entries(200, [300]), $this->isString())
            ->willReturn(Result::successWithInt(400));

        $mediaLifecycleRepository->expects($this->once())
            ->method('insertMediaFile')
            ->with(400, $filePath, basename($filePath), 'mkv', (int) $fileSize, self::EDGE_HASH, (int) $fileMtime, $this->isString())
            ->willReturn(\App\Core\Models\Result::successWithInt(500));

        $mediainfoRepository->expects($this->once())
            ->method('relinkMediaFileId')
            ->with(10, 500)
            ->willReturn(\App\Core\Models\Result::successWithInt(1));

        $this->regenerableCleaner->expects($this->once())
            ->method('purgeReplaced')
            ->with(10, true)
            ->willReturn(Result::successWithArray(['mediainfo' => 0, 'mediamanager' => 0]));

        $liveFileSnapshotRepository->expects($this->once())
            ->method('markMissingLivePathsDeleted')
            ->with([], $this->isString())
            ->willReturn(\App\Core\Models\Result::successWithInt(0));

        $this->regenerableCleaner->expects($this->once())
            ->method('purgeByScope')
            ->with([dirname($filePath)], [])
            ->willReturn(Result::successWithArray(['mediainfo' => 0, 'mediamanager' => 0]));

        $mediainfoService->expects($this->never())
            ->method('populateForMediaFileIds');

        $servarrSyncService->expects($this->exactly(3))
            ->method('syncForceForDirectories')
            ->with([$this->tempDir], false)
            ->willReturn(new MediaManagerSyncStats());

        $scanner = $this->assembleScanner(
            $runOptions,
            $logger,
            $fileSearch,
            $mediaTypeClassifier,
            $titlePathResolver,
            $optionsFactory,
            $episodeParserFactory,
            $mediaRepository,
            $mediaLifecycleRepository,
            $mediaRemovalRepository,
            $mediaIdentityRepository,
            $liveFileSnapshotRepository,
            $mediaWriteTransaction,
            $scanTitlePathCache,
            $titleMetadataParser,
            $servarrSyncService,
            $mediainfoRepository,
            $mediainfoService,
            $this->regenerableCleaner,
            $classifier,
        );

        $statsResult = $scanner->scan(ScanGates::scanAndUpdate());
        $this->assertTrue($statsResult->isSuccess(), 'Scan should succeed: ' . $statsResult->getMessage());
        $stats = $statsResult->getValue();

        $this->assertSame(1, $stats->getRenamed());
        $this->assertSame(0, $stats->getMoved());
        $this->assertSame(1, $stats->getSlowPathChecks());
        $this->assertSame(1, $stats->getTotalScanned());
    }

    public function testAmbiguousSignatureMatchSkippedWhenSourceFileStillExists(): void
    {
        $newFilePath = $this->tempDir . '/new-location/movie.mkv';
        $oldFilePath = $this->tempDir . '/old-location/movie.mkv';

        mkdir(dirname($newFilePath), 0777, true);
        mkdir(dirname($oldFilePath), 0777, true);

        file_put_contents($newFilePath, 'the same content in both');
        file_put_contents($oldFilePath, 'the same content in both');

        $newFileSize = filesize($newFilePath);
        $newFileMtime = filemtime($newFilePath);

        self::assertNotFalse($newFileSize);
        self::assertNotFalse($newFileMtime);

        $titlePath = '/media/Videos/Some Movie (2023) {tmdb-5678}';
        $titleMetadata = new TitleMetadata($titlePath, 'Some Movie', 2023, null, 5678);

        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('getDirectories')->willReturn([]);
        $runOptions->method('getFiles')->willReturn([]);

        $logger = self::createStub(LoggerInterface::class);
        $fileSearch = $this->createMock(FileSearch::class);
        $mediaTypeClassifier = $this->createMock(MediaTypeClassifier::class);
        $titlePathResolver = self::createStub(TitlePathResolver::class);
        $optionsFactory = $this->createMock(LibraryOptionsFactory::class);
        $episodeParserFactory = $this->createMock(EpisodeParserFactory::class);
        $mediaRepository = $this->createMock(MediaFileRepository::class);
        // No live row lists a path, as a new file's insert first asks.
        $mediaRepository->method('liveRowOfPath')->willReturn(FileRowLookup::found(null));
        $mediaRepository->method('findReplacedFileByEdgeHashAndSize')->willReturn(Result::success());
        $mediaLifecycleRepository = $this->createMock(MediaFileLifecycleRepository::class);
        $mediaLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $mediaRemovalRepository = $this->createMock(MediaFileRemovalRepository::class);
        $mediaIdentityRepository = $this->createMock(MediaIdentityRepository::class);
        $liveFileSnapshotRepository = $this->createMock(LiveFileSnapshotRepository::class);
        $liveFileSnapshotRepository->method('missingButReplaced')->willReturn(\App\Core\Models\Result::successWithArray([]));
        $mediaWriteTransaction = $this->createMock(MediaWriteTransaction::class);
        $edgeHashProcessor = self::edgeHashes();
        $scanTitlePathCache = $this->createMock(ScanTitlePathCache::class);
        $titleMetadataParser = $this->createMock(TitleMetadataParser::class);
        $servarrSyncService = $this->createMock(MediaManagerScanCalls::class);
        $mediainfoRepository = $this->createMock(MediaInfoRepository::class);
        $mediainfoService = $this->createMock(MediaInfoService::class);
        $episodeParser = $this->createMock(EpisodeParser::class);
        $classifier = new FileChangeClassifier($logger, $mediaRepository, $mediaLifecycleRepository, $edgeHashProcessor, $scanTitlePathCache, new ResultHandler($logger), new \App\Library\Scanner\DirectoryNameIndex(), self::titleMakingFileRule());

        $optionsFactory->expects($this->atLeastOnce())
            ->method('create')
            ->willReturn(new LibraryScanOptions('/S(?P<season>\d{2})E(?P<start>\d{2})/i'));

        $episodeParserFactory->expects($this->atMost(1))
            ->method('create')
            ->willReturn($episodeParser);

        $fileSearch->expects($this->once())->method('search');
        $fileSearch->expects($this->once())
            ->method('getFiles')
            ->willReturn([$newFilePath]);

        $liveFileSnapshotRepository->expects($this->once())
            ->method('getLiveFileSnapshotForScope')
            ->willReturn($this->slowPathSnapshot([$oldFilePath => 10]));

        $mediaRemovalRepository->expects($this->once())
            ->method('dedupeDuplicateLivePathsInScope')
            ->willReturn(\App\Core\Models\Result::successWithArray(['count' => 0, 'purged_ids' => []]));

        // One more for the moved-title claim, which asks the title folder of each file the
        // database does not hold.
        $scanTitlePathCache->expects($this->exactly(2))
            ->method('resolve')
            ->with($newFilePath)
            ->willReturn($titlePath);

        $mediaRepository->expects($this->never())->method('hasLiveExactPathSizeMtime');

        $mediaRepository->expects($this->once())
            ->method('findLiveFileByPath')
            ->with($newFilePath)
            ->willReturn(FileRowLookup::found(null));

        $mediaRepository->expects($this->once())
            ->method('findLiveFileCandidatesByEdgeHashAndSize')
            ->with(self::EDGE_HASH, (int) $newFileSize)
            ->willReturn(Result::successWithArray([[
                'media_file_id'  => 10,
                'edge_hash'      => self::EDGE_HASH,
                'file_path'      => $oldFilePath,
                'media_item_id'  => 10304,
                'media_title_id' => 101,
                'title_path'     => '/media/Videos/OLD/Some Movie (2023) {tmdb-5678}',
            ]]));

        $titleMetadataParser->expects($this->once())
            ->method('parse')
            ->with($titlePath)
            ->willReturn($titleMetadata);

        $mediaTypeClassifier->expects($this->once())
            ->method('getMediaKind')
            ->with($newFilePath)
            ->willReturn(MediaKind::Movie);

        $episodeParser->expects($this->never())->method('parse');

        $mediaWriteTransaction->expects($this->exactly(2))
            ->method('run')
            ->willReturnCallback(static fn(callable $operation) => $operation());

        $mediaLifecycleRepository->expects($this->never())->method('softDeleteFile');
        $mediainfoRepository->expects($this->never())->method('relinkMediaFileId');

        $mediaIdentityRepository->expects($this->once())
            ->method('findTitleByPath')
            ->with($titlePath)
            ->willReturn(Result::successWithArray(['id' => 200]));

        $mediaIdentityRepository->expects($this->never())->method('createTitle');
        $mediaIdentityRepository->expects($this->never())->method('findOrCreateMediaVolume');

        $mediaIdentityRepository->expects($this->once())
            ->method('lineOf')
            ->with(FilePlace::film(200), $this->isString())
            ->willReturn(Result::successWithInt(400));

        $mediaLifecycleRepository->expects($this->once())
            ->method('insertMediaFile')
            ->with(400, $newFilePath, basename($newFilePath), 'mkv', (int) $newFileSize, self::EDGE_HASH, (int) $newFileMtime, $this->isString())
            ->willReturn(\App\Core\Models\Result::successWithInt(500));

        // The old file path is a false positive (still exists on disk), so it's
        // filtered from missingPaths before markMissingLivePathsDeleted is called.
        $liveFileSnapshotRepository->expects($this->once())
            ->method('markMissingLivePathsDeleted')
            ->with([], $this->isString())
            ->willReturn(\App\Core\Models\Result::successWithInt(0));

        $this->regenerableCleaner->expects($this->once())
            ->method('purgeByScope')
            ->willReturn(Result::successWithArray(['mediainfo' => 0, 'mediamanager' => 0]));

        $mediainfoService->expects($this->once())
            ->method('populateForMediaFileIds')
            ->with([500])
            ->willReturn([
                'processed' => 1,
                'refreshed' => 1,
                'skipped'   => 0,
                'failed'    => 0,
                'gone'      => 0,
            ]);

        $servarrSyncService->expects($this->exactly(3))
            ->method('syncForceForDirectories')
            ->with([dirname($newFilePath)], false)
            ->willReturn(new MediaManagerSyncStats());

        $scanner = $this->assembleScanner(
            $runOptions,
            $logger,
            $fileSearch,
            $mediaTypeClassifier,
            $titlePathResolver,
            $optionsFactory,
            $episodeParserFactory,
            $mediaRepository,
            $mediaLifecycleRepository,
            $mediaRemovalRepository,
            $mediaIdentityRepository,
            $liveFileSnapshotRepository,
            $mediaWriteTransaction,
            $scanTitlePathCache,
            $titleMetadataParser,
            $servarrSyncService,
            $mediainfoRepository,
            $mediainfoService,
            $this->regenerableCleaner,
            $classifier,
        );

        $statsResult = $scanner->scan(ScanGates::scanAndUpdate());
        $this->assertTrue($statsResult->isSuccess(), 'Scan should succeed: ' . $statsResult->getMessage());
        $stats = $statsResult->getValue();

        $this->assertSame(1, $stats->getNewFiles(), 'Ambiguous match should be treated as new file');
        $this->assertSame(0, $stats->getMoved());
        $this->assertSame(0, $stats->getRenamed());
        $this->assertSame(1, $stats->getSlowPathChecks());
        $this->assertSame(1, $stats->getTotalScanned());
    }

    /**
     * A file the scan cannot stat warns the first time, and logs at info while the record
     * says an earlier scan already reported it unchanged, so a dangling link is one Events row.
     */
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    public function testUnreadableFileStatsSkippedWithWarning(bool $news): void
    {
        // A folder entry that does not stat as a regular file, so its folder still lists it, as
        // a permissions fault leaves a file. A file its folder no longer lists is a replacement.
        $filePath = $this->tempDir . '/cannot-be-read.mkv';
        mkdir($filePath);

        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('getDirectories')->willReturn([]);
        $runOptions->method('getFiles')->willReturn([]);

        $logger = $this->createMock(LoggerInterface::class);
        $fileSearch = $this->createMock(FileSearch::class);
        $mediaTypeClassifier = self::createStub(MediaTypeClassifier::class);
        $titlePathResolver = self::createStub(TitlePathResolver::class);
        $optionsFactory = $this->createMock(LibraryOptionsFactory::class);
        $episodeParserFactory = $this->createMock(EpisodeParserFactory::class);
        $mediaRepository = $this->createMock(MediaFileRepository::class);
        // No live row lists a path, as a new file's insert first asks.
        $mediaRepository->method('liveRowOfPath')->willReturn(FileRowLookup::found(null));
        $mediaRepository->method('findReplacedFileByEdgeHashAndSize')->willReturn(Result::success());
        $mediaLifecycleRepository = $this->createMock(MediaFileLifecycleRepository::class);
        $mediaRemovalRepository = $this->createMock(MediaFileRemovalRepository::class);
        $mediaIdentityRepository = self::createStub(MediaIdentityRepository::class);
        $liveFileSnapshotRepository = $this->createMock(LiveFileSnapshotRepository::class);
        $liveFileSnapshotRepository->method('missingButReplaced')->willReturn(\App\Core\Models\Result::successWithArray([]));
        $mediaWriteTransaction = $this->createMock(MediaWriteTransaction::class);
        $edgeHashProcessor = $this->createMock(EdgeHashProcessor::class);
        $scanTitlePathCache = $this->createMock(ScanTitlePathCache::class);
        $titleMetadataParser = $this->createMock(TitleMetadataParser::class);
        $servarrSyncService = $this->createMock(MediaManagerScanCalls::class);
        $mediainfoRepository = $this->createMock(MediaInfoRepository::class);
        $mediainfoService = $this->createMock(MediaInfoService::class);
        $episodeParser = self::createStub(EpisodeParser::class);
        $classifier = new FileChangeClassifier($logger, $mediaRepository, $mediaLifecycleRepository, $edgeHashProcessor, $scanTitlePathCache, new ResultHandler($logger), new \App\Library\Scanner\DirectoryNameIndex(), self::titleMakingFileRule());

        $optionsFactory->expects($this->atLeastOnce())
            ->method('create')
            ->willReturn(new LibraryScanOptions('/S(?P<season>\d{2})E(?P<start>\d{2})/i'));

        $episodeParserFactory->expects($this->atMost(1))
            ->method('create')
            ->willReturn($episodeParser);

        $fileSearch->expects($this->once())->method('search');
        $fileSearch->expects($this->once())
            ->method('getFiles')
            ->willReturn([$filePath]);

        $liveFileSnapshotRepository->expects($this->once())
            ->method('getLiveFileSnapshotForScope')
            ->willReturn($this->slowPathSnapshot([$filePath => 1]));

        $mediaRemovalRepository->expects($this->once())
            ->method('dedupeDuplicateLivePathsInScope')
            ->willReturn(\App\Core\Models\Result::successWithArray(['count' => 0, 'purged_ids' => []]));

        $scanTitlePathCache->expects($this->never())->method('resolve');
        $mediaRepository->expects($this->never())->method('hasLiveExactPathSizeMtime');
        $mediaRepository->expects($this->never())->method('findLiveFileByPath');
        $mediaRepository->expects($this->never())->method('findLiveFileCandidatesByEdgeHashAndSize');
        $edgeHashProcessor->expects($this->never())->method('calculate');
        $titleMetadataParser->expects($this->never())->method('parse');
        $mediaLifecycleRepository->expects($this->never())->method('softDeleteFile');
        $mediaLifecycleRepository->expects($this->never())->method('insertMediaFile');

        $mediaWriteTransaction->expects($this->once())
            ->method('run')
            ->willReturnCallback(static fn(callable $operation) => $operation());

        $liveFileSnapshotRepository->expects($this->once())
            ->method('markMissingLivePathsDeleted')
            ->with([], $this->isString())
            ->willReturn(\App\Core\Models\Result::successWithInt(0));

        $this->regenerableCleaner->expects($this->once())
            ->method('purgeByScope')
            ->willReturn(Result::successWithArray(['mediainfo' => 0, 'mediamanager' => 0]));

        $mediainfoRepository->expects($this->once())
            ->method('getLiveMediaFileIdsWithoutMediaInfo')
            ->willReturn([]);

        $mediainfoService->expects($this->never())
            ->method('populateForMediaFileIds');

        $servarrSyncService->expects($this->exactly(3))
            ->method('syncForceForDirectories')
            ->with([$this->tempDir], false)
            ->willReturn(new MediaManagerSyncStats());

        // The line is logged through log(), because its level depends on whether an earlier
        // scan already reported this file.
        $lines = [LogLevel::Warning->value => [], LogLevel::Info->value => []];
        $logger->method('log')->willReturnCallback(static function (LogLevel $level, string|array $message) use (&$lines): void {
            $text = is_array($message) ? implode("\n", array_map(static fn(mixed $line): string => \App\Core\Utils\Cast::toString($line), $message)) : $message;
            if (str_contains($text, 'Cannot read file stats')) {
                $lines[$level->value][] = $text;
            }
        });
        $logger->expects($this->never())->method('warning');
        $unreadableFiles = $this->createMock(\App\Library\Scanner\UnreadableFileRecord::class);
        $unreadableFiles->expects($this->once())->method('remember')->willReturn(Result::successWithBool($news));
        $unreadableFiles->expects($this->once())->method('forgetUnreported')
            ->with(self::anything(), self::callback(static fn(array $paths): bool => count($paths) === 1))
            ->willReturn(Result::successWithInt(0));

        $scanner = $this->assembleScanner(
            $runOptions,
            $logger,
            $fileSearch,
            $mediaTypeClassifier,
            $titlePathResolver,
            $optionsFactory,
            $episodeParserFactory,
            $mediaRepository,
            $mediaLifecycleRepository,
            $mediaRemovalRepository,
            $mediaIdentityRepository,
            $liveFileSnapshotRepository,
            $mediaWriteTransaction,
            $scanTitlePathCache,
            $titleMetadataParser,
            $servarrSyncService,
            $mediainfoRepository,
            $mediainfoService,
            $this->regenerableCleaner,
            $classifier,
            unreadableFiles: $unreadableFiles,
        );

        $statsResult = $scanner->scan(ScanGates::scanAndUpdate());
        $this->assertTrue($statsResult->isSuccess(), 'Scan should succeed: ' . $statsResult->getMessage());
        $stats = $statsResult->getValue();

        $this->assertSame(1, $stats->getTotalScanned());
        $this->assertSame(0, $stats->getFastPathHits());
        $this->assertSame(0, $stats->getSlowPathChecks());
        $this->assertSame(0, $stats->getNewFiles());
        $this->assertCount($news ? 1 : 0, $lines[LogLevel::Warning->value]);
        $this->assertCount($news ? 0 : 1, $lines[LogLevel::Info->value]);
    }

    public function testScopedServarrSyncUsesSyncForceForDirectories(): void
    {
        $filePath = $this->tempDir . '/movie-in-scoped-dir.mkv';
        file_put_contents($filePath, 'content');

        $fileSize = filesize($filePath);
        $fileMtime = filemtime($filePath);

        self::assertNotFalse($fileSize);
        self::assertNotFalse($fileMtime);

        $titlePath = '/media/Videos/Scoped Movie (2024) {tmdb-9999}';
        // A directory that really exists: the scan's scope pre-flight refuses to reconcile a
        // configured root that is not on disk, so a fictional '/media/Videos' scope would now
        // fail the run before this test's Servarr assertion is ever reached.
        $rawDir = $this->tempDir;
        // …and the pre-flight SPELLS it as well as checking it. The scope has to carry the
        // form everything downstream compares against stored rows
        // ({@see \App\Library\Scanner\ScanScopeResolver}), which is one separator
        // convention throughout. $tempDir is built by concatenating '/' onto
        // sys_get_temp_dir(), so on Windows the raw value is mixed-separator. That
        // resolution is the contract here; asserting on the raw string would be asserting
        // that it never happened.
        $scopedDir = PathNormalizer::normalize((string) realpath($rawDir));

        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('getDirectories')->willReturn([$rawDir]);
        $runOptions->method('getFiles')->willReturn([]);

        $logger = self::createStub(LoggerInterface::class);
        $fileSearch = $this->createMock(FileSearch::class);
        $mediaTypeClassifier = self::createStub(MediaTypeClassifier::class);
        $titlePathResolver = $this->createMock(TitlePathResolver::class);
        $optionsFactory = $this->createMock(LibraryOptionsFactory::class);
        $episodeParserFactory = $this->createMock(EpisodeParserFactory::class);
        $mediaRepository = $this->createMock(MediaFileRepository::class);
        // No live row lists a path, as a new file's insert first asks.
        $mediaRepository->method('liveRowOfPath')->willReturn(FileRowLookup::found(null));
        $mediaRepository->method('findReplacedFileByEdgeHashAndSize')->willReturn(Result::success());
        $mediaLifecycleRepository = $this->createMock(MediaFileLifecycleRepository::class);
        $mediaRemovalRepository = $this->createMock(MediaFileRemovalRepository::class);
        $mediaIdentityRepository = self::createStub(MediaIdentityRepository::class);
        $liveFileSnapshotRepository = $this->createMock(LiveFileSnapshotRepository::class);
        $liveFileSnapshotRepository->method('missingButReplaced')->willReturn(\App\Core\Models\Result::successWithArray([]));
        $mediaWriteTransaction = $this->createMock(MediaWriteTransaction::class);
        $edgeHashProcessor = self::edgeHashes();
        $scanTitlePathCache = $this->createMock(ScanTitlePathCache::class);
        $titleMetadataParser = self::createStub(TitleMetadataParser::class);
        $servarrSyncService = $this->createMock(MediaManagerScanCalls::class);
        $mediainfoRepository = $this->createMock(MediaInfoRepository::class);
        $mediainfoService = $this->createMock(MediaInfoService::class);
        $episodeParser = self::createStub(EpisodeParser::class);
        $classifier = new FileChangeClassifier($logger, $mediaRepository, $mediaLifecycleRepository, $edgeHashProcessor, $scanTitlePathCache, new ResultHandler($logger), new \App\Library\Scanner\DirectoryNameIndex(), self::titleMakingFileRule());

        $optionsFactory->expects($this->atLeastOnce())
            ->method('create')
            ->willReturn(new LibraryScanOptions('/S(?P<season>\d{2})E(?P<start>\d{2})/i'));

        $episodeParserFactory->expects($this->atMost(1))
            ->method('create')
            ->willReturn($episodeParser);

        $fileSearch->expects($this->once())->method('search');
        $fileSearch->expects($this->once())
            ->method('getFiles')
            ->willReturn([$filePath]);

        $liveFileSnapshotRepository->expects($this->once())
            ->method('getLiveFileSnapshotForScope')
            ->willReturn($this->fastPathSnapshot($filePath, 1, (int) $fileSize, (int) $fileMtime, $titlePath));

        $mediaRemovalRepository->expects($this->once())
            ->method('dedupeDuplicateLivePathsInScope')
            ->willReturn(\App\Core\Models\Result::successWithArray(['count' => 0, 'purged_ids' => []]));

        $scanTitlePathCache->expects($this->once())
            ->method('resolve')
            ->with($filePath)
            ->willReturn($titlePath);

        $mediaRepository->expects($this->never())->method('hasLiveExactPathSizeMtime');

        $mediaWriteTransaction->expects($this->once())
            ->method('run')
            ->willReturnCallback(static fn(callable $operation) => $operation());

        $liveFileSnapshotRepository->expects($this->once())
            ->method('markMissingLivePathsDeleted')
            ->with([], $this->isString())
            ->willReturn(\App\Core\Models\Result::successWithInt(0));

        $this->regenerableCleaner->expects($this->once())
            ->method('purgeByScope')
            ->willReturn(Result::successWithArray(['mediainfo' => 0, 'mediamanager' => 0]));

        $mediainfoRepository->expects($this->once())
            ->method('getLiveMediaFileIdsWithoutMediaInfo')
            ->willReturn([]);

        $mediainfoService->expects($this->never())
            ->method('populateForMediaFileIds');

        $titlePathResolver->expects($this->once())
            ->method('getTitlePath')
            ->with($scopedDir)
            ->willReturn($scopedDir);

        $servarrSyncService->expects($this->never())
            ->method('syncForce');

        $servarrSyncService->expects($this->exactly(3))
            ->method('syncForceForDirectories')
            ->with([$scopedDir], false)
            ->willReturn(new MediaManagerSyncStats());

        $scanner = $this->assembleScanner(
            $runOptions,
            $logger,
            $fileSearch,
            $mediaTypeClassifier,
            $titlePathResolver,
            $optionsFactory,
            $episodeParserFactory,
            $mediaRepository,
            $mediaLifecycleRepository,
            $mediaRemovalRepository,
            $mediaIdentityRepository,
            $liveFileSnapshotRepository,
            $mediaWriteTransaction,
            $scanTitlePathCache,
            $titleMetadataParser,
            $servarrSyncService,
            $mediainfoRepository,
            $mediainfoService,
            $this->regenerableCleaner,
            $classifier,
        );

        $statsResult = $scanner->scan(ScanGates::scanAndUpdate());
        $this->assertTrue($statsResult->isSuccess(), 'Scan should succeed. Failure: ' . ($statsResult->isFailure() ? $statsResult->getMessage() : 'none'));
        $stats = $statsResult->getValue();

        $this->assertSame(1, $stats->getTotalScanned());
        $this->assertSame(1, $stats->getFastPathHits());
    }

    /**
     * Regression test: under ScanGates::scanAndUpdate() (reconcileFiles +
     * populateMediaInfo + forcePopulateServarr. The default CLI preset),
     * a newly discovered file gets mediainfo populated inline during the
     * scan, then Servarr must be force-synced for its title exactly ONCE
     * (via the dedicated runForceServarrPhase covering the full scope),
     * never as a duplicate inline sync from runPopulateMediaInfoPhase.
     */
    public function testScanAndUpdateDoesNotDoubleSyncServarrForNewlyTouchedTitle(): void
    {
        $filePath = $this->tempDir . '/New Movie (2024).mkv';
        file_put_contents($filePath, 'new file content');

        $fileSize = filesize($filePath);
        $fileMtime = filemtime($filePath);

        self::assertNotFalse($fileSize);
        self::assertNotFalse($fileMtime);

        $titlePath = '/media/Videos/New Movie (2024) {tmdb-4242}';
        $titleMetadata = new TitleMetadata($titlePath, 'New Movie', 2024, null, 4242);

        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('getDirectories')->willReturn([]);
        $runOptions->method('getFiles')->willReturn([]);

        $logger = self::createStub(LoggerInterface::class);
        $fileSearch = $this->createMock(FileSearch::class);
        $mediaTypeClassifier = $this->createMock(MediaTypeClassifier::class);
        $titlePathResolver = $this->createMock(TitlePathResolver::class);
        $optionsFactory = $this->createMock(LibraryOptionsFactory::class);
        $episodeParserFactory = $this->createMock(EpisodeParserFactory::class);
        $mediaRepository = $this->createMock(MediaFileRepository::class);
        // No live row lists a path, as a new file's insert first asks.
        $mediaRepository->method('liveRowOfPath')->willReturn(FileRowLookup::found(null));
        $mediaRepository->method('findReplacedFileByEdgeHashAndSize')->willReturn(Result::success());
        $mediaLifecycleRepository = $this->createMock(MediaFileLifecycleRepository::class);
        $mediaLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $mediaRemovalRepository = $this->createMock(MediaFileRemovalRepository::class);
        $mediaIdentityRepository = $this->createMock(MediaIdentityRepository::class);
        $liveFileSnapshotRepository = $this->createMock(LiveFileSnapshotRepository::class);
        $liveFileSnapshotRepository->method('missingButReplaced')->willReturn(\App\Core\Models\Result::successWithArray([]));
        $mediaWriteTransaction = $this->createMock(MediaWriteTransaction::class);
        $edgeHashProcessor = self::edgeHashes();
        $scanTitlePathCache = $this->createMock(ScanTitlePathCache::class);
        $titleMetadataParser = $this->createMock(TitleMetadataParser::class);
        $servarrSyncService = $this->createMock(MediaManagerScanCalls::class);
        $mediainfoRepository = $this->createMock(MediaInfoRepository::class);
        $mediainfoService = $this->createMock(MediaInfoService::class);
        $episodeParser = $this->createMock(EpisodeParser::class);
        $classifier = new FileChangeClassifier($logger, $mediaRepository, $mediaLifecycleRepository, $edgeHashProcessor, $scanTitlePathCache, new ResultHandler($logger), new \App\Library\Scanner\DirectoryNameIndex(), self::titleMakingFileRule());

        $optionsFactory->expects($this->atLeastOnce())
            ->method('create')
            ->willReturn(new LibraryScanOptions('/S(?P<season>\d{2})E(?P<start>\d{2})/i'));

        $episodeParserFactory->expects($this->atMost(1))
            ->method('create')
            ->willReturn($episodeParser);

        $fileSearch->expects($this->once())->method('search');
        $fileSearch->expects($this->once())
            ->method('getFiles')
            ->willReturn([$filePath]);

        $liveFileSnapshotRepository->expects($this->once())
            ->method('getLiveFileSnapshotForScope')
            ->willReturn($this->slowPathSnapshot([]));

        $mediaRemovalRepository->expects($this->once())
            ->method('dedupeDuplicateLivePathsInScope')
            ->willReturn(\App\Core\Models\Result::successWithArray(['count' => 0, 'purged_ids' => []]));

        // resolve() is called once by the classifier and once more by the
        // touched-title-path resolution loop in runPopulateMediaInfoPhase.
        // One more for the moved-title claim, which asks the title folder of each file the
        // database does not hold.
        $scanTitlePathCache->expects($this->exactly(3))
            ->method('resolve')
            ->with($filePath)
            ->willReturn($titlePath);

        $mediaRepository->expects($this->never())->method('hasLiveExactPathSizeMtime');

        $mediaRepository->expects($this->once())
            ->method('findLiveFileByPath')
            ->with($filePath)
            ->willReturn(FileRowLookup::found(null));

        $mediaRepository->expects($this->once())
            ->method('findLiveFileCandidatesByEdgeHashAndSize')
            ->with(self::EDGE_HASH, (int) $fileSize)
            ->willReturn(Result::successWithArray([]));

        $titleMetadataParser->expects($this->once())
            ->method('parse')
            ->with($titlePath)
            ->willReturn($titleMetadata);

        $mediaTypeClassifier->expects($this->once())
            ->method('getMediaKind')
            ->with($filePath)
            ->willReturn(MediaKind::Movie);

        $episodeParser->expects($this->never())->method('parse');

        $mediaWriteTransaction->expects($this->exactly(2))
            ->method('run')
            ->willReturnCallback(static fn(callable $operation) => $operation());

        $mediaIdentityRepository->expects($this->once())
            ->method('findTitleByPath')
            ->with($titlePath)
            ->willReturn(Result::success());

        $mediaIdentityRepository->expects($this->once())
            ->method('createTitle')
            ->willReturn(\App\Core\Models\Result::successWithInt(200));

        $mediaIdentityRepository->expects($this->once())
            ->method('lineOf')
            ->with(FilePlace::film(200), $this->isString())
            ->willReturn(Result::successWithInt(400));

        $mediaLifecycleRepository->expects($this->once())
            ->method('insertMediaFile')
            ->with(400, $filePath, basename($filePath), 'mkv', (int) $fileSize, self::EDGE_HASH, (int) $fileMtime, $this->isString())
            ->willReturn(\App\Core\Models\Result::successWithInt(500));

        $liveFileSnapshotRepository->expects($this->once())
            ->method('markMissingLivePathsDeleted')
            ->with([], $this->isString())
            ->willReturn(\App\Core\Models\Result::successWithInt(0));

        $this->regenerableCleaner->expects($this->once())
            ->method('purgeByScope')
            ->with([$this->tempDir], [])
            ->willReturn(Result::successWithArray(['mediainfo' => 0, 'mediamanager' => 0]));

        $mediainfoRepository->expects($this->once())
            ->method('getLiveMediaFileIdsWithoutMediaInfo')
            ->willReturn([]);

        // Simulate the MediaInfoService actually processing the new file and
        // firing the 'after' stage callback, so runPopulateMediaInfoPhase's
        // touched-title-path tracking is populated (the existing suite never
        // exercised this because its mocks never invoke the callback).
        $mediainfoService->expects($this->once())
            ->method('populateForMediaFileIds')
            ->with([500])
            ->willReturnCallback(function (array $ids, callable $onFilePopulated): array {
                $onFilePopulated($ids[0], 'before');
                $onFilePopulated($ids[0], 'after');
                return ['processed' => 1, 'refreshed' => 1, 'skipped' => 0, 'failed' => 0, 'gone' => 0];
            });

        $mediaRepository->expects($this->once())
            ->method('findFilePathsByIds')
            ->with([500])
            ->willReturn(Result::successWithArray([500 => $filePath]));

        $titlePathResolver->expects($this->once())
            ->method('getTitlePath')
            ->with($this->tempDir)
            ->willReturn($this->tempDir);

        // The crux of the regression: exactly ONE force-sync call for the
        // whole scan, not one inline (for the touched title) plus one more
        // from the dedicated forcePopulateServarr phase.
        $servarrSyncService->expects($this->exactly(3))
            ->method('syncForceForDirectories')
            ->with([$this->tempDir], false)
            ->willReturn(new MediaManagerSyncStats());

        $scanner = $this->assembleScanner(
            $runOptions,
            $logger,
            $fileSearch,
            $mediaTypeClassifier,
            $titlePathResolver,
            $optionsFactory,
            $episodeParserFactory,
            $mediaRepository,
            $mediaLifecycleRepository,
            $mediaRemovalRepository,
            $mediaIdentityRepository,
            $liveFileSnapshotRepository,
            $mediaWriteTransaction,
            $scanTitlePathCache,
            $titleMetadataParser,
            $servarrSyncService,
            $mediainfoRepository,
            $mediainfoService,
            $this->regenerableCleaner,
            $classifier,
        );

        $statsResult = $scanner->scan(ScanGates::scanAndUpdate());
        $this->assertTrue($statsResult->isSuccess(), 'Scan should succeed. Failure: ' . ($statsResult->isFailure() ? $statsResult->getMessage() : 'none'));
        $stats = $statsResult->getValue();

        $this->assertSame(1, $stats->getNewFiles());
    }

    // Scope pre-flight

    // Reported as "a library scan for a path that does not exist never errors and never
    // quits. It just looks hung". Two separate faults produced that, and only the second
    // lives here: a missing library path used to kill the CLI boot before the task worker
    // could record anything (see DirectoryValidatorTest), and a scan that DID reach the
    // scanner treated a nonexistent directory as a directory that happens to be empty.

    // The second is the dangerous half. The walk finds nothing under a missing root while
    // the live snapshot still holds every row it ever had, so every one of those rows lands
    // in the missing-path index and is soft-deleted. A whole library "cleaned up" because
    // a mount was offline or a config.json came from another host.

    /**
     * A force-Servarr run over one title folder walks no files, so its file counters are zero.
     * Its closing sentence names what the Sonarr pass refreshed rather than saying no files were
     * found, which is what "Get Latest from Media Managers" reported in the lab on 2026-10-09.
     */
    public function testAForceServarrRunClosesOnTheTitlesItRefreshedRatherThanOnNoFilesFound(): void
    {
        $scopedDir = PathNormalizer::normalize((string) realpath($this->tempDir));

        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDirectories')->willReturn([$this->tempDir]);
        $runOptions->method('getFiles')->willReturn([]);
        $logger = self::createStub(LoggerInterface::class);

        $fileSearch = $this->createMock(FileSearch::class);
        $fileSearch->expects($this->never())->method('search');

        $optionsFactory = self::createStub(LibraryOptionsFactory::class);
        $optionsFactory->method('create')->willReturn(new LibraryScanOptions('/S(?P<season>\d{2})E(?P<start>\d{2})/i'));
        $episodeParserFactory = self::createStub(EpisodeParserFactory::class);
        $episodeParserFactory->method('create')->willReturn(self::createStub(EpisodeParser::class));
        $titlePathResolver = self::createStub(TitlePathResolver::class);
        $titlePathResolver->method('getTitlePath')->willReturn($scopedDir);
        $mediaRepository = self::createStub(MediaFileRepository::class);
        // No live row lists a path, as a new file's insert first asks.
        $mediaRepository->method('liveRowOfPath')->willReturn(FileRowLookup::found(null));
        $mediaRepository->method('findReplacedFileByEdgeHashAndSize')->willReturn(Result::success());
        $mediaLifecycleRepository = self::createStub(MediaFileLifecycleRepository::class);
        $scanTitlePathCache = self::createStub(ScanTitlePathCache::class);

        // Sonarr owns the title and answers it unchanged. Radarr and Lidarr own nothing here.
        $servarrSyncService = self::createStub(MediaManagerScanCalls::class);
        $servarrSyncService->method('syncForceForDirectories')->willReturnCallback(
            static function (array $prefixes, bool $bulk = false, mixed $progress = null, array $skip = [], mixed $merge = null, ?string $onlyType = null): MediaManagerSyncStats {
                $stats = new MediaManagerSyncStats();
                if ($onlyType === 'sonarr') {
                    $stats->recordSyncedTitle(1, false);
                }

                return $stats;
            },
        );

        $scanner = $this->assembleScanner(
            $runOptions,
            $logger,
            $fileSearch,
            self::createStub(MediaTypeClassifier::class),
            $titlePathResolver,
            $optionsFactory,
            $episodeParserFactory,
            $mediaRepository,
            $mediaLifecycleRepository,
            self::createStub(MediaFileRemovalRepository::class),
            self::createStub(MediaIdentityRepository::class),
            self::createStub(LiveFileSnapshotRepository::class),
            self::createStub(MediaWriteTransaction::class),
            $scanTitlePathCache,
            self::createStub(TitleMetadataParser::class),
            $servarrSyncService,
            self::createStub(MediaInfoRepository::class),
            self::createStub(MediaInfoService::class),
            $this->regenerableCleaner,
            new FileChangeClassifier($logger, $mediaRepository, $mediaLifecycleRepository, self::edgeHashes(), $scanTitlePathCache, new ResultHandler($logger), new \App\Library\Scanner\DirectoryNameIndex(), self::titleMakingFileRule()),
        );

        $result = $scanner->scan(ScanGates::forcePopulateServarr());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $stats = $result->getValue();
        self::assertTrue($stats->isEnrichmentOnly());
        self::assertSame(0, $stats->getTotalScanned());
        self::assertSame(
            '1 title refreshed from Sonarr, none changed.',
            \App\Library\Scanner\ScanOutcomeSentence::forStats($stats),
        );
    }

    /**
     * A scan whose entire scope is off-machine must fail, and must fail before touching
     * the database. The old behavior was `Scanned=0` reported as success.
     */
    public function testScanOfDirectoriesThatDoNotExistFailsInsteadOfReportingAnEmptySuccess(): void
    {
        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('getDirectories')->willReturn(['/mnt/user/media/Movies']);
        $runOptions->method('getFiles')->willReturn([]);

        $logger = self::createStub(LoggerInterface::class);
        $fileSearch = $this->createMock(FileSearch::class);
        $liveFileSnapshotRepository = $this->createMock(LiveFileSnapshotRepository::class);
        $liveFileSnapshotRepository->method('missingButReplaced')->willReturn(\App\Core\Models\Result::successWithArray([]));
        $mediaRepository = $this->createMock(MediaFileRepository::class);
        // No live row lists a path, as a new file's insert first asks.
        $mediaRepository->method('liveRowOfPath')->willReturn(FileRowLookup::found(null));
        $mediaRepository->method('findReplacedFileByEdgeHashAndSize')->willReturn(Result::success());
        $mediaLifecycleRepository = $this->createMock(MediaFileLifecycleRepository::class);
        $mediaRemovalRepository = $this->createMock(MediaFileRemovalRepository::class);
        $mediainfoService = $this->createMock(MediaInfoService::class);
        $servarrSyncService = $this->createMock(MediaManagerScanCalls::class);

        // Nothing may run: not the walk, not the snapshot, and above all not the
        // soft-delete the missing scope would otherwise feed.
        $fileSearch->expects($this->never())->method('search');
        $fileSearch->expects($this->never())->method('searchScope');
        $liveFileSnapshotRepository->expects($this->never())->method('getLiveFileSnapshotForScope');
        $liveFileSnapshotRepository->expects($this->never())->method('markMissingLivePathsDeleted');
        $mediaRemovalRepository->expects($this->never())->method('dedupeDuplicateLivePathsInScope');
        $mediainfoService->expects($this->never())->method('populateForMediaFileIds');
        $servarrSyncService->expects($this->never())->method('syncForceForDirectories');

        $scanner = $this->assembleScanner(
            $runOptions,
            $logger,
            $fileSearch,
            self::createStub(MediaTypeClassifier::class),
            self::createStub(TitlePathResolver::class),
            self::createStub(LibraryOptionsFactory::class),
            self::createStub(EpisodeParserFactory::class),
            $mediaRepository,
            $mediaLifecycleRepository,
            $mediaRemovalRepository,
            self::createStub(MediaIdentityRepository::class),
            $liveFileSnapshotRepository,
            self::createStub(MediaWriteTransaction::class),
            self::createStub(ScanTitlePathCache::class),
            self::createStub(TitleMetadataParser::class),
            $servarrSyncService,
            self::createStub(MediaInfoRepository::class),
            $mediainfoService,
            $this->regenerableCleaner,
            new FileChangeClassifier(
                $logger,
                $mediaRepository,
                $mediaLifecycleRepository,
                self::edgeHashes(),
                self::createStub(ScanTitlePathCache::class),
                new ResultHandler($logger),
                new \App\Library\Scanner\DirectoryNameIndex(),
                self::titleMakingFileRule(),
            ),
        );

        $statsResult = $scanner->scan(ScanGates::scan());

        self::assertTrue($statsResult->isFailure(), 'A scan of a path that does not exist must not report success.');
        self::assertStringContainsString('/mnt/user/media/Movies', $statsResult->getMessage());
    }

    /**
     * One root offline out of several: the scan still runs, but the offline root never
     * reaches the snapshot, which is the query whose result becomes the soft-delete list.
     */
    public function testAnOfflineDirectoryIsDroppedFromTheScopeTheSnapshotIsBuiltFrom(): void
    {
        $filePath = $this->tempDir . '/Present Movie (2024).mkv';
        file_put_contents($filePath, 'content');

        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('getDirectories')->willReturn([$this->tempDir, '/mnt/user/media/Movies']);
        $runOptions->method('getFiles')->willReturn([]);

        $logger = self::createStub(LoggerInterface::class);
        $fileSearch = $this->createMock(FileSearch::class);
        $liveFileSnapshotRepository = $this->createMock(LiveFileSnapshotRepository::class);
        $liveFileSnapshotRepository->method('missingButReplaced')->willReturn(\App\Core\Models\Result::successWithArray([]));
        $mediaRepository = self::createStub(MediaFileRepository::class);
        // No live row lists a path, as a new file's insert first asks.
        $mediaRepository->method('liveRowOfPath')->willReturn(FileRowLookup::found(null));
        $mediaRepository->method('findReplacedFileByEdgeHashAndSize')->willReturn(Result::success());
        $mediaLifecycleRepository = self::createStub(MediaFileLifecycleRepository::class);
        $mediaRemovalRepository = self::createStub(MediaFileRemovalRepository::class);
        $scanTitlePathCache = self::createStub(ScanTitlePathCache::class);
        $optionsFactory = self::createStub(LibraryOptionsFactory::class);
        $episodeParserFactory = self::createStub(EpisodeParserFactory::class);

        $optionsFactory->method('create')
            ->willReturn(new LibraryScanOptions('/S(?P<season>\d{2})E(?P<start>\d{2})/i'));
        $episodeParserFactory->method('create')->willReturn(self::createStub(EpisodeParser::class));
        $scanTitlePathCache->method('resolve')->willReturn($this->tempDir);

        // A narrowed scope cannot go through search(), which would re-read the configured
        // scope from Config and walk straight back into the dropped directory.
        $fileSearch->expects($this->never())->method('search');
        // The planner hands the walk its normalized copy of the scope (realpath +
        // DIRECTORY_SEPARATOR), so the expectation names that form, not the raw config one.
        $normalizedTempDir = ScanScopeNormalizer::normalizeDirectory([], $this->tempDir);
        $fileSearch->expects($this->once())
            ->method('searchScope')
            ->with([$normalizedTempDir], []);
        $fileSearch->method('getFiles')->willReturn([$filePath]);

        $liveFileSnapshotRepository->expects($this->once())
            ->method('getLiveFileSnapshotForScope')
            ->with([$normalizedTempDir], [])
            ->willReturn($this->fastPathSnapshot(
                $filePath,
                1,
                (int) filesize($filePath),
                (int) filemtime($filePath),
                $this->tempDir,
            ));
        $liveFileSnapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $mediaRemovalRepository->method('dedupeDuplicateLivePathsInScope')
            ->willReturn(\App\Core\Models\Result::successWithArray(['count' => 0, 'purged_ids' => []]));
        $this->regenerableCleaner->method('purgeByScope')
            ->willReturn(Result::successWithArray(['mediainfo' => 0, 'mediamanager' => 0]));

        $mediainfoRepository = self::createStub(MediaInfoRepository::class);
        $mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([]);

        $writeTransaction = self::createStub(MediaWriteTransaction::class);
        $writeTransaction->method('run')->willReturnCallback(static fn(callable $op) => $op());

        $scanner = $this->assembleScanner(
            $runOptions,
            $logger,
            $fileSearch,
            self::createStub(MediaTypeClassifier::class),
            self::createStub(TitlePathResolver::class),
            $optionsFactory,
            $episodeParserFactory,
            $mediaRepository,
            $mediaLifecycleRepository,
            $mediaRemovalRepository,
            self::createStub(MediaIdentityRepository::class),
            $liveFileSnapshotRepository,
            $writeTransaction,
            $scanTitlePathCache,
            self::createStub(TitleMetadataParser::class),
            self::createStub(MediaManagerScanCalls::class),
            $mediainfoRepository,
            self::createStub(MediaInfoService::class),
            $this->regenerableCleaner,
            new FileChangeClassifier(
                $logger,
                $mediaRepository,
                $mediaLifecycleRepository,
                self::edgeHashes(),
                $scanTitlePathCache,
                new ResultHandler($logger),
                new \App\Library\Scanner\DirectoryNameIndex(),
                self::titleMakingFileRule(),
            ),
        );

        $statsResult = $scanner->scan(ScanGates::scan());

        self::assertTrue($statsResult->isSuccess(), 'Failure: ' . $statsResult->getMessage());
        $stats = $statsResult->getValue();
        self::assertInstanceOf(\App\Library\Models\ScanStats::class, $stats);
        self::assertSame(1, $stats->getFastPathHits());
        self::assertSame(0, $stats->getMissing(), 'The offline root contributed no vanished files.');
    }

    /**
     * A sidecar the walk hands over before its video is placed on the episode's item at once,
     * and the scan creates no item for the show.
     *
     * A companion file may find an entry item and may never create one, which is what stops a
     * `.part` minting an episode. The walk is sorted, and `…-GROUP.en.srt` sorts before
     * `…-GROUP.mkv`. Resolved in that order the subtitle found no season 1 and created the
     * title's own item, and the companion pass then moved it and left that item empty, 58
     * times on production's first scan. The repository here answers as the database does, so
     * season 1 exists only once the video has created it.
     */
    public function testASidecarWalkedBeforeItsVideoIsPlacedOnTheEpisodeAndNoTitleItemIsCreated(): void
    {
        $subtitlePath = $this->tempDir . '/Show - S01E01 - Name-GROUP.en.srt';
        $videoPath = $this->tempDir . '/Show - S01E01 - Name-GROUP.mkv';
        file_put_contents($subtitlePath, 'subtitle payload');
        file_put_contents($videoPath, 'video payload');
        $walked = [$videoPath, $subtitlePath];
        sort($walked);
        self::assertSame([$subtitlePath, $videoPath], $walked, 'the sorted walk hands the subtitle over first');

        $titlePath = '/media/Series/Show (2026) {tvdb-1}';
        $mediaIdentityRepository = $this->createMock(MediaIdentityRepository::class);
        $mediaIdentityRepository->method('findLiveVideosNamed')->willReturn(Result::successWithArray([]));
        $mediaRepository = $this->createMock(MediaFileRepository::class);
        // No live row lists a path, as a new file's insert first asks.
        $mediaRepository->method('liveRowOfPath')->willReturn(FileRowLookup::found(null));
        $mediaRepository->method('findReplacedFileByEdgeHashAndSize')->willReturn(Result::success());
        $mediaLifecycleRepository = $this->createMock(MediaFileLifecycleRepository::class);
        $mediaLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $mediaRemovalRepository = $this->createMock(MediaFileRemovalRepository::class);

        $seasonCreated = false;
        $mediaIdentityRepository->method('findOrCreateMediaVolume')->willReturnCallback(static function () use (&$seasonCreated): int {
            $seasonCreated = true;

            return 250;
        });
        $mediaIdentityRepository->method('findMediaVolume')->willReturnCallback(
            static function () use (&$seasonCreated): Result {
                return Result::successWithNullableInt($seasonCreated ? 250 : null);
            },
        );
        $mediaIdentityRepository->method('findMediaEntry')->willReturn(Result::successWithNullableInt(300));
        $mediaIdentityRepository->method('findOrCreateMediaEntry')->willReturn(300);
        $mediaIdentityRepository->method('lineOf')->willReturnCallback(static fn(FilePlace $place): Result => Result::successWithInt($place->isSideFile ? 402 : 401));
        $mediaIdentityRepository->method('findTitleIdentitiesByPaths')
            ->willReturn(Result::successWithArray([$titlePath => ['id' => 200, 'music' => false]]));

        $mediaRepository->method('findLiveSideFilesWithoutVideo')->willReturn(Result::successWithArray([]));
        $mediaLifecycleRepository->expects($this->never())->method('relinkMediaFileItem');

        $scanner = $this->assembleReclaimScanner($walked, $titlePath, $mediaIdentityRepository, $mediaRepository, $mediaLifecycleRepository, $mediaRemovalRepository);

        $statsResult = $scanner->scan(ScanGates::scan());

        self::assertTrue($statsResult->isSuccess(), 'Failure: ' . $statsResult->getMessage());
        $stats = $statsResult->getValue();
        self::assertInstanceOf(\App\Library\Models\ScanStats::class, $stats);
        self::assertSame(2, $stats->getNewFiles());
    }

    /**
     * The watcher's order is the same hole. A subtitle indexed by its own targeted scan has a line
     * that holds no episode until the video arrives, and the video's scan is what marks the title
     * changed, so the reclaim reaches the subtitle without the walk ever seeing it again.
     */
    public function testATargetedScanOfTheVideoReclaimsASubtitleIndexedEarlier(): void
    {
        $videoPath = $this->tempDir . '/Show - S01E02 - Name-GROUP.mkv';
        file_put_contents($videoPath, 'video payload');
        $subtitlePath = $this->tempDir . '/Show - S01E02 - Name-GROUP.en.srt';

        $titlePath = '/media/Series/Show (2026) {tvdb-1}';
        $mediaIdentityRepository = $this->createMock(MediaIdentityRepository::class);
        $mediaIdentityRepository->method('findLiveVideosNamed')->willReturn(Result::successWithArray([]));
        $mediaRepository = $this->createMock(MediaFileRepository::class);
        // No live row lists a path, as a new file's insert first asks.
        $mediaRepository->method('liveRowOfPath')->willReturn(FileRowLookup::found(null));
        $mediaRepository->method('findReplacedFileByEdgeHashAndSize')->willReturn(Result::success());
        $mediaLifecycleRepository = $this->createMock(MediaFileLifecycleRepository::class);
        $mediaLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $mediaRemovalRepository = $this->createMock(MediaFileRemovalRepository::class);

        $mediaIdentityRepository->method('findOrCreateMediaVolume')->willReturn(250);
        $mediaIdentityRepository->method('findOrCreateMediaEntry')->willReturn(300);
        $sidePlaces = [];
        $mediaIdentityRepository->method('lineOf')->willReturnCallback(static function (FilePlace $place) use (&$sidePlaces): Result {
            if ($place->isSideFile) {
                $sidePlaces[] = $place;
            }

            return Result::successWithInt($place->isSideFile ? 400 : 401);
        });
        // The reclaim's own lookups, for a season and an episode the video has just created.
        $mediaIdentityRepository->method('findMediaVolume')->willReturn(Result::successWithNullableInt(250));
        $mediaIdentityRepository->method('findMediaEntry')->willReturn(Result::successWithNullableInt(300));
        $mediaIdentityRepository->method('findEntryIdsForItem')->willReturn(Result::successWithArray([300]));
        $mediaIdentityRepository->method('findTitleIdentitiesByPaths')
            ->willReturn(Result::successWithArray([$titlePath => ['id' => 200, 'music' => false]]));

        $mediaRepository->expects($this->once())
            ->method('findLiveSideFilesWithoutVideo')
            ->willReturn(Result::successWithArray([
                200 => [['id' => 500, 'file_path' => $subtitlePath, 'media_item_id' => 400]],
            ]));
        // The subtitle's own line takes the episode the video was just given.
        $mediaIdentityRepository->method('sideFileLineHolds')->willReturn(Result::successWithBool(false));
        $mediaLifecycleRepository->expects($this->never())->method('relinkMediaFileItem');

        $scanner = $this->assembleReclaimScanner([$videoPath], $titlePath, $mediaIdentityRepository, $mediaRepository, $mediaLifecycleRepository, $mediaRemovalRepository);

        $statsResult = $scanner->scan(ScanGates::scan());

        self::assertTrue($statsResult->isSuccess(), 'Failure: ' . $statsResult->getMessage());
        self::assertEquals([FilePlace::sideFile(200, [300])], $sidePlaces);
    }

    /**
     * A scan that changed no title issues no reclaim statement at all.
     *
     * That is the rule docs/LIBRARY_SCAN_CONTRACT.md holds every ledger-scoped pass to: a plain
     * scan of an unchanged library pays for the walk and nothing else, and one cheap query per
     * library path is already too much.
     */
    public function testAScanWithNoChangedTitlesRunsNoReclaimQuery(): void
    {
        $filePath = $this->tempDir . '/Show - S01E03 - Name-GROUP.mkv';
        file_put_contents($filePath, 'content that stays the same');
        $fileSize = filesize($filePath);
        $fileMtime = filemtime($filePath);
        self::assertNotFalse($fileSize);
        self::assertNotFalse($fileMtime);

        $mediaIdentityRepository = $this->createMock(MediaIdentityRepository::class);
        $mediaRepository = $this->createMock(MediaFileRepository::class);
        // No live row lists a path, as a new file's insert first asks.
        $mediaRepository->method('liveRowOfPath')->willReturn(FileRowLookup::found(null));
        $mediaRepository->method('findReplacedFileByEdgeHashAndSize')->willReturn(Result::success());
        $mediaLifecycleRepository = $this->createMock(MediaFileLifecycleRepository::class);
        $mediaRemovalRepository = $this->createMock(MediaFileRemovalRepository::class);
        $mediaIdentityRepository->expects($this->never())->method('findTitleIdentitiesByPaths');
        $mediaRepository->expects($this->never())->method('findLiveSideFilesWithoutVideo');
        $mediaLifecycleRepository->expects($this->never())->method('relinkMediaFileItem');

        $titlePath = '/media/Series/Show (2026) {tvdb-1}';
        $scanner = $this->assembleReclaimScanner(
            [$filePath],
            $titlePath,
            $mediaIdentityRepository,
            $mediaRepository,
            $mediaLifecycleRepository,
            $mediaRemovalRepository,
            $this->fastPathSnapshot($filePath, 77, (int) $fileSize, (int) $fileMtime, $titlePath),
        );

        $statsResult = $scanner->scan(ScanGates::scan());

        self::assertTrue($statsResult->isSuccess(), 'Failure: ' . $statsResult->getMessage());
        $stats = $statsResult->getValue();
        self::assertInstanceOf(\App\Library\Models\ScanStats::class, $stats);
        self::assertSame(1, $stats->getFastPathHits(), 'the file was unchanged, so no title changed');
    }

    /**
     * The wiring the three reclaim tests share: a series library at one title path, every file
     * new unless the snapshot says otherwise, and no enrichment worth asserting.
     *
     * @param list<string> $walkedFiles In the order the sorted walk hands them over.
     */
    private function assembleReclaimScanner(
        array $walkedFiles,
        string $titlePath,
        MediaIdentityRepository&MockObject $mediaIdentityRepository,
        MediaFileRepository&MockObject $mediaRepository,
        MediaFileLifecycleRepository&MockObject $mediaLifecycleRepository,
        MediaFileRemovalRepository&MockObject $mediaRemovalRepository,
        ?LiveFileSnapshot $snapshot = null,
    ): LibraryScanner {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDirectories')->willReturn([]);
        $runOptions->method('getFiles')->willReturn([]);

        $logger = self::createStub(LoggerInterface::class);
        $fileSearch = $this->createMock(FileSearch::class);
        $fileSearch->method('getFiles')->willReturn($walkedFiles);

        $mediaTypeClassifier = self::createStub(MediaTypeClassifier::class);
        $mediaTypeClassifier->method('getMediaKind')->willReturn(MediaKind::Series);

        $optionsFactory = self::createStub(LibraryOptionsFactory::class);
        $optionsFactory->method('create')->willReturn(
            new LibraryScanOptions('/S(?P<season>\d{2})E(?P<start>\d{2})-E(?P<end>\d{2})/i'),
        );

        $episodeParser = self::createStub(EpisodeParser::class);
        $episodeParser->method('parse')->willReturn(new EpisodeParseResult(1, [1]));
        $episodeParserFactory = self::createStub(EpisodeParserFactory::class);
        $episodeParserFactory->method('create')->willReturn($episodeParser);

        $liveFileSnapshotRepository = $this->createMock(LiveFileSnapshotRepository::class);

        $liveFileSnapshotRepository->method('missingButReplaced')->willReturn(\App\Core\Models\Result::successWithArray([]));
        $liveFileSnapshotRepository->method('getLiveFileSnapshotForScope')
            ->willReturn($snapshot ?? $this->slowPathSnapshot([]));
        $liveFileSnapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));

        $mediaRemovalRepository->method('dedupeDuplicateLivePathsInScope')->willReturn(\App\Core\Models\Result::successWithArray(['count' => 0, 'purged_ids' => []]));
        $mediaRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $mediaRepository->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $mediaLifecycleRepository->method('insertMediaFile')->willReturnOnConsecutiveCalls(\App\Core\Models\Result::successWithInt(500), \App\Core\Models\Result::successWithInt(501));

        $mediaWriteTransaction = $this->createMock(MediaWriteTransaction::class);
        $mediaWriteTransaction->method('run')->willReturnCallback(static fn(callable $operation) => $operation());

        $scanTitlePathCache = $this->createMock(ScanTitlePathCache::class);
        $scanTitlePathCache->method('resolve')->willReturn($titlePath);

        $titleMetadataParser = self::createStub(TitleMetadataParser::class);
        $titleMetadataParser->method('parse')->willReturn(new TitleMetadata($titlePath, 'Show', 2026, 1, null));

        $mediaIdentityRepository->method('findTitleByPath')->willReturn(Result::successWithArray(['id' => 200]));

        $servarrSyncService = self::createStub(MediaManagerScanCalls::class);
        $servarrSyncService->method('syncChangedTitles')->willReturn(new MediaManagerSyncStats());
        $servarrSyncService->method('syncOwedTitles')->willReturn(new MediaManagerSyncStats());
        $mediainfoService = self::createStub(MediaInfoService::class);
        $mediainfoService->method('populateForMediaFileIds')->willReturn(
            ['processed' => 0, 'refreshed' => 0, 'skipped' => 0, 'failed' => 0, 'gone' => 0],
        );

        $this->regenerableCleaner->method('purgeByScope')
            ->willReturn(Result::successWithArray(['mediainfo' => 0, 'mediamanager' => 0]));

        $classifier = new FileChangeClassifier(
            $logger,
            $mediaRepository,
            $mediaLifecycleRepository,
            self::edgeHashes(),
            $scanTitlePathCache,
            new ResultHandler($logger),
            new \App\Library\Scanner\DirectoryNameIndex(),
            self::titleMakingFileRule(),
        );

        return $this->assembleScanner(
            $runOptions,
            $logger,
            $fileSearch,
            $mediaTypeClassifier,
            self::createStub(TitlePathResolver::class),
            $optionsFactory,
            $episodeParserFactory,
            $mediaRepository,
            $mediaLifecycleRepository,
            $mediaRemovalRepository,
            $mediaIdentityRepository,
            $liveFileSnapshotRepository,
            $mediaWriteTransaction,
            $scanTitlePathCache,
            $titleMetadataParser,
            $servarrSyncService,
            self::createStub(MediaInfoRepository::class),
            $mediainfoService,
            $this->regenerableCleaner,
            $classifier,
        );
    }

    /** A repository that reports no indexed rows under any path. */
    private static function mediaFileRepositoryWithNoIndexedRows(): MediaFileScopeRepository
    {
        $repository = self::createStub(MediaFileScopeRepository::class);
        $repository->method('hasLiveFilesUnderPath')->willReturn(Result::successWithBool(false, 'stub'));
        $repository->method('isStoredFile')->willReturn(Result::successWithBool(false));

        return $repository;
    }

    /** A title folder evidence record that accepts every write. */
    private static function titleFolderEvidenceStub(): \App\Library\Libraries\TitleFolderEvidenceRepository
    {
        $evidence = self::createStub(\App\Library\Libraries\TitleFolderEvidenceRepository::class);
        $evidence->method('noteTaggedSubfolders')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $evidence->method('pruneTaggedSubfolders')->willReturn(\App\Core\Models\Result::successWithInt(0));

        return $evidence;
    }

    private static function followedLinkRecordStub(): \App\Library\Scanner\FollowedLinkRecord
    {
        $record = self::createStub(\App\Library\Scanner\FollowedLinkRecord::class);
        $record->method('replaceUnder')->willReturn(\App\Core\Models\Result::successWithInt(0));

        return $record;
    }

    /** A refresher that finds no table outgrown, so the scan's statistics checkpoints do nothing. */
    private static function outgrowsNothing(): \App\Core\Database\PlannerStatisticsRefresher
    {
        $refresher = self::createStub(\App\Core\Database\PlannerStatisticsRefresher::class);
        $refresher->method('refreshOutgrown')->willReturn(\App\Core\Models\Result::successWithArray([]));

        return $refresher;
    }
}
