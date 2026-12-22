<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Services;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Files\WritePolicy;
use App\Core\Logging\ConsoleSink;
use App\Core\Logging\LogClock;
use App\Core\Logging\Logger;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogThreshold;
use App\Core\Logging\TaskLogCapture;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Factories\EpisodeParserFactory;
use App\Library\Factories\LibraryOptionsFactory;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Files\MediaWriteTransaction;
use App\Library\FileUse\FileUseInspector;
use App\Library\Identity\FilePlace;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\MediaItemIdentityResolver;
use App\Library\Identity\MovedTitleClaims;
use App\Library\Libraries\FolderGroupCountCacheRepository;
use App\Library\Models\MediaFile;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\EdgeHashProcessor;
use App\Library\Scanner\EdgeHashReader;
use App\Library\Scanner\EpisodeParser;
use App\Library\Scanner\FilmDiscTrees;
use App\Library\Scanner\FilmFileRoleParser;
use App\Library\Scanner\MediaKindEntryParsers;
use App\Library\Scanner\ScannedFile;
use App\Library\Scanner\SeriesEntryParser;
use App\Library\Scanner\TitleMetadataParser;
use App\Library\Services\LiveFileRegistrar;
use App\Library\ValueObjects\LibraryScanOptions;
use App\Library\ValueObjects\TitleMetadata;
use App\Library\ValueObjects\TitleResolution;
use App\MediaInfo\Services\FilterEvaluator;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Batch\Contracts\ProcessorInterface;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Processors\BatchItemProcessor;
use App\Tasks\Batch\Processors\GroupCompletionTracker;
use App\Tasks\Batch\Processors\OutputFileReconciler;
use App\Tasks\Batch\Progress\DeferredResolutionBuffer;
use App\Tasks\Batch\Progress\NullBatchProgressListener;
use App\Tasks\Batch\Progress\TaskRowMutationDispatcher;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\History\TaskRunHistory;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Execution\TaskPacing;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Logging\BatchLogPresenter;
use App\Tasks\Logging\TaskLogRepository;
use App\Tasks\Staging\StagedOutputHolder;
use App\Tasks\Staging\StagingSkips;
use App\Tasks\Staging\StagingSkipSet;
use App\Web\Models\MediaQueryState;
use App\Web\Models\MediaTableRow;
use App\Web\Query\FolderGroupQueryBuilder;
use App\Web\Query\FolderSetMaterializer;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Query\TransientCountMemo;
use App\Web\Repositories\FolderInterleavedPaginator;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use Tests\Support\Files\FileLookup;
use Tests\Support\Files\FileRowLookup;
use Tests\Support\Library\BuildsTitleMakingFileRules;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\RunOptionsFactory;
use Tests\Support\TitleTagPolicyFixture;
use Tests\Support\Web\RowHydratorFactory;
use Tests\Support\Web\SeedsMediaTableRows;

/**
 * The registrar is the single home for inserting a new media_files row with
 * correct identity. These lock in that both entry points reach the same
 * behavior: the shared core ({@see LiveFileRegistrar::insertNewFileRow()})
 * resolves title + episode-aware item, and register() reaches parity with the
 * scanner (parsed title metadata + edge hash + episode-aware item).
 */
#[AllowMockObjectsWithoutExpectations]
final class LiveFileRegistrarTest extends LibraryMutationDatabaseTest
{
    use BuildsTitleMakingFileRules;

    use SeedsMediaTableRows;
    use \Tests\Support\Temp\CreatesTemporaryDirectories;

    private FolderGroupCountCacheRepository $folderCounts;
    private MediaFileRepository&MockObject $repo;
    private MediaFileLifecycleRepository&MockObject $lifecycleRepo;
    private MediaItemIdentityResolver&MockObject $resolver;
    private TitleMetadataParser&MockObject $titleParser;
    private EdgeHashProcessor&Stub $edgeHash;
    /** @var Result<string> */
    private Result $hash;
    /** How often the file was read for its hash. */
    private int $reads = 0;
    private MediaWriteTransaction&MockObject $writeTransaction;
    /**
     * The logger behind a REAL ResultHandler. See the twin in FileChangeClassifierTest.
     * A file the processor cannot fingerprint must be logged at WARNING, not Error.
     */
    private LoggerInterface&MockObject $resultLogger;

    protected function setUp(): void
    {
        parent::setUp();
        self::assertSucceeded((new CacheSchema($this->logger))->ensure($this->db));
        $this->folderCounts = new FolderGroupCountCacheRepository($this->main, $this->logger, $this->factory);
        $this->repo = $this->createMock(MediaFileRepository::class);
        // No live row lists a path until the test says so, as a new file's insert first asks.
        $this->repo->method('liveRowOfPath')->willReturn(FileRowLookup::found(null));
        $this->lifecycleRepo = $this->createMock(MediaFileLifecycleRepository::class);
        $this->resolver = $this->createMock(MediaItemIdentityResolver::class);
        $this->titleParser = $this->createMock(TitleMetadataParser::class);
        $this->hash = Result::successWithString('edgehashvalue');
        $this->edgeHash = self::createStub(EdgeHashProcessor::class);
        $this->edgeHash->method('calculate')->willReturnCallback(function (): Result {
            $this->reads++;

            return $this->hash;
        });
        $this->writeTransaction = $this->createMock(MediaWriteTransaction::class);
        $this->resultLogger = $this->createMock(LoggerInterface::class);
        // Execute the write closure inline so the test exercises the real body.
        $this->writeTransaction->method('run')->willReturnCallback(static fn(callable $op): mixed => $op());
    }

