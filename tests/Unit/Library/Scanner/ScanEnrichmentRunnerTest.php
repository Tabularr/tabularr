<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionRole;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\FileTypeService;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Progress\StageState;
use App\Core\Progress\WorkProgressListener;
use App\Core\Utils\ResultHandler;
use App\Library\Artwork\PosterSavesOwed;
use App\Library\Files\MediaFileRepository;
use App\Library\Identity\ChangedRows;
use App\Library\Identity\MusicTagIdentityRefiner;
use App\Library\Identity\PeopleCreditRouter;
use App\Library\Merge\DeferredMerge;
use App\Library\Merge\MetadataMergeService;
use App\Library\Merge\ScanOwedMergeRepository;
use App\Library\Owed\OwedWorkLedger;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\Progress\MediaInfoStep;
use App\Library\Scanner\Progress\MetadataProviderStep;
use App\Library\Scanner\RowUpdatePublisher;
use App\Library\Scanner\ScanEnrichmentRunner;
use App\Library\Scanner\ScanFence;
use App\Library\Scanner\ScanProgressReporter;
use App\Library\Scanner\ScanState;
use App\Library\Scanner\ScanTitlePathCache;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanPhase;
use App\Library\ValueObjects\ScanPlan;
use App\Library\ValueObjects\ScanStart;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaInfo\Services\SilentShareBudget;
use App\MediaManager\MediaManagerSyncStats;
use App\MediaServer\MediaServerService;
use App\MediaServer\MusicSectionMode;
use App\MediaServer\Support\MediaServerSyncStats;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\MediaManager\MediaManagerPorts;
use Tests\Support\RecordingScanProgressListener;
use Tests\Support\Scanner\BuildsScanProgressReporterFactories;
use Tests\Support\Scanner\ForwardingMediaManagerScanSync;
use Tests\Support\Scanner\ForwardingMediaServerSync;
use Tests\Support\Scanner\JellyfinFamilyScanCalls;
use Tests\Support\Scanner\MediaManagerScanCalls;
use Tests\Support\Scanner\PlexScanCalls;
use Tests\Support\Scanner\ScanPhases;
use Tests\Support\StubConnectionRegistry;

/**
 * Covers the gate. Phase routing of {@see ScanEnrichmentRunner::run()}: which of
 * the mediainfo / Servarr / media-server phases fire for a given {@see ScanGates}, the
 * scope-source fallback (raw Config dirs, else reconcile cleanup dirs), the Plex
 * sweep/watermark flag pairing, the bulk-vs-targeted Servarr strategy, and the
 * best-effort contract that a Plex failure never fails the scan.
 *
 * Every collaborator is mocked so each test asserts precisely which service method
 * was (and was NOT) invoked; the gate object and scan state are real value objects.
 */
#[AllowMockObjectsWithoutExpectations]
final class ScanEnrichmentRunnerTest extends TestCase
{
    use BuildsScanProgressReporterFactories;
    use \Tests\Support\MediaServerSatelliteDatabase;
    use \Tests\Support\Scanner\BuildsScanChangeAbsorbers;
    use \Tests\Support\Temp\CreatesTemporaryDirectories;

    /**
     * Every provider a scan can enrich from, spelled out.
     *
     * These cases are about what the GATES imply, so they hand `fromGates()` a fully
     * connected install and vary only the gates. Naming the list is the point: the
     * argument used to be omittable and "omitted" silently meant exactly this list, so a
     * plan built by a caller who had simply forgotten it was indistinguishable from one
     * built by a caller who really did have all six.
     *
     * @var list<string>
     */
    private const array ALL_PROVIDERS = ['sonarr', 'radarr', 'lidarr', 'plex', 'jellyfin', 'emby'];

    /** @var RunOptions&Stub */
    private RunOptions $runOptions;

    private Config&Stub $config;
    private LoggerInterface&MockObject $logger;
    private TitlePathResolver&MockObject $titlePathResolver;
    private MediaFileRepository&Stub $mediaFileRepository;
    private ScanTitlePathCache&Stub $scanTitlePathCache;
    private MediaInfoRepository&MockObject $mediainfoRepository;
    private MediaInfoService&MockObject $mediainfoService;
    private MediaManagerScanCalls&MockObject $servarrSyncService;
    private PlexScanCalls&MockObject $plexSyncService;
    private JellyfinFamilyScanCalls&MockObject $jellyfinSyncService;
    private RowUpdatePublisher&Stub $rowPublisher;
    private MusicTagIdentityRefiner&MockObject $refiner;
    private PeopleCreditRouter&MockObject $peopleRouter;
    private MetadataMergeService&MockObject $mergeService;

    private ?string $envBackup = null;

    /** The media info batch being read, from 1. */
    private int $mediaInfoBatch = 0;

    /** @var list<bool> Whether each merge {@see readTwoMediaInfoBatches()} records judged what the media servers show. */
    private array $judgedServers = [];

    private \App\Core\Logging\TaskLogCapture $taskLog;

    protected function setUp(): void
    {
        // Final, and dependency-free. A real one, so the job-log record can be read back.
        $this->taskLog = new \App\Core\Logging\TaskLogCapture();
        // The verdict lines are levelled records now, and a capture with no clock falls
        // back to writing them bare, which would leave the assertions below passing
        // against the exact shape the change exists to replace.
        $taskLogConfig = self::createStub(\App\Config\Config::class);
        $taskLogConfig->method('getStringSetting')->willReturn('UTC');
        $this->taskLog->useClock(new \App\Core\Logging\LogClock($taskLogConfig));
        $this->config = self::createStub(Config::class);
        $this->runOptions = self::createStub(RunOptions::class);
        $this->config->method('runOptions')->willReturn($this->runOptions);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->titlePathResolver = $this->createMock(TitlePathResolver::class);
        $this->mediaFileRepository = self::createStub(MediaFileRepository::class);
        $this->scanTitlePathCache = self::createStub(ScanTitlePathCache::class);
        $this->mediainfoRepository = $this->createMock(MediaInfoRepository::class);
        $this->mediainfoService = $this->createMock(MediaInfoService::class);
        $this->servarrSyncService = $this->createMock(MediaManagerScanCalls::class);
        $this->plexSyncService = $this->createMock(PlexScanCalls::class);
        $this->jellyfinSyncService = $this->createMock(JellyfinFamilyScanCalls::class);
        $this->rowPublisher = self::createStub(RowUpdatePublisher::class);
        $this->refiner = $this->createMock(MusicTagIdentityRefiner::class);
        $this->refiner->method('sweepAll')->willReturn(Result::successWithInt(0));
        $this->refiner->method('refineFiles')->willReturn(Result::successWithInt(0));
        $this->peopleRouter = $this->createMock(PeopleCreditRouter::class);
        $this->peopleRouter->method('sweepAll')->willReturn(Result::successWithInt(0));
        $this->peopleRouter->method('routeForFiles')->willReturn(Result::successWithInt(0));
        $this->mergeService = $this->createMock(MetadataMergeService::class);
        $this->mergeService->method('mergeAll')->willReturn(Result::successWithInt(0));
        $this->mergeService->method('mergeTitles')->willReturn(Result::successWithInt(0));

        $raw = getenv('TASK_TRIGGER_SOURCE');
        $this->envBackup = $raw === false ? null : $raw;
        putenv('TASK_TRIGGER_SOURCE');
    }

    protected function tearDown(): void
    {
        if ($this->envBackup === null) {
            putenv('TASK_TRIGGER_SOURCE');
        } else {
            putenv('TASK_TRIGGER_SOURCE=' . $this->envBackup);
        }
    }

    // mediainfo routing

    public function testForceMediaInfoGateRunsForceRefreshOnly(): void
    {
        $this->mediainfoService->expects(self::once())->method('populateForLibraryForceRefresh')
            ->with(['/lib'])->willReturn($this->infoStats());
        $this->mediainfoService->expects(self::never())->method('populateForMediaFileIds');
        $this->servarrSyncService->expects(self::never())->method('syncForceForDirectories');
        $this->plexSyncService->expects(self::never())->method('syncScopedForPaths');

        $this->runEnrichment(new ScanGates(forcePopulateMediaInfo: true), rawDirs: [], cleanupDirs: ['/lib']);
    }

    public function testPopulateMediaInfoRunsGapFillNotForce(): void
    {
        // Gap-fill path: repository is consulted for missing ids, force refresh is not.
        $this->mediainfoRepository->expects(self::once())->method('getLiveMediaFileIdsWithoutMediaInfo')
            ->willReturn([]);
        $this->mediainfoService->expects(self::never())->method('populateForLibraryForceRefresh');

        $this->runEnrichment(new ScanGates(populateMediaInfo: true), rawDirs: [], cleanupDirs: ['/lib']);
    }

    /**
     * A Scan & Update queues the files in its scope whose MediaInfo reads timed out, beside the
     * files that have none, and tells the read to ask each of them once more.
     */
    public function testAScanAndUpdateReadsTheFilesWhoseReadsTimedOutOnceMore(): void
    {
        $state = new ScanState();
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([1]);
        $this->mediainfoRepository->expects(self::once())->method('getLiveMediaFileIdsMarkedTimedOut')
            ->with(['/lib'], [])
            ->willReturn([7, 8]);
        $this->mediainfoRepository->method('filterMediaFileIdsByExtension')->willReturn([]);
        $this->mediaFileRepository->method('findFilePathsByIds')->willReturn(Result::successWithArray([]));
        $this->refiner->method('titleIdsForFiles')->willReturn([]);
        $asked = [];
        $this->mediainfoService->method('populateForMediaFileIds')
            ->willReturnCallback(function (array $chunk, ?callable $onFile, mixed $shares, array $inDetail = [], bool $readsTimedOutOnceMore = false) use (&$asked): array {
                $asked[] = [$chunk, $readsTimedOutOnceMore];

                return $this->infoStats();
            });

        $this->runEnrichment(ScanGates::scanAndUpdate(), rawDirs: ['/lib'], cleanupDirs: ['/lib'], state: $state);

        self::assertSame([[[1, 7, 8], true]], $asked);
    }

    /** @return iterable<string, array{int, bool}> */
    public static function newFileCounts(): iterable
    {
        yield '100 new files' => [100, true];
        yield '101 new files' => [101, false];
    }

    /**
     * Under Detailed MediaInfo's Automatic, a scan that finds up to 100 new files reads their
     * Detailed MediaInfo itself, and one that finds more reads them fast and leaves the detailed
     * read to Read Detailed MediaInfo. The gates every scan starts with carry the limit,
     * a scan the folder watcher queues included.
     */
    #[DataProvider('newFileCounts')]
    public function testUnderAutomaticAScanReadsUpToAHundredNewFilesInDetailAndMoreFast(int $files, bool $detailed): void
    {
        $ids = range(1, $files);
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn($ids);
        $this->mediainfoRepository->method('filterMediaFileIdsByExtension')->willReturn([]);
        $this->mediaFileRepository->method('findFilePathsByIds')->willReturn(Result::successWithArray([]));
        $this->refiner->method('titleIdsForFiles')->willReturn([]);
        $asked = [];
        $this->mediainfoService->method('populateForMediaFileIds')
            ->willReturnCallback(function (array $chunk, ?callable $onFile, mixed $shares, array $inDetail = []) use (&$asked): array {
                $asked[] = [$chunk, $inDetail];

                return $this->infoStats();
            });
        $gates = (new \App\Library\Scanner\ScanMediaInfoSwitch(self::createConfiguredStub(Config::class, [
            'settingBool' => true,
            'settingString' => \App\MediaInfo\DetailedMediaInfoMode::Automatic->value,
        ])))->apply(new ScanGates(populateMediaInfo: true));

        $this->runEnrichment($gates, rawDirs: [], cleanupDirs: ['/lib'], state: new ScanState());

        self::assertSame([[$ids, $detailed ? $ids : []]], $asked);
    }

    /** A plain scan never asks which files timed out, and reads none of them again. */
    public function testAPlainScanLeavesTheFilesWhoseReadsTimedOut(): void
    {
        $state = new ScanState();
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([1]);
        $this->mediainfoRepository->expects(self::never())->method('getLiveMediaFileIdsMarkedTimedOut');
        $this->mediainfoRepository->method('filterMediaFileIdsByExtension')->willReturn([]);
        $this->mediaFileRepository->method('findFilePathsByIds')->willReturn(Result::successWithArray([]));
        $this->refiner->method('titleIdsForFiles')->willReturn([]);
        $asked = [];
        $this->mediainfoService->method('populateForMediaFileIds')
            ->willReturnCallback(function (array $chunk, ?callable $onFile, mixed $shares, array $inDetail = [], bool $readsTimedOutOnceMore = false) use (&$asked): array {
                $asked[] = [$chunk, $readsTimedOutOnceMore];

                return $this->infoStats();
            });

        $this->runEnrichment(new ScanGates(populateMediaInfo: true), rawDirs: [], cleanupDirs: ['/lib'], state: $state);

        self::assertSame([[[1], false]], $asked);
    }

    /**
     * The gap fill keeps the class the walk gave its own files and classes the files an earlier
     * scan left unread by their stored extension, so the bar earns each at its own cost.
     */
    public function testTheGapFillKeepsTheWalksClassesAndClassesTheRestByExtension(): void
    {
        $state = new ScanState();
        $state->queueMediaInfo(1, audio: true);
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([1, 2, 3]);
        $this->mediainfoRepository->expects(self::once())->method('filterMediaFileIdsByExtension')
            ->with([2, 3], FileTypeService::extensionsIn(FileTypeService::CATEGORY_AUDIO))
            ->willReturn([3]);
        $this->mediaFileRepository->method('findFilePathsByIds')->willReturn(Result::successWithArray([]));
        $this->refiner->method('titleIdsForFiles')->willReturn([]);
        $classes = [];
        $this->mediainfoService->method('populateForMediaFileIds')
            ->willReturnCallback(function (array $chunk) use ($state, &$classes): array {
                foreach ($chunk as $id) {
                    self::assertIsInt($id);
                    $classes[$id] = $state->isAudioMediaInfo($id);
                }
                return $this->infoStats();
            });

        $this->runEnrichment(new ScanGates(populateMediaInfo: true), rawDirs: [], cleanupDirs: ['/lib'], state: $state);

        self::assertSame([1 => true, 2 => false, 3 => true], $classes);
    }

    /**
     * A file under a share the scan found lost is left out of the media info reads, and a file
     * elsewhere is read. Nothing is written for the skipped file, so the next scan's gap fill
     * queues it again. Measured on Windows 11 on 2026-11-11, a share dropped 2 s into a rescan
     * held the media info pass 6.5 minutes until the share came back.
     */
    public function testMediaInfoSkipsTheFilesOfAShareTheScanFoundLost(): void
    {
        $paths = [1 => '//nas/films/A (2001)/a.mkv', 2 => '/local/B (2002)/b.mkv'];
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([1, 2]);
        $this->mediaFileRepository->method('findFilePathsByIds')->willReturnCallback(
            static fn(array $ids): Result => Result::successWithArray(array_filter(
                $paths,
                static fn(int $id): bool => in_array($id, $ids, true),
                ARRAY_FILTER_USE_KEY,
            )),
        );
        $this->refiner->method('titleIdsForFiles')->willReturn([]);
        $handed = [];
        $this->mediainfoService->method('populateForMediaFileIds')
            ->willReturnCallback(function (array $chunk) use (&$handed): array {
                $handed = [...$handed, ...$chunk];
                return $this->infoStats();
            });
        $state = new ScanState();
        $state->recordRootsLostDuringScan(['//nas/films'], 0);

        $this->runEnrichment(new ScanGates(populateMediaInfo: true), rawDirs: [], cleanupDirs: ['/lib'], state: $state);

        self::assertSame([2], $handed);
    }

    /**
     * When the paths of the queued files cannot be read, each read is logged, the lost-share
     * check skips nothing, and the media info pass still reads every file, whose own wait is
     * bounded.
     */
    public function testAFailedPathReadInTheMediaInfoPassIsLoggedAndEveryFileIsStillRead(): void
    {
        $logged = [];
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([1, 2]);
        $this->mediaFileRepository->method('findFilePathsByIds')->willReturn(Result::databaseFailure('findFilePathsByIds: execute failed (1): integer overflow'));
        $this->refiner->method('titleIdsForFiles')->willReturn([]);
        $this->logger->method('log')->willReturnCallback(static function (\App\Core\Models\LogLevel $level, string|array $message) use (&$logged): void {
            $logged[] = is_string($message) ? $message : (string) json_encode($message);
        });
        $handed = [];
        $this->mediainfoService->method('populateForMediaFileIds')
            ->willReturnCallback(function (array $chunk, ?callable $onFilePopulated = null) use (&$handed): array {
                $handed = [...$handed, ...$chunk];
                foreach ($chunk as $id) {
                    if ($onFilePopulated !== null) {
                        $onFilePopulated($id, 'before');
                    }
                }
                return $this->infoStats();
            });
        $state = new ScanState();
        $state->recordRootsLostDuringScan(['//nas/films'], 0);

        $this->runEnrichment(new ScanGates(populateMediaInfo: true), rawDirs: [], cleanupDirs: ['/lib'], state: $state);

        self::assertSame([1, 2], $handed);
        self::assertNotEmpty(array_filter($logged, static fn(string $line): bool => str_contains($line, 'findFilePathsByIds')), 'Nothing was logged.');
    }

    /**
     * A forced refresh asks for every file to be read again, not for the scan to wait on a
     * share it already found lost. Its budget holds the lost root from the start, so the
     * service leaves those files unread and each keeps the media info it had.
     */
    public function testAForcedRefreshIsHandedTheSharesTheScanFoundLost(): void
    {
        $handed = null;
        $this->mediainfoService->expects(self::once())->method('populateForLibraryForceRefresh')
            ->willReturnCallback(function (array $directories, WorkProgressListener $progress, ?SilentShareBudget $shares) use (&$handed): array {
                $handed = $shares;
                return $this->infoStats();
            });
        $state = new ScanState();
        $state->recordRootsLostDuringScan(['//nas/films'], 0);

        $this->runEnrichment(new ScanGates(forcePopulateMediaInfo: true), rawDirs: [], cleanupDirs: ['/lib'], state: $state);

        self::assertInstanceOf(SilentShareBudget::class, $handed);
        self::assertSame(
            [true, false],
            [$handed->holds('//nas/films/A (2001)/a.mkv'), $handed->holds('/lib/B (2002)/b.mkv')],
        );
    }

    /**
     * Every chunk of one media info phase shares one budget, so a share that stopped answering
     * costs the phase its silent-share budget once.
     */
    public function testEveryChunkOfTheMediaInfoPhaseSharesOneBudget(): void
    {
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn(
            range(1, SettingsRegistry::MEDIAINFO_POPULATE_CHUNK_SIZE * SettingsRegistry::MEDIAINFO_SCAN_BOOKKEEPING_CHUNKS + 1),
        );
        $this->refiner->method('titleIdsForFiles')->willReturn([]);
        $budgets = [];
        $this->mediainfoService->method('populateForMediaFileIds')
            ->willReturnCallback(function (array $chunk, ?callable $onFilePopulated, ?SilentShareBudget $shares) use (&$budgets): array {
                $budgets[] = $shares;
                return $this->infoStats();
            });

        $this->runEnrichment(new ScanGates(populateMediaInfo: true), rawDirs: [], cleanupDirs: ['/lib']);

        self::assertCount(2, $budgets);
        self::assertInstanceOf(SilentShareBudget::class, $budgets[0]);
        self::assertSame($budgets[0], $budgets[1]);
    }

    /** With no lost share, every queued file is read and no path is looked up to decide it. */
    public function testMediaInfoReadsEveryQueuedFileWhenNoShareWasLost(): void
    {
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([1, 2]);
        $this->refiner->method('titleIdsForFiles')->willReturn([]);
        $handed = [];
        $this->mediainfoService->method('populateForMediaFileIds')
            ->willReturnCallback(function (array $chunk) use (&$handed): array {
                $handed = [...$handed, ...$chunk];
                return $this->infoStats();
            });

        $this->runEnrichment(new ScanGates(populateMediaInfo: true), rawDirs: [], cleanupDirs: ['/lib']);

        self::assertSame([1, 2], $handed);
    }

    public function testForceMediaInfoReMaterializesCanonicalRows(): void
    {
        // The force path has no touched-id scope, and a tags-only music title has no
        // Servarr/Plex sync to trigger its canonical merge. So the phase must end
        // with a full re-materialization.
        $this->mediainfoService->method('populateForLibraryForceRefresh')->willReturn($this->infoStats());
        $this->mergeService->expects(self::once())->method('mergeAll')->willReturn(Result::successWithInt(0));

        $this->runEnrichment(new ScanGates(forcePopulateMediaInfo: true), rawDirs: [], cleanupDirs: ['/lib']);
    }

    public function testScopedPopulateMergesTouchedMusicTitles(): void
    {
        // File 42 gap-fills and the populate callback reports it touched; its title (7)
        // carries music tags. The canonical merge must run for exactly that title. A
        // tags-only album's artist/sub_type/MB ids are otherwise never materialized.
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([42]);
        $this->mediainfoService->method('populateForMediaFileIds')
            ->willReturnCallback(function (array $ids, callable $onFile): array {
                $onFile(42, 'after');
                return $this->infoStats();
            });
        $this->mediaFileRepository->method('findFilePathsByIds')->willReturn(Result::successWithArray([]));
        $this->refiner->expects(self::once())->method('titleIdsForFiles')->with([42])->willReturn([7]);
        $this->mergeService->expects(self::once())->method('mergeTitles')->with([7])->willReturn(Result::successWithInt(0));

        $this->runEnrichment(new ScanGates(populateMediaInfo: true), rawDirs: [], cleanupDirs: ['/lib']);
    }

    /**
     *  The scan's bookkeeping batch must be BIGGER than MediaInfoService's row chunk,
     * or the worker pool drains to empty at every seam.
     *
     * MediaInfoService chunks by MEDIAINFO_POPULATE_CHUNK_SIZE and feeds those chunks to
     * the pool through a producer, precisely so a freed worker slot can pull the next one
     * instead of waiting. This runner batched by the SAME constant, so every call handed
     * the producer exactly one chunk. It was exhausted on its first pull, every time, and
     * the refill shipped without ever running on a real scan. Measured on the scan that
     * exposed it: 8 calls, 8 full drains, 20.8% of pool wall clock below full occupancy.
     */
    public function testTheMediaInfoPhaseHandsTheServiceMoreThanOnePopulateChunkAtATime(): void
    {
        $ids = range(1, SettingsRegistry::MEDIAINFO_POPULATE_CHUNK_SIZE * 3);
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn($ids);
        $this->mediaFileRepository->method('findFilePathsByIds')->willReturn(Result::successWithArray([]));
        $this->refiner->method('titleIdsForFiles')->willReturn([]);

        $handed = [];
        $this->mediainfoService->method('populateForMediaFileIds')
            ->willReturnCallback(function (array $chunk) use (&$handed): array {
                $handed[] = count($chunk);
                return $this->infoStats();
            });

        $this->runEnrichment(new ScanGates(populateMediaInfo: true), rawDirs: [], cleanupDirs: ['/lib']);

        self::assertCount(1, $handed, 'three populate chunks belong to one bookkeeping batch');
        self::assertGreaterThan(
            SettingsRegistry::MEDIAINFO_POPULATE_CHUNK_SIZE,
            $handed[0],
            'a call the size of one populate chunk leaves the producer nothing to hand out',
        );
    }

    /**
     *  "reconciling music tags" may only be said about music.
     *
     * The note used to be announced once per populate run, above a refine/route pair that
     * is a no-op for anything without tags. So every chunk of an all-series library
     * described work that was not happening, and it was reported in production while
     * scanning a library with no music in it. The music title list is the scan's only
     * evidence either way, so the note now rides it.
     */
    public function testAChunkWithNoMusicNeverAnnouncesMusicTagReconciliation(): void
    {
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([42]);
        $this->mediainfoService->method('populateForMediaFileIds')
            ->willReturnCallback(function (array $ids, callable $onFile): array {
                $onFile(42, 'after');
                return $this->infoStats();
            });
        $this->mediaFileRepository->method('findFilePathsByIds')->willReturn(Result::successWithArray([]));
        // An episode carries no music tags, so the refiner reports no music titles.
        $this->refiner->method('titleIdsForFiles')->willReturn([]);

        $listener = new RecordingScanProgressListener();
        $this->runEnrichment(new ScanGates(populateMediaInfo: true), rawDirs: [], cleanupDirs: ['/lib'], listener: $listener);

        foreach ($listener->events as [, , $message]) {
            self::assertStringNotContainsString('music tags', $message);
        }
    }

    /**
     *  The same defect, one step earlier and far more visible: the phase opens with
     * "finding files without MediaInfo" as its detail, and on a library with no music
     * NOTHING ever replaces it. So every file of an all-series scan was counted under a
     * description of a search that finished before the first one was read.
     */
    public function testTheOpeningSearchNoteDoesNotRideTheWholePopulatePhase(): void
    {
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([42, 43]);
        $this->mediainfoService->method('populateForMediaFileIds')
            ->willReturnCallback(function (array $ids, callable $onFile): array {
                foreach ($ids as $id) {
                    $onFile($id, 'before');
                }
                return $this->infoStats();
            });
        $this->mediaFileRepository->method('findFilePathsByIds')->willReturn(Result::successWithArray([]));
        // No music anywhere: the condition under which nothing overwrites the note.
        $this->refiner->method('titleIdsForFiles')->willReturn([]);

        $listener = new RecordingScanProgressListener();
        $this->runEnrichment(new ScanGates(populateMediaInfo: true), rawDirs: [], cleanupDirs: ['/lib'], listener: $listener);

        $counting = array_values(array_filter(
            array_map(static fn(array $e): string => $e[2], $listener->events),
            static fn(string $m): bool => str_contains($m, ' of 2 files'),
        ));
        self::assertNotSame([], $counting, 'the phase has to report its counter at all');
        self::assertStringNotContainsString(
            'finding files without MediaInfo',
            implode(' | ', $counting),
            'the search was over before the first file was read',
        );
    }

    /**
     * A chunk that gained music tags owes its titles a merge, and the scan pays it once, after
     * every batch has been read. Merging per chunk wrote a title once per chunk its tracks
     * straddled, and raced any source still writing.
     */
    public function testMusicTitlesAreMergedOnceAfterEveryBatch(): void
    {
        // Two bookkeeping batches, each carrying a different album.
        $ids = range(1, (SettingsRegistry::MEDIAINFO_POPULATE_CHUNK_SIZE
            * SettingsRegistry::MEDIAINFO_SCAN_BOOKKEEPING_CHUNKS) + 1);
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn($ids);

        $batch = 0;
        $this->mediainfoService->method('populateForMediaFileIds')
            ->willReturnCallback(function (array $chunk, callable $onFile) use (&$batch): array {
                $batch++;
                $onFile($chunk[0], 'before');
                $onFile($chunk[0], 'after');
                return $this->infoStats();
            });
        $this->mediaFileRepository->method('findFilePathsByIds')->willReturn(Result::successWithArray([]));
        $this->refiner->method('titleIdsForFiles')
            ->willReturnCallback(static function () use (&$batch): array {
                return $batch === 1 ? [7] : [8];
            });

        $batchesAtMerge = [];
        $this->mergeService = $this->createMock(MetadataMergeService::class);
        $this->mergeService->expects(self::never())->method('mergeAll');
        $this->mergeService->expects(self::once())->method('mergeTitles')
            ->willReturnCallback(static function (array $titleIds) use (&$batch, &$batchesAtMerge): Result {
                $batchesAtMerge[] = $batch;
                sort($titleIds);
                self::assertSame([7, 8], $titleIds);
                return Result::successWithInt(2);
            });

        $this->runEnrichment(new ScanGates(populateMediaInfo: true), rawDirs: [], cleanupDirs: ['/lib']);

        self::assertSame([2], $batchesAtMerge, 'the merge waits for the last batch');
    }

    // No whole-library music sweep on a plain scan

    /**
     * A plain scan reconciles music inline for the files it tagged and never sweeps the
     * whole library. See docs/LIBRARY_SCAN_CONTRACT.md.
     */
    public function testAPlainScanNeverSweepsTheWholeLibraryForMusic(): void
    {
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([]);
        $this->refiner = $this->createMock(MusicTagIdentityRefiner::class);
        $this->refiner->expects(self::never())->method('sweepAll');
        $this->peopleRouter = $this->createMock(PeopleCreditRouter::class);
        $this->peopleRouter->expects(self::never())->method('sweepAll');
        $this->mergeService = $this->createMock(MetadataMergeService::class);
        $this->mergeService->expects(self::never())->method('mergeAll');
        $this->mergeService->expects(self::never())->method('mergeTitles');

        $this->runEnrichment(new ScanGates(populateMediaInfo: true), rawDirs: [], cleanupDirs: ['/lib']);
    }

    // The populate phase's own half of the changed-title ledger

    // docs/LIBRARY_SCAN_CONTRACT.md lists "a file gained mediainfo in the populate
    // phase" as one of the five things that enter a title in the ledger, and the tail of
    // `runPopulateMediaInfoPhase()` is where that happens. Measured 2026-09-02, none of it
    // was held: the `noteChangedTitlePath()` call could be deleted, the
    // `!$gates->populateServarr && !$gates->forcePopulateServarr` gate above it could be
    // negated, and the two `=== []` short-circuits in front of both could be flipped.
    // Each individually, with all 12,795 tests green.

    // The negation is the expensive direction and the reason these are worth their length.
    // Flip the gate and a plain scan runs `syncForceForDirectories()` inline over every
    // title that just gained mediainfo. A FORCE Servarr sync, from the phase whose whole
    // job is the delta. That is the ~1-minute-becomes-~50-minute regression the contract
    // document was written about, and it would leave the scan reporting exactly the same
    // correct results.

    /**
     * The deferring branch: when a Servarr phase is going to run anyway, the populate
     * phase must not sync inline. It must enter the title in the ledger so the quick
     * phase, whose scope IS the ledger, picks it up.
     */
    public function testATitleThatJustGainedMediaInfoEntersTheChangedTitleLedger(): void
    {
        $state = new ScanState();
        $state->queueMediaInfo(42);

        $this->mediainfoService->method('populateForMediaFileIds')
            ->willReturnCallback(function (array $ids, callable $onFile): array {
                $onFile(42, 'after');
                return $this->infoStats();
            });
        $this->mediaFileRepository->method('findFilePathsByIds')->willReturn(Result::successWithArray([42 => '/lib/Show/S01E01.mkv']));
        $this->scanTitlePathCache->method('resolve')->willReturn('/lib/Show');
        $this->refiner->method('titleIdsForFiles')->willReturn([]);

        // Servarr is gated on, so the inline force sync must NOT fire.
        $this->servarrSyncService->expects(self::never())->method('syncForceForDirectories');

        $this->runEnrichment(
            new ScanGates(populateMediaInfo: true, populateServarr: true),
            rawDirs: [],
            cleanupDirs: ['/lib'],
            state: $state,
        );

        self::assertSame(
            ['/lib/Show'],
            $state->getChangedTitlePaths(),
            'deferring to the quick phase without entering the ledger silently drops the title',
        );
    }

