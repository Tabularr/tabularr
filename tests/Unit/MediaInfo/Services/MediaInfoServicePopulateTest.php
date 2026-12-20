<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Services;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Files\PathAnswerProbe;
use App\Core\Files\PathAnswers;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Exclusions\ScanExclusionPolicy;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Parsing\MediaInfoJsonParser;
use App\MediaInfo\Services\FfprobeFallbackProber;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaInfo\Worker\MediaInfoReadPool;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\FastMonotonicClock;
use Tests\Support\Files\DeniesReads;
use Tests\Support\MediaInfo\MediaInfoReadPoolFactory;
use Tests\Support\RecordingWorkProgress;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;

/**
 * Proves the population loop of {@see MediaInfoService} and the payload builder the
 * worker pool is fed from.
 *
 * Driven serially with one configured worker: which candidate rows survive the enrichment
 * rules, how the chunk producer behaves when a chunk comes back empty, what the four
 * counters mean, and what the per-file and per-run hooks are told. The worker pool has
 * its own suite. Files are real files in a temp directory because readSourceStats() stats
 * the path.
 */
#[AllowMockObjectsWithoutExpectations]
final class MediaInfoServicePopulateTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use DeniesReads;

    private string $tempDir;
    private MediaInfoService $service;

    /** @var MockObject&MediaInfoRepository */
    private MediaInfoRepository $repository;
    /** @var Stub&Config */
    private Config $config;
    /** @var MockObject&CommandRunner */
    private CommandRunner $commandRunner;
    /** @var Stub&MediaInfoJsonParser */
    private MediaInfoJsonParser $parser;
    /** @var MockObject&ScanExclusionPolicy */
    private ScanExclusionPolicy $exclusionPolicy;

    /** @var list<array{int, string}> Every ($mediaFileId, $stage) the per-file hook was told. */
    private array $stages = [];
    /** @var array<int, MediaInfoGeneral> The cached mediainfo_general_tracks row per media_file_id. */
    private array $cachedGenerals = [];
    /** What the worker pool logs, when a test reads it. */
    private ?\Tests\Support\Logging\SpyLogger $poolLog = null;

    /** The program the read pool runs in place of mediainfo, or PHP's own binary. */
    private ?CommandLine $readProgram = null;

    private ?FastMonotonicClock $readClock = null;

    private bool $readsWithoutMediaInfo = false;
    /** What the service logs, when a test reads it. */
    private ?\Tests\Support\Logging\SpyLogger $serviceLog = null;
    /** The service's result handler, when a test reads what it logged. */
    private ?ResultHandler $resultHandler = null;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('mediainfo-populate');

        $this->repository = $this->createMock(MediaInfoRepository::class);
        // Armed through a map rather than a per-test stub: `Result` is final, so the first
        // `willReturn` on a mocked method is the only one that ever takes effect.
        $this->repository->method('findGeneralByMediaFileId')->willReturnCallback(
            fn(int $id): Result => Result::successWithObject(
                $this->cachedGenerals[$id] ?? new MediaInfoGeneral(),
            ),
        );
        $this->repository->method('replaceRecord')->willReturn(Result::success('stored'));
        $this->repository->method('hasAnyTrackOrMusicRow')->willReturn(true);

        $this->config = self::createStub(Config::class);
        // One worker: the serial path. The parallel path is the worker pool's own suite.
        $this->config->method('getMediaInfoWorkers')->willReturn(1);

        $this->commandRunner = $this->createMock(CommandRunner::class);
        $this->commandRunner->method('runWithTimeout')->willReturn(Result::success('ran'));
        $this->commandRunner->method('output')->willReturn('{"media":{"track":[]}}');

        // A record with a video track, because one that describes nothing takes the unreadable
        // verdict and counts as a failure.
        $this->parser = self::createStub(MediaInfoJsonParser::class);
        $this->parser->method('parse')->willReturnCallback(
            static fn(array $json, int $mediaFileId, int $sourceMtime, int $sourceSize): MediaInfoRecord
                => new MediaInfoRecord(new MediaInfoGeneral(
                    mediaFileId: $mediaFileId,
                    sourceMtime: $sourceMtime,
                    sourceSize: $sourceSize,
                    videoCount: 1,
                )),
        );

        $this->exclusionPolicy = $this->createMock(ScanExclusionPolicy::class);
        $this->exclusionPolicy->method('hasEnrichmentRules')->willReturn(false);
        $exclusionFactory = self::createStub(ScanExclusionPolicyFactory::class);
        $exclusionFactory->method('current')->willReturnCallback(fn(): ScanExclusionPolicy => $this->exclusionPolicy);

        $ffprobe = self::createStub(FfprobeFallbackProber::class);
        $ffprobe->method('probe')->willReturn(Result::runtimeFailure('no ffprobe here'));

        $this->service = new MediaInfoService(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->config,
            $this->serviceLog ?? self::createStub(LoggerInterface::class),
            $this->resultHandler ?? self::createStub(ResultHandler::class),
            $this->repository,
            $this->parser,
            $this->commandRunner,
            $this->readPool(),
            ToolPaths::offPath(),
            $ffprobe,
            $exclusionFactory,
            new \App\Core\Files\PathAnswerWait(new \App\Core\Files\InProcessPathAnswerProbe(), self::createStub(\App\Core\Logging\LoggerInterface::class)),
            new \Tests\Support\Files\FixedHeldFileProbe(),
            new \Tests\Support\Realtime\RecordingMercurePublisher(),
            \Tests\Support\MediaInfo\StatisticsWriterReaders::off(self::createStub(\App\Core\Process\CommandRunner::class)),
        );
    }

    // The candidate list

    public function testAnEmptyIdListIsAZeroRunThatNeverAsksTheDatabase(): void
    {
        $this->repository->expects($this->never())->method('getLiveMediaFilesByIds');

        self::assertSame(
            ['processed' => 0, 'skipped' => 0, 'refreshed' => 0, 'failed' => 0, 'gone' => 0],
            $this->service->populateForMediaFileIds([]),
        );
    }

    /**
     * The de-dupe happens before chunking, not inside the repository call: that one only
     * ever sees a single chunk, so a repeated id straddling two chunks would be populated
     * twice.
     */
    public function testARepeatedIdIsAskedForOnlyOnce(): void
    {
        $asked = [];
        $this->repository->method('getLiveMediaFilesByIds')->willReturnCallback(
            function (array $ids) use (&$asked): array {
                $asked = array_merge($asked, $ids);

                return [];
            },
        );

        // The string is deliberate: ids reach this from a JSON body and from a query
        // string, so the int cast is part of what de-duplication depends on.
        /** @var array<int> $ids */
        $ids = [7, 7, 8, '7'];
        $this->service->populateForMediaFileIds($ids);

        self::assertSame([7, 8], $asked);
    }

    /**
     * `[]` from the chunk producer means EXHAUSTED, never "that chunk happened to be
     * empty". Rows really do vanish between the id query and the fetch. A delete, a move,
     * a sibling scan, and treating the first such chunk as the end of the run silently
     * skips every LATER chunk, which on a library-sized run is nearly all of the work.
     */
    public function testAnEmptyChunkIsSteppedOverRatherThanEndingTheRun(): void
    {
        $chunkSize = 5000;
        $liveId = $chunkSize + 1;
        $this->file($liveId);
        $this->repository->method('getLiveMediaFilesByIds')->willReturnCallback(
            fn(array $ids): array => in_array($liveId, $ids, true) ? [$this->row($liveId)] : [],
        );

        // Two chunks: the first resolves to nothing at all, the live row is in the second.
        $stats = $this->service->populateForMediaFileIds(range(1, $chunkSize + 1));

        self::assertSame(1, $stats['processed'], 'The second chunk must still be read.');
    }

    /**
     * The enrichment rules are applied at the one place every populate route converges, so
     * a rule cannot be honored on the scan's gap-fill and quietly ignored on a force pass.
     */
    public function testARowASuppressionRuleCoversIsDroppedBeforeAnythingIsRead(): void
    {
        $this->file(1);
        $this->file(2);
        $this->repository->method('getLiveMediaFilesByIds')->willReturn([$this->row(1), $this->row(2)]);
        $this->exclusionPolicy = $this->createMock(ScanExclusionPolicy::class);
        $this->exclusionPolicy->method('hasEnrichmentRules')->willReturn(true);
        $this->exclusionPolicy->method('suppressesEnrichment')->willReturnCallback(
            fn(string $path): bool => $path === $this->path(2),
        );

        $stats = $this->service->populateForMediaFileIds([1, 2], $this->stageHook());

        self::assertSame(1, $stats['processed']);
        self::assertSame([1], array_values(array_unique(array_column($this->stages, 0))));
    }

    /**
     *  Every suppressed row, not just the ones up to the first.
     *
     * The test above puts the only suppressed row LAST, so the filter's `continue` can be
     * a `break` and produce the identical answer. Measured 2026-09-02, both that and
     * "keep only the first surviving row" escaped. Either would turn a Tier-B enrichment
     * rule into one that stops applying partway through a chunk, and the symptom is a
     * handful of files that quietly get probed anyway: no error, no count, nothing in the
     * task log. Interleaving is what makes the assertion able to tell the difference.
     */
    public function testEverySuppressedRowIsDroppedNotJustTheOnesBeforeTheFirstSurvivor(): void
    {
        foreach ([1, 2, 3, 4] as $id) {
            $this->file($id);
        }
        $this->repository->method('getLiveMediaFilesByIds')->willReturn([
            $this->row(1), $this->row(2), $this->row(3), $this->row(4),
        ]);
        $this->exclusionPolicy = $this->createMock(ScanExclusionPolicy::class);
        $this->exclusionPolicy->method('hasEnrichmentRules')->willReturn(true);
        $this->exclusionPolicy->method('suppressesEnrichment')->willReturnCallback(
            fn(string $path): bool => in_array($path, [$this->path(1), $this->path(3)], true),
        );

        $stats = $this->service->populateForMediaFileIds([1, 2, 3, 4], $this->stageHook());

        self::assertSame(2, $stats['processed']);
        self::assertSame([2, 4], array_values(array_unique(array_column($this->stages, 0))));
    }

    public function testSuppressionIsNotConsultedAtAllWhenNoRuleIsConfigured(): void
    {
        $this->file(1);
        $this->repository->method('getLiveMediaFilesByIds')->willReturn([$this->row(1)]);
        $this->exclusionPolicy->expects($this->never())->method('suppressesEnrichment');

        self::assertSame(1, $this->service->populateForMediaFileIds([1])['processed']);
    }

    // The four counters

    public function testAStaleFileIsCountedAsRefreshedAndWrittenBack(): void
    {
        $this->file(1);
        $this->repository->method('getLiveMediaFilesByIds')->willReturn([$this->row(1)]);
        $this->repository->expects($this->once())->method('replaceRecord')->willReturn(Result::success('stored'));

        $stats = $this->service->populateForMediaFileIds([1]);

        self::assertSame(
            ['processed' => 1, 'skipped' => 0, 'refreshed' => 1, 'failed' => 0, 'gone' => 0],
            $stats,
        );
    }

    /**
     * A cached row whose size and mtime still match the file on disk is fresh. Nothing is
     * regenerated, and nothing is written.
     */
    public function testAFreshCacheIsSkippedWithoutRunningTheTool(): void
    {
        $path = $this->file(1);
        $this->repository->method('getLiveMediaFilesByIds')->willReturn([$this->row(1)]);
        $this->cachedGeneral(1, (int) filesize($path), (int) filemtime($path));
        $this->commandRunner->expects($this->never())->method('runWithTimeout');
        $this->repository->expects($this->never())->method('replaceRecord');

        self::assertSame(
            ['processed' => 1, 'skipped' => 1, 'refreshed' => 0, 'failed' => 0, 'gone' => 0],
            $this->service->populateForMediaFileIds([1]),
        );
    }

    /**
     * A move changes no byte, so the stored read goes to the moved file's new row and the tool never
     * runs. It stays behind when it no longer describes the file, or when there is none.
     *
     * @return iterable<string, array{int|null, int, bool}>
     */
    public static function storedReadsOfAMovedFile(): iterable
    {
        yield 'a read of the file as it is' => [0, 0, true];
        yield 'the size differs' => [1, 0, false];
        yield 'the modified time differs' => [0, -60, false];
        yield 'the file was never read' => [null, 0, false];
    }

    #[DataProvider('storedReadsOfAMovedFile')]
    public function testTheStoredReadFollowsAMovedFileWhileItDescribesIt(?int $sizeOff, int $mtimeOff, bool $follows): void
    {
        $path = $this->file(1);
        if ($sizeOff !== null) {
            $this->cachedGeneral(1, (int) filesize($path) + $sizeOff, (int) filemtime($path) + $mtimeOff);
        }
        $this->commandRunner->expects($this->never())->method('runWithTimeout');
        $this->repository->expects($follows ? $this->once() : $this->never())->method('relinkMediaFileId')
            ->with(1, 2)->willReturn(Result::successWithInt(3));

        self::assertSame($follows, $this->service->followMovedFile(1, 2, $path));
    }

    /** A link whose target moves later in the same run points at nothing for a moment. */
    public function testTheStoredReadWaitsForAFileThatIsNotThere(): void
    {
        $this->cachedGeneral(1, 5, 5);
        $this->repository->expects($this->never())->method('relinkMediaFileId');

        self::assertFalse($this->service->followMovedFile(1, 2, $this->tempDir . '/gone.mkv'));
    }

    /**
     * Both halves of the freshness comparison matter. A tool that rewrites a file in place
     * can leave the mtime alone while the size moves, and a copy can preserve the size
     * while the mtime moves. Either one means the cached probe describes a file that is
     * no longer there.
     */
    public function testACacheIsStaleWhenEitherTheSizeOrTheMtimeMoved(): void
    {
        $path = $this->file(1);
        $this->repository->method('getLiveMediaFilesByIds')->willReturn([$this->row(1)]);
        $this->cachedGeneral(1, (int) filesize($path) + 1, (int) filemtime($path));

        self::assertSame(1, $this->service->populateForMediaFileIds([1])['refreshed'], 'size moved');

        $this->cachedGeneral(1, (int) filesize($path), (int) filemtime($path) - 60);
        self::assertSame(1, $this->service->populateForMediaFileIds([1])['refreshed'], 'mtime moved');
    }

    /**
     * Force refresh ignores the freshness answer entirely, that is what the "Refresh
     * MediaInfo" button is for.
     */
    public function testAForcedRunRegeneratesEvenAFreshFile(): void
    {
        $path = $this->file(1);
        $this->repository->method('getLiveMediaFileIdsInScope')->willReturn([1]);
        $this->repository->method('getLiveMediaFilesByIds')->willReturn([$this->row(1)]);
        $this->cachedGeneral(1, (int) filesize($path), (int) filemtime($path));

        $normal = $this->service->populateForLibrary([$this->tempDir]);
        $forced = $this->service->populateForLibraryForceRefresh([$this->tempDir]);

        self::assertSame(1, $normal['skipped']);
        self::assertSame(1, $forced['refreshed']);
    }

    /**
     * `skipped` counts everything that was NOT refreshed, so a failure lands in both
     * `failed` and `skipped`, and a file gone before its read in both `gone` and `skipped`.
     * That is the arithmetic the summary line and the task result are built on,
     * processed = refreshed + skipped, and it is pinned here because "failures are skips
     * too" is the kind of thing a tidy-up would quietly change.
     */
    public function testAFileThatIsNoLongerOnDiskIsCountedAsGoneAndNotRefreshed(): void
    {
        // A row for a path that was deleted between the id query and the read, in a folder
        // that still answers, which is how a media manager's upgrade leaves it.
        $this->repository->method('getLiveMediaFilesByIds')->willReturn([$this->row(1)]);

        self::assertSame(
            ['processed' => 1, 'skipped' => 1, 'refreshed' => 0, 'failed' => 0, 'gone' => 1],
            $this->service->populateForMediaFileIds([1]),
        );
    }

    /** A file whose folder is gone too stays a failure, because an unmounted share looks the same. */
    public function testAFileWhoseFolderIsGoneTooIsCountedAsFailed(): void
    {
        $row = $this->row(1);
        $row['file_path'] = $this->tempDir . '/unmounted/' . basename($row['file_path']);
        $this->repository->method('getLiveMediaFilesByIds')->willReturn([$row]);

        self::assertSame(
            ['processed' => 1, 'skipped' => 1, 'refreshed' => 0, 'failed' => 1, 'gone' => 0],
            $this->service->populateForMediaFileIds([1]),
        );
    }

    public function testAToolThatWillNotRunIsCountedAsFailedRatherThanSkipped(): void
    {
        $this->file(1);
        $this->repository->method('getLiveMediaFilesByIds')->willReturn([$this->row(1)]);
        $this->commandRunner = $this->createMock(CommandRunner::class);
        $this->commandRunner->method('runWithTimeout')->willReturn(Result::commandFailure('mediainfo not found'));
        // Well-formed output behind a failed run: the exit code is the only thing that
        // says this answer is not to be trusted, so dropping that check would store a
        // record built from whatever a broken invocation happened to leave on stdout.
        $this->commandRunner->method('output')->willReturn('{"media":{"track":[]}}');
        $this->rebuildService();

        $stats = $this->service->populateForMediaFileIds([1]);

        self::assertSame(1, $stats['failed']);
        self::assertSame(0, $stats['refreshed'], 'A failure is never a refresh.');
    }

    public function testAFailedWriteIsCountedAsFailed(): void
    {
        $this->file(1);
        $this->repository = $this->createMock(MediaInfoRepository::class);
        $this->repository->method('findGeneralByMediaFileId')->willReturn(Result::successWithObject(new MediaInfoGeneral()));
        $this->repository->method('hasAnyTrackOrMusicRow')->willReturn(true);
        $this->repository->method('getLiveMediaFilesByIds')->willReturn([$this->row(1)]);
        $this->repository->method('replaceRecord')->willReturn(Result::databaseFailure('database is locked'));
        $this->rebuildService();

        self::assertSame(1, $this->service->populateForMediaFileIds([1])['failed']);
    }

    // The hooks

    /**
     * The scanner turns these into Mercure row updates, so the stage has to be the one
     * that actually happened: a skipped file reported as 'after' redraws a row that did
     * not change, and a failure reported as 'skipped' hides it entirely.
     */
    public function testThePerFileHookNamesTheStageThatActuallyHappened(): void
    {
        $fresh = $this->file(1);
        $this->file(2);
        $this->repository->method('getLiveMediaFilesByIds')->willReturn([
            $this->row(1), $this->row(2), $this->row(3),
        ]);
        $this->cachedGenerals[1] = new MediaInfoGeneral(
            mediaFileId: 1,
            sourceMtime: (int) filemtime($fresh),
            sourceSize: (int) filesize($fresh),
        );

        $this->service->populateForMediaFileIds([1, 2, 3], $this->stageHook());

        self::assertSame([
            [1, 'before'], [1, 'skipped'],
            [2, 'before'], [2, 'after'],
            // Id 3 has a row but no file on disk, in a folder that answers.
            [3, 'before'], [3, 'gone'],
        ], $this->stages);
    }

    /**
     * The consumer only ever sees one chunk at a time, so a caller's hook would restart at
     * zero on every boundary without the rebasing. The scan's progress bar would jump
     * back to 0% at every 5000 files.
     *
     * The first chunk's ids hold one live row of 5,000, and the other 4,999 leave the total,
     * so the run ends at the total it names rather than at 2 of 5,001.
     */
    public function testProgressIsReportedAgainstTheWholeRunNotTheChunk(): void
    {
        $chunkSize = 5000;
        $this->file(1);
        $this->file($chunkSize + 1);
        $this->repository->method('getLiveMediaFilesByIds')->willReturnCallback(
            fn(array $ids): array => in_array(1, $ids, true)
                ? [$this->row(1)]
                : [$this->row($chunkSize + 1)],
        );

        $this->repository->method('getLiveMediaFileIdsInScope')->willReturn(range(1, $chunkSize + 1));

        $progress = new RecordingWorkProgress();
        $this->service->populateForLibraryForceRefresh([], $progress);

        self::assertSame([[1, 2], [2, 2]], $progress->counts);
    }

    /**
     * A row an enrichment rule excludes leaves the total too, so a sync over a library with
     * excluded folders ends at 100 percent.
     */
    public function testAnExcludedRowLeavesTheRunTotal(): void
    {
        $this->file(1);
        $this->file(3);
        $this->repository->method('getLiveMediaFileIdsInScope')->willReturn([1, 2, 3]);
        $this->repository->method('getLiveMediaFilesByIds')->willReturn([$this->row(1), $this->row(2), $this->row(3)]);
        $this->exclusionPolicy = $this->createMock(ScanExclusionPolicy::class);
        $this->exclusionPolicy->method('hasEnrichmentRules')->willReturn(true);
        $this->exclusionPolicy->method('suppressesEnrichment')->willReturnCallback(
            fn(string $path): bool => $path === $this->path(2),
        );

        $progress = new RecordingWorkProgress();
        $this->service->populateForLibrary([], progress: $progress);

        self::assertSame([[1, 2], [2, 2]], $progress->counts);
    }

    /** The library scope is resolved to ids first, never to rows. */
    public function testALibraryRunResolvesItsScopeToIdsBeforeReadingAnyRow(): void
    {
        $this->repository->expects($this->once())
            ->method('getLiveMediaFileIdsInScope')
            ->with(['/media/movies'])
            ->willReturn([]);

        $this->service->populateForLibrary(['/media/movies']);
    }

    // Worker payloads



    /** An install without enrichment rules refreshes every selected file. */
    public function testNoEnrichmentRulesPreserveAllCandidateRows(): void
    {
        $this->file(1);
        $this->file(2);
        $this->repository->method('getLiveMediaFilesByIds')->willReturn([$this->row(1), $this->row(2)]);
        $this->exclusionPolicy->expects($this->never())->method('suppressesEnrichment');

        self::assertSame(
            ['processed' => 2, 'skipped' => 0, 'refreshed' => 2, 'failed' => 0, 'gone' => 0],
            $this->service->populateForMediaFileIds([1, 2], $this->stageHook()),
        );
        self::assertSame([[1, 'before'], [1, 'after'], [2, 'before'], [2, 'after']], $this->stages);
    }

    /** Sparse input keys and repeated IDs still reach the repository as a packed list. */
    public function testPopulationPacksDeduplicatedIdsBeforeFetching(): void
    {
        $this->repository->expects($this->once())->method('getLiveMediaFilesByIds')
            ->with([1, 2])->willReturn([]);
        self::assertSame(
            ['processed' => 0, 'skipped' => 0, 'refreshed' => 0, 'failed' => 0, 'gone' => 0],
            $this->service->populateForMediaFileIds([4 => 1, 9 => 1, 15 => 2]),
        );
    }

    /** A fresh parallel candidate carries its file identity and current source stats when forced. */
    public function testForcedParallelWorkItemCarriesEveryRequiredField(): void
    {
        $path = $this->file(1);
        $this->cachedGeneral(1, (int) filesize($path), (int) filemtime($path));
        $method = new \ReflectionMethod(MediaInfoService::class, 'buildParallelWorkItemFromRow');
        self::assertSame([
            'mediaFileId' => 1, 'filePath' => $path,
            'sourceSize' => (int) filesize($path), 'sourceMtime' => (int) filemtime($path),
        ], $method->invoke($this->service, 1, $path, [(int) filesize($path), (int) filemtime($path)], true));
    }

    // In-memory reads

    public function testAnInMemoryReadOfAMissingPathIsAFailureAndRunsNoTool(): void
    {
        $this->commandRunner->expects($this->never())->method('runWithTimeout');

        $result = $this->service->getMediaInfoForPathInMemory($this->path(99));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('File not found', $result->getMessage());
    }

    /**
     * A transient path is parsed straight off disk and never written. The whole point of
     * the in-memory read is that trash and temp outputs leave no mediainfo rows behind.
     */
    public function testAnInMemoryReadParsesTheFileAndPersistsNothing(): void
    {
        $path = $this->file(1);
        $this->repository->expects($this->never())->method('replaceRecord');

        $result = $this->service->getMediaInfoForPathInMemory($path);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $general = $result->getValue()->general;
        self::assertNotNull($general);
        self::assertSame((int) filesize($path), $general->sourceSize);
        self::assertSame(0, $general->mediaFileId, 'Untracked: there is no id to carry.');
    }

    // The parallel preparation pass

    /**
     * A single candidate row never goes parallel however many workers are configured.
     * Spawning a worker to read one file costs more than reading it.
     */
    public function testASingleRowStaysSerialWhateverTheWorkerCountSays(): void
    {
        $this->config = self::createStub(Config::class);
        $this->config->method('getMediaInfoWorkers')->willReturn(8);
        $this->file(1);
        $this->repository->method('getLiveMediaFilesByIds')->willReturn([$this->row(1)]);
        $this->rebuildService();

        self::assertSame(1, $this->service->populateForMediaFileIds([1])['refreshed']);
    }

    /**
     * The already-fresh files are filtered out during preparation, before anything is
     * dispatched. So a chunk in which every file is fresh costs no worker at all, and the
     * pool is never asked to run an empty batch.
     */
    public function testAParallelChunkOfEntirelyFreshFilesDispatchesNothing(): void
    {
        $this->config = self::createStub(Config::class);
        $this->config->method('getMediaInfoWorkers')->willReturn(4);
        foreach ([1, 2] as $id) {
            $path = $this->file($id);
            $this->cachedGeneral($id, (int) filesize($path), (int) filemtime($path));
        }
        $this->repository->method('getLiveMediaFilesByIds')->willReturn([$this->row(1), $this->row(2)]);
        $this->commandRunner->expects($this->never())->method('runWithTimeout');
        $this->rebuildService();

        self::assertSame(
            ['processed' => 2, 'skipped' => 2, 'refreshed' => 0, 'failed' => 0, 'gone' => 0],
            $this->service->populateForMediaFileIds([1, 2]),
        );
    }

    /**
     * A first chunk of entirely fresh files is not the end of the run. The next chunk is
     * prepared too, so a sync over a library whose first chunk is fresh still reaches the rest.
     */
    public function testAParallelRunWhoseFirstChunkIsFreshPreparesTheNextChunk(): void
    {
        $this->config = self::createStub(Config::class);
        $this->config->method('getMediaInfoWorkers')->willReturn(4);
        foreach ([1, 2] as $id) {
            $path = $this->file($id);
            $this->cachedGeneral($id, (int) filesize($path), (int) filemtime($path));
        }
        $this->rebuildService();
        $chunks = [[$this->row(3)]];
        $nextRows = static function () use (&$chunks): array {
            return array_shift($chunks) ?? [];
        };

        // Id 3 has no file, so its chunk counts it gone in preparation without a worker.
        self::assertSame(
            ['processed' => 3, 'skipped' => 3, 'refreshed' => 0, 'failed' => 0, 'gone' => 1],
            (new \ReflectionMethod(MediaInfoService::class, 'populateFromRowsParallel'))
                ->invoke($this->service, [$this->row(1), $this->row(2)], 4, null, false, null, $nextRows),
        );
    }

    /**
     * A run fed chunk by chunk keeps every configured worker, though its first chunk with
     * stale files has fewer of them. The pool keeps its count for the run, so the later chunks
     * would otherwise be read on as few workers as that chunk had files.
     */
    public function testAChunkedParallelRunKeepsEveryWorkerWhenItsFirstStaleChunkIsSmall(): void
    {
        // A stand-in mediainfo that prints nothing, so every read fails.
        $this->readProgram = MediaInfoReadPoolFactory::php('exit(0);');
        $this->config = self::createStub(Config::class);
        $this->config->method('getMediaInfoWorkers')->willReturn(4);
        foreach (range(1, 9) as $id) {
            $this->file($id);
        }
        $this->poolLog = $log = new \Tests\Support\Logging\SpyLogger();
        $this->rebuildService();
        $chunks = [array_map($this->row(...), range(2, 9))];
        $nextRows = static function () use (&$chunks): array {
            return array_shift($chunks) ?? [];
        };

        $stats = (new \ReflectionMethod(MediaInfoService::class, 'populateFromRowsParallel'))
            ->invoke($this->service, [$this->row(1)], 4, null, false, null, $nextRows);
        $lines = implode("\n", array_map(static fn(array $entry): string => is_string($entry['message']) ? $entry['message'] : '', $log->entries));
        preg_match_all('/up to (\d+) MediaInfo process/', $lines, $concurrency);

        self::assertSame(
            [['4'], ['processed' => 9, 'skipped' => 0, 'refreshed' => 0, 'failed' => 9, 'gone' => 0]],
            [$concurrency[1], $stats],
        );
    }

    /**
     * A chunked run's denominators grow with each chunk the feeder prepares. The apply
     * callback reads the grown count, so the payload line ends at `9/9` rather than `9/1`
     * and the progress hook ends at 9 of 9.
     */
    public function testAChunkedParallelRunReportsAgainstTheGrownTotals(): void
    {
        // A stand-in mediainfo that prints nothing, so every read fails.
        $this->readProgram = MediaInfoReadPoolFactory::php('exit(0);');
        $this->config = self::createStub(Config::class);
        $this->config->method('getMediaInfoWorkers')->willReturn(4);
        foreach (range(1, 9) as $id) {
            $this->file($id);
        }
        $this->serviceLog = $log = new \Tests\Support\Logging\SpyLogger();
        $this->rebuildService();
        $chunks = [array_map($this->row(...), range(2, 9))];
        $nextRows = static function () use (&$chunks): array {
            return array_shift($chunks) ?? [];
        };
        $reported = [];
        $onProgress = static function (int $processed, int $total) use (&$reported): void {
            $reported[] = $processed . '/' . $total;
        };

        (new \ReflectionMethod(MediaInfoService::class, 'populateFromRowsParallel'))
            ->invoke($this->service, [$this->row(1)], 4, null, false, $onProgress, $nextRows);
        $lines = implode("\n", array_map(static fn(array $entry): string => is_string($entry['message']) ? $entry['message'] : '', $log->entries));
        preg_match_all('#Applied payload progress: (\d+/\S+)#', $lines, $applied);

        self::assertSame(['9/9', '9/9'], [end($applied[1]), end($reported)]);
    }

    /**
     * The reads start once the first few files are checked, rather than once the caller's whole
     * chunk of up to 5,000 is, and the files after them are checked a few at a time while the
     * reads run. Checking a chunk on a slow share took a minute in which no read ran and a scan's
     * bar stood still, and checking a batch of 200 at a time took a second of every five in which
     * no new read started. The caller is told the count after each question.
     */
    public function testTheReadsStartOnceTheFirstFewFilesAreChecked(): void
    {
        $this->readProgram = MediaInfoReadPoolFactory::php('exit(0);');
        $this->config = self::createStub(Config::class);
        $this->config->method('getMediaInfoWorkers')->willReturn(4);
        $ids = range(1, 450);
        foreach ($ids as $id) {
            $this->file($id);
        }
        $events = [];
        $this->repository = $this->createMock(MediaInfoRepository::class);
        $this->repository->method('findGeneralByMediaFileId')->willReturnCallback(
            static function (int $id) use (&$events): Result {
                $events[] = 'checked';

                return Result::successWithObject(new MediaInfoGeneral());
            },
        );
        $this->repository->method('replaceRecord')->willReturn(Result::success('stored'));
        $this->repository->method('hasAnyTrackOrMusicRow')->willReturn(true);
        $this->repository->method('getLiveMediaFilesByIds')->willReturnCallback(
            fn(array $batch): array => array_map(fn(mixed $id): array => $this->row(Cast::toInt($id)), $batch),
        );
        $this->rebuildService();
        $told = [];

        $stats = $this->service->populateForMediaFileIds(
            $ids,
            static function (int $id, string $stage) use (&$events): void {
                if ($stage === 'before') {
                    $events[] = 'read';
                }
            },
            onChecked: static function (int $checked) use (&$told): void {
                $told[] = $checked;
            },
        );
        $firstRead = array_search('read', $events, true);

        self::assertSame(450, $stats['processed']);
        self::assertNotFalse($firstRead);
        self::assertLessThan(
            SettingsRegistry::MEDIAINFO_STAT_ASK_BATCH,
            count(array_filter(array_slice($events, 0, $firstRead), static fn(string $event): bool => $event === 'checked')),
            'The first read ends before a batch of 200 is checked.',
        );
        $steps = array_map(static fn(int $count, int $before): int => $count - $before, $told, [0, ...array_slice($told, 0, -1)]);
        self::assertSame(
            [SettingsRegistry::MEDIAINFO_STAT_TOP_UP_FILES, 450, SettingsRegistry::MEDIAINFO_STAT_TOP_UP_FILES],
            [$told[0] ?? null, end($told), max([0, ...$steps])],
            'The files are checked a few at a time, and every one of them is checked.',
        );
    }

    /**
     * A row whose file has vanished is dropped during preparation rather than queued, and is
     * counted gone, as the serial path counts it, so the closing count names it. Its hooks
     * fire there, so the caller's count of files reaches its total.
     */
    public function testAVanishedFileIsDroppedDuringParallelPreparation(): void
    {
        $this->config = self::createStub(Config::class);
        $this->config->method('getMediaInfoWorkers')->willReturn(4);
        $path = $this->file(1);
        $this->cachedGeneral(1, (int) filesize($path), (int) filemtime($path));
        $this->repository->method('getLiveMediaFilesByIds')->willReturn([$this->row(1), $this->row(2)]);
        $this->rebuildService();

        // Id 2 has no file: preparation reads its stats, fails, and counts it gone without
        // ever building a work item. So nothing is dispatched and no worker runs.
        self::assertSame(
            ['processed' => 2, 'skipped' => 2, 'refreshed' => 0, 'failed' => 0, 'gone' => 1],
            $this->service->populateForMediaFileIds([1, 2], $this->stageHook()),
        );
        self::assertSame([[1, 'before'], [1, 'skipped'], [2, 'before'], [2, 'gone']], $this->stages);
    }

    /**
     * With MediaInfo Workers on Automatic a run starts at 2 reads at once whatever the
     * processor allows, says in its log that it measures, and gives the task monitor a note.
     */
    public function testAnAutomaticRunStartsAtTwoReadsAndSaysThatItMeasures(): void
    {
        $this->config = self::createStub(Config::class);
        $this->config->method('getMediaInfoWorkers')->willReturn(8);
        $this->config->method('mediaInfoWorkersAreAutomatic')->willReturn(true);
        $this->readProgram = MediaInfoReadPoolFactory::php('exit(0);');
        $rows = [];
        foreach ([1, 2, 3, 4] as $id) {
            $this->file($id);
            $rows[] = $this->row($id);
        }
        $this->repository->method('getLiveMediaFilesByIds')->willReturn($rows);
        $this->poolLog = $log = new \Tests\Support\Logging\SpyLogger();
        $this->rebuildService();
        self::assertNull($this->service->readPaceNote(), 'Nothing is measured before a run.');

        $this->service->populateForMediaFileIds([1, 2, 3, 4]);

        self::assertSame('measuring with 2 reads at once', $this->service->readPaceNote());
        self::assertNotSame([], array_filter(
            $log->messagesAt(\App\Core\Models\LogLevel::Verbose),
            static fn(string $line): bool => str_contains($line, 'with up to 4 MediaInfo process(es) at once')
                && str_contains($line, 'Automatic reads MediaInfo from 2 files at once and is still measuring whether another number is faster.'),
        ));
    }

    /** A number of MediaInfo Workers set by hand stays fixed: nothing is measured and no note is given. */
    public function testANumberSetByHandIsNotMeasured(): void
    {
        $this->config = self::createStub(Config::class);
        $this->config->method('getMediaInfoWorkers')->willReturn(8);
        $this->config->method('mediaInfoWorkersAreAutomatic')->willReturn(false);
        $this->readProgram = MediaInfoReadPoolFactory::php('exit(0);');
        $rows = [];
        foreach ([1, 2, 3, 4] as $id) {
            $this->file($id);
            $rows[] = $this->row($id);
        }
        $this->repository->method('getLiveMediaFilesByIds')->willReturn($rows);
        $this->poolLog = $log = new \Tests\Support\Logging\SpyLogger();
        $this->rebuildService();

        $this->service->populateForMediaFileIds([1, 2, 3, 4]);

        self::assertNull($this->service->readPaceNote());
        self::assertSame([], array_filter(
            $log->messagesAt(\App\Core\Models\LogLevel::Verbose),
            static fn(string $line): bool => str_contains($line, 'Automatic'),
        ));
    }

    /**
     * Force refresh reaches the parallel preparation too: a fresh file still becomes a
     * work item, which is the whole difference between the button and a normal run.
     */
    public function testAForcedParallelRunQueuesEvenTheFreshFiles(): void
    {
        $this->config = self::createStub(Config::class);
        $this->config->method('getMediaInfoWorkers')->willReturn(4);
        foreach ([1, 2] as $id) {
            $path = $this->file($id);
            $this->cachedGeneral($id, (int) filesize($path), (int) filemtime($path));
        }
        $this->repository->method('getLiveMediaFileIdsInScope')->willReturn([1, 2]);
        $this->repository->method('getLiveMediaFilesByIds')->willReturn([$this->row(1), $this->row(2)]);
        $this->rebuildService();

        $stats = $this->service->populateForLibraryForceRefresh([$this->tempDir]);

        // Nothing was pre-skipped, so both files reached the dispatch step rather than
        // being filtered out as fresh.
        self::assertSame(0, $stats['skipped']);
    }

    /**
     * A file whose read timed out in the pool is read again once the pool is done, after its
     * folder answers, and counts as refreshed. The pool runs a stand-in mediainfo that hangs,
     * on a clock a hundred times fast, so each read passes its deadline in under a second.
     */
    public function testAParallelTimeoutIsReadAgainAfterThePoolAndCounted(): void
    {
        $this->readProgram = MediaInfoReadPoolFactory::php('sleep(30);');
        $this->readClock = new FastMonotonicClock(100.0);
        $this->config = self::createStub(Config::class);
        $this->config->method('getMediaInfoWorkers')->willReturn(2);
        $this->file(1);
        $this->file(2);
        $this->repository->method('getLiveMediaFileIdsInScope')->willReturn([1, 2]);
        $this->repository->method('getLiveMediaFilesByIds')->willReturn([$this->row(1), $this->row(2)]);
        $this->rebuildService();

        $stats = $this->service->populateForLibraryForceRefresh([$this->tempDir]);

        self::assertSame(['processed' => 2, 'skipped' => 0, 'refreshed' => 2, 'failed' => 0, 'gone' => 0], $stats);
    }

    /**
     * A pool that cannot start mediainfo fails. The files it did not read count as failed and
     * the failure is logged, so the run does not close on a summary that reads as complete
     * with nothing failed.
     */
    public function testAPoolThatCannotStartMediaInfoLeavesItsUnreadFilesCountedAsFailed(): void
    {
        $this->readsWithoutMediaInfo = true;
        $this->config = self::createStub(Config::class);
        $this->config->method('getMediaInfoWorkers')->willReturn(2);
        $this->file(1);
        $this->file(2);
        $this->repository->method('getLiveMediaFileIdsInScope')->willReturn([1, 2]);
        $this->repository->method('getLiveMediaFilesByIds')->willReturn([$this->row(1), $this->row(2)]);
        $this->serviceLog = $log = new \Tests\Support\Logging\SpyLogger();
        $logged = [];
        $handler = self::createStub(ResultHandler::class);
        $handler->method('log')->willReturnCallback(static function (Result $result) use (&$logged): void {
            if ($result->isFailure()) {
                $logged[] = $result->getMessage();
            }
        });
        $this->resultHandler = $handler;
        $this->rebuildService();

        $stats = $this->service->populateForLibraryForceRefresh([$this->tempDir]);

        self::assertSame(['processed' => 2, 'skipped' => 0, 'refreshed' => 0, 'failed' => 2, 'gone' => 0], $stats);
        self::assertCount(1, array_filter($logged, static fn(string $message): bool => str_contains($message, 'MediaInfo')));
        self::assertContains(
            'MediaInfo could not be started, so 2 of 2 files were not read. They count as failed.',
            $log->messagesAt(\App\Core\Models\LogLevel::Warning),
        );
    }

    // Helpers

    /** The pool is final, so a real one over the test's config stands in. */
    private function readPool(): MediaInfoReadPool
    {
        $logger = $this->poolLog ?? self::createStub(LoggerInterface::class);
        if ($this->readsWithoutMediaInfo) {
            return MediaInfoReadPoolFactory::withoutMediaInfo($this->config, $logger);
        }

        return MediaInfoReadPoolFactory::reading($this->config, $logger, $this->readProgram, $this->readClock);
    }

    /**
     * A file MediaInfo reads as describing nothing, which ffprobe cannot read either, takes the
     * unreadable verdict and counts as a failure, so the closing line's count is true.
     */
    public function testARecordDescribingNothingIsAVerdictCountedAsAFailure(): void
    {
        $this->file(1);
        $this->repository->method('getLiveMediaFilesByIds')->willReturn([$this->row(1)]);
        $this->parser = self::createStub(MediaInfoJsonParser::class);
        $this->parser->method('parse')->willReturnCallback(
            static fn(array $json, int $mediaFileId, int $sourceMtime, int $sourceSize): MediaInfoRecord
                => new MediaInfoRecord(new MediaInfoGeneral(mediaFileId: $mediaFileId, sourceMtime: $sourceMtime, sourceSize: $sourceSize)),
        );
        $this->rebuildService();

        $stats = $this->service->populateForMediaFileIds([1]);

        self::assertSame([1, 0, 1], [$stats['processed'], $stats['refreshed'], $stats['failed']]);
    }

    /**
     * A folder this account cannot open warns once per populate run and names the folder, and
     * each further file in it is a verbose line.
     */
    public function testAFolderThisAccountCannotOpenWarnsOncePerRun(): void
    {
        $method = new \ReflectionMethod(MediaInfoService::class, 'unopenableFolderFailure');
        (new \ReflectionProperty(MediaInfoService::class, 'reportedFolders'))->setValue($this->service, []);

        /** @var list<Result<never>> $results */
        $results = [
            $method->invoke($this->service, '/media/Locked/a.mkv', '/media/Locked'),
            $method->invoke($this->service, '/media/Locked/b.mkv', '/media/Locked'),
            $method->invoke($this->service, '/media/Other/c.mkv', '/media/Other'),
        ];

        self::assertSame(
            [LogLevel::Warning, LogLevel::Verbose, LogLevel::Warning],
            array_map(static fn(Result $result): LogLevel => $result->getLogLevel(), $results),
        );
        self::assertStringContainsString(
            'MediaInfo cannot read the files in /media/Locked, because this account is not allowed to open that folder.',
            $results[0]->getMessage(),
        );
    }

    /**
     * Nothing can be said about a file in a folder this account cannot list, so it is a counted
     * failure and never one that went away. This holds on every system, with an access entry on
     * Windows and mode 000 elsewhere.
     */
    public function testAFileNotFoundInAFolderThisAccountCannotListIsACountedFailure(): void
    {
        $folder = $this->tempDir . '/Closed';
        mkdir($folder);
        $this->repository->method('getLiveMediaFilesByIds')->willReturn([['id' => 1, 'file_path' => $folder . '/a.mkv', 'file_size' => 0, 'file_mtime' => 0]]);
        try {
            $this->denyRead($folder, 'RD');
            $stats = $this->service->populateForMediaFileIds([1]);
        } finally {
            $this->liftReadDenials();
            chmod($folder, 0o777);
        }

        self::assertSame(['processed' => 1, 'skipped' => 1, 'refreshed' => 0, 'failed' => 1, 'gone' => 0], $stats);
    }

    /** On a real POSIX filesystem, a file in a folder of mode 000 is a counted failure, and the run's memory ends with it. */
    public function testAFileInAFolderOfModeZeroIsACountedFailure(): void
    {
        if (PHP_OS_FAMILY === 'Windows' || !function_exists('posix_geteuid') || posix_geteuid() === 0) {
            self::markTestSkipped('Needs POSIX permissions and an account that is not root; the lab runs this on Linux.');
        }
        mkdir($this->tempDir . '/Locked');
        $path = $this->tempDir . '/Locked/a.mkv';
        file_put_contents($path, 'x');
        chmod($this->tempDir . '/Locked', 0);
        $this->repository->method('getLiveMediaFilesByIds')->willReturn([['id' => 1, 'file_path' => $path, 'file_size' => 0, 'file_mtime' => 0]]);
        try {
            $stats = $this->service->populateForMediaFileIds([1]);
        } finally {
            chmod($this->tempDir . '/Locked', 0o777);
        }

        self::assertSame([1, 0, 1], [$stats['processed'], $stats['refreshed'], $stats['failed']]);
        self::assertNull((new \ReflectionProperty(MediaInfoService::class, 'reportedFolders'))->getValue($this->service));
    }

    /**
     * Preparing the pool's work stats each file, and a Windows share that went silent fails
     * that stat at once. The file is read once its folder answers, rather than counted failed
     * before the pool starts.
     */
    public function testAFileWhoseStatFailedOnASilentShareIsReadOnceItAnswers(): void
    {
        $path = $this->path(1);
        $probe = new class ($path) implements PathAnswerProbe {
            public function __construct(private readonly string $path) {}

            public function await(array $paths, float $patienceSeconds, \Closure $onSilence, float $startSeconds = SettingsRegistry::CHILD_START_SECONDS): PathAnswers
            {
                if (!is_file($this->path)) {
                    $onSilence($paths[0], $patienceSeconds);
                    file_put_contents($this->path, 'the share answers again');
                }

                return PathAnswers::answered();
            }
        };
        $this->service = $this->serviceWithProbe($probe);

        $prepared = (new \ReflectionMethod(MediaInfoService::class, 'prepareParallelWorkItems'))->invoke($this->service, [$this->row(1)], true);

        self::assertIsArray($prepared);
        self::assertSame(
            [['processed' => 1, 'skipped' => 0, 'refreshed' => 1, 'failed' => 0, 'gone' => 0], []],
            [$prepared['stats'], $prepared['workItems']],
        );
    }

    private function serviceWithProbe(PathAnswerProbe $probe): MediaInfoService
    {
        $exclusionFactory = self::createStub(ScanExclusionPolicyFactory::class);
        $exclusionFactory->method('current')->willReturnCallback(fn(): ScanExclusionPolicy => $this->exclusionPolicy);
        $ffprobe = self::createStub(FfprobeFallbackProber::class);
        $ffprobe->method('probe')->willReturn(Result::runtimeFailure('no ffprobe here'));

        return new MediaInfoService(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->config,
            $this->serviceLog ?? self::createStub(LoggerInterface::class),
            $this->resultHandler ?? self::createStub(ResultHandler::class),
            $this->repository,
            $this->parser,
            $this->commandRunner,
            $this->readPool(),
            ToolPaths::offPath(),
            $ffprobe,
            $exclusionFactory,
            new \App\Core\Files\PathAnswerWait($probe, self::createStub(\App\Core\Logging\LoggerInterface::class)),
            new \Tests\Support\Files\FixedHeldFileProbe(),
            new \Tests\Support\Realtime\RecordingMercurePublisher(),
            \Tests\Support\MediaInfo\StatisticsWriterReaders::off(self::createStub(\App\Core\Process\CommandRunner::class)),
        );
    }

    private function rebuildService(): void
    {
        $exclusionFactory = self::createStub(ScanExclusionPolicyFactory::class);
        $exclusionFactory->method('current')->willReturnCallback(fn(): ScanExclusionPolicy => $this->exclusionPolicy);
        $ffprobe = self::createStub(FfprobeFallbackProber::class);
        $ffprobe->method('probe')->willReturn(Result::runtimeFailure('no ffprobe here'));

        $this->service = new MediaInfoService(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->config,
            $this->serviceLog ?? self::createStub(LoggerInterface::class),
            $this->resultHandler ?? self::createStub(ResultHandler::class),
            $this->repository,
            $this->parser,
            $this->commandRunner,
            $this->readPool(),
            ToolPaths::offPath(),
            $ffprobe,
            $exclusionFactory,
            new \App\Core\Files\PathAnswerWait(new \App\Core\Files\InProcessPathAnswerProbe(), self::createStub(\App\Core\Logging\LoggerInterface::class)),
            new \Tests\Support\Files\FixedHeldFileProbe(),
            new \Tests\Support\Realtime\RecordingMercurePublisher(),
            \Tests\Support\MediaInfo\StatisticsWriterReaders::off(self::createStub(\App\Core\Process\CommandRunner::class)),
        );
    }

    /** @return callable(int, string): void */
    private function stageHook(): callable
    {
        return function (int $mediaFileId, string $stage): void {
            $this->stages[] = [$mediaFileId, $stage];
        };
    }

    private function cachedGeneral(int $mediaFileId, int $size, int $mtime): void
    {
        $this->cachedGenerals[$mediaFileId] = new MediaInfoGeneral(
            mediaFileId: $mediaFileId,
            sourceMtime: $mtime,
            sourceSize: $size,
        );
    }

    private function path(int $id): string
    {
        return $this->tempDir . '/file-' . $id . '.mkv';
    }

    private function file(int $id): string
    {
        $path = $this->path($id);
        file_put_contents($path, str_repeat('x', 16 + $id));

        return $path;
    }

    /** @return array{id: int, file_path: string, file_size: int, file_mtime: int} */
    private function row(int $id): array
    {
        return ['id' => $id, 'file_path' => $this->path($id), 'file_size' => 0, 'file_mtime' => 0];
    }
}