    private function makeRegistrar(?MovedTitleClaims $movedTitles = null): LiveFileRegistrar
    {
        return new LiveFileRegistrar(
            $this->repo,
            $this->lifecycleRepo,
            $this->resolver,
            $this->titleParser,
            new EdgeHashReader($this->edgeHash, new ResultHandler($this->resultLogger)),
            $this->writeTransaction,
            self::createStub(LoggerInterface::class),
            new ResultHandler($this->resultLogger),
            self::titleMakingFileRule(),
            self::idleUntitledFileAdopter(),
            movedTitleClaims: $movedTitles,
        );
    }

    // lastKnown: a file that is gone

    public function testAGoneFileAnswersItsLiveRowThenItsLastRowAndRegistersNothing(): void
    {
        $this->repo->expects(self::exactly(3))->method('findLiveFileByPath')->willReturnCallback(FileRowLookup::answering(static fn(string $path): ?array => $path === '/lib/live.mkv' ? ['media_file_id' => 4] : null, ));
        $this->repo->expects(self::exactly(2))->method('findMediaFileIdentityByPath')->willReturnCallback(FileRowLookup::answering(static fn(string $path): ?array => $path === '/lib/consumed.mkv' ? ['id' => 7, 'media_item_id' => 3] : null, ));
        $this->lifecycleRepo->expects(self::never())->method('insertMediaFile');
        $registrar = $this->makeRegistrar();

        self::assertSame(['media_file_id' => 4], $registrar->lastKnown('/lib/live.mkv'));
        self::assertSame(['media_file_id' => 7, 'media_item_id' => 3], $registrar->lastKnown('/lib/consumed.mkv'));
        self::assertNull($registrar->lastKnown('/lib/unknown.mkv'));
    }

    // insertNewFileRow: the shared core

    public function testInsertNewFileRowResolvesTitleAndItemThenInserts(): void
    {
        $metadata = new TitleMetadata('/lib/Show', 'Show', 2026, null, null);
        $this->resolver->expects(self::once())->method('resolveTitleId')
            ->with('/lib/Show', $metadata, self::anything())
            ->willReturn(new TitleResolution(93713, true));
        $this->resolver->expects(self::once())->method('resolveItemIdForEntries')
            ->with(93713, MediaKind::Series, 1, [1], self::anything())->willReturn(900);
        $this->lifecycleRepo->expects(self::once())->method('insertMediaFile')
            ->with(900, '/lib/Show - S01E01.mkv', 'Show - S01E01.mkv', 'mkv', 1234, 'edge', 99, self::anything())
            ->willReturn(\App\Core\Models\Result::successWithInt(42));

        $scanned = $this->scannedFile('/lib/Show - S01E01.mkv', '/lib/Show', 'edge', 1234, 99)
            ->withParsedMetadata($metadata, MediaKind::Series, 1, [1], '2026-07-07T00:00:00Z');

        $row = self::assertSucceeded($this->makeRegistrar()->insertNewFileRow($scanned));

        self::assertSame(42, $row->mediaFileId);
        self::assertSame(900, $row->mediaItemId);
        self::assertSame(93713, $row->titleId);
        self::assertTrue($row->titleExistedBefore);
    }

    public function testInsertNewFileRowSkipsTitleResolutionForKnownTitleId(): void
    {
        // A per-scan cache hit: title resolution is skipped entirely.
        $this->resolver->expects(self::never())->method('resolveTitleId');
        $this->resolver->expects(self::once())->method('resolveItemIdForEntries')
            ->with(555, MediaKind::Movie, null, [], self::anything())->willReturn(700);
        $this->lifecycleRepo->method('insertMediaFile')->willReturn(\App\Core\Models\Result::successWithInt(8));

        $scanned = $this->scannedFile('/lib/Movie/x.mkv', '/lib/Movie', null, 10, 20)
            ->withParsedMetadata(new TitleMetadata('/lib/Movie', 'Movie', null, null, null), MediaKind::Movie, null, [], '2026-07-07T00:00:00Z');

        $row = self::assertSucceeded($this->makeRegistrar()->insertNewFileRow($scanned, 555));

        self::assertSame(8, $row->mediaFileId);
        self::assertSame(555, $row->titleId);
        self::assertTrue($row->titleExistedBefore, 'A known (cached) title id is treated as already existing.');
    }