    /**
     * While MediaInfo Workers is Automatic the MediaInfo step says beside its count how many
     * reads at once are in use, and says it again when the number changes.
     */
    public function testTheMediaInfoStepShowsHowManyReadsAtOnceAutomaticUses(): void
    {
        $state = new ScanState();
        $state->queueMediaInfo(42);
        $state->queueMediaInfo(43);
        $notes = ['measuring with 2 reads at once', '3 reads at once, because 4 at once were not clearly faster'];
        $this->mediainfoService->method('readPaceNote')->willReturnCallback(static function () use (&$notes): string {
            return count($notes) > 1 ? array_shift($notes) : $notes[0];
        });
        $this->mediainfoService->method('populateForMediaFileIds')
            ->willReturnCallback(function (array $ids, callable $onFile): array {
                foreach ([42, 43] as $id) {
                    $onFile($id, 'before');
                    $onFile($id, 'skipped');
                }

                return $this->infoStats();
            });
        $listener = new RecordingScanProgressListener();

        $this->runEnrichment(new ScanGates(populateMediaInfo: true), rawDirs: [], cleanupDirs: ['/lib'], listener: $listener, state: $state);

        $messages = array_column($listener->events, 2);
        self::assertNotSame([], array_filter($messages, static fn(string $message): bool => str_contains($message, '1 of 2 files, measuring with 2 reads at once')), implode("
", $messages));
        self::assertNotSame([], array_filter($messages, static fn(string $message): bool => str_contains($message, '2 of 2 files, 3 reads at once, because 4 at once were not clearly faster')), implode("
", $messages));
    }

    /**
     * Before the first read of the MediaInfo step ends, the step checks the size and the modified
     * time of its files, which took a minute on a slow share, and its line says so with the count
     * checked. The count of files read takes its place once the first read ends.
     */
    public function testTheMediaInfoStepSaysItChecksTheFilesUntilTheFirstReadEnds(): void
    {
        $state = new ScanState();
        foreach ([42, 43, 44] as $id) {
            $state->queueMediaInfo($id);
        }
        $this->mediainfoService->method('populateForMediaFileIds')
            ->willReturnCallback(function (array $ids, callable $onFile, mixed $shares = null, array $inDetail = [], bool $again = false, ?\Closure $onChecked = null): array {
                if ($onChecked !== null) {
                    $onChecked(2);
                }
                $onFile(42, 'before');
                if ($onChecked !== null) {
                    $onChecked(3);
                }
                foreach ([43, 44] as $id) {
                    $onFile($id, 'before');
                }

                return $this->infoStats();
            });
        $listener = new RecordingScanProgressListener();

        $this->runEnrichment(new ScanGates(populateMediaInfo: true), rawDirs: [], cleanupDirs: ['/lib'], listener: $listener, state: $state);

        $messages = array_column($listener->events, 2);
        $checking = array_values(array_filter($messages, static fn(string $message): bool => str_contains($message, 'before they are read')));
        self::assertSame(['Reading MediaInfo 0 of 3 files, checking 2 of 3 files before they are read'], array_map(static fn(string $message): string => explode(', step', $message)[0], $checking), implode("\n", $messages));
        self::assertNotSame([], array_filter($messages, static fn(string $message): bool => str_starts_with($message, 'Reading MediaInfo 1 of 3 files') && !str_contains($message, 'checking')), implode("\n", $messages));
    }

    /**
     * The other branch: with no Servarr phase to defer to, the populate phase syncs
     * inline, and there is then nothing to enter in a ledger nobody will read.
     */
    public function testWithNoServarrPhaseToDeferToThePopulatePhaseSyncsInlineInstead(): void
    {
        $state = new ScanState();
        $state->queueMediaInfo(42);

        $this->mediainfoService->method('populateForMediaFileIds')
            ->willReturnCallback(function (array $ids, callable $onFile): array {
                $onFile(42, 'after');
                return $this->infoStats();
            });
        $this->mediaFileRepository->method('findFilePathsByIds')->willReturn(Result::successWithArray([42 => '/lib/Show/S01E01.mkv']));
        $this->scanTitlePathCache->method('resolve')->willReturn('/lib/Show');
        $this->refiner->method('titleIdsForFiles')->willReturn([]);

        $this->servarrSyncService->expects(self::once())->method('syncForceForDirectories')
            ->with(['/lib/Show']);

        $this->runEnrichment(
            new ScanGates(populateMediaInfo: true),
            rawDirs: [],
            cleanupDirs: ['/lib'],
            state: $state,
            mediaManagerScanSyncs: ForwardingMediaManagerScanSync::registry($this->servarrSyncService, ['sonarr']),
        );
    }

    /**
     * With no media manager phase, the inline sync makes one pass per media manager type,
     * each limited to that type's titles, which is what one pass over every type did.
     */
    public function testTheInlineSyncMakesOnePassPerMediaManagerType(): void
    {
        $state = new ScanState();
        $state->queueMediaInfo(42);

        $this->mediainfoService->method('populateForMediaFileIds')
            ->willReturnCallback(function (array $ids, callable $onFile): array {
                $onFile(42, 'after');
                return $this->infoStats();
            });
        $this->mediaFileRepository->method('findFilePathsByIds')->willReturn(Result::successWithArray([42 => '/lib/Show/S01E01.mkv']));
        $this->scanTitlePathCache->method('resolve')->willReturn('/lib/Show');
        $this->refiner->method('titleIdsForFiles')->willReturn([]);

        $types = [];
        $this->servarrSyncService->method('syncForceForDirectories')->willReturnCallback(
            function (array $paths, bool $bulk, mixed $progress, array $skip, ?DeferredMerge $deferred, ?string $type) use (&$types): MediaManagerSyncStats {
                $types[] = [$type, $paths];
                return $this->servarrStats();
            },
        );

        $this->runEnrichment(
            new ScanGates(populateMediaInfo: true),
            rawDirs: [],
            cleanupDirs: ['/lib'],
            state: $state,
        );

        // A media manager type beyond the three makes its own pass after them.
        $expected = [['radarr', ['/lib/Show']], ['sonarr', ['/lib/Show']], ['lidarr', ['/lib/Show']]];
        foreach (array_diff(ConnectionRole::MediaManager->types(), ['radarr', 'sonarr', 'lidarr']) as $type) {
            $expected[] = [$type, ['/lib/Show']];
        }
        self::assertSame($expected, $types);
    }

    /**
     *  The expensive direction, stated on its own because it is the one that has been
     * shipped before: a plain scan may not run a FORCE Servarr sync from inside the
     * mediainfo phase. `forcePopulateServarr` is the Scan & Update gate; when it is set,
     * the dedicated force phase covers these titles and the inline call would be a second
     * full pass over the same scope.
     */
    public function testAForcePassDefersToItsOwnPhaseRatherThanSyncingInlineTwice(): void
    {
        $state = new ScanState();
        $state->queueMediaInfo(42);

        $this->mediainfoService->method('populateForMediaFileIds')
            ->willReturnCallback(function (array $ids, callable $onFile): array {
                $onFile(42, 'after');
                return $this->infoStats();
            });
        $this->mediaFileRepository->method('findFilePathsByIds')->willReturn(Result::successWithArray([42 => '/lib/Show/S01E01.mkv']));
        $this->scanTitlePathCache->method('resolve')->willReturn('/lib/Show');
        $this->refiner->method('titleIdsForFiles')->willReturn([]);
        $this->titlePathResolver->method('getTitlePath')->willReturn('/lib/Show');
        $this->servarrSyncService->method('syncForceForDirectories')->willReturn($this->servarrStats());

        // Exactly one force call, and it is the dedicated phase's. Never a second one
        // from inside the mediainfo phase.
        $this->servarrSyncService->expects(self::exactly(3))->method('syncForceForDirectories');

        $this->runEnrichment(
            new ScanGates(populateMediaInfo: true, forcePopulateServarr: true),
            rawDirs: ['/lib'],
            cleanupDirs: ['/lib'],
            state: $state,
        );
    }

    /**
     * A file whose path no longer resolves to a title contributes nothing, and the
     * phase must not then sync, or note, an empty scope.
     */
    public function testAFileWithNoResolvableTitleNeitherSyncsNorEntersTheLedger(): void
    {
        $state = new ScanState();
        $state->queueMediaInfo(42);

        $this->mediainfoService->method('populateForMediaFileIds')
            ->willReturnCallback(function (array $ids, callable $onFile): array {
                $onFile(42, 'after');
                return $this->infoStats();
            });
        $this->mediaFileRepository->method('findFilePathsByIds')->willReturn(Result::successWithArray([42 => '/lib/Show/S01E01.mkv']));
        $this->scanTitlePathCache->method('resolve')->willReturn('');
        $this->refiner->method('titleIdsForFiles')->willReturn([]);

        $this->servarrSyncService->expects(self::never())->method('syncForceForDirectories');

        $this->runEnrichment(
            new ScanGates(populateMediaInfo: true),
            rawDirs: [],
            cleanupDirs: ['/lib'],
            state: $state,
        );

        self::assertSame([], $state->getChangedTitlePaths());
    }

    public function testForceMediaInfoSweepsTheWholeLibraryForMusic(): void
    {
        // Force re-tags whole directories with no touched-id scope, so it reconciles music
        // and routes credits over the whole library.
        $this->mediainfoService->method('populateForLibraryForceRefresh')->willReturn($this->infoStats());
        $this->refiner = $this->createMock(MusicTagIdentityRefiner::class);
        $this->refiner->expects(self::once())->method('sweepAll')->willReturn(Result::successWithInt(0));
        $this->peopleRouter = $this->createMock(PeopleCreditRouter::class);
        $this->peopleRouter->expects(self::once())->method('sweepAll')->willReturn(Result::successWithInt(0));

        $this->runEnrichment(new ScanGates(forcePopulateMediaInfo: true), rawDirs: [], cleanupDirs: ['/lib']);
    }

    public function testMediaInfoSkippedWhenNeitherGateSet(): void
    {
        $this->mediainfoRepository->expects(self::never())->method('getLiveMediaFileIdsWithoutMediaInfo');
        $this->mediainfoService->expects(self::never())->method('populateForLibraryForceRefresh');

        $this->runEnrichment(new ScanGates(reconcileFiles: true), rawDirs: [], cleanupDirs: ['/lib']);
    }

    // One final merge
    //
    // The syncs hand their titles to the scan instead of merging, and the scan merges once
    // after every source has written. A durable debt row covers the window between the
    // first satellite write and that merge.

    public function testAForcePassMergesOnceOverItsScopeAndEveryTitleASyncWrote(): void
    {
        $this->titlePathResolver->method('getTitlePath')->willReturn('');
        $this->servarrSyncService->expects(self::exactly(3))->method('syncForceForDirectories')
            ->willReturnCallback(function (array $paths, bool $bulk, mixed $progress, array $skip, ?\App\Library\Merge\DeferredMerge $deferred): MediaManagerSyncStats {
                self::assertNotNull($deferred, 'a scan sync must defer its merge');
                $deferred->owe([5]);
                return $this->servarrStats();
            });
        $identities = self::createConfiguredStub(\App\Library\Identity\MediaIdentityRepository::class, [
            'findTitleIdentitiesByPaths' => Result::successWithArray([]),
            'findTitleIdsUnderPaths' => Result::successWithArray([1, 2]),
        ]);
        $this->mergeService = $this->createMock(MetadataMergeService::class);
        $this->mergeService->expects(self::never())->method('mergeAll');
        $this->mergeService->expects(self::once())->method('mergeTitles')
            ->willReturnCallback(static function (array $titleIds): Result {
                sort($titleIds);
                self::assertSame([1, 2, 5], $titleIds);
                return Result::successWithInt(3);
            });

        $this->runEnrichment(new ScanGates(forcePopulateServarr: true), rawDirs: ['/lib'], cleanupDirs: ['/lib'], identityRepository: $identities);
    }

    /**
     * The titles the scan fetched owe their posters once the merge commits, so the background
     * runner saves them before a page asks, and a merge that failed owes none.
     */
    public function testAMergeThatCommitsOwesThePostersOfTheTitlesItMerged(): void
    {
        $this->titlePathResolver->method('getTitlePath')->willReturn('');
        $this->servarrSyncService->method('syncForceForDirectories')
            ->willReturnCallback(function (array $paths, bool $bulk, mixed $progress, array $skip, ?\App\Library\Merge\DeferredMerge $deferred): MediaManagerSyncStats {
                $deferred?->owe([5]);
                return $this->servarrStats();
            });
        $identities = self::createConfiguredStub(\App\Library\Identity\MediaIdentityRepository::class, [
            'findTitleIdentitiesByPaths' => Result::successWithArray([]),
            'findTitleIdsUnderPaths' => Result::successWithArray([1, 2]),
        ]);
        $directory = $this->createTemporaryDirectory('poster-saves');
        $owed = new PosterSavesOwed($directory);
        $this->mergeService = $this->createMock(MetadataMergeService::class);
        $this->mergeService->expects(self::once())->method('mergeTitles')->willReturn(Result::successWithInt(3));

        $this->runEnrichment(new ScanGates(forcePopulateServarr: true), rawDirs: ['/lib'], cleanupDirs: ['/lib'], identityRepository: $identities, posterSaves: $owed);

        $files = array_values(self::settledFiles($directory, $owed));
        self::assertSame([5, 1, 2], $files[0]['titles'] ?? null);
        self::assertFalse($files[0]['byAPerson'], 'Nobody started this scan.');
    }

    /** The posters of a scan a person started are owed as that person's, so they wait for no startup wait. */
    public function testAPersonsScanOwesItsPostersAsThatPersons(): void
    {
        $this->titlePathResolver->method('getTitlePath')->willReturn('');
        $this->servarrSyncService->method('syncForceForDirectories')->willReturn($this->servarrStats());
        $identities = self::createConfiguredStub(\App\Library\Identity\MediaIdentityRepository::class, [
            'findTitleIdentitiesByPaths' => Result::successWithArray([]),
            'findTitleIdsUnderPaths' => Result::successWithArray([4]),
        ]);
        $directory = $this->createTemporaryDirectory('poster-saves');
        $owed = new PosterSavesOwed($directory);
        $this->mergeService->method('mergeTitles')->willReturn(Result::successWithInt(1));

        $this->runEnrichment(new ScanGates(forcePopulateServarr: true), rawDirs: ['/lib'], cleanupDirs: ['/lib'], identityRepository: $identities, posterSaves: $owed, start: ScanStart::Person);

        $files = array_values(self::settledFiles($directory, $owed));
        self::assertSame([4], $files[0]['titles'] ?? null);
        self::assertTrue($files[0]['byAPerson']);
    }

    /** @return array<string, array{titles: list<int>, at: int, byAPerson: bool}> what the files say once they are old enough to be read */
    private static function settledFiles(string $directory, PosterSavesOwed $owed): array
    {
        foreach (glob($directory . '/*') ?: [] as $file) {
            touch($file, time() - 60);
        }

        return $owed->owed();
    }

    public function testAFailedMergeOwesNoPoster(): void
    {
        $this->titlePathResolver->method('getTitlePath')->willReturn('');
        $this->servarrSyncService->method('syncForceForDirectories')->willReturn($this->servarrStats());
        $identities = self::createConfiguredStub(\App\Library\Identity\MediaIdentityRepository::class, [
            'findTitleIdentitiesByPaths' => Result::successWithArray([]),
            'findTitleIdsUnderPaths' => Result::successWithArray([1]),
        ]);
        $directory = $this->createTemporaryDirectory('poster-saves');
        $this->mergeService = $this->createMock(MetadataMergeService::class);
        $this->mergeService->expects(self::once())->method('mergeTitles')->willReturn(Result::databaseFailure('database is locked'));

        $this->runEnrichment(new ScanGates(forcePopulateServarr: true), rawDirs: ['/lib'], cleanupDirs: ['/lib'], identityRepository: $identities, posterSaves: new PosterSavesOwed($directory));

        self::assertSame([], glob($directory . '/*') ?: []);
    }

    public function testTheDebtIsRecordedBeforeTheFirstSatelliteWriteAndSettledAfterTheMerge(): void
    {
        $order = [];
        $debts = $this->createMock(\App\Library\Merge\ScanOwedMergeRepository::class);
        $debts->method('findAbandoned')->willReturn(Result::successWithArray([]));
        $debts->expects(self::once())->method('record')->with(0)
            ->willReturnCallback(static function () use (&$order): Result {
                $order[] = 'record';
                return Result::successWithInt(1);
            });
        $debts->expects(self::once())->method('settle')->with([], 0)
            ->willReturnCallback(static function () use (&$order): Result {
                $order[] = 'settle';
                return Result::successWithInt(1);
            });
        $this->titlePathResolver->method('getTitlePath')->willReturn('');
        $this->servarrSyncService->method('syncForceForDirectories')
            ->willReturnCallback(function () use (&$order): MediaManagerSyncStats {
                $order[] = 'sync';
                return $this->servarrStats();
            });
        $identities = self::createConfiguredStub(\App\Library\Identity\MediaIdentityRepository::class, [
            'findTitleIdentitiesByPaths' => Result::successWithArray([]),
            'findTitleIdsUnderPaths' => Result::successWithArray([1]),
        ]);
        $this->mergeService = $this->createMock(MetadataMergeService::class);
        $this->mergeService->method('mergeTitles')
            ->willReturnCallback(static function () use (&$order): Result {
                $order[] = 'merge';
                return Result::successWithInt(1);
            });

        $this->runEnrichment(new ScanGates(forcePopulateServarr: true), rawDirs: ['/lib'], cleanupDirs: ['/lib'], owedScanMerges: $debts, identityRepository: $identities);

        self::assertSame(['record', 'sync', 'sync', 'sync', 'merge', 'settle'], $order);
    }

    public function testAFailedFinalMergeLeavesTheDebtForTheNextScan(): void
    {
        $debts = $this->createMock(\App\Library\Merge\ScanOwedMergeRepository::class);
        $debts->method('findAbandoned')->willReturn(Result::successWithArray([]));
        $debts->method('record')->willReturn(Result::successWithInt(1));
        $debts->expects(self::never())->method('settle');
        $this->titlePathResolver->method('getTitlePath')->willReturn('');
        $this->servarrSyncService->method('syncForceForDirectories')->willReturn($this->servarrStats());
        $identities = self::createConfiguredStub(\App\Library\Identity\MediaIdentityRepository::class, [
            'findTitleIdentitiesByPaths' => Result::successWithArray([]),
            'findTitleIdsUnderPaths' => Result::successWithArray([1]),
        ]);
        $this->mergeService = $this->createMock(MetadataMergeService::class);
        $this->mergeService->method('mergeTitles')->willReturn(Result::databaseFailure('database is locked'));

        $this->runEnrichment(new ScanGates(forcePopulateServarr: true), rawDirs: ['/lib'], cleanupDirs: ['/lib'], owedScanMerges: $debts, identityRepository: $identities);
    }

    /**
     * A scan that died between its satellite writes and its merge left titles whose
     * canonical columns no later scan knows to fix. The next scan's one merge covers the
     * library and settles both debts.
     */
    public function testAScanAfterAnInterruptedOneMergesTheWholeLibraryOnceAndSettlesBothDebts(): void
    {
        $debts = $this->createMock(\App\Library\Merge\ScanOwedMergeRepository::class);
        $debts->expects(self::once())->method('findAbandoned')->with(0)->willReturn(Result::successWithArray([41 => 'a']));
        $debts->method('record')->willReturn(Result::successWithInt(1));
        $debts->expects(self::once())->method('settle')->with([41 => 'a'], 0)->willReturn(Result::successWithInt(2));
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([]);
        $this->mergeService = $this->createMock(MetadataMergeService::class);
        $this->mergeService->expects(self::once())->method('mergeAll')->willReturn(Result::successWithInt(0));
        $this->mergeService->expects(self::never())->method('mergeTitles');

        $this->runEnrichment(new ScanGates(populateMediaInfo: true), rawDirs: [], cleanupDirs: ['/lib'], owedScanMerges: $debts);
    }

    /**
     * A row reads canonical values only the merge writes, so the browser hears about a
     * Servarr-updated title after the final merge, never before it.
     */
    public function testUpdatedRowsAreAnnouncedAfterTheFinalMerge(): void
    {
        $order = [];
        $this->titlePathResolver->method('getTitlePath')->willReturn('');
        $stats = new MediaManagerSyncStats();
        $stats->recordSyncedTitle(9, true);
        $stats->recordUpsertedFile(91);
        $stats->recordChangedFile(91, 9);
        $stats->recordUpsertedFile(92);
        $stats->changedRows()->entry(4);
        $stats->changedRows()->volume(5);
        $this->servarrSyncService->method('syncForceForDirectories')->willReturn($stats);
        $this->mediaFileRepository->method('findLiveFileIdsByTitleIds')->willReturnMap([[[9], Result::successWithArray([90])]]);
        $this->mediaFileRepository->method('findLiveFileIdsByEntryIds')->willReturnMap([[[4, 6], Result::successWithArray([94])]]);
        $this->mediaFileRepository->method('findLiveFileIdsByVolumeIds')->willReturnMap([[[5], Result::successWithArray([95])]]);
        $this->rowPublisher = self::createStub(RowUpdatePublisher::class);
        $this->rowPublisher->method('publishFileUpdated')
            ->willReturnCallback(static function (int $fileId) use (&$order): void {
                $order[] = 'publish ' . $fileId;
            });
        $identities = self::createConfiguredStub(\App\Library\Identity\MediaIdentityRepository::class, [
            'findTitleIdentitiesByPaths' => Result::successWithArray([]),
            'findTitleIdsUnderPaths' => Result::successWithArray([9]),
        ]);
        $this->mergeService = $this->createMock(MetadataMergeService::class);
        $this->mergeService->method('mergeTitles')
            ->willReturnCallback(static function (array $titleIds, ?callable $onChunk, ?ChangedRows $changes) use (&$order): Result {
                $order[] = 'merge';
                $changes?->entry(6);
                return Result::successWithInt(1);
            });

        $this->runEnrichment(new ScanGates(forcePopulateServarr: true), rawDirs: ['/lib'], cleanupDirs: ['/lib'], identityRepository: $identities);

        // 92 was read again and held its values. The merge changed a value of entry 6.
        self::assertSame(['merge', 'publish 91', 'publish 90', 'publish 95', 'publish 94'], $order);
    }

    /**
     * A failed read of the changed title's files is logged, and the file the sync changed is
     * still announced, rather than the read counting as a title with no file and no log.
     */
    public function testAFailedReadOfTheChangedTitlesFilesIsLoggedAndTheChangedFileStillAnnounced(): void
    {
        $published = [];
        $logged = [];
        $this->titlePathResolver->method('getTitlePath')->willReturn('');
        $stats = new MediaManagerSyncStats();
        $stats->recordSyncedTitle(9, true);
        $stats->recordUpsertedFile(91);
        $stats->recordChangedFile(91, 9);
        $this->servarrSyncService->method('syncForceForDirectories')->willReturn($stats);
        $this->mediaFileRepository->method('findLiveFileIdsByTitleIds')->willReturn(Result::databaseFailure('execute failed (1): integer overflow'));
        $this->rowPublisher = self::createStub(RowUpdatePublisher::class);
        $this->rowPublisher->method('publishFileUpdated')->willReturnCallback(static function (int $fileId) use (&$published): void {
            $published[] = $fileId;
        });
        $this->logger->method('log')->willReturnCallback(static function (\App\Core\Models\LogLevel $level, string|array $message) use (&$logged): void {
            $logged[] = $level->name . ': ' . (is_string($message) ? $message : (string) json_encode($message));
        });
        $identities = self::createConfiguredStub(\App\Library\Identity\MediaIdentityRepository::class, [
            'findTitleIdentitiesByPaths' => Result::successWithArray([]),
            'findTitleIdsUnderPaths' => Result::successWithArray([9]),
        ]);
        $this->mergeService = $this->createMock(MetadataMergeService::class);
        $this->mergeService->method('mergeTitles')->willReturn(Result::successWithInt(1));

        $this->runEnrichment(new ScanGates(forcePopulateServarr: true), rawDirs: ['/lib'], cleanupDirs: ['/lib'], identityRepository: $identities);

        self::assertSame([91], $published);
        self::assertNotEmpty(array_filter($logged, static fn(string $line): bool => str_contains($line, ChangedRows::UNREAD)), implode("\n", $logged));
    }

    public function testAPlainScanWithNothingToMergeStillSettlesItsDebt(): void
    {
        $debts = $this->createMock(\App\Library\Merge\ScanOwedMergeRepository::class);
        $debts->method('findAbandoned')->willReturn(Result::successWithArray([]));
        $debts->method('record')->willReturn(Result::successWithInt(1));
        $debts->expects(self::once())->method('settle')->with([], 0)->willReturn(Result::successWithInt(1));
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([]);
        $this->mergeService = $this->createMock(MetadataMergeService::class);
        $this->mergeService->expects(self::never())->method('mergeTitles');
        $this->mergeService->expects(self::never())->method('mergeAll');

        $this->runEnrichment(new ScanGates(populateMediaInfo: true), rawDirs: [], cleanupDirs: ['/lib'], owedScanMerges: $debts);
    }

    /**
     * A scan that changed no title merges the titles it owes all the same, because owed work that
     * waits for an unrelated change breaks the scan contract, and a scan that read an NFO file
     * repays even with nothing owed, because the people of an album join its artist's files then.
     */
    #[DataProvider('nfoReadingScans')]
    public function testAScanThatChangedNoTitleRepaysTheMergesItOwes(bool $reads, bool $owes, int $repaid): void
    {
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([]);
        $this->mergeService = $this->createMock(MetadataMergeService::class);
        $this->mergeService->expects(self::never())->method('mergeTitles');
        $owed = $this->createMock(\App\Library\Merge\MediaTitleOwedMerges::class);
        $owed->expects(self::exactly($repaid))->method('repay')->willReturn(Result::successWithInt($owes ? 1 : 0));
        $owed->method('oweRecordedConnections')->willReturn(Result::successWithInt(0));
        $owed->method('owedTitles')->willReturn(Result::successWithInt($owes ? 1 : 0));
        $owed->method('anyOwed')->willReturn(Result::successWithBool($owes));
        $libraries = FixedLibraryRegistry::of([new Library('lib', 'Lib', '', [new LibraryPath('/lib', 'movie', 1, null, false, readNfo: $reads)])]);
        $gates = new ScanGates(reconcileFiles: true);
        $registry = StubConnectionRegistry::allScanProviders()->providers();

        $this->runEnrichment(
            $gates,
            rawDirs: [],
            cleanupDirs: ['/lib'],
            progress: self::buildScanProgressReporterFactory($registry, libraries: $libraries)->create($gates, new \App\Library\Scanner\NullScanProgressListener()),
            mediaTitleOwedMerges: $owed,
        );
    }

    /**
     * A connection turned on or off is recorded alone, so the scan owes its titles a merge before
     * it counts the titles owed, and the bar prices the merge step with them rather than standing
     * at 99% while it merges them.
     */
    public function testAScanOwesTheTitlesOfAConnectionTurnedOnOrOffBeforeItCountsTheOwedTitles(): void
    {
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([]);
        $calls = [];
        $owed = $this->createMock(\App\Library\Merge\MediaTitleOwedMerges::class);
        $owed->expects(self::atLeastOnce())->method('oweRecordedConnections')->willReturnCallback(static function () use (&$calls): Result {
            $calls[] = 'owe';

            return Result::successWithInt(3);
        });
        $owed->method('owedTitles')->willReturnCallback(static function () use (&$calls): Result {
            $calls[] = 'count';

            return Result::successWithInt(3);
        });
        $owed->method('anyOwed')->willReturn(Result::successWithBool(true));
        $owed->method('repay')->willReturn(Result::successWithInt(0));
        $gates = new ScanGates(reconcileFiles: true);

        $this->runEnrichment($gates, rawDirs: [], cleanupDirs: ['/lib'], mediaTitleOwedMerges: $owed);

        self::assertSame(['owe', 'count'], array_slice($calls, 0, 2));
    }

    /** @return iterable<string, array{bool, bool, int}> */
    public static function nfoReadingScans(): iterable
    {
        yield 'a path reads, merges owed' => [true, true, 1];
        yield 'a path reads, nothing owed' => [true, false, 1];
        yield 'no path reads, merges owed' => [false, true, 1];
        yield 'no path reads, nothing owed' => [false, false, 0];
    }

    /**
     * A large library's scans 193 and 194 found tens of thousands of NFO files and thumbnails another program wrote
     * beside the videos of 704 series, and asked Sonarr and Plex about all 704. A title whose only
     * new files are kinds a source does not read is not asked of that source: Sonarr and Plex
     * read the title a new episode changed, and Jellyfin and Emby, which read NFO files and
     * images, read both.
     */
    /**
     * A plain scan's Jellyfin and Emby pass asks for the sweep that follows a full walk the count
     * check started, which removes a library's stale rows when the walk saw every item the server
     * counts, as Get Recent Changes from Managers and Servers does. Scan & Update sweeps every
     * library it walked anyway, so it does not ask for it.
     */
    public function testAPlainScanAsksForTheSweepAfterTheCountCheckAndScanAndUpdateDoesNot(): void
    {
        foreach (['a plain scan' => [new ScanGates(populatePlex: true), true], 'Scan & Update' => [new ScanGates(populatePlex: true, forcedMediaServers: ['jellyfin', 'emby']), false]] as $case => [$gates, $asks]) {
            $this->setUp();
            $state = new ScanState();
            $state->noteChangedTitlePath('/tv/New Episode', 'video');
            $asked = [];
            $this->plexSyncService->method('syncScopedForPaths')->willReturn([]);
            $this->jellyfinSyncService->method('syncScopedForPaths')
                ->willReturnCallback(static function (\App\MediaServer\MediaServerService $service, array $paths, bool $sweep, bool $respectWatermark = false, mixed $progress = null, bool $fullWalk = true, mixed $music = null, mixed $merge = null, array $pending = [], bool $sweepsAfterCountCheck = false) use (&$asked): array {
                    $asked[$service->value] = [$sweep, $sweepsAfterCountCheck];
                    return [];
                });

            $this->runEnrichment($gates, rawDirs: ['/tv'], cleanupDirs: ['/tv'], state: $state);

            self::assertSame(['jellyfin' => [!$asks, $asks], 'emby' => [!$asks, $asks]], $asked, $case);
        }
    }

    public function testEachSourceReadsAgainOnlyTheTitlesAFileKindItReadsChanged(): void
    {
        $state = new ScanState();
        $state->noteChangedTitlePath('/tv/Sidecars Only', 'text');
        $state->noteChangedTitlePath('/tv/Sidecars Only', 'image');
        $state->noteChangedTitlePath('/tv/New Episode', 'video');
        $state->noteChangedTitlePath('/tv/New Subtitle', 'subtitle');
        $managerScopes = [];
        $this->servarrSyncService->method('syncChangedTitles')->willReturnCallback(function (array $paths) use (&$managerScopes): MediaManagerSyncStats {
            $managerScopes[] = $paths;

            return $this->servarrStats();
        });
        $scopes = [];
        $this->plexSyncService->method('syncScopedForPaths')
            ->willReturnCallback(static function (array $paths) use (&$scopes): array {
                $scopes['plex'] = $paths;
                return [];
            });
        $this->jellyfinSyncService->method('syncScopedForPaths')
            ->willReturnCallback(static function (\App\MediaServer\MediaServerService $service, array $paths) use (&$scopes): array {
                $scopes[$service->value] = $paths;
                return [];
            });

        $this->runEnrichment(new ScanGates(populateServarr: true, populatePlex: true), rawDirs: ['/tv'], cleanupDirs: ['/tv'], state: $state);

        self::assertSame([['/tv/New Episode']], array_values(array_unique($managerScopes, SORT_REGULAR)), 'Sonarr reads only the title a video changed.');
        self::assertSame(['/tv/New Episode', '/tv/New Subtitle'], $scopes['plex'] ?? null);
        self::assertSame(['/tv/Sidecars Only', '/tv/New Episode', '/tv/New Subtitle'], $scopes['jellyfin'] ?? null);
        self::assertSame(['/tv/Sidecars Only', '/tv/New Episode', '/tv/New Subtitle'], $scopes['emby'] ?? null);
        self::assertSame(['/tv/Sidecars Only', '/tv/New Episode', '/tv/New Subtitle'], $state->getChangedTitlePaths(), 'The ledger keeps every title for the scan\'s own passes.');
    }

    /** Each lane takes the titles a file kind its source reads changed, and a provider's every one. */
    /**
     * The media servers' lanes run beside media info for as long as the largest of their own
     * lists takes, not the whole ledger. A scan that found thumbnails beside 3,000 series and one
     * new episode gives Plex one title, so media info's time left is not stretched by the rest.
     */
    public function testTheServerLanesAreSizedByTheLargestOfTheirOwnLists(): void
    {
        $state = new ScanState();
        $paths = [];
        for ($i = 1; $i <= 3_000; $i++) {
            $state->noteChangedTitlePath('/tv/Thumbnails ' . $i, 'image');
            $paths[] = '/tv/Thumbnails ' . $i;
        }
        $state->noteChangedTitlePath('/tv/New Episode', 'video');
        $paths[] = '/tv/New Episode';
        $registry = StubConnectionRegistry::withTypes('sonarr', 'plex')->providers();
        $factory = self::buildScanProgressReporterFactory($registry);
        $progress = $factory->create(ScanGates::scan(), new \App\Library\Scanner\NullScanProgressListener());
        $expected = $factory->create(ScanGates::scan(), new \App\Library\Scanner\NullScanProgressListener());
        MediaInfoStep::in($expected)?->sizeServerLanes(1);
        $whole = $factory->create(ScanGates::scan(), new \App\Library\Scanner\NullScanProgressListener());
        MediaInfoStep::in($whole)?->sizeServerLanes(count($paths));
        self::assertNotEquals(MediaInfoStep::in($expected)?->serverLaneSeconds(), MediaInfoStep::in($whole)?->serverLaneSeconds(), 'The two sizes differ, so the test tells them apart.');

        $this->runEnrichment(
            ScanGates::scan(),
            rawDirs: ['/tv'],
            cleanupDirs: ['/tv'],
            state: $state,
            registry: $registry,
            progress: $progress,
            parallelPlan: \App\Library\Scanner\Parallel\ParallelEnrichmentPlan::parallel($paths, [], [], [ScanPhases::lane('sonarr'), ScanPhases::lane('plex')]),
        );

        self::assertSame(MediaInfoStep::in($expected)?->serverLaneSeconds(), MediaInfoStep::in($progress)?->serverLaneSeconds());
    }

    public function testEachLaneTakesTheTitlesAFileKindItsSourceReadsChanged(): void
    {
        $state = new ScanState();
        $state->noteChangedTitlePath('/tv/Sidecars Only', 'image');
        $state->noteChangedTitlePath('/tv/New Episode', 'video');
        $seen = null;

        $this->runEnrichment(
            ScanGates::scan(),
            rawDirs: ['/tv'],
            cleanupDirs: ['/tv'],
            state: $state,
            parallelPlan: \App\Library\Scanner\Parallel\ParallelEnrichmentPlan::parallel(['/tv/Sidecars Only', '/tv/New Episode'], [], [], [ScanPhases::lane('sonarr'), ScanPhases::lane('plex'), ScanPhases::lane('jellyfin')]),
            laneTitlePathsCheck: static function (mixed $byLane) use (&$seen): void {
                $seen = $byLane;
            },
        );

        self::assertSame(
            ['sonarr' => ['/tv/New Episode'], 'plex' => ['/tv/New Episode'], 'jellyfin' => ['/tv/Sidecars Only', '/tv/New Episode']],
            $seen,
        );
    }

    /**
     * The lanes start with the number of files the walk counted, because the memory Automatic
     * keeps for the scanning process grows with it.
     */
    public function testTheLanesStartWithTheNumberOfFilesTheWalkCounted(): void
    {
        $state = $this->stateWithChangedTitles(['/tv/Show']);
        foreach (['/tv/Show/a.mkv', '/tv/Show/b.mkv', '/tv/Show/c.nfo'] as $file) {
            $state->incrementScanned($file);
        }
        $seen = null;

        $this->runEnrichment(
            ScanGates::scan(),
            rawDirs: ['/tv'],
            cleanupDirs: ['/tv'],
            state: $state,
            parallelPlan: \App\Library\Scanner\Parallel\ParallelEnrichmentPlan::parallel(['/tv/Show'], [], [], [ScanPhases::lane('sonarr'), ScanPhases::lane('plex')]),
            scanFilesCheck: static function (mixed $files) use (&$seen): void {
                $seen = $files;
            },
        );

        self::assertSame(3, $seen);
    }

    /**
     * A scan that takes up the merge an interrupted scan left merges the whole library, so its
     * lanes start with the number of files the library holds, although its own walk counted none.
     * Without it Automatic keeps only the base of the memory for the scanning process, which a
     * merge of a large library outgrows.
     */
    public function testAScanThatMergesTheWholeLibraryStartsItsLanesWithTheLibrarysFileCount(): void
    {
        $debts = $this->createMock(\App\Library\Merge\ScanOwedMergeRepository::class);
        $debts->method('findAbandoned')->willReturn(Result::successWithArray([41 => 'a']));
        $debts->method('record')->willReturn(Result::successWithInt(1));
        $debts->method('settle')->willReturn(Result::successWithInt(2));
        $this->mergeService->method('mergeAll')->willReturn(Result::successWithInt(0));
        $files = self::createConfiguredStub(\App\Library\Files\MediaFileScopeRepository::class, ['countLiveFiles' => Result::successWithInt(500000)]);
        $seen = null;

        $this->runEnrichment(
            ScanGates::scan(),
            rawDirs: ['/tv'],
            cleanupDirs: ['/tv'],
            state: $this->stateWithChangedTitles(['/tv/Show']),
            owedScanMerges: $debts,
            parallelPlan: \App\Library\Scanner\Parallel\ParallelEnrichmentPlan::parallel(['/tv/Show'], [], [], [ScanPhases::lane('sonarr'), ScanPhases::lane('plex')]),
            scanFilesCheck: static function (mixed $files) use (&$seen): void {
                $seen = $files;
            },
            mediaFileScopeRepository: $files,
        );

        self::assertSame(500000, $seen);
    }

    /**
     * A scan that reads the media info an earlier scan left unread starts its lanes with the
     * number of those files when its own walk counted fewer, because it holds and merges them.
     */
    public function testAScanThatReadsLeftOverMediaInfoStartsItsLanesWithThatNumberOfFiles(): void
    {
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn(range(1, 40));
        $this->mediainfoRepository->method('filterMediaFileIdsByExtension')->willReturn([]);
        $state = $this->stateWithChangedTitles(['/tv/Show']);
        $state->incrementScanned('/tv/Show/a.mkv');
        $seen = null;

        $this->runEnrichment(
            ScanGates::scan(),
            rawDirs: ['/tv'],
            cleanupDirs: ['/tv'],
            state: $state,
            parallelPlan: \App\Library\Scanner\Parallel\ParallelEnrichmentPlan::parallel(['/tv/Show'], [], [], [ScanPhases::lane('sonarr'), ScanPhases::lane('plex')]),
            scanFilesCheck: static function (mixed $files) use (&$seen): void {
                $seen = $files;
            },
        );

        self::assertSame(40, $seen);
    }

    public function testEveryMediaServerSyncOfAScanDefersItsMerge(): void
    {
        $deferred = [];
        $this->plexSyncService->method('syncScopedForPaths')
            ->willReturnCallback(static function (array $paths, bool $sweep, bool $checkFiles, bool $watermark, mixed $progress, mixed $music, ?\App\Library\Merge\DeferredMerge $merge) use (&$deferred): array {
                $deferred[] = $merge !== null;
                return [];
            });
        $this->jellyfinSyncService->method('syncScopedForPaths')
            ->willReturnCallback(static function (mixed $service, array $paths, bool $sweep, bool $watermark, mixed $progress, bool $fullWalk, mixed $music, ?\App\Library\Merge\DeferredMerge $merge) use (&$deferred): array {
                $deferred[] = $merge !== null;
                return [];
            });

        $gates = new ScanGates(forcedMediaServers: ['plex', 'jellyfin', 'emby']);
        $this->runEnrichment($gates, rawDirs: ['/lib'], cleanupDirs: ['/lib']);

        self::assertSame([true, true, true], $deferred);
    }

    // Servarr routing & scope

    public function testForceServarrResolvesRawDirsWhenPresent(): void
    {
        $this->titlePathResolver->expects(self::once())->method('getTitlePath')
            ->with('/raw')->willReturn('/title/raw');
        $this->servarrSyncService->expects(self::exactly(3))->method('syncForceForDirectories')
            ->with(['/title/raw'], false)->willReturn($this->servarrStats());

        $this->runEnrichment(new ScanGates(forcePopulateServarr: true), rawDirs: ['/raw'], cleanupDirs: ['/cleanup']);
    }

    public function testServarrFallsBackToReconcileDirsWhenRawEmpty(): void
    {
        // rawDirs empty. Scope comes from reconcile cleanup dirs.
        $this->titlePathResolver->expects(self::once())->method('getTitlePath')
            ->with('/cleanup')->willReturn('/title/cleanup');
        $this->servarrSyncService->method('syncForceForDirectories')->willReturn($this->servarrStats());

        $this->runEnrichment(new ScanGates(forcePopulateServarr: true), rawDirs: [], cleanupDirs: ['/cleanup']);
    }

    public function testQuickServarrRunsOverTheTitlesTheScanChangedNotTheScannedDirs(): void
    {
        // The scope is the changed-title ledger, NOT rawDirs. Handing the scanned
        // directories to the quick sync is what made a plain scan a library-wide gap
        // fill (docs/LIBRARY_SCAN_CONTRACT.md).
        $this->servarrSyncService->expects(self::exactly(3))->method('syncChangedTitles')
            ->with(['/title/changed'], self::anything())->willReturn($this->servarrStats());
        $this->servarrSyncService->expects(self::never())->method('syncQuick');
        $this->servarrSyncService->expects(self::never())->method('syncForceForDirectories');

        $this->runEnrichment(
            new ScanGates(populateServarr: true),
            rawDirs: ['/raw'],
            cleanupDirs: [],
            state: $this->stateWithChangedTitles(['/title/changed']),
            coversEveryLibrary: true,
        );
    }

    /**
     *  Inbound tag mappings converge from the scan's own ledger
     *
     * `system-title-tag-reconcile` was registered and referenced by nothing, so a
     * Sonarr mapping never came back in line on its own. The scan already resolves
     * the changed-title ledger for the rule queue, and the Servarr phase is scoped
     * to that same ledger. So it is a superset of what a mapping sweep could have
     * to reconcile, and reconciling it here costs one scoped statement pair.
     *
     * @return \App\Library\TitleTags\ChangedTitleTagQueue&\PHPUnit\Framework\MockObject\Stub
     */
    private function queueReturning(int ...$titleIds): object
    {
        return self::createConfiguredStub(\App\Library\TitleTags\ChangedTitleTagQueue::class, [
            'queueChangedTitlePaths' => Result::successWithArray(
                ['rules' => 1, 'titles' => count($titleIds), 'title_ids' => array_values($titleIds)],
            ),
            'applyToChangedTitles' => Result::successWithArray(['rules' => 1, 'assignments' => 0, 'failures' => []]),
        ]);
    }

    /**
     * A title a scan finds carries its rule tags when the scan ends, and the rules run over
     * the ledger's titles alone, after the inbound sweep a rule on an app's tag reads.
     */
    public function testTheScanAppliesTheRulesToTheTitlesItChangedAfterTheInboundSweep(): void
    {
        $calls = [];
        $sync = $this->createMock(\App\Library\TitleTags\TitleTagInboundSync::class);
        $sync->method('readTags')->willReturnCallback(static function (?array $ids) use (&$calls): Result {
            $calls[] = ['inbound', $ids];

            return Result::successWithArray(['mappings' => 1, 'added' => 0, 'removed' => 0]);
        });
        $queue = $this->createMock(\App\Library\TitleTags\ChangedTitleTagQueue::class);
        $queue->method('queueChangedTitlePaths')
            ->willReturn(Result::successWithArray(['rules' => 2, 'titles' => 2, 'title_ids' => [41, 42]]));
        $queue->expects(self::once())->method('applyToChangedTitles')->with([41, 42])
            ->willReturnCallback(static function (array $ids) use (&$calls): Result {
                $calls[] = ['rules', $ids];

                return Result::successWithArray(['rules' => 2, 'assignments' => 1, 'failures' => []]);
            });

        $this->runEnrichment(
            ScanGates::scan(),
            rawDirs: ['/raw'],
            cleanupDirs: ['/cleanup'],
            state: $this->stateWithChangedTitles(['/title/changed']),
            changedTitleTagQueue: $queue,
            titleTagInboundSync: $sync,
        );

        self::assertSame([['inbound', [41, 42]], ['rules', [41, 42]]], $calls);
    }

    /** A library with no enabled rule pays nothing for them at the end of a scan. */
    public function testAScanWithNoEnabledRuleRunsNone(): void
    {
        $queue = $this->createMock(\App\Library\TitleTags\ChangedTitleTagQueue::class);
        $queue->method('queueChangedTitlePaths')
            ->willReturn(Result::successWithArray(['rules' => 0, 'titles' => 1, 'title_ids' => [41]]));
        $queue->expects(self::never())->method('applyToChangedTitles');

        $this->runEnrichment(
            ScanGates::scan(),
            rawDirs: ['/raw'],
            cleanupDirs: ['/cleanup'],
            state: $this->stateWithChangedTitles(['/title/changed']),
            changedTitleTagQueue: $queue,
        );
    }

    public function testTheScanReconcilesTheInboundMappingsOfTheTitlesItChanged(): void
    {
        $sync = $this->createMock(\App\Library\TitleTags\TitleTagInboundSync::class);
        $sync->expects(self::once())->method('readTags')
            ->with([41, 42])
            ->willReturn(Result::successWithArray(['mappings' => 1, 'added' => 2, 'removed' => 0]));

        $this->runEnrichment(
            ScanGates::scan(),
            rawDirs: ['/raw'],
            cleanupDirs: ['/cleanup'],
            state: $this->stateWithChangedTitles(['/title/changed']),
            changedTitleTagQueue: $this->queueReturning(41, 42),
            titleTagInboundSync: $sync,
        );
    }

    /**
     * The parallel arrangement resolves the same ledger in the parent process. The
     * lanes never had to return their touched set for this to work.
     */
    public function testTheParallelArrangementReconcilesTheSameLedger(): void
    {
        $sync = $this->createMock(\App\Library\TitleTags\TitleTagInboundSync::class);
        $sync->expects(self::once())->method('readTags')
            ->with([7])
            ->willReturn(Result::successWithArray(['mappings' => 1, 'added' => 0, 'removed' => 0]));

        $this->runEnrichment(
            ScanGates::scan(),
            rawDirs: ['/lib'],
            cleanupDirs: ['/lib'],
            state: $this->stateWithChangedTitles(['/lane/covered']),
            parallelPlan: \App\Library\Scanner\Parallel\ParallelEnrichmentPlan::parallel(
                ['/lane/covered'],
                [],
                [],
                [ScanPhases::lane('radarr')],
            ),
            changedTitleTagQueue: $this->queueReturning(7),
            titleTagInboundSync: $sync,
        );
    }

    /**
     * A plain scan's gap fill is not an app's own sync, so it starts no tag sync and reads
     * no tag, whatever it discovered.
     */
    public function testAPlainScanStartsNoTagSync(): void
    {
        $this->servarrSyncService->method('syncChangedTitles')->willReturn($this->servarrStats());
        $trigger = $this->createMock(\App\Library\TitleTags\Sync\TagSyncTrigger::class);
        $trigger->expects(self::never())->method('afterAppSync');

        $this->runEnrichment(
            ScanGates::scan(),
            rawDirs: ['/raw'],
            cleanupDirs: ['/cleanup'],
            state: $this->stateWithChangedTitles(['/title/changed']),
            tagSyncTrigger: $trigger,
        );
    }

    /** Scan & Update syncs Servarr and Plex, and queues their connections' tag sync once. */
    public function testScanAndUpdateStartsTheTagSyncOfBothRolesInOneCall(): void
    {
        $this->servarrSyncService->method('syncForceForDirectories')->willReturn($this->servarrStats());
        $this->plexSyncService->method('syncScopedForPaths')->willReturn([]);
        $this->titlePathResolver->method('getTitlePath')->willReturn('/lib');
        $trigger = $this->createMock(\App\Library\TitleTags\Sync\TagSyncTrigger::class);
        $trigger->expects(self::once())->method('afterAppSync')
            ->with([...\App\Connections\Registry\ConnectionRole::MediaManager->types(), ...\App\Connections\Registry\ConnectionRole::MediaServer->types()])
            ->willReturn(Result::successWithArray([1, 4]));

        $this->runEnrichment(ScanGates::scanAndUpdate(), rawDirs: ['/lib'], cleanupDirs: ['/lib'], tagSyncTrigger: $trigger);
    }

    /** The parallel arrangement starts it from the parent, as it reconciles the ledger there. */
    public function testAForceServarrPassInLanesStartsTheServarrTagSync(): void
    {
        $trigger = $this->createMock(\App\Library\TitleTags\Sync\TagSyncTrigger::class);
        $trigger->expects(self::once())->method('afterAppSync')
            ->with(\App\Connections\Registry\ConnectionRole::MediaManager->types())
            ->willReturn(Result::successWithArray([1]));

        $this->runEnrichment(
            ScanGates::forcePopulateServarr(),
            rawDirs: ['/lib'],
            cleanupDirs: ['/lib'],
            parallelPlan: \App\Library\Scanner\Parallel\ParallelEnrichmentPlan::parallel(
                ['/lib'],
                [],
                [],
                [ScanPhases::lane('radarr')],
            ),
            tagSyncTrigger: $trigger,
        );
    }

    /**
     * The lane arrangement records what each lane's closing summary reported. The lab run that
     * closed on "no files were found" took this path, with its Sonarr lane reporting unchanged=1.
     */
    #[\PHPUnit\Framework\Attributes\Group('process')]
    public function testAForceServarrPassInLanesRecordsWhatTheLaneReported(): void
    {
        $base = $this->createTemporaryDirectory('enrich_lane_outcome');
        mkdir($base . '/app/bin', 0777, true);
        mkdir($base . '/ipc', 0777, true);
        file_put_contents($base . '/app/bin/scan-enrich.php', "<?php\n" . <<<'PHP'
            $scope = json_decode(file_get_contents(getenv('SCRIPTS_SCAN_ENRICH_SCOPE')), true);
            file_put_contents(
                $scope['progressFile'],
                json_encode(['type' => 'summary', 'phase' => 'sonarr', 'counts' => ['updated' => 0, 'unchanged' => 1, 'skipped' => 0, 'failed' => 0], 'merge' => [], 'changed' => []]) . "\n",
                FILE_APPEND,
            );
            exit(0);
            PHP);
        $laneConfig = self::createStub(Config::class);
        $laneConfig->method('getAppDir')->willReturn($base . '/app');
        $supervisor = new \App\Library\Scanner\Parallel\LaneSupervisor(new \App\Core\Utils\SystemMonotonicClock(), $laneConfig, $this->logger);
        $spawned = $supervisor->spawn([new \App\Library\Scanner\Parallel\LaneScope(
            lane: ScanPhases::lane('sonarr'),
            titlePaths: ['/lib/Show'],
            scanDirectories: ['/lib/Show'],
            cancelJobId: 0,
            parentPid: getmypid() === false ? 0 : getmypid(),
            progressFile: $base . '/ipc/lane_sonarr_progress.ndjson',
        )], $base . '/ipc');
        self::assertTrue($spawned->isSuccess(), $spawned->getMessage());
        $state = new ScanState();

        $this->runEnrichment(
            ScanGates::forcePopulateServarr(),
            rawDirs: ['/lib/Show'],
            cleanupDirs: ['/lib/Show'],
            state: $state,
            parallelPlan: \App\Library\Scanner\Parallel\ParallelEnrichmentPlan::parallel(
                ['/lib/Show'],
                [],
                [],
                [ScanPhases::lane('sonarr')],
            ),
            laneSupervisor: $supervisor,
        );

        $sonarr = array_values(array_filter(
            $state->stats()->getEnrichmentOutcomes(),
            static fn(\App\Library\Models\EnrichmentOutcome $outcome): bool => $outcome->phase === ScanPhases::of('sonarr'),
        ))[0];
        self::assertSame(ScanPhases::of('sonarr'), $sonarr->phase);
        self::assertSame(1, $sonarr->refreshed);
        self::assertSame(0, $sonarr->changed);
    }

    /**
     * Once every lane has exited and media info still has a batch to read, the titles the
     * lanes wrote are merged between two batches and announced, and the final merge covers
     * them again. A held album waits for the final merge, and so does what the media servers
     * show, because the scan records the renamed files it awaits on them only after its lanes.
     */
    public function testTheTitlesTheLanesFinishedAreMergedBeforeMediaInfoEnds(): void
    {
        $supervisor = $this->laneSupervisorThatWrote('radarr', merge: [11, 12, 13], updated: [11], files: [111]);
        $merges = $this->readTwoMediaInfoBatches();
        $published = [];
        $this->rowPublisher->method('publishFileUpdated')
            ->willReturnCallback(function (int $fileId) use (&$published): void {
                $published[] = [$this->mediaInfoBatch, $fileId];
            });
        $this->mediaFileRepository->method('findLiveFileIdsByTitleIds')->willReturn(Result::successWithArray([110]));

        $this->runEnrichment(
            ScanGates::scan(),
            rawDirs: ['/lib'],
            cleanupDirs: ['/lib'],
            state: $this->stateWithChangedTitles(['/lib/Film']),
            parallelPlan: \App\Library\Scanner\Parallel\ParallelEnrichmentPlan::parallel(['/lib/Film'], ['/music/Held'], [13], [ScanPhases::lane('radarr')]),
            laneSupervisor: $supervisor,
        );

        self::assertSame([[1, [11, 12]], [2, [11, 12, 13]]], $merges->getArrayCopy());
        self::assertSame([false, true], $this->judgedServers, 'The final merge judges what the servers show.');
        self::assertContains([1, 111], $published);
        self::assertContains([1, 110], $published);
        $captured = $this->taskLog->flushJobLogBuffer();
        self::assertNotNull($captured);
        self::assertStringContainsString('Merged 2 titles the connection lanes finished', $captured);
    }

    /**
     * A metadata provider's lane runs beside the others, hears from the parent when each of them
     * answers and when the unlisted check is done, and ends once every source has answered.
     * Its titles reach the final merge, and no provider phase runs in this process.
     */
    #[\PHPUnit\Framework\Attributes\Group('process')]
    public function testAProviderLaneRunsBesideTheOthersAndEndsOnceEverySourceAnswered(): void
    {
        $base = $this->createTemporaryDirectory('enrich_provider_lane');
        mkdir($base . '/app/bin', 0777, true);
        mkdir($base . '/ipc', 0777, true);
        file_put_contents($base . '/app/bin/scan-enrich.php', "<?php\n" . sprintf(<<<'PHP'
            $scope = json_decode(file_get_contents(getenv('SCRIPTS_SCAN_ENRICH_SCOPE')), true);
            $line = static fn(array $event): int|false => file_put_contents($scope['progressFile'], json_encode($event) . "\n", FILE_APPEND);
            if ($scope['lane'] === 'thetvdb') {
                $deadline = microtime(true) + 20;
                while (!str_contains((string) @file_get_contents($scope['inboxFile']), '"done"') && microtime(true) < $deadline) {
                    usleep(20000);
                }
                file_put_contents(%s, (string) file_get_contents($scope['inboxFile']));
                $line(['type' => 'advance', 'phase' => 'thetvdb', 'done' => 1, 'total' => 1]);
                $line(['type' => 'summary', 'phase' => 'thetvdb', 'counts' => ['fetched' => 1, 'unchanged' => 2, 'failed' => 0, 'changed' => 1], 'merge' => [21], 'changed' => ['titles' => [21], 'files' => []]]);
            } else {
                $line(['type' => 'end', 'phase' => 'radarr', 'note' => '']);
                $line(['type' => 'summary', 'phase' => 'radarr', 'counts' => ['updated' => 1, 'unchanged' => 0, 'skipped' => 0, 'failed' => 0], 'merge' => [11], 'changed' => []]);
            }
            exit(0);
            PHP, var_export($base . '/thetvdb.inbox', true)));
        $laneConfig = self::createStub(Config::class);
        $laneConfig->method('getAppDir')->willReturn($base . '/app');
        $supervisor = new \App\Library\Scanner\Parallel\LaneSupervisor(new \App\Core\Utils\SystemMonotonicClock(), $laneConfig, $this->logger);
        $parent = getmypid() === false ? 0 : getmypid();
        $spawned = $supervisor->spawn([
            new \App\Library\Scanner\Parallel\LaneScope(ScanPhases::lane('radarr'), ['/lib/Film'], ['/lib'], 0, $parent, $base . '/ipc/lane_radarr_progress.ndjson'),
            new \App\Library\Scanner\Parallel\LaneScope(ScanPhases::lane('thetvdb'), ['/lib/Film'], ['/lib'], 0, $parent, $base . '/ipc/lane_thetvdb_progress.ndjson', providerPass: 'changed', inboxFile: $base . '/ipc/lane_thetvdb_inbox.ndjson'),
        ], $base . '/ipc');
        self::assertTrue($spawned->isSuccess(), $spawned->getMessage());
        $merged = [];
        $this->mergeService = $this->createMock(MetadataMergeService::class);
        $this->mergeService->method('mergeTitles')->willReturnCallback(static function (array $titleIds) use (&$merged): Result {
            array_push($merged, ...$titleIds);

            return Result::successWithArray([]);
        });
        $providers = $this->createMock(\App\MetadataProvider\MetadataProviderScanPhases::class);
        $providers->expects(self::never())->method('run');
        $state = $this->stateWithChangedTitles(['/lib/Film']);

        $this->runEnrichment(
            ScanGates::scan(),
            rawDirs: ['/lib'],
            cleanupDirs: ['/lib'],
            state: $state,
            registry: StubConnectionRegistry::withTypes('radarr', 'thetvdb')->providers(),
            parallelPlan: \App\Library\Scanner\Parallel\ParallelEnrichmentPlan::parallel(['/lib/Film'], [], [], [ScanPhases::lane('radarr'), ScanPhases::lane('thetvdb')], providerPasses: ['thetvdb' => 'changed']),
            laneSupervisor: $supervisor,
            metadataProviderPhases: $providers,
        );

        $types = array_map(
            static fn(string $line): string => \App\Core\Utils\Cast::toString(\App\Core\Utils\Cast::toStringKeyedArray(json_decode($line, true))['type'] ?? null),
            array_values(array_filter(explode("\n", (string) file_get_contents($base . '/thetvdb.inbox')))),
        );
        self::assertContains('sources', $types, 'The provider lane heard that a source answered.');
        self::assertSame('done', $types[count($types) - 1], 'Every source had answered before the lane ended.');
        self::assertContains(21, $merged, 'The provider lane\'s titles reach the final merge.');
        self::assertContains(11, $merged);
        $tvdb = array_values(array_filter(
            $state->stats()->getEnrichmentOutcomes(),
            static fn(\App\Library\Models\EnrichmentOutcome $outcome): bool => $outcome->phase === ScanPhases::of('thetvdb'),
        ));
        self::assertCount(1, $tvdb);
        self::assertSame(3, $tvdb[0]->refreshed);
        self::assertSame(1, $tvdb[0]->changed);
        self::assertFalse($supervisor->hasRunningChildren());
    }

    /**
     * A provider lane that dies before it opens its pass owes nothing itself, and a title the scan
     * finds after it died never reaches it. The scan owes the provider every title of its ledger,
     * so the next scan of any kind fetches them.
     */
    #[\PHPUnit\Framework\Attributes\Group('process')]
    public function testAProviderLaneThatDiesLeavesTheScansTitlesOwed(): void
    {
        $base = $this->createTemporaryDirectory('enrich_provider_lane_dies');
        mkdir($base . '/app/bin', 0777, true);
        mkdir($base . '/ipc', 0777, true);
        file_put_contents($base . '/app/bin/scan-enrich.php', "<?php\n" . <<<'PHP'
            $scope = json_decode(file_get_contents(getenv('SCRIPTS_SCAN_ENRICH_SCOPE')), true);
            if ($scope['lane'] === 'thetvdb') {
                exit(1);
            }
            $line = static fn(array $event): int|false => file_put_contents($scope['progressFile'], json_encode($event) . "\n", FILE_APPEND);
            $line(['type' => 'end', 'phase' => 'radarr', 'note' => '']);
            $line(['type' => 'summary', 'phase' => 'radarr', 'counts' => ['updated' => 1, 'unchanged' => 0, 'skipped' => 0, 'failed' => 0], 'merge' => [11], 'changed' => []]);
            exit(0);
            PHP);
        $laneConfig = self::createStub(Config::class);
        $laneConfig->method('getAppDir')->willReturn($base . '/app');
        $supervisor = new \App\Library\Scanner\Parallel\LaneSupervisor(new \App\Core\Utils\SystemMonotonicClock(), $laneConfig, $this->logger);
        $parent = getmypid() === false ? 0 : getmypid();
        $spawned = $supervisor->spawn([
            new \App\Library\Scanner\Parallel\LaneScope(ScanPhases::lane('radarr'), ['/lib/Film'], ['/lib'], 0, $parent, $base . '/ipc/lane_radarr_progress.ndjson'),
            new \App\Library\Scanner\Parallel\LaneScope(ScanPhases::lane('thetvdb'), ['/lib/Film'], ['/lib'], 0, $parent, $base . '/ipc/lane_thetvdb_progress.ndjson', providerPass: 'changed', inboxFile: $base . '/ipc/lane_thetvdb_inbox.ndjson'),
        ], $base . '/ipc');
        self::assertTrue($spawned->isSuccess(), $spawned->getMessage());
        $owed = [];
        $providers = $this->createMock(\App\MetadataProvider\MetadataProviderScanPhases::class);
        $providers->expects(self::never())->method('run');
        $providers->method('oweFound')->willReturnCallback(static function (string $type, array $titlePaths) use (&$owed): void {
            $owed[$type] = $titlePaths;
        });
        // A title the walk found after the plan was made.
        $state = $this->stateWithChangedTitles(['/lib/Film', '/lib/Later']);

        $this->runEnrichment(
            ScanGates::scan(),
            rawDirs: ['/lib'],
            cleanupDirs: ['/lib'],
            state: $state,
            registry: StubConnectionRegistry::withTypes('radarr', 'thetvdb')->providers(),
            parallelPlan: \App\Library\Scanner\Parallel\ParallelEnrichmentPlan::parallel(['/lib/Film'], [], [], [ScanPhases::lane('radarr'), ScanPhases::lane('thetvdb')], providerPasses: ['thetvdb' => 'changed']),
            laneSupervisor: $supervisor,
            metadataProviderPhases: $providers,
        );

        self::assertSame(['thetvdb' => ['/lib/Film', '/lib/Later']], $owed);
    }

    /** A lane still running at the last boundary between batches leaves its titles to the final merge. */
    public function testALaneStillRunningLeavesItsTitlesToTheFinalMerge(): void
    {
        $release = $this->createTemporaryDirectory('enrich_lane_release') . '/release';
        $supervisor = $this->laneSupervisorThatWrote('radarr', merge: [11], waitFor: $release);
        $merges = $this->readTwoMediaInfoBatches(static function (int $batch) use ($release): void {
            if ($batch === 2) {
                touch($release);
            }
        });

        $this->runEnrichment(
            ScanGates::scan(),
            rawDirs: ['/lib'],
            cleanupDirs: ['/lib'],
            state: $this->stateWithChangedTitles(['/lib/Film']),
            parallelPlan: \App\Library\Scanner\Parallel\ParallelEnrichmentPlan::parallel(['/lib/Film'], [], [], [ScanPhases::lane('radarr')]),
            laneSupervisor: $supervisor,
        );

        self::assertSame([[2, [11]]], $merges->getArrayCopy());
    }

    /** Media info that fits one batch leaves no boundary to merge at, as on a repeat scan. */
    public function testMediaInfoInOneBatchLeavesTheLanesTitlesToTheFinalMerge(): void
    {
        $supervisor = $this->laneSupervisorThatWrote('radarr', merge: [11]);
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([1, 2, 3]);
        $this->mediainfoService->method('populateForMediaFileIds')->willReturn($this->infoStats());
        $this->mediaFileRepository->method('findFilePathsByIds')->willReturn(Result::successWithArray([]));
        $this->refiner->method('titleIdsForFiles')->willReturn([]);
        $this->servarrSyncService->method('syncChangedTitles')->willReturn($this->servarrStats());
        $this->servarrSyncService->method('syncOwedTitles')->willReturn($this->servarrStats());
        $this->mergeService = $this->createMock(MetadataMergeService::class);
        $this->mergeService->expects(self::once())->method('mergeTitles')->willReturn(Result::successWithInt(1));

        $this->runEnrichment(
            ScanGates::scan(),
            rawDirs: ['/lib'],
            cleanupDirs: ['/lib'],
            state: $this->stateWithChangedTitles(['/lib/Film']),
            parallelPlan: \App\Library\Scanner\Parallel\ParallelEnrichmentPlan::parallel(['/lib/Film'], [], [], [ScanPhases::lane('radarr')]),
            laneSupervisor: $supervisor,
        );
    }

    /**
     * Media info reads two bookkeeping batches, counted in {@see $mediaInfoBatch}, and the
     * merge records each call's batch and its sorted title ids in what this returns.
     *
     * @param (\Closure(int): void)|null $onBatch
     * @return \ArrayObject<int, array{int, list<int>}>
     */
    private function readTwoMediaInfoBatches(?\Closure $onBatch = null): \ArrayObject
    {
        $ids = range(1, (SettingsRegistry::MEDIAINFO_POPULATE_CHUNK_SIZE * SettingsRegistry::MEDIAINFO_SCAN_BOOKKEEPING_CHUNKS) + 1);
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn($ids);
        $this->mediaInfoBatch = 0;
        $this->mediainfoService->method('populateForMediaFileIds')
            ->willReturnCallback(function () use ($onBatch): array {
                $this->mediaInfoBatch++;
                if ($onBatch !== null) {
                    $onBatch($this->mediaInfoBatch);
                }
                return $this->infoStats();
            });
        $this->mediaFileRepository->method('findFilePathsByIds')->willReturn(Result::successWithArray([]));
        $this->refiner->method('titleIdsForFiles')->willReturn([]);
        $this->servarrSyncService->method('syncChangedTitles')->willReturn($this->servarrStats());
        $this->servarrSyncService->method('syncOwedTitles')->willReturn($this->servarrStats());

        /** @var \ArrayObject<int, array{int, list<int>}> $merges */
        $merges = new \ArrayObject();
        $this->mergeService = $this->createMock(MetadataMergeService::class);
        $this->mergeService->method('mergeTitles')
            ->willReturnCallback(function (array $titleIds, ?callable $onChunk = null, ?\App\Library\Identity\ChangedRows $changes = null, bool $judgeServers = true) use ($merges): Result {
                $this->judgedServers[] = $judgeServers;
                $sorted = \App\Core\Utils\Cast::toPositiveIntList($titleIds);
                sort($sorted);
                $merges[] = [$this->mediaInfoBatch, $sorted];
                return Result::successWithInt(count($titleIds));
            });

        return $merges;
    }

    /**
     * A real lane supervisor whose one child reports the titles it wrote and exits, after the
     * file `$waitFor` appears when one is given. Without one it returns once the child has exited.
     *
     * @param list<int> $merge
     * @param list<int> $updated
     * @param list<int> $files
     * @param list<int> $fullSyncs
     */
    private function laneSupervisorThatWrote(string $type, array $merge, array $updated = [], array $files = [], string $waitFor = '', array $fullSyncs = [], int $exitCode = 0): \App\Library\Scanner\Parallel\LaneSupervisor
    {
        $base = $this->createTemporaryDirectory('enrich_lane_merge');
        mkdir($base . '/app/bin', 0777, true);
        mkdir($base . '/ipc', 0777, true);
        $summary = json_encode(['type' => 'summary', 'phase' => $type, 'counts' => ['updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'failed' => 0], 'merge' => $merge, 'changed' => ['titles' => $updated, 'files' => $files], 'fullSyncs' => $fullSyncs], JSON_THROW_ON_ERROR);
        file_put_contents($base . '/app/bin/scan-enrich.php', "<?php\n" . sprintf(<<<'PHP'
            $scope = json_decode(file_get_contents(getenv('SCRIPTS_SCAN_ENRICH_SCOPE')), true);
            $waitFor = %s;
            for ($tries = 0; $waitFor !== '' && !is_file($waitFor) && $tries < 400; $tries++) {
                usleep(50000);
            }
            file_put_contents($scope['progressFile'], %s . "\n", FILE_APPEND);
            exit(%d);
            PHP, var_export($waitFor, true), var_export($summary, true), $exitCode));
        $laneConfig = self::createStub(Config::class);
        $laneConfig->method('getAppDir')->willReturn($base . '/app');
        $supervisor = new \App\Library\Scanner\Parallel\LaneSupervisor(new \App\Core\Utils\SystemMonotonicClock(), $laneConfig, $this->logger);
        $spawned = $supervisor->spawn([new \App\Library\Scanner\Parallel\LaneScope(
            lane: ScanPhases::lane($type),
            titlePaths: ['/lib/Film'],
            scanDirectories: ['/lib/Film'],
            cancelJobId: 0,
            parentPid: getmypid() === false ? 0 : getmypid(),
            progressFile: $base . '/ipc/lane_' . $type . '_progress.ndjson',
        )], $base . '/ipc');
        self::assertTrue($spawned->isSuccess(), $spawned->getMessage());
        while ($waitFor === '' && $supervisor->hasRunningChildren()) {
            usleep(50000);
            $supervisor->drain(static function (): void {});
        }

        return $supervisor;
    }

    /**
     *  LIBRARY_SCAN_CONTRACT: a scan that found nothing new does nothing. An empty
     * ledger must not reach the sweep at all. Unscoped it walks whole satellite
     * tables, which is the reconcile task's job, not a plain scan's.
     */
    public function testAnEmptyLedgerReconcilesNoMappingAtAll(): void
    {
        $sync = $this->createMock(\App\Library\TitleTags\TitleTagInboundSync::class);
        $sync->expects(self::never())->method('readTags');

        $this->runEnrichment(
            ScanGates::scan(),
            rawDirs: ['/raw'],
            cleanupDirs: ['/cleanup'],
            state: new ScanState(),
            changedTitleTagQueue: $this->queueReturning(),
            titleTagInboundSync: $sync,
        );
    }

    /**
     * The collaborator is optional so the ~dozen places that build this runner by
     * hand keep working; without it the scan behaves exactly as it did before.
     */
    public function testAScanWithNoInboundSyncCollaboratorStillQueuesItsRules(): void
    {
        $queue = $this->createMock(\App\Library\TitleTags\ChangedTitleTagQueue::class);
        $queue->expects(self::once())->method('queueChangedTitlePaths')
            ->with(['/title/changed'])
            ->willReturn(Result::successWithArray(['rules' => 1, 'titles' => 1, 'title_ids' => [41]]));
        $queue->expects(self::once())->method('applyToChangedTitles')->with([41])
            ->willReturn(Result::successWithArray(['rules' => 1, 'assignments' => 0, 'failures' => []]));

        $this->runEnrichment(
            ScanGates::scan(),
            rawDirs: ['/raw'],
            cleanupDirs: ['/cleanup'],
            state: $this->stateWithChangedTitles(['/title/changed']),
            changedTitleTagQueue: $queue,
            titleTagInboundSync: null,
        );
    }

    public function testQuickServarrDoesNothingWhenTheScanChangedNothing(): void
    {
        // The steady state, and the whole point: a repeat scan that found no new file
        // must not contact Servarr at all. This used to re-pick every title that had
        // ever failed to sync. 3,559 of them on a large library, every run.
        $this->servarrSyncService->expects(self::never())->method('syncChangedTitles');
        $this->servarrSyncService->expects(self::never())->method('syncQuick');

        $this->runEnrichment(
            new ScanGates(populateServarr: true),
            rawDirs: ['/raw'],
            cleanupDirs: ['/cleanup'],
            state: new ScanState(),
        );
    }

    /**
     *  "Reached and found nothing" is not the same as "did the work", and only the code
     * that looked can tell them apart.
     *
     * A phase with no work is still credited its full share of the bar (or the bar would
     * strand short of 100), so the percent cannot distinguish the two. The checklist has
     * to be TOLD. The media-server phases already were; the quick Servarr pass was the
     * one left inferring it, and it checked its box for a sync it never ran.
     */
    public function testTheQuickServarrPhaseReportsSkippedWhenItHadNothingToDo(): void
    {
        $gates = new ScanGates(populateServarr: true);
        $progress = $this->reporterFor($gates);

        $this->runEnrichment(
            $gates,
            rawDirs: ['/raw'],
            cleanupDirs: ['/cleanup'],
            state: new ScanState(),
            progress: $progress,
        );

        foreach (ScanPhase::mediaManagers() as $phase) {
            self::assertSame(StageState::Skipped, $this->stageState($progress, $phase), $phase->label());
        }
    }

    /** …and a pass that DID sync something is done, not skipped. */
    public function testTheQuickServarrPhaseReportsDoneWhenItSynced(): void
    {
        $this->servarrSyncService->method('syncChangedTitles')->willReturn($this->servarrStats());
        $gates = new ScanGates(populateServarr: true);
        $progress = $this->reporterFor($gates);

        $this->runEnrichment(
            $gates,
            rawDirs: ['/raw'],
            cleanupDirs: ['/cleanup'],
            state: $this->stateWithChangedTitles(['/title/changed']),
            progress: $progress,
        );

        foreach (ScanPhase::mediaManagers() as $phase) {
            self::assertSame(StageState::Done, $this->stageState($progress, $phase), $phase->label());
        }
    }

    /**
     * A media manager pass that could not sync some titles ends its step with errors, and a
     * MediaInfo pass whose reads failed ends its step with errors, on a plain scan, because a check
     * mark says every check ran without a problem.
     */
    public function testAPassThatFailedPartOfItsWorkEndsItsStepWithErrors(): void
    {
        $this->servarrSyncService->method('syncChangedTitles')->willReturn($this->servarrStats(failed: 2));
        $gates = new ScanGates(populateServarr: true);
        $progress = $this->reporterFor($gates);

        $this->runEnrichment(
            $gates,
            rawDirs: ['/raw'],
            cleanupDirs: ['/cleanup'],
            state: $this->stateWithChangedTitles(['/title/changed']),
            progress: $progress,
        );

        foreach (ScanPhase::mediaManagers() as $phase) {
            self::assertSame(StageState::Partial, $this->stageState($progress, $phase), $phase->label());
        }
    }

    /** A MediaInfo pass in which a file's read failed ends the MediaInfo step with errors, and one in which every read held keeps its check mark. */
    public function testAMediaInfoPassWhoseReadFailedEndsItsStepWithErrors(): void
    {
        foreach ([1 => StageState::Partial, 0 => StageState::Done] as $failed => $expected) {
            $state = new ScanState();
            $state->queueMediaInfo(42);
            $this->mediainfoService = $this->createMock(MediaInfoService::class);
            $this->mediainfoService->method('populateForMediaFileIds')
                ->willReturnCallback(function (array $ids, callable $onFile) use ($failed): array {
                    $onFile(42, 'before');

                    return ['failed' => $failed] + $this->infoStats();
                });
            $gates = new ScanGates(populateMediaInfo: true);
            $progress = $this->reporterFor($gates);

            $this->runEnrichment($gates, rawDirs: [], cleanupDirs: ['/lib'], state: $state, progress: $progress);

            self::assertSame($expected, $this->stageState($progress, ScanPhase::mediaInfo()), $failed . ' failed');
        }
    }

    public function testForceServarrStillCoversTheWholeScannedScope(): void
    {
        // The other half of the contract: Scan & Update is where the library-wide gap
        // fill lives, so the force phase must keep ignoring the changed-title ledger.
        $this->titlePathResolver->method('getTitlePath')->willReturn('/title/whole-scope');
        $this->servarrSyncService->expects(self::exactly(3))->method('syncForceForDirectories')
            ->with(['/title/whole-scope'], self::anything(), self::anything())
            ->willReturn($this->servarrStats());

        $this->runEnrichment(
            new ScanGates(forcePopulateServarr: true),
            rawDirs: ['/raw'],
            cleanupDirs: [],
            state: new ScanState(),
        );
    }

    /**
     * Each media manager phase records what its sync did, so a force run that walked no files
     * can close on the titles it refreshed. See ScanOutcomeSentence.
     */
    public function testAForceServarrPassRecordsEachManagersOutcome(): void
    {
        $this->titlePathResolver->method('getTitlePath')->willReturn('/title');
        $this->servarrSyncService->method('syncForceForDirectories')->willReturnCallback(
            static function (array $prefixes, bool $bulk = false, mixed $progress = null, array $skip = [], mixed $merge = null, ?string $onlyType = null): MediaManagerSyncStats {
                $stats = new MediaManagerSyncStats();
                if ($onlyType === 'sonarr') {
                    $stats->recordSyncedTitle(1, true);
                    $stats->recordSyncedTitle(2, false);
                    $stats->incrementFailed();
                }

                return $stats;
            },
        );
        $state = new ScanState();

        $this->runEnrichment(new ScanGates(forcePopulateServarr: true), rawDirs: ['/raw'], cleanupDirs: [], state: $state);

        $outcomes = $state->stats()->getEnrichmentOutcomes();
        self::assertSame(
            [ScanPhases::of('radarr'), ScanPhases::of('sonarr'), ScanPhases::of('lidarr')],
            array_map(static fn(\App\Library\Models\EnrichmentOutcome $outcome): ScanPhase => $outcome->phase, $outcomes),
        );
        self::assertSame(2, $outcomes[1]->refreshed);
        self::assertSame(1, $outcomes[1]->changed);
        self::assertSame(1, $outcomes[1]->failed);
        self::assertFalse($outcomes[0]->touchedAnything());
    }

    /** The scan counts each provider's fetches before its pass, and the bar sizes the pass by them. */
    public function testEachProvidersFetchesAreCountedBeforeItsPass(): void
    {
        $registry = StubConnectionRegistry::withTypes('thetvdb')->providers();
        $progress = self::buildScanProgressReporterFactory($registry)->create(ScanGates::scanAndUpdate(), new \App\Library\Scanner\NullScanProgressListener());
        $due = $this->createMock(\App\MetadataProvider\MetadataProviderDueTitles::class);
        $due->expects(self::once())->method('count')
            ->with('thetvdb', \App\MetadataProvider\Models\MetadataProviderPassKind::Missing, self::anything(), self::callback(static fn(ScanFence $fence): bool => $fence->paths() === ['/lib']))
            ->willReturn(['titles' => 2_174, 'due' => 2_174, 'dueSeries' => 2_174]);

        $this->runEnrichment(ScanGates::scanAndUpdate(), rawDirs: ['/lib'], cleanupDirs: ['/lib'], registry: $registry, progress: $progress, metadataProviderDueTitles: $due);

        self::assertSame(
            ['titles' => 2_174, 'due' => 2_174, 'dueSeries' => 2_174],
            MetadataProviderStep::in($progress, ScanPhases::of('thetvdb'))?->expectedFetches(),
        );
    }

    public function testAMetadataProviderPassCountsAsChangedOnlyTheTitlesWhoseDataChanged(): void
    {
        $tmdb = new \App\MetadataProvider\MetadataProviderSyncStats();
        $tmdb->titles = 3;
        $tmdb->fetched = 3;
        $tmdb->noteChanged([7]);
        $phases = self::createConfiguredStub(\App\MetadataProvider\MetadataProviderScanPhases::class, ['run' => ['tmdb' => $tmdb]]);
        $state = new ScanState();

        $this->runEnrichment(
            new ScanGates(metadataProviderPasses: ['themoviedb' => \App\MetadataProvider\Models\MetadataProviderPassKind::Every]),
            rawDirs: ['/raw'],
            cleanupDirs: [],
            state: $state,
            registry: StubConnectionRegistry::withTypes('themoviedb')->providers(),
            metadataProviderPhases: $phases,
        );

        $outcomes = array_values(array_filter(
            $state->stats()->getEnrichmentOutcomes(),
            static fn(\App\Library\Models\EnrichmentOutcome $outcome): bool => $outcome->phase->metadataProviderType() === 'themoviedb',
        ));
        self::assertCount(1, $outcomes);
        self::assertSame(3, $outcomes[0]->refreshed);
        self::assertSame(1, $outcomes[0]->changed, 'Three titles fetched, and only one whose stored data changed.');
    }

    /** A media server or a metadata provider announces the rows it changed, and none it only read. */
    public function testChangedMediaServerAndProviderRowsAreAnnounced(): void
    {
        $plexStats = new MediaServerSyncStats();
        $plexStats->incrementTitles();
        $plexStats->recordTouchedTitle(5);
        $plexStats->changedRows()->file(51);
        $this->plexSyncService->method('syncScopedForPaths')->willReturn(['plex_main' => $plexStats]);
        $tmdb = new \App\MetadataProvider\MetadataProviderSyncStats();
        $tmdb->titles = 2;
        $tmdb->noteWritten([6, 7]);
        $tmdb->noteChanged([7]);
        $this->mediaFileRepository->method('findLiveFileIdsByTitleIds')->willReturnMap([[[7], Result::successWithArray([71])]]);
        $published = [];
        $this->rowPublisher = self::createStub(RowUpdatePublisher::class);
        $this->rowPublisher->method('publishFileUpdated')->willReturnCallback(static function (int $id) use (&$published): void {
            $published[] = $id;
        });

        $this->runEnrichment(
            new ScanGates(forcedMediaServers: ['plex'], metadataProviderPasses: ['themoviedb' => \App\MetadataProvider\Models\MetadataProviderPassKind::Every]),
            rawDirs: ['/raw'],
            cleanupDirs: [],
            registry: StubConnectionRegistry::withTypes('plex', 'themoviedb')->providers(),
            metadataProviderPhases: self::createConfiguredStub(\App\MetadataProvider\MetadataProviderScanPhases::class, ['run' => ['tmdb' => $tmdb]]),
        );

        self::assertSame([51, 71], $published);
    }

    public function testAForcePlexPassRecordsTheTitlesItRefreshed(): void
    {
        $plexStats = new MediaServerSyncStats();
        $plexStats->incrementTitles();
        $plexStats->incrementTitles();
        $this->plexSyncService->method('syncScopedForPaths')->willReturn(['plex_main' => $plexStats]);
        $state = new ScanState();

        $this->runEnrichment(new ScanGates(forcedMediaServers: ['plex']), rawDirs: ['/raw'], cleanupDirs: [], state: $state);

        $outcomes = $state->stats()->getEnrichmentOutcomes();
        self::assertCount(1, $outcomes);
        self::assertSame(ScanPhases::of('plex'), $outcomes[0]->phase);
        self::assertSame(2, $outcomes[0]->refreshed);
        self::assertNull($outcomes[0]->changed);
    }

    public function testAForceMediaInfoPassRecordsTheFilesItRefreshed(): void
    {
        $this->mediainfoService->method('populateForLibraryForceRefresh')
            ->willReturn(['processed' => 6, 'skipped' => 1, 'refreshed' => 4, 'failed' => 1, 'gone' => 0]);
        $state = new ScanState();

        $this->runEnrichment(new ScanGates(forcePopulateMediaInfo: true), rawDirs: ['/raw'], cleanupDirs: ['/raw'], state: $state);

        $outcomes = $state->stats()->getEnrichmentOutcomes();
        self::assertCount(1, $outcomes);
        self::assertSame(ScanPhase::mediaInfo(), $outcomes[0]->phase);
        self::assertSame(4, $outcomes[0]->refreshed);
        self::assertSame(1, $outcomes[0]->failed);
    }

    public function testForceServarrUsesTheResolvedAllLibraryDecision(): void
    {
        $this->titlePathResolver->method('getTitlePath')->willReturn('/title');
        $this->servarrSyncService->expects(self::exactly(3))->method('syncForceForDirectories')
            ->with(['/title'], true)->willReturn($this->servarrStats());

        $this->runEnrichment(new ScanGates(forcePopulateServarr: true), rawDirs: ['/raw'], cleanupDirs: [], coversEveryLibrary: true);
    }

    public function testATriggerSourceCannotOverrideTheResolvedFolderScope(): void
    {
        putenv('TASK_TRIGGER_SOURCE=scan-all');
        $this->titlePathResolver->method('getTitlePath')->willReturn('/title');
        $this->servarrSyncService->expects(self::exactly(3))->method('syncForceForDirectories')
            ->with(['/title'], false)->willReturn($this->servarrStats());

        $this->runEnrichment(new ScanGates(forcePopulateServarr: true), rawDirs: ['/raw'], cleanupDirs: []);
    }

    public function testForceServarrUsesTargetedLookupByDefault(): void
    {
        $this->runOptions->method('isRunAll')->willReturn(false);
        $this->titlePathResolver->method('getTitlePath')->willReturn('/title');
        // Second arg FALSE = targeted-first strategy.
        $this->servarrSyncService->expects(self::exactly(3))->method('syncForceForDirectories')
            ->with(['/title'], false)->willReturn($this->servarrStats());

        $this->runEnrichment(new ScanGates(forcePopulateServarr: true), rawDirs: ['/raw'], cleanupDirs: []);
    }

    // Plex routing & flags

    public function testForcePlexWalksWithSweepAndBypassesWatermark(): void
    {
        // Force refresh: sweep=true, respectWatermark=false.
        $this->plexSyncService->expects(self::once())->method('syncScopedForPaths')
            ->with(['/raw'], true, false, false)->willReturn([]);
        $this->jellyfinSyncService->expects(self::never())->method('syncScopedForPaths');

        $this->runEnrichment(new ScanGates(forcedMediaServers: ['plex']), rawDirs: ['/raw'], cleanupDirs: []);
    }

    public function testForceJellyfinOnlyContactsJellyfin(): void
    {
        $this->plexSyncService->expects(self::never())->method('syncScopedForPaths');
        $this->jellyfinSyncService->expects(self::once())->method('syncScopedForPaths')
            ->with(MediaServerService::from('jellyfin'), ['/raw'], true, false, self::anything(), true)
            ->willReturn([]);

        $this->runEnrichment(ScanGates::forcePopulateMediaServer('jellyfin'), rawDirs: ['/raw'], cleanupDirs: []);
    }

    public function testForceEmbyOnlyContactsEmby(): void
    {
        $this->plexSyncService->expects(self::never())->method('syncScopedForPaths');
        $this->jellyfinSyncService->expects(self::once())->method('syncScopedForPaths')
            ->with(MediaServerService::from('emby'), ['/raw'], true, false, self::anything(), true)
            ->willReturn([]);

        $this->runEnrichment(ScanGates::forcePopulateMediaServer('emby'), rawDirs: ['/raw'], cleanupDirs: []);
    }

    public function testPlainPlexScopedPassRespectsWatermarkWithoutSweep(): void
    {
        // Plain scan: sweep=false, respectWatermark=true, and scoped to the titles the
        // scan changed, not the scanned dirs. A narrow scope also lets PlexSyncService
        // take its targeted per-rating_key path instead of walking whole sections.
        $this->plexSyncService->expects(self::once())->method('syncScopedForPaths')
            ->with(['/title/changed'], false, false, true)->willReturn([]);

        $this->runEnrichment(
            new ScanGates(populatePlex: true),
            rawDirs: ['/raw'],
            cleanupDirs: [],
            state: $this->stateWithChangedTitles(['/title/changed']),
            coversEveryLibrary: true,
        );
    }

    public function testPlainPlexDoesNotContactPlexWhenTheScanChangedNothing(): void
    {
        // Even the watermark check is 18 round-trips on a production server. A scan that
        // discovered nothing has nothing to ask Plex about.
        $this->plexSyncService->expects(self::never())->method('syncScopedForPaths');

        $this->runEnrichment(
            new ScanGates(populatePlex: true),
            rawDirs: ['/raw'],
            cleanupDirs: ['/cleanup'],
            state: new ScanState(),
        );
    }

    // Pending media-server reads

    public function testMovedScrubsFilesLocateOnAllThreeServersWithoutWalkingAndRemainPending(): void
    {
        $this->setUpSatelliteDatabase();
        $db = $this->db();
        self::assertTrue($db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        (new \App\Core\Database\Schema\RuntimeSchema())->ensure($db);
        \Tests\Support\RuntimeOwedWorkViews::createWithLedger($db);
        $path = '/media/TV-MAIN/Scrubs (2026) (2026) {tvdb-465690}';
        $oldPath = '/media/TV-MAIN-4K/Scrubs (2026) {tvdb-465690}';
        $this->seedTitleChain(50, $path, $path . '/S01E01.mkv');
        // A large library names it as Sonarr does, with the year neither Jellyfin nor Plex keeps.
        self::assertTrue($db->exec("UPDATE media_titles SET title = 'Scrubs (2026)', kind = 'series' WHERE id = 50"));
        for ($episode = 2; $episode <= 12; $episode++) {
            self::assertTrue($db->exec("INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ((SELECT id FROM media_items WHERE media_title_id = 50), '{$path}/S01E{$episode}.mkv', 'S01E{$episode}.mkv', 'mkv', 1, 1, '2026-10-14 00:00:00')"));
        }
        $state = $this->stateWithChangedTitles([$path]);
        for ($file = 1; $file <= 12; $file++) {
            $state->queueLiveInsert($file);
        }
        $main = self::createStub(\App\Core\Database\MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $logger = new \Tests\Support\Logging\SpyLogger();
        $factory = new \App\Core\Database\SqliteRunnerFactory();
        $handler = new ResultHandler($logger);
        $connections = [];
        foreach (['plex', 'jellyfin', 'emby'] as $offset => $type) {
            $id = $offset + 1;
            self::assertTrue($db->exec("INSERT INTO connections (id, config_key, name, type) VALUES ({$id}, '{$type}_main', '{$type}', '{$type}')"));
            $connections[$type] = new \App\Connections\Registry\Connection($type . '_main', $type, $type, true, 'server.test', 1, false, '', 'key', '');
        }
        $registry = self::createStub(\App\Connections\Registry\ConnectionRegistry::class);
        $registry->method('getEnabledConnections')->willReturnCallback(static fn(?string $type = null): array => $type !== null && isset($connections[$type]) ? [$connections[$type]] : array_values($connections));
        $registry->method('buildConnectionBaseUrl')->willReturn('http://server.test');
        $paths = self::createStub(\App\Library\Libraries\LibraryPathCache::class);
        $paths->method('getAll')->willReturn(\App\Core\Models\Result::successWithArray([['id' => 1, 'path' => '/media', 'media_type' => 'series', 'title_depth' => 2, 'media_server_connection_ids' => [1, 2, 3]]]));
        $titles = new \App\MediaServer\Repositories\MediaServerTitleRepository($main, $factory, $logger);
        $entries = new \App\MediaServer\Repositories\MediaServerEntryRepository($main, $factory, $logger);
        $files = new \App\MediaServer\Repositories\MediaServerFileRepository($main, $factory, $logger);
        $libraries = new \App\MediaServer\Repositories\MediaServerLibraryRepository($main, $factory, $logger);
        $sweeps = new \App\MediaServer\Repositories\MediaServerSweepRepository($main, $factory, $logger);
        $targets = new \App\MediaServer\Repositories\MediaServerTargetRepository($main, $factory, $logger, self::createStub(\App\Library\Exclusions\ScanExclusionPolicyFactory::class));
        $connectionRepo = new \App\Connections\Registry\ConnectionRepository($main, $factory, $logger, $sweeps, new \App\Connections\Registry\ConnectionDataClearRepository($main, $logger, $factory));
        $misses = new \App\MediaServer\Repositories\MediaServerUnmatchedSyncRepository($main, $factory, $logger);
        $pendingRepo = new \App\MediaServer\Repositories\MediaServerOwedReadRepository($main, $factory, $logger, new \App\Library\Owed\OwedWorkLedger($main, $logger, $factory));
        $writer = new \App\MediaServer\Sync\MediaServerSatelliteWriter($titles, new \App\MediaServer\Repositories\MediaServerVolumeRepository($main, $factory, $logger), $entries, $files, $targets, new \App\MediaServer\Repositories\MediaServerAnotherWorkRepository($main, $factory, $logger, new \App\Library\Identity\PeopleRepository($main, $factory, $logger), self::createStub(\App\MetadataProvider\MetadataProviderIdChanges::class), new \App\Library\Merge\MediaTitleOwedMergeRepository($main, $logger, $factory, new \App\Library\Owed\OwedWorkLedger($main, $logger, $factory))), new \App\Library\Files\MediaWriteTransaction($main, $logger, $factory), $handler, $logger, new \Tests\Support\MediaServer\NoKeptOrderReads(), new \Tests\Support\MediaServer\NoLeftFolders());
        $pipeline = new \App\MediaServer\Sync\MediaServerSyncPipeline($registry, $connectionRepo, $paths, $libraries, $sweeps, $targets, $this->mergeService, $handler, $logger, $misses, $pendingRepo, self::createStub(\App\Library\Identity\MusicTagIdentityRefiner::class), new \App\MediaServer\Repositories\MediaServerTagRepository($main, $factory, $logger), self::createStub(\App\MediaServer\MediaServerPause::class));
        $plexApi = $this->createMock(\App\Connections\Plex\Clients\PlexApiClient::class);
        $plexApi->method('getFolderWatchStatus')->willReturn(Result::successWithObject(\App\Connections\Registry\FolderWatchStatus::Unknown));
        $plexApi->method('getIdentity')->willReturn(Result::successWithString('plex-machine'));
        $plexApi->expects(self::once())->method('getSections')->willReturn(Result::successWithArray([['key' => '1', 'type' => 'show', 'Location' => [['path' => '/media']]]]));
        $plexApi->method('getSectionEpisodeOrder')->willReturn(Result::successWithString('tmdbAiring'));
        $plexApi->expects(self::once())->method('findTitlesByTitle')->with(self::anything(), self::anything(), '1', 2, 'Scrubs')->willReturn(Result::successWithArray([['ratingKey' => 10, 'title' => 'Scrubs']]));
        $plexApi->expects(self::once())->method('getMetadata')->willReturn(Result::successWithArray(['Location' => [['path' => $oldPath]]]));
        $plexApi->expects(self::never())->method('getSectionItems');
        $plexApi->expects(self::never())->method('getAllLeaves');
        $plex = new \App\Connections\Plex\Services\PlexSyncService($plexApi, $writer, $titles, $entries, $files, new \App\MediaServer\Repositories\MediaServerTagRepository($main, $factory, $logger), $targets, new \App\Library\Identity\PeopleRepository($main, $factory, $logger), $connectionRepo, $handler, self::createStub(\App\MediaServer\FolderWatchStatusStore::class), new \App\Core\Utils\SystemMonotonicClock(), self::createStub(\App\MediaServer\ProviderSetup\ProviderPrimaryLibraries::class), new \App\Connections\Plex\ProviderSetup\PlexProviderAgentLibraries(self::createStub(\App\Connections\Plex\ProviderSetup\PlexMetadataAgentClient::class)), self::createStub(\App\MediaServer\ProviderSetup\ProviderAgentLibraries::class), $libraries, self::createStub(\App\MediaServer\EpisodeOrders\SameShowCheck::class));
        $familyApi = $this->createMock(\App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient::class);
        $familyApi->expects(self::exactly(2))->method('getLibraries')->willReturn(Result::successWithArray([['ItemId' => 'tv', 'CollectionType' => 'tvshows', 'Locations' => ['/media']]]));
        $familyApi->method('getEpisodeSources')->willReturn(Result::successWithArray(['TheTVDB' => true]));
        $familyApi->expects(self::exactly(2))->method('findTitlesByName')->with(self::anything(), self::anything(), 'tv', 'Series', 'Scrubs')->willReturn(Result::successWithArray([
            ['Id' => 'old', 'Name' => 'Scrubs', 'Path' => $oldPath],
            ['Id' => '2001', 'Name' => 'Scrubs (2001)', 'Path' => '/media/TV-MAIN/Scrubs (2001) {tvdb-76156}'],
        ]));
        // Emby alone is asked by the TheTVDB id the folder names, and finds nothing, so it
        // searches by name as Jellyfin does.
        $familyApi->expects(self::once())->method('findTitlesByProviderIds')->with(self::anything(), self::anything(), 'tv', 'Series', ['Tvdb.465690'])->willReturn(Result::successWithArray([]));
        $familyApi->expects(self::never())->method('getItems');
        $familyApi->expects(self::never())->method('getItemsByIds');
        $family = new \App\Connections\Jellyfin\Services\JellyfinFamilySyncService($familyApi, $writer, $titles, $libraries, $targets, self::createStub(\App\Connections\Jellyfin\Services\JellyfinFamilyIdentityRefresher::class), $handler, $logger, self::createStub(\App\MediaServer\FolderWatchStatusStore::class), new \App\MediaServer\Repositories\MediaServerSweepRepository($main, $factory, $logger), $entries, new \App\Library\Identity\PeopleRepository($main, $factory, $logger), self::createStub(\App\Connections\Registry\ConnectionRegistry::class));
        $sync = new \App\MediaServer\Sync\MediaServerSync($pipeline, new \App\MediaServer\Sync\MediaServerAdapters(['plex' => $plex, 'jellyfin' => $family, 'emby' => $family]), $logger);
        $pending = new \App\MediaServer\Sync\MediaServerOwedReads(
            $pendingRepo,
            new \App\MediaServer\Sync\ReadableMediaServers($pendingRepo, $misses, $registry, self::createStub(\App\MediaServer\FolderWatchStatusStore::class), $handler),
            $paths,
            $handler,
            $logger,
            self::createStub(\App\MediaServer\Notify\MediaServerNotifier::class),
            new \App\MediaServer\MediaServerHeldFolders(
                $registry,
                new \App\Connections\Registry\ConnectionRootFoldersRegistry([]),
                new \App\Connections\Registry\ConnectionHttp(self::createStub(\App\Core\Http\HttpClient::class), $logger),
                $handler,
            ),
            $sync,
            new \App\MediaServer\Sync\MediaServerLibraryFills(new \App\MediaServer\Repositories\MediaServerLibraryFillRepository($main, $factory, $logger), self::createStub(\App\Library\Libraries\LibraryRepository::class), $handler, $logger, self::createStub(\App\Connections\Registry\ConnectionRegistry::class)),
            new \App\MediaServer\Repositories\MediaServerTitleAbsenceRepository($main, $factory, $logger),
            new \App\MediaServer\Notify\ServerFolderReadWait(
                new \App\Connections\Registry\ConnectionRepository($main, $factory, $logger, self::createStub(\App\Connections\Registry\ConnectionTypeChangePurge::class), self::createStub(\App\Connections\Registry\ConnectionDataClearRepository::class)),
                $handler,
            ),
            self::createStub(\App\MediaServer\Sync\RenamedSeriesEnds::class),
        );

        $this->runEnrichment(ScanGates::scan(), rawDirs: ['/media'], cleanupDirs: ['/media'], state: $state, owedReads: $pending, mediaServerSync: $sync);

        self::assertSame(36, (int) $db->querySingle('SELECT COUNT(*) FROM owed_media_server_reads'));
        self::assertSame(0, (int) $db->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_unmatched_syncs'));
        self::assertSame(0, (int) $db->querySingle('SELECT COUNT(*) FROM mediaserver_libraries'));
        self::assertSame(0, (int) $db->querySingle('SELECT COUNT(*) FROM mediaserver_files'));
    }

    /**
     * SF1. A library a media server has not settled joins that server's own scope, and its owed
     * files are settled with the files this scan changed. The settle hears which connections
     * the pass read in full.
     */
    public function testAnUnsettledLibraryJoinsTheMediaServerScopeAndItsFilesAreSettled(): void
    {
        $state = $this->stateWithChangedTitles(['/m/Movie (2020)']);
        $state->queueLiveInsert(7);
        $state->noteMediaServerFillsOpened([3 => [1]]);
        $fill = new \App\MediaServer\Sync\MediaServerScanFill([], [1 => [9]], [1 => ['/m/Unsettled']], true, served: [1 => ['key' => 'plex_main', 'type' => 'plex', 'libraries' => [3 => 'library_key']]]);
        // The settle gets what each pass read, which for Plex Main is no server library here.
        $read = new \App\MediaServer\Sync\MediaServerScanFill([], [1 => [9]], [1 => ['/m/Unsettled']], true, served: [1 => ['key' => 'plex_main', 'type' => 'plex', 'libraries' => [3 => 'library_key']]], readFolders: ['plex_main' => []]);
        $pending = $this->createMock(\App\MediaServer\Sync\MediaServerOwedReads::class);
        $pending->expects(self::once())->method('openScan')->with(self::isInstanceOf(ScanFence::class), [7], true, [3 => [1]])->willReturn($fill);
        $batch = new \App\MediaServer\Sync\MediaServerOwedReadBatch(
            [['connection_id' => 1, 'media_file_id' => 5, 'title_path' => '/m/Other', 'reads' => 0, 'app_change' => false, 'owed_at' => '2026-11-15 00:00:00']],
            ['plex' => ['plex_main' => ['/m/Other']]],
        );
        $pending->method('dueForScan')->willReturn($batch);
        $pending->expects(self::once())->method('settle')->with($batch, ['plex_main']);
        $pending->expects(self::once())->method('recordMisses')
            ->with([7], [MediaServerService::from('plex'), MediaServerService::from('jellyfin'), MediaServerService::from('emby')], false, $read)
            ->willReturn(0);
        $pending->expects(self::once())->method('closeScan')->with($read, [7]);
        $scopes = [];
        $this->plexSyncService->method('syncScopedForPaths')
            ->willReturnCallback(static function (array $scope, bool $sweep, bool $checkFiles, bool $respectWatermark, mixed $progress, mixed $music, mixed $merge, array $pendingTitlePaths) use (&$scopes): array {
                $scopes[] = [$scope, $pendingTitlePaths];
                return ['plex_main' => new MediaServerSyncStats()];
            });
        $this->jellyfinSyncService->method('syncScopedForPaths')->willReturn([]);

        $this->runEnrichment(ScanGates::scan(), rawDirs: ['/raw'], cleanupDirs: ['/cleanup'], state: $state, owedReads: $pending, coversEveryLibrary: true);

        self::assertSame([[['/m/Movie (2020)'], ['plex_main' => ['/m/Other', '/m/Unsettled']]]], $scopes, 'the unsettled library joins Plex Main alone');
    }

    /**
     * A media server whose pass over its unsettled library failed a page keeps its record as
     * it was, so the next plain scan fills what this one could not.
     */
    public function testAServerWhosePassFailedKeepsItsFillOpen(): void
    {
        $state = $this->stateWithChangedTitles(['/m/Movie (2020)']);
        $state->queueLiveInsert(7);
        $fill = new \App\MediaServer\Sync\MediaServerScanFill([], [1 => [9]], [1 => ['/m/Unsettled']], true, served: [1 => ['key' => 'plex_main', 'type' => 'plex', 'libraries' => [3 => 'library_key']]]);
        $pending = $this->createMock(\App\MediaServer\Sync\MediaServerOwedReads::class);
        $pending->method('openScan')->willReturn($fill);
        $pending->method('dueForScan')->willReturn(\App\MediaServer\Sync\MediaServerOwedReadBatch::empty());
        $kept = static fn(\App\MediaServer\Sync\MediaServerScanFill $settled): bool => isset($settled->kept[1]) && $settled->owedFor(1) === [];
        $pending->expects(self::once())->method('recordMisses')->with([7], self::anything(), false, self::callback($kept))->willReturn(0);
        $pending->expects(self::once())->method('closeScan')->with(self::callback($kept), [7]);
        $failed = new MediaServerSyncStats();
        $failed->incrementPagesFailed();
        $this->plexSyncService->method('syncScopedForPaths')->willReturn(['plex_main' => $failed]);
        $this->jellyfinSyncService->method('syncScopedForPaths')->willReturn([]);

        $this->runEnrichment(ScanGates::scan(), rawDirs: ['/raw'], cleanupDirs: ['/cleanup'], state: $state, owedReads: $pending);
    }

    /**
     * A media server whose pass failed a page in one library keeps that library's record as it
     * was and settles the others, so the next plain scan reads only the library it could not.
     */
    public function testAServerWhosePassFailedInOneLibrarySettlesTheOthers(): void
    {
        $state = $this->stateWithChangedTitles(['/m/Movie (2020)']);
        $state->queueLiveInsert(7);
        $fill = new \App\MediaServer\Sync\MediaServerScanFill(
            [],
            [1 => [9, 10]],
            [1 => ['/m/Unsettled', '/m/Other']],
            true,
            served: [1 => ['key' => 'plex_main', 'type' => 'plex', 'libraries' => [3 => 'music', 4 => 'movies']]],
            fileLibraries: [9 => 3, 10 => 4],
            libraryRoots: [3 => ['/m/Unsettled'], 4 => ['/m/Other']],
        );
        $pending = $this->createMock(\App\MediaServer\Sync\MediaServerOwedReads::class);
        $pending->method('openScan')->willReturn($fill);
        $pending->method('dueForScan')->willReturn(\App\MediaServer\Sync\MediaServerOwedReadBatch::empty());
        $onlyMusic = static fn(\App\MediaServer\Sync\MediaServerScanFill $settled): bool => !isset($settled->kept[1])
            && $settled->owedFor(1) === [10] && !$settled->closes(3, 1) && $settled->closes(4, 1);
        $pending->expects(self::once())->method('recordMisses')->with([7], self::anything(), false, self::callback($onlyMusic))->willReturn(0);
        $pending->expects(self::once())->method('closeScan')->with(self::callback($onlyMusic), [7]);
        $failed = new MediaServerSyncStats();
        $failed->incrementPagesFailed();
        $failed->placeFailedPages(1, ['/m/Unsettled']);
        $this->plexSyncService->method('syncScopedForPaths')->willReturn(['plex_main' => $failed]);
        $this->jellyfinSyncService->method('syncScopedForPaths')->willReturn([]);

        $this->runEnrichment(ScanGates::scan(), rawDirs: ['/raw'], cleanupDirs: ['/cleanup'], state: $state, owedReads: $pending);
    }

    /** SF1. In the parallel arrangement an unsettled library rides the parent's wave 2 pass. */
    public function testAnUnsettledLibraryRidesWaveTwoWhenTheLanesRan(): void
    {
        $pending = $this->createMock(\App\MediaServer\Sync\MediaServerOwedReads::class);
        $pending->method('openScan')->willReturn(new \App\MediaServer\Sync\MediaServerScanFill([], [1 => [9]], [1 => ['/m/Unsettled']], true, served: [1 => ['key' => 'plex_main', 'type' => 'plex', 'libraries' => [3 => 'library_key']]]));
        $pending->method('dueForScan')->willReturn(\App\MediaServer\Sync\MediaServerOwedReadBatch::empty());
        $pending->method('recordMisses')->willReturn(0);
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([]);
        $this->servarrSyncService->method('syncChangedTitles')->willReturn($this->servarrStats());
        $this->servarrSyncService->method('syncOwedTitles')->willReturn($this->servarrStats());
        $scopes = [];
        $this->plexSyncService->method('syncScopedForPaths')->willReturnCallback(static function (array $scope, bool $sweep, bool $checkFiles, bool $respectWatermark, mixed $progress, mixed $music, mixed $merge, array $pendingTitlePaths) use (&$scopes): array {
            $scopes[] = [$scope, $pendingTitlePaths];
            return [];
        });

        $this->runEnrichment(
            ScanGates::scan(),
            rawDirs: ['/lib'],
            cleanupDirs: ['/lib'],
            state: $this->stateWithChangedTitles(['/lane/covered']),
            parallelPlan: \App\Library\Scanner\Parallel\ParallelEnrichmentPlan::parallel(['/lane/covered'], [], [], [ScanPhases::lane('plex')]),
            owedReads: $pending,
            coversEveryLibrary: true,
        );

        self::assertSame([[[], ['plex_main' => ['/m/Unsettled']]]], $scopes);
    }

    /**
     * Get Latest from Plex reads every library it covers in full, so it records each one as filled
     * with each Plex connection that read it without a failed page, and the next plain scan
     * gives it no first fill. A connection that failed a page is passed as failed.
     */
    public function testAForcedMediaServerPassRecordsTheLibrariesItReadAsFilled(): void
    {
        $failed = new MediaServerSyncStats();
        $failed->incrementPagesFailed();
        $this->plexSyncService->method('syncScopedForPaths')->willReturn(['plex_main' => new MediaServerSyncStats(), 'plex_music' => $failed]);
        $fills = $this->createMock(\App\MediaServer\Sync\MediaServerLibraryFills::class);
        $fills->expects(self::once())->method('closeReadUnder')->with(['plex_main'], ['plex_music'], self::callback(static fn(ScanFence $fence): bool => $fence->paths() === ['/lib']));
        $managers = $this->createMock(\App\MediaManager\MediaManagerLibraryFills::class);
        $managers->expects(self::never())->method('oweFirstFills');

        $this->runEnrichment(ScanGates::forcePopulateMediaServer('plex'), rawDirs: ['/lib'], cleanupDirs: [], state: new ScanState(), mediaServerLibraryFills: $fills, mediaManagerLibraryFills: $managers);
    }

    /** A plain scan owes each media manager its first fills before the media manager phases. */
    public function testAPlainScanOwesTheMediaManagersTheirFirstFills(): void
    {
        $this->servarrSyncService->method('syncOwedTitles')->willReturn($this->servarrStats());
        $managers = $this->createMock(\App\MediaManager\MediaManagerLibraryFills::class);
        $managers->expects(self::once())->method('oweFirstFills')->with(true);
        $managers->expects(self::never())->method('closeReadUnder');

        $this->runEnrichment(ScanGates::scan(), rawDirs: ['/lib'], cleanupDirs: ['/lib'], state: new ScanState(), mediaManagerLibraryFills: $managers);
    }

    /** Get Latest from Media Managers with no failed title records the libraries it covers whole. */
    public function testACleanForcedMediaManagerPassRecordsTheLibrariesItRead(): void
    {
        $this->servarrSyncService->method('syncForceForDirectories')->willReturn($this->servarrStats());
        $managers = $this->createMock(\App\MediaManager\MediaManagerLibraryFills::class);
        $managers->expects(self::never())->method('oweFirstFills');
        $managers->expects(self::once())->method('closeReadUnder')->with(self::callback(static fn(array $types): bool => $types !== [] && !in_array('plex', $types, true)), self::callback(static fn(ScanFence $fence): bool => $fence->coversEveryLibrary()));

        $this->runEnrichment(ScanGates::forcePopulateServarr(), rawDirs: ['/lib'], cleanupDirs: [], state: new ScanState(), coversEveryLibrary: true, mediaManagerLibraryFills: $managers);
    }

    /**
     * A title Sonarr answered it does not have leaves its library open, so the next plain scan asks
     * about it as it did before such a title stopped counting as failed.
     */
    public function testATitleSonarrDoesNotHaveLeavesItsLibraryForTheNextScan(): void
    {
        $this->servarrSyncService->method('syncForceForDirectories')->willReturnCallback(static function (): MediaManagerSyncStats {
            $stats = new MediaManagerSyncStats();
            $stats->noteNotListed('Lab Daily Talk (2021)', 'Lab Sonarr');

            return $stats;
        });
        $managers = $this->createMock(\App\MediaManager\MediaManagerLibraryFills::class);
        $managers->expects(self::once())->method('closeReadUnder')->with([]);
        $state = new ScanState();

        $this->runEnrichment(ScanGates::forcePopulateServarr(), rawDirs: ['/lib'], cleanupDirs: [], state: $state, coversEveryLibrary: true, mediaManagerLibraryFills: $managers);

        self::assertSame(['Lab Sonarr' => 1], $state->stats()->getEnrichmentOutcomes()[0]->unlisted->byConnection());
    }

    /**
     * A run that was given no paths and could not open one library path still reads as a scan of
     * every library, because the person chose no paths, so the fence it hands its passes and its
     * read of the change feeds holds every library and not only the folders it could open.
     */
    public function testARunGivenNoPathsReadsAsAScanOfEveryLibraryThoughALibraryPathIsAway(): void
    {
        $step = $this->createMock(\App\Library\Scanner\ScanChangeFeedStep::class);
        $step->expects(self::once())->method('begin')->with(self::callback(static fn(ScanFence $fence): bool => $fence->coversEveryLibrary()));

        $this->runEnrichment(ScanGates::scan(), rawDirs: ['/lib'], cleanupDirs: ['/lib'], state: new ScanState(), scanChangeFeedStep: $step, givenNoPaths: true);
    }

    /**
     * A forced pass of such a run records as read in full only the libraries under the folders the
     * run could open, so the library it could not open keeps its first fill for a later scan.
     */
    public function testAForcedRunGivenNoPathsRecordsNoFullReadOfALibraryItCouldNotOpen(): void
    {
        $this->servarrSyncService->method('syncForceForDirectories')->willReturn($this->servarrStats());
        $managers = $this->createMock(\App\MediaManager\MediaManagerLibraryFills::class);
        $managers->expects(self::once())->method('closeReadUnder')->with(self::anything(), self::callback(static fn(ScanFence $fence): bool => $fence->paths() === ['/lib']));

        $this->runEnrichment(ScanGates::forcePopulateServarr(), rawDirs: ['/lib'], cleanupDirs: [], state: new ScanState(), mediaManagerLibraryFills: $managers, givenNoPaths: true);
    }

    /**
     * The fill learns which roots the walk reached the end of, so a first fill whose first scan
     * a restart cut off waits for the scan that walks it. A root lost partway is not finished.
     */
    public function testTheFillIsOpenedWithTheRootsTheWalkFinished(): void
    {
        $state = new ScanState();
        $state->recordWalkedRoots(['/s/Shows/Thirty', '/m']);
        $state->stats()->recordRootsLostDuringScan(['/m'], 0);
        $pending = $this->createMock(\App\MediaServer\Sync\MediaServerOwedReads::class);
        $pending->expects(self::once())->method('openScan')->with(self::isInstanceOf(ScanFence::class), [], true, [], ['/s/Shows/Thirty'])->willReturn(\App\MediaServer\Sync\MediaServerScanFill::everyLibraryFilled());
        $pending->method('dueForScan')->willReturn(\App\MediaServer\Sync\MediaServerOwedReadBatch::empty());
        $this->plexSyncService->method('syncScopedForPaths')->willReturn([]);
        $this->jellyfinSyncService->method('syncScopedForPaths')->willReturn([]);

        $this->runEnrichment(ScanGates::scan(), rawDirs: ['/s/Shows/Thirty'], cleanupDirs: ['/s/Shows/Thirty'], state: $state, owedReads: $pending);
    }

    /**
     * A root the scan could not open, or that is gone from disk, holds no library's first fill
     * back, so a path whose folder stays unreachable no longer keeps its library waiting. A root
     * lost partway through the walk still holds it back, because the next scan walks it.
     */
    public function testTheFillIsOpenedWithTheRootsTheScanCouldNotOpen(): void
    {
        $state = new ScanState();
        $state->recordWalkedRoots(['/s/Shows/Thirty', '/m']);
        $state->stats()->recordRootsLostDuringScan(['/m'], 0);
        $state->recordSkippedRoots([new \App\Library\ValueObjects\UnreachableDirectory('/n/Share')]);
        $state->recordVanishedRoots(['/v/Gone']);
        $pending = $this->createMock(\App\MediaServer\Sync\MediaServerOwedReads::class);
        $pending->expects(self::once())->method('openScan')->with(self::isInstanceOf(ScanFence::class), [], true, [], ['/s/Shows/Thirty', '/n/Share', '/v/Gone'])->willReturn(\App\MediaServer\Sync\MediaServerScanFill::everyLibraryFilled());
        $pending->method('dueForScan')->willReturn(\App\MediaServer\Sync\MediaServerOwedReadBatch::empty());
        $this->plexSyncService->method('syncScopedForPaths')->willReturn([]);
        $this->jellyfinSyncService->method('syncScopedForPaths')->willReturn([]);

        $this->runEnrichment(ScanGates::scan(), rawDirs: ['/s/Shows/Thirty'], cleanupDirs: ['/s/Shows/Thirty'], state: $state, owedReads: $pending);
    }

    /** SF2. A media-server pass that failed a page is settled as not read. */
    public function testAFailedMediaServerPassIsSettledAsNotRead(): void
    {
        $batch = new \App\MediaServer\Sync\MediaServerOwedReadBatch(
            [['connection_id' => 1, 'media_file_id' => 5, 'title_path' => '/m/Other', 'reads' => 0, 'app_change' => false, 'owed_at' => '2026-11-15 00:00:00']],
            ['plex' => ['plex_main' => ['/m/Other']]],
        );
        $pending = $this->createMock(\App\MediaServer\Sync\MediaServerOwedReads::class);
        $pending->method('openScan')->willReturn(\App\MediaServer\Sync\MediaServerScanFill::everyLibraryFilled());
        $pending->method('dueForScan')->willReturn($batch);
        $pending->method('recordMisses')->willReturn(0);
        $pending->expects(self::once())->method('settle')->with($batch, []);
        $failed = new MediaServerSyncStats();
        $failed->incrementPagesFailed();
        $this->plexSyncService->method('syncScopedForPaths')->willReturn(['plex_main' => $failed]);

        $this->runEnrichment(ScanGates::scan(), rawDirs: ['/raw'], cleanupDirs: ['/cleanup'], state: new ScanState(), owedReads: $pending);
    }

    /**
     * SF9. A run that plans a media server and no unlisted phase, as Get Latest from Plex does,
     * still settles the reads it took, and records no miss.
     */
    public function testARunWithNoUnlistedPhaseSettlesTheReadsItTook(): void
    {
        $batch = new \App\MediaServer\Sync\MediaServerOwedReadBatch(
            [['connection_id' => 1, 'media_file_id' => 5, 'title_path' => '/m/Other', 'reads' => 0, 'app_change' => false, 'owed_at' => '2026-11-15 00:00:00']],
            ['plex' => ['plex_main' => ['/m/Other']]],
        );
        $pending = $this->createMock(\App\MediaServer\Sync\MediaServerOwedReads::class);
        $pending->expects(self::never())->method('openScan');
        $pending->method('dueForScan')->willReturn($batch);
        $pending->expects(self::never())->method('recordMisses');
        $pending->expects(self::once())->method('settle')->with($batch, ['plex_main']);
        $this->plexSyncService->method('syncScopedForPaths')->willReturn(['plex_main' => new MediaServerSyncStats()]);

        $this->runEnrichment(ScanGates::forcePopulateMediaServer('plex'), rawDirs: ['/raw'], cleanupDirs: ['/cleanup'], state: new ScanState(), owedReads: $pending, coversEveryLibrary: true);
    }

    /**
     * A title whose changed file a media server had not listed is read again by the next plain
     * scan once due, even though that scan changed nothing, and only on the connection that had
     * not listed it.
     */
    public function testADueOwedReadJoinsThePlainMediaServerScope(): void
    {
        $pending = $this->createMock(\App\MediaServer\Sync\MediaServerOwedReads::class);
        $pending->method('openScan')->willReturn(\App\MediaServer\Sync\MediaServerScanFill::everyLibraryFilled());
        $pending->method('dueForScan')->willReturn(new \App\MediaServer\Sync\MediaServerOwedReadBatch(
            [['connection_id' => 1, 'media_file_id' => 7, 'title_path' => '/m/Movie (2020)', 'reads' => 0, 'app_change' => false, 'owed_at' => '2026-11-15 00:00:00']],
            ['plex' => ['plex_main' => ['/m/Movie (2020)']]],
        ));
        $pending->expects(self::once())->method('settle');
        $pending->method('recordMisses')->willReturn(0);

        $calls = [];
        $this->plexSyncService->expects(self::once())->method('syncScopedForPaths')
            ->willReturnCallback(static function (array $scope, bool $sweep, bool $checkFiles, bool $respectWatermark, mixed $progress, mixed $music, mixed $merge, array $pending) use (&$calls): array {
                $calls[] = [$scope, $pending];
                return [];
            });
        $this->jellyfinSyncService->expects(self::never())->method('syncScopedForPaths');
        $this->servarrSyncService->expects(self::never())->method('syncChangedTitles');

        $this->runEnrichment(ScanGates::scan(), rawDirs: ['/raw'], cleanupDirs: ['/cleanup'], state: new ScanState(), owedReads: $pending, coversEveryLibrary: true);

        self::assertSame([[[], ['plex_main' => ['/m/Movie (2020)']]]], $calls, 'the shared scope stays empty and the title rides its own connection');
    }

    /**
     * A plain scan also takes the reads that wait on a library a server has scanned since, so
     * a file a server that neither watches nor is asked to scan has now listed fills in.
     */
    public function testAPlainScanTakesTheReadsWaitingOnALibraryTheServerHasScanned(): void
    {
        $pending = $this->createMock(\App\MediaServer\Sync\MediaServerOwedReads::class);
        $pending->method('openScan')->willReturn(\App\MediaServer\Sync\MediaServerScanFill::everyLibraryFilled());
        $pending->expects(self::once())->method('dueForScan')->with(self::isInstanceOf(ScanFence::class))->willReturn(new \App\MediaServer\Sync\MediaServerOwedReadBatch(
            [],
            ['plex' => ['plex_main' => ['/m/Movie (2020)']]],
            '2026-11-15 00:00:00',
            [['connection_id' => 1, 'media_file_id' => 7, 'title_path' => '/m/Movie (2020)', 'reads' => 0, 'owed_at' => '2026-11-15 00:00:00', 'remote_library_id' => '1', 'library_mark' => 'scan-1', 'scan_mark' => 'scan-1', 'first_fill' => false, 'file_mtime' => 0, 'library_mark_now' => 'scan-2', 'scan_mark_now' => 'scan-2']],
        ));
        $pending->expects(self::once())->method('settle');
        $pending->method('recordMisses')->willReturn(0);
        $calls = [];
        $this->plexSyncService->expects(self::once())->method('syncScopedForPaths')
            ->willReturnCallback(static function (array $scope, bool $sweep, bool $checkFiles, bool $respectWatermark, mixed $progress, mixed $music, mixed $merge, array $pending) use (&$calls): array {
                $calls[] = [$scope, $respectWatermark, $pending];
                return [];
            });

        $this->runEnrichment(ScanGates::scan(), rawDirs: ['/raw'], cleanupDirs: ['/cleanup'], state: new ScanState(), owedReads: $pending, coversEveryLibrary: true);

        self::assertSame([[[], true, ['plex_main' => ['/m/Movie (2020)']]]], $calls);
    }

    /**
     * A plain scan that finds nothing new reads a title waiting on a library Plex has scanned,
     * and its provider passes run after that read, so a title owed for want of Plex's ids is
     * fetched by them in the same scan.
     */
    public function testAScanThatFindsNothingReadsTheServerBeforeItsProviderPasses(): void
    {
        $pending = $this->createMock(\App\MediaServer\Sync\MediaServerOwedReads::class);
        $pending->method('openScan')->willReturn(\App\MediaServer\Sync\MediaServerScanFill::everyLibraryFilled());
        $pending->method('dueForScan')->willReturn(new \App\MediaServer\Sync\MediaServerOwedReadBatch(
            [],
            ['plex' => ['plex_main' => ['/tv/Show']]],
            '2026-11-15 00:00:00',
            [['connection_id' => 1, 'media_file_id' => 7, 'title_path' => '/tv/Show', 'reads' => 0, 'owed_at' => '2026-11-15 00:00:00', 'remote_library_id' => '1', 'library_mark' => 'scan-1', 'scan_mark' => 'scan-1', 'first_fill' => false, 'file_mtime' => 0, 'library_mark_now' => 'scan-2', 'scan_mark_now' => 'scan-2']],
        ));
        $pending->method('recordMisses')->willReturn(0);
        $order = [];
        $read = [];
        $this->plexSyncService->method('syncScopedForPaths')
            ->willReturnCallback(static function (array $scope, bool $sweep, bool $checkFiles, bool $respectWatermark, mixed $progress, mixed $music, mixed $merge, array $pendingPaths) use (&$order, &$read): array {
                $order[] = 'plex';
                $read = $pendingPaths;
                return [];
            });
        $providers = $this->createMock(\App\MetadataProvider\MetadataProviderScanPhases::class);
        $providers->expects(self::atLeastOnce())->method('run')
            ->willReturnCallback(static function (string $type, \App\MetadataProvider\Models\MetadataProviderPassKind $kind, \App\Library\Scanner\ScanPaths $changed) use (&$order): array {
                $order[] = $type . ' ' . $kind->name . ' ' . count($changed->paths);
                return [];
            });
        $registry = StubConnectionRegistry::withTypes('plex', 'themoviedb')->providers();

        $this->runEnrichment(ScanGates::scan(), rawDirs: ['/tv'], cleanupDirs: [], state: new ScanState(), registry: $registry, owedReads: $pending, metadataProviderPhases: $providers);

        self::assertSame(['plex', 'themoviedb Changed 0'], $order);
        self::assertSame(['plex_main' => ['/tv/Show']], $read);
    }

    /**
     * The lanes snapshot the ledger alone, so in the parallel arrangement a due read rides the
     * parent's wave 2 pass, and it is settled there once.
     */
    public function testADueOwedReadRidesWaveTwoWhenTheLanesRan(): void
    {
        $pending = $this->createMock(\App\MediaServer\Sync\MediaServerOwedReads::class);
        $pending->method('openScan')->willReturn(\App\MediaServer\Sync\MediaServerScanFill::everyLibraryFilled());
        $pending->method('dueForScan')->willReturn(new \App\MediaServer\Sync\MediaServerOwedReadBatch(
            [['connection_id' => 1, 'media_file_id' => 7, 'title_path' => '/m/Movie (2020)', 'reads' => 0, 'app_change' => false, 'owed_at' => '2026-11-15 00:00:00']],
            ['plex' => ['plex_main' => ['/m/Movie (2020)']]],
        ));
        $pending->expects(self::once())->method('settle');
        $pending->method('recordMisses')->willReturn(0);
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([]);
        $this->servarrSyncService->method('syncChangedTitles')->willReturn($this->servarrStats());
        $this->servarrSyncService->method('syncOwedTitles')->willReturn($this->servarrStats());
        $calls = [];
        $this->plexSyncService->method('syncScopedForPaths')->willReturnCallback(static function (array $scope, bool $sweep, bool $checkFiles, bool $respectWatermark, mixed $progress, mixed $music, mixed $merge, array $pending) use (&$calls): array {
            $calls[] = [$scope, $pending];
            return [];
        });

        $this->runEnrichment(
            ScanGates::scan(),
            rawDirs: ['/lib'],
            cleanupDirs: ['/lib'],
            state: $this->stateWithChangedTitles(['/lane/covered']),
            parallelPlan: \App\Library\Scanner\Parallel\ParallelEnrichmentPlan::parallel(
                ['/lane/covered'],
                [],
                [],
                [ScanPhases::lane('plex')],
            ),
            owedReads: $pending,
            coversEveryLibrary: true,
        );

        self::assertSame([[[], ['plex_main' => ['/m/Movie (2020)']]]], $calls);
    }

    /**
     * A plain scan reads one part of each server's change feed before it reads the server, and
     * the titles the feed names join that connection's pass even when the scan itself changed
     * nothing. The cursor is saved once the pass read them.
     */
    public function testAPlainScanReadsTheFeedAndItsTitlesJoinTheServersPass(): void
    {
        $jellyfin = StubConnectionRegistry::connection('jellyfin');
        $read = new \App\Library\RecentChanges\ScanFeedRead($jellyfin, ['/tv/Show'], ['/tv/Show' => ['series-9']], ['/tv/Show'], true);
        $feed = $this->feedStepReading([$jellyfin], [$read], expectRead: true);
        $requests = [];
        $servers = $this->createMock(\App\MediaServer\Sync\MediaServerSync::class);
        $servers->method('syncForScan')->willReturnCallback(static function (MediaServerService $service, \App\Library\Scanner\ScanPaths $paths, \App\MediaServer\Sync\MediaServerSyncRequest $request, \App\MediaServer\Sync\MediaServerOwedReadBatch $owed, \App\MediaServer\Sync\MediaServerScanFill $fill) use (&$requests): array {
            $scope = $paths->paths;
            $requests[$service->value] = [$scope, $request->feedTitles];

            return $service->value === 'jellyfin' ? ['jellyfin' => new \App\MediaServer\Support\MediaServerSyncStats()] : [];
        });

        $this->runEnrichment(ScanGates::scan(), rawDirs: ['/tv'], cleanupDirs: [], state: new ScanState(), mediaServerSync: $servers, scanChangeFeedStep: $feed[0]);

        self::assertSame(['jellyfin'], array_keys($requests), 'only the server whose feed named a title is read');
        self::assertSame([], $requests['jellyfin'][0]);
        self::assertEquals(['jellyfin' => new \App\MediaServer\Sync\MediaServerFeedTitles(['/tv/Show'], ['/tv/Show' => ['series-9']])], $requests['jellyfin'][1]);
        self::assertSame([[$read, true]], $feed[1]->getArrayCopy(), 'the cursor is saved once the pass read the titles');
    }

    /**
     * A scan that Get Recent Changes from Managers and Servers queued carries the ids the server's
     * change gave the folder, and its own read of the feed names nothing, because that read took
     * the change. The carried ids join the server's pass as the feed's titles would, so the title
     * is fetched by them rather than searched for by the folder's name, and the walk checks the
     * folder's files as a feed that named it would have it.
     */
    public function testAScanFetchesAFolderByTheIdsItWasQueuedWith(): void
    {
        $jellyfin = StubConnectionRegistry::connection('jellyfin');
        $read = new \App\Library\RecentChanges\ScanFeedRead($jellyfin, [], [], [], true);
        $feed = $this->feedStepReading([$jellyfin], [$read], expectRead: true);
        $requests = [];
        $servers = $this->createMock(\App\MediaServer\Sync\MediaServerSync::class);
        $servers->method('syncForScan')->willReturnCallback(static function (MediaServerService $service, \App\Library\Scanner\ScanPaths $paths, \App\MediaServer\Sync\MediaServerSyncRequest $request) use (&$requests): array {
            $requests[$service->value] = $request;

            return $service->value === 'jellyfin' ? ['jellyfin' => new \App\MediaServer\Support\MediaServerSyncStats()] : [];
        });

        $this->runEnrichment(
            ScanGates::scan(),
            rawDirs: ['/movies/New Film'],
            cleanupDirs: ['/movies/New Film'],
            state: $this->stateWithChangedTitles(['/movies/New Film']),
            mediaServerSync: $servers,
            scanChangeFeedStep: $feed[0],
            feedItemIds: ['jellyfin' => ['/movies/New Film' => ['movie-7', 'movie-8']], 'emby' => ['/movies/New Film' => ['44']]],
        );

        self::assertArrayHasKey('jellyfin', $requests);
        self::assertEquals(['jellyfin' => new \App\MediaServer\Sync\MediaServerFeedTitles(['/movies/New Film'], ['/movies/New Film' => ['movie-7', 'movie-8']])], $requests['jellyfin']->feedTitles);
        self::assertTrue($requests['jellyfin']->walkCovers['jellyfin']->counts('/movies/New Film/Film.mkv'), 'the walk checks the folder the carried ids name');
    }

    /** A pass that failed a page keeps the cursor, so the next reader reads the same changes. */
    public function testAServerPassThatFailedAPageKeepsTheFeedsCursor(): void
    {
        $jellyfin = StubConnectionRegistry::connection('jellyfin');
        $read = new \App\Library\RecentChanges\ScanFeedRead($jellyfin, ['/tv/Show'], [], ['/tv/Show'], true);
        $feed = $this->feedStepReading([$jellyfin], [$read], expectRead: true);
        $servers = $this->createMock(\App\MediaServer\Sync\MediaServerSync::class);
        $servers->method('syncForScan')->willReturnCallback(static function (MediaServerService $service): array {
            $stats = new \App\MediaServer\Support\MediaServerSyncStats();
            $stats->incrementPagesFailed();

            return $service->value === 'jellyfin' ? ['jellyfin' => $stats] : [];
        });

        $this->runEnrichment(ScanGates::scan(), rawDirs: ['/tv'], cleanupDirs: [], state: new ScanState(), mediaServerSync: $servers, scanChangeFeedStep: $feed[0]);

        self::assertSame([[$read, false]], $feed[1]->getArrayCopy());
    }

    /** Deep Scan & Update reads everything, so it reads no feed, and neither does a dry run. */
    public function testDeepScanAndUpdateAndADryRunReadNoFeed(): void
    {
        $feed = $this->feedStepReading([StubConnectionRegistry::connection('jellyfin')], [], expectRead: false);
        $this->runEnrichment(ScanGates::deepScanAndUpdate(), rawDirs: ['/tv'], cleanupDirs: [], state: new ScanState(), mediaServerSync: $this->createMock(\App\MediaServer\Sync\MediaServerSync::class), scanChangeFeedStep: $feed[0]);

        $this->runOptions->method('isDryRun')->willReturn(true);
        $this->runEnrichment(ScanGates::scan(), rawDirs: ['/tv'], cleanupDirs: [], state: new ScanState(), mediaServerSync: $this->createMock(\App\MediaServer\Sync\MediaServerSync::class), scanChangeFeedStep: $feed[0]);
    }

    /** Scan & Update reads the feed too, and its titles ride the forced pass. */
    public function testScanAndUpdateReadsTheFeed(): void
    {
        $emby = StubConnectionRegistry::connection('emby');
        $read = new \App\Library\RecentChanges\ScanFeedRead($emby, ['/tv/Other'], [], ['/tv/Other'], true);
        $feed = $this->feedStepReading([$emby], [$read], expectRead: true);
        $seen = [];
        $servers = $this->createMock(\App\MediaServer\Sync\MediaServerSync::class);
        $servers->method('syncForScan')->willReturnCallback(static function (MediaServerService $service, \App\Library\Scanner\ScanPaths $paths, \App\MediaServer\Sync\MediaServerSyncRequest $request, \App\MediaServer\Sync\MediaServerOwedReadBatch $owed, \App\MediaServer\Sync\MediaServerScanFill $fill) use (&$seen): array {
            $scope = $paths->paths;
            if ($service->value === 'emby') {
                $seen[] = [$scope, $request->sweep, array_keys($request->feedTitles)];

                return ['emby' => new \App\MediaServer\Support\MediaServerSyncStats()];
            }

            return [];
        });
        $this->servarrSyncService->method('syncForceForDirectories')->willReturn($this->servarrStats());

        $this->runEnrichment(ScanGates::scanAndUpdate(), rawDirs: ['/tv'], cleanupDirs: [], state: new ScanState(), mediaServerSync: $servers, scanChangeFeedStep: $feed[0]);

        self::assertSame([[['/tv'], true, ['emby']]], $seen);
        self::assertSame([[$read, true]], $feed[1]->getArrayCopy());
    }

    /**
     * The lanes read the ledger alone, so in the parallel arrangement the feed is read as the
     * lanes start and its titles ride the parent's wave 2 pass, as the owed reads do.
     */
    public function testTheFeedsTitlesRideWaveTwoWhenTheLanesRan(): void
    {
        $plex = StubConnectionRegistry::connection('plex');
        $read = new \App\Library\RecentChanges\ScanFeedRead($plex, ['/m/Movie (2020)'], [], ['/m/Movie (2020)'], true);
        $feed = $this->feedStepReading([$plex], [$read], expectRead: true);
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([]);
        $this->servarrSyncService->method('syncChangedTitles')->willReturn($this->servarrStats());
        $this->servarrSyncService->method('syncOwedTitles')->willReturn($this->servarrStats());
        $calls = [];
        $servers = $this->createMock(\App\MediaServer\Sync\MediaServerSync::class);
        $servers->method('syncForScan')->willReturnCallback(static function (MediaServerService $service, \App\Library\Scanner\ScanPaths $paths, \App\MediaServer\Sync\MediaServerSyncRequest $request, \App\MediaServer\Sync\MediaServerOwedReadBatch $owed, \App\MediaServer\Sync\MediaServerScanFill $fill) use (&$calls): array {
            $scope = $paths->paths;
            if ($service->value === 'plex') {
                $calls[] = [$scope, array_keys($request->feedTitles)];

                return ['plex' => new \App\MediaServer\Support\MediaServerSyncStats()];
            }

            return [];
        });

        $this->runEnrichment(
            ScanGates::scan(),
            rawDirs: ['/lib'],
            cleanupDirs: ['/lib'],
            state: $this->stateWithChangedTitles(['/lane/covered']),
            parallelPlan: \App\Library\Scanner\Parallel\ParallelEnrichmentPlan::parallel(['/lane/covered'], [], [], [ScanPhases::lane('plex')]),
            mediaServerSync: $servers,
            scanChangeFeedStep: $feed[0],
        );

        self::assertSame([[[], ['plex']]], $calls);
        self::assertSame([[$read, true]], $feed[1]->getArrayCopy());
    }

    /**
     * A scan in lanes reads each server's change feed in the parent while the lanes run, and the
     * progress line says so in that server's segment while the read waits, then drops it once the
     * read has answered.
     */
    public function testTheProgressLineSaysTheFeedIsReadWhenTheLanesRan(): void
    {
        $plex = StubConnectionRegistry::connection('plex');
        $registry = StubConnectionRegistry::withTypes('plex')->providers();
        $listener = new RecordingScanProgressListener();
        $progress = self::buildScanProgressReporterFactory($registry)->create(ScanGates::scan(), $listener);
        $seen = [];
        $sync = $this->createMock(\App\Library\RecentChanges\RecentChangesSync::class);
        $sync->method('feedConnections')->willReturn([$plex]);
        $sync->expects(self::once())->method('readForScan')->willReturnCallback(static function () use ($listener, &$seen, $plex): \App\Library\RecentChanges\ScanFeedRead {
            $seen[] = $listener->events === [] ? '' : $listener->lastMessage();

            return new \App\Library\RecentChanges\ScanFeedRead($plex, [], [], [], true);
        });
        $coverage = self::createStub(\App\MediaServer\MediaServerScanCoverage::class);
        $coverage->method('serves')->willReturn(true);
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([]);
        $this->servarrSyncService->method('syncChangedTitles')->willReturn($this->servarrStats());
        $this->servarrSyncService->method('syncOwedTitles')->willReturn($this->servarrStats());

        $this->runEnrichment(
            ScanGates::scan(),
            rawDirs: ['/lib'],
            cleanupDirs: ['/lib'],
            state: $this->stateWithChangedTitles(['/lane/covered']),
            registry: $registry,
            progress: $progress,
            parallelPlan: \App\Library\Scanner\Parallel\ParallelEnrichmentPlan::parallel(['/lane/covered'], [], [], [ScanPhases::lane('plex')]),
            scanChangeFeedStep: new \App\Library\Scanner\ScanChangeFeedStep($sync, $coverage),
        );

        self::assertCount(1, $seen);
        self::assertStringContainsString('reading what the server says changed', $seen[0]);
        $after = array_map(static fn(array $event): string => $event[2], array_slice($listener->events, 1));
        self::assertNotSame([], array_filter($after, static fn(string $message): bool => !str_contains($message, 'reading what the server says changed')), 'The note is dropped once the read answered.');
    }

    /**
     * The feed of a server read up to the present decides which reads waiting on a library scan
     * join its pass, so the pass takes the due reads only after the feed was read, and a feed
     * not read up to the present names no connection.
     */
    public function testAFeedReadUpToThePresentDecidesTheWaitingReadsBeforeThePassTakesThem(): void
    {
        $jellyfin = StubConnectionRegistry::connection('jellyfin');
        $emby = StubConnectionRegistry::connection('emby');
        $feed = $this->feedStepReading([$jellyfin, $emby], [
            new \App\Library\RecentChanges\ScanFeedRead($jellyfin, [], [], ['/tv/Named'], true),
            new \App\Library\RecentChanges\ScanFeedRead($emby, [], [], ['/tv/Other'], false),
        ], expectRead: true);
        $before = new \App\MediaServer\Sync\MediaServerOwedReadBatch([], ['jellyfin' => ['jellyfin' => ['/tv/Moved']]], '2026-11-29 00:00:00');
        $after = new \App\MediaServer\Sync\MediaServerOwedReadBatch([], ['jellyfin' => ['jellyfin' => ['/tv/Named']]], '2026-11-29 00:00:00');
        $heeded = [];
        $pending = $this->createMock(\App\MediaServer\Sync\MediaServerOwedReads::class);
        $pending->method('openScan')->willReturn(\App\MediaServer\Sync\MediaServerScanFill::everyLibraryFilled());
        $pending->method('dueForScan')->willReturn($before);
        $pending->method('recordMisses')->willReturn(0);
        $pending->method('heedFeeds')->willReturnCallback(static function (\App\MediaServer\Sync\MediaServerOwedReadBatch $batch, array $named) use (&$heeded, $after): \App\MediaServer\Sync\MediaServerOwedReadBatch {
            $heeded[] = $named;

            return $named === [] ? $batch : $after;
        });
        $pending->expects(self::once())->method('settle')->with($after);
        $passes = [];
        $servers = $this->createMock(\App\MediaServer\Sync\MediaServerSync::class);
        $servers->method('syncForScan')->willReturnCallback(static function (MediaServerService $service, \App\Library\Scanner\ScanPaths $paths, \App\MediaServer\Sync\MediaServerSyncRequest $request, \App\MediaServer\Sync\MediaServerOwedReadBatch $owed, \App\MediaServer\Sync\MediaServerScanFill $fill) use (&$passes): array {
            $scope = $paths->paths;
            $passes[$service->value] = \App\MediaServer\Sync\MediaServerSync::pendingTitlePaths($service, $owed, $fill, $paths->fence);

            return [];
        });

        $this->runEnrichment(ScanGates::scan(), rawDirs: ['/tv'], cleanupDirs: [], state: new ScanState(), owedReads: $pending, mediaServerSync: $servers, scanChangeFeedStep: $feed[0]);

        self::assertSame([['jellyfin' => ['/tv/Named']]], $heeded, 'Jellyfin\'s feed was read up to the present, and Emby\'s and Plex\'s name no connection');
        self::assertSame(['jellyfin' => ['jellyfin' => ['/tv/Named']]], $passes, 'the pass takes the reads the feed decided');
    }

    /**
     * Each server whose feed the scan read up to the present hands its walk a cover, which leaves
     * out a new file whose title the feed did not name, and which keeps whole the libraries the
     * scan fills for the first time on that server. A server whose feed was not read up to the
     * present hands its walk none.
     */
    public function testAFeedReadUpToThePresentHandsTheWalkACover(): void
    {
        $jellyfin = StubConnectionRegistry::connection('jellyfin');
        $emby = StubConnectionRegistry::connection('emby');
        $feed = $this->feedStepReading([$jellyfin, $emby], [
            new \App\Library\RecentChanges\ScanFeedRead($jellyfin, [], [], ['/tv/Named'], true),
            new \App\Library\RecentChanges\ScanFeedRead($emby, [], [], ['/tv/Other'], false),
        ], expectRead: true);
        $fill = new \App\MediaServer\Sync\MediaServerScanFill([], scopePaths: [7 => ['/tv/Filling']], served: [7 => ['key' => 'jellyfin', 'type' => 'jellyfin', 'libraries' => []]]);
        $pending = $this->createMock(\App\MediaServer\Sync\MediaServerOwedReads::class);
        $pending->method('openScan')->willReturn($fill);
        $pending->method('dueForScan')->willReturn(\App\MediaServer\Sync\MediaServerOwedReadBatch::empty());
        $pending->method('heedFeeds')->willReturnArgument(0);
        $pending->method('recordMisses')->willReturn(0);
        $covers = [];
        $servers = $this->createMock(\App\MediaServer\Sync\MediaServerSync::class);
        $servers->method('syncForScan')->willReturnCallback(static function (MediaServerService $service, \App\Library\Scanner\ScanPaths $paths, \App\MediaServer\Sync\MediaServerSyncRequest $request, \App\MediaServer\Sync\MediaServerOwedReadBatch $owed, \App\MediaServer\Sync\MediaServerScanFill $fill) use (&$covers): array {
            $scope = $paths->paths;
            $covers[$service->value] = $request->walkCovers;

            return [];
        });

        $this->runEnrichment(ScanGates::scan(), rawDirs: ['/tv'], cleanupDirs: [], state: $this->stateWithChangedTitles(['/tv/New']), owedReads: $pending, mediaServerSync: $servers, scanChangeFeedStep: $feed[0]);

        self::assertSame(['jellyfin'], array_keys($covers['jellyfin'] ?? []));
        self::assertSame([], $covers['emby'] ?? null, 'The feed of Emby was not read up to the present.');
        $cover = $covers['jellyfin']['jellyfin'];
        self::assertTrue($cover->counts('/tv/Named/S01E01.mkv'));
        self::assertFalse($cover->counts('/tv/New/S01E01.mkv'), 'The feed did not name the new folder.');
        self::assertTrue($cover->fills('/tv'), 'The library the scan fills for the first time keeps its checks whole.');
        self::assertFalse($cover->fills('/movies'));
    }

    /**
     * A feed step over a double of the reads, which answers `$reads` in turn and records each
     * cursor it is asked to save and whether the pass read the titles.
     *
     * @param list<\App\Connections\Registry\Connection> $connections
     * @param list<\App\Library\RecentChanges\ScanFeedRead> $reads
     * @return array{0: \App\Library\Scanner\ScanChangeFeedStep, 1: \ArrayObject<int, array{0: \App\Library\RecentChanges\ScanFeedRead, 1: bool}>}
     */
    private function feedStepReading(array $connections, array $reads, bool $expectRead): array
    {
        /** @var \ArrayObject<int, array{0: \App\Library\RecentChanges\ScanFeedRead, 1: bool}> $finished */
        $finished = new \ArrayObject();
        $sync = $this->createMock(\App\Library\RecentChanges\RecentChangesSync::class);
        $sync->method('feedConnections')->willReturn($connections);
        $sync->expects($expectRead ? self::exactly(count($reads)) : self::never())->method('readForScan')->willReturnOnConsecutiveCalls(...$reads);
        $sync->method('finishScanRead')->willReturnCallback(static function (\App\Library\RecentChanges\ScanFeedRead $read, bool $titlesRead) use ($finished): void {
            $finished[] = [$read, $titlesRead];
        });

        $coverage = self::createStub(\App\MediaServer\MediaServerScanCoverage::class);
        $coverage->method('serves')->willReturn(true);

        return [new \App\Library\Scanner\ScanChangeFeedStep($sync, $coverage), $finished];
    }

    /** A plain scan that changed nothing and has nothing due sends no media-server request. */
    public function testAScanWithNothingChangedAndNothingDueReadsNoMediaServer(): void
    {
        $pending = $this->createMock(\App\MediaServer\Sync\MediaServerOwedReads::class);
        $pending->method('openScan')->willReturn(\App\MediaServer\Sync\MediaServerScanFill::everyLibraryFilled());
        $pending->method('dueForScan')->willReturn(\App\MediaServer\Sync\MediaServerOwedReadBatch::empty());
        $pending->method('recordMisses')->willReturn(0);
        $this->plexSyncService->expects(self::never())->method('syncScopedForPaths');
        $this->jellyfinSyncService->expects(self::never())->method('syncScopedForPaths');

        $this->runEnrichment(ScanGates::scan(), rawDirs: ['/raw'], cleanupDirs: ['/cleanup'], state: new ScanState(), owedReads: $pending);
    }

    /**
     * The files the scan changed are handed over once its media-server phases are done, for
     * the servers its plan read, so the follow-up duty reads a recorded miss again.
     */
    public function testTheScanHandsItsChangedFilesToTheOwedReadsAfterItsMediaServerPhases(): void
    {
        $state = $this->stateWithChangedTitles(['/m/Movie (2020)']);
        $state->queueLiveInsert(7);
        $pending = $this->createMock(\App\MediaServer\Sync\MediaServerOwedReads::class);
        $pending->method('openScan')->willReturn(\App\MediaServer\Sync\MediaServerScanFill::everyLibraryFilled());
        $pending->method('dueForScan')->willReturn(\App\MediaServer\Sync\MediaServerOwedReadBatch::empty());
        $pending->expects(self::once())->method('recordMisses')
            ->with([7], [MediaServerService::from('plex'), MediaServerService::from('jellyfin'), MediaServerService::from('emby')], false)
            ->willReturn(1);
        $this->plexSyncService->method('syncScopedForPaths')->willReturn([]);
        $this->jellyfinSyncService->method('syncScopedForPaths')->willReturn([]);

        $this->runEnrichment(ScanGates::scan(), rawDirs: ['/raw'], cleanupDirs: ['/cleanup'], state: $state, owedReads: $pending);
    }

    /**
     * A changed file Sonarr or Radarr did not list asks for a rescan of its title once the
     * media-manager phases are done, at the sequential arrangement and in wave 2 alike, and
     * only for the media managers whose phase the run planned.
     */
    public function testTheScanAsksForARescanOfATitleWhoseChangedFileTheMediaManagerDidNotList(): void
    {
        foreach ([null, \App\Library\Scanner\Parallel\ParallelEnrichmentPlan::parallel(['/m/Movie (2020)'], [], [], [ScanPhases::lane('plex')])] as $parallelPlan) {
            $state = $this->stateWithChangedTitles(['/m/Movie (2020)']);
            $state->queueLiveInsert(7);
            $asked = new \ArrayObject();
            $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([]);
            $this->servarrSyncService->method('syncChangedTitles')->willReturn($this->servarrStats());
            $this->servarrSyncService->method('syncOwedTitles')->willReturn($this->servarrStats());
            $this->plexSyncService->method('syncScopedForPaths')->willReturn([]);
            $this->jellyfinSyncService->method('syncScopedForPaths')->willReturn([]);

            $this->runEnrichment(
                ScanGates::scan(),
                rawDirs: ['/raw'],
                cleanupDirs: ['/cleanup'],
                state: $state,
                parallelPlan: $parallelPlan,
                unlistedFileRescans: $this->unlistedFileRescans($asked),
            );

            self::assertSame(['{"files":[7],"types":["sonarr","radarr"],"titles":["/m/Movie (2020)"]}'], $asked->getArrayCopy());
        }
    }

    /**
     * A file replaced while the scan ran is counted gone, not failed, and its title folder is
     * walked again at the end of the media info pass with the watcher's queued folders. Media
     * info is then read for what that walk queued, so the copy that replaced it is indexed.
     */
    public function testAPlainScanWalksTheFoldersThatChangedAndReadsWhatTheWalkQueued(): void
    {
        $base = $this->createTemporaryDirectory('absorb-runner');
        $root = \App\Core\Utils\PathNormalizer::normalize(realpath($base) ?: $base);
        mkdir($root . '/Show');
        $state = new ScanState();
        $state->queueMediaInfo(1);
        $this->mediaFileRepository->method('findFilePathsByIds')->willReturn(Result::successWithArray([1 => $root . '/Show/a.mkv']));
        $this->scanTitlePathCache->method('resolve')->willReturn($root . '/Show');
        $handed = [];
        $this->mediainfoService->method('populateForMediaFileIds')->willReturnCallback(
            function (array $chunk, ?callable $onFile = null) use (&$handed): array {
                $handed[] = $chunk;
                if ($chunk !== [1] || $onFile === null) {
                    return $this->infoStats();
                }
                $onFile(1, 'before');
                $onFile(1, 'gone');

                return ['processed' => 1, 'skipped' => 1, 'refreshed' => 0, 'failed' => 0, 'gone' => 1];
            },
        );
        $walked = [];
        $pipeline = $this->createMock(\App\Library\Scanner\ScannedFilePipeline::class);
        $pipeline->expects(self::once())->method('reconcile')->willReturnCallback(
            static function ($publisher, $progress, \App\Library\ValueObjects\ScanScope $scope) use (&$walked, $root): array {
                $walked = array_values($scope->directories);
                $delta = new ScanState();
                $delta->queueMediaInfo(7);
                $delta->noteChangedTitlePath($root . '/Show');

                return [$delta, [], []];
            },
        );
        $queued = $this->createMock(\App\Library\Scanner\QueuedWatchScans::class);
        $queued->expects(self::once())->method('foldersWithin')->with(['/raw'])
            ->willReturn(Result::successWithObject(new \App\Library\Scanner\QueuedWatchFolders([], 0)));

        $this->runEnrichment(
            ScanGates::scan(),
            rawDirs: ['/raw'],
            cleanupDirs: ['/cleanup'],
            state: $state,
            scanChangeAbsorber: $this->scanChangeAbsorber($queued, $pipeline, $root),
        );

        self::assertSame([$root . '/Show'], $walked);
        self::assertSame([[1], [7]], $handed);
        self::assertSame(1, $state->stats()->getMediaInfoGone());
        self::assertSame(0, $state->stats()->getMediaInfoFailures());
        self::assertTrue($state->stats()->wereMediaInfoGoneRewalked());
    }

    /**
     * A title whose file Radarr replaced after the lanes read it is in wave 1's scope and in the
     * ledger already. The walk that indexes the new file takes the title in, so wave 2's media
     * server pass reads it again and the new file gets its media server data in this scan.
     */
    public function testWaveTwoReadsATitleTheLanesCoveredWhenAWalkReplacedItsFile(): void
    {
        $base = $this->createTemporaryDirectory('absorb-wave-two');
        $root = \App\Core\Utils\PathNormalizer::normalize(realpath($base) ?: $base);
        $movie = $root . '/Movie (2020)';
        mkdir($movie);
        $state = $this->stateWithChangedTitles([$movie]);
        $state->noteGoneFolder($movie);
        $state->stats()->addMediaInfoGone(1);
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([]);
        $this->mediainfoService->method('populateForMediaFileIds')->willReturn($this->infoStats());
        $this->servarrSyncService->method('syncChangedTitles')->willReturn($this->servarrStats());
        $this->servarrSyncService->method('syncOwedTitles')->willReturn($this->servarrStats());
        $scopes = [];
        $this->plexSyncService->method('syncScopedForPaths')->willReturnCallback(static function (array $scope) use (&$scopes): array {
            $scopes[] = $scope;
            return [];
        });
        $this->jellyfinSyncService->method('syncScopedForPaths')->willReturn([]);
        $pipeline = $this->createMock(\App\Library\Scanner\ScannedFilePipeline::class);
        $pipeline->expects(self::once())->method('reconcile')->willReturnCallback(
            static function () use ($movie): array {
                $delta = new ScanState();
                $delta->queueMediaInfo(8);
                $delta->noteChangedTitlePath($movie);

                return [$delta, [], []];
            },
        );
        $queued = self::createStub(\App\Library\Scanner\QueuedWatchScans::class);
        $queued->method('foldersWithin')
            ->willReturn(Result::successWithObject(new \App\Library\Scanner\QueuedWatchFolders([], 0)));

        $this->runEnrichment(
            ScanGates::scan(),
            rawDirs: [$root],
            cleanupDirs: [$root],
            state: $state,
            parallelPlan: \App\Library\Scanner\Parallel\ParallelEnrichmentPlan::parallel([$movie], [], [], [ScanPhases::lane('plex')]),
            scanChangeAbsorber: $this->scanChangeAbsorber($queued, $pipeline, $root),
        );

        self::assertSame([[$movie]], $scopes);
        self::assertTrue($state->stats()->wereMediaInfoGoneRewalked());
    }

    /**
     * A queued watch scan is a plain scan, so only a run that does what a plain scan does
     * takes its folders. A forced media info refresh leaves them queued.
     */
    public function testARunThatIsNotAScanLeavesTheQueuedWatchScansAlone(): void
    {
        $this->mediainfoService->method('populateForLibraryForceRefresh')->willReturn($this->infoStats());
        $queued = $this->createMock(\App\Library\Scanner\QueuedWatchScans::class);
        $queued->expects(self::never())->method('foldersWithin');

        $this->runEnrichment(
            ScanGates::forcePopulateMediaInfo(),
            rawDirs: ['/raw'],
            cleanupDirs: ['/cleanup'],
            scanChangeAbsorber: $this->scanChangeAbsorber(
                $queued,
                self::createStub(\App\Library\Scanner\ScannedFilePipeline::class),
                '/raw',
            ),
        );
    }

    /**
     * With Read MediaInfo in Library Scans off, a plain scan reads no file with MediaInfo, not the
     * files its walk found, not those an earlier scan left unread, and not those the walk of the
     * folders that changed while it ran found, and it still walks those folders and asks the
     * media managers about the titles it changed.
     */
    public function testAScanThatLeavesMediaInfoUnreadReadsNoFileAndStillWalksTheFoldersThatChanged(): void
    {
        $base = $this->createTemporaryDirectory('absorb-unread');
        $root = \App\Core\Utils\PathNormalizer::normalize(realpath($base) ?: $base);
        mkdir($root . '/Show');
        $state = $this->stateWithChangedTitles([$root . '/Show']);
        $state->queueMediaInfo(1);
        $state->noteGoneFolder($root . '/Show');
        $this->mediainfoRepository->expects(self::never())->method('getLiveMediaFileIdsWithoutMediaInfo');
        $this->mediainfoService->expects(self::never())->method('populateForMediaFileIds');
        $this->mediainfoService->expects(self::never())->method('populateForLibraryForceRefresh');
        $this->servarrSyncService->expects(self::atLeastOnce())->method('syncChangedTitles')->willReturn($this->servarrStats());
        $this->servarrSyncService->method('syncOwedTitles')->willReturn($this->servarrStats());
        $walked = [];
        $pipeline = $this->createMock(\App\Library\Scanner\ScannedFilePipeline::class);
        $pipeline->expects(self::once())->method('reconcile')->willReturnCallback(
            static function ($publisher, $progress, \App\Library\ValueObjects\ScanScope $scope) use (&$walked, $root): array {
                $walked = array_values($scope->directories);
                $delta = new ScanState();
                $delta->queueMediaInfo(7);
                $delta->noteChangedTitlePath($root . '/Show');

                return [$delta, [], []];
            },
        );
        $queued = self::createStub(\App\Library\Scanner\QueuedWatchScans::class);
        $queued->method('foldersWithin')
            ->willReturn(Result::successWithObject(new \App\Library\Scanner\QueuedWatchFolders([], 0)));

        $this->runEnrichment(
            ScanGates::scan()->leavingMediaInfoUnread(),
            rawDirs: [$root],
            cleanupDirs: [$root],
            state: $state,
            scanChangeAbsorber: $this->scanChangeAbsorber($queued, $pipeline, $root),
        );

        self::assertSame([$root . '/Show'], $walked);
    }

    /**
     * The videos a scan noted for the New Subtitles page are listed once MediaInfo has read
     * them, so a scan that leaves MediaInfo unread owes their listing to whatever reads them
     * later, as it does for a read that failed.
     */
    public function testAScanThatLeavesMediaInfoUnreadOwesTheListingOfTheVideosItNoted(): void
    {
        $state = $this->stateWithChangedTitles(['/title']);
        $state->queueMediaInfo(5);
        $state->noteVideoForSubtitleTracks(5);
        $this->mediainfoRepository->method('findRecordByMediaFileId')->willReturn(Result::success());
        $this->mediainfoService->expects(self::never())->method('populateForMediaFileIds');
        $checks = $this->createMock(\App\MediaProcessing\Subtitles\Checks\EmbeddedTrackChecks::class);
        $checks->method('listsArrivingTracks')->willReturn(true);
        $checks->expects(self::once())->method('oweListing')->with([5])->willReturn(Result::success('owed'));

        $this->runEnrichment(ScanGates::scan()->leavingMediaInfoUnread(), rawDirs: ['/raw'], cleanupDirs: ['/cleanup'], state: $state, embeddedTrackChecks: $checks);
    }

    /** SF10. The unlisted phase names the media managers, which include Lidarr, not two of them. */
    public function testTheUnlistedPhaseNamesTheMediaManagers(): void
    {
        $state = $this->stateWithChangedTitles(['/m/Movie (2020)']);
        $state->queueLiveInsert(7);
        $listener = new RecordingScanProgressListener();
        $this->runEnrichment(ScanGates::scan(), rawDirs: ['/raw'], cleanupDirs: ['/cleanup'], listener: $listener, state: $state, unlistedFileRescans: $this->unlistedFileRescans(new \ArrayObject()));

        $messages = array_column($listener->events, 2);
        self::assertContains('Checking unlisted files: finding the changed files the media managers did not list, step 10 of 11', $messages);
        foreach ($messages as $message) {
            self::assertStringNotContainsString('Sonarr and Radarr', $message);
        }
    }

    /** A scan that changed no file, with nothing owed a rescan, asks for no rescan. */
    public function testAScanThatChangedNoFileAsksForNoRescan(): void
    {
        $asked = new \ArrayObject();
        $this->runEnrichment(ScanGates::scan(), rawDirs: ['/raw'], cleanupDirs: ['/cleanup'], state: new ScanState(), unlistedFileRescans: $this->unlistedFileRescans($asked));

        self::assertSame([], $asked->getArrayCopy());
    }

    /**
     * The real rescan service over a repository that names one title, owed reads that hold
     * what it noted, and a media manager with Rescan on file change on. Each element of `$asked`
     * is the files and types the repository was asked about and the titles queued, as JSON.
     *
     * @param \ArrayObject<int, string> $asked
     */
    private function unlistedFileRescans(\ArrayObject $asked): \App\MediaManager\UnlistedFileRescans
    {
        /** @var \ArrayObject<int, string> $question */
        $question = new \ArrayObject();
        $satellites = self::createStub(\App\MediaManager\Repositories\MediaManagerSatelliteRepository::class);
        $satellites->method('findTitlesWithUnlistedFiles')->willReturnCallback(
            static function (array $fileIds, array $types) use ($question): Result {
                $question[0] = (string) json_encode(['files' => $fileIds, 'types' => $types]);
                return Result::successWithArray([['title_path' => '/m/Movie (2020)', 'config_key' => 'radarr_main']]);
            },
        );
        $noted = new \ArrayObject();
        $owedReads = self::createStub(\App\MediaManager\Repositories\MediaManagerOwedReadRepository::class);
        $owedReads->method('noteUnlisted')->willReturnCallback(static function (array $paths) use ($noted): Result {
            $noted->exchangeArray($paths);
            return Result::success();
        });
        $owedReads->method('dueRescans')->willReturnCallback(static fn(): Result => Result::successWithArray(array_map(
            static fn(string $path): array => ['title_path' => $path, 'config_key' => 'radarr_main', 'connection_id' => 1],
            $noted->getArrayCopy(),
        )));
        $owedReads->method('markAsked')->willReturn(Result::success());
        $connections = self::createStub(\App\Connections\Registry\ConnectionRegistry::class);
        $connections->method('getConnection')->willReturn(new \App\Connections\Registry\Connection('radarr_main', 'Radarr', 'radarr', true, 'radarr.lab', 7878, false, '', 'key', '', [], \App\Connections\Registry\ScanRequests::All));
        $request = new class ($asked, $question) implements \App\MediaManager\MediaManagerRescanRequest {
            /**
             * @param \ArrayObject<int, string> $asked
             * @param \ArrayObject<int, string> $question
             */
            public function __construct(private readonly \ArrayObject $asked, private readonly \ArrayObject $question) {}

            public function queueRescan(array $titlePaths): Result
            {
                $this->asked[] = substr($this->question[0] ?? '{}', 0, -1) . ',"titles":' . json_encode($titlePaths, JSON_UNESCAPED_SLASHES) . '}';
                return Result::success('queued');
            }

            public function firstInUse(string $titlePath): ?string
            {
                return null;
            }
        };

        $rescans = new \App\MediaManager\MediaManagerTitleRescans(MediaManagerPorts::keyed(MediaManagerPorts::servarrCommands(
            self::createStub(\App\Connections\Servarr\Updates\ServarrProcessor::class),
            self::createStub(\App\Connections\Servarr\Updates\ServarrCommandProcessor::class),
            self::createStub(\App\Connections\Servarr\Updates\ServarrFileRenameProcessor::class),
        )));

        return new \App\MediaManager\UnlistedFileRescans(
            $satellites,
            $owedReads,
            $connections,
            $rescans,
            $request,
            new ResultHandler($this->logger),
            $this->logger,
        );
    }

    /**
     *  THE LIBRARY-SCAN CONTRACT, asserted as one statement.
     *
     * docs/LIBRARY_SCAN_CONTRACT.md: a plain `system-library-scan` that discovers nothing
     * new must do nothing. The per-provider cases above each pin their own half of that;
     * this one pins the whole of it in a single scan, and exists because the rule has been
     * re-broken repeatedly. Each time turning a 1-minute scan into a ~50-minute one while
     * still reporting perfectly correct results, which is precisely why no other test
     * catches it. A regression here is a performance bug wearing a green suite.
     *
     * Deliberately asserted as "no provider is contacted AT ALL" rather than "the scope
     * passed is empty": walking a library-sized set of titles to conclude there is nothing
     * to do is the exact failure this forbids, and it satisfies an empty-scope assertion.
     *
     * The media manager owed read pass (`syncOwedTitles`) is the one deliberate exception and
     * is left unconstrained here. {@see testWaveTwoAlwaysRunsTheOwedReadPass} owns it. It reads
     * the titles a previous scan changed and its media manager has not answered for, so it is
     * scoped to that debt, not to the library.
     */
    public function testAPlainScanThatDiscoveredNothingContactsNoSatelliteAtAll(): void
    {
        $this->servarrSyncService->expects(self::never())->method('syncChangedTitles');
        $this->plexSyncService->expects(self::never())->method('syncScopedForPaths');
        $this->jellyfinSyncService->expects(self::never())->method('syncScopedForPaths');

        $this->runEnrichment(
            new ScanGates(
                populateServarr: true,
                populatePlex: true,
            ),
            rawDirs: ['/raw'],
            cleanupDirs: ['/cleanup'],
            // The whole point: the scan ran, and its changed-title ledger is empty.
            state: new ScanState(),
        );
    }

    public function testForcePlexStillCoversTheWholeScannedScope(): void
    {
        $this->plexSyncService->expects(self::once())->method('syncScopedForPaths')
            ->with(['/raw'], true, false, false)->willReturn([]);

        $this->runEnrichment(
            new ScanGates(forcedMediaServers: ['plex']),
            rawDirs: ['/raw'],
            cleanupDirs: [],
            state: new ScanState(),
        );
    }

    public function testAnEmptyLedgerFinishesEveryPlannedServerPhase(): void
    {
        $gates = new ScanGates(populatePlex: true);
        $registry = StubConnectionRegistry::allScanProviders()->providers();
        $progress = self::buildScanProgressReporterFactory($registry)->create(
            $gates,
            new \App\Library\Scanner\NullScanProgressListener(),
        );
        $this->plexSyncService->expects(self::never())->method('syncScopedForPaths');
        $this->jellyfinSyncService->expects(self::never())->method('syncScopedForPaths');

        $this->runEnrichment($gates, ['/raw'], ['/cleanup'], state: new ScanState(), progress: $progress);

        // Plex, Jellyfin, Emby and the merge.
        self::assertCount(4, $progress->snapshot()->stages);
        foreach ($progress->snapshot()->stages as $stage) {
            self::assertSame(StageState::Skipped, $stage->state, $stage->key);
        }
    }

    /** Skipping an unavailable manager does not skip a later connected manager. */
    public function testAQuickPassReachesLidarrAfterDisconnectedManagers(): void
    {
        $this->servarrSyncService->expects(self::once())->method('syncChangedTitles')
            ->with(['/changed'], self::anything(), self::anything(), 'lidarr')->willReturn(new MediaManagerSyncStats());
        $this->servarrSyncService->expects(self::once())->method('syncOwedTitles')
            ->with(self::anything(), self::anything(), 'lidarr')->willReturn(new MediaManagerSyncStats());
        $this->servarrSyncService->expects(self::never())->method('syncForceForDirectories');

        $this->runEnrichment(
            new ScanGates(populateServarr: true),
            ['/raw'],
            ['/cleanup'],
            state: $this->stateWithChangedTitles(['/changed']),
            registry: $this->registryWithTypes(['lidarr']),
            coversEveryLibrary: true,
        );
    }

    // Media managers the scanned folders are not assigned to

    /**
     * A scan of a movie folder asks Radarr and leaves out the managers its library path is not
     * assigned to, with their owed reads and their checklist rows. Job 15 sat on Lidarr's owed
     * reads of 14 music titles behind a one-movie scan.
     */
    public function testAScopedScanLeavesOutTheManagersItsFoldersAreNotAssignedTo(): void
    {
        $asked = [];
        $record = function (?string $type) use (&$asked): MediaManagerSyncStats {
            $asked[] = $type;

            return new MediaManagerSyncStats();
        };
        $this->servarrSyncService->method('syncChangedTitles')->willReturnCallback(
            static fn(array $paths, mixed $progress, mixed $merge, ?string $type): MediaManagerSyncStats => $record($type),
        );
        $this->servarrSyncService->method('syncOwedTitles')->willReturnCallback(
            static fn(mixed $progress, mixed $merge, ?string $type): MediaManagerSyncStats => $record($type),
        );
        $coverage = $this->createMock(\App\MediaManager\MediaManagerScanCoverage::class);
        $coverage->expects(self::once())->method('typesLeftOut')
            ->with(['radarr', 'sonarr', 'lidarr'], ['/movies/Street Fighter (2026)'])
            ->willReturn(['sonarr', 'lidarr']);
        $gates = new ScanGates(populateServarr: true);
        $registry = $this->registryWithTypes(['sonarr', 'radarr', 'lidarr']);
        $progress = self::buildScanProgressReporterFactory($registry)->create($gates, new \App\Library\Scanner\NullScanProgressListener());

        $this->runEnrichment(
            $gates,
            ['/movies/Street Fighter (2026)'],
            [],
            state: $this->stateWithChangedTitles(['/movies/Street Fighter (2026)']),
            registry: $registry,
            progress: $progress,
            mediaManagerScanCoverage: $coverage,
        );

        self::assertSame(['radarr', 'radarr'], $asked);
        self::assertFalse($progress->plan()->includes(ScanPhase::forType('lidarr') ?? ScanPhase::merge()));
        self::assertSame(
            ['radarr', ScanPhase::merge()->value],
            array_map(static fn($stage): string => $stage->key, $progress->snapshot()->stages),
        );
    }

    /**
     * The decision reads every spelling of the scope and the titles the scan changed, because a
     * folder behind a link is read by its resolved path and its titles by their own.
     */
    public function testTheDecisionReadsEachSpellingOfTheScopeAndTheChangedTitles(): void
    {
        $this->servarrSyncService->method('syncChangedTitles')->willReturn(new MediaManagerSyncStats());
        $this->servarrSyncService->method('syncOwedTitles')->willReturn(new MediaManagerSyncStats());
        $coverage = $this->createMock(\App\MediaManager\MediaManagerScanCoverage::class);
        $coverage->expects(self::once())->method('typesLeftOut')
            ->with(['radarr'], ['/links/Movies', '/media/Movies', '/media/Movies/A (2020)'])->willReturn([]);

        $this->runEnrichment(
            new ScanGates(populateServarr: true),
            ['/links/Movies'],
            ['/media/Movies'],
            state: $this->stateWithChangedTitles(['/media/Movies/A (2020)']),
            registry: $this->registryWithTypes(['radarr']),
            mediaManagerScanCoverage: $coverage,
        );
    }

    /**
     * A forced scan whose folders no library path assigns warns once, because the pass that
     * would have said so does not run. A plain scan, one that keeps a manager, one of every
     * library, and one with no media manager set up warn of nothing.
     *
     * @param list<string> $types
     * @param list<string> $leftOut
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('nothingAssignedScans')]
    public function testOnlyAForcedScanThatLeavesEveryManagerOutWarns(ScanGates $gates, array $types, array $leftOut, bool $every, bool $warns): void
    {
        $this->servarrSyncService->method('syncChangedTitles')->willReturn(new MediaManagerSyncStats());
        $this->servarrSyncService->method('syncOwedTitles')->willReturn(new MediaManagerSyncStats());
        $this->servarrSyncService->method('syncForceForDirectories')->willReturn(new MediaManagerSyncStats());
        $coverage = $this->createMock(\App\MediaManager\MediaManagerScanCoverage::class);
        $coverage->method('typesLeftOut')->willReturn($leftOut);
        $coverage->expects($warns ? self::once() : self::never())->method('warnNothingAssigned')->with(['/media/Home', '/media/Home/A']);

        $this->runEnrichment(
            $gates,
            ['/media/Home'],
            [],
            state: $this->stateWithChangedTitles(['/media/Home/A']),
            registry: $this->registryWithTypes($types),
            coversEveryLibrary: $every,
            mediaManagerScanCoverage: $coverage,
        );
    }

    /** @return iterable<string, array{ScanGates, list<string>, list<string>, bool, bool}> */
    public static function nothingAssignedScans(): iterable
    {
        yield 'Scan & Update' => [ScanGates::scanAndUpdate(), ['radarr', 'sonarr'], ['radarr', 'sonarr'], false, true];
        yield 'Get Latest from Media Managers' => [ScanGates::forcePopulateServarr(), ['radarr'], ['radarr'], false, true];
        yield 'one manager is kept' => [ScanGates::forcePopulateServarr(), ['radarr', 'sonarr'], ['sonarr'], false, false];
        yield 'a plain scan' => [new ScanGates(populateServarr: true), ['radarr'], ['radarr'], false, false];
        yield 'every library' => [ScanGates::forcePopulateServarr(), ['radarr'], ['radarr'], true, false];
        yield 'no media manager' => [ScanGates::forcePopulateServarr(), ['plex'], [], false, false];
    }

    /** The lanes come from the narrowed plan, so a left-out manager gets no lane. */
    public function testALeftOutManagerGetsNoLane(): void
    {
        $this->servarrSyncService->method('syncChangedTitles')->willReturn(new MediaManagerSyncStats());
        $this->servarrSyncService->method('syncOwedTitles')->willReturn(new MediaManagerSyncStats());
        $coverage = self::createConfiguredStub(\App\MediaManager\MediaManagerScanCoverage::class, ['typesLeftOut' => ['lidarr']]);
        $lidarr = ScanPhase::forType('lidarr');

        $this->runEnrichment(
            new ScanGates(populateServarr: true, populatePlex: true),
            ['/movies'],
            [],
            state: $this->stateWithChangedTitles(['/movies/A (2020)']),
            mediaManagerScanCoverage: $coverage,
            plannedPhasesCheck: static fn(array $phases): bool => !in_array($lidarr, $phases, true)
                && in_array(ScanPhase::forType('radarr'), $phases, true),
        );
    }

    /** A scan of every library asks every manager, as a whole-library Scan & Update did before. */
    public function testAScanOfEveryLibraryKeepsEveryManager(): void
    {
        $this->servarrSyncService->expects(self::exactly(3))->method('syncForceForDirectories')->willReturn(new MediaManagerSyncStats());
        $coverage = $this->createMock(\App\MediaManager\MediaManagerScanCoverage::class);
        $coverage->expects(self::never())->method('typesLeftOut');

        $this->runEnrichment(
            new ScanGates(forcePopulateServarr: true),
            ['/media'],
            [],
            registry: $this->registryWithTypes(['sonarr', 'radarr', 'lidarr']),
            coversEveryLibrary: true,
            mediaManagerScanCoverage: $coverage,
        );
    }

    /** A plain scan that changed nothing and owes no read sends no root folder request. */
    public function testAScanWithNothingToReadAsksNoManagerForItsRootFolders(): void
    {
        $this->servarrSyncService->method('syncOwedTitles')->willReturn(new MediaManagerSyncStats());
        $this->servarrSyncService->method('countOwedTitles')->willReturn(0);
        $coverage = $this->createMock(\App\MediaManager\MediaManagerScanCoverage::class);
        $coverage->expects(self::never())->method('typesLeftOut');

        $this->runEnrichment(
            new ScanGates(populateServarr: true),
            ['/movies'],
            [],
            state: new ScanState(),
            registry: $this->registryWithTypes(['sonarr', 'radarr', 'lidarr']),
            mediaManagerScanCoverage: $coverage,
        );
    }

    /** A manager with owed reads is asked about even when the scan changed nothing, and a scoped Scan & Update always is. */
    public function testOwedReadsAndAScopedForcePassAskAboutTheManagers(): void
    {
        $this->servarrSyncService->method('syncOwedTitles')->willReturn(new MediaManagerSyncStats());
        $this->servarrSyncService->method('countOwedTitles')->willReturnCallback(static fn(string $type): int => $type === 'lidarr' ? 14 : 0);
        $owed = $this->createMock(\App\MediaManager\MediaManagerScanCoverage::class);
        $owed->expects(self::once())->method('typesLeftOut')->with(['lidarr'], ['/movies'])->willReturn(['lidarr']);
        $this->runEnrichment(
            new ScanGates(populateServarr: true),
            ['/movies'],
            [],
            state: new ScanState(),
            registry: $this->registryWithTypes(['sonarr', 'radarr', 'lidarr']),
            mediaManagerScanCoverage: $owed,
        );

        $this->servarrSyncService->expects(self::once())->method('syncForceForDirectories')
            ->with(['/movies'], self::anything(), self::anything(), self::anything(), self::anything(), 'radarr')
            ->willReturn(new MediaManagerSyncStats());
        $forced = $this->createMock(\App\MediaManager\MediaManagerScanCoverage::class);
        $forced->expects(self::once())->method('typesLeftOut')->with(['radarr', 'sonarr', 'lidarr'], ['/movies'])->willReturn(['sonarr', 'lidarr']);
        $this->runEnrichment(
            new ScanGates(forcePopulateServarr: true),
            ['/movies'],
            [],
            state: new ScanState(),
            registry: $this->registryWithTypes(['sonarr', 'radarr', 'lidarr']),
            mediaManagerScanCoverage: $forced,
        );
    }

    /** A Scan & Update syncs the tags of the apps it synced, and a manager it left out is not one of them. */
    public function testAScopedScanAndUpdateStartsNoTagSyncOfAnAppItLeftOut(): void
    {
        $this->servarrSyncService->method('syncForceForDirectories')->willReturn($this->servarrStats());
        $this->plexSyncService->method('syncScopedForPaths')->willReturn([]);
        $this->titlePathResolver->method('getTitlePath')->willReturn('/movies/A (2020)');
        $trigger = $this->createMock(\App\Library\TitleTags\Sync\TagSyncTrigger::class);
        $trigger->expects(self::once())->method('afterAppSync')
            ->with(['radarr', 'plex'])
            ->willReturn(Result::successWithArray([1]));

        $this->runEnrichment(
            ScanGates::scanAndUpdate(),
            ['/movies/A (2020)'],
            ['/movies/A (2020)'],
            tagSyncTrigger: $trigger,
            mediaManagerScanCoverage: self::createConfiguredStub(\App\MediaManager\MediaManagerScanCoverage::class, ['typesLeftOut' => ['sonarr', 'lidarr']]),
            mediaServerScanCoverage: self::createConfiguredStub(\App\MediaServer\MediaServerScanCoverage::class, ['typesLeftOut' => ['jellyfin', 'emby']]),
        );
    }

    // Media servers no scanned folder's library path names

    /**
     * A scan of a movie folder whose library path names Plex runs no phase of the other media
     * servers, reads none of their due rows, records no miss of theirs, and shows no row of them.
     */
    public function testAScopedScanLeavesOutTheServersItsFoldersDoNotName(): void
    {
        $asked = [];
        $sync = self::createStub(\App\MediaServer\Sync\MediaServerSync::class);
        $sync->method('syncForScan')->willReturnCallback(static function (MediaServerService $service) use (&$asked): array {
            $asked[] = $service->value;

            return [];
        });
        $coverage = $this->createMock(\App\MediaServer\MediaServerScanCoverage::class);
        $coverage->expects(self::once())->method('typesLeftOut')
            ->with(['plex', 'jellyfin', 'emby'], ['/movies/A (2020)'])
            ->willReturn(['jellyfin', 'emby']);
        $pending = $this->createMock(\App\MediaServer\Sync\MediaServerOwedReads::class);
        $pending->expects(self::once())->method('dueForScan')
            ->with(self::isInstanceOf(ScanFence::class), [MediaServerService::from('jellyfin'), MediaServerService::from('emby')])
            ->willReturn(\App\MediaServer\Sync\MediaServerOwedReadBatch::empty());
        $pending->method('openScan')->willReturn(new \App\MediaServer\Sync\MediaServerScanFill([], served: [
            1 => ['key' => 'plex_main', 'type' => 'plex', 'libraries' => [3 => 'library_key']],
            2 => ['key' => 'emby_main', 'type' => 'emby', 'libraries' => [4 => 'library_key']],
        ]));
        $kept = static fn(\App\MediaServer\Sync\MediaServerScanFill $fill): bool => array_keys($fill->kept) === [2];
        $pending->expects(self::once())->method('recordMisses')->with([7], [MediaServerService::from('plex')], false, self::callback($kept))->willReturn(0);
        $pending->expects(self::once())->method('closeScan')->with(self::callback($kept), [7]);
        $registry = $this->registryWithTypes(['plex', 'jellyfin', 'emby']);
        $gates = new ScanGates(reconcileFiles: true, populatePlex: true);
        $progress = self::buildScanProgressReporterFactory($registry)->create($gates, new \App\Library\Scanner\NullScanProgressListener());
        $state = $this->stateWithChangedTitles(['/movies/A (2020)']);
        $state->queueLiveInsert(7);

        $this->runEnrichment(
            $gates,
            ['/movies/A (2020)'],
            [],
            state: $state,
            registry: $registry,
            progress: $progress,
            owedReads: $pending,
            mediaServerSync: $sync,
            mediaServerScanCoverage: $coverage,
        );

        self::assertSame(['plex'], $asked);
        self::assertSame(['jellyfin', 'emby'], array_map(static fn(ScanPhase $phase): string => $phase->value, $state->stats()->getPhasesLeftOut()));
        self::assertSame(
            ['reconcile', 'companions', 'plex', 'unlisted', 'merge'],
            array_map(static fn($stage): string => $stage->key, $progress->snapshot()->stages),
        );
    }

    /** A left-out server gets no lane. */
    public function testALeftOutServerGetsNoLane(): void
    {
        $plex = ScanPhase::forType('plex');
        $emby = ScanPhase::forType('emby');

        $this->runEnrichment(
            new ScanGates(populatePlex: true),
            ['/movies'],
            [],
            state: $this->stateWithChangedTitles(['/movies/A (2020)']),
            plannedPhasesCheck: static fn(array $phases): bool => !in_array($emby, $phases, true) && in_array($plex, $phases, true),
            mediaServerScanCoverage: self::createConfiguredStub(\App\MediaServer\MediaServerScanCoverage::class, ['typesLeftOut' => ['emby']]),
        );
    }

    /** A scan of every library and one with no folder ask every media server, as before. */
    public function testAScanOfEveryLibraryOrOfNoFolderKeepsEveryServer(): void
    {
        $coverage = $this->createMock(\App\MediaServer\MediaServerScanCoverage::class);
        $coverage->expects(self::never())->method('typesLeftOut');
        $registry = $this->registryWithTypes(['plex', 'jellyfin', 'emby']);
        $gates = new ScanGates(populatePlex: true);
        foreach ([[['/media'], true], [[], false]] as [$folders, $every]) {
            $progress = self::buildScanProgressReporterFactory($registry)->create($gates, new \App\Library\Scanner\NullScanProgressListener());
            $this->runEnrichment($gates, $folders, [], state: new ScanState(), registry: $registry, progress: $progress, coversEveryLibrary: $every, mediaServerScanCoverage: $coverage);

            self::assertSame(
                ['plex', 'jellyfin', 'emby', 'merge'],
                array_map(static fn($stage): string => $stage->key, $progress->snapshot()->stages),
            );
        }
    }

    /** A force pass merges the title owning a season scope as well as titles beneath that scope. */
    public function testAForcePassIncludesTheResolvedParentTitleInItsMerge(): void
    {
        $identities = $this->createMock(\App\Library\Identity\MediaIdentityRepository::class);
        $identities->expects(self::once())->method('findTitleIdentitiesByPaths')
            ->with(['/changed', '/show'])->willReturn(Result::successWithArray([['id' => 7]]));
        $identities->expects(self::once())->method('findTitleIdsUnderPaths')
            ->with(['/show/Season 1'])->willReturn(Result::successWithArray([8]));
        $this->titlePathResolver->method('getTitlePath')->willReturn('/show');
        $this->mergeService->expects(self::once())->method('mergeTitles')->with([7, 8])->willReturn(Result::successWithInt(0));

        $this->runEnrichment(
            new ScanGates(forcedMediaServers: ['plex']),
            ['/show/Season 1'],
            [],
            state: $this->stateWithChangedTitles(['/changed']),
            identityRepository: $identities,
        );
    }

    /**
     * An owed read pass finishes the quick phase even when no title changed on disk: done, or done
     * with errors when a title it read failed.
     */
    #[DataProvider('recoveryOutcomes')]
    public function testAQuickRecoveryFinishesItsStepForUnchangedOrFailedTitles(bool $failed): void
    {
        $stats = new MediaManagerSyncStats();
        if ($failed) {
            $stats->incrementFailed();
        } else {
            $stats->recordSyncedTitle(1, false);
        }
        $this->servarrSyncService->method('syncOwedTitles')->willReturn($stats);
        $gates = new ScanGates(populateServarr: true);
        $registry = $this->registryWithTypes(['lidarr']);
        $progress = self::buildScanProgressReporterFactory($registry)->create(
            $gates,
            new \App\Library\Scanner\NullScanProgressListener(),
        );

        $this->runEnrichment($gates, ['/raw'], [], state: new ScanState(), registry: $registry, progress: $progress);

        // Lidarr and the merge.
        self::assertCount(2, $progress->snapshot()->stages);
        self::assertSame($failed ? StageState::Partial : StageState::Done, $progress->snapshot()->stages[0]->state);
    }

    /** @return iterable<string, array{bool}> */
    public static function recoveryOutcomes(): iterable
    {
        yield 'unchanged title' => [false];
        yield 'failed title' => [true];
    }

    /** Missing paths in a populated chunk do not hide later titles that gained media info. */
    public function testAnUnresolvedPopulatedFileDoesNotStopTheChangedTitleLedger(): void
    {
        $state = new ScanState();
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([41, 42]);
        $this->mediainfoService->method('populateForMediaFileIds')->willReturnCallback(static function (array $ids, callable $onFile): array {
            $onFile(41, 'after');
            $onFile(42, 'after');
            return ['processed' => 2, 'skipped' => 0, 'refreshed' => 2, 'failed' => 0, 'gone' => 0];
        });
        $this->mediaFileRepository->method('findFilePathsByIds')->willReturn(Result::successWithArray([42 => '/show/file.mkv']));
        $this->scanTitlePathCache->method('resolve')->willReturn('/show');
        $this->servarrSyncService->expects(self::once())->method('syncChangedTitles')
            ->with(['/show'])->willReturn(new MediaManagerSyncStats());
        $this->servarrSyncService->expects(self::never())->method('syncForceForDirectories');

        $this->runEnrichment(
            new ScanGates(populateMediaInfo: true, populateServarr: true),
            ['/raw'],
            ['/cleanup'],
            state: $state,
            registry: $this->registryWithTypes(['lidarr']),
            coversEveryLibrary: true,
        );

        self::assertSame(['/show'], $state->getChangedTitlePaths());
    }

    public function testForcePlexSkippedWhenScopeIsEmpty(): void
    {
        $this->plexSyncService->expects(self::never())->method('syncScopedForPaths');

        $this->runEnrichment(new ScanGates(forcedMediaServers: ['plex']), rawDirs: [], cleanupDirs: []);
    }

    public function testPlexFailureIsSwallowedAndLoggedNotThrown(): void
    {
        $this->plexSyncService->method('syncScopedForPaths')
            ->willThrowException(new \RuntimeException('plex down'));
        $this->logger->expects(self::atLeastOnce())->method('warning');

        // Must not throw. The scan survives a Plex hiccup.
        $this->runEnrichment(new ScanGates(forcedMediaServers: ['plex']), rawDirs: ['/raw'], cleanupDirs: []);
        $this->addToAssertionCount(1);
    }

    public function testPlainScanRunsEachFamilyServiceUnderItsOwnScopedPass(): void
    {
        // A plain scan syncs every CONNECTED media server, one bracket each, all
        // scoped to the changed-title ledger with the watermark respected.
        $this->plexSyncService->expects(self::once())->method('syncScopedForPaths')
            ->with(['/title/changed'], false, false, true)->willReturn([]);
        $familyCalls = [];
        $this->jellyfinSyncService->expects(self::exactly(2))->method('syncScopedForPaths')
            ->willReturnCallback(function (MediaServerService $service, array $paths, bool $sweep, bool $respectWatermark) use (&$familyCalls): array {
                $familyCalls[] = [$service, $paths, $sweep, $respectWatermark];
                return [];
            });

        $this->runEnrichment(
            new ScanGates(populatePlex: true),
            rawDirs: ['/raw'],
            cleanupDirs: [],
            state: $this->stateWithChangedTitles(['/title/changed']),
            coversEveryLibrary: true,
        );

        self::assertSame([
            [MediaServerService::from('jellyfin'), ['/title/changed'], false, true],
            [MediaServerService::from('emby'), ['/title/changed'], false, true],
        ], $familyCalls);
    }

    public function testDisconnectedProviderGetsNoBracketAndNoServiceCall(): void
    {
        // The new contract: a provider with no usable connection is dropped from the
        // runtime plan, so the runner must neither open its progress bracket nor
        // touch its sync service. Not even for the "nothing changed" placeholder.
        $this->plexSyncService->expects(self::once())->method('syncScopedForPaths')->willReturn([]);
        $this->jellyfinSyncService->expects(self::never())->method('syncScopedForPaths');

        $listener = new RecordingScanProgressListener();
        $this->runEnrichment(
            new ScanGates(populatePlex: true),
            rawDirs: ['/raw'],
            cleanupDirs: [],
            listener: $listener,
            state: $this->stateWithChangedTitles(['/title/changed']),
            registry: $this->registryWithTypes(['plex']),
        );

        self::assertSame([ScanPhases::of('plex'), ScanPhase::merge()], $listener->distinctPhasesInOrder());
    }

    public function testNoConnectedProvidersMeansNoMediaServerBracketsAtAll(): void
    {
        // A fresh install (no connections at all): the enrichment must be silent.
        // No phantom "Updating Plex data" step for a server that does not exist.
        $this->plexSyncService->expects(self::never())->method('syncScopedForPaths');
        $this->jellyfinSyncService->expects(self::never())->method('syncScopedForPaths');
        $this->servarrSyncService->expects(self::never())->method('syncChangedTitles');

        $listener = new RecordingScanProgressListener();
        $this->runEnrichment(
            new ScanGates(populateServarr: true, populatePlex: true),
            rawDirs: ['/raw'],
            cleanupDirs: [],
            listener: $listener,
            state: $this->stateWithChangedTitles(['/title/changed']),
            registry: $this->registryWithTypes([]),
        );

        self::assertSame([], $listener->distinctPhasesInOrder());
    }

    /** @param list<string> $types */
    private function registryWithTypes(array $types): \App\Config\Registry\ProviderAvailability
    {
        return StubConnectionRegistry::withTypes(...$types)->providers();
    }

    // Wave 2 per shape

    /**
     * A quick lane snapshotted its scope at spawn, so titles the media-info phase
     * entered afterwards have been enriched by nothing at all. Wave 2 owns them.
     */
    public function testWaveTwoOnAQuickShapeCoversTheDeferredAlbumsAndTheLedgerGrowth(): void
    {
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([]);
        $this->plexSyncService->method('syncScopedForPaths')->willReturn([]);

        $seen = [];
        $this->servarrSyncService->method('syncChangedTitles')
            ->willReturnCallback(function (array $paths, mixed $progress, mixed $merge, ?string $type) use (&$seen): MediaManagerSyncStats {
                $seen[] = [$type, $paths];
                return $this->servarrStats();
            });
        $this->servarrSyncService->expects(self::never())->method('syncForceForDirectories');
        $this->servarrSyncService->method('syncOwedTitles')->willReturn($this->servarrStats());

        $this->runEnrichment(
            ScanGates::scan(),
            rawDirs: ['/lib'],
            cleanupDirs: ['/lib'],
            state: $this->stateWithChangedTitles(['/lib/lane/covered', '/lib/grown/after/spawn']),
            parallelPlan: \App\Library\Scanner\Parallel\ParallelEnrichmentPlan::parallel(
                ['/lib/lane/covered'],
                ['/lib/Deferred Album'],
                [11],
                [ScanPhases::lane('radarr')],
            ),
        );

        $scope = ['/lib/Deferred Album', '/lib/grown/after/spawn'];
        self::assertSame([['radarr', $scope], ['sonarr', $scope], ['lidarr', $scope]], $seen);
    }

    /**
     *  A force lane's scope is the scan's directories, which already contain anything
     * the ledger could have grown by, and Sonarr/Radarr read nothing media info writes.
     * Re-running the growth would be a second whole-library pass for no new data.
     */
    public function testWaveTwoOnAForceShapeCoversOnlyTheDeferredAlbums(): void
    {
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([]);
        $this->plexSyncService->method('syncScopedForPaths')->willReturn([]);
        $this->titlePathResolver->method('getTitlePath')->willReturn('/lib');

        $seen = [];
        $this->servarrSyncService->method('syncForceForDirectories')
            ->willReturnCallback(function (array $paths) use (&$seen): MediaManagerSyncStats {
                $seen[] = $paths;
                return $this->servarrStats();
            });
        $this->servarrSyncService->expects(self::never())->method('syncChangedTitles');
        $this->servarrSyncService->method('syncOwedTitles')->willReturn($this->servarrStats());

        $this->runEnrichment(
            ScanGates::scanAndUpdate(),
            rawDirs: ['/lib'],
            cleanupDirs: ['/lib'],
            state: $this->stateWithChangedTitles(['/lib/lane/covered', '/lib/grown/after/spawn']),
            parallelPlan: \App\Library\Scanner\Parallel\ParallelEnrichmentPlan::parallel(
                ['/lib/lane/covered'],
                ['/lib/Deferred Album'],
                [11],
                [ScanPhases::lane('radarr')],
                servarrForce: true,
                mediaServerForce: true,
            ),
        );

        self::assertSame([['/lib/Deferred Album']], $seen);
    }

    /**
     * Wave 2's sync of the albums wave 1 held back is told which albums they are and which
     * connections wave 1's lane read in full, so the two waves count as one full sync. A lane that
     * did not end well read none in full.
     *
     * @param list<int> $fullSyncs
     */
    #[DataProvider('fullLanes')]
    public function testWaveTwoIsToldWhatWaveOneReadInFull(int $exitCode, array $fullSyncs): void
    {
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([]);
        $this->plexSyncService->method('syncScopedForPaths')->willReturn([]);
        $this->titlePathResolver->method('getTitlePath')->willReturn('/lib');
        $given = [];
        $this->servarrSyncService->method('syncForceForDirectories')
            ->willReturnCallback(function (array $paths, bool $bulk, mixed $progress, array $skip, mixed $merge, ?string $type, ?\App\MediaManager\HeldBackAlbums $heldBack) use (&$given): MediaManagerSyncStats {
                $given[(string) $type] = $heldBack?->toSaved();

                return $this->servarrStats();
            });
        $this->servarrSyncService->method('syncOwedTitles')->willReturn($this->servarrStats());

        $this->runEnrichment(
            ScanGates::scanAndUpdate(),
            rawDirs: ['/lib'],
            cleanupDirs: ['/lib'],
            state: $this->stateWithChangedTitles(['/lib/Deferred Album']),
            parallelPlan: \App\Library\Scanner\Parallel\ParallelEnrichmentPlan::parallel(
                [],
                ['/lib/Deferred Album'],
                [11],
                [ScanPhases::lane('lidarr')],
                servarrForce: true,
                mediaServerForce: true,
            ),
            laneSupervisor: $this->laneSupervisorThatWrote('lidarr', merge: [], fullSyncs: [3], exitCode: $exitCode),
        );

        self::assertSame(['lidarr' => ['titleIds' => [11], 'fullSyncs' => $fullSyncs]], $given);
    }

    /** @return iterable<string, array{int, list<int>}> */
    public static function fullLanes(): iterable
    {
        yield 'the lane ended well' => [0, [3]];
        yield 'the lane failed' => [1, []];
    }

    /**
     * The owed read pass is unscoped by kind, so it belongs to wave 2 in EITHER shape:
     * a probe row is a permanent verdict and one concluded before media info ran would
     * be wrong for every deferred album it touched.
     */
    public function testWaveTwoAlwaysRunsTheOwedReadPass(): void
    {
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([]);
        $this->plexSyncService->method('syncScopedForPaths')->willReturn([]);
        $this->titlePathResolver->method('getTitlePath')->willReturn('/lib');
        $this->servarrSyncService->method('syncForceForDirectories')->willReturn($this->servarrStats());

        $this->servarrSyncService->expects(self::exactly(3))
            ->method('syncOwedTitles')
            ->willReturn($this->servarrStats());

        $this->runEnrichment(
            ScanGates::scanAndUpdate(),
            rawDirs: ['/lib'],
            cleanupDirs: ['/lib'],
            state: $this->stateWithChangedTitles(['/lane/covered']),
            parallelPlan: \App\Library\Scanner\Parallel\ParallelEnrichmentPlan::parallel(
                ['/lane/covered'],
                ['/music/Deferred Album'],
                [11],
                [ScanPhases::lane('radarr')],
                servarrForce: true,
                mediaServerForce: true,
            ),
        );
    }

    /**
     * A wave-2 pass with nothing to do leaves a media manager's row as the lane left it. On
     * production the pass that came before the owed reads reported 0 of 0 after each lane, and
     * the rows ended the scan reading 0 / 2,200, 0 / 7,200 and 0 / 4,600.
     */
    public function testAnEmptyOwedReadPassLeavesTheMediaManagersCount(): void
    {
        $progress = $this->runWaveTwoLidarrPasses(sweepTitles: 0);

        self::assertSame([10, 10], $this->stageCounts($progress, ScanPhases::of('lidarr')));
    }

    /**
     * An owed read pass with titles counts its own, never adding them to an earlier pass's, and
     * the finished row counts its first pass and names each pass with its count in its note.
     */
    public function testAnOwedReadPassCountsItsOwnTitles(): void
    {
        $progress = $this->runWaveTwoLidarrPasses(sweepTitles: 2);

        self::assertSame([10, 10], $this->stageCounts($progress, ScanPhases::of('lidarr')));
        self::assertStringStartsWith('Lidarr read 10 ', $this->stageOf($progress, ScanPhases::of('lidarr'))->note);
        self::assertStringEndsWith(', then 2 titles not yet answered.', $this->stageOf($progress, ScanPhases::of('lidarr'))->note);
    }

    /**
     * The media-server walks of wave 2 are passes of their own, the music sections and then
     * the growth, each named on the server's row while it runs.
     */
    public function testEachWaveTwoMediaServerWalkIsANamedPass(): void
    {
        $progress = $this->reporterFor(ScanGates::scan());
        $notes = [];
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([]);
        $this->servarrSyncService->method('syncChangedTitles')->willReturn($this->servarrStats());
        $this->servarrSyncService->method('syncOwedTitles')->willReturn($this->servarrStats());
        $this->plexSyncService->method('syncScopedForPaths')->willReturnCallback(
            function (array $scopePaths, bool $sweep, bool $checkFiles, bool $respectWatermark, WorkProgressListener $listener) use ($progress, &$notes): array {
                $listener->advance(0, 1, 'TV');
                $notes[] = $this->stageOf($progress, ScanPhases::of('plex'))->note;
                $listener->advance(1, 1);
                return [];
            },
        );

        $this->runEnrichment(
            ScanGates::scan(),
            rawDirs: ['/lib'],
            cleanupDirs: ['/lib'],
            state: $this->stateWithChangedTitles(['/lane/covered', '/grown/after/spawn']),
            parallelPlan: \App\Library\Scanner\Parallel\ParallelEnrichmentPlan::parallel(
                ['/lane/covered'],
                ['/music/Deferred Album'],
                [11],
                [ScanPhases::lane('plex')],
            ),
            progress: $progress,
        );

        self::assertSame(['Pass 2 of 3: music, TV', 'Pass 3 of 3: titles read during the scan, TV'], $notes);
    }

    /** A force shape whose wave 2 syncs 10 deferred albums for Lidarr, then runs each owed read pass. */
    private function runWaveTwoLidarrPasses(int $sweepTitles): ScanProgressReporter
    {
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([]);
        $this->plexSyncService->method('syncScopedForPaths')->willReturn([]);
        $this->titlePathResolver->method('getTitlePath')->willReturn('/lib');
        $this->servarrSyncService->method('syncForceForDirectories')->willReturnCallback(
            function (array $paths, bool $bulk, WorkProgressListener $progress): MediaManagerSyncStats {
                $progress->advance(0, 10);
                $progress->advance(10, 10);
                return $this->servarrStats();
            },
        );
        $this->servarrSyncService->method('syncOwedTitles')->willReturnCallback(
            function (WorkProgressListener $progress, mixed $merge, string $type) use ($sweepTitles): MediaManagerSyncStats {
                $titles = $type === 'lidarr' ? $sweepTitles : 0;
                $progress->advance(0, $titles);
                $progress->advance($titles, $titles);
                return $this->servarrStats();
            },
        );
        $progress = $this->reporterFor(ScanGates::scanAndUpdate());

        $this->runEnrichment(
            ScanGates::scanAndUpdate(),
            rawDirs: ['/lib'],
            cleanupDirs: ['/lib'],
            state: $this->stateWithChangedTitles(['/lane/covered']),
            parallelPlan: \App\Library\Scanner\Parallel\ParallelEnrichmentPlan::parallel(
                ['/lane/covered'],
                ['/music/Deferred Album'],
                [11],
                [ScanPhases::lane('lidarr')],
                servarrForce: true,
                mediaServerForce: true,
            ),
            progress: $progress,
        );

        return $progress;
    }

    /** @return array{?int, ?int} */
    private function stageCounts(ScanProgressReporter $progress, ScanPhase $phase): array
    {
        $stage = $this->stageOf($progress, $phase);

        return [$stage->done, $stage->total];
    }

    private function stageOf(ScanProgressReporter $progress, ScanPhase $phase): \App\Core\Progress\Stage
    {
        foreach ($progress->snapshot()->stages as $stage) {
            if ($stage->key === $phase->value) {
                return $stage;
            }
        }

        self::fail($phase->value . ' is not in the plan at all');
    }

    /**
     * The music sections the lane deliberately skipped are walked here, and ONLY here.
     * `MusicSectionMode::Only`. Their watermarks were left untouched by the lane, so
     * this is the pass that finally advances them.
     */
    public function testWaveTwoWalksTheHeldBackMusicSectionsWithOnlyMode(): void
    {
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([]);
        $this->titlePathResolver->method('getTitlePath')->willReturn('/lib');
        $this->servarrSyncService->method('syncForceForDirectories')->willReturn($this->servarrStats());
        $this->servarrSyncService->method('syncOwedTitles')->willReturn($this->servarrStats());

        $modes = [];
        $this->plexSyncService->method('syncScopedForPaths')->willReturnCallback(
            static function (
                array $scopePaths,
                bool $sweep,
                bool $checkFiles,
                bool $respectWatermark,
                mixed $progress,
                \App\MediaServer\MusicSectionMode $musicSections,
            ) use (&$modes): array {
                $modes[] = $musicSections;
                return [];
            },
        );

        $this->runEnrichment(
            ScanGates::scanAndUpdate(),
            rawDirs: ['/lib'],
            cleanupDirs: ['/lib'],
            state: $this->stateWithChangedTitles(['/lane/covered']),
            parallelPlan: \App\Library\Scanner\Parallel\ParallelEnrichmentPlan::parallel(
                ['/lane/covered'],
                ['/music/Deferred Album'],
                [11],
                [ScanPhases::lane('plex')],
                servarrForce: true,
                mediaServerForce: true,
            ),
        );

        self::assertSame([\App\MediaServer\MusicSectionMode::Only], $modes);
    }

    /** No album deferred means no music pass to run. Wave 2 skips it entirely. */
    public function testWaveTwoSkipsTheMusicPassWhenNothingWasDeferred(): void
    {
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([]);
        $this->titlePathResolver->method('getTitlePath')->willReturn('/lib');
        $this->servarrSyncService->method('syncForceForDirectories')->willReturn($this->servarrStats());
        $this->servarrSyncService->method('syncOwedTitles')->willReturn($this->servarrStats());

        $this->plexSyncService->expects(self::never())->method('syncScopedForPaths');

        $this->runEnrichment(
            ScanGates::scanAndUpdate(),
            rawDirs: ['/lib'],
            cleanupDirs: ['/lib'],
            state: $this->stateWithChangedTitles(['/lane/covered']),
            parallelPlan: \App\Library\Scanner\Parallel\ParallelEnrichmentPlan::parallel(
                ['/lane/covered'],
                [],
                [],
                [ScanPhases::lane('plex')],
                servarrForce: true,
                mediaServerForce: true,
            ),
        );
    }

    /**
     *  Wave 2's two media-server passes overlap, and the second must not re-offer the
     * music sections the first just walked.
     *
     * A deferred album is in the ledger growth by construction. It owns a file in the
     * media-info queue, populating it enters its path into the ledger, and the lane's
     * snapshot never contained it. Measured on job 2 (`scan-all`, 138,000 files): both
     * passes reported `in_scope=4600`, the same 4,600 album paths twice. It cost about 5 s
     * only because the music pass had just advanced every music watermark; a single
     * failed page withholds that watermark by design, and the growth pass would then
     * have re-walked the whole music library in the same run. About 33 min of duplicate.
     */
    public function testTheLedgerGrowthPassDoesNotReWalkTheMusicSectionsWaveTwoJustWalked(): void
    {
        $modes = $this->recordPlexMusicSectionModes();

        $this->runEnrichment(
            ScanGates::scan(),
            rawDirs: ['/lib'],
            cleanupDirs: ['/lib'],
            state: $this->stateWithChangedTitles(['/lane/covered', '/grown/after/spawn']),
            parallelPlan: \App\Library\Scanner\Parallel\ParallelEnrichmentPlan::parallel(
                ['/lane/covered'],
                ['/music/Deferred Album'],
                [11],
                [ScanPhases::lane('plex')],
            ),
        );

        self::assertSame(
            [\App\MediaServer\MusicSectionMode::Only, \App\MediaServer\MusicSectionMode::Exclude],
            $modes->getArrayCopy(),
            'the growth pass must leave the just-walked music sections alone',
        );
    }

    /**
     * The exclusion above is conditional on the music pass having run. With nothing
     * deferred there is no earlier pass to defer to, so the growth pass keeps the whole
     * library. Narrowing it unconditionally would drop music sections that no pass in
     * this scan covered.
     */
    public function testTheLedgerGrowthPassStillCoversMusicWhenNoMusicPassRan(): void
    {
        $modes = $this->recordPlexMusicSectionModes();

        $this->runEnrichment(
            ScanGates::scan(),
            rawDirs: ['/lib'],
            cleanupDirs: ['/lib'],
            state: $this->stateWithChangedTitles(['/lane/covered', '/grown/after/spawn']),
            parallelPlan: \App\Library\Scanner\Parallel\ParallelEnrichmentPlan::parallel(
                ['/lane/covered'],
                [],
                [],
                [ScanPhases::lane('plex')],
            ),
        );

        self::assertSame([\App\MediaServer\MusicSectionMode::Include], $modes->getArrayCopy());
    }

    /**
     * Arm the doubles a wave-2 media-server test needs and collect the section mode of
     * every Plex pass, in call order.
     *
     * The collector is an {@see \ArrayObject} rather than a returned array because the
     * modes only arrive once {@see runEnrichment()} runs, long after this method has
     * returned. A plain array would be copied out empty.
     *
     * @return \ArrayObject<int, \App\MediaServer\MusicSectionMode>
     */
    private function recordPlexMusicSectionModes(): \ArrayObject
    {
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([]);
        $this->servarrSyncService->method('syncChangedTitles')->willReturn($this->servarrStats());
        $this->servarrSyncService->method('syncOwedTitles')->willReturn($this->servarrStats());

        /** @var \ArrayObject<int, \App\MediaServer\MusicSectionMode> $modes */
        $modes = new \ArrayObject();
        $this->plexSyncService->method('syncScopedForPaths')->willReturnCallback(
            static function (
                array $scopePaths,
                bool $sweep,
                bool $checkFiles,
                bool $respectWatermark,
                mixed $progress,
                \App\MediaServer\MusicSectionMode $musicSections,
            ) use ($modes): array {
                $modes[] = $musicSections;
                return [];
            },
        );

        return $modes;
    }

    // Durable record of the enrichment shape

    /**
     *  app.log rotates faster than a long scan runs, so a once-per-scan decision
     * logged only there is unfindable by the time anyone asks. The job log is per-job
     * and does not rotate, which is the whole point of recording it twice.
     */
    public function testTheSequentialDecisionIsRecordedInTheJobLog(): void
    {
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([]);
        $this->servarrSyncService->method('syncChangedTitles')->willReturn($this->servarrStats());
        $this->plexSyncService->method('syncScopedForPaths')->willReturn([]);

        $this->runEnrichment(ScanGates::scan(), rawDirs: ['/lib'], cleanupDirs: ['/lib']);

        $captured = $this->taskLog->flushJobLogBuffer();
        self::assertNotNull($captured);
        self::assertStringContainsString('Enrichment runs sequentially: unit test.', $captured);
        // And it carries a level, like every other line in that file. It used to be
        // written verbatim, which read as a line that had escaped the logging convention.
        self::assertMatchesRegularExpression(
            '/^\[INFO\] .+: Enrichment runs sequentially/m',
            $captured,
        );
    }

    public function testTheParallelDecisionAndItsShapesAreRecordedInTheJobLog(): void
    {
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([]);
        $this->titlePathResolver->method('getTitlePath')->willReturn('/lib');
        $this->servarrSyncService->method('syncForceForDirectories')->willReturn($this->servarrStats());
        $this->servarrSyncService->method('syncOwedTitles')->willReturn($this->servarrStats());
        $this->plexSyncService->method('syncScopedForPaths')->willReturn([]);

        $this->runEnrichment(
            ScanGates::scanAndUpdate(),
            rawDirs: ['/lib'],
            cleanupDirs: ['/lib'],
            state: $this->stateWithChangedTitles(['/lane/covered']),
            parallelPlan: \App\Library\Scanner\Parallel\ParallelEnrichmentPlan::parallel(
                ['/lane/covered'],
                ['/music/Deferred Album'],
                [11],
                [ScanPhases::lane('radarr')],
                servarrForce: true,
                mediaServerForce: true,
            ),
        );

        $captured = $this->taskLog->flushJobLogBuffer();
        self::assertNotNull($captured);
        self::assertStringContainsString('1 lane alongside media info', $captured);
        self::assertStringContainsString('(Radarr). Media managers force', $captured);
        self::assertStringContainsString('1 album held for wave 2', $captured);
    }

    /**
     *  Wave 2 calls each media-server service twice. Held-back music, then ledger
     * growth, and the services' own summaries are identical in shape, so four Plex
     * passes in a log say nothing about which is which. That ambiguity is exactly what a
     * "did wave 2 re-walk wave 1?" question runs aground on. The record names the pass,
     * and `appendJobLogLine()` puts it somewhere a `task_log_level` of `info` cannot
     * filter it away.
     */
    public function testWaveTwoMediaServerWorkIsRecordedInTheJobLog(): void
    {
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([]);
        $this->servarrSyncService->method('syncChangedTitles')->willReturn($this->servarrStats());
        $this->servarrSyncService->method('syncOwedTitles')->willReturn($this->servarrStats());

        $stats = new \App\MediaServer\Support\MediaServerSyncStats();
        $stats->incrementTitles();
        $stats->incrementFiles();
        $stats->incrementSectionsSkipped();
        $this->plexSyncService->method('syncScopedForPaths')->willReturn(['plex_music' => $stats]);

        $this->runEnrichment(
            ScanGates::scan(),
            rawDirs: ['/lib'],
            cleanupDirs: ['/lib'],
            state: $this->stateWithChangedTitles(['/lane/covered']),
            parallelPlan: \App\Library\Scanner\Parallel\ParallelEnrichmentPlan::parallel(
                ['/lane/covered'],
                ['/music/Deferred Album'],
                [11],
                [ScanPhases::lane('plex')],
            ),
        );

        $captured = $this->taskLog->flushJobLogBuffer();
        self::assertNotNull($captured);
        self::assertStringContainsString(
            'Wave 2 Plex pass over held-back music sections: plex_music titles=1 files=1 fresh=0 skipped=1.',
            $captured,
        );
    }

    /**
     * Wave 2 reads Lidarr's held albums and each media server's music in lanes of their own, side
     * by side, and keeps the books on each pass from the lanes' summaries as it does for a pass it
     * makes: the merge gets the lanes' titles, the job log names each server pass, and Lidarr's
     * owed read pass runs here after the lanes join. Sonarr and Radarr, with two titles each, stay
     * in this process.
     */
    #[\PHPUnit\Framework\Attributes\Group('process')]
    public function testWaveTwoReadsItsSizableSourcesInLanesOfTheirOwn(): void
    {
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([]);
        $synced = [];
        $this->servarrSyncService->method('syncChangedTitles')
            ->willReturnCallback(function (array $paths, mixed $progress, mixed $merge, ?string $type) use (&$synced): MediaManagerSyncStats {
                $synced[] = $type;
                return $this->servarrStats();
            });
        $this->servarrSyncService->expects(self::exactly(3))->method('syncOwedTitles')->willReturn($this->servarrStats());
        $this->plexSyncService->expects(self::never())->method('syncScopedForPaths');
        $this->jellyfinSyncService->expects(self::never())->method('syncScopedForPaths');
        $merged = [];
        $this->mergeService = $this->createMock(MetadataMergeService::class);
        $this->mergeService->method('mergeTitles')->willReturnCallback(static function (array $titleIds) use (&$merged): Result {
            array_push($merged, ...$titleIds);

            return Result::successWithArray([]);
        });
        $music = \App\MediaServer\Support\MediaServerSyncStats::fromSummary(['counts' => ['titles' => 5, 'files' => 7]]);
        $summaries = [];
        foreach (['plex' => 41, 'jellyfin' => 42, 'emby' => 43] as $server => $titleId) {
            $summaries[$server] = $this->waveTwoSummary($server, [$titleId], [
                new \App\Library\Scanner\Parallel\WaveTwoPassResult(\App\Library\Scanner\Parallel\WaveTwoPassKind::ServerMusic, serverStats: [$server . '_music' => $music]),
                new \App\Library\Scanner\Parallel\WaveTwoPassResult(\App\Library\Scanner\Parallel\WaveTwoPassKind::ServerGrowth, serverStats: []),
            ]);
        }
        $summaries['lidarr'] = $this->waveTwoSummary('lidarr', [31], [
            new \App\Library\Scanner\Parallel\WaveTwoPassResult(\App\Library\Scanner\Parallel\WaveTwoPassKind::ManagerScoped, managerStats: new MediaManagerSyncStats()),
        ]);
        $laned = [];

        $this->runEnrichment(
            ScanGates::scan(),
            rawDirs: ['/lib'],
            cleanupDirs: ['/lib'],
            state: $this->stateWithChangedTitles(['/lib/lane/covered', '/lib/grown/after/spawn']),
            parallelPlan: \App\Library\Scanner\Parallel\ParallelEnrichmentPlan::parallel(
                ['/lib/lane/covered'],
                ['/lib/Deferred Album'],
                [11],
                [ScanPhases::lane('radarr')],
            ),
            startWaveTwo: function (array $passesByLane) use ($summaries, &$laned): array {
                foreach (self::passesOf($passesByLane) as $lane => $passes) {
                    $laned[$lane] = array_map(static fn(\App\Library\Scanner\Parallel\WaveTwoPass $pass): string => $pass->kind->value . ':' . $pass->passesLeft, $passes);
                }

                return [$this->waveTwoLanesWriting(self::passesOf($passesByLane), $summaries), 4];
            },
        );

        self::assertSame(['lidarr' => ['manager:2'], 'plex' => ['music:2', 'growth:1'], 'jellyfin' => ['music:2', 'growth:1'], 'emby' => ['music:2', 'growth:1']], $laned);
        self::assertSame(['radarr', 'sonarr'], $synced, 'Sonarr and Radarr, with two titles each, read in this process.');
        foreach ([31, 41, 42, 43] as $titleId) {
            self::assertContains($titleId, $merged, 'Each wave 2 lane\'s titles reach the final merge.');
        }
        $captured = (string) $this->taskLog->flushJobLogBuffer();
        self::assertStringContainsString('Wave 2 reads Lidarr, Plex, Jellyfin, Emby in lanes of their own, 4 at once', $captured);
        self::assertStringContainsString('Wave 2 Plex pass over held-back music sections: plex_music titles=5 files=7', $captured);
        self::assertStringContainsString('Wave 2 Emby pass over held-back music sections: emby_music titles=5 files=7', $captured);
    }

    /**
     * A wave 2 lane that dies is taken up as a wave 1 lane that dies is: the final merge covers
     * the whole library, because the titles the lane wrote are lost with it.
     */
    #[\PHPUnit\Framework\Attributes\Group('process')]
    public function testAWaveTwoLaneThatDiesSendsTheFinalMergeOverTheWholeLibrary(): void
    {
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([]);
        $this->servarrSyncService->method('syncChangedTitles')->willReturn($this->servarrStats());
        $this->servarrSyncService->method('syncOwedTitles')->willReturn($this->servarrStats());
        $this->mergeService = $this->createMock(MetadataMergeService::class);
        $this->mergeService->expects(self::once())->method('mergeAll')->willReturn(Result::successWithInt(0));
        $this->mergeService->method('mergeTitles')->willReturn(Result::successWithArray([]));
        $summaries = ['lidarr' => $this->waveTwoSummary('lidarr', [31], [
            new \App\Library\Scanner\Parallel\WaveTwoPassResult(\App\Library\Scanner\Parallel\WaveTwoPassKind::ManagerScoped, managerStats: new MediaManagerSyncStats()),
        ])];

        $this->runEnrichment(
            ScanGates::scan(),
            rawDirs: ['/lib'],
            cleanupDirs: ['/lib'],
            state: $this->stateWithChangedTitles(['/lib/lane/covered']),
            registry: StubConnectionRegistry::withTypes('lidarr', 'plex')->providers(),
            parallelPlan: \App\Library\Scanner\Parallel\ParallelEnrichmentPlan::parallel(
                ['/lib/lane/covered'],
                ['/lib/Deferred Album'],
                [11],
                [ScanPhases::lane('plex')],
            ),
            // Plex's lane writes no summary and exits with a failure.
            startWaveTwo: fn(array $passesByLane): array => [$this->waveTwoLanesWriting(self::passesOf($passesByLane), $summaries), 2],
        );
    }

    /**
     * One source alone in a lane only adds the cost of starting it, so wave 2 starts no lane
     * unless two sources each have a sizable pass, and reads every source in this process.
     */
    public function testWaveTwoStartsNoLaneForOneSizableSource(): void
    {
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([]);
        $this->servarrSyncService->expects(self::once())->method('syncChangedTitles')->willReturn($this->servarrStats());
        $this->servarrSyncService->method('syncOwedTitles')->willReturn($this->servarrStats());
        $this->plexSyncService->expects(self::never())->method('syncScopedForPaths');

        $this->runEnrichment(
            ScanGates::scan(),
            rawDirs: ['/lib'],
            cleanupDirs: ['/lib'],
            state: $this->stateWithChangedTitles(['/lib/lane/covered']),
            registry: StubConnectionRegistry::withTypes('lidarr')->providers(),
            parallelPlan: \App\Library\Scanner\Parallel\ParallelEnrichmentPlan::parallel(
                ['/lib/lane/covered'],
                ['/lib/Deferred Album'],
                [11],
                [ScanPhases::lane('lidarr')],
            ),
            startWaveTwo: static fn(): never => self::fail('Wave 2 started a lane for one source.'),
        );
    }

    /**
     * The passes the runner handed the coordinator for each wave 2 lane, keyed by lane value.
     *
     * @param array<array-key, mixed> $passesByLane
     * @return array<string, list<\App\Library\Scanner\Parallel\WaveTwoPass>>
     */
    private static function passesOf(array $passesByLane): array
    {
        $passes = [];
        foreach ($passesByLane as $lane => $lanePasses) {
            $passes[(string) $lane] = array_values(array_filter(
                is_array($lanePasses) ? $lanePasses : [],
                static fn(mixed $pass): bool => $pass instanceof \App\Library\Scanner\Parallel\WaveTwoPass,
            ));
        }

        return $passes;
    }

    /**
     * The summary line a wave 2 lane writes with the results of its passes.
     *
     * @param list<int> $merge
     * @param list<\App\Library\Scanner\Parallel\WaveTwoPassResult> $results
     * @return array<string, mixed>
     */
    private function waveTwoSummary(string $lane, array $merge, array $results): array
    {
        return [
            'type' => 'summary',
            'phase' => $lane,
            'counts' => ['titles' => 0],
            'ok' => true,
            'merge' => $merge,
            'changed' => ['titles' => [], 'files' => []],
            'servers' => [],
            'waveTwo' => array_map(static fn(\App\Library\Scanner\Parallel\WaveTwoPassResult $result): array => $result->toSaved(), $results),
        ];
    }

    /**
     * A real lane supervisor with one child per lane of `$passesByLane`, each telling the parent
     * of its passes and then writing the summary `$summaries` holds for its lane. A lane with no
     * summary exits with a failure and writes none, as a lane that dies does.
     *
     * @param array<string, list<\App\Library\Scanner\Parallel\WaveTwoPass>> $passesByLane
     * @param array<string, array<string, mixed>> $summaries
     */
    private function waveTwoLanesWriting(array $passesByLane, array $summaries): \App\Library\Scanner\Parallel\LaneSupervisor
    {
        $base = $this->createTemporaryDirectory('wave2_lanes');
        mkdir($base . '/app/bin', 0777, true);
        mkdir($base . '/ipc', 0777, true);
        file_put_contents($base . '/app/bin/scan-enrich.php', "<?php\n" . sprintf(<<<'PHP'
            $scope = json_decode(file_get_contents(getenv('SCRIPTS_SCAN_ENRICH_SCOPE')), true);
            $summaries = json_decode(%s, true);
            $line = static fn(array $event): int|false => file_put_contents($scope['progressFile'], json_encode($event) . "\n", FILE_APPEND);
            foreach ($scope['waveTwoPasses'] as $pass) {
                $line(['type' => 'pass', 'phase' => $scope['lane'], 'note' => $pass['name'], 'done' => $pass['passesLeft'], 'total' => $pass['walksHeldWork'] ? 1 : 0]);
                $line(['type' => 'advance', 'phase' => $scope['lane'], 'done' => 1, 'total' => 1]);
            }
            if (!isset($summaries[$scope['lane']])) {
                exit(1);
            }
            $line($summaries[$scope['lane']]);
            exit(0);
            PHP, var_export(json_encode($summaries, JSON_THROW_ON_ERROR), true)));
        $laneConfig = self::createStub(Config::class);
        $laneConfig->method('getAppDir')->willReturn($base . '/app');
        $supervisor = new \App\Library\Scanner\Parallel\LaneSupervisor(new \App\Core\Utils\SystemMonotonicClock(), $laneConfig, $this->logger);
        $scopes = [];
        foreach ($passesByLane as $lane => $passes) {
            $scopes[] = new \App\Library\Scanner\Parallel\LaneScope(
                ScanPhases::lane($lane),
                [],
                [],
                0,
                getmypid() === false ? 0 : getmypid(),
                $base . '/ipc/wave2_' . $lane . '_progress.ndjson',
                waveTwoPasses: $passes,
            );
        }
        $spawned = $supervisor->spawn($scopes, $base . '/ipc');
        self::assertTrue($spawned->isSuccess(), $spawned->getMessage());

        return $supervisor;
    }

    // helpers

    // phase reporting matches the plan

    /**
     * The load-bearing pairing behind scan progress: the phases the runner actually
     * brackets must be exactly the phases {@see ScanPlan::fromGates()} predicts from
     * the same gates, in the same order.
     *
     * Break that pairing. Add a phase to the runner without adding it to the plan,
     * or gate them differently, and the percent either jumps or stalls, which is
     * the whole class of bug this model replaced. Asserting against the plan rather
     * than a hard-coded list means the two can only drift together.
     */
    #[DataProvider('phaseReportingGates')]
    public function testReportedPhasesMatchThePlanForTheSameGates(ScanGates $gates): void
    {
        $this->mediainfoService->method('populateForLibraryForceRefresh')->willReturn($this->infoStats());
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([]);
        $this->servarrSyncService->method('syncQuick')->willReturn($this->servarrStats());
        $this->servarrSyncService->method('syncForceForDirectories')->willReturn($this->servarrStats());
        $this->plexSyncService->method('syncScopedForPaths')->willReturn([]);
        $this->titlePathResolver->method('getTitlePath')->willReturn('/lib');

        $listener = new RecordingScanProgressListener();
        $this->runEnrichment($gates, rawDirs: ['/lib'], cleanupDirs: ['/lib'], listener: $listener);

        self::assertSame(
            array_values(array_filter(
                ScanPlan::fromGates($gates, self::ALL_PROVIDERS)->phases,
                // The scanner brackets the reconcile and the companion pass before enrichment.
                static fn(ScanPhase $p): bool => $p !== ScanPhase::reconcile() && $p !== ScanPhase::companions(),
            )),
            $listener->distinctPhasesInOrder(),
        );
    }

    /** An empty scan records no enrichment write and retires its merge debt. */
    public function testAnEmptyScanWritesNoFileStatusOrCanonicalMetadata(): void
    {
        $db = new SqliteConnection(':memory:');
        foreach (CurrentSchema::owedWorkStatements() as $statement) {
            $db->exec($statement);
        }
        $db->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY, status TEXT)');
        $main = self::createConfiguredStub(MainDatabase::class, ['getDb' => $db]);
        $debts = new ScanOwedMergeRepository($main, $this->logger, new SqliteRunnerFactory(), new OwedWorkLedger($main, $this->logger, new SqliteRunnerFactory()));
        $calls = [];
        foreach (['syncChangedTitles', 'syncForceForDirectories'] as $method) {
            $this->servarrSyncService->method($method)->willReturnCallback(static function () use (&$calls, $method): MediaManagerSyncStats {
                $calls[] = [$method];
                return new MediaManagerSyncStats();
            });
        }
        $this->servarrSyncService->method('syncOwedTitles')->willReturnCallback(static function (WorkProgressListener $progress, DeferredMerge $deferred, string $type) use (&$calls): MediaManagerSyncStats {
            $calls[] = ['owed reads', $type];
            return new MediaManagerSyncStats();
        });
        foreach ([$this->plexSyncService, $this->jellyfinSyncService] as $service) {
            $service->method('syncScopedForPaths')->willReturnCallback(static function () use (&$calls): array {
                $calls[] = ['media-server'];
                return [];
            });
        }
        foreach (['mergeTitles', 'mergeAll'] as $method) {
            $this->mergeService->method($method)->willReturnCallback(static function () use (&$calls, $method): Result {
                $calls[] = [$method];
                return Result::successWithInt(0);
            });
        }
        foreach (['queueStatus', 'publishFileUpdated'] as $method) {
            $this->rowPublisher->method($method)->willReturnCallback(static function () use (&$calls, $method): void {
                $calls[] = [$method];
            });
        }
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([]);

        try {
            $this->runEnrichment(ScanGates::scan(), ['/raw'], ['/cleanup'], state: new ScanState(), owedScanMerges: $debts);

            self::assertSame([
                [['owed reads', 'radarr'], ['owed reads', 'sonarr'], ['owed reads', 'lidarr']],
                0,
            ], [$calls, (int) $db->querySingle('SELECT COUNT(*) FROM scan_owed_work_items')]);
        } finally {
            $db->close();
        }
    }

    /** A force preset calls only its selected phase over the scanned scope. */
    #[DataProvider('isolatedForceGates')]
    public function testEachForceGateKeepsTheOtherEnrichmentServicesIdle(ScanGates $gates, string $selected): void
    {
        $calls = [];
        $this->titlePathResolver->method('getTitlePath')->willReturn('/resolved');
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')
            ->willReturnCallback(static function () use (&$calls): array {
                $calls[] = ['gap-fill'];
                return [];
            });
        $this->mediainfoService->method('populateForLibraryForceRefresh')
            ->willReturnCallback(function (array $dirs) use (&$calls): array {
                $calls[] = ['mediainfo', $dirs];
                return $this->infoStats();
            });
        $this->mediainfoService->method('populateForMediaFileIds')
            ->willReturnCallback(function () use (&$calls): array {
                $calls[] = ['populate'];
                return $this->infoStats();
            });
        $this->servarrSyncService->method('syncForceForDirectories')
            ->willReturnCallback(static function (array $dirs, bool $bulk, WorkProgressListener $progress, array $skipTitleIds, ?DeferredMerge $deferred = null, ?string $onlyType = null) use (&$calls): MediaManagerSyncStats {
                $calls[] = ['servarr', $dirs, $bulk, $onlyType];
                return new MediaManagerSyncStats();
            });
        foreach (['syncChangedTitles', 'syncOwedTitles'] as $method) {
            $this->servarrSyncService->method($method)
                ->willReturnCallback(static function () use (&$calls, $method): MediaManagerSyncStats {
                    $calls[] = [$method];
                    return new MediaManagerSyncStats();
                });
        }
        $this->plexSyncService->method('syncScopedForPaths')
            ->willReturnCallback(static function (array $dirs, bool $sweep, bool $enrich, bool $watermark) use (&$calls): array {
                $calls[] = ['plex', $dirs, $sweep, $enrich, $watermark];
                return [];
            });
        $this->jellyfinSyncService->method('syncScopedForPaths')
            ->willReturnCallback(static function (MediaServerService $service, array $dirs, bool $sweep, bool $watermark, WorkProgressListener $progress, bool $fullWalk) use (&$calls): array {
                $calls[] = [$service->value, $dirs, $sweep, $watermark, $fullWalk];
                return [];
            });

        $this->runEnrichment($gates, ['/raw'], ['/cleanup'], state: $this->stateWithChangedTitles(['/changed']));

        $expected = match ($selected) {
            'mediainfo' => [['mediainfo', ['/cleanup']]],
            'servarr' => [
                ['servarr', ['/resolved'], false, 'radarr'],
                ['servarr', ['/resolved'], false, 'sonarr'],
                ['servarr', ['/resolved'], false, 'lidarr'],
            ],
            'plex' => [['plex', ['/raw'], true, false, false]],
            default => [[$selected, ['/raw'], true, false, true]],
        };
        self::assertSame($expected, $calls);
    }

    /** @return iterable<string, array{ScanGates, string}> */
    public static function isolatedForceGates(): iterable
    {
        yield 'mediainfo' => [ScanGates::forcePopulateMediaInfo(), 'mediainfo'];
        yield 'servarr' => [ScanGates::forcePopulateServarr(), 'servarr'];
        yield 'plex' => [ScanGates::forcePopulateMediaServer('plex'), 'plex'];
        yield 'jellyfin' => [ScanGates::forcePopulateMediaServer('jellyfin'), 'jellyfin'];
        yield 'emby' => [ScanGates::forcePopulateMediaServer('emby'), 'emby'];
    }

    /** A failed server leaves the other servers and the final merge available. */
    #[DataProvider('failingMediaServers')]
    public function testAServerOutagePreservesTheOtherPassesAndSettlesTheStoredDebt(string $failed): void
    {
        $db = new SqliteConnection(':memory:');
        foreach (CurrentSchema::owedWorkStatements() as $statement) {
            $db->exec($statement);
        }
        $db->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY, status TEXT)');
        $main = self::createConfiguredStub(MainDatabase::class, ['getDb' => $db]);
        $debts = new ScanOwedMergeRepository($main, $this->logger, new SqliteRunnerFactory(), new OwedWorkLedger($main, $this->logger, new SqliteRunnerFactory()));
        $calls = [];
        $warnings = [];
        $debtAtWrite = [];
        $stats = new MediaServerSyncStats();
        $stats->incrementTitles();
        $stats->incrementMembers();
        $stats->incrementFiles();
        $stats->incrementSectionsFresh();
        $stats->setSwept(2);
        $offlineServer = self::createStub(PlexScanCalls::class);
        $offlineServer->method('syncScopedForPaths')->willThrowException(new \RuntimeException($failed . ' unavailable'));
        $this->logger->method('warning')->willReturnCallback(static function (string $message) use (&$warnings): void {
            $warnings[] = $message;
        });
        $sync = static function (string $service, array $paths, DeferredMerge $deferred) use (&$calls, &$debtAtWrite, $db, $failed, $stats, $offlineServer): array {
            $calls[] = [$service, $paths];
            $debtAtWrite[] = (int) $db->querySingle('SELECT COUNT(*) FROM scan_owed_work_items');
            if ($service === $failed) {
                return $offlineServer->syncScopedForPaths([], false);
            }
            $deferred->owe([7]);
            return [$service . '_test' => $stats];
        };
        $this->plexSyncService->method('syncScopedForPaths')->willReturnCallback(
            static fn(array $paths, bool $sweep, bool $enrich, bool $watermark, WorkProgressListener $progress, MusicSectionMode $music, DeferredMerge $deferred): array => $sync('plex', $paths, $deferred),
        );
        $this->jellyfinSyncService->method('syncScopedForPaths')->willReturnCallback(
            static fn(MediaServerService $service, array $paths, bool $sweep, bool $watermark, WorkProgressListener $progress, bool $full, MusicSectionMode $music, DeferredMerge $deferred): array => $sync($service->value, $paths, $deferred),
        );
        $this->mergeService = $this->createMock(MetadataMergeService::class);
        $this->mergeService->method('mergeTitles')->willReturnCallback(static function (array $ids) use (&$calls): Result {
            $calls[] = ['merge', $ids];
            return Result::successWithInt(count($ids));
        });

        try {
            $this->runEnrichment(new ScanGates(populatePlex: true), ['/raw'], [], state: $this->stateWithChangedTitles([' /changed ', ' ']), owedScanMerges: $debts, coversEveryLibrary: true);

            self::assertSame([
                'calls' => [['plex', ['/changed']], ['jellyfin', ['/changed']], ['emby', ['/changed']], ['merge', [7]]],
                'debt_at_write' => [1, 1, 1],
                'remaining_debts' => 0,
                'warnings' => [ucfirst($failed) . ' phase failed (continuing scan): ' . $failed . ' unavailable'],
            ], [
                'calls' => $calls,
                'debt_at_write' => $debtAtWrite,
                'remaining_debts' => (int) $db->querySingle('SELECT COUNT(*) FROM scan_owed_work_items'),
                'warnings' => $warnings,
            ]);
        } finally {
            $db->close();
        }
    }

    /** @return iterable<string, array{string}> */
    public static function failingMediaServers(): iterable
    {
        yield 'plex' => ['plex'];
        yield 'jellyfin' => ['jellyfin'];
        yield 'emby' => ['emby'];
    }

    /** Media-info failures persist their statuses and leave satellite enrichment available. */
    public function testFailedAndSkippedMediaInfoFilesKeepTheirStatusesWhileTheOtherPhasesRun(): void
    {
        $calls = [];
        $state = $this->stateWithChangedTitles(['/changed']);
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([42, 43]);
        $this->mediainfoService->method('populateForMediaFileIds')->willReturnCallback(static function (array $ids, callable $onFile): array {
            $onFile(42, 'before');
            $onFile(42, 'failed');
            $onFile(43, 'before');
            $onFile(43, 'skipped');
            return ['processed' => 2, 'skipped' => 1, 'refreshed' => 0, 'failed' => 1, 'gone' => 0];
        });
        $this->rowPublisher = self::createStub(RowUpdatePublisher::class);
        $this->rowPublisher->method('queueStatus')->willReturnCallback(static function (int $id, string $status) use (&$calls): void {
            $calls[] = ['status', $id, $status];
        });
        $this->rowPublisher->method('publishFileUpdated')->willReturnCallback(static function (int $id) use (&$calls): void {
            $calls[] = ['updated', $id];
        });
        $this->servarrSyncService->method('syncChangedTitles')->willReturnCallback(static function (array $paths, WorkProgressListener $progress, ?DeferredMerge $deferred, ?string $type) use (&$calls): MediaManagerSyncStats {
            $calls[] = [$type, $paths];
            $stats = new MediaManagerSyncStats();
            $stats->incrementFailed();
            return $stats;
        });
        $this->servarrSyncService->method('syncOwedTitles')->willReturn(new MediaManagerSyncStats());
        $this->plexSyncService->method('syncScopedForPaths')->willReturnCallback(static function (array $paths) use (&$calls): array {
            $calls[] = ['plex', $paths];
            return [];
        });
        $this->jellyfinSyncService->method('syncScopedForPaths')->willReturnCallback(static function (MediaServerService $service, array $paths) use (&$calls): array {
            $calls[] = [$service->value, $paths];
            return [];
        });

        $this->runEnrichment(ScanGates::scan(), ['/raw'], ['/cleanup'], state: $state, coversEveryLibrary: true);

        self::assertSame([
            ['status', 42, 'failed'], ['status', 43, 'idle'],
            ['radarr', ['/changed']], ['sonarr', ['/changed']], ['lidarr', ['/changed']],
            ['plex', ['/changed']], ['jellyfin', ['/changed']], ['emby', ['/changed']],
        ], $calls);
        self::assertSame(1, $state->stats()->getMediaInfoFailures());
    }

    /**
     * The lane shows what the scan's own read of a file came to. A file it read again without
     * writing, or that left before the read, has no result.
     */
    public function testEachMediaInfoReadEndsInTheStatusOfThatFileAlone(): void
    {
        $this->mediainfoRepository->method('getLiveMediaFileIdsWithoutMediaInfo')->willReturn([42, 43, 44, 45]);
        $this->mediainfoService->method('populateForMediaFileIds')->willReturnCallback(static function (array $ids, callable $onFile): array {
            foreach ([42 => 'after', 43 => 'failed', 44 => 'skipped', 45 => 'gone'] as $id => $stage) {
                $onFile($id, 'before');
                $onFile($id, $stage);
            }
            return ['processed' => 4, 'skipped' => 2, 'refreshed' => 1, 'failed' => 1, 'gone' => 1];
        });
        $this->mediaFileRepository->method('findFilePathsByIds')->willReturn(Result::successWithArray([]));
        $this->refiner->method('titleIdsForFiles')->willReturn([]);
        $statuses = [];
        $this->rowPublisher = self::createStub(RowUpdatePublisher::class);
        $this->rowPublisher->method('queueStatus')->willReturnCallback(static function (int $id, string $status) use (&$statuses): void {
            $statuses[$id] = $status;
        });

        $this->runEnrichment(new ScanGates(populateMediaInfo: true), ['/raw'], ['/cleanup']);

        self::assertSame([42 => 'completed', 43 => 'failed', 44 => 'idle', 45 => 'idle'], $statuses);
    }

    /** A failed identity lookup keeps the stored merge debt for recovery. */
    #[DataProvider('failingIdentityLookups')]
    public function testAFailedMergeScopeLookupLeavesItsDebtInTheDatabase(string $failedMethod): void
    {
        $db = new SqliteConnection(':memory:');
        foreach (CurrentSchema::owedWorkStatements() as $statement) {
            $db->exec($statement);
        }
        $db->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY, status TEXT)');
        $main = self::createConfiguredStub(MainDatabase::class, ['getDb' => $db]);
        $debts = new ScanOwedMergeRepository($main, $this->logger, new SqliteRunnerFactory(), new OwedWorkLedger($main, $this->logger, new SqliteRunnerFactory()));
        $identity = self::createStub(\App\Library\Identity\MediaIdentityRepository::class);
        foreach (['findTitleIdentitiesByPaths', 'findTitleIdsUnderPaths'] as $method) {
            $identity->method($method)->willReturn($method === $failedMethod ? Result::databaseFailure('lookup failed') : Result::successWithArray([]));
        }
        $merges = [];
        $this->mergeService = $this->createMock(MetadataMergeService::class);
        $this->mergeService->method('mergeTitles')->willReturnCallback(static function (array $ids) use (&$merges): Result {
            $merges[] = $ids;
            return Result::successWithInt(count($ids));
        });

        try {
            $this->runEnrichment(new ScanGates(), ['/raw'], [], owedScanMerges: $debts, identityRepository: $identity);

            self::assertSame([1, []], [(int) $db->querySingle('SELECT COUNT(*) FROM scan_owed_work_items'), $merges]);
        } finally {
            $db->close();
        }
    }

    /** @return iterable<string, array{string}> */
    public static function failingIdentityLookups(): iterable
    {
        yield 'paths' => ['findTitleIdentitiesByPaths'];
        yield 'directories' => ['findTitleIdsUnderPaths'];
    }

    /** Force media info reports failures and the positions of both music sweeps. */
    public function testForceMediaInfoReportsItsFailedFilesAndSweepProgress(): void
    {
        $state = new ScanState();
        $listener = new RecordingScanProgressListener();
        $this->mediainfoService->method('populateForLibraryForceRefresh')
            ->willReturnCallback(static function (array $dirs, WorkProgressListener $progress): array {
                $progress->advance(1, 2);
                return ['processed' => 2, 'refreshed' => 0, 'skipped' => 0, 'failed' => 2, 'gone' => 0];
            });
        $this->refiner = $this->createMock(MusicTagIdentityRefiner::class);
        $this->refiner->method('sweepAll')->willReturnCallback(static function (callable $onExamined): Result {
            $onExamined(1000);
            return Result::successWithInt(0);
        });
        $this->peopleRouter = $this->createMock(PeopleCreditRouter::class);
        $this->peopleRouter->method('sweepAll')->willReturnCallback(static function (callable $onExamined): Result {
            $onExamined(2000);
            return Result::successWithInt(0);
        });

        $this->runEnrichment(ScanGates::forcePopulateMediaInfo(), ['/raw'], ['/cleanup'], listener: $listener, state: $state);

        $notes = array_values(array_unique(array_filter(
            array_column($listener->events, 2),
            static fn(string $message): bool => str_contains($message, 'examined'),
        )));
        self::assertSame([
            2,
            ['Reading MediaInfo 1 of 2 files, reconciling music tags: 1,000 examined, step 1 of 2', 'Reading MediaInfo 1 of 2 files, reading the credits in music tags: 2,000 examined, step 1 of 2'],
        ], [$state->stats()->getMediaInfoFailures(), $notes]);
    }

    /** @return iterable<string, array{0: ScanGates}> */
    public static function phaseReportingGates(): iterable
    {
        yield 'plain scan enrichment' => [ScanGates::scan()];
        yield 'scan and update enrichment' => [ScanGates::scanAndUpdate()];
        yield 'deep scan and update enrichment' => [ScanGates::deepScanAndUpdate()];
        yield 'force mediainfo only' => [ScanGates::forcePopulateMediaInfo()];
        yield 'force servarr only' => [ScanGates::forcePopulateServarr()];
        yield 'force plex only' => [ScanGates::forcePopulateMediaServer('plex')];
        yield 'force jellyfin only' => [ScanGates::forcePopulateMediaServer('jellyfin')];
        yield 'force emby only' => [ScanGates::forcePopulateMediaServer('emby')];
        yield 'force all' => [ScanGates::forcePopulateAll()];
    }

    /** A debt ledger with nothing owed, whose writes succeed. */
    private static function idleOwedMerges(): \App\Library\Merge\ScanOwedMergeRepository
    {
        return self::createConfiguredStub(\App\Library\Merge\ScanOwedMergeRepository::class, [
            'findAbandoned' => Result::successWithArray([]),
            'record' => Result::successWithInt(1),
            'settle' => Result::successWithInt(1),
        ]);
    }

    /**
     * @param string[] $rawDirs
     * @param array<int, string> $cleanupDirs
     * @param array<string, array<string, list<string>>> $feedItemIds
     */
    private function runEnrichment(
        ScanGates $gates,
        array $rawDirs,
        array $cleanupDirs,
        ?RecordingScanProgressListener $listener = null,
        ?ScanState $state = null,
        ?\App\Config\Registry\ProviderAvailability $registry = null,
        ?\App\Library\Scanner\Parallel\ParallelEnrichmentPlan $parallelPlan = null,
        ?ScanProgressReporter $progress = null,
        ?\App\Library\TitleTags\ChangedTitleTagQueue $changedTitleTagQueue = null,
        ?\App\Library\TitleTags\TitleTagInboundSync $titleTagInboundSync = null,
        ?\App\Library\TitleTags\Sync\TagSyncTrigger $tagSyncTrigger = null,
        ?\App\Library\Merge\ScanOwedMergeRepository $owedScanMerges = null,
        ?\App\Library\Identity\MediaIdentityRepository $identityRepository = null,
        ?\App\Library\Scanner\Parallel\LaneSupervisor $laneSupervisor = null,
        ?\App\MediaServer\Sync\MediaServerOwedReads $owedReads = null,
        ?\App\MediaManager\UnlistedFileRescans $unlistedFileRescans = null,
        ?\App\MediaManager\MediaManagerScanSyncs $mediaManagerScanSyncs = null,
        ?\App\MediaServer\Sync\MediaServerSync $mediaServerSync = null,
        bool $coversEveryLibrary = false,
        ?\App\Library\Scanner\ScanChangeAbsorber $scanChangeAbsorber = null,
        ?\App\MetadataProvider\MetadataProviderScanPhases $metadataProviderPhases = null,
        ?\App\MediaServer\Sync\MediaServerLibraryFills $mediaServerLibraryFills = null,
        ?\App\MediaManager\MediaManagerLibraryFills $mediaManagerLibraryFills = null,
        ?\App\MediaManager\MediaManagerScanCoverage $mediaManagerScanCoverage = null,
        ?\Closure $plannedPhasesCheck = null,
        ?\App\MediaServer\MediaServerScanCoverage $mediaServerScanCoverage = null,
        ?\App\Library\Merge\MediaTitleOwedMerges $mediaTitleOwedMerges = null,
        ?\App\MetadataProvider\MetadataProviderDueTitles $metadataProviderDueTitles = null,
        ?\Closure $laneTitlePathsCheck = null,
        ?\Closure $scanFilesCheck = null,
        ?\App\Library\Scanner\ScanChangeFeedStep $scanChangeFeedStep = null,
        ?\App\Library\Files\MediaFileScopeRepository $mediaFileScopeRepository = null,
        bool $givenNoPaths = false,
        ?\App\MediaProcessing\Subtitles\Checks\EmbeddedTrackChecks $embeddedTrackChecks = null,
        ?\Closure $startWaveTwo = null,
        array $feedItemIds = [],
        ?PosterSavesOwed $posterSaves = null,
        ScanStart $start = ScanStart::Automatic,
    ): void {
        $registry ??= StubConnectionRegistry::allScanProviders()->providers();
        // A stub answers with the first rule set for a method, so these only reach a test that set none.
        foreach (['findLiveFileIdsByTitleIds', 'findLiveFileIdsByVolumeIds', 'findLiveFileIdsByEntryIds'] as $liveFileRead) {
            $this->mediaFileRepository->method($liveFileRead)->willReturn(Result::successWithArray([]));
        }
        $runner = new ScanEnrichmentRunner(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->runOptions,
            $this->logger,
            $this->titlePathResolver,
            $this->mediaFileRepository,
            $this->scanTitlePathCache,
            $this->mediainfoRepository,
            $this->mediainfoService,
            $mediaManagerScanSyncs ?? ForwardingMediaManagerScanSync::registry($this->servarrSyncService, ConnectionRole::MediaManager->types()),
            $mediaServerSync ?? new ForwardingMediaServerSync($this->plexSyncService, $this->jellyfinSyncService),
            $this->refiner,
            $this->peopleRouter,
            $this->mergeService,
            $changedTitleTagQueue ?? self::createConfiguredStub(
                \App\Library\TitleTags\ChangedTitleTagQueue::class,
                ['queueChangedTitlePaths' => Result::successWithArray(
                    ['rules' => 0, 'titles' => 0, 'title_ids' => []],
                )],
            ),
            new ResultHandler($this->logger),
            // `Result` is final, so a bare double cannot invent a return value for the
            // final merge's lookup. It has to be configured, not just mocked.
            $identityRepository ?? self::createConfiguredStub(\App\Library\Identity\MediaIdentityRepository::class, [
                'findTitleIdentitiesByPaths' => Result::successWithArray([]),
                'findTitleIdsUnderPaths' => Result::successWithArray([]),
            ]),
            // Sequential by default in unit tests: the coordinator is asked, declines
            // (no lanes configured), and every existing expectation stays about the
            // sequential path it was written for. A test that wants wave 2 hands in a
            // parallel plan; `start()` then returns a real supervisor that never spawned,
            // which is exactly "the lanes finished" as far as the parent is concerned.
            $this->parallelCoordinator(
                $parallelPlan ?? \App\Library\Scanner\Parallel\ParallelEnrichmentPlan::sequential('unit test'),
                $laneSupervisor,
                $coversEveryLibrary,
                $plannedPhasesCheck,
                $laneTitlePathsCheck,
                $scanFilesCheck,
                $startWaveTwo,
            ),
            $this->taskLog,
            $owedScanMerges ?? self::idleOwedMerges(),
            self::buildScanProgressReporterFactory($registry),
            $titleTagInboundSync,
            $tagSyncTrigger,
            $owedReads,
            $unlistedFileRescans,
            $metadataProviderPhases,
            mediaTitleOwedMerges: $mediaTitleOwedMerges,
            scanChangeAbsorber: $scanChangeAbsorber,
            mediaServerLibraryFills: $mediaServerLibraryFills,
            mediaManagerLibraryFills: $mediaManagerLibraryFills,
            mediaManagerScanCoverage: $mediaManagerScanCoverage,
            mediaServerScanCoverage: $mediaServerScanCoverage,
            metadataProviderDueTitles: $metadataProviderDueTitles,
            embeddedTrackChecks: $embeddedTrackChecks,
            scanChangeFeedStep: $scanChangeFeedStep,
            mediaFileScopeRepository: $mediaFileScopeRepository,
            posterSaves: $posterSaves,
        );

        $factory = self::buildScanProgressReporterFactory($registry);
        // A caller that wants to inspect the checklist afterwards builds its own reporter
        // and hands it in; everyone else gets the throwaway made here.
        $progress ??= $factory->create(
            $gates,
            $listener ?? new \App\Library\Scanner\NullScanProgressListener(),
        );

        $runner->run(
            $gates,
            $rawDirs,
            $cleanupDirs,
            [],
            $state ?? $this->stateWithChangedTitles(['/title']),
            $this->rowPublisher,
            $progress,
            $coversEveryLibrary,
            $givenNoPaths,
            $feedItemIds,
            $start,
        );
    }

    /**
     * A coordinator that answers with the given plan, and, when that plan is parallel.
     * Hands back a real {@see \App\Library\Scanner\Parallel\LaneSupervisor} that
     * never spawned anything. `LaneSupervisor` is final, so it cannot be doubled; an
     * un-spawned one is the right stand-in anyway, since drain/join/outcomes over zero
     * children is precisely the "lanes have finished" state wave 2 runs in.
     */
    private function parallelCoordinator(
        \App\Library\Scanner\Parallel\ParallelEnrichmentPlan $plan,
        ?\App\Library\Scanner\Parallel\LaneSupervisor $laneSupervisor = null,
        bool $coversEveryLibrary = false,
        ?\Closure $plannedPhasesCheck = null,
        ?\Closure $laneTitlePathsCheck = null,
        ?\Closure $scanFilesCheck = null,
        ?\Closure $startWaveTwo = null,
    ): \App\Library\Scanner\Parallel\ParallelEnrichmentCoordinator {
        $coordinator = $this->createMock(\App\Library\Scanner\Parallel\ParallelEnrichmentCoordinator::class);
        $coordinator->expects(self::once())->method('plan')
            ->with(self::anything(), self::anything(), self::anything(), $plannedPhasesCheck === null ? self::anything() : self::callback($plannedPhasesCheck), self::anything(), $coversEveryLibrary)
            ->willReturn($plan);
        $started = $plan->enabled
            ? $laneSupervisor ?? new \App\Library\Scanner\Parallel\LaneSupervisor(new \App\Core\Utils\SystemMonotonicClock(), $this->config, $this->logger)
            : null;
        $coordinator->method('start')->willReturnCallback(static function (mixed ...$arguments) use ($started, $laneTitlePathsCheck, $scanFilesCheck): ?\App\Library\Scanner\Parallel\LaneSupervisor {
            if ($laneTitlePathsCheck !== null) {
                $laneTitlePathsCheck($arguments[4] ?? []);
            }
            if ($scanFilesCheck !== null) {
                $scanFilesCheck($arguments[5] ?? null);
            }

            return $started;
        });
        if ($startWaveTwo !== null) {
            $coordinator->method('startWaveTwo')->willReturnCallback($startWaveTwo);
        }

        return $coordinator;
    }

    /**
     * A reconcile outcome that changed the given titles. The scope a plain scan's
     * gap-fill phases are allowed to touch.
     *
     * @param list<string> $titlePaths
     */
    private function stateWithChangedTitles(array $titlePaths): ScanState
    {
        $state = new ScanState();
        foreach ($titlePaths as $titlePath) {
            $state->noteChangedTitlePath($titlePath);
        }

        return $state;
    }

    /** @return array{processed:int, skipped:int, refreshed:int, failed:int, gone:int} */
    private function infoStats(): array
    {
        return ['processed' => 0, 'skipped' => 0, 'refreshed' => 0, 'failed' => 0, 'gone' => 0];
    }

    /** A reporter the caller keeps a handle on, so it can read the checklist afterwards. */
    private function reporterFor(ScanGates $gates): ScanProgressReporter
    {
        return self::buildScanProgressReporterFactory(StubConnectionRegistry::withTypes(...ConnectionRole::MediaManager->types(), ...ConnectionRole::MediaServer->types())->providers())->create($gates, new \App\Library\Scanner\NullScanProgressListener());
    }

    private function stageState(ScanProgressReporter $progress, ScanPhase $phase): StageState
    {
        foreach ($progress->snapshot()->stages as $stage) {
            if ($stage->key === $phase->value) {
                return $stage->state;
            }
        }

        self::fail($phase->value . ' is not in the plan at all');
    }

    private function servarrStats(int $failed = 0): MediaManagerSyncStats&Stub
    {
        $stats = self::createStub(MediaManagerSyncStats::class);
        $stats->method('changedRows')->willReturn(new ChangedRows());
        $stats->method('settledEveryTitle')->willReturn(true);
        $stats->method('getFailed')->willReturn($failed);

        return $stats;
    }
}