    /** A renamed file hands its earlier row to the one rule, whose line of the row goes to the new place. */
    public function testARenamedFileGoesOnWithTheLineOfItsEarlierRow(): void
    {
        $this->repo->expects(self::once())->method('findFileById')->with(31)->willReturn(FileLookup::found(new MediaFile(31, 17, 1, '/lib/Movie/Trailers/Old.mkv', 'Old.mkv', 'mkv', 10, null, 20, null, null, '2026-10-01 00:00:00')));
        $this->resolver->method('titleIdOfItem')->willReturn(Result::successWithInt(555));
        $this->resolver->method('entriesOfItem')->willReturn(Result::successWithArray([]));
        $this->resolver->expects(self::once())->method('resolveItemIdForEntries')
            ->with(555, MediaKind::Movie, null, [], '2026-10-29 00:00:00', 'mkv', [], '/lib/Movie/Trailers/Teaser.mkv', '/lib/Movie', 31, false)->willReturn(17);
        $this->lifecycleRepo->expects(self::once())->method('insertMediaFile')
            ->with(17, self::anything(), self::anything(), self::anything(), self::anything(), self::anything(), self::anything(), self::anything())
            ->willReturn(Result::successWithInt(32));

        $scanned = $this->scannedFile('/lib/Movie/Trailers/Teaser.mkv', '/lib/Movie', null, 10, 20)
            ->withParsedMetadata(new TitleMetadata('/lib/Movie', 'Movie', null, null, null), MediaKind::Movie, null, [], '2026-10-29 00:00:00');

        $row = self::assertSucceeded($this->makeRegistrar()->insertNewFileRow($scanned, 555, 31));
        self::assertSame([17, 0], [$row->mediaItemId, $row->leftTitleId]);
    }

    /** A read that fails registers nothing, because a new line would part the file from its history. */
    public function testARenamedFileWhoseEarlierRowIsNotReadIsNotRegistered(): void
    {
        $this->repo->method('findFileById')->willReturn(FileLookup::failed());
        $this->resolver->expects(self::never())->method('resolveItemIdForEntries');
        $this->lifecycleRepo->expects(self::never())->method('insertMediaFile');

        $scanned = $this->scannedFile('/lib/Movie/New.mkv', '/lib/Movie', null, 10, 20)
            ->withParsedMetadata(new TitleMetadata('/lib/Movie', 'Movie', null, null, null), MediaKind::Movie, null, [], '2026-10-29 00:00:00');

        self::assertTrue($this->makeRegistrar()->insertNewFileRow($scanned, 555, 31)->isFailure());
    }

    public function testInsertNewFileRowInsertsNothingWhenTheTitleIsRefused(): void
    {
        $this->resolver->method('resolveTitleId')->willReturn(new TitleResolution(0, false));
        $this->resolver->expects(self::never())->method('resolveItemIdForEntries');
        $this->lifecycleRepo->expects(self::never())->method('insertMediaFile');

        $scanned = $this->scannedFile('/elsewhere/x.srt', '', null, 10, 20)
            ->withParsedMetadata(new TitleMetadata('', '', null, null, null), null, null, [], '2026-07-07T00:00:00Z');

        $result = $this->makeRegistrar()->insertNewFileRow($scanned);

        self::assertTrue($result->isDatabaseFailure());
    }

    // register: the on-the-fly front door

    /** A refused insert keeps the database failure and creates no registered identity. */
    public function testInsertNewFileRowPropagatesTheDatabaseRefusal(): void
    {
        $failure = Result::databaseFailure('insert refused');
        $this->resolver->method('resolveTitleId')->willReturn(new TitleResolution(100, true));
        $this->resolver->method('resolveItemIdForEntries')->willReturn(200);
        $this->lifecycleRepo->method('insertMediaFile')->willReturn($failure);
        $this->resultLogger->expects(self::once())->method('log')
            ->with(LogLevel::Error, self::stringContains('insert refused'));
        $scanned = $this->scannedFile('/lib/Movie/a.mkv', '/lib/Movie', null, 10, 20)
            ->withParsedMetadata(new TitleMetadata('/lib/Movie', 'Movie', null, null, null), MediaKind::Movie, null, [], '2026-10-08 00:00:00');

        self::assertSame($failure, $this->makeRegistrar()->insertNewFileRow($scanned));
    }

    /** A failed registration returns no row and never announces an inserted file. */
    public function testRegisterDoesNotRefetchOrAnnounceARefusedInsert(): void
    {
        $this->repo->expects(self::once())->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->titleParser->method('parse')->willReturn(new TitleMetadata('/lib/Movie', 'Movie', null, null, null));
        $this->resolver->method('parseFileEntries')->willReturn([MediaKind::Movie, null, []]);
        $this->resolver->method('resolveTitleId')->willReturn(new TitleResolution(100, true));
        $this->resolver->method('resolveItemIdForEntries')->willReturn(200);
        $this->lifecycleRepo->method('insertMediaFile')->willReturn(Result::databaseFailure('insert refused'));
        $inserted = [];

        $row = $this->makeRegistrar()->register('/lib/Movie/a.mkv', '/lib/Movie', static function (int $id) use (&$inserted): void {
            $inserted[] = $id;
        });

        self::assertSame([null, []], [$row, $inserted]);
    }

    /**
     * An empty title path is a file outside every library. It is refused before the lookup,
     * so neither a new row nor the row of the one title stored with an empty path is returned.
     */
    public function testRegisterRefusesAnEmptyTitlePathAndWritesNothing(): void
    {
        $this->repo->expects(self::never())->method('findLiveFileByPath');
        $this->writeTransaction->expects(self::never())->method('run');
        $this->lifecycleRepo->expects(self::never())->method('insertMediaFile');
        $this->resolver->expects(self::never())->method('resolveTitleId');

        self::assertNull($this->makeRegistrar()->register('/elsewhere/corpus/x.srt', ''));
    }

    /**
     * A file in the output temp folder beside a video is a task's output that waits in Staged
     * Files, which no scan reads, so a run that edits it registers no row for it and lists no
     * subtitle on the New Subtitles page for a file that Accept moves away.
     */
    public function testAFileThatWaitsInTheOutputTempFolderIsNotRegistered(): void
    {
        $this->repo->expects(self::never())->method('findLiveFileByPath');
        $this->writeTransaction->expects(self::never())->method('run');
        $this->lifecycleRepo->expects(self::never())->method('insertMediaFile');

        self::assertNull($this->makeRegistrar()->register('/lib/Movie (2026)/.tmp/Movie (2026).1fe26825.srt', '/lib/Movie (2026)'));
    }

    /**
     * A file whose row the database did not answer about is not registered, because a second
     * live row would list the path twice.
     */
    public function testARowReadThatFailsRegistersNothing(): void
    {
        $this->repo->method('findLiveFileByPath')->willReturn(FileRowLookup::failed());
        $this->lifecycleRepo->expects(self::never())->method('insertMediaFile');
        $this->resolver->expects(self::never())->method('parseFileEntries');
        $this->titleParser->expects(self::never())->method('parse');

        self::assertNull($this->makeRegistrar()->register('/lib/Show/x.mkv', '/lib/Show'));
    }

    /** A gone file whose records the database did not answer about has no identity, and the failure is logged. */
    public function testAGoneFileWhoseReadFailsAnswersNoRowAndLogsIt(): void
    {
        $this->repo->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->repo->method('findMediaFileIdentityByPath')->willReturn(FileRowLookup::failed());
        $this->resultLogger->expects(self::once())->method('log')->with(LogLevel::Error);

        self::assertNull($this->makeRegistrar()->lastKnown('/lib/consumed.mkv'));
    }

    public function testReturnsExistingRowWithoutRegistering(): void
    {
        $this->repo->method('findLiveFileByPath')->willReturn(FileRowLookup::found(['media_file_id' => 5]));
        $this->lifecycleRepo->expects(self::never())->method('insertMediaFile');
        $this->writeTransaction->expects(self::never())->method('run');

        $inserted = [];
        $result = $this->makeRegistrar()->register(
            '/lib/Show/x.mkv',
            '/lib/Show',
            static function (int $id) use (&$inserted): void {
                $inserted[] = $id;
            },
        );
        self::assertSame(['media_file_id' => 5], $result);
        self::assertSame([], $inserted, 'A tracked file is not reported as inserted.');
    }

    /** The caller hears the new id of a file registered here, which is how a seeded job row is rebound. */
    /**
     * A file in a folder its media manager moved a title to belongs to that title. The title follows
     * with its files, so the file answers with the row it had and nothing new is registered.
     */
    public function testAFileOfAFolderItsTitleMovedToAnswersTheRowItHad(): void
    {
        $file = '/lib/Show {tmdb-5}/x.mkv';
        $this->repo->expects(self::exactly(2))->method('findLiveFileByPath')
            ->willReturnOnConsecutiveCalls(FileRowLookup::found(null), FileRowLookup::found(['media_file_id' => 5]));
        $this->lifecycleRepo->expects(self::never())->method('insertMediaFile');
        $this->resolver->expects(self::never())->method('resolveTitleId');
        $movedTitles = $this->createMock(MovedTitleClaims::class);
        $movedTitles->expects(self::once())->method('follow')->with('/lib/Show {tmdb-5}', $file, self::anything())->willReturn(true);

        self::assertSame(['media_file_id' => 5], $this->makeRegistrar(movedTitles: $movedTitles)->register($file, '/lib/Show {tmdb-5}'));
    }

    public function testAFreshRegistrationReportsItsNewId(): void
    {
        $this->repo->method('findLiveFileByPath')->willReturnOnConsecutiveCalls(
            FileRowLookup::found(null),
            FileRowLookup::found(['media_file_id' => 42, 'media_item_id' => 900]),
        );
        $this->titleParser->method('parse')->willReturn(new TitleMetadata('/work/a.srt', 'a', null, null, null));
        $this->resolver->method('parseFileEntries')->willReturn([null, null, []]);
        $this->resolver->method('resolveTitleId')->willReturn(new TitleResolution(93713, false));
        $this->resolver->method('resolveItemIdForEntries')->willReturn(900);
        $this->lifecycleRepo->method('insertMediaFile')->willReturn(\App\Core\Models\Result::successWithInt(42));

        $inserted = [];
        $this->makeRegistrar()->register(
            '/work/a.srt',
            '/work/a.srt',
            static function (int $id) use (&$inserted): void {
                $inserted[] = $id;
            },
        );

        self::assertSame([42], $inserted);
    }

    public function testRegistersNewFileWithParsedTitleEpisodeItemAndEdgeHash(): void
    {
        $this->repo->method('findLiveFileByPath')->willReturnOnConsecutiveCalls(
            FileRowLookup::found(null),                                          // not yet tracked
            FileRowLookup::found(['media_file_id' => 42, 'media_item_id' => 900]), // re-fetch after insert
        );

        // Parsed title metadata (not a bare row) fed to title resolution.
        $parsed = new TitleMetadata('/lib/Show', 'Show', 2026, 462561, null);
        $this->titleParser->expects(self::once())->method('parse')->with('/lib/Show')->willReturn($parsed);
        $this->resolver->expects(self::atLeastOnce())->method('parseFileEntries')->with('/lib/Show - S01E01.mkv')->willReturn([MediaKind::Series, 1, [1]]);
        $this->resolver->expects(self::once())->method('resolveTitleId')
            ->with('/lib/Show', $parsed, self::anything())->willReturn(new TitleResolution(93713, false));
        $this->resolver->expects(self::once())->method('resolveItemIdForEntries')
            ->with(93713, MediaKind::Series, 1, [1], self::anything())->willReturn(900);

        // Edge hash stamped when enabled.
        $this->hash = Result::successWithString('deadbeef');

        $capturedEdge = 'unset';
        $this->lifecycleRepo->method('insertMediaFile')->willReturnCallback(
            function (int $itemId, string $path, string $name, string $ext, int $size, ?string $edge, int $mtime, string $now) use (&$capturedEdge): \App\Core\Models\Result {
                self::assertSame(900, $itemId);
                $capturedEdge = $edge;
                return \App\Core\Models\Result::successWithInt(42);
            },
        );

        $result = $this->makeRegistrar()->register('/lib/Show - S01E01.mkv', '/lib/Show');
        self::assertSame(1, $this->reads);

        self::assertSame('deadbeef', $capturedEdge, 'Edge hash must be stamped on the new row.');
        self::assertSame(42, $result['media_file_id'] ?? null);
    }

    /**
     * The auto-registration twin of the scanner's case: a file the processor cannot read.
     * A Google Drive `.gsheet` placeholder, a share that dropped. Is still registered, with
     * a NULL fingerprint and a logged reason. Registering nothing at all would leave a file
     * that exists on disk permanently untracked; registering it silently would hide why the
     * row has no hash.
     */
    public function testAFileTheProcessorCannotHashIsRegisteredWithoutOneAndTheFailureIsLogged(): void
    {
        $this->repo->method('findLiveFileByPath')->willReturnOnConsecutiveCalls(FileRowLookup::found(null), FileRowLookup::found(['media_file_id' => 7]));
        $this->titleParser->method('parse')->willReturn(new TitleMetadata('/lib/Show', 'Show', null, null, null));
        $this->resolver->method('parseFileEntries')->willReturn([MediaKind::Movie, null, []]);
        $this->resolver->method('resolveTitleId')->willReturn(new TitleResolution(100, true));
        $this->resolver->method('resolveItemIdForEntries')->willReturn(200);

        $this->hash = Result::runtimeFailure('Failed to read the first chunk for edge hash: x.gsheet', LogLevel::Warning);

        // Notice, as the scan logs it, because MediaInfo's unreadable verdict is the file's one
        // Events row. ResultHandler routes every non-echo level through log(LogLevel, …).
        $this->resultLogger->expects(self::once())
            ->method('log')
            ->with(LogLevel::Notice, self::stringContains('Failed to read the first chunk for edge hash'));
        $this->resultLogger->expects(self::never())->method('error');

        $capturedEdge = 'unset';
        $this->lifecycleRepo->method('insertMediaFile')->willReturnCallback(
            function (int $itemId, string $path, string $name, string $ext, int $size, ?string $edge, int $mtime, string $now) use (&$capturedEdge): \App\Core\Models\Result {
                $capturedEdge = $edge;
                return \App\Core\Models\Result::successWithInt(7);
            },
        );

        $result = $this->makeRegistrar()->register('/lib/Show/x.gsheet', '/lib/Show');

        self::assertSame(1, $this->reads);
        self::assertNull($capturedEdge, 'An unhashable file must still be registered, just without a fingerprint.');
        self::assertSame(7, $result['media_file_id'] ?? null);
    }

    public function testRegisterStampsCanonicalDbTimestamp(): void
    {
        $this->repo->method('findLiveFileByPath')->willReturnOnConsecutiveCalls(FileRowLookup::found(null), FileRowLookup::found(['media_file_id' => 1]));
        $this->titleParser->method('parse')->willReturn(new TitleMetadata('/lib/Show', 'Show', null, null, null));
        $this->resolver->method('parseFileEntries')->willReturn([MediaKind::Movie, null, []]);
        $this->resolver->method('resolveItemIdForEntries')->willReturn(1);

        $capturedNow = 'unset';
        $this->resolver->method('resolveTitleId')->willReturnCallback(
            function (string $titlePath, TitleMetadata $meta, string $now) use (&$capturedNow): TitleResolution {
                $capturedNow = $now;
                return new TitleResolution(1, true);
            },
        );
        $this->lifecycleRepo->method('insertMediaFile')->willReturn(\App\Core\Models\Result::successWithInt(1));

        $this->makeRegistrar()->register('/lib/Show/x.mkv', '/lib/Show');

        // Canonical DB timestamp (naive UTC via DbClock), matching the scanner.
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $capturedNow);
    }

    // Cross-path parity: scanner vs. task both use the shared core

    /**
     * The point of the whole consolidation: the scanner's new-file path
     * (insertNewFileRow with a pre-parsed ScannedFile) and the task path
     * (register(), which builds its own) resolve the *same* durable identity for
     * the same file, because both run through the one shared
     * {@see MediaItemIdentityResolver}. Wired here with the real resolver + real
     * registrar (only the repositories are mocked).
     */
    public function testScannerAndTaskPathsResolveIdenticalIdentity(): void
    {
        $pattern = '/S(?P<season>\d{1,4})E(?P<start>\d{1,4})/i';
        $logger = self::createStub(LoggerInterface::class);

        $identity = $this->createMock(MediaIdentityRepository::class);
        $identity->expects(self::atLeastOnce())->method('findTitleByPath')->with('/lib/Show')->willReturn(Result::successWithArray(['id' => 50]));
        $identity->expects(self::atLeastOnce())->method('findOrCreateMediaVolume')->with(50, 1, self::anything())->willReturn(60);
        $identity->expects(self::atLeastOnce())->method('findOrCreateMediaEntry')->with(50, 60, 1, self::anything())->willReturn(77);
        $identity->expects(self::atLeastOnce())->method('lineOf')->with(FilePlace::entries(50, [77]), self::anything())->willReturn(Result::successWithInt(900));

        $mediaTypeClassifier = self::createStub(MediaTypeClassifier::class);
        $mediaTypeClassifier->method('getMediaKind')->willReturn(MediaKind::Series);

        $parserFactory = self::createStub(EpisodeParserFactory::class);
        $parserFactory->method('create')->willReturn(new EpisodeParser($pattern, $logger));

        $optionsFactory = self::createStub(LibraryOptionsFactory::class);
        $optionsFactory->method('create')->willReturn(new LibraryScanOptions($pattern));

        $resolver = new MediaItemIdentityResolver($identity, $mediaTypeClassifier, new MediaKindEntryParsers(new SeriesEntryParser($parserFactory, $optionsFactory, self::createStub(\App\Config\Registry\LibraryRegistry::class), self::createStub(\App\Library\Paths\TitlePathResolver::class), $logger)), new FilmFileRoleParser(), new \App\Library\Identity\FilmPartStacks($identity, new FilmFileRoleParser(), new \App\Library\Scanner\MediaPartParser(), new \App\Library\Identity\PartsReadAgain($identity, new \App\Library\Scanner\MediaPartParser(), $logger), $logger), new \App\Library\Identity\EntryPartStacks($identity, new \App\Library\Scanner\MediaPartParser(), new \App\Library\Identity\PartsReadAgain($identity, new \App\Library\Scanner\MediaPartParser(), $logger), $logger), $logger);

        $capturedItemIds = [];
        $mediaRepo = self::createStub(MediaFileRepository::class);
        $mediaRepo->method('liveRowOfPath')->willReturn(FileRowLookup::found(null));
        $mediaLifecycleRepo = self::createStub(MediaFileLifecycleRepository::class);
        $mediaRepo->method('findLiveFileByPath')->willReturnOnConsecutiveCalls(FileRowLookup::found(null), FileRowLookup::found(['media_file_id' => 1, 'media_item_id' => 900]));
        $mediaLifecycleRepo->method('insertMediaFile')->willReturnCallback(
            function (int $itemId) use (&$capturedItemIds): \App\Core\Models\Result {
                $capturedItemIds[] = $itemId;
                return \App\Core\Models\Result::successWithInt(1);
            },
        );

        $titleParser = self::createStub(TitleMetadataParser::class);
        $titleParser->method('parse')->willReturn(new TitleMetadata('/lib/Show', 'Show', null, null, null));

        $transaction = self::createStub(MediaWriteTransaction::class);
        $transaction->method('run')->willReturnCallback(static fn(callable $op): mixed => $op());

        $registrar = new LiveFileRegistrar(
            $mediaRepo,
            $mediaLifecycleRepo,
            $resolver,
            $titleParser,
            new EdgeHashReader($this->edgeHash, new ResultHandler($logger)),
            $transaction,
            $logger,
            new ResultHandler($logger),
            self::titleMakingFileRule(),
            self::idleUntitledFileAdopter(),
        );

        // Scanner-style: a pre-parsed ScannedFile handed straight to the core.
        $scanned = $this->scannedFile('/lib/Show - S01E01.mkv', '/lib/Show', null, 10, 20)
            ->withParsedMetadata(new TitleMetadata('/lib/Show', 'Show', null, null, null), MediaKind::Series, 1, [1], '2026-07-07T00:00:00Z');
        self::assertSucceeded($registrar->insertNewFileRow($scanned));

        // Task-style: register() builds its own ScannedFile from the same path.
        $registrar->register('/lib/Show - S01E01.mkv', '/lib/Show');

        self::assertSame([900, 900], $capturedItemIds, 'Both entry points must resolve the same media_item identity.');
    }


    /**
     * A registration raises the stamp its new file's library counts are stored under,
     * so a count cached before it is never served again.
     */
    public function testARegistrationRaisesTheStamp(): void
    {
        $registrar = $this->databaseRegistrar();
        $before = self::assertSucceeded($this->folderCounts->stamp([]));
        self::assertSucceeded($this->folderCounts->store('show', $before, 20, 1));

        self::assertNotNull($registrar->register('/lib/Show/Season 02/Show.S02E01.mkv', '/lib/Show'));

        $after = self::assertSucceeded($this->folderCounts->stamp([]));
        self::assertGreaterThan($before, $after);
        self::assertNull(self::assertSucceeded($this->folderCounts->find('show', $after)));
    }

    /** A deferred constraint rejects the insert at commit, and the stamp rolls back with it. */
    public function testACommitFailureRollsBackTheInsertAndTheStampTogether(): void
    {
        $registrar = $this->databaseRegistrar();
        $before = self::assertSucceeded($this->folderCounts->stamp([]));
        self::assertSucceeded($this->folderCounts->store('show', $before, 20, 1));
        $this->exec('PRAGMA foreign_keys = ON');
        $this->exec('CREATE TABLE commit_probe (item_id INTEGER REFERENCES media_items(id) DEFERRABLE INITIALLY DEFERRED)');
        $this->exec('CREATE TRIGGER reject_registration AFTER INSERT ON media_files BEGIN INSERT INTO commit_probe VALUES (-1); END');

        self::assertNull($registrar->register('/lib/Show/Season 02/Show.S02E01.mkv', '/lib/Show'));

        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM media_files'));
        self::assertSame($before, self::assertSucceeded($this->folderCounts->stamp([])));
        self::assertSame(['total_files' => 20, 'total_dirs' => 1], self::assertSucceeded($this->folderCounts->find('show', $before)));
    }


    /** Folder View recounts a new season even when the registering task reports no changes. */
    public function testAnUnchangedBatchRegistrationMakesBothSeasonsVisible(): void
    {
        $show = str_replace('\\', '/', $this->createTemporaryDirectory('registration-folder-counts')) . '/Show';
        self::assertTrue(mkdir($show . '/Season 02', 0777, true));
        $newFile = $show . '/Season 02/Show.S02E01.mkv';
        self::assertTrue(touch($newFile));
        $registrar = $this->databaseRegistrar($show);
        $this->seedFile(1, 100, $show . '/Season 01/Show.S01E01.mkv');
        $this->seedFile(2, 100, $show . '/Season 01/Show.S01E02.mkv');
        $paginator = new FolderInterleavedPaginator(
            new SystemMonotonicClock(),
            $this->main,
            $this->logger,
            new MediaTableQueryBuilder(),
            new FolderGroupQueryBuilder(),
            $this->factory,
            $this->folderCounts,
            new ResultHandler($this->logger),
            RowHydratorFactory::withoutDiskCheck(),
            new TransientCountMemo(new ConnectionChangeProbe($this->main, $this->factory, $this->logger, new ResultHandler($this->logger))),
            self::createStub(FolderSetMaterializer::class),
            self::createStub(\App\Web\Query\FolderStructureKeeper::class),
            new \App\Web\Query\FolderCountLock(sys_get_temp_dir()),
            self::createStub(\App\Web\Query\KeptFolderViews::class),
        );
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->sort = 'filename';
        $state->dir = 'asc';
        $state->page = 1;
        $state->perPage = 100;
        $state->view = 'folder';
        $state->path = $show;
        $state->mode = 'virtual';
        self::assertSame(3, self::assertSucceeded($paginator->fetch($state, []))['total_rows']);
        $stamp = self::assertSucceeded($this->folderCounts->stamp([]));
        self::assertSame(['total_files' => 2, 'total_dirs' => 1], self::assertSucceeded($this->folderCounts->find($state->cacheKey(), $stamp)));

        $tally = new ProcessState();
        $tally->setTotalItems(1);
        $capture = new TaskLogCapture();
        $logger = new Logger(
            LogThreshold::Silent,
            LogThreshold::Silent,
            new LogClock(self::createStub(Config::class)),
            'test',
            0,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
            [],
            $capture,
            LogThreshold::Debug,
        );
        $options = self::createStub(RunOptions::class);
        $options->method('getDirectories')->willReturn([]);
        $fileFactory = self::createStub(TaskRunFileFactory::class);
        $fileFactory->method('createTaskRunFile')->willReturnCallback(static fn(string $path) => new TaskRunFile($path));
        $titlePaths = self::createStub(TitlePathResolver::class);
        $titlePaths->method('getTitlePath')->willReturn($show);
        $filters = self::createStub(FilterEvaluator::class);
        $filters->method('passesFilters')->willReturn(true);
        $history = self::createStub(TaskRunHistory::class);
        $history->method('addResolvedBatch')->willReturn(Result::successWithArray([]));
        $history->method('currentTaskKey')->willReturn('registration-fixture');
        $history->method('add')->willReturn(Result::successWithInt(1));
        $staging = self::createStub(StagingSkips::class);
        $staging->method('forTask')->willReturn(new StagingSkipSet());
        $task = $this->createMock(ProcessorInterface::class);
        $task->expects(self::once())->method('processBatch')->willReturnCallback(static function (BatchContext $batch): void {
            foreach ($batch->getTaskRunFiles() as $file) {
                self::assertNotNull($file->getMediaFileId());
                $batch->setOutcome($file, ProcessOutcome::unchanged(FileReport::summary('Already clean')));
            }
        });
        $presenter = new BatchLogPresenter($logger, $tally);
        $processor = new BatchItemProcessor(
            $options,
            $logger,
            $fileFactory,
            $history,
            $titlePaths,
            $filters,
            new FileUseInspector([]),
            $registrar,
            self::createStub(MediaFileScopeRepository::class),
            self::createStub(TaskLogRepository::class),
            self::createStub(TaskJobLifecycleRepository::class),
            $tally,
            self::createStub(OutputFileReconciler::class),
            new TaskRowMutationDispatcher(self::createStub(MercurePublisher::class), new ResultHandler($logger)),
            self::createStub(\App\Tasks\Batch\Progress\TaskFileChangeNotifier::class),
            new ResultHandler($logger),
            $presenter,
            $capture,
            self::createStub(WritePolicy::class),
            self::createStub(StagedOutputHolder::class),
            $staging,
            new FilmDiscTrees(self::createStub(MediaTypeClassifier::class), new FilmFileRoleParser()),
            TitleTagPolicyFixture::unprotected(),
            $task,
            self::createStub(GroupCompletionTracker::class),
            new NullBatchProgressListener(),
            new DeferredResolutionBuffer($history, self::createStub(TaskLogRepository::class), $capture, new NullBatchProgressListener(), new ResultHandler($logger), $logger, 100, 10.0, static fn(): float => 0.0),
            new TaskDeadline(new SystemMonotonicClock()),
            self::createStub(TaskPacing::class),
            0,
        );

        $processor->processBatchPaths([$newFile], BatchMode::SINGLE, 'Season 02');
        self::assertSame([1, 0, 0], [$tally->getTotalEvaluated(), $tally->getTotalChanged(), $tally->getTotalFailed()]);

        $page = self::assertSucceeded($paginator->fetch($state, []));
        self::assertSame([5, 3], [$page['total_rows'], $page['total_files']]);
        self::assertSame([$show . '/Season 01', $show . '/Season 02'], array_column(array_filter($page['folder_plan'], static fn(array $entry): bool => $entry['kind'] === 'folder'), 'group_label'));
        self::assertSame([$show . '/Season 01/Show.S01E01.mkv', $show . '/Season 01/Show.S01E02.mkv', $newFile], array_map(static fn(MediaTableRow $row): string => $row->filePath, $page['rows']));
    }

    private function databaseRegistrar(string $titlePath = '/lib/Show'): LiveFileRegistrar
    {
        $this->seedTitle(100, 'Show', $titlePath);
        $this->resolver->method('resolveTitleId')->willReturn(new TitleResolution(100, true));
        $this->resolver->method('resolveItemIdForEntries')->willReturn(1000);
        $this->resolver->method('parseFileEntries')->willReturn([MediaKind::Series, 2, [1]]);
        $this->titleParser->method('parse')->willReturn(new TitleMetadata($titlePath, 'Show', null, null, null));
        $repo = new MediaFileRepository($this->main, $this->logger, $this->factory);

        return new LiveFileRegistrar(
            $repo,
            new MediaFileLifecycleRepository($this->main, $this->logger, $this->factory, $this->transaction, $repo),
            $this->resolver,
            $this->titleParser,
            new EdgeHashReader($this->edgeHash, new ResultHandler($this->logger)),
            $this->transaction,
            $this->logger,
            new ResultHandler($this->logger),
            self::titleMakingFileRule(),
            self::idleUntitledFileAdopter(),
        );
    }

    private function scannedFile(string $filePath, string $titlePath, ?string $edgeHash, int $size, int $mtime): ScannedFile
    {
        $filename = basename($filePath);
        $extension = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));

        return new ScannedFile($filePath, $size, $mtime, $filename, $extension, $titlePath, $edgeHash);
    }
}
