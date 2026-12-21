<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Config\Config;
use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Core\Files\ConfiguredMounts;
use App\Core\Files\OrphanedOutputTempSweeper;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\RegenerableFileDataCleaner;
use App\Library\Exclusions\ScanExclusionPolicy;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Factories\EpisodeParserFactory;
use App\Library\Factories\LibraryOptionsFactory;
use App\Library\Files\DeleteReason;
use App\Library\Files\LiveFileSnapshotRepository;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRemovalRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\MediaItemIdentityResolver;
use App\Library\Models\MediaFile;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;
use App\Library\Release\MediaFileReleaseRepository;
use App\Library\Scanner\DirectoryNameIndex;
use App\Library\Scanner\EdgeHashFiller;
use App\Library\Scanner\EdgeHashFillPassFactory;
use App\Library\Scanner\EdgeHashProcessor;
use App\Library\Scanner\EpisodeParser;
use App\Library\Scanner\FileChangeClassifier;
use App\Library\Scanner\FileSearch;
use App\Library\Scanner\LiveFileSnapshot;
use App\Library\Scanner\LiveFileSnapshotBuilder;
use App\Library\Scanner\MediaKindEntryParsers;
use App\Library\Scanner\RowUpdatePublisher;
use App\Library\Scanner\ScannedFile;
use App\Library\Scanner\ScannedFilePipeline;
use App\Library\Scanner\ScanState;
use App\Library\Scanner\ScanTitlePathCache;
use App\Library\Scanner\SeriesEntryParser;
use App\Library\Scanner\TitleMetadataParser;
use App\Library\Services\LiveFileRegistrar;
use App\Library\ValueObjects\LibraryScanOptions;
use App\Library\ValueObjects\RegisteredFileRow;
use App\Library\ValueObjects\ScanScope;
use App\Library\ValueObjects\TitleMetadata;
use App\Library\ValueObjects\TitleResolution;
use App\MediaInfo\Database\MediaInfoRepository;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FileLookup;
use Tests\Support\Files\FileRowLookup;
use Tests\Support\Library\BuildsTitleMakingFileRules;
use Tests\Support\MediaInfo\RecordingMediaInfoHistory;
use Tests\Support\Scanner\BuildsMissingFilesGuards;
use Tests\Support\Scanner\BuildsScanProgressReporterFactories;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Covers the disk↔DB reconcile routing of {@see ScannedFilePipeline::reconcile()}:
 * the per-file decision tree ({@see ScannedFilePipeline::processFile()}) dispatching
 * each {@see \App\Library\Scanner\FileClass} to the correct write path, the
 * rename/move soft-delete + relink orchestration, the relink-only path, the
 * new-file insert, and, load-bearing for durable media identity, the
 * end-of-phase soft-delete that never touches a "missing" path whose file still
 * exists on disk (the false-positive guard).
 *
 * The classifier is {@see FileChangeClassifier}, which is `final` and cannot be
 * mocked, so it is built real over mocked repositories and driven by their return
 * values plus one real temp file (its stat read is unmockable). Every other
 * collaborator is a mock, so each test asserts precisely which write method fired.
 */
#[AllowMockObjectsWithoutExpectations]
final class ScannedFilePipelineTest extends TestCase
{
    use BuildsTitleMakingFileRules;

    use BuildsMissingFilesGuards;
    use BuildsScanProgressReporterFactories;
    use \Tests\Support\Logging\AssertsNormalLogs;

    use CreatesTemporaryDirectories;

    private LoggerInterface&Stub $logger;
    private FileSearch&MockObject $fileSearch;
    private ?\App\Library\Scanner\FollowedLinkRecord $followedLinkRecord = null;
    private ?\App\Library\Scanner\UnreadableFileRecord $unreadableFileRecord = null;
    /** @var list<string> The roots FileSearch resolves for itself when the scope is empty. */
    private array $configuredScope = [];
    private MediaTypeClassifier&Stub $mediaTypeClassifier;
    private MediaFileRepository&MockObject $mediaFileRepository;
    private MediaFileLifecycleRepository&MockObject $mediaFileLifecycleRepository;
    private MediaFileScopeRepository&MockObject $mediaFileScopeRepository;
    /**
     * The library paths the registry reports. None keeps every row out of the library path check,
     * which is the reconcile each older test was written against.
     *
     * @var list<string>
     */
    private array $libraryRoots = [];
    /** The fstab the pipeline reads. None keeps the host's own out of every test. */
    private ?ConfiguredMounts $configuredMounts = null;
    /** The mount table the pipeline reads. None is a host with nothing mounted. */
    private ?\App\Core\Files\MountTable $mountTable = null;
    /** The record of mounts earlier scans saw. */
    private ?\Tests\Support\Files\InMemoryMountPointRecord $mountRecord = null;
    /** The Mac volume watch. None is a Linux host's, which never waits. */
    private ?\App\Library\Scanner\VolumeSettleWait $volumeSettleWait = null;
    private MediaFileRemovalRepository&MockObject $mediaFileRemovalRepository;
    private MediaItemIdentityResolver&MockObject $identityResolver;
    private \App\Library\Identity\MediaIdentityRepository&MockObject $identityRepository;
    private \App\Library\Identity\MediaIdentityPurgeRepository&Stub $identityPurgeRepository;
    /** How many of those titles the identity repository reports as emptied; a test sets it. */
    private int $titlesEmptiedByMoves = 0;
    private LiveFileSnapshotRepository&MockObject $snapshotRepository;
    private MediaWriteTransaction&Stub $writeTransaction;

    /** How many files automatic scans marked missing that the guard finds. */
    private int $stillMissing = 0;
    private int $deletedSinceCalls = 0;

    /** @var list<int> The files marked lately, as each judgment and each transaction reads them. */
    private array $markedMeanwhile = [];
    private int $markedSinceCalls = 0;

    /** @var list<array<mixed>> What the guard stored, in order. */
    private array $storedGuardStates = [];

    /** @var array<string, mixed> What the guard remembers. */
    private array $guardState = [];

    private \App\Library\ValueObjects\ScanStart $start = \App\Library\ValueObjects\ScanStart::Automatic;
    private ScanTitlePathCache&Stub $titlePathCache;
    private TitleMetadataParser&Stub $titleMetadataParser;
    private MediaInfoRepository&MockObject $mediainfoRepository;
    private RegenerableFileDataCleaner&Stub $regenerableCleaner;
    private LiveFileRegistrar&MockObject $liveFileRegistrar;
    private MediaFileReleaseRepository&MockObject $mediaFileReleaseRepository;
    private RecordingMediaInfoHistory $history;
    /** @var list<array{old: int, new: int, old_name: string, new_name: string}> */
    private array $releaseCarryOvers = [];
    private EdgeHashProcessor&Stub $edgeHashProcessor;
    private EpisodeParser&Stub $episodeParser;

    /**
     * A real parser for the tests that measure what a name parses to.
     *
     * The suite's default is a stub, because most of it routes files rather than reading
     * names, and a stub cannot answer what a notation yields.
     */
    private ?EpisodeParser $realEpisodeParser = null;

    private LibraryRegistry&Stub $libraryRegistry;

    private TitlePathResolver $titlePathResolver;

    /**
     * What the library path owning the scanned file says it reads.
     *
     * A property rather than a per-test stub, because the registry is configured once in
     * setUp() and a second matcher on the same method would never be reached.
     */
    private string $episodeNotations = SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_STRICT;

    private string $mediaType = 'movie';
    private RowUpdatePublisher&MockObject $rowPublisher;

    /** A real on-disk file whose stat the real classifier reads. */
    private string $realFile;
    private int $realSize;
    private int $realMtime;

    /** Temp tree backing the multi-slice tests; created lazily. */
    private string $sliceRoot = '';

    /** Library exclusion rules in force for one test; null means "nothing configured". */
    private ?ScanExclusionPolicy $exclusions = null;
    /** What the scan asks of a file it found new or changed, or null for a scan that asks nothing. */
    private ?\App\Library\FileUse\FileStillWritten $stillWritten = null;

    private ?\App\Library\Rename\UnfinishedTradeFiles $unfinishedTrades = null;

    /**
     * The bulk-deletion threshold the pipeline under test reads.
     *
     * 100, the documented off switch, for every test written before the guard existed,
     * so a reconcile that legitimately marks every file missing still does. The tests that
     * are about the guard lower it.
     */
    private int $bulkDeleteGuardPercent = 100;

    /**
     * Soft-delete calls recorded by {@see captureSoftDeletes()}, as `[paths, reason]`.
     *
     * @var list<array{0: list<string>, 1: string}>
     */
    private array $softDeleteCalls = [];

    /**
     * Progress lines captured by {@see recordedReconcileMessages()}.
     *
     * @var list<string>
     */
    private array $recordedMessages = [];

    /** The title folder evidence record a test watches, or null for one that accepts every write. */
    private ?\App\Library\Libraries\TitleFolderEvidenceRepository $titleFolderEvidence = null;
    private ?\App\MediaManager\MediaManagerOwedReads $owedReads = null;

    private ?\App\MediaServer\Sync\MediaServerLibraryFills $mediaServerLibraryFills = null;

    private ?\App\Library\Identity\MovedTitleClaims $movedTitleClaims = null;
    private ?\App\Nfo\Scan\NfoWalkFactory $nfoWalkFactory = null;

    /** The title every line of a file is in. */
    private int $titleOfItem = 0;

    /** @var list<string> the evidence record's writes in order, as `note` and `prune` */
    private array $titleFolderEvidenceCalls = [];

    protected function setUp(): void
    {
        $this->history = new RecordingMediaInfoHistory();
        $this->logger = self::createStub(LoggerInterface::class);
        $this->fileSearch = $this->createMock(FileSearch::class);
        // The walk resolves the configured scope itself when the caller supplies none
        // (the run-all branch). A mock returning the bare `array` default would hand the
        // pipeline a shape its own contract forbids, so the harness answers honestly and
        // a test that cares sets {@see $configuredScope}.
        $this->fileSearch->method('resolvedScopeDirectories')
            ->willReturnCallback(fn(): array => $this->configuredScope);
        $this->mediaTypeClassifier = self::createStub(MediaTypeClassifier::class);
        $this->mediaFileRepository = $this->createMock(MediaFileRepository::class);
        $this->mediaFileRepository->method('findReplacedFileByEdgeHashAndSize')->willReturn(Result::success());
        // A relink reads the item its row leaves, so the scan can count the titles it left with no file.
        $this->mediaFileRepository->method('findItemIdOfFile')->willReturn(\App\Core\Models\Result::successWithNullableInt(null));
        $this->mediaFileLifecycleRepository = $this->createMock(MediaFileLifecycleRepository::class);
        $this->mediaFileScopeRepository = $this->createMock(MediaFileScopeRepository::class);
        $this->mediaFileRemovalRepository = $this->createMock(MediaFileRemovalRepository::class);
        $this->identityResolver = $this->createMock(MediaItemIdentityResolver::class);
        // No file was put on an episode its name does not give.
        $this->identityResolver->method('placedNumbers')->willReturn(Result::success());
        $this->identityResolver->method('titleIdOfItem')->willReturnCallback(fn(): Result => Result::successWithInt($this->titleOfItem));
        $this->identityResolver->method('titlePathOfItem')->willReturn(Result::successWithString('/title'));
        $this->identityRepository = $this->createMock(\App\Library\Identity\MediaIdentityRepository::class);
        // No title is emptied unless a test says so, which is what a scan that relocates
        // nothing measures anyway.
        // The two reads behind the closing sentence's emptied-title count. The first answers from a
        // property rather than a fixed value, so a test can set what the run should find
        // without configuring the same method twice, where the first matcher would win.
        $this->identityPurgeRepository = self::createStub(\App\Library\Identity\MediaIdentityPurgeRepository::class);
        $this->identityPurgeRepository->method('countTitlesEmptiedByMoves')->willReturnCallback(
            fn(): \App\Core\Models\Result => \App\Core\Models\Result::successWithInt($this->titlesEmptiedByMoves),
        );
        $this->identityPurgeRepository->method('collectTitleIdsWithoutFileRowsAmong')->willReturn(Result::successWithArray([]));
        $this->snapshotRepository = $this->createMock(LiveFileSnapshotRepository::class);
        // A missing file whose item holds another live file is none that another replaced, unless a test says so.
        $this->snapshotRepository->method('missingButReplaced')->willReturn(Result::successWithArray([]));
        $this->writeTransaction = self::createStub(MediaWriteTransaction::class);
        $this->titlePathCache = self::createStub(ScanTitlePathCache::class);
        $this->titleMetadataParser = self::createStub(TitleMetadataParser::class);
        $this->mediainfoRepository = $this->createMock(MediaInfoRepository::class);
        $this->regenerableCleaner = self::createStub(RegenerableFileDataCleaner::class);
        $this->liveFileRegistrar = $this->createMock(LiveFileRegistrar::class);
        $this->mediaFileReleaseRepository = $this->createMock(MediaFileReleaseRepository::class);
        $this->mediaFileReleaseRepository->method('carryOverAndMerge')->willReturnCallback(
            function (int $oldId, int $newId, string $oldName, string $newName): Result {
                $this->releaseCarryOvers[] = [
                    'old' => $oldId,
                    'new' => $newId,
                    'old_name' => $oldName,
                    'new_name' => $newName,
                ];

                return Result::successWithInt(1);
            },
        );
        $this->edgeHashProcessor = self::createStub(EdgeHashProcessor::class);
        $this->edgeHashProcessor->method('calculate')->willReturn(Result::successWithString('abc'));
        $this->episodeParser = self::createStub(EpisodeParser::class);
        $this->libraryRegistry = self::createStub(LibraryRegistry::class);
        $this->libraryRegistry->method('getEpisodeNotationsForPath')
            ->willReturnCallback(fn(): string => $this->episodeNotations);
        $this->libraryRegistry->method('getLibrariesAndWorkFolders')->willReturnCallback(
            fn(): array => array_map(
                static fn(string $root): Library => new Library(md5($root), 'Lib', '', [new LibraryPath($root, 'movie', 1, null, false)]),
                $this->libraryRoots,
            ),
        );
        // Real, because the season a folder states is the other half of what the two
        // folder-fed notations need, and a stub would answer null for every path.
        // `extractSeasonNumber()` reads the path and asks neither collaborator.
        $this->titlePathResolver = new TitlePathResolver(
            self::createStub(LibraryRegistry::class),
            new MountMapResolver(self::createStub(Config::class), self::createStub(LoggerInterface::class)),
        );
        $this->rowPublisher = $this->createMock(RowUpdatePublisher::class);

        // A real file so FileChangeClassifier::readScannedFile() can stat it.
        $this->realFile = $this->createTemporaryFile('sfp', 'sfp.tmp');
        self::assertNotSame('', $this->realFile);
        file_put_contents($this->realFile, 'x');
        $this->realSize = (int) filesize($this->realFile);
        $this->realMtime = (int) filemtime($this->realFile);

        // Constant collaborators (overridden per test only where asserted).
        $this->writeTransaction->method('run')
            ->willReturnCallback(static fn(callable $operation): mixed => $operation());
        $this->titlePathCache->method('resolve')->willReturn('/title');
        $this->mediaTypeClassifier->method('getMediaKind')
            ->willReturnCallback(fn(): ?MediaKind => MediaKind::fromPathType($this->mediaType));
        $this->titleMetadataParser->method('parse')->willReturn($this->titleMeta());
        $this->regenerableCleaner->method('purgeByMediaFileIds')->willReturn(Result::success());
        $this->regenerableCleaner->method('purgeReplaced')->willReturn(Result::success());
        $this->regenerableCleaner->method('purgeByScope')->willReturnCallback(function (array $directories, array $files): Result {
            $this->purgedScopes[] = [$directories, $files];

            return Result::successWithArray(['mediainfo' => 0, 'mediamanager' => 0]);
        });
    }

    /** @var list<array{array<mixed>, array<mixed>}> the folders and files each cleanup was given */
    private array $purgedScopes = [];

    protected function tearDown(): void
    {
        if ($this->sliceRoot !== '') {
            $this->sliceRoot = '';
        }
    }

    /**
     * Restored series identity uses the library notation, season folder and absolute numbers.
     *
     * @param list<int> $episodes
     * @param list<int> $absoluteNumbers
     */
    #[DataProvider('restoredEpisodeNames')]
    public function testRestoredSeriesFileUsesItsLibraryNotationAndSeasonFolder(
        string $filename,
        string $notations,
        ?int $season,
        array $episodes,
        array $absoluteNumbers,
    ): void {
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $directory = $this->createTemporaryDirectory('restore-notation') . '/56 Days/Season 1';
        self::assertTrue(mkdir($directory, 0o777, true));
        $this->realFile = $directory . '/' . $filename;
        file_put_contents($this->realFile, 'x');
        $this->realSize = (int) filesize($this->realFile);
        $this->realMtime = (int) filemtime($this->realFile);
        $this->mediaType = 'series';
        $this->episodeNotations = $notations;
        $this->realEpisodeParser = new EpisodeParser('/S(?P<season>\d{2})E(?P<start>\d{2})-E(?P<end>\d{2})/i', $this->logger);
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::successWithInt(42));
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->fileRowWithoutItem(42)));
        $this->identityResolver->method('resolveTitleId')->willReturn(new TitleResolution(3, true));
        $this->identityResolver->expects(self::once())->method('resolveItemIdForEntries')
            ->with(3, MediaKind::Series, $season, $episodes, self::anything(), 'mkv', $absoluteNumbers)
            ->willReturn(5);
        $this->mediaFileLifecycleRepository->expects(self::once())->method('relinkMediaFileItem')
            ->with(42, 5)->willReturn(Result::successWithInt(1));

        [$state] = $this->reconcile([$this->realFile], LiveFileSnapshot::empty());

        self::assertSame(['/title'], $state->getChangedTitlePaths());
    }

    /** @return iterable<string, array{string, string, ?int, list<int>, list<int>}> */
    public static function restoredEpisodeNames(): iterable
    {
        yield 'extended folder episode' => ['E06.mkv', SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_EXTENDED, 1, [6], []];
        yield 'strict folder episode' => ['E06.mkv', SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_STRICT, null, [], []];
        yield 'strict absolute episode' => ['Show S01E06 - 106.mkv', SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_STRICT, 1, [6], [106]];
        yield 'absolute episode range' => ['Show S01E06-E07 - 106-107.mkv', SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_EXTENDED, 1, [6, 7], [106, 107]];
        yield 'extended absolute only' => ['Show - 106.mkv', SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_EXTENDED, null, [], [106]];
        yield 'strict absolute only' => ['Show - 106.mkv', SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_STRICT, null, [], [106]];
    }

    // FastPath

    /**
     * A file that changed at its own path gets a new row, and the old row is soft-deleted as
     * changed with the stats it recorded. The old row's MediaInfo is snapshotted and then goes
     * with it, the new row is read again, and no deleted row is restored over the live one.
     */
    #[DataProvider('replacementChanges')]
    public function testAFileChangedAtItsOwnPathGetsANewRowAndIsReprobed(
        bool $changeSize,
        bool $changeMtime,
    ): void {
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $snapshot = $this->snapshotMatching($this->realFile);
        $this->fileSearch->expects(self::once())->method('clear')->willReturnCallback(function () use ($changeSize, $changeMtime): void {
            file_put_contents($this->realFile, $changeSize ? 'replacement content' : 'y');
            self::assertTrue(touch($this->realFile, $this->realMtime + ($changeMtime ? 20 : 0)));
            clearstatcache(true, $this->realFile);
        });
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(Result::successWithInt(0));
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found([
            'media_file_id' => 1,
            'file_path' => $this->realFile,
            'file_size' => $this->realSize,
            'file_mtime' => $this->realMtime,
            'edge_hash' => 'old-content',
        ]));
        $this->mediaFileLifecycleRepository->expects(self::never())->method('tryRestoreDeletedFile');
        $this->mediaFileLifecycleRepository->expects(self::once())->method('softDeleteFile')
            ->with(1, self::anything(), DeleteReason::CHANGED)->willReturn(Result::successWithInt(1));
        $this->liveFileRegistrar->expects(self::once())->method('insertNewFileRow')
            ->with(self::callback(fn(ScannedFile $file): bool => $file->filePath === $this->realFile
                && $file->fileSize === ($changeSize ? 19 : $this->realSize)
                && $file->fileMtime === $this->realMtime + ($changeMtime ? 20 : 0)
                && $file->edgeHash === 'abc'), self::anything(), 1)
            ->willReturn(Result::successWithObject(new RegisteredFileRow(mediaFileId: 8, mediaItemId: 5, titleId: 3, titleExistedBefore: true)));
        $this->mediainfoRepository->expects(self::never())->method('relinkMediaFileId');
        $this->regenerableCleaner = $this->createMock(RegenerableFileDataCleaner::class);
        $this->regenerableCleaner->expects(self::once())->method('purgeReplaced')->with(1, true)
            ->willReturnCallback(function (): Result {
                $this->history->calls[] = 'purge';
                return Result::success();
            });
        $this->regenerableCleaner->method('purgeByScope')->willReturn(Result::successWithArray(['mediainfo' => 0, 'mediamanager' => 0]));
        $this->rowPublisher->expects(self::once())->method('publishFileRemoved')->with(1);
        $this->rowPublisher->expects(self::never())->method('publishFileUpdated');

        [$state] = $this->reconcile([$this->realFile], $snapshot, expectClear: false);

        self::assertSame(['keep:1', 'purge'], $this->history->calls);

        self::assertSame([8], $state->getPendingMediaInfoIds());
        self::assertSame([8], $state->drainNewRowIds());
        self::assertSame(['/title'], $state->getChangedTitlePaths());
        self::assertSame(1, $state->stats()->getChanged());
        self::assertSame(0, $state->stats()->getMoved());
        self::assertSame([], $state->getLeftTitleIds());
        self::assertSame([[
            'old' => 1,
            'new' => 8,
            'old_name' => basename($this->realFile),
            'new_name' => basename($this->realFile),
        ]], $this->releaseCarryOvers);
    }

    /** @return array<string, array{bool, bool}> */
    public static function replacementChanges(): array
    {
        return [
            'size only' => [true, false],
            'mtime only' => [false, true],
            'size and mtime' => [true, true],
        ];
    }

    /**
     * A first scan's walk takes an hour on a large library, and each file it adds is stored at
     * once. The walk tells the open Media page as it goes, so the page does not show an empty
     * table until the walk ends, and the rows it told the page about are not told again after it.
     */
    public function testAWalkAnnouncesTheFilesItAddedWhileItStillWalks(): void
    {
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $directory = $this->createTemporaryDirectory('sfp-announce');
        $files = [];
        for ($i = 0; $i < \App\Config\SettingsRegistry::SCAN_WALK_ROW_ANNOUNCE_FILES + 120; $i++) {
            $files[] = $directory . '/' . sprintf('file-%05d.mkv', $i);
            file_put_contents($files[$i], 'x');
        }
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(Result::successWithInt(0));
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $nextId = 100;
        $this->liveFileRegistrar->method('insertNewFileRow')->willReturnCallback(
            static function () use (&$nextId): Result {
                return Result::successWithObject(new RegisteredFileRow($nextId++, 4, 3, true));
            },
        );
        /** @var list<list<int>> $announced */
        $announced = [];
        $this->rowPublisher->method('publishFilesInserted')->willReturnCallback(
            /** @param list<int> $ids */
            static function (array $ids) use (&$announced): void {
                $announced[] = $ids;
            },
        );

        [$state] = $this->reconcile($files, LiveFileSnapshot::empty());

        self::assertCount(1, $announced, 'The walk announces once it has added the files of one announcement.');
        $first = array_values(array_filter($announced[0], is_int(...)));
        self::assertCount(\App\Config\SettingsRegistry::SCAN_WALK_ROW_ANNOUNCE_FILES, $first);
        $left = $state->drainNewRowIds();
        self::assertCount(120, $left);
        self::assertSame([], array_intersect($first, $left), 'No row is announced twice.');
        self::assertSame(range(100, 100 + count($files) - 1), [...$first, ...$left], 'No row is left out.');
    }

    public function testAFileChangedAfterDiscoveryUsesItsCurrentStats(): void
    {
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(Result::successWithInt(0));
        $snapshot = LiveFileSnapshot::empty();
        $this->fileSearch->expects(self::once())->method('clear')->willReturnCallback(function (): void {
            file_put_contents($this->realFile, 'replacement content');
            touch($this->realFile, $this->realMtime + 20);
            clearstatcache(true, $this->realFile);
        });
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $this->liveFileRegistrar->expects(self::once())->method('insertNewFileRow')
            ->with(self::callback(fn(ScannedFile $file): bool => $file->fileSize === 19
                && $file->fileMtime === $this->realMtime + 20))
            ->willReturn(Result::successWithObject(new RegisteredFileRow(8, 4, 3, false)));

        [$state] = $this->reconcile([$this->realFile], $snapshot, expectClear: false);

        self::assertSame([0, 1, [8], [8], ['/title']], [$state->stats()->getFastPathHits(),
            $state->stats()->getNewFiles(), $state->drainNewRowIds(), $state->getPendingMediaInfoIds(), $state->getChangedTitlePaths()]);
    }

    /**
     * A file moved out of its folder after the walk listed it is gone from that folder, so it
     * counts gone rather than unreadable and the scan walks its title folder again.
     */
    public function testAFileMovedAfterDiscoveryIsGoneAndItsFolderIsWalkedAgain(): void
    {
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(Result::successWithInt(0));
        $destination = $this->realFile . '.moved';
        $this->fileSearch->expects(self::once())->method('clear')->willReturnCallback(function () use ($destination): void {
            rename($this->realFile, $destination);
            clearstatcache(true, $this->realFile);
        });
        $this->liveFileRegistrar->expects(self::never())->method('insertNewFileRow');
        $this->edgeHashProcessor = $this->createMock(EdgeHashProcessor::class);
        $this->edgeHashProcessor->expects(self::never())->method('calculate');
        $this->identityResolver->expects(self::never())->method('resolveTitleId');
        $this->rowPublisher->expects(self::never())->method('publishFileRemoved');

        [$state] = $this->reconcile([$this->realFile], $this->snapshotMatching($this->realFile), expectClear: false);

        self::assertSame([0, 1, 0, [], [], ['/title']], [$state->stats()->getUnreadableFiles(),
            $state->stats()->getMediaInfoGone(), $state->stats()->getSlowPathChecks(), $state->drainNewRowIds(),
            $state->getChangedTitlePaths(), $state->takeGoneFolders()]);
    }

    /**
     * A file Radarr removes between the walk's listing and its stat does no identity or
     * enrichment work. It is said at info as replaced or removed rather than warned unreadable,
     * because its folder now lists without it, and the scan walks its title folder again to
     * index what replaced it. No row held it, so it leaves the files total.
     */
    public function testAFileVanishedAfterDiscoveryDoesNoIdentityOrEnrichmentWork(): void
    {
        $logger = new \Tests\Support\Logging\SpyLogger();
        foreach (['info', 'notice', 'debug', 'warning', 'error', 'log'] as $level) {
            $this->logger->method($level)->willReturnCallback($logger->$level(...));
        }
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(Result::successWithInt(0));
        $this->fileSearch->expects(self::once())->method('clear')->willReturnCallback(function (): void {
            unlink($this->realFile);
            clearstatcache(true, $this->realFile);
        });
        $this->liveFileRegistrar->expects(self::never())->method('insertNewFileRow');
        $this->mediaFileLifecycleRepository->expects(self::never())->method('softDeleteFile');
        $this->identityResolver->expects(self::never())->method('resolveTitleId');
        $this->identityRepository->expects(self::never())->method('setMediaEntryAbsoluteNumber');
        $this->rowPublisher->expects(self::never())->method('publishFileUpdated');

        [$state] = $this->reconcile([$this->realFile], LiveFileSnapshot::empty(), expectClear: false);

        self::assertSame([0, 0, 1, 0, [], [], [], ['/title']], [$state->stats()->getTotalScanned(),
            $state->stats()->getUnreadableFiles(), $state->stats()->getMediaInfoGone(), $state->stats()->getSlowPathChecks(),
            $state->getPendingMediaInfoIds(), $state->drainNewRowIds(), $state->getChangedTitlePaths(), $state->takeGoneFolders()]);
        self::assertSame([], $logger->messagesAt(\App\Core\Models\LogLevel::Warning));
        self::assertContains(
            PathNormalizer::forDisplay($this->realFile) . ' was replaced or removed after the walk listed it.',
            $logger->messagesAt(\App\Core\Models\LogLevel::Info),
        );
    }

    /**
     * A file a row holds that vanishes between the listing and the stat stays in the files
     * total, because the walk taken in either finds a file at its path or marks the row missing.
     */
    public function testAnIndexedFileVanishedAfterDiscoveryStaysCountedForTheWalkTakenIn(): void
    {
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(Result::successWithInt(0));
        $builder = new LiveFileSnapshotBuilder();
        $builder->add($this->realFile, 41, (int) filesize($this->realFile), (int) filemtime($this->realFile), '/title');
        $this->fileSearch->expects(self::once())->method('clear')->willReturnCallback(function (): void {
            unlink($this->realFile);
            clearstatcache(true, $this->realFile);
        });

        [$state] = $this->reconcile([$this->realFile], $builder->build(), expectClear: false);

        self::assertSame([1, 0, 1, ['/title']], [$state->stats()->getTotalScanned(),
            $state->stats()->getUnreadableFiles(), $state->stats()->getMediaInfoGone(), $state->takeGoneFolders()]);
    }

    /**
     * A file the walk listed and could not stat while its folder still lists it is unreadable,
     * not gone, so it keeps its warning and its folder is not walked again.
     */
    public function testAFileItsFolderStillListsStaysUnreadable(): void
    {
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(Result::successWithInt(0));
        $folder = PathNormalizer::normalize(dirname($this->realFile));
        $listed = $folder . '/listed-twice.mkv';
        // A folder entry that does not stat as a regular file, the shape a permissions fault
        // leaves where one cannot be made on every platform the suite runs on.
        self::assertTrue(mkdir($listed));

        [$state] = $this->reconcile([$listed], LiveFileSnapshot::empty(), expectClear: false);

        self::assertSame([1, 0, []], [$state->stats()->getUnreadableFiles(),
            $state->stats()->getMediaInfoGone(), $state->takeGoneFolders()]);
    }

    public function testFastPathHitCountsAndPerformsNoWrites(): void
    {
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->expects(self::never())->method('softDeleteFile');
        $this->liveFileRegistrar->expects(self::never())->method('insertNewFileRow');
        $this->identityRepository->expects(self::never())->method('setMediaEntryAbsoluteNumber');

        [$state] = $this->reconcile(
            [$this->realFile],
            $this->snapshotMatching($this->realFile),
        );

        self::assertSame(1, $state->stats()->getFastPathHits());
        self::assertSame(0, $state->stats()->getSlowPathChecks());
        self::assertSame([], $state->drainNewRowIds());
    }

    /**
     * A scan that finds a file unchanged fills its empty edge hash and does nothing else with
     * it: no row, no MediaInfo, no live update, and no title in the changed-title ledger.
     */
    public function testAnUnchangedFilesEmptyEdgeHashIsFilledAndNothingElseHappens(): void
    {
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->expects(self::once())->method('fillEmptyEdgeHash')
            ->with(1, $this->realSize, $this->realMtime, 'abc')->willReturn(Result::successWithInt(1));
        $this->mediaFileLifecycleRepository->expects(self::never())->method('softDeleteFile');
        $this->liveFileRegistrar->expects(self::never())->method('insertNewFileRow');
        $this->rowPublisher->expects(self::never())->method('publishFileUpdated');
        $this->rowPublisher->expects(self::never())->method('publishFileRemoved');
        $builder = new LiveFileSnapshotBuilder();
        $builder->add($this->realFile, 1, $this->realSize, $this->realMtime, '/title', false);

        [$state] = $this->reconcile([$this->realFile], $builder->build());

        self::assertSame([1, 0, [], [], []], [
            $state->stats()->getFastPathHits(),
            $state->stats()->getSlowPathChecks(),
            $state->drainNewRowIds(),
            $state->getPendingMediaInfoIds(),
            $state->getChangedTitlePaths(),
        ]);
        self::assertSame([], $this->history->calls);
    }

    public function testForceAbsoluteNumberGateReparsesAFastPathFile(): void
    {
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $directory = $this->createTemporaryDirectory('absolute-fast');
        $file = $directory . '/Show S01E01 - 001.mkv';
        file_put_contents($file, 'x');
        $this->mediaType = 'series';
        $this->realEpisodeParser = new EpisodeParser(
            '/S(?P<season>\d{1,4})E(?P<start>\d{1,4})-E(?P<end>\d{1,4})/i',
            $this->logger,
        );

        $builder = new LiveFileSnapshotBuilder();
        $builder->add($file, 41, (int) filesize($file), (int) filemtime($file), '/title');
        $this->identityRepository->expects(self::once())->method('findMediaEntriesForFile')
            ->with(41)
            ->willReturn(Result::successWithArray([['id' => 91, 'number' => 1]]));
        $this->identityRepository->expects(self::once())->method('setMediaEntryAbsoluteNumber')
            ->with(91, 1, true)
            ->willReturn(Result::success());

        [$state] = $this->reconcile([$file], $builder->build(), true);

        self::assertSame(1, $state->stats()->getFastPathHits());
        self::assertSame([], $state->getChangedTitlePaths());
    }

    public function testForceAbsoluteNumberGateSkipsNonSeriesFastPathFiles(): void
    {
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->episodeParser = $this->createMock(EpisodeParser::class);
        $this->episodeParser->expects(self::never())->method('parse');
        $this->identityRepository->expects(self::never())->method('findMediaEntriesForFile');
        $this->identityRepository->expects(self::never())->method('setMediaEntryAbsoluteNumber');

        [$state] = $this->reconcile(
            [$this->realFile],
            $this->snapshotMatching($this->realFile),
            false,
            true,
        );

        self::assertSame(1, $state->stats()->getFastPathHits());
    }

    public function testForceAbsoluteNumberGateStoresNothingWhenParsedCountsDiffer(): void
    {
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $directory = $this->createTemporaryDirectory('absolute-mismatch');
        $file = $directory . '/Show S01E01-E03 - 001.mkv';
        file_put_contents($file, 'x');
        $this->mediaType = 'series';
        $this->realEpisodeParser = new EpisodeParser(
            '/S(?P<season>\d{1,4})E(?P<start>\d{1,4})-E(?P<end>\d{1,4})/i',
            $this->logger,
        );

        $builder = new LiveFileSnapshotBuilder();
        $builder->add($file, 42, (int) filesize($file), (int) filemtime($file), '/title');
        $this->identityRepository->expects(self::never())->method('findMediaEntriesForFile');
        $this->identityRepository->expects(self::never())->method('setMediaEntryAbsoluteNumber');

        $this->reconcile([$file], $builder->build(), true);
    }

    public function testForceAbsoluteNumberGateRequiresCanonicalEpisodeOrderToMatch(): void
    {
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $directory = $this->createTemporaryDirectory('absolute-order');
        $file = $directory . '/Show S01E01 - 001.mkv';
        file_put_contents($file, 'x');
        $this->mediaType = 'series';
        $this->realEpisodeParser = new EpisodeParser(
            '/S(?P<season>\d{1,4})E(?P<start>\d{1,4})-E(?P<end>\d{1,4})/i',
            $this->logger,
        );

        $builder = new LiveFileSnapshotBuilder();
        $builder->add($file, 43, (int) filesize($file), (int) filemtime($file), '/title');
        $this->identityRepository->expects(self::once())->method('findMediaEntriesForFile')
            ->with(43)
            ->willReturn(Result::successWithArray([['id' => 92, 'number' => 2]]));
        $this->identityRepository->expects(self::never())->method('setMediaEntryAbsoluteNumber');

        $this->reconcile([$file], $builder->build(), true);
    }

    // New

    /** Makes the real file a transport stream, whose end the check decodes. */
    private function useATransportStream(): void
    {
        $this->realFile = $this->createTemporaryFile('sfp', 'sfp.ts');
        file_put_contents($this->realFile, 'x');
        $this->realSize = (int) filesize($this->realFile);
        $this->realMtime = (int) filemtime($this->realFile);
    }

    /**
     * The check a task asks of a file, whose end decodes while the file grows, as a transport
     * stream still being copied does.
     */
    private function stillWrittenWhileCopied(string $path): \App\Library\FileUse\FileStillWritten
    {
        $repository = self::createStub(\App\Library\Files\MediaFileRepository::class);
        $repository->method('findProducedFingerprintByPath')->willReturn(Result::successWithArray([], 'not ours', \App\Core\Models\LogLevel::Debug));

        return new \App\Library\FileUse\FileStillWritten(new \App\Library\FileUse\Probes\MtimeRecencyProbe(
            $repository,
            new ResultHandler($this->logger),
            new \App\Library\FileUse\WriterHandoverRegistry(),
            $this->logger,
            \Tests\Support\FileUse\CompletenessInspectors::decodingWhileTheFileGrows($path),
        ));
    }

    /**
     * A file copied over a library file at its own path keeps its row while the copy runs, so a
     * player open on it plays on, and the scan after the copy reads it as changed.
     */
    public function testAFileStillBeingCopiedOverItsOwnPathKeepsItsRow(): void
    {
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $this->useATransportStream();
        $snapshot = $this->snapshotMatching($this->realFile);
        $this->fileSearch->expects(self::once())->method('clear')->willReturnCallback(function (): void {
            file_put_contents($this->realFile, 'the copy so far');
            clearstatcache(true, $this->realFile);
        });
        $this->stillWritten = $this->stillWrittenWhileCopied($this->realFile);
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(Result::successWithInt(0));
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found([
            'media_file_id' => 1,
            'file_path' => $this->realFile,
            'file_size' => $this->realSize,
            'file_mtime' => $this->realMtime,
            'edge_hash' => 'old-content',
        ]));
        $this->mediaFileLifecycleRepository->expects(self::never())->method('softDeleteFile');
        $this->liveFileRegistrar->expects(self::never())->method('insertNewFileRow');

        [$state] = $this->reconcile([$this->realFile], $snapshot, expectClear: false);

        self::assertSame(0, $state->stats()->getChanged());
        self::assertSame(1, $state->stats()->getStillWritten());
        self::assertSame([$this->realFile], $state->stats()->getStillWrittenPaths());
        self::assertSame([], $state->getPendingMediaInfoIds());
    }

    /** A new file still being copied into its folder gets no row until the scan after the copy. */
    public function testANewFileStillBeingCopiedGetsNoRowYet(): void
    {
        $this->useATransportStream();
        $this->stillWritten = $this->stillWrittenWhileCopied($this->realFile);
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(Result::successWithInt(0));
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $this->liveFileRegistrar->expects(self::never())->method('insertNewFileRow');

        [$state] = $this->reconcile([$this->realFile], LiveFileSnapshot::empty());

        self::assertSame(0, $state->stats()->getNewFiles());
        self::assertSame(1, $state->stats()->getStillWritten());
    }

    /**
     * A new file whose modified time lies ahead of the server's clock, as a copy in flight on a share
     * whose clock runs ahead gets, gets no row yet, though its end decodes, because the scan reads
     * no file whose time the server's clock has not passed.
     */
    public function testANewFileAheadOfTheServersClockGetsNoRowYet(): void
    {
        $this->useATransportStream();
        touch($this->realFile, time() + 30);
        clearstatcache(true, $this->realFile);
        $repository = self::createStub(\App\Library\Files\MediaFileRepository::class);
        $repository->method('findProducedFingerprintByPath')->willReturn(Result::successWithArray([], 'not ours', \App\Core\Models\LogLevel::Debug));
        $this->stillWritten = new \App\Library\FileUse\FileStillWritten(new \App\Library\FileUse\Probes\MtimeRecencyProbe(
            $repository,
            new ResultHandler($this->logger),
            new \App\Library\FileUse\WriterHandoverRegistry(),
            $this->logger,
            \Tests\Support\FileUse\CompletenessInspectors::reportingComplete(),
        ));
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(Result::successWithInt(0));
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $this->liveFileRegistrar->expects(self::never())->method('insertNewFileRow');

        [$state] = $this->reconcile([$this->realFile], LiveFileSnapshot::empty());

        self::assertSame(0, $state->stats()->getNewFiles());
        self::assertSame(1, $state->stats()->getStillWritten());
    }

    public function testNewFileInsertsAndQueuesMediaInfoAndLiveRow(): void
    {
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        // No live match by path or signature. Classified New.
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $this->liveFileRegistrar->expects(self::once())->method('insertNewFileRow')
            ->willReturn(\App\Core\Models\Result::successWithObject(new RegisteredFileRow(mediaFileId: 8, mediaItemId: 4, titleId: 3, titleExistedBefore: false)));

        [$state] = $this->reconcile([$this->realFile], LiveFileSnapshot::empty());

        self::assertSame(1, $state->stats()->getNewFiles());
        self::assertSame([8], $state->getPendingMediaInfoIds());
        self::assertSame([8], $state->drainNewRowIds());
    }

    /**
     * A new file in a tagged folder inside an untagged title folder records that folder, which
     * the title folder warning reads.
     */
    public function testATaggedSubfolderOfAnUntaggedTitleIsRecorded(): void
    {
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $title = $this->createTemporaryDirectory('sfptagged') . '/Kids';
        self::assertSame(['Kids/Bluey {tvdb-1}'], $this->taggedSubfoldersRecordedFor($title, 'Bluey {tvdb-1}/Season 01'));
    }

    /** A tagged folder inside a tagged title folder records nothing. */
    public function testATaggedTitleRecordsNothing(): void
    {
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $title = $this->createTemporaryDirectory('sfptagged') . '/Show {tvdb-9}';
        self::assertSame([], $this->taggedSubfoldersRecordedFor($title, 'Extras {tvdb-9}'));
    }

    /** A file directly in an untagged title folder records nothing. */
    public function testALooseFileRecordsNothing(): void
    {
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $title = $this->createTemporaryDirectory('sfptagged') . '/Kids';
        self::assertSame([], $this->taggedSubfoldersRecordedFor($title, ''));
    }

    /**
     * The prune runs before the note, so a title folder whose one recorded subfolder lost its
     * files takes the subfolder this scan found instead.
     */
    public function testThePruneRunsBeforeTheNote(): void
    {
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $title = $this->createTemporaryDirectory('sfptagged') . '/Kids';
        $this->taggedSubfoldersRecordedFor($title, 'Bluey {tvdb-1}');

        self::assertSame(['prune', 'note'], $this->titleFolderEvidenceCalls);
    }

    /**
     *  An empty title path means no configured library owns the file. The shape a
     * stale {@see \App\Config\Registry\LibraryRegistry} produces when a library path is
     * added while a worker is already draining the queue.
     *
     * Inserting anyway is worse than not indexing: the title path is the title's key, so
     * createTitle('') mints ONE nameless row and every unowned file in the library
     * collapses onto it. Invisible in the UI, unenrichable, and counted as a successful
     * scan. Skipping leaves the file untracked so the next scan can index it correctly.
     */
    public function testAFileNoLibraryOwnsIsRefusedRatherThanFiledUnderANamelessTitle(): void
    {
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));

        // Rebuilt rather than re-stubbed: pipeline() reads the property at call time, so
        // this is the only unambiguous way to override setUp()'s '/title' default.
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->titlePathCache = self::createStub(ScanTitlePathCache::class);
        $this->titlePathCache->method('resolve')->willReturn('');

        $this->liveFileRegistrar->expects(self::never())->method('insertNewFileRow');

        $warnings = [];
        $this->logger->method('warning')->willReturnCallback(
            static function (string $message) use (&$warnings): void {
                $warnings[] = $message;
            },
        );

        [$state] = $this->reconcile([$this->realFile], LiveFileSnapshot::empty());

        self::assertSame(0, $state->stats()->getNewFiles());
        self::assertSame([], $state->getPendingMediaInfoIds());
        self::assertSame([], $state->drainNewRowIds());
        // The ledger stays empty either way, noteChangedTitlePath('') is a no-op, so
        // this pins the outcome that actually differs: no row, and a loud reason.
        self::assertSame([], $state->getChangedTitlePaths());
        self::assertCount(1, $warnings, 'A file that cannot be filed must say so once per file, at warning level.');
        self::assertStringContainsString('No configured library owns this path', $warnings[0]);
        self::assertStringContainsString(PathNormalizer::forDisplay($this->realFile), $warnings[0]);
        // …and it has to be COUNTED, not only logged. The warnings above exist for
        // someone already reading the log; this is the number that carries the refusal
        // into the task's result counts and its closing sentence, so a run that indexed
        // none of what it walked stops looking like an ordinary success.
        self::assertSame(1, $state->stats()->getUnownedFiles());
    }

    /**
     *  The first scan of a library has no live rows, so the planner's estimate is 0,
     * and `max(0, scanned)` is `scanned`, i.e. done over done. Production showed
     * "13,000 of 13,000 files" with BOTH numbers climbing, while the phase reported a
     * full fraction (and therefore the reconcile boundary) from its very first file.
     *
     * The walk knows the answer: on a one-slice plan. What the planner returns for a
     * scope it has no rows for. The file list is complete before the first file is
     * processed.
     */
    public function testTheReconcileDenominatorIsTheWalkNotTheEmptyDatabaseEstimate(): void
    {
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $directory = $this->sliceDirectory('fresh');
        $walk = [];
        for ($index = 0; $index < 60; $index++) {
            $walk[] = $this->fileInside($directory, sprintf('ep%02d.mkv', $index));
        }

        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $this->liveFileRegistrar->method('insertNewFileRow')
            ->willReturn(\App\Core\Models\Result::successWithObject(new RegisteredFileRow(mediaFileId: 1, mediaItemId: 1, titleId: 1, titleExistedBefore: false)));

        $messages = $this->recordedReconcileMessages($walk);

        // The per-file emit fires every 50 files, so 60 walked files produce exactly one
        // mid-walk line. Before the fix it read "50 of 50"; the walk says otherwise.
        $midWalk = array_values(array_filter(
            $messages,
            static fn(string $message): bool => str_contains($message, '50 of '),
        ));
        self::assertNotSame([], $midWalk, 'Expected a mid-walk progress line: ' . implode(' | ', $messages));
        self::assertStringContainsString('50 of 60', $midWalk[0]);
        foreach ($messages as $message) {
            self::assertStringNotContainsString(
                '50 of 50',
                $message,
                'The denominator must never be the numerator while files remain: ' . $message,
            );
        }
    }

    // Renamed / Moved

    public function testRenamedSoftDeletesOldRelinksMediaInfoAndPublishesRemoval(): void
    {
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $oldPath = dirname($this->realFile) . '/old-name.mkv'; // same dir. Renamed
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')
            ->willReturn(Result::successWithArray([['media_file_id' => 7, 'edge_hash' => 'abc', 'file_path' => $oldPath]]));
        $this->mediaFileLifecycleRepository->expects(self::once())->method('softDeleteFile')
            ->with(7, self::anything(), 'renamed')->willReturn(\App\Core\Models\Result::successWithInt(1));
        // The old row rides along, so a film extra keeps its item across the rename.
        $this->liveFileRegistrar->expects(self::once())->method('insertNewFileRow')
            ->with(self::anything(), self::anything(), 7)
            ->willReturn(\App\Core\Models\Result::successWithObject(new RegisteredFileRow(mediaFileId: 8, mediaItemId: 4, titleId: 3, titleExistedBefore: true)));
        $this->mediainfoRepository->expects(self::once())->method('relinkMediaFileId')
            ->with(7, 8)->willReturn(\App\Core\Models\Result::successWithInt(2));
        $this->rowPublisher->expects(self::once())->method('publishFileRemoved')->with(7);

        [$state] = $this->reconcile([$this->realFile], LiveFileSnapshot::empty());

        self::assertSame(1, $state->stats()->getRenamed());
        self::assertSame(0, $state->stats()->getMoved());
        self::assertSame([8], $state->drainNewRowIds());
        // relink returned 2 rows. MediaInfo NOT re-queued for the new file.
        self::assertSame([], $state->getPendingMediaInfoIds());
        // The relinked MediaInfo describes the same bytes, so there is nothing to snapshot.
        self::assertSame([], $this->history->kept);
        self::assertSame([
            [
                'old' => 7,
                'new' => 8,
                'old_name' => 'old-name.mkv',
                'new_name' => basename($this->realFile),
            ],
        ], $this->releaseCarryOvers);
    }

    public function testMovedIsDistinguishedFromRenamedByDirectory(): void
    {
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $oldPath = '/elsewhere/dir/old-name.mkv'; // different dir. Moved
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')
            ->willReturn(Result::successWithArray([['media_file_id' => 7, 'edge_hash' => 'abc', 'file_path' => $oldPath]]));
        $this->mediaFileLifecycleRepository->expects(self::once())->method('softDeleteFile')
            ->with(7, self::anything(), 'moved')->willReturn(\App\Core\Models\Result::successWithInt(1));
        $this->liveFileRegistrar->method('insertNewFileRow')
            ->willReturn(\App\Core\Models\Result::successWithObject(new RegisteredFileRow(mediaFileId: 8, mediaItemId: 4, titleId: 3, titleExistedBefore: false)));
        // 0 relinked rows. The new file IS queued for mediainfo.
        $this->mediainfoRepository->method('relinkMediaFileId')->willReturn(\App\Core\Models\Result::successWithInt(0));

        [$state] = $this->reconcile([$this->realFile], LiveFileSnapshot::empty());

        self::assertSame(1, $state->stats()->getMoved());
        self::assertSame(0, $state->stats()->getRenamed());
        self::assertSame([8], $state->getPendingMediaInfoIds());
    }

    /**
     * A move that leaves its source title holding nothing is counted, so the closing sentence
     * can say so. Nothing is removed, because identity is durable.
     */
    public function testAMoveThatEmptiesItsSourceTitleIsCounted(): void
    {
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $oldPath = '/elsewhere/dir/old-name.mkv';
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')
            ->willReturn(Result::successWithArray([['media_file_id' => 7, 'edge_hash' => 'abc', 'file_path' => $oldPath]]));
        $this->liveFileRegistrar->method('insertNewFileRow')
            ->willReturn(\App\Core\Models\Result::successWithObject(new RegisteredFileRow(mediaFileId: 8, mediaItemId: 4, titleId: 5, titleExistedBefore: false, leftTitleId: 3)));
        $this->mediainfoRepository->method('relinkMediaFileId')->willReturn(\App\Core\Models\Result::successWithInt(0));

        // Title 3 now holds nothing.
        $this->titlesEmptiedByMoves = 1;

        [$state] = $this->reconcile([$this->realFile], LiveFileSnapshot::empty());

        self::assertSame(1, $state->stats()->getMoved());
        self::assertSame(1, $state->stats()->getTitlesEmptiedByMoves());
        self::assertSame([3], $state->getLeftTitleIds(), 'the title the file left, not the one it went to');
    }

    /**
     * A library whose mount went reads as an empty folder, and an identical copy of one
     * of its files sits in another library. The copy is a new file, and the old row stays live
     * for the missing reconcile, which keeps it, so the old title still holds it when the mount
     * returns. Lab scenario `dropped` of R17 moved such rows onto the new title.
     */
    public function testAFileMatchingARowUnderALibraryPathThatListsNothingIsNewNotMoved(): void
    {
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $dropped = $this->sliceDirectory('ANIME');
        $live = $this->sliceDirectory('ANIME-DUB');
        $this->libraryRoots = [PathNormalizer::normalize($dropped), PathNormalizer::normalize($live)];

        self::assertSame([0, 1], $this->movesAndNewFilesFor($dropped . '/Lab Show (2020)/S01E01.mkv', $live));
    }

    /**
     * A share mounted inside a library leaves its empty mount point when it unmounts,
     * while the library path beside it lists entries. A file matching a row on that share is
     * a new file, as the missing reconcile keeps the row.
     */
    public function testAFileMatchingARowUnderAnUnmountedRecordedShareIsNewNotMoved(): void
    {
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $library = $this->sliceDirectory('recorded-move-library');
        $this->fileInside($library, 'Other (2001).mkv');
        $point = PathNormalizer::normalize($library . DIRECTORY_SEPARATOR . 'nas');
        mkdir($point);
        $live = $this->sliceDirectory('recorded-move-target');
        $this->libraryRoots = [PathNormalizer::normalize($library), PathNormalizer::normalize($live)];
        $this->mountRecord = new \Tests\Support\Files\InMemoryMountPointRecord([$point]);
        $this->mountTable = $this->mountTableOf(['/dev/sda1 / ext4 rw 0 0']);
        $this->mediaFileScopeRepository->method('spreadLiveFilePathsUnderPath')->willReturn(Result::successWithArray([$point . '/Film (2010)/Film (2010).mkv']));

        self::assertSame([0, 1], $this->movesAndNewFilesFor($point . '/Film (2010)/Film (2010).mkv', $live));
    }

    /** A row under a library path that still lists entries moves as before. */
    public function testAFileMatchingARowUnderALibraryPathThatListsEntriesMoves(): void
    {
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $old = $this->sliceDirectory('ANIME');
        $this->fileInside($old, 'Other Show');
        $live = $this->sliceDirectory('ANIME-DUB');
        $this->libraryRoots = [PathNormalizer::normalize($old), PathNormalizer::normalize($live)];

        self::assertSame([1, 0], $this->movesAndNewFilesFor($old . '/Lab Show (2020)/S01E01.mkv', $live));
    }

    /**
     * Scans one file in `$targetRoot` whose only same-signature live row is `$oldPath`, which
     * is not on disk, and returns how many files moved and how many were new.
     *
     * @return array{int, int}
     */
    private function movesAndNewFilesFor(string $oldPath, string $targetRoot): array
    {
        $this->realFile = $this->fileInside($targetRoot, 'S01E01.mkv');
        $this->realSize = (int) filesize($this->realFile);
        $this->realMtime = (int) filemtime($this->realFile);
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(Result::successWithInt(0));
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')
            ->willReturn(Result::successWithArray([['media_file_id' => 7, 'edge_hash' => 'abc', 'file_path' => $oldPath, 'title_path' => dirname($oldPath)]]));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(Result::successWithInt(1));
        $this->liveFileRegistrar->method('insertNewFileRow')
            ->willReturn(Result::successWithObject(new RegisteredFileRow(mediaFileId: 8, mediaItemId: 4, titleId: 3, titleExistedBefore: false)));
        $this->mediainfoRepository->method('relinkMediaFileId')->willReturn(Result::successWithInt(0));

        [$state] = $this->reconcile([$this->realFile], LiveFileSnapshot::empty());

        return [$state->stats()->getMoved(), $state->stats()->getNewFiles()];
    }

    /** A run that relocated nothing asks nothing and reports nothing. */
    public function testAScanThatRelocatesNothingCountsNoEmptiedTitle(): void
    {
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $this->liveFileRegistrar->method('insertNewFileRow')
            ->willReturn(\App\Core\Models\Result::successWithObject(new RegisteredFileRow(mediaFileId: 8, mediaItemId: 4, titleId: 3, titleExistedBefore: false)));

        // Set high on purpose: the count must not be asked for, so it must not be reported.
        $this->titlesEmptiedByMoves = 99;

        [$state] = $this->reconcile([$this->realFile], LiveFileSnapshot::empty());

        self::assertSame([], $state->getLeftTitleIds());
        self::assertSame(0, $state->stats()->getTitlesEmptiedByMoves());
    }

    // Relinked (same file, corrected title_path)

    public function testRelinkedUpdatesItemWithoutSoftDeleteOrInsert(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found(null));
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        // Same path, same size+mtime as the live row to 'processed'  to  relink only.
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found([
            'media_file_id' => 9,
            'file_path' => $this->realFile,
            'file_size' => $this->realSize,
            'file_mtime' => $this->realMtime,
        ]));
        $this->identityResolver->method('resolveTitleId')
            ->willReturn(new TitleResolution(id: 3, existedBefore: true));
        $this->identityResolver->expects(self::once())->method('resolveItemIdForEntries')
            ->willReturn(55);
        $this->mediaFileLifecycleRepository->expects(self::once())->method('relinkMediaFileItem')
            ->with(9, 55)->willReturn(Result::success());
        $this->mediaFileLifecycleRepository->expects(self::never())->method('softDeleteFile');
        $this->liveFileRegistrar->expects(self::never())->method('insertNewFileRow');
        $this->rowPublisher->expects(self::once())->method('publishFileUpdated')->with(9);

        [$state] = $this->reconcile([$this->realFile], LiveFileSnapshot::empty());

        self::assertSame(1, $state->stats()->getRelinked());
        self::assertSame([9], $state->drainNewRowIds());
    }

    // Unowned: every disposition that mints identity must refuse

    // The refusal used to live in insertNewFile() alone. The ONE disposition an
    // unowned path is least likely to arrive as. On an install that already has rows,
    // a library that stops matching (removed, re-cased, a title_depth edit) makes every
    // existing file classify as Relinked instead: same file, "different" title_path. So
    // the whole library would have been relinked onto a single nameless title, one file
    // at a time, while the run reported success. Rename/move is worse again. It
    // soft-deletes the live row FIRST and mints inside the same write transaction.

    public function testRelinkIsRefusedWhenNoLibraryOwnsThePath(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found(null));
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found([
            'media_file_id' => 9,
            'file_path' => $this->realFile,
            'file_size' => $this->realSize,
            'file_mtime' => $this->realMtime,
        ]));
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->titlePathCache = self::createStub(ScanTitlePathCache::class);
        $this->titlePathCache->method('resolve')->willReturn('');

        // The row keeps the identity it already has: no re-link, and nothing minted.
        $this->identityResolver->expects(self::never())->method('resolveTitleId');
        $this->identityResolver->expects(self::never())->method('resolveItemIdForEntries');
        $this->mediaFileLifecycleRepository->expects(self::never())->method('relinkMediaFileItem');
        $this->mediaFileLifecycleRepository->expects(self::never())->method('softDeleteFile');

        [$state] = $this->reconcile([$this->realFile], LiveFileSnapshot::empty());

        self::assertSame(0, $state->stats()->getRelinked());
        self::assertSame(1, $state->stats()->getUnownedFiles());
    }

    public function testRenameIsRefusedBeforeTheOldRowIsSoftDeleted(): void
    {
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $oldPath = dirname($this->realFile) . '/old-name.mkv';
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')
            ->willReturn(Result::successWithArray([['media_file_id' => 7, 'edge_hash' => 'abc', 'file_path' => $oldPath]]));
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->titlePathCache = self::createStub(ScanTitlePathCache::class);
        $this->titlePathCache->method('resolve')->willReturn('');

        // BEFORE, not merely instead of: the soft-delete is the first statement in the
        // rename transaction, so a guard placed any later would already have retired the
        // live row by the time it declined to create its replacement.
        $this->mediaFileLifecycleRepository->expects(self::never())->method('softDeleteFile');
        $this->liveFileRegistrar->expects(self::never())->method('insertNewFileRow');
        $this->identityResolver->expects(self::never())->method('resolveTitleId');

        [$state] = $this->reconcile([$this->realFile], LiveFileSnapshot::empty());

        self::assertSame(0, $state->stats()->getRenamed());
        self::assertSame(0, $state->stats()->getMoved());
        self::assertSame(1, $state->stats()->getUnownedFiles());
    }

    public function testRestoredFileIsLeftUnlinkedWhenNoLibraryOwnsThePath(): void
    {
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        // The classifier has already un-deleted the row by the time the pipeline sees it,
        // so this one returns before processFile()'s slow-path guard and needs its own.
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::successWithInt(42));
        $this->mediaFileRepository->expects(self::atLeastOnce())->method('findFileById')->with(42)
            ->willReturn(FileLookup::found($this->fileRowWithoutItem(42)));
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->titlePathCache = self::createStub(ScanTitlePathCache::class);
        $this->titlePathCache->method('resolve')->willReturn('');

        $this->identityResolver->expects(self::never())->method('resolveTitleId');
        $this->mediaFileLifecycleRepository->expects(self::never())->method('relinkMediaFileItem');

        [$state] = $this->reconcile([$this->realFile], LiveFileSnapshot::empty());

        self::assertSame(1, $state->stats()->getUnownedFiles());
    }

    /**
     * A restored row whose media_item_id was nulled by a Tier-2 purge. The one shape
     * that sends {@see ScannedFilePipeline::relinkRestoredFileIfNeeded()} on to mint
     * identity, and therefore the only one the unowned guard there has to survive.
     */
    private function fileRowWithoutItem(int $id): MediaFile
    {
        return new MediaFile(
            id: $id,
            mediaItemId: 0,
            libraryId: null,
            filePath: $this->realFile,
            filename: basename($this->realFile),
            fileExtension: 'mkv',
            fileSize: $this->realSize,
            edgeHash: 'abc',
            fileMtime: $this->realMtime,
            deletedAt: null,
            deletedReason: null,
            createdAt: '2026-08-16 00:00:00',
        );
    }

    // Restored

    public function testARestoredFileEntersTheChangedTitleLedger(): void
    {
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::successWithInt(42));
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found(null));
        $this->liveFileRegistrar->expects(self::never())->method('insertNewFileRow');

        [$state] = $this->reconcile([$this->realFile], LiveFileSnapshot::empty());

        self::assertSame(['/title'], $state->getChangedTitlePaths());
        self::assertSame([42], $state->drainNewRowIds());
    }

    /** A relink announces the changed file only after its existing identity link is updated. */
    public function testARelinkPublishesItsUpdatedFile(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found(null));
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(Result::successWithInt(0));
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found([
            'media_file_id' => 7, 'file_path' => $this->realFile,
            'file_size' => $this->realSize, 'file_mtime' => $this->realMtime,
        ]));
        $this->identityResolver->method('resolveTitleId')->willReturn(new TitleResolution(3, true));
        $this->identityResolver->method('resolveItemIdForEntries')->willReturn(4);
        $this->mediaFileLifecycleRepository->method('relinkMediaFileItem')->willReturn(Result::success());
        $this->rowPublisher->expects(self::once())->method('publishFileUpdated')->with(7);
        $this->mediaFileLifecycleRepository->expects(self::never())->method('softDeleteFile');
        $this->liveFileRegistrar->expects(self::never())->method('insertNewFileRow');

        [$state] = $this->reconcile([$this->realFile], LiveFileSnapshot::empty());

        self::assertSame(['/title'], $state->getChangedTitlePaths());
        self::assertSame([7], $state->drainNewRowIds());
        self::assertSame(1, $state->stats()->getRelinked());
    }

    /** A file that waits in a hidden folder while files trade file names keeps its row, and one beside it that is gone does not. */
    public function testAFileOfAnUnfinishedTradeIsNotMarkedMissing(): void
    {
        $owed = new \Tests\Support\Library\OwedNameTradesFactory();
        $this->unfinishedTrades = $owed->files();
        $folder = dirname($this->realFile);
        $written = $owed->repository->write([
            new \App\Library\Rename\NameTradeMember($folder . '/waits.mkv', $folder . '/other.mkv'),
            new \App\Library\Rename\NameTradeMember($folder . '/other.mkv', $folder . '/waits.mkv'),
        ], new \App\Core\Process\ProcessIdentity(42, 'mark'), 1);
        self::assertTrue($written->isSuccess(), $written->getMessage());
        $builder = new LiveFileSnapshotBuilder();
        $builder->add($folder . '/waits.mkv', 7, 1, 1, '/title');
        $builder->add($folder . '/gone.mkv', 8, 1, 1, '/title');
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(Result::successWithInt(0));
        $this->snapshotRepository->expects(self::once())->method('markMissingLivePathsDeleted')
            ->with([$folder . '/gone.mkv'], self::anything())->willReturn(Result::successWithInt(1));

        [$state] = $this->reconcile([], $builder->build());

        self::assertSame(1, $state->stats()->getMissing());
    }

    /** A refused missing-file pass releases its candidates and publishes no removal. */
    public function testARefusedMissingPassReleasesThePathLedger(): void
    {
        $this->bulkDeleteGuardPercent = 50;
        $this->mediaFileScopeRepository->method('countLiveFiles')->willReturn(Result::successWithInt(1));
        $this->snapshotRepository->expects(self::never())->method('markMissingLivePathsDeleted');
        $this->rowPublisher->expects(self::never())->method('publishFileRemoved');
        $builder = new LiveFileSnapshotBuilder();
        $builder->add(dirname($this->realFile) . '/gone.mkv', 7, 1, 1, '/title');

        [$state] = $this->reconcile([], $builder->build());

        self::assertFalse(($state->getMissingPaths() !== []));
        self::assertSame([], $state->getMissingPathMap());
        self::assertSame([], $state->getChangedTitlePaths());
        self::assertSame(0, $state->stats()->getMissing());
    }

    /** A changed file whose release facts could not be carried leaves them with its old row. */
    public function testAChangedFilesFactsStayWithItsOldRowWhenTheyCouldNotBeCarried(): void
    {
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $this->mediaFileReleaseRepository = $this->createMock(MediaFileReleaseRepository::class);
        $this->mediaFileReleaseRepository->expects(self::once())->method('carryOverAndMerge')->willReturn(Result::databaseFailure('carry refused'));
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(Result::successWithInt(0));
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found([
            'media_file_id' => 1, 'file_path' => $this->realFile, 'file_size' => $this->realSize + 1, 'file_mtime' => $this->realMtime,
        ]));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(Result::successWithInt(1));
        $this->liveFileRegistrar->method('insertNewFileRow')
            ->willReturn(Result::successWithObject(new RegisteredFileRow(mediaFileId: 8, mediaItemId: 5, titleId: 3, titleExistedBefore: true)));
        $this->regenerableCleaner = $this->createMock(RegenerableFileDataCleaner::class);
        $this->regenerableCleaner->expects(self::once())->method('purgeReplaced')->with(1, false)->willReturn(Result::success());
        $this->regenerableCleaner->method('purgeByScope')->willReturn(Result::successWithArray(['mediainfo' => 0, 'mediamanager' => 0]));

        [$state] = $this->reconcile([$this->realFile], LiveFileSnapshot::empty());

        self::assertSame(1, $state->stats()->getChanged());
    }

    /** Retired duplicate rows lose their regenerable data before the walk starts. */
    public function testDuplicateRowsArePurgedByTheirRetiredIds(): void
    {
        $this->mediaFileRemovalRepository->method('dedupeDuplicateLivePathsInScope')
            ->willReturn(Result::successWithArray(['count' => 2, 'purged_ids' => [7, 9]]));
        $this->regenerableCleaner = $this->createMock(RegenerableFileDataCleaner::class);
        $this->regenerableCleaner->expects(self::once())->method('purgeByMediaFileIds')
            ->with([7, 9])->willReturn(Result::success());
        $this->regenerableCleaner->method('purgeByScope')->willReturn(Result::successWithArray(['mediainfo' => 0, 'mediamanager' => 0]));
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(Result::successWithInt(0));

        [$state] = $this->reconcile([], LiveFileSnapshot::empty());

        self::assertSame([], $state->getChangedTitlePaths());
    }

    public function testRestoredFileIsUnseenAndQueuedForLiveInsert(): void
    {
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        // Edge-hash on so the restore lookup runs; a deleted row is revived.
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::successWithInt(42));
        // Restored id resolves to an existing, already-linked row. No re-link work.
        $this->mediaFileRepository->expects(self::once())->method('findFileById')
            ->with(42)->willReturn(FileLookup::found(null));
        $this->mediaFileLifecycleRepository->expects(self::never())->method('softDeleteFile');
        $this->liveFileRegistrar->expects(self::never())->method('insertNewFileRow');

        [$state] = $this->reconcile([$this->realFile], LiveFileSnapshot::empty());

        self::assertSame(1, $state->stats()->getSlowPathChecks());
        self::assertSame([42], $state->drainNewRowIds());
    }

    /**
     * A restored file is a changed row of the scan though it enters no reported bucket, so the
     * media-server reads and the unlisted-file rescans after the walk read it as they read a
     * new file. The table totals need nothing from the scan, because the schema's generation
     * triggers fire on the restore.
     */
    public function testARestoredFileCountsAsAChangedRow(): void
    {
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::successWithInt(42));
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found(null));

        [$state] = $this->reconcile([$this->realFile], LiveFileSnapshot::empty());

        self::assertSame([42], $state->getChangedFileIds());
        self::assertSame([0, 0, 0], [$state->stats()->getNewFiles(), $state->stats()->getMissing(), $state->stats()->getRelinked()]);
    }

    // Unreadable

    public function testUnreadableFileIsCountedButNotProcessed(): void
    {
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileRepository->expects(self::never())->method('findLiveFileByPath');
        $this->liveFileRegistrar->expects(self::never())->method('insertNewFileRow');

        [$state] = $this->reconcile(['/does/not/exist.mkv'], LiveFileSnapshot::empty());

        self::assertSame(1, $state->getTotalScanned());
        self::assertSame(0, $state->stats()->getSlowPathChecks());
        self::assertSame([], $state->drainNewRowIds());
        // Counted, not merely skipped. The walk found this file and the scan indexed
        // one fewer than it saw; without a count that difference appears nowhere a user
        // looks, and a run that dropped 37 files closes as a clean success.
        self::assertSame(1, $state->stats()->getUnreadableFiles());
        self::assertSame(0, $state->stats()->getPathTooLongFiles(), 'A short path is not blamed on the length limit.');
    }

    /**
     * A long share path is counted as such, because that is the one cause with a remedy the
     * user can act on. Windows-only, because a long path opens on Linux, and a long local path
     * is not counted, because PHP opens it on Windows too.
     */
    public function testALongSharePathIsCountedSeparately(): void
    {
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        if (DIRECTORY_SEPARATOR !== '\\') {
            self::markTestSkipped('MAX_PATH is a Windows limit.');
        }

        [$state] = $this->reconcile([
            '//localhost/C$/' . str_repeat('nope/', 60) . 'file.mkv',
            'C:/' . str_repeat('nope/', 60) . 'file.mkv',
        ], LiveFileSnapshot::empty());

        self::assertSame(2, $state->stats()->getUnreadableFiles());
        self::assertSame(1, $state->stats()->getPathTooLongFiles());
    }

    // finalizeMissingFiles: the durable-identity false-positive guard

    public function testMissingSoftDeleteSkipsPathsThatStillExistOnDisk(): void
    {
        $logger = new \Tests\Support\Logging\SpyLogger();
        foreach (['info', 'debug', 'warning', 'error', 'log'] as $level) {
            $this->logger->method($level)->willReturnCallback($logger->$level(...));
        }
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        // The snapshot seeds two live rows that are never seen during the scan:
        // - $this->realFile still exists on disk. Must not be soft-deleted.
        // - /gone/file.mkv is truly absent. Must be soft-deleted.
        $builder = new LiveFileSnapshotBuilder();
        $builder->add($this->realFile, 100, 1, 1, '/t');
        $builder->add('/gone/file.mkv', 200, 1, 1, '/t');
        $snapshot = $builder->build();

        // Only the genuinely-missing path reaches the soft-delete.
        $this->snapshotRepository->expects(self::once())->method('markMissingLivePathsDeleted')
            ->with(['/gone/file.mkv'], self::anything())->willReturn(\App\Core\Models\Result::successWithInt(1));
        // Removal is published for the deleted row only, never the surviving one.
        $this->rowPublisher->expects(self::once())->method('publishFileRemoved')->with(200, '/gone');

        [$state] = $this->reconcile([], $snapshot); // scan sees nothing

        self::assertSame(1, $state->stats()->getMissing());
        $this->assertNormalLog($logger, 'Files still present on disk are kept in the index.');
        self::assertContains('Files kept outside the scan scope: 1', $logger->messagesAt(\App\Core\Models\LogLevel::Debug));
        self::assertFalse(($state->getMissingPaths() !== []), 'Finalization must release the large missing-path index.');
    }

    /**
     * The walk a scan takes in marks the replaced row missing and adds the file that replaced it.
     * The replaced row was one this scan added, so the scan counts two files added and one
     * missing, the rows it wrote and ended, and the files total holds the one file left.
     */
    public function testAWalkTakenInReportsTheRowsItMarkedMissingAndAdded(): void
    {
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $this->liveFileRegistrar->method('insertNewFileRow')
            ->willReturn(Result::successWithObject(new RegisteredFileRow(8, 4, 3, false)));
        $builder = new LiveFileSnapshotBuilder();
        $builder->add('/gone/file.mkv', 200, 1, 1, '/t');
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(Result::successWithInt(1));
        $scan = new ScanState([]);
        $scan->incrementScanned('/gone/file.mkv');
        $scan->incrementNewFiles();
        $scan->queueLiveInsert(200, added: true);

        [$walk] = $this->reconcile([$this->realFile], $builder->build());
        $scan->takeInChangesFrom($walk);

        self::assertSame([1, 2, 1], [$scan->stats()->getTotalScanned(), $scan->stats()->getNewFiles(), $scan->stats()->getMissing()]);
        $later = new ScanState([]);
        $later->noteMarkedMissing(8, '/lib/eight.mkv');
        $later->addMissing(1);
        $scan->takeInChangesFrom($later);
        self::assertSame([0, 2, 2], [$scan->stats()->getTotalScanned(), $scan->stats()->getNewFiles(), $scan->stats()->getMissing()]);
    }

    /**
     * A library-wide scan leaves a work folder's rows alone. Its snapshot holds every live
     * row while its walk covers library roots only, so a work folder file reads as unseen,
     * and one whose file is gone would be soft-deleted by a scan of something else.
     */
    public function testALibraryWideScanLeavesAWorkFoldersRowsAlone(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->libraryRegistry->method('getWorkFolders')->willReturn([
            new Library('downloads', 'Downloads', '', [new LibraryPath('/downloads', 'unknown', 1, null, false)], LibraryKind::WorkFolder),
        ]);
        $builder = new LiveFileSnapshotBuilder();
        $builder->add('/downloads/Release/gone.en.srt', 100, 1, 1, '/downloads/Release');
        $builder->add('/gone/file.mkv', 200, 1, 1, '/t');

        $this->snapshotRepository->expects(self::once())->method('markMissingLivePathsDeleted')
            ->with(['/gone/file.mkv'], self::anything())->willReturn(\App\Core\Models\Result::successWithInt(1));

        [$state] = $this->reconcile([], $builder->build());

        self::assertSame(1, $state->stats()->getMissing());
    }

    /** A row no path holds may be the refused path's, so a library-wide scan marks none of them missing. */
    public function testALibraryWideScanLeavesTheRowsOfARefusedPathAlone(): void
    {
        $root = $this->createTemporaryDirectory('sfp-refused');
        touch($root . '/here.mkv');
        $this->libraryRegistry->method('refusesAPath')->willReturn(true);
        $this->libraryRoots = [$root];
        $builder = new LiveFileSnapshotBuilder();
        $builder->add('/media/films/gone.mkv', 100, 1, 1, '/media/films');
        $builder->add($root . '/gone.mkv', 200, 1, 1, '/t');

        $this->snapshotRepository->expects(self::once())->method('markMissingLivePathsDeleted')
            ->with([$root . '/gone.mkv'], self::anything())->willReturn(\App\Core\Models\Result::successWithInt(1));

        $this->reconcile([], $builder->build());
    }

    /** Filtering a work folder preserves every missing library path and emits each removal. */
    public function testWorkFolderFilteringPreservesAllMissingLibraryFiles(): void
    {
        $root = $this->createTemporaryDirectory('sfp-missing');
        $workRoot = $root . '/downloads';
        $first = $root . '/library/one.mkv';
        $second = $root . '/library/two.mkv';
        $this->libraryRegistry->method('getWorkFolders')->willReturn([
            new Library('downloads', 'Downloads', '', [new LibraryPath($workRoot, 'unknown', 1, null, false)], LibraryKind::WorkFolder),
        ]);
        $builder = new LiveFileSnapshotBuilder();
        $builder->add($workRoot . '/gone.srt', 100, 1, 1, $workRoot);
        $builder->add($first, 200, 1, 1, $root . '/library');
        $builder->add($second, 201, 1, 1, $root . '/library');
        $this->snapshotRepository->expects(self::once())->method('markMissingLivePathsDeleted')
            ->with([$first, $second], self::anything(), 'missing')->willReturn(Result::successWithInt(2));
        $removed = [];
        $this->rowPublisher->expects(self::exactly(2))->method('publishFileRemoved')
            ->willReturnCallback(static function (int $id) use (&$removed): void {
                $removed[] = $id;
            });

        [$state] = $this->reconcile([], $builder->build());

        self::assertSame([200, 201], $removed);
        self::assertSame(2, $state->stats()->getMissing());
        self::assertSame([], $state->getChangedTitlePaths());
        self::assertFalse(($state->getMissingPaths() !== []));
    }

    /**
     * A row whose file was renamed by case alone is gone, and the missing pass says so.
     *
     * `file_exists()` is answered by whichever file a folding mount finds, so the old
     * spelling reads as still on disk and the row was filed under "outside scan scope" and
     * left live for ever. The library then showed two rows for one file. The directory
     * listing is the witness, and it holds on either kind of mount: a case-sensitive one
     * never had the old spelling to begin with.
     *
     * The test above is the other half of this one. A file that is genuinely outside the
     * scan's scope is still listed under its own spelling, so it is still kept.
     */
    public function testARowLeftOnTheOldSpellingOfACaseOnlyRenameIsMissing(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $directory = $this->createTemporaryDirectory('sfpcase');
        $onDisk = $directory . '/ghost.mkv';
        $indexedAs = $directory . '/Ghost.mkv';
        file_put_contents($onDisk, 'x');

        $builder = new LiveFileSnapshotBuilder();
        $builder->add($indexedAs, 300, 1, 1, '/t');
        $snapshot = $builder->build();

        $this->snapshotRepository->expects(self::once())->method('markMissingLivePathsDeleted')
            ->with([$indexedAs], self::anything())->willReturn(\App\Core\Models\Result::successWithInt(1));

        // The walk sees nothing, so the verdict comes from the missing filter alone.
        [$state] = $this->reconcile([], $snapshot);

        self::assertSame(1, $state->stats()->getMissing());
    }

    /**
     * A row under a folder that was renamed by case is missing, and every row under it is.
     *
     * The missing phase holds a stored path and no file on disk to compare it against, so it
     * has no divergence to aim at and asks every component below the walked root instead. The
     * file's own name is listed, because renaming a folder leaves the names beneath it alone,
     * and the folder's name is not. Asking only the last component would have left every row
     * in the folder live beside the copies the walk was about to insert.
     *
     * The root itself is not asked about. Its spelling is the library configuration's, which
     * is the rule `LibraryPathSpelling` states.
     */
    public function testEveryRowUnderAFolderRenamedByCaseIsMissing(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $root = $this->createTemporaryDirectory('sfpfolder');
        mkdir($root . '/show');
        file_put_contents($root . '/show/ep.mkv', 'x');
        $indexedAs = $root . '/Show/ep.mkv';

        $this->configuredScope = [$root];

        $builder = new LiveFileSnapshotBuilder();
        $builder->add($indexedAs, 400, 1, 1, '/t');
        $snapshot = $builder->build();

        $this->snapshotRepository->expects(self::once())->method('markMissingLivePathsDeleted')
            ->with([$indexedAs], self::anything())->willReturn(\App\Core\Models\Result::successWithInt(1));

        [$state] = $this->reconcile([], $snapshot);

        self::assertSame(1, $state->stats()->getMissing());
    }

    // Library exclusion rules

    /**
     *  Tier A's migration behavior, and the reason the false-positive guard above had to
     * learn a third case.
     *
     * A file already in `media_files` when a Tier-A rule is added simply stops being
     * walked. It is still on disk, so the guard would file it under "outside scan scope"
     * and leave the row live for ever. Visible in the app, never revisited, and logged as
     * a warning on every future scan. Retiring it is a SOFT delete with its own reason, so
     * media identity survives and removing the rule brings the row back; it is emphatically
     * not the user-confirmed purge, which is the only thing that deletes identity.
     */
    public function testAnAlreadyIndexedFileCoveredByANewTierARuleIsRetiredNotLeftLive(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        // A path glob rather than an extension: `tempnam()`'s suffix is the platform's
        // business, and a rule that only matches on the development host is a test that only tests
        // that host.
        $this->exclusions = ScanExclusionPolicy::fromLists([], ['*'], [], []);

        $builder = new LiveFileSnapshotBuilder();
        $builder->add($this->realFile, 100, 1, 1, '/t');
        $snapshot = $builder->build();

        $this->captureSoftDeletes();

        // The scan walks nothing: the file was rejected by the discovery filter.
        [$state] = $this->reconcile([], $snapshot);

        self::assertContains(
            [[$this->realFile], DeleteReason::EXCLUDED],
            $this->softDeleteCalls,
            'the still-present but now-excluded row is retired under its own reason',
        );
        // Not counted as missing. It did not vanish, it was excluded.
        self::assertSame(0, $state->stats()->getMissing());
        // The run named no folder and its walk found no file in this one, so the cleanup takes
        // the folder in, as a scan of that folder does.
        self::assertSame([[[dirname($this->realFile)], []]], $this->purgedScopes);
        // It still left the live set, so the cached table totals are invalidated for it.
    }

    /** A run that named no folder cleans up the folders of the files it marked missing. */
    public function testAFullScanCleansUpTheFoldersOfTheFilesItMarkedMissing(): void
    {
        $library = PathNormalizer::normalize($this->sliceDirectory('full-cleanup'));
        $this->fileInside($library, 'kept.mkv');
        $this->libraryRoots = [$library];
        $builder = new LiveFileSnapshotBuilder();
        $builder->add($library . '/Gone/a.mkv', 1, 1, 1, $library . '/Gone');
        $builder->add($library . '/Gone/b.mkv', 2, 1, 1, $library . '/Gone');
        $builder->add($library . '/Other/c.mkv', 3, 1, 1, $library . '/Other');
        $this->captureSoftDeletes();

        [$state] = $this->reconcile([], $builder->build());

        self::assertSame(3, $state->stats()->getMissing());
        self::assertSame([[[$library . '/Gone', $library . '/Other'], []]], $this->purgedScopes);
    }

    /**
     * A share or drive that is not there, or a mount point left empty, is not gone. A full scan
     * cleans up the folder of a file deleted beside it, and nothing under what dropped.
     */
    public function testAFullScanCleansUpNothingUnderStorageThatDropped(): void
    {
        $up = PathNormalizer::normalize($this->sliceDirectory('full-up'));
        $this->fileInside($up, 'kept.mkv');
        $empty = PathNormalizer::normalize($this->sliceDirectory('full-empty'));
        $away = PathNormalizer::normalize($this->sliceDirectory('full-away'));
        $point = $up . '/Hand Film (2000)';
        mkdir($point);
        rmdir($away);
        $this->libraryRoots = [$up, $empty, $away];
        $this->mountRecord = new \Tests\Support\Files\InMemoryMountPointRecord([$point]);
        $this->mountTable = $this->mountTableOf(['/dev/sda1 / ext4 rw 0 0']);
        $this->mediaFileScopeRepository->method('spreadLiveFilePathsUnderPath')->willReturn(Result::successWithArray([$point . '/Film part1.mkv']));
        $builder = new LiveFileSnapshotBuilder();
        foreach ([$up . '/Gone/a.mkv', $empty . '/Film/a.mkv', $empty . '/Film/b.mkv', $away . '/Film/a.mkv', $point . '/Film part1.mkv'] as $index => $path) {
            $builder->add($path, $index + 1, 1, 1, dirname($path));
        }
        $this->captureSoftDeletes();

        [$state] = $this->reconcile([], $builder->build());

        $lost = $state->stats()->getRootsLostDuringScan();
        sort($lost);
        $expected = [$away, $empty, $point];
        sort($expected);
        self::assertSame($expected, $lost);
        self::assertSame([[[$up . '/Gone/a.mkv'], 'missing']], $this->softDeleteCalls);
        self::assertSame([[[$up . '/Gone'], []]], $this->purgedScopes);
    }

    /** A full scan the guard stops writes nothing, and cleans up nothing. */
    public function testAFullScanTheGuardStopsCleansUpNothing(): void
    {
        $this->bulkDeleteGuardPercent = 50;
        $library = PathNormalizer::normalize($this->sliceDirectory('full-stopped'));
        $this->fileInside($library, 'kept.mkv');
        $this->libraryRoots = [$library];
        $this->mediaFileScopeRepository->method('countLiveFiles')->willReturn(Result::successWithInt(1, ''));
        $builder = new LiveFileSnapshotBuilder();
        $builder->add($library . '/Gone/a.mkv', 1, 1, 1, $library . '/Gone');
        $this->captureSoftDeletes();

        [$state] = $this->reconcile([], $builder->build());

        self::assertSame(1, $state->stats()->getRefusedMissing());
        self::assertSame([[], []], [$this->softDeleteCalls, $this->purgedScopes]);
    }

    /**
     * The same retirement, reached through the only-list instead of an exclude rule. This
     * is what makes a newly configured "Only These Extensions" retroactive for free, and
     * it is also why a scan must never be launched against the live library with one set
     * experimentally: every non-matching row retires at once.
     */
    public function testAnAlreadyIndexedFileOutsideANewIndexOnlyListIsRetiredToo(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        // An only-list of `mkv` rather than a glob: tempnam()'s suffix is the platform's
        // business, but it is certainly not `.mkv`, so the verdict holds on every box.
        $this->exclusions = ScanExclusionPolicy::fromLists([], [], [], [], ['mkv'], []);

        $builder = new LiveFileSnapshotBuilder();
        $builder->add($this->realFile, 100, 1, 1, '/t');
        $snapshot = $builder->build();

        $this->captureSoftDeletes();

        [$state] = $this->reconcile([], $snapshot);

        self::assertContains(
            [[$this->realFile], DeleteReason::EXCLUDED],
            $this->softDeleteCalls,
            'a row outside a new only-list retires under the same reversible reason',
        );
        self::assertSame(0, $state->stats()->getMissing());
    }

    public function testAStillPresentFileWithNoExclusionRuleIsStillLeftAlone(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        // The original guard, unchanged: without a matching rule, "on disk but unwalked"
        // must stay live. Breaking this would soft-delete a slice boundary's worth of
        // real files.
        $this->exclusions = ScanExclusionPolicy::fromLists(['nfo'], [], [], []);

        $builder = new LiveFileSnapshotBuilder();
        $builder->add($this->realFile, 100, 1, 1, '/t');
        $snapshot = $builder->build();

        $this->captureSoftDeletes();

        [$state] = $this->reconcile([], $snapshot);

        foreach ($this->softDeleteCalls as [$paths, $reason]) {
            self::assertNotContains($this->realFile, $paths, 'reason=' . $reason);
        }
        self::assertSame(0, $state->stats()->getMissing());
    }

    /**
     * Starts recording `markMissingLivePathsDeleted()` calls into
     * {@see $softDeleteCalls} as `[paths, reason]`.
     *
     * A count-based expectation cannot be used here: finalization always calls the method
     * for the genuinely-missing set as well, even when that set is empty. Recording goes
     * through a TestCase method rather than a by-reference sink, matching
     * {@see recordProgress()}. PHPStan cannot see a property only a closure reference
     * writes.
     */
    private function captureSoftDeletes(): void
    {
        $this->softDeleteCalls = [];
        $this->snapshotRepository->method('markMissingLivePathsDeleted')
            ->willReturnCallback(
                function (array $paths, string $now, string $reason = 'missing'): \App\Core\Models\Result {
                    $this->recordSoftDelete(
                        array_values(array_map(Cast::toString(...), $paths)),
                        $reason,
                    );
                    return \App\Core\Models\Result::successWithInt(count($paths));
                },
            );
    }

    /** @param list<string> $paths */
    public function recordSoftDelete(array $paths, string $reason): void
    {
        $this->softDeleteCalls[] = [$paths, $reason];
    }

    /**
     * Tier B's cheap half: a newly indexed file that a rule covers is inserted like any
     * other, but never enters the mediainfo queue.
     */
    public function testATierBFileIsIndexedButNeverQueuedForMediaInfo(): void
    {
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->exclusions = ScanExclusionPolicy::fromLists([], [], [], ['*']);

        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $this->liveFileRegistrar->method('insertNewFileRow')
            ->willReturn(\App\Core\Models\Result::successWithObject(new RegisteredFileRow(mediaFileId: 8, mediaItemId: 4, titleId: 3, titleExistedBefore: false)));

        [$state] = $this->reconcile([$this->realFile], LiveFileSnapshot::empty());

        self::assertSame(1, $state->stats()->getNewFiles(), 'the row is still created — this is not tier A');
        self::assertSame([8], $state->drainNewRowIds(), 'and it is still published to the media table');
        self::assertSame([], $state->getPendingMediaInfoIds(), 'but no probe is queued for it');
    }

    /** Tier B's only-list at the same in-memory gate: indexed, published, never probed. */
    public function testANewFileOutsideTheEnrichOnlyListIsIndexedButNeverQueued(): void
    {
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->exclusions = ScanExclusionPolicy::fromLists([], [], [], [], [], ['mkv']);

        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $this->liveFileRegistrar->method('insertNewFileRow')
            ->willReturn(\App\Core\Models\Result::successWithObject(new RegisteredFileRow(mediaFileId: 8, mediaItemId: 4, titleId: 3, titleExistedBefore: false)));

        [$state] = $this->reconcile([$this->realFile], LiveFileSnapshot::empty());

        self::assertSame(1, $state->stats()->getNewFiles(), 'still indexed — this is not tier A');
        self::assertSame([8], $state->drainNewRowIds());
        self::assertSame([], $state->getPendingMediaInfoIds(), 'but no probe is queued for it');
    }

    public function testAFileWithNoTierBRuleIsStillQueuedForMediaInfo(): void
    {
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        // The counterpart that makes the test above mean something.
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $this->liveFileRegistrar->method('insertNewFileRow')
            ->willReturn(\App\Core\Models\Result::successWithObject(new RegisteredFileRow(mediaFileId: 8, mediaItemId: 4, titleId: 3, titleExistedBefore: false)));

        [$state] = $this->reconcile([$this->realFile], LiveFileSnapshot::empty());

        self::assertSame([8], $state->getPendingMediaInfoIds());
    }

    // getCleanupScope fallback

    public function testCleanupScopeFallsBackToScannedFileDirectoriesWhenConfigEmpty(): void
    {
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        // No explicit config scope. Cleanup dirs are derived from the scanned files.
        [, $cleanupDirs, $cleanupFiles] = $this->reconcile(
            [$this->realFile],
            $this->snapshotMatching($this->realFile), // FastPath: no writes
        );

        self::assertSame([dirname($this->realFile)], $cleanupDirs);
        self::assertSame([], $cleanupFiles);
    }

    public function testDeduplicationPrecedesTheSingleSnapshotBuild(): void
    {
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $scope = new ScanScope();
        $dedupeFinished = false;
        $snapshot = $this->snapshotMatching($this->realFile);

        $this->fileSearch->method('getFiles')->willReturn([$this->realFile]);
        $this->fileSearch->expects(self::once())->method('clear');
        $this->mediaFileRemovalRepository->expects(self::once())
            ->method('dedupeDuplicateLivePathsInScope')
            ->willReturnCallback(static function () use (&$dedupeFinished): Result {
                $dedupeFinished = true;
                return \App\Core\Models\Result::successWithArray(['count' => 1, 'purged_ids' => []]);
            });
        $this->snapshotRepository->expects(self::once())
            ->method('getLiveFileSnapshotForScope')
            ->willReturnCallback(static function () use (&$dedupeFinished, $snapshot): LiveFileSnapshot {
                self::assertTrue($dedupeFinished, 'Snapshot must be built after deduplication.');
                return $snapshot;
            });

        [$state] = $this->pipeline()->reconcile(
            $this->rowPublisher,
            self::buildScanProgressReporterFactory(StubConnectionRegistry::allScanProviders()->providers())->inert(),
            $scope,
        );

        // The retired duplicate left the live set before the state existed, and is still
        // what makes this scan invalidate the cached table totals.
    }

    // Sliced reconcile

    // A scan whose scope splits into several slices walks, snapshots and diffs one slice at
    // a time, throwing each slice's state away before the next. The two tests below pin the
    // single behavior that costs: missing-file finalization is deferred to the end of the
    // whole scan, so a file that moves BETWEEN slices is still recognized as a move.

    // Finalizing per slice would instead soft-delete the source row as "missing" while the
    // destination slice had not been walked yet, and the destination would then classify as
    // New. Re-extracting mediainfo that a move relinks for free. Nothing is corrupted (media
    // identity is durable), and nothing is reported: the scan says it succeeded either way.

    public function testAFileMovedIntoALaterSliceIsStillAMoveNotAMissingFile(): void
    {
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        // Source slice first: slice A's walk finds nothing, so it defers the old path as a
        // missing candidate. Slice B then finds the file at its new path and must REVOKE
        // that claim. This is the deferred-ledger wiring, and the only reason it works.
        $sourceDirectory = $this->sliceDirectory('source');
        $destinationDirectory = $this->sliceDirectory('destination');
        $oldPath = $sourceDirectory . '/moved.mkv';
        $newPath = $this->fileInside($destinationDirectory, 'moved.mkv');

        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')
            ->willReturn(Result::successWithArray([['media_file_id' => 7, 'edge_hash' => 'abc', 'file_path' => $oldPath]]));
        $this->mediaFileLifecycleRepository->expects(self::once())->method('softDeleteFile')
            ->with(7, self::anything(), 'moved')->willReturn(\App\Core\Models\Result::successWithInt(1));
        $this->liveFileRegistrar->method('insertNewFileRow')
            ->willReturn(\App\Core\Models\Result::successWithObject(new RegisteredFileRow(mediaFileId: 8, mediaItemId: 4, titleId: 3, titleExistedBefore: true)));
        $this->mediainfoRepository->method('relinkMediaFileId')->willReturn(\App\Core\Models\Result::successWithInt(3));

        // The move already soft-deleted the source row, so nothing may reach the
        // missing-file pass. An empty list is the assertion.
        $this->snapshotRepository->expects(self::once())->method('markMissingLivePathsDeleted')
            ->with([], self::anything())->willReturn(\App\Core\Models\Result::successWithInt(0));

        [$state] = $this->reconcileSlices([
            $sourceDirectory      => ['walk' => [], 'live' => [$oldPath => 7]],
            $destinationDirectory => ['walk' => [$newPath], 'live' => []],
        ]);

        self::assertSame(1, $state->stats()->getMoved());
        self::assertSame(0, $state->stats()->getMissing());
        self::assertSame([8], $state->drainNewRowIds());
    }

    /**
     * The progress bar prices the media server reads an earlier scan left for the folders this
     * walk reads, so a trigger scan of one folder does not price the first fill of a library
     * whose first scan it does not finish.
     */
    public function testTheFillIsPricedForTheFoldersTheWalkReads(): void
    {
        $directory = $this->sliceDirectory('trigger');
        $asked = [];
        $estimate = self::createStub(\App\MediaServer\Sync\MediaServerFillEstimate::class);
        $estimate->method('secondsByService')->willReturnCallback(static function (array $services, \App\Library\Scanner\ScanFence $fence) use (&$asked): array {
            $asked[] = $fence->paths();

            return [];
        });
        $logger = self::createStub(LoggerInterface::class);
        $reporter = static fn(): \App\Library\Scanner\ScanProgressReporter => new \App\Library\Scanner\ScanProgressReporter(
            \App\Library\ValueObjects\ScanPlan::fromGates(\App\Library\ValueObjects\ScanGates::scan(), ['plex']),
            new \Tests\Support\RecordingScanProgressListener(),
            new \App\Core\Utils\SystemMonotonicClock(),
            $logger,
            workloadCounter: new \App\Library\Scanner\ScanWorkloadCounter(
                self::createStub(ScanTitlePathCache::class),
                self::createStub(\App\Config\Registry\LibraryRegistry::class),
                $estimate,
                new \App\MediaManager\MediaManagerScanSyncs([]),
                self::createStub(\App\Library\Libraries\LibraryFirstScans::class),
                self::createStub(\App\Library\Libraries\UnscannedFileCounter::class),
                self::createStub(\App\Library\Files\LiveFileSnapshotRepository::class),
                new \App\Core\Utils\ResultHandler($logger),
                self::createStub(\App\Library\Identity\MediaIdentityRepository::class),
                self::createStub(\App\MediaInfo\Database\MediaInfoRepository::class),
            ),
        );
        $this->mediaFileRemovalRepository->method('dedupeDuplicateLivePathsInScope')
            ->willReturn(\App\Core\Models\Result::successWithArray(['count' => 0, 'purged_ids' => []]));
        $this->fileSearch->method('getFiles')->willReturn([]);
        $this->snapshotRepository->method('getLiveFileSnapshotForScope')->willReturn(LiveFileSnapshot::empty());
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));

        $this->pipeline()->reconcile($this->rowPublisher, $reporter(), new ScanScope([$directory]));

        self::assertSame([[\App\Core\Utils\PathNormalizer::normalize($directory)]], $asked);

        // A root the scan cannot open, or that is gone, holds no library's fill back, so its
        // library's reads are priced too.
        $asked = [];
        $this->pipeline()->reconcile($this->rowPublisher, $reporter(), new ScanScope(
            [$directory],
            unavailableDirectories: [new \App\Library\ValueObjects\UnreachableDirectory('/n/Share')],
            vanishedDirectories: ['/v/Gone'],
        ));

        self::assertSame([[\App\Core\Utils\PathNormalizer::normalize($directory), '/n/Share', '/v/Gone']], $asked);
    }

    public function testAFileMovedOutOfALaterSliceIsStillAMoveNotAMissingFile(): void
    {
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        // The mirror order: the destination is walked first, so the move soft-deletes the
        // source row before the source slice is snapshotted at all. Each slice snapshots
        // lazily, at its own turn, so the already-deleted row is simply not in it.
        $destinationDirectory = $this->sliceDirectory('destination');
        $sourceDirectory = $this->sliceDirectory('source');
        $oldPath = $sourceDirectory . '/moved.mkv';
        $newPath = $this->fileInside($destinationDirectory, 'moved.mkv');

        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')
            ->willReturn(Result::successWithArray([['media_file_id' => 7, 'edge_hash' => 'abc', 'file_path' => $oldPath]]));
        $this->mediaFileLifecycleRepository->expects(self::once())->method('softDeleteFile')
            ->with(7, self::anything(), 'moved')->willReturn(\App\Core\Models\Result::successWithInt(1));
        $this->liveFileRegistrar->method('insertNewFileRow')
            ->willReturn(\App\Core\Models\Result::successWithObject(new RegisteredFileRow(mediaFileId: 8, mediaItemId: 4, titleId: 3, titleExistedBefore: true)));
        $this->mediainfoRepository->method('relinkMediaFileId')->willReturn(\App\Core\Models\Result::successWithInt(3));

        $this->snapshotRepository->expects(self::once())->method('markMissingLivePathsDeleted')
            ->with([], self::anything())->willReturn(\App\Core\Models\Result::successWithInt(0));

        [$state] = $this->reconcileSlices([
            $destinationDirectory => ['walk' => [$newPath], 'live' => []],
            // Snapshotted after the move already soft-deleted row 7, so it is absent here.
            // Exactly what the live query returns, since it filters deleted_at IS NULL.
            $sourceDirectory      => ['walk' => [], 'live' => []],
        ]);

        self::assertSame(1, $state->stats()->getMoved());
        self::assertSame(0, $state->stats()->getMissing());
    }

    public function testAFileDeletedFromAnEarlySliceIsSoftDeletedOnceAtTheEnd(): void
    {
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        // The other half of deferral: a genuinely vanished file must still be collected by
        // its slice and soft-deleted. Once, in the single end-of-scan pass.
        $firstDirectory = $this->sliceDirectory('first');
        $secondDirectory = $this->sliceDirectory('second');
        $goneForever = $firstDirectory . '/gone.mkv';
        $survivor = $this->fileInside($secondDirectory, 'kept.mkv');

        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $this->liveFileRegistrar->method('insertNewFileRow')
            ->willReturn(\App\Core\Models\Result::successWithObject(new RegisteredFileRow(mediaFileId: 9, mediaItemId: 4, titleId: 3, titleExistedBefore: true)));

        $this->snapshotRepository->expects(self::once())->method('markMissingLivePathsDeleted')
            ->with([$goneForever], self::anything())->willReturn(\App\Core\Models\Result::successWithInt(1));
        $this->rowPublisher->expects(self::once())->method('publishFileRemoved')->with(300);

        [$state] = $this->reconcileSlices([
            $firstDirectory  => ['walk' => [], 'live' => [$goneForever => 300]],
            $secondDirectory => ['walk' => [$survivor], 'live' => []],
        ]);

        self::assertSame(1, $state->stats()->getMissing());
        self::assertFalse(($state->getMissingPaths() !== []), 'Finalization must release both missing-path indexes.');
    }

    public function testEverySliceIsWalkedAndSnapshottedExactlyOnce(): void
    {
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $firstDirectory = $this->sliceDirectory('first');
        $secondDirectory = $this->sliceDirectory('second');

        $this->fileSearch->expects(self::exactly(2))->method('searchScope');
        // Cleared per slice: the walk list must not outlive the slice that built it.
        $this->fileSearch->expects(self::exactly(2))->method('clear');
        $this->fileSearch->expects(self::never())->method('search');

        $this->reconcileSlices([
            $firstDirectory  => ['walk' => [], 'live' => []],
            $secondDirectory => ['walk' => [], 'live' => []],
        ]);
    }

    // helpers

    // The changed-title ledger, PRODUCER side

    // docs/LIBRARY_SCAN_CONTRACT.md rides entirely on this ledger: a plain scan's
    // Servarr/Plex phases are scoped to `ScanState::getChangedTitlePaths()`, so an empty
    // ledger means no remote work at all. Its "Enforced by" table pins the CONSUMER half
    //. `ScanEnrichmentRunnerTest` proves an empty ledger contacts nobody, and that a
    // force pass ignores it. Nothing pinned the half that fills it.

    // Measured 2026-09-02: the `noteChangedTitlePath()` call in each of the three
    // reconcile dispositions that change a title's file set. Rename/move, relink, and
    // new file. Could be deleted individually with all 12,795 tests green. Delete
    // one and the scan still reports `new=1`, still writes the row, still says it
    // succeeded; the title simply never gets its Servarr/Plex metadata, on this run or
    // any later one, because the next scan finds nothing changed either. That is the same
    // class of silent, correct-looking regression the contract document exists for, only
    // pointing the other way: not a scan that does too much, but one that quietly stops
    // doing the little it should.

    // (The restored-file disposition's note was already held, by the slice tests.)

    public function testANewFileEntersItsTitleInTheChangedTitleLedger(): void
    {
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $this->liveFileRegistrar->method('insertNewFileRow')
            ->willReturn(\App\Core\Models\Result::successWithObject(new RegisteredFileRow(mediaFileId: 8, mediaItemId: 4, titleId: 3, titleExistedBefore: false)));

        [$state] = $this->reconcile([$this->realFile], LiveFileSnapshot::empty());

        self::assertSame(1, $state->stats()->getNewFiles());
        self::assertSame(['/title'], $state->getChangedTitlePaths());
    }

    /**
     * SF1: the walk owes the title folder a media manager read before it writes the new file,
     * so a scan killed between the write and its media manager phases leaves the debt.
     */
    public function testANewFilesTitleIsOwedAMediaManagerReadBeforeItsRowIsWritten(): void
    {
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $this->useFileNamed('Show - S01E01.mkv');
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(Result::successWithInt(0));
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $events = [];
        $this->liveFileRegistrar->method('insertNewFileRow')->willReturnCallback(static function () use (&$events): Result {
            $events[] = 'insert';
            return Result::successWithObject(new RegisteredFileRow(mediaFileId: 8, mediaItemId: 4, titleId: 3, titleExistedBefore: false));
        });
        $owedReads = self::createStub(\App\MediaManager\MediaManagerOwedReads::class);
        $owedReads->method('owe')->willReturnCallback(static function (array $paths) use (&$events): void {
            $events[] = ['owe', $paths];
        });
        $this->owedReads = $owedReads;

        $this->reconcile([$this->realFile], LiveFileSnapshot::empty());

        self::assertSame([['owe', ['/title']], 'insert'], $events);
    }

    /**
     * The walk opens each library's media-server fill record once, before its first write there,
     * so a scan killed between that write and its media-server settle leaves the next scan the
     * files it added, and a library it did not write into stays closed. The new files of a folder
     * are written together, so each opens its library as the walk meets it and the batch writes
     * after every open.
     */
    public function testTheWalkOpensEachLibrarysFillRecordOnceBeforeItsFirstWriteThere(): void
    {
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(Result::successWithInt(0));
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $second = $this->createTemporaryFile('sfp', 'sfp-second.tmp');
        file_put_contents($second, 'xy');
        $third = $this->createTemporaryFile('sfp', 'sfp-third.tmp');
        file_put_contents($third, 'xyz');
        $this->libraryRegistry->method('findLibraryOrWorkFolderPathForPath')->willReturnCallback(
            static fn(string $path): LibraryPath => new LibraryPath(str_contains($path, 'third') ? '/b' : '/a', 'movie', 1, null, false),
        );
        $events = [];
        $nextId = 8;
        $this->liveFileRegistrar->method('insertNewFileRow')->willReturnCallback(static function () use (&$events, &$nextId): Result {
            $events[] = 'insert';
            return Result::successWithObject(new RegisteredFileRow(mediaFileId: $nextId++, mediaItemId: 4, titleId: 3, titleExistedBefore: false));
        });
        $fills = $this->createMock(\App\MediaServer\Sync\MediaServerLibraryFills::class);
        $fills->expects(self::exactly(2))->method('openLibraryOf')->willReturnCallback(static function (string $path) use (&$events): array {
            $events[] = 'open ' . basename($path);
            return str_contains($path, 'third') ? [] : [7 => [1]];
        });
        $this->mediaServerLibraryFills = $fills;

        [$state] = $this->reconcile([$this->realFile, $second, $third], LiveFileSnapshot::empty());

        self::assertSame(['open ' . basename($this->realFile), 'open ' . basename($third), 'insert', 'insert', 'insert'], $events);
        self::assertSame([7 => [1]], $state->getMediaServerOpenedFills(), 'library b was open already or has no record');
    }

    /** A walk that writes nothing opens nothing, so a scan that found no change costs no write. */
    public function testAWalkThatWritesNothingOpensNoFillRecord(): void
    {
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(Result::successWithInt(0));
        $fills = $this->createMock(\App\MediaServer\Sync\MediaServerLibraryFills::class);
        $fills->expects(self::never())->method('openLibraryOf');
        $this->mediaServerLibraryFills = $fills;

        [$state] = $this->reconcile([$this->realFile], $this->snapshotMatching($this->realFile));

        self::assertSame([], $state->getMediaServerOpenedFills());
    }

    /** The folder of a file the database does not hold may be a title that moved there. */
    public function testANewFileOffersItsTitleFolderToTheMovedTitleClaim(): void
    {
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(Result::successWithInt(0));
        $claims = $this->createMock(\App\Library\Identity\MovedTitleClaims::class);
        $claims->expects(self::once())->method('claim')->with(['/title' => $this->realFile])->willReturn([]);
        $this->movedTitleClaims = $claims;
        $this->liveFileRegistrar->method('insertNewFileRow')
            ->willReturn(Result::successWithObject(new RegisteredFileRow(mediaFileId: 8, mediaItemId: 5, titleId: 3, titleExistedBefore: false)));

        $this->reconcile([$this->realFile], LiveFileSnapshot::empty());
    }

    /**
     * A file whose row the database did not answer about is left as it is: the scan registers
     * no second row for it and marks nothing missing, so the next scan asks again.
     */
    public function testAFileWhoseRowReadFailsIsLeftForTheNextScan(): void
    {
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::failed());
        $this->snapshotRepository->expects(self::once())->method('markMissingLivePathsDeleted')->with([])->willReturn(Result::successWithInt(0));
        $this->liveFileRegistrar->expects(self::never())->method('insertNewFileRow');
        $this->mediaFileLifecycleRepository->expects(self::never())->method('tryRestoreDeletedFile');

        $this->reconcile([$this->realFile], LiveFileSnapshot::empty());
    }

    public function testAFileTheDatabaseHoldsOffersNothing(): void
    {
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(Result::successWithInt(0));
        $claims = $this->createMock(\App\Library\Identity\MovedTitleClaims::class);
        $claims->expects(self::never())->method('claim');
        $this->movedTitleClaims = $claims;

        $this->reconcile([$this->realFile], $this->snapshotMatching($this->realFile));
    }

    /** A restored file's title is owed a read too, and a fast path hit owes nothing. */
    public function testARestoredFileOwesARead(): void
    {
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->useFileNamed('Show - S01E01.mkv');
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::successWithInt(42));
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found(null));
        $owedReads = $this->createMock(\App\MediaManager\MediaManagerOwedReads::class);
        $owedReads->expects(self::once())->method('owe')->with(['/title']);
        $this->owedReads = $owedReads;

        $this->reconcile([$this->realFile], LiveFileSnapshot::empty());
    }

    /**
     * A sidecar no media manager tracks, as an NFO file or a thumbnail another program wrote,
     * owes no media manager read, and enters the ledger with its file kind, so a media manager
     * is not asked about its title again.
     */
    #[DataProvider('sidecars')]
    public function testANewSidecarOwesNoMediaManagerReadAndEntersTheLedgerWithItsKind(string $name, string $category): void
    {
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $this->useFileNamed($name);
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(Result::successWithInt(0));
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $this->liveFileRegistrar->method('insertNewFileRow')
            ->willReturn(Result::successWithObject(new RegisteredFileRow(mediaFileId: 8, mediaItemId: 4, titleId: 3, titleExistedBefore: true)));
        $owedReads = $this->createMock(\App\MediaManager\MediaManagerOwedReads::class);
        $owedReads->expects(self::never())->method('owe');
        $this->owedReads = $owedReads;

        [$state] = $this->reconcile([$this->realFile], LiveFileSnapshot::empty());

        self::assertSame(['/title'], $state->getChangedTitlePaths(), 'The scan still enriches what it found.');
        self::assertSame([], $state->changedTitlePathsReading(['video', 'audio']), $name . ' makes no title changed for a media manager.');
        self::assertSame(['/title'], $state->changedTitlePathsReading([$category]));
    }

    /** @return array<string, array{string, string}> */
    public static function sidecars(): array
    {
        return ['an NFO file' => ['Show - S01E01.nfo', 'text'], 'a thumbnail' => ['Show - S01E01-thumb.jpg', 'image'], 'a PNG' => ['poster.png', 'image']];
    }

    /**
     * A file of a kind no source names, as a disc image, a `.strm` file, or a file with no
     * extension, is every source's change. Sonarr and Radarr import disc images and `.strm`
     * files, and Jellyfin and Emby play them, so a title whose only file is one is still
     * asked about by the scan that finds it.
     */
    #[DataProvider('kindsNoSourceNames')]
    public function testAFileOfAKindNoSourceNamesOwesAReadAndChangesTheTitleForEverySource(string $name): void
    {
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $this->useFileNamed($name);
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(Result::successWithInt(0));
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $this->liveFileRegistrar->method('insertNewFileRow')
            ->willReturn(Result::successWithObject(new RegisteredFileRow(mediaFileId: 8, mediaItemId: 4, titleId: 3, titleExistedBefore: false)));
        $owedReads = $this->createMock(\App\MediaManager\MediaManagerOwedReads::class);
        $owedReads->expects(self::once())->method('owe')->with(['/title']);
        $this->owedReads = $owedReads;

        [$state] = $this->reconcile([$this->realFile], LiveFileSnapshot::empty());

        self::assertSame(['/title'], $state->changedTitlePathsReading(['video', 'audio']), $name . ' changes the title for a media manager.');
        self::assertSame(['/title'], $state->changedTitlePathsReading(['video', 'audio', 'subtitle']), $name . ' changes the title for Plex.');
    }

    /** @return array<string, array{string}> */
    public static function kindsNoSourceNames(): array
    {
        return ['a disc image' => ['Movie (2001).iso'], 'a stream link' => ['Movie (2001).strm'], 'no extension' => ['Movie (2001)'], 'a playlist' => ['Movie (2001).m3u']];
    }

    /** A restored sidecar owes no media manager read either. */
    public function testARestoredSidecarOwesNoRead(): void
    {
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->useFileNamed('Show - S01E01-thumb.jpg');
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::successWithInt(42));
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found(null));
        $owedReads = $this->createMock(\App\MediaManager\MediaManagerOwedReads::class);
        $owedReads->expects(self::never())->method('owe');
        $this->owedReads = $owedReads;

        [$state] = $this->reconcile([$this->realFile], LiveFileSnapshot::empty());

        self::assertSame([], $state->changedTitlePathsReading(['video', 'audio']));
    }

    /** Points the test's real file at a file of the given name, so its extension is a media kind. */
    private function useFileNamed(string $name): void
    {
        $this->realFile = $this->createTemporaryDirectory('sfp-named') . '/' . $name;
        file_put_contents($this->realFile, 'x');
        $this->realSize = (int) filesize($this->realFile);
        $this->realMtime = (int) filemtime($this->realFile);
    }

    public function testAFastPathHitOwesNoRead(): void
    {
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(Result::successWithInt(0));
        $owedReads = $this->createMock(\App\MediaManager\MediaManagerOwedReads::class);
        $owedReads->expects(self::never())->method('owe');
        $this->owedReads = $owedReads;

        $this->reconcile([$this->realFile], $this->snapshotMatching($this->realFile));
    }

    /**
     *  And the deliberate exclusion beside it: the SOURCE title of a move is not in the
     * ledger. Its own metadata is unchanged and the old row's regenerable data is purged
     * in the same transaction, so re-fetching it from Servarr/Plex would buy nothing,
     * while costing a title-path resolve per moved file and widening the Plex scope.
     */
    public function testAMoveEntersTheDestinationTitleAndNotTheSource(): void
    {
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $oldPath = '/elsewhere/dir/old-name.mkv';

        // Rebuilt rather than re-stubbed: pipeline() reads the property at call time, so
        // this is the only unambiguous way to override setUp()'s '/title' default.
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->titlePathCache = self::createStub(ScanTitlePathCache::class);
        $this->titlePathCache->method('resolve')->willReturnCallback(
            fn(string $path): string => $path === $oldPath ? '/source-title' : '/destination-title',
        );

        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')
            ->willReturn(Result::successWithArray([['media_file_id' => 7, 'edge_hash' => 'abc', 'file_path' => $oldPath, 'title_path' => '/source-title']]));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(1));
        $this->liveFileRegistrar->method('insertNewFileRow')
            ->willReturn(\App\Core\Models\Result::successWithObject(new RegisteredFileRow(mediaFileId: 8, mediaItemId: 4, titleId: 3, titleExistedBefore: true)));
        $this->mediainfoRepository->method('relinkMediaFileId')->willReturn(\App\Core\Models\Result::successWithInt(1));

        [$state] = $this->reconcile([$this->realFile], LiveFileSnapshot::empty());

        self::assertSame(1, $state->stats()->getMoved());
        self::assertSame(['/destination-title'], $state->getChangedTitlePaths());
        self::assertSame(['/source-title' => ['/destination-title']], $state->getMoveDestinations());
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function movedFiles(): iterable
    {
        yield 'an NFO file' => ['tvshow.nfo', ['/destination-title', '/source-title']];
        yield 'a video' => ['S01E01.mkv', []];
    }

    /**
     * A moved NFO file leaves the folder it left NFO-only, so the media servers' notify cap does
     * not count it as a folder with changed media, and a moved video leaves it with changed media.
     *
     * @param list<string> $sidecarOnly
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('movedFiles')]
    public function testAMovedFileTellsTheScanWhatKindOfFileLeftTheSourceTitle(string $filename, array $sidecarOnly): void
    {
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $this->realFile = $this->fileInside($this->createTemporaryDirectory('sfp-move'), $filename);
        $this->realSize = (int) filesize($this->realFile);
        $this->realMtime = (int) filemtime($this->realFile);
        $oldPath = '/elsewhere/dir/' . $filename;
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->titlePathCache = self::createStub(ScanTitlePathCache::class);
        $this->titlePathCache->method('resolve')->willReturnCallback(
            fn(string $path): string => $path === $oldPath ? '/source-title' : '/destination-title',
        );
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')
            ->willReturn(Result::successWithArray([['media_file_id' => 7, 'edge_hash' => 'abc', 'file_path' => $oldPath, 'title_path' => '/source-title']]));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(1));
        $this->liveFileRegistrar->method('insertNewFileRow')
            ->willReturn(\App\Core\Models\Result::successWithObject(new RegisteredFileRow(mediaFileId: 8, mediaItemId: 4, titleId: 3, titleExistedBefore: true)));
        $this->mediainfoRepository->method('relinkMediaFileId')->willReturn(\App\Core\Models\Result::successWithInt(1));

        [$state] = $this->reconcile([$this->realFile], LiveFileSnapshot::empty());

        self::assertSame(['/source-title' => ['/destination-title']], $state->getMoveDestinations());
        $found = $state->sidecarOnlyTitlePaths();
        sort($found);
        self::assertSame($sidecarOnly, $found);
    }

    public function testARelinkEntersTheCorrectedTitleInTheChangedTitleLedger(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found(null));
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found([
            'media_file_id' => 9,
            'file_path' => $this->realFile,
            'file_size' => $this->realSize,
            'file_mtime' => $this->realMtime,
        ]));
        $this->identityResolver->method('resolveTitleId')
            ->willReturn(new TitleResolution(id: 3, existedBefore: true));
        $this->identityResolver->method('resolveItemIdForEntries')->willReturn(55);
        $this->mediaFileLifecycleRepository->method('relinkMediaFileItem')->willReturn(Result::success());

        [$state] = $this->reconcile([$this->realFile], LiveFileSnapshot::empty());

        self::assertSame(1, $state->stats()->getRelinked());
        self::assertSame(['/title'], $state->getChangedTitlePaths());
    }

    /**
     *  The steady state, and the whole point of the ledger: a repeat scan over a library
     * nothing has touched leaves it empty, so enrichment does no remote work at all.
     */
    public function testAScanThatOnlyHitTheFastPathLeavesTheLedgerEmpty(): void
    {
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->identityRepository->expects(self::never())->method('setMediaEntryAbsoluteNumber');

        [$state] = $this->reconcile(
            [$this->realFile],
            $this->snapshotMatching($this->realFile),
        );

        self::assertSame(1, $state->stats()->getFastPathHits());
        self::assertSame([], $state->getChangedTitlePaths());
    }

    /**
     *  The second deliberate exclusion: a title that only LOST files is not in the
     * ledger either. Same reasoning as the move's source. Its own metadata is unchanged
     * and the vanished rows' regenerable data is purged by the same transaction that
     * soft-deletes them.
     */
    public function testATitleThatOnlyLostFilesIsNotEnteredInTheLedger(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $builder = new LiveFileSnapshotBuilder();
        $builder->add('/gone/file.mkv', 200, 1, 1, '/lost-title');
        $snapshot = $builder->build();

        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(1));

        [$state] = $this->reconcile([], $snapshot); // the walk sees nothing

        self::assertSame(1, $state->stats()->getMissing());
        self::assertSame([], $state->getChangedTitlePaths());
    }

    /**
     * Run a reconcile whose scope splits into one slice per given directory, in the order
     * given. Each entry supplies that slice's walk result and the live rows its snapshot
     * returns (`path => media_file_id`).
     *
     * Two directories each holding fewer files than the slice target is all it takes to get
     * a real multi-slice plan: {@see ScanSlicePlanner} slices per configured root before it
     * ever considers splitting one.
     *
     * @param array<string, array{walk: list<string>, live: array<string, int>}> $slices
     * @return array{ScanState, array<int, string>, array<int, string>}
     */
    private function reconcileSlices(array $slices): array
    {
        $directories = array_keys($slices);
        $scope = new ScanScope($directories);

        $this->mediaFileRemovalRepository->method('dedupeDuplicateLivePathsInScope')
            ->willReturn(\App\Core\Models\Result::successWithArray(['count' => 0, 'purged_ids' => []]));

        // A non-zero count per root keeps the planner from declining to slice, and stays
        // under the target so no root is split further.
        $this->snapshotRepository->method('countLiveFilesUnderDirectory')->willReturn(5);

        $walkQueue = array_values(array_map(static fn(array $s): array => $s['walk'], $slices));
        $liveQueue = array_values(array_map(static fn(array $s): array => $s['live'], $slices));
        $position = 0;

        $this->fileSearch->method('searchScope')->willReturnCallback(
            static function () use (&$position): void {
                $position++;
            },
        );
        // Deliberately a closure with an explicit by-reference capture, not an arrow function:
        // `fn()` binds by VALUE, so it would freeze $position at 0 and hand every slice an
        // empty walk. A silently passing no-op scan.
        $this->fileSearch->method('getFiles')->willReturnCallback(
            static function () use (&$position, $walkQueue): array {
                return $walkQueue[$position - 1] ?? [];
            },
        );
        $this->snapshotRepository->method('getLiveFileSnapshotForScope')->willReturnCallback(
            static function () use (&$position, $liveQueue): LiveFileSnapshot {
                $builder = new LiveFileSnapshotBuilder();
                foreach ($liveQueue[$position - 1] ?? [] as $path => $id) {
                    $builder->add((string) $path, (int) $id, 1, 1, '/title');
                }
                return $builder->build();
            },
        );

        return $this->pipeline()->reconcile(
            $this->rowPublisher,
            self::buildScanProgressReporterFactory(StubConnectionRegistry::allScanProviders()->providers())->inert(),
            $scope,
            start: $this->start,
        );
    }

    /** A real directory, so ScanScopeNormalizer's realpath() resolves it. */
    /**
     * Reconciles a scope of files alone, which walks no directory.
     *
     * @param list<string> $files
     * @param array<string, int> $live path => id
     * @param list<string> $silentShares Shares the scan found silent before the walk.
     * @param array<string, \App\Library\ValueObjects\LostRootReason> $awayShares Shares the scan found away before the walk.
     */
    private function reconcileFiles(array $files, array $live, array $silentShares = [], array $awayShares = []): ScanState
    {
        $this->mediaFileRemovalRepository->method('dedupeDuplicateLivePathsInScope')
            ->willReturn(\App\Core\Models\Result::successWithArray(['count' => 0, 'purged_ids' => []]));
        $this->fileSearch->method('getFiles')->willReturn([]);
        $this->snapshotRepository->method('getLiveFileSnapshotForScope')->willReturnCallback(
            static function () use ($live): LiveFileSnapshot {
                $builder = new LiveFileSnapshotBuilder();
                foreach ($live as $path => $id) {
                    $builder->add((string) $path, $id, 1, 1, (string) $path);
                }
                return $builder->build();
            },
        );

        [$state] = $this->pipeline()->reconcile(
            $this->rowPublisher,
            self::buildScanProgressReporterFactory(StubConnectionRegistry::allScanProviders()->providers())->inert(),
            new ScanScope([], $files, silentShares: $silentShares, awayShares: $awayShares),
        );

        return $state;
    }

    private function sliceDirectory(string $name): string
    {
        if ($this->sliceRoot === '') {
            $base = $this->createTemporaryDirectory('sfpslice');
            $this->sliceRoot = realpath($base) ?: $base;
        }

        $path = $this->sliceRoot . DIRECTORY_SEPARATOR . $name;
        if (!is_dir($path)) {
            mkdir($path, 0777, true);
        }

        return $path;
    }

    /** A real file inside a slice directory, so the classifier can stat it. */
    private function fileInside(string $directory, string $filename): string
    {
        $path = $directory . DIRECTORY_SEPARATOR . $filename;
        file_put_contents($path, 'x');

        return $path;
    }

    // directories the walk could not open

    // The walk survives one rather than dying on it, which is right. Mixed ownership is
    // the normal state of a NAS, and is exactly what makes it invisible. Handing the
    // list to the run's stats is what lets the closing sentence and Settings / Status say
    // the scan saw less than its scope.

    /**
     *  Asserted on the state reconcile() RETURNS, not on one built beside it. This class
     * creates its own ScanState and hands it back, and LibraryScanner rebinds its local
     * variable to it. A record written anywhere else is discarded on every run that
     * reconciles, which is every ordinary scan.
     */
    public function testADirectoryTheWalkCouldNotOpenReachesTheReturnedStats(): void
    {
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->fileSearch->method('getUnreadableDirectories')->willReturn(['/mnt/tank/media/Locked']);

        [$state] = $this->reconcile([], LiveFileSnapshot::empty());

        self::assertSame(['/mnt/tank/media/Locked'], $state->stats()->getUnreadableDirectories());
    }

    /** The warning names three directories, and the notice beside it names every one and every collided pair. */
    public function testTheWarningNamesThreeAndTheNoticeNamesEveryDirectory(): void
    {
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $locked = array_map(static fn(int $i): string => '/mnt/tank/media/Locked-' . $i, range(1, 5));
        $this->fileSearch->method('getUnreadableDirectories')->willReturn([...$locked, '/mnt/tank/media/Show']);
        $this->fileSearch->method('getCollidedDirectories')->willReturn(['/mnt/tank/media/Show' => '/mnt/tank/media/show']);
        $notices = [];
        $warnings = [];
        $this->logger->method('notice')->willReturnCallback(
            static function (string $message) use (&$notices): void {
                $notices[] = $message;
            },
        );
        $this->logger->method('warning')->willReturnCallback(
            static function (string $message) use (&$warnings): void {
                $warnings[] = $message;
            },
        );

        $this->reconcile([], LiveFileSnapshot::empty());

        self::assertContains('6 folders could not be read: ' . implode(', ', $locked) . ', /mnt/tank/media/Show', $notices);
        self::assertContains(
            '1 folder listed under two spellings, each indexed under the first: "/mnt/tank/media/show" and "/mnt/tank/media/Show"',
            $notices,
        );
        $warning = implode("\n", $warnings);
        self::assertStringContainsString('/mnt/tank/media/Locked-1, /mnt/tank/media/Locked-2, /mnt/tank/media/Locked-3, and 3 more', $warning);
        self::assertStringNotContainsString('Locked-4', $warning);
    }

    /** The ordinary walk records nothing, so the closing sentence stays silent. */
    public function testAWalkThatOpenedEverythingRecordsNoUnreadableDirectories(): void
    {
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->fileSearch->method('getUnreadableDirectories')->willReturn([]);

        [$state] = $this->reconcile([], LiveFileSnapshot::empty());

        self::assertSame([], $state->stats()->getUnreadableDirectories());
    }

    /**
     *  Unreadable is not deleted, and file_exists() cannot tell the two apart.
     *
     * A directory the walk could not open answers EACCES, which PHP reports as "does not
     * exist". So every indexed file beneath it read as vanished and was soft-deleted by
     * the very scan whose closing sentence promises "rows already indexed there were
     * kept, not deleted". Measured on Debian 13 against OS_TESTING_MATRIX M8: one
     * `chown`+`chmod 0750` on a library subfolder took its three indexed rows out of the
     * library on the next scan.
     */
    public function testAFileUnderAnUnreadableDirectoryIsKeptRatherThanMarkedMissing(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $locked = $this->sliceDirectory('locked');
        // Never created on disk, so file_exists() is false for it either way, which is
        // exactly the state an unreadable parent produces, and the reason the readability
        // test has to come first.
        $behindTheWall = $locked . DIRECTORY_SEPARATOR . 'hidden.mkv';

        $sibling = $this->sliceDirectory('readable-sibling');

        $this->fileSearch->method('getUnreadableDirectories')->willReturn([$locked]);
        $this->snapshotRepository->expects(self::once())->method('markMissingLivePathsDeleted')
            ->with([], self::anything())->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->rowPublisher->expects(self::never())->method('publishFileRemoved');

        [$state] = $this->reconcileSlices([
            $locked  => ['walk' => [], 'live' => [$behindTheWall => 300]],
            $sibling => ['walk' => [], 'live' => []],
        ]);

        self::assertSame(0, $state->stats()->getMissing());
    }

    /** An NFO file is judged as a missing video is: kept under what the walk could not read. */
    #[DataProvider('nfoFilesThatAreGone')]
    public function testAnNfoFileIsMarkedGoneOnlyWhereTheWalkCouldRead(bool $unreadable, bool $refused, int $marked): void
    {
        $folder = \App\Core\Utils\PathNormalizer::normalize($this->sliceDirectory('nfo'));
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(Result::successWithInt(0));
        $this->fileSearch->method('getUnreadableDirectories')->willReturn($unreadable ? [$folder] : []);
        if ($refused) {
            $this->bulkDeleteGuardPercent = 50;
            $this->mediaFileScopeRepository->method('countLiveFiles')->willReturn(Result::successWithInt(1));
        }
        $files = $this->createMock(\App\Nfo\Storage\NfoFileRepository::class);
        $files->method('writtenRoots')->willReturn(Result::successWithArray([]));
        $files->method('rowsInScope')->willReturn(Result::successWithArray([
            $folder . '/movie.nfo' => new \App\Nfo\Storage\NfoFileRow(7, $folder . '/movie.nfo', \App\Nfo\Scan\NfoRole::Movie, 1, 1, null, false, false),
        ]));
        $files->expects(self::exactly($marked))->method('markGone')->with([7], self::anything())
            ->willReturn(Result::successWithObject(new \App\Nfo\Storage\NfoLostValues([], [])));
        $join = self::createStub(\App\Nfo\Storage\NfoJoin::class);
        $join->method('chooseWinnersAfter')->willReturn(Result::success());
        $idChanges = self::createStub(\App\Nfo\Storage\NfoIdChanges::class);
        $idChanges->method('around')->willReturnCallback(static fn(array $ids, callable $write): mixed => $write());
        $this->nfoWalkFactory = new \App\Nfo\Scan\NfoWalkFactory(
            \Tests\Support\Config\FixedLibraryRegistry::of([new \App\Config\Model\Library('lib', 'Lib', '', [
                new \App\Config\Model\LibraryPath(dirname($folder), 'movie', 1, null, false, readNfo: true),
            ])]),
            $files,
            $join,
            $idChanges,
            $this->writeTransaction,
            $this->titlePathCache,
            $this->logger,
            new ResultHandler($this->logger),
            new \App\Nfo\Scan\NfoStorage(),
            self::createStub(\App\Library\Access\LinkedFileRule::class),
        );
        $builder = new LiveFileSnapshotBuilder();
        if ($refused) {
            $builder->add(dirname($this->realFile) . '/gone.mkv', 7, 1, 1, '/title');
        }

        $this->reconcile([], $builder->build());
    }

    /** @return array<string, array{bool, bool, int}> */
    public static function nfoFilesThatAreGone(): array
    {
        return [
            'a folder the walk read'                     => [false, false, 1],
            'a folder the walk could not read'           => [true, false, 0],
            'a scan that keeps its missing files'        => [false, true, 0],
        ];
    }

    /**
     * The control: the same shape with nothing unreadable IS a deletion. Without this the
     * test above would keep passing if the missing pass stopped working altogether.
     */
    public function testAFileUnderAReadableDirectoryIsStillMarkedMissing(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $readable = $this->sliceDirectory('readable');
        $gone = $readable . DIRECTORY_SEPARATOR . 'gone.mkv';

        $sibling = $this->sliceDirectory('readable-other');

        $this->fileSearch->method('getUnreadableDirectories')->willReturn([]);
        $this->snapshotRepository->expects(self::once())->method('markMissingLivePathsDeleted')
            ->with([$gone], self::anything())->willReturn(\App\Core\Models\Result::successWithInt(1));

        [$state] = $this->reconcileSlices([
            $readable => ['walk' => [], 'live' => [$gone => 301]],
            $sibling  => ['walk' => [], 'live' => []],
        ]);

        self::assertSame(1, $state->stats()->getMissing());
        // A missing file has no successor to compare with, so it keeps no MediaInfo.
        self::assertSame([], $this->history->kept);
    }

    // Linked folders

    /** A symbolic link whose target is gone may have named a folder, so the rows below it are kept. */
    public function testARowBelowADanglingLinkIsKeptRatherThanMarkedMissing(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $readable = $this->sliceDirectory('dangling-parent');
        $sibling = $this->sliceDirectory('dangling-other');
        $link = $readable . '/Linked Show (2020)';

        $this->fileSearch->method('getUnreadableDirectories')->willReturn([]);
        $this->fileSearch->method('getDanglingLinks')->willReturn([$link]);
        $this->snapshotRepository->expects(self::once())->method('markMissingLivePathsDeleted')
            ->with([], self::anything())->willReturn(\App\Core\Models\Result::successWithInt(0));

        [$state] = $this->reconcileSlices([
            $readable => ['walk' => [], 'live' => [$link . '/Season 01/ep.mkv' => 305]],
            $sibling  => ['walk' => [], 'live' => []],
        ]);

        self::assertSame(0, $state->stats()->getMissing());
    }

    /**
     * A link the walk could not open warns once per state of the link. It names no folder,
     * because a link to a file reads the same once its target is gone. A later scan
     * that finds it unchanged logs the link and the rows kept below it at info, so a link left
     * behind on purpose is one Events row. The link is reported again, so the record keeps it.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('linkReportStates')]
    public function testAnUnopenedLinkWarnsOncePerState(bool $alreadyReported): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(Result::successWithInt(0));
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(Result::successWithInt(0));
        $root = $this->sliceDirectory('unopened-link-' . ($alreadyReported ? 'old' : 'new'));
        $link = $root . '/Linked Show (2020)';
        $this->fileSearch->method('getUnreadableDirectories')->willReturn([]);
        $this->fileSearch->method('getDanglingLinks')->willReturn([$link]);
        $record = $this->createMock(\App\Library\Scanner\UnreadableFileRecord::class);
        $record->expects(self::once())->method('remember')->with($link, 'gone')->willReturn(Result::successWithBool(!$alreadyReported));
        $record->expects(self::once())->method('forgetUnreported')
            ->with(self::anything(), [$link])->willReturn(Result::successWithInt(0));
        $this->unreadableFileRecord = $record;
        $logger = new \Tests\Support\Logging\SpyLogger();
        foreach (['info', 'debug', 'warning', 'error', 'log'] as $level) {
            $this->logger->method($level)->willReturnCallback($logger->$level(...));
        }

        $this->reconcileSlices([
            $root                                      => ['walk' => [], 'live' => [$link . '/Season 01/ep.mkv' => 306]],
            $this->sliceDirectory('unopened-link-other') => ['walk' => [], 'live' => []],
        ]);

        $linkLine = 'Cannot open the link ' . $link . ', because what it links to is gone or cannot be read.'
            . ' The files indexed through it are kept until it opens again.';
        $keptLine = 'Kept 1 indexed file(s) under a folder this scan could not read.'
            . ' Unreadable is not deleted, so nothing beneath it was marked missing.';
        self::assertSame($alreadyReported ? [] : [$linkLine, $keptLine], $logger->messagesAt(\App\Core\Models\LogLevel::Warning));
        if ($alreadyReported) {
            self::assertContains($linkLine, $logger->messagesAt(\App\Core\Models\LogLevel::Info));
            self::assertContains($keptLine, $logger->messagesAt(\App\Core\Models\LogLevel::Info));
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function linkReportStates(): iterable
    {
        yield 'first scan' => [false];
        yield 'unchanged since' => [true];
    }

    /** The links every slice entered are recorded once, against the roots the run walked. */
    public function testTheLinksEverySliceEnteredAreRecordedUnderTheWalkedRoots(): void
    {
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $first = $this->sliceDirectory('links-one');
        $second = $this->sliceDirectory('links-two');
        $position = 0;
        $this->fileSearch->method('getFollowedLinks')->willReturnCallback(
            static function () use (&$position, $first): array {
                $position++;

                return $position === 1 ? [$first . '/Show' => '/outside/Show'] : [];
            },
        );
        $record = $this->createMock(\App\Library\Scanner\FollowedLinkRecord::class);
        $record->expects(self::once())->method('replaceUnder')
            ->with([\App\Core\Utils\PathNormalizer::normalize($first), \App\Core\Utils\PathNormalizer::normalize($second)], [$first . '/Show' => '/outside/Show'])
            ->willReturn(\App\Core\Models\Result::successWithInt(1));
        $this->followedLinkRecord = $record;

        $this->reconcileSlices([
            $first  => ['walk' => [], 'live' => []],
            $second => ['walk' => [], 'live' => []],
        ]);
    }

    /** The links a walk could not open, dangling or behind an unreadable folder, keep their rows. */
    public function testTheLinksTheWalkCouldNotOpenAreKeptInTheRecord(): void
    {
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $root = $this->sliceDirectory('links-unopened');
        $this->fileSearch->method('getUnreadableDirectories')->willReturn([$root . '/Locked']);
        $this->fileSearch->method('getDanglingLinks')->willReturn([$root . '/Dangling']);
        $record = $this->createMock(\App\Library\Scanner\FollowedLinkRecord::class);
        $record->expects(self::once())->method('replaceUnder')
            ->with([\App\Core\Utils\PathNormalizer::normalize($root)], [], [$root . '/Locked', $root . '/Dangling'])
            ->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->followedLinkRecord = $record;

        $this->reconcileSlices([$root => ['walk' => [], 'live' => []]]);
    }

    /** One walk enters only the first link to a folder, so two slices that each entered one warn. */
    public function testTwoSlicesThatEnteredLinksToOneFolderWarn(): void
    {
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $first = $this->sliceDirectory('shared-one');
        $second = $this->sliceDirectory('shared-two');
        $position = 0;
        $this->fileSearch->method('getFollowedLinks')->willReturnCallback(
            static function () use (&$position, $first, $second): array {
                $position++;

                return [($position === 1 ? $first : $second) . '/Show' => '/outside/Show'];
            },
        );
        $warnings = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(static function (string $message) use (&$warnings): void {
            $warnings[] = $message;
        });
        $this->logger = $logger;

        $this->reconcileSlices([
            $first  => ['walk' => [], 'live' => []],
            $second => ['walk' => [], 'live' => []],
        ]);

        self::assertSame(
            ['"' . $first . '/Show", "' . $second . '/Show" link to one folder, "/outside/Show", so its files are indexed under each of them.'],
            $warnings,
        );
    }

    // The proportional stop

    // The last line, for the shapes the rules above cannot recognize: a path mapping that
    // moved, a parent renamed by case, a mount that came back somewhere else. Each of
    // those is the reconcile being right about every path it was handed and the paths
    // being wrong, which looks from in here exactly like a library that vanished.

    // Tested from three sides, because a guard checked only through its refusal is half
    // tested: the run that stops, the run that goes ahead and DOES mark files missing on a
    // healthy library, and the partial run that marks some without tripping.

    public function testAReconcileThatWouldRemoveMostOfTheLibraryStopsBeforeWriting(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->bulkDeleteGuardPercent = 50;

        $readable = $this->sliceDirectory('most-of-it');
        $gone = $readable . DIRECTORY_SEPARATOR . 'gone.mkv';

        // One live row in the library, and this pass would take it: 100%, the shape of the
        // measured incident reduced to its smallest form.
        $this->mediaFileScopeRepository->method('countLiveFiles')->willReturn(Result::successWithInt(1, ''));
        $this->snapshotRepository->expects(self::never())->method('markMissingLivePathsDeleted');
        $this->rowPublisher->expects(self::never())->method('publishFileRemoved');

        [$state] = $this->reconcileSlices([
            $readable => ['walk' => [], 'live' => [$gone => 401]],
            $this->sliceDirectory('most-of-it-sibling') => ['walk' => [], 'live' => []],
        ]);

        self::assertSame(0, $state->stats()->getMissing(), 'nothing may be counted as missing when nothing was written');
        self::assertSame(1, $state->stats()->getRefusedMissing(), 'the run has to carry what it refused');
        self::assertSame(1, $state->stats()->getRefusedMissingLiveTotal());
    }

    /**
     * The control the guard is worthless without: on a healthy library the same reconcile
     * still marks the file missing. Without this the test above keeps passing if the
     * missing pass stops working altogether.
     */
    public function testAReconcileOnAHealthyLibraryStillMarksItsOneMissingFile(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->bulkDeleteGuardPercent = 50;

        $readable = $this->sliceDirectory('healthy');
        $gone = $readable . DIRECTORY_SEPARATOR . 'gone.mkv';

        // One row of a thousand: 0.1%, nowhere near the limit.
        $this->mediaFileScopeRepository->method('countLiveFiles')->willReturn(Result::successWithInt(1000, ''));
        $this->snapshotRepository->expects(self::once())->method('markMissingLivePathsDeleted')
            ->with([$gone], self::anything())->willReturn(\App\Core\Models\Result::successWithInt(1));

        [$state] = $this->reconcileSlices([
            $readable => ['walk' => [], 'live' => [$gone => 402]],
            $this->sliceDirectory('healthy-sibling') => ['walk' => [], 'live' => []],
        ]);

        self::assertSame(1, $state->stats()->getMissing());
        self::assertSame(0, $state->stats()->getRefusedMissing(), 'a run that wrote refused nothing');
    }

    /**
     * The partial run: several files gone at once, still under the limit, all of them
     * written. A guard that only ever saw one file could pass every test above while
     * being wrong about the count it compares.
     */
    public function testAPartialReconcileUnderTheLimitMarksEveryMissingFile(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->bulkDeleteGuardPercent = 50;

        $readable = $this->sliceDirectory('partial');
        $first = $readable . DIRECTORY_SEPARATOR . 'first.mkv';
        $second = $readable . DIRECTORY_SEPARATOR . 'second.mkv';
        $third = $readable . DIRECTORY_SEPARATOR . 'third.mkv';

        // Three of ten is 30%: a real cleanup, comfortably under the limit.
        $this->mediaFileScopeRepository->method('countLiveFiles')->willReturn(Result::successWithInt(10, ''));
        $this->snapshotRepository->expects(self::once())->method('markMissingLivePathsDeleted')
            ->with([$first, $second, $third], self::anything())->willReturn(\App\Core\Models\Result::successWithInt(3));

        [$state] = $this->reconcileSlices([
            $readable => ['walk' => [], 'live' => [$first => 403, $second => 404, $third => 405]],
            $this->sliceDirectory('partial-sibling') => ['walk' => [], 'live' => []],
        ]);

        self::assertSame(3, $state->stats()->getMissing());
        self::assertSame(0, $state->stats()->getRefusedMissing());
    }

    /** Six of ten is past half, so the same partial shape one file larger stops. */
    public function testTheSamePartialReconcilePastTheLimitStops(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->bulkDeleteGuardPercent = 50;

        $readable = $this->sliceDirectory('partial-past');
        $live = [];
        $id = 500;
        foreach (['a', 'b', 'c', 'd', 'e', 'f'] as $name) {
            $live[$readable . DIRECTORY_SEPARATOR . $name . '.mkv'] = $id++;
        }

        $this->mediaFileScopeRepository->method('countLiveFiles')->willReturn(Result::successWithInt(10, ''));
        $this->snapshotRepository->expects(self::never())->method('markMissingLivePathsDeleted');

        [$state] = $this->reconcileSlices([
            $readable => ['walk' => [], 'live' => $live],
            $this->sliceDirectory('partial-past-sibling') => ['walk' => [], 'live' => []],
        ]);

        self::assertSame(0, $state->stats()->getMissing());
        self::assertSame(6, $state->stats()->getRefusedMissing());
    }

    /**
     * The count the guard sizes the deletion against cannot be read, so nothing is marked.
     *
     * The pass is otherwise the healthy one above: one file gone out of a library that
     * would clear the threshold easily. A read failure is not a small number.
     */
    public function testAReconcileStopsWhenTheLiveCountCannotBeRead(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->bulkDeleteGuardPercent = 50;

        $readable = $this->sliceDirectory('unmeasurable');
        $gone = $readable . DIRECTORY_SEPARATOR . 'gone.mkv';

        $this->mediaFileScopeRepository->method('countLiveFiles')
            ->willReturn(Result::databaseFailure('media_files unreadable'));
        $this->snapshotRepository->expects(self::never())->method('markMissingLivePathsDeleted');
        $this->rowPublisher->expects(self::never())->method('publishFileRemoved');

        [$state] = $this->reconcileSlices([
            $readable => ['walk' => [], 'live' => [$gone => 407]],
            $this->sliceDirectory('unmeasurable-sibling') => ['walk' => [], 'live' => []],
        ]);

        self::assertSame(0, $state->stats()->getMissing());
        self::assertSame(1, $state->stats()->getRefusedMissing(), 'the run has to carry what it refused');
        self::assertSame(
            0,
            $state->stats()->getRefusedMissingLiveTotal(),
            'there is no live total to report, and reporting one would invent a share',
        );
    }

    /**
     * With the guard off, the pass that would take the whole library takes it, and pays
     * for no counting on the way. `countLiveFiles()` is two aggregates over `media_files`,
     * and an install that turned the guard off must not keep buying the measurement.
     */
    public function testADisabledGuardNeitherStopsTheReconcileNorCountsTheLibrary(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->bulkDeleteGuardPercent = 100;

        $readable = $this->sliceDirectory('guard-off');
        $gone = $readable . DIRECTORY_SEPARATOR . 'gone.mkv';

        $this->mediaFileScopeRepository->expects(self::never())->method('countLiveFiles');
        $this->snapshotRepository->expects(self::once())->method('markMissingLivePathsDeleted')
            ->with([$gone], self::anything())->willReturn(\App\Core\Models\Result::successWithInt(1));

        [$state] = $this->reconcileSlices([
            $readable => ['walk' => [], 'live' => [$gone => 406]],
            $this->sliceDirectory('guard-off-sibling') => ['walk' => [], 'live' => []],
        ]);

        self::assertSame(1, $state->stats()->getMissing());
        self::assertSame(0, $state->stats()->getRefusedMissing());
    }

    /** Who started the walk reaches the guard, and the files take the time it picks. */
    public function testTheWalksStartReachesTheGuard(): void
    {
        $readable = $this->sliceDirectory('who');
        $gone = $readable . DIRECTORY_SEPARATOR . 'gone.mkv';
        $seen = [];
        foreach ([\App\Library\ValueObjects\ScanStart::Person, \App\Library\ValueObjects\ScanStart::Automatic] as $start) {
            $this->setUp();
            $this->mediaFileScopeRepository->method('countLiveFiles')->willReturn(Result::successWithInt(1000));
            $this->deletedSinceCalls = 0;
            $this->bulkDeleteGuardPercent = 50;
            $this->snapshotRepository->expects(self::once())->method('markMissingLivePathsDeleted')->willReturn(Result::successWithInt(1));
            $this->start = $start;
            $this->reconcileSlices([
                $readable => ['walk' => [], 'live' => [$gone => 401]],
                $this->sliceDirectory('who-sibling') => ['walk' => [], 'live' => []],
            ]);
            $seen[$start->name] = $this->deletedSinceCalls;
        }

        self::assertSame(['Person' => 0, 'Automatic' => 1], $seen, 'a person answers for their own files alone');
    }

    /**
     * Another scan marks files while this one is judged, and it is judged again outside the
     * transaction rather than counting under the write lock.
     *
     * @param list<int> $markedMeanwhile The files marked lately, as each judgment and each transaction reads them.
     */
    #[\PHPUnit\Framework\Attributes\TestWith([[0, 400, 400, 400], 1, 0, 4])]
    #[\PHPUnit\Framework\Attributes\TestWith([[0, 400, 0, 400, 0, 400, 0], 0, 1, 7])]
    public function testAScanJudgedAsAnotherMarkedFilesIsJudgedAgain(array $markedMeanwhile, int $missing, int $refused, int $asked): void
    {
        $this->bulkDeleteGuardPercent = 50;
        $this->markedMeanwhile = $markedMeanwhile;
        $readable = $this->sliceDirectory('again');
        $gone = $readable . DIRECTORY_SEPARATOR . 'gone.mkv';
        $this->mediaFileScopeRepository->method('countLiveFiles')->willReturn(Result::successWithInt(700));
        $this->snapshotRepository->expects(self::exactly($missing))->method('markMissingLivePathsDeleted')->willReturn(Result::successWithInt(1));

        [$state] = $this->reconcileSlices([
            $readable => ['walk' => [], 'live' => [$gone => 401]],
            $this->sliceDirectory('again-sibling') => ['walk' => [], 'live' => []],
        ]);

        self::assertSame(
            [$missing, $refused, $asked],
            [$state->stats()->getMissing(), $state->stats()->getRefusedMissing(), $this->markedSinceCalls],
        );
    }

    /**
     * What a person's scan read reaches the guard while a refusal stands: its folders, without
     * the ones it could not open.
     */
    public function testAPersonsScanConfirmsWhatItRead(): void
    {
        $this->bulkDeleteGuardPercent = 50;
        $readable = $this->sliceDirectory('confirms');
        $empty = $this->sliceDirectory('confirms-empty');
        $this->libraryRoots = [dirname($readable), $empty];
        $this->guardState = ['refused_at' => \App\Core\Utils\DbClock::now(), 'refused_files' => 2, 'reported' => true];
        $this->start = \App\Library\ValueObjects\ScanStart::Person;
        $this->mediaFileScopeRepository->method('countLiveFiles')->willReturn(Result::successWithInt(700));
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(Result::successWithInt(0));

        $this->reconcileSlices([
            $readable => ['walk' => [], 'live' => []],
            $empty => ['walk' => [], 'live' => []],
        ]);

        $stored = $this->storedGuardStates[0] ?? [];
        $confirmation = is_array($stored['confirmations'] ?? null) ? $stored['confirmations'][0] ?? [] : [];
        self::assertIsArray($confirmation);
        self::assertEqualsCanonicalizing(
            [\App\Core\Utils\PathNormalizer::normalize($readable), \App\Core\Utils\PathNormalizer::normalize($empty)],
            $confirmation['paths'] ?? null,
        );
        self::assertSame([\App\Core\Utils\PathNormalizer::normalize($empty)], $confirmation['unread'] ?? null);
        self::assertNotSame('', $stored['refused_at'] ?? '', 'the refusal stands for what was not read');
    }

    /**
     * A refused scan is kept by the folders of its scope that hold its files, whoever started it,
     * and the next scan of them that passes settles it.
     */
    #[\PHPUnit\Framework\Attributes\TestWith([\App\Library\ValueObjects\ScanStart::Person])]
    #[\PHPUnit\Framework\Attributes\TestWith([\App\Library\ValueObjects\ScanStart::Automatic])]
    public function testARefusedScanIsKeptByItsFoldersUntilOneOfThemPasses(\App\Library\ValueObjects\ScanStart $start): void
    {
        $this->bulkDeleteGuardPercent = 50;
        $holding = $this->sliceDirectory('refused');
        $other = $this->sliceDirectory('refused-other');
        $this->libraryRoots = [dirname($holding)];
        $this->start = $start;
        $this->mediaFileScopeRepository->method('countLiveFiles')->willReturn(Result::successWithInt(1));
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(Result::successWithInt(0));

        $this->reconcileSlices([
            $holding => ['walk' => [], 'live' => [$holding . DIRECTORY_SEPARATOR . 'gone.mkv' => 402]],
            $other => ['walk' => [], 'live' => []],
        ]);

        $refusals = $this->storedGuardStates[0]['refusals'] ?? null;
        self::assertIsArray($refusals);
        self::assertSame([[\App\Core\Utils\PathNormalizer::normalize($holding)]], array_column($refusals, 'paths'));
        self::assertSame([[1, 1, 0]], array_map(
            static fn(mixed $refusal): array => is_array($refusal) ? [$refusal['files'], $refusal['live_total'], $refusal['earlier']] : [],
            $refusals,
        ));

        $this->guardState = ['refusals' => $refusals];
        $this->reconcileSlices([
            $holding => ['walk' => [], 'live' => []],
            $other => ['walk' => [], 'live' => []],
        ]);

        $last = array_last($this->storedGuardStates);
        self::assertSame([], $last['refusals'] ?? null);
    }

    /** The first refusal over earlier scans is a warning, and one while it stands is not. */
    public function testARefusalAlreadyStandingIsNotWarnedAboutAgain(): void
    {
        $this->bulkDeleteGuardPercent = 50;
        $readable = $this->sliceDirectory('standing');
        $gone = $readable . DIRECTORY_SEPARATOR . 'gone.mkv';
        $sibling = $this->sliceDirectory('standing-sibling');
        $levels = [];
        foreach (['', \App\Core\Utils\DbClock::now()] as $refusedAt) {
            $this->setUp();
            $this->bulkDeleteGuardPercent = 50;
            $this->stillMissing = 30;
            $this->guardState = $refusedAt === '' ? [] : ['refused_at' => $refusedAt, 'refused_files' => 2, 'reported' => true];
            $logger = self::createStub(LoggerInterface::class);
            $logger->method('log')->willReturnCallback(static function (\App\Core\Models\LogLevel $level, string $message) use (&$levels): void {
                if (str_contains($message, 'Stopped before marking files missing')) {
                    $levels[] = [$level, $message];
                }
            });
            $this->logger = $logger;
            $this->mediaFileScopeRepository->method('countLiveFiles')->willReturn(Result::successWithInt(30));
            $this->snapshotRepository->expects(self::never())->method('markMissingLivePathsDeleted');

            [$state] = $this->reconcileSlices([
                $readable => ['walk' => [], 'live' => [$gone => 401]],
                $sibling => ['walk' => [], 'live' => []],
            ]);
            self::assertSame([1, 30, 30], [
                $state->stats()->getRefusedMissing(),
                $state->stats()->getRefusedMissingLiveTotal(),
                $state->stats()->getRefusedMissingEarlier(),
            ]);
        }

        self::assertSame([\App\Core\Models\LogLevel::Warning, \App\Core\Models\LogLevel::Info], array_column($levels, 0));
        self::assertStringContainsString('1 now and 30 that automatic scans marked missing', $levels[0][1]);
    }

    // Only a title that already existed may be cached

    // `ScanState`'s per-scan title cache is explicitly documented as holding "only
    // *found* title ids. Never one freshly created inside a write transaction that might
    // still roll back. So the cache can never hand out an id that does not exist". The
    // whole of that guarantee is one `if ($existedBefore)`, at two sites: the shared
    // {@see ScannedFilePipeline::cacheTitleIfCommitted()} and the inline copy in the
    // rename/move path. Measured 2026-09-02, both the branch and the `rememberTitleId()`
    // behind it could be deleted or negated with all 12,795 tests green.

    // What a wrong answer costs: a rolled-back transaction leaves no `media_titles` row,
    // but the cache would keep handing its id to every later file of that title in the
    // same scan, and each would be written with a `media_item` pointing at a title that
    // does not exist. Media identity is the one thing in this codebase that is never
    // reconstructed from scratch (docs/MEDIA_IDENTITY.md). A broken link is permanent.

    public function testATitleMintedByThisScanIsNotCachedForTheRestOfIt(): void
    {
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $this->liveFileRegistrar->method('insertNewFileRow')
            ->willReturn(\App\Core\Models\Result::successWithObject(new RegisteredFileRow(mediaFileId: 8, mediaItemId: 4, titleId: 3, titleExistedBefore: false)));

        [$state] = $this->reconcile([$this->realFile], LiveFileSnapshot::empty());

        self::assertNull(
            $state->getCachedTitleId('/title'),
            'a title created inside a transaction that could still roll back must not be cached',
        );
    }

    public function testATitleThatAlreadyExistedIsCachedForTheRestOfTheScan(): void
    {
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $this->liveFileRegistrar->method('insertNewFileRow')
            ->willReturn(\App\Core\Models\Result::successWithObject(new RegisteredFileRow(mediaFileId: 8, mediaItemId: 4, titleId: 3, titleExistedBefore: true)));

        [$state] = $this->reconcile([$this->realFile], LiveFileSnapshot::empty());

        self::assertSame(3, $state->getCachedTitleId('/title'));
    }

    /**
     * The rename/move path keeps its own copy of the guard, because it reads the flag off
     * the transaction's return array rather than a RegisteredFileRow. Both directions.
     */
    public function testTheRenamePathCachesOnlyATitleThatAlreadyExisted(): void
    {
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $oldPath = dirname($this->realFile) . '/old-name.mkv';
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')
            ->willReturn(Result::successWithArray([['media_file_id' => 7, 'edge_hash' => 'abc', 'file_path' => $oldPath]]));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(1));
        $this->liveFileRegistrar->method('insertNewFileRow')
            ->willReturn(\App\Core\Models\Result::successWithObject(new RegisteredFileRow(mediaFileId: 8, mediaItemId: 4, titleId: 3, titleExistedBefore: false)));
        $this->mediainfoRepository->method('relinkMediaFileId')->willReturn(\App\Core\Models\Result::successWithInt(1));

        [$state] = $this->reconcile([$this->realFile], LiveFileSnapshot::empty());

        self::assertSame(1, $state->stats()->getRenamed());
        self::assertNull($state->getCachedTitleId('/title'));
    }

    public function testTheRenamePathCachesAnAlreadyExistingTitle(): void
    {
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $oldPath = dirname($this->realFile) . '/old-name.mkv';
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')
            ->willReturn(Result::successWithArray([['media_file_id' => 7, 'edge_hash' => 'abc', 'file_path' => $oldPath]]));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(1));
        $this->liveFileRegistrar->method('insertNewFileRow')
            ->willReturn(\App\Core\Models\Result::successWithObject(new RegisteredFileRow(mediaFileId: 8, mediaItemId: 4, titleId: 11, titleExistedBefore: true)));
        $this->mediainfoRepository->method('relinkMediaFileId')->willReturn(\App\Core\Models\Result::successWithInt(1));

        [$state] = $this->reconcile([$this->realFile], LiveFileSnapshot::empty());

        self::assertSame(11, $state->getCachedTitleId('/title'));
    }

    // "Unreadable is not deleted". The boundary, not just the happy case

    // The pair above proves a file under an unreadable directory is kept and one under
    // a readable directory is not. Neither reaches the comparison that decides which,
    // because the control passes an EMPTY unreadable list, which short-circuits before
    // the prefix test runs. Measured 2026-09-02, that left the whole of `isBeneathAny()`
    // open: turning its `&&` into `||` makes every non-empty unreadable list protect the
    // ENTIRE library from soft-delete, and negating the exact-match arm stops a directory
    // being its own descendant. Both keep the pair above green.

    /**
     * A missing file that merely SHARES A PREFIX with an unreadable directory is still
     * soft-deleted. `/…/locked` must not protect `/…/locked-extra/gone.mkv`. The guard
     * compares on a separator boundary, and the list being non-empty is not on its own a
     * reason to keep anything.
     */
    public function testAMissingFileBesideAnUnreadableDirectoryIsStillDeleted(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $readable = $this->sliceDirectory('boundary-readable');
        $sibling = $this->sliceDirectory('boundary-other');

        // Never created on disk: an unreadable directory answers file_exists() the same
        // way an absent one does, which is the reason the guard exists at all.
        $locked = $readable . '/locked';
        $besideIt = $readable . '/locked-extra/gone.mkv';

        $this->fileSearch->method('getUnreadableDirectories')->willReturn([$locked]);
        $this->snapshotRepository->expects(self::once())->method('markMissingLivePathsDeleted')
            ->with([$besideIt], self::anything())->willReturn(\App\Core\Models\Result::successWithInt(1));

        [$state] = $this->reconcileSlices([
            $readable => ['walk' => [], 'live' => [$besideIt => 303]],
            $sibling  => ['walk' => [], 'live' => []],
        ]);

        self::assertSame(1, $state->stats()->getMissing());
    }

    /**
     * A root the walk saw part of that is gone by the time the scan confirms what vanished
     * keeps every row beneath it. Measured on macOS 27: an SMB share silenced mid-walk was
     * unmounted after 30 s, and 978 to 1,642 of 2,008 files read as deleted.
     */
    public function testARootThatWentAwayDuringTheScanKeepsItsRows(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $share = $this->sliceDirectory('dropped-share');
        $afterTheCut = $share . '/after-the-cut.mkv';
        $this->libraryRoots = [PathNormalizer::normalize($share)];
        // The share then went, taking its mount point with it.
        rmdir($share);

        [$state] = $this->reconcileSlices([
            $share => ['walk' => [], 'live' => [$afterTheCut => 2]],
            $this->sliceDirectory('dropped-sibling') => ['walk' => [], 'live' => []],
        ]);

        self::assertSame([PathNormalizer::normalize($share)], $state->stats()->getRootsLostDuringScan());
        self::assertSame(1, $state->stats()->getKeptWithLostRoots());
        self::assertSame(0, $state->stats()->getMissing());
    }

    /** A root that still holds files reconciles a file that is really gone, as before. */
    public function testARootThatStillHoldsFilesStillMarksAGoneFileMissing(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $share = $this->sliceDirectory('healthy-share');
        file_put_contents($share . DIRECTORY_SEPARATOR . 'still-here.txt', 'x');
        $gone = $share . '/gone.mkv';
        $this->libraryRoots = [PathNormalizer::normalize($share)];

        $this->snapshotRepository->expects(self::once())->method('markMissingLivePathsDeleted')
            ->with([$gone], self::anything())->willReturn(\App\Core\Models\Result::successWithInt(1));

        [$state] = $this->reconcileSlices([
            $share => ['walk' => [], 'live' => [$gone => 2]],
            $this->sliceDirectory('healthy-sibling') => ['walk' => [], 'live' => []],
        ]);

        self::assertSame([], $state->stats()->getRootsLostDuringScan());
        self::assertSame(1, $state->stats()->getMissing());
    }

    /**
     * A share unmounted after the pre-flight and before the walk reaches it leaves an empty
     * mount point, so the walk yields nothing under it and every row there reads as unseen.
     * They are kept while the other library, still up, reconciles as usual.
     */
    public function testARootLeftEmptyBeforeTheWalkReachedItKeepsItsRows(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $up = $this->sliceDirectory('share-up');
        $this->fileInside($up, 'kept.mkv');
        $deleted = $up . '/deleted.mkv';
        $mount = $this->sliceDirectory('share-unmounted');
        $this->libraryRoots = [PathNormalizer::normalize($up), PathNormalizer::normalize($mount)];

        $this->snapshotRepository->expects(self::once())->method('markMissingLivePathsDeleted')
            ->with([$deleted], self::anything())->willReturn(\App\Core\Models\Result::successWithInt(1));

        [$state] = $this->reconcileSlices([
            $up => ['walk' => [], 'live' => [$deleted => 4]],
            $mount => ['walk' => [], 'live' => [$mount . '/a.mkv' => 2, $mount . '/b.mkv' => 3]],
        ]);

        self::assertSame([PathNormalizer::normalize($mount)], $state->stats()->getRootsLostDuringScan());
        self::assertSame(2, $state->stats()->getKeptWithLostRoots());
        self::assertSame(1, $state->stats()->getMissing());
    }

    /**
     * A loose film scanned on its own walks no folder. Gone with its share it is kept, and
     * gone from a library that still lists it is marked missing.
     */
    public function testASingleFileScanJudgesAGoneFileByItsLibraryPath(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $dropped = $this->sliceDirectory('film-share-dropped');
        $live = $this->sliceDirectory('film-share-live');
        $this->fileInside($live, 'Other (2001).mkv');
        $this->libraryRoots = [PathNormalizer::normalize($dropped), PathNormalizer::normalize($live)];
        $goneWithShare = $dropped . '/Film (2010).mkv';
        $deleted = $live . '/Film (2011).mkv';

        $this->snapshotRepository->expects(self::once())->method('markMissingLivePathsDeleted')
            ->with([$deleted], self::anything())->willReturn(\App\Core\Models\Result::successWithInt(1));

        $state = $this->reconcileFiles([$goneWithShare, $deleted], [$goneWithShare => 2, $deleted => 3]);

        self::assertSame([PathNormalizer::normalize($dropped)], $state->stats()->getRootsLostDuringScan());
        self::assertSame(1, $state->stats()->getMissing());
    }

    /**
     * A share fstab mounts inside a library that stays up leaves its mount point behind, and
     * another program can write into it while the share is away. Measured on Debian 13 on
     * 2026-11-11: such a mount point under a library path took 1,000 of 3,000 rows to missing.
     * Its rows are kept, and a file gone from the rest of the library is still missing.
     */
    public function testAFileUnderAnUnmountedFstabShareIsKeptThoughItsMountPointListsEntries(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $library = $this->sliceDirectory('fstab-library');
        $point = $library . DIRECTORY_SEPARATOR . 'nas';
        mkdir($point . DIRECTORY_SEPARATOR . 'Written While Away', 0777, true);
        $this->libraryRoots = [PathNormalizer::normalize($library)];
        $this->configuredMounts = $this->unmountedFstabShareAt($point);
        $onShare = $library . '/nas/Film (2010).mkv';
        $deleted = $library . '/Film (2011).mkv';
        $this->mediaFileScopeRepository->method('spreadLiveFilePathsUnderPath')->willReturn(Result::successWithArray([$onShare]));

        $this->snapshotRepository->expects(self::once())->method('markMissingLivePathsDeleted')
            ->with([$deleted], self::anything())->willReturn(\App\Core\Models\Result::successWithInt(1));

        $warnings = $this->captureWarnings();

        $state = $this->reconcileFiles([$onShare, $deleted], [$onShare => 2, $deleted => 3]);

        self::assertSame([PathNormalizer::normalize($point)], $state->stats()->getRootsLostDuringScan());
        self::assertSame(1, $state->stats()->getKeptWithLostRoots());
        self::assertSame(1, $state->stats()->getMissing());
        self::assertContains(
            'Kept 1 indexed file(s), because ' . PathNormalizer::normalize($point) . ' has nothing mounted on it,'
            . ' though /etc/fstab mounts a share there. Nothing there was marked missing. Scan again once it is back.',
            $warnings->getArrayCopy(),
        );
    }

    /**
     * A share mounted by hand or by a systemd unit inside a library leaves an empty folder when
     * it unmounts, and no fstab line names it. An earlier scan recorded the mount, so its rows
     * are kept, and a file deleted beside it is still missing.
     */
    public function testAnEmptyFolderWhereAScanSawAMountKeepsItsRows(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $library = $this->sliceDirectory('recorded-library');
        $point = PathNormalizer::normalize($library . DIRECTORY_SEPARATOR . 'Hand Film (2000)');
        mkdir($point);
        $this->libraryRoots = [PathNormalizer::normalize($library)];
        $this->mountRecord = new \Tests\Support\Files\InMemoryMountPointRecord([$point]);
        $this->mountTable = $this->mountTableOf(['/dev/sda1 / ext4 rw 0 0']);
        $onShare = $point . '/Film part1.mkv';
        $this->mediaFileScopeRepository->method('spreadLiveFilePathsUnderPath')->willReturn(Result::successWithArray([$onShare]));
        $deleted = $library . '/Film (2011).mkv';
        $warnings = $this->captureWarnings();

        $this->snapshotRepository->expects(self::once())->method('markMissingLivePathsDeleted')
            ->with([$deleted], self::anything())->willReturn(\App\Core\Models\Result::successWithInt(1));

        $state = $this->reconcileFiles([$onShare, $deleted], [$onShare => 2, $deleted => 3]);

        self::assertSame([$point], $state->stats()->getRootsLostDuringScan());
        self::assertSame([$point => \App\Library\ValueObjects\LostRootReason::RecordedUnmounted], $state->stats()->getLostRootReasons());
        self::assertSame(1, $state->stats()->getMissing());
        self::assertContains(
            'Kept 1 indexed file(s), because ' . $point . ' has nothing mounted on it, though an earlier scan saw a share'
            . ' mounted there. Nothing there was marked missing. Scan again once it is back. If the share at ' . $point
            . ' is gone for good, delete that folder, and the next scan marks its files missing.',
            $warnings->getArrayCopy(),
        );
    }

    /**
     * A share mounted by hand on the library path itself and unmounted with a stray folder left in
     * it keeps its rows, and the warning says to remove the path in the settings, because the
     * folder it would otherwise say to delete is the library folder.
     */
    public function testALibraryPathWhereAScanSawAMountSaysToRemoveThePathAndNotToDeleteIt(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $library = PathNormalizer::normalize($this->sliceDirectory('recorded-library-path'));
        mkdir($library . '/Stray Show');
        $this->libraryRoots = [$library];
        $this->mountRecord = new \Tests\Support\Files\InMemoryMountPointRecord([$library]);
        $this->mountTable = $this->mountTableOf(['/dev/sda1 / ext4 rw 0 0']);
        $onShare = $library . '/Hand Film (2000)/Film part1.mkv';
        $this->mediaFileScopeRepository->method('spreadLiveFilePathsUnderPath')->willReturn(Result::successWithArray([$onShare]));
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $warnings = $this->captureWarnings();

        $state = $this->reconcileFiles([$onShare], [$onShare => 2]);

        self::assertSame([$library], $state->stats()->getRootsLostDuringScan());
        self::assertSame(0, $state->stats()->getMissing());
        self::assertContains(
            'Kept 1 indexed file(s), because ' . $library . ' has nothing mounted on it, though an earlier scan saw a share'
            . ' mounted there. Nothing there was marked missing. Scan again once it is back. If the share at ' . $library
            . ' is gone for good, remove that path from its library in ' . NameMark::of("Settings\u{00A0}→\u{00A0}Libraries")
            . ' rather than delete the folder, because the folder is the library path itself.',
            $warnings->getArrayCopy(),
        );
    }

    /**
     * A share mounted inside a library that stayed silent before the walk is handed to the walk
     * to leave unopened, and its rows are kept unasked while a file deleted beside it is missing.
     * Measured on macOS 27 on 2026-11-11, such a share held a scan for 422 to 560 s.
     */
    public function testASilentShareInsideALibraryIsLeftUnopenedAndKeepsItsRows(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $library = $this->sliceDirectory('silent-share-library');
        $point = PathNormalizer::normalize($library . DIRECTORY_SEPARATOR . 'share');
        mkdir($point);
        $this->libraryRoots = [PathNormalizer::normalize($library)];
        $this->mountTable = $this->mountTableOf(['/dev/sda1 / ext4 rw 0 0']);
        $onShare = $point . '/Film (2006)/Film part1.mkv';
        // The file is there, so a file check under the share would count it present, not kept.
        mkdir(dirname($onShare));
        file_put_contents($onShare, 'x');
        $deleted = $library . '/Film (2011).mkv';
        $warnings = $this->captureWarnings();
        $this->fileSearch->expects(self::once())->method('skipSilentFolders')->with([$point]);

        $this->snapshotRepository->expects(self::once())->method('markMissingLivePathsDeleted')
            ->with([$deleted], self::anything())->willReturn(\App\Core\Models\Result::successWithInt(1));

        $state = $this->reconcileFiles([$onShare, $deleted], [$onShare => 2, $deleted => 3], [$point]);

        self::assertSame([$point], $state->stats()->getRootsLostDuringScan());
        self::assertSame([$point => \App\Library\ValueObjects\LostRootReason::SilentShare], $state->stats()->getLostRootReasons());
        self::assertContains(
            'Kept 1 indexed file(s), because ' . $point . ' did not answer, so the scan left it unopened.'
            . ' Nothing there was marked missing. Scan again once it is back.',
            $warnings->getArrayCopy(),
        );
    }

    /**
     * A share mounted inside a library that is away before the walk is handed to the walk to
     * leave unopened, so a file another program wrote into its bare mount point is never
     * indexed, and its rows are kept with why while a file deleted beside it is missing.
     */
    public function testAnAwayShareInsideALibraryIsLeftUnopenedAndKeepsItsRows(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $library = $this->sliceDirectory('away-share-library');
        $point = PathNormalizer::normalize($library . DIRECTORY_SEPARATOR . 'Lift to Hell (2013)');
        mkdir($point . '/Extras', 0777, true);
        file_put_contents($point . '/Extras/Stray Clip.mkv', 'x');
        $this->libraryRoots = [PathNormalizer::normalize($library)];
        $this->mountTable = $this->mountTableOf(['/dev/sda1 / ext4 rw 0 0']);
        $onShare = $point . '/Lift to Hell (2013).mkv';
        $deleted = $library . '/Film (2011).mkv';
        $warnings = $this->captureWarnings();
        $this->fileSearch->expects(self::once())->method('skipSilentFolders')->with([$point]);

        $this->snapshotRepository->expects(self::once())->method('markMissingLivePathsDeleted')
            ->with([$deleted], self::anything())->willReturn(\App\Core\Models\Result::successWithInt(1));

        $state = $this->reconcileFiles([$onShare, $deleted], [$onShare => 2, $deleted => 3], [], [$point => \App\Library\ValueObjects\LostRootReason::RecordedUnmounted]);

        self::assertSame([$point], $state->stats()->getRootsLostDuringScan());
        self::assertSame([$point => \App\Library\ValueObjects\LostRootReason::RecordedUnmounted], $state->stats()->getLostRootReasons());
        self::assertSame(1, $state->stats()->getMissing());
        self::assertContains(
            'Kept 1 indexed file(s), because ' . $point . ' has nothing mounted on it, though an earlier scan saw a share'
            . ' mounted there. Nothing there was marked missing. Scan again once it is back. If the share at ' . $point
            . ' is gone for good, delete that folder, and the next scan marks its files missing.',
            $warnings->getArrayCopy(),
        );
    }

    /** A recorded mount point that lists entries is a folder again, and a file gone from it is missing. */
    public function testARecordedMountPointThatHoldsItsIndexedFilesReconcilesAsAFolder(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $library = $this->sliceDirectory('recorded-refilled');
        $point = PathNormalizer::normalize($library . DIRECTORY_SEPARATOR . 'Hand Film (2000)');
        mkdir($point);
        foreach (['Kept part0.mkv', 'Kept part2.mkv', 'Kept part3.mkv'] as $kept) {
            $this->fileInside($point, $kept);
        }
        $this->libraryRoots = [PathNormalizer::normalize($library)];
        $this->mountRecord = new \Tests\Support\Files\InMemoryMountPointRecord([$point]);
        $this->mountTable = $this->mountTableOf(['/dev/sda1 / ext4 rw 0 0']);
        $gone = $point . '/Film part1.mkv';
        // Three of its four indexed files are there, so the folder holds its files, as an fstab
        // point that holds three quarters of them does.
        $this->mediaFileScopeRepository->method('spreadLiveFilePathsUnderPath')->willReturn(Result::successWithArray([
            $point . '/Kept part0.mkv', $gone, $point . '/Kept part2.mkv', $point . '/Kept part3.mkv',
        ]));

        $this->snapshotRepository->expects(self::once())->method('markMissingLivePathsDeleted')
            ->with([$gone], self::anything())->willReturn(\App\Core\Models\Result::successWithInt(1));

        $state = $this->reconcileFiles([$gone], [$gone => 2]);

        self::assertSame([], $state->stats()->getRootsLostDuringScan());
        self::assertSame(1, $state->stats()->getMissing());
    }

    /**
     * A systemd automount whose share did not mount when the walk opened it leaves only its
     * autofs line. Measured on Debian 13 on 2026-11-11 with the NFS server cut, the open failed
     * with "No such device" after 90 s. Its rows are kept and the warning says why.
     */
    public function testAnAutomountThatDidNotMountKeepsItsRows(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $library = $this->sliceDirectory('automount-library');
        $point = PathNormalizer::normalize($library . DIRECTORY_SEPARATOR . 'Auto Film (2002)');
        mkdir($point);
        $this->libraryRoots = [PathNormalizer::normalize($library)];
        $this->mountTable = $this->mountTableOf([
            '/dev/sda1 / ext4 rw 0 0',
            'systemd-1 ' . str_replace(' ', '\040', $point) . ' autofs rw,direct 0 0',
        ]);
        $onShare = $point . '/Film part1.mkv';
        $deleted = $library . '/Film (2011).mkv';
        $warnings = $this->captureWarnings();

        $this->snapshotRepository->expects(self::once())->method('markMissingLivePathsDeleted')
            ->with([$deleted], self::anything())->willReturn(\App\Core\Models\Result::successWithInt(1));

        $state = $this->reconcileFiles([$onShare, $deleted], [$onShare => 2, $deleted => 3]);

        self::assertSame([$point], $state->stats()->getRootsLostDuringScan());
        self::assertContains(
            'Kept 1 indexed file(s), because ' . $point . ' has nothing mounted on it, since its systemd automount'
            . ' could not mount its share. Nothing there was marked missing. Scan again once it is back.',
            $warnings->getArrayCopy(),
        );
    }

    /** A scan records the mounts inside a library that its walk reaches. */
    public function testTheMountsTheWalkReachesAreRecorded(): void
    {
        $library = $this->sliceDirectory('recording-library');
        $point = PathNormalizer::normalize($library . DIRECTORY_SEPARATOR . 'Hand Film (2000)');
        mkdir($point);
        $this->fileInside($point, 'Film part0.mkv');
        $this->libraryRoots = [PathNormalizer::normalize($library)];
        $this->mountRecord = new \Tests\Support\Files\InMemoryMountPointRecord();
        $this->mountTable = $this->mountTableOf([
            '/dev/sda1 / ext4 rw 0 0',
            'nas:/films ' . str_replace(' ', '\040', $point) . ' nfs4 rw 0 0',
        ]);
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));

        $this->reconcileFiles([], []);

        self::assertSame([$point => ['nfs4', 'nas:/films']], $this->mountRecord->rows);
    }

    /**
     * An unmounted fstab point whose indexed files are on disk holds them, as a stale `noauto`
     * line over a folder used directly does. A file gone beneath it is missing like any other.
     */
    public function testAFileGoneUnderAnFstabPointHoldingItsIndexedFilesIsMissing(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(Result::successWithInt(0));
        $library = $this->sliceDirectory('stale-fstab-library');
        $point = $library . DIRECTORY_SEPARATOR . 'local';
        mkdir($point);
        $present = $this->fileInside($point, 'Film (2010).mkv');
        $this->libraryRoots = [PathNormalizer::normalize($library)];
        $this->configuredMounts = $this->unmountedFstabShareAt($point);
        $deleted = PathNormalizer::normalize($point) . '/Film (2011).mkv';
        $this->mediaFileScopeRepository->method('spreadLiveFilePathsUnderPath')
            ->willReturn(Result::successWithArray([PathNormalizer::normalize($present)]));

        $this->snapshotRepository->expects(self::once())->method('markMissingLivePathsDeleted')
            ->with([$deleted], self::anything())->willReturn(Result::successWithInt(1));

        $state = $this->reconcileFiles([$deleted], [$deleted => 3]);

        self::assertSame([], $state->stats()->getRootsLostDuringScan());
        self::assertSame(1, $state->stats()->getMissing());
    }

    /**
     * An automount still idle after a file under it was asked is a share that failed to mount.
     * Asking each of its files would ask systemd for a mount each time, and five failed starts
     * in 10 s stop the automount. Its rows are kept after the first, and a file gone from the
     * rest of the library is still missing.
     */
    public function testFilesUnderAnIdleAutomountAreKeptAfterTheFirstQuestion(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(Result::successWithInt(0));
        $library = $this->sliceDirectory('automount-library');
        $point = PathNormalizer::normalize($library . DIRECTORY_SEPARATOR . 'auto');
        mkdir($point);
        $this->libraryRoots = [PathNormalizer::normalize($library)];
        $this->mountTable = $this->automountTable($point, false);
        $onShare = [$point . '/Film (2010).mkv', $point . '/Film (2012).mkv'];
        $deleted = PathNormalizer::normalize($library) . '/Film (2011).mkv';

        $this->snapshotRepository->expects(self::once())->method('markMissingLivePathsDeleted')
            ->with([$deleted], self::anything())->willReturn(Result::successWithInt(1));

        $state = $this->reconcileFiles([...$onShare, $deleted], [$onShare[0] => 2, $onShare[1] => 4, $deleted => 3]);

        self::assertSame([$point], $state->stats()->getRootsLostDuringScan());
        self::assertSame(2, $state->stats()->getKeptWithLostRoots());
        self::assertSame(1, $state->stats()->getMissing());
    }

    /** With a share mounted on the automount point, a file gone from it is missing. */
    public function testAFileGoneUnderAMountedAutomountIsMissing(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(Result::successWithInt(0));
        $library = $this->sliceDirectory('mounted-automount-library');
        $point = PathNormalizer::normalize($library . DIRECTORY_SEPARATOR . 'auto');
        mkdir($point);
        $this->fileInside($point, 'Film (2010).mkv');
        $this->libraryRoots = [PathNormalizer::normalize($library)];
        $this->mountTable = $this->automountTable($point, true);
        $deleted = $point . '/Film (2011).mkv';

        $this->snapshotRepository->expects(self::once())->method('markMissingLivePathsDeleted')
            ->with([$deleted], self::anything())->willReturn(Result::successWithInt(1));

        $state = $this->reconcileFiles([$deleted], [$deleted => 3]);

        self::assertSame([], $state->stats()->getRootsLostDuringScan());
        self::assertSame(1, $state->stats()->getMissing());
    }

    /**
     * A Mac's SMB client lists an uncached folder of a silent share as empty, with no error,
     * while the library folder still lists from cache. Measured on macOS 27 on 2026-11-11, a
     * scan ending in that window took 4,810 of 5,000 files to missing. The library folder is
     * asked again, and one that stops listing keeps every row.
     */
    public function testAMacVolumeWhoseLibraryStopsListingWhileWatchedKeepsItsRows(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $volumes = $this->sliceDirectory('Volumes');
        $library = $volumes . DIRECTORY_SEPARATOR . 'share1';
        $emptied = $library . DIRECTORY_SEPARATOR . 'Film 123 (2003)';
        mkdir($emptied, 0777, true);
        $this->fileInside($library, 'cached.mkv');
        $this->libraryRoots = [PathNormalizer::normalize($library)];
        $asked = 0;
        $this->volumeSettleWait = new \App\Library\Scanner\VolumeSettleWait(
            true,
            static fn(string $folder): bool => $folder === PathNormalizer::normalize($emptied),
            static function () use (&$asked): bool {
                return ++$asked < 3;
            },
            static fn(): float => 0.0,
            static function (): void {},
            volumes: $volumes,
        );
        $gone = PathNormalizer::normalize($emptied) . '/Film 123 part1.mkv';

        $this->snapshotRepository->expects(self::once())->method('markMissingLivePathsDeleted')
            ->with([], self::anything())->willReturn(\App\Core\Models\Result::successWithInt(0));

        $state = $this->reconcileFiles([$gone], [$gone => 2]);

        self::assertSame([PathNormalizer::normalize($library)], $state->stats()->getRootsLostDuringScan());
        self::assertSame(0, $state->stats()->getMissing());
    }

    /**
     * A share that unmounts during the walk leaves folders the walk listed and could not open.
     * They are reported with the lost path rather than as a permissions fault, measured on
     * Debian 13 on 2026-11-11. A folder that will not open inside a library that is still
     * there remains a permissions fault.
     */
    public function testFoldersOfAShareThatUnmountedDuringTheWalkAreLostRatherThanUnreadable(): void
    {
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $share = $this->sliceDirectory('unmounted-mid-walk');
        $healthy = $this->sliceDirectory('still-mounted');
        $this->fileInside($healthy, 'kept.mkv');
        $this->libraryRoots = [PathNormalizer::normalize($share), PathNormalizer::normalize($healthy)];
        $listedFolder = PathNormalizer::normalize($share) . '/Film (2010)';
        $locked = PathNormalizer::normalize($healthy) . '/Locked';
        $this->fileSearch->method('getUnreadableDirectories')->willReturn([$listedFolder, $locked]);

        [$state] = $this->reconcileSlices([
            $share => ['walk' => [], 'live' => [$listedFolder . '/a.mkv' => 2]],
            $healthy => ['walk' => [], 'live' => [$locked . '/b.mkv' => 3]],
        ]);

        self::assertSame([$locked], $state->stats()->getUnreadableDirectories());
        self::assertSame([PathNormalizer::normalize($share)], $state->stats()->getRootsLostDuringScan());
        self::assertSame(1, $state->stats()->getKeptWithLostRoots());
        self::assertSame(0, $state->stats()->getMissing());
    }

    /**
     * Files the walk listed on a share that then stopped answering are one line for the share,
     * naming why, and count as kept there rather than unreadable. Measured on Windows 11 on
     * 2026-11-11, a share dropped 2 s into a rescan failed 919 files one line each. A file that
     * fails on a library that still answers keeps its own line.
     */
    public function testFilesADroppedShareFailedToAnswerAreOneLineForTheShare(): void
    {
        $logger = new \Tests\Support\Logging\SpyLogger();
        foreach (['info', 'notice', 'debug', 'warning', 'error', 'log'] as $level) {
            $this->logger->method($level)->willReturnCallback($logger->$level(...));
        }
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(Result::successWithInt(0));
        $share = $this->sliceDirectory('dropped-share');
        $healthy = $this->sliceDirectory('still-answering');
        $this->fileInside($healthy, 'kept.mkv');
        $root = PathNormalizer::normalize($share);
        $this->libraryRoots = [$root, PathNormalizer::normalize($healthy)];
        $onShare = [$root . '/Film (2010)/a.mkv', $root . '/Film (2010)/b.mkv'];
        $locked = PathNormalizer::normalize($healthy) . '/locked.mkv';
        // Its folder still lists it, as a permissions fault leaves a file, and it does not stat
        // as a regular file.
        self::assertTrue(mkdir($locked));

        [$state] = $this->reconcileSlices([
            $share => ['walk' => $onShare, 'live' => [$onShare[0] => 2, $onShare[1] => 3]],
            $healthy => ['walk' => [$locked], 'live' => []],
        ]);

        self::assertSame(1, $state->stats()->getUnreadableFiles());
        self::assertSame([$root], $state->stats()->getRootsLostDuringScan());
        self::assertSame(2, $state->stats()->getKeptWithLostRoots());
        self::assertSame(0, $state->stats()->getMissing());
        $warnings = $logger->messagesAt(\App\Core\Models\LogLevel::Warning);
        self::assertContains(
            'Could not read 2 files the walk found, because ' . $root . ' stopped answering or emptied during the scan.'
            . ' Each keeps its indexed row, and none was marked missing. Scan again once it is back.',
            $warnings,
        );
        self::assertContains(
            'Cannot read file stats, skipping: ' . PathNormalizer::forDisplay($locked) . ': it may have been removed mid-scan, or this account cannot read it',
            $warnings,
        );
        self::assertSame([], array_values(array_filter(
            $warnings,
            static fn(string $line): bool => str_contains($line, 'Cannot read file stats, skipping: ' . $root),
        )), 'no file on the dropped share gets a line of its own');
    }

    /**
     * Files the walk listed under a share that reconcile already found lost join its count.
     * The share keeps the reason reconcile gave it.
     */
    public function testUnreadFilesUnderAShareReconcileLostCountAsKeptThere(): void
    {
        $logger = new \Tests\Support\Logging\SpyLogger();
        foreach (['info', 'notice', 'debug', 'warning', 'error', 'log'] as $level) {
            $this->logger->method($level)->willReturnCallback($logger->$level(...));
        }
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(Result::successWithInt(0));
        $share = $this->sliceDirectory('dropped-after-listing');
        $healthy = $this->sliceDirectory('beside-the-drop');
        $this->fileInside($healthy, 'kept.mkv');
        $root = PathNormalizer::normalize($share);
        $this->libraryRoots = [$root, PathNormalizer::normalize($healthy)];
        $listed = $root . '/Film (2010)/a.mkv';
        $notReached = $root . '/Film (2011)/b.mkv';

        [$state] = $this->reconcileSlices([
            $share => ['walk' => [$listed], 'live' => [$listed => 2, $notReached => 3]],
            $healthy => ['walk' => [], 'live' => []],
        ]);

        self::assertSame(0, $state->stats()->getUnreadableFiles());
        self::assertSame([$root], $state->stats()->getRootsLostDuringScan());
        self::assertSame(2, $state->stats()->getKeptWithLostRoots());
        self::assertContains(
            'Could not read 1 file the walk found, because ' . $root . ' stopped answering or emptied during the scan.'
            . ' Each keeps its indexed row, and none was marked missing. Scan again once it is back.',
            $logger->messagesAt(\App\Core\Models\LogLevel::Warning),
        );
    }

    /** The scan's walk leaves the unreadable folders to the pipeline, which knows the lost shares. */
    public function testTheWalkLeavesItsUnreadableFoldersToThePipeline(): void
    {
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(Result::successWithInt(0));
        $first = $this->sliceDirectory('walk-quiet-1');
        $second = $this->sliceDirectory('walk-quiet-2');
        $this->libraryRoots = [PathNormalizer::normalize($first), PathNormalizer::normalize($second)];
        $this->fileSearch->expects(self::exactly(2))->method('searchScope')
            ->with(self::anything(), self::anything(), self::anything(), true);

        $this->reconcileSlices([$first => ['walk' => [], 'live' => []], $second => ['walk' => [], 'live' => []]]);
    }

    /**
     * An automount inside a library whose share failed to mount refuses the walk with "No such
     * device". Measured on Debian 13 on 2026-11-11, the run named it under "Check ownership and
     * permissions". It is reported with the lost paths, and a gone file beside it is missing.
     */
    public function testAnIdleAutomountTheWalkCouldNotOpenIsLostRatherThanUnreadable(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(Result::successWithInt(0));
        $library = $this->sliceDirectory('nested-automount');
        $this->fileInside($library, 'kept.mkv');
        $point = PathNormalizer::normalize($library) . '/share';
        mkdir($point);
        $this->libraryRoots = [PathNormalizer::normalize($library)];
        $this->mountTable = $this->automountTable($point, false);
        $this->fileSearch->method('getUnreadableDirectories')->willReturn([$point]);
        $onShare = $point . '/Film (2010)/a.mkv';
        $deleted = PathNormalizer::normalize($library) . '/gone.mkv';
        $this->snapshotRepository->expects(self::once())->method('markMissingLivePathsDeleted')
            ->with([$deleted], self::anything())->willReturn(Result::successWithInt(1));

        $state = $this->reconcileFiles([$onShare, $deleted], [$onShare => 2, $deleted => 3]);

        self::assertSame([], $state->stats()->getUnreadableDirectories());
        self::assertSame([$point], $state->stats()->getRootsLostDuringScan());
        self::assertSame(1, $state->stats()->getMissing());
    }

    /**
     * And a directory is its own descendant: an indexed row sitting AT the unreadable
     * path, a library root the app cannot open, is kept, not reconciled away.
     */
    public function testARowAtTheUnreadableDirectorysOwnPathIsKept(): void
    {
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $readable = $this->sliceDirectory('self-readable');
        $sibling = $this->sliceDirectory('self-other');

        $locked = $readable . '/locked-root';

        $this->fileSearch->method('getUnreadableDirectories')->willReturn([$locked]);
        $this->snapshotRepository->expects(self::once())->method('markMissingLivePathsDeleted')
            ->with([], self::anything())->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->rowPublisher->expects(self::never())->method('publishFileRemoved');

        [$state] = $this->reconcileSlices([
            $readable => ['walk' => [], 'live' => [$locked => 304]],
            $sibling  => ['walk' => [], 'live' => []],
        ]);

        self::assertSame(0, $state->stats()->getMissing());
    }

    // what the walk actually visited

    // Not the same list as the configured scope, and the unreadable-path record on
    // Settings / Status depends on the difference: a run-all scan from
    // bin/library-scan.php arrives with an EMPTY scope and expands the libraries inside
    // FileSearch, so a consumer reading the scope saw "nothing walked" on the runs that
    // walked everything, and the record then neither filled nor cleared on that entry
    // point. Measured on Debian 13, OS_TESTING_MATRIX M8.

    public function testAnExplicitScopeIsRecordedAsTheWalkedRoots(): void
    {
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $first = $this->sliceDirectory('scoped-one');
        $second = $this->sliceDirectory('scoped-two');

        [$state] = $this->reconcileSlices([
            $first  => ['walk' => [], 'live' => []],
            $second => ['walk' => [], 'live' => []],
        ]);

        self::assertSame(
            \App\Library\Scanner\ScanScopeNormalizer::normalizeDirectories([], [$first, $second]),
            $state->stats()->getWalkedRoots(),
        );
    }

    public function testAnEmptyScopeRecordsTheRootsTheWalkResolvedForItself(): void
    {
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->configuredScope = ['/library/one', '/library/two'];

        [$state] = $this->reconcile([], LiveFileSnapshot::empty());

        self::assertSame(['/library/one', '/library/two'], $state->stats()->getWalkedRoots());
    }


    // Episode notations, per library path

    /**
     * A library path that asks for the extended notations gets them from the scan itself.
     *
     * The parser has read them since the setting shipped and the scan had not, because this
     * class asked it for a basename and nothing else. Neither the parser's own suite nor the
     * identity resolver's can see that, so the assertion belongs here, on the `ScannedFile`
     * the walk hands to the registrar, which is where a season and an episode become a row.
     */
    public function testAnExtendedLibraryPathReadsTheNotationsItAsksFor(): void
    {
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->episodeNotations = SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_EXTENDED;

        $scanned = $this->scanOneSeriesFile('56 Days 1x01.mkv');

        self::assertSame(1, $scanned->volumeNumber, 'the season comes from the Season 1 folder');
        self::assertSame([1], $scanned->entryNumbers);
    }

    /**
     * The same file under a path that did not ask reads exactly what it read before.
     *
     * Strict is the default and the upgrade path, so this half is the one that must not move.
     */
    public function testAStrictLibraryPathReadsOnlyWhatItAlwaysDid(): void
    {
        $this->mediaFileLifecycleRepository->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->episodeNotations = SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_STRICT;

        $scanned = $this->scanOneSeriesFile('56 Days 1x01.mkv');

        self::assertNull($scanned->volumeNumber);
        self::assertSame([], $scanned->entryNumbers);
    }

    /**
     * Reconcile one new series file under a `Season 1` folder and return what was registered.
     *
     * The parser is real here, and the file is on disk, because the classifier stats what the
     * walk reports rather than trusting the list.
     */
    private function scanOneSeriesFile(string $filename): ScannedFile
    {
        $directory = $this->createTemporaryDirectory('sfpnotation') . '/56 Days/Season 1';
        self::assertTrue(mkdir($directory, 0o777, true));
        $path = $directory . '/' . $filename;
        file_put_contents($path, 'x');

        $this->realEpisodeParser = new EpisodeParser(
            '/S(?P<season>\d{2})E(?P<start>\d{2})-E(?P<end>\d{2})/i',
            self::createStub(LoggerInterface::class),
        );
        $this->mediaTypeClassifier = self::createStub(MediaTypeClassifier::class);
        $this->mediaTypeClassifier->method('getMediaKind')->willReturn(MediaKind::Series);
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));

        $captured = null;
        $this->liveFileRegistrar->method('insertNewFileRow')
            ->willReturnCallback(static function (ScannedFile $scanned) use (&$captured): Result {
                $captured = $scanned;

                return \App\Core\Models\Result::successWithObject(new RegisteredFileRow(mediaFileId: 8, mediaItemId: 4, titleId: 3, titleExistedBefore: false));
            });

        $this->reconcile([$path], LiveFileSnapshot::empty());

        if (!$captured instanceof ScannedFile) {
            self::fail('the file never reached insertNewFileRow, so nothing parsed its name');
        }

        return $captured;
    }

    /**
     * @param list<string> $scannedFiles
     * @return array{ScanState, array<int, string>, array<int, string>}
     */
    private function reconcile(
        array $scannedFiles,
        LiveFileSnapshot $snapshot,
        bool $reparseAbsoluteNumbers = false,
        bool $expectClear = true,
    ): array {
        $scope = new ScanScope();
        $this->fileSearch->method('getFiles')->willReturn($scannedFiles);
        if ($expectClear) {
            $this->fileSearch->expects(self::once())->method('clear');
        }
        $this->mediaFileRemovalRepository->method('dedupeDuplicateLivePathsInScope')
            ->willReturn(\App\Core\Models\Result::successWithArray(['count' => 0, 'purged_ids' => []]));
        $this->snapshotRepository->expects(self::once())
            ->method('getLiveFileSnapshotForScope')->willReturn($snapshot);

        return $this->pipeline()->reconcile(
            $this->rowPublisher,
            self::buildScanProgressReporterFactory(StubConnectionRegistry::allScanProviders()->providers())->inert(),
            $scope,
            $reparseAbsoluteNumbers,
        );
    }

    /**
     * Reconcile `$walk` through a REAL reporter and return every line it published.
     * The other helpers use the inert reporter, which by design says nothing.
     *
     * @param list<string> $walk
     * @return list<string>
     */
    private function recordedReconcileMessages(array $walk): array
    {
        $this->fileSearch->method('getFiles')->willReturn($walk);
        $this->mediaFileRemovalRepository->method('dedupeDuplicateLivePathsInScope')
            ->willReturn(\App\Core\Models\Result::successWithArray(['count' => 0, 'purged_ids' => []]));
        $this->snapshotRepository->method('getLiveFileSnapshotForScope')->willReturn(LiveFileSnapshot::empty());

        $this->recordedMessages = [];
        // Calls back into the TestCase rather than owning a by-reference sink: PHPStan
        // cannot see a property that only a constructor reference writes.
        $listener = new class ($this) implements \App\Library\Contracts\ScanProgressListener {
            public function __construct(private readonly ScannedFilePipelineTest $test) {}

            public function onScanProgress(
                \App\Library\ValueObjects\ScanPhase $phase,
                int $percent,
                string $message,
                ?\App\Core\Progress\ProgressCount $checked = null,
            ): void {
                // The walk's count goes to the results bar, so the walk's line names no count.
                $this->test->recordProgress($checked !== null ? $checked->figure() . ': ' . $message : $message);
            }
        };

        $reporter = new \App\Library\Scanner\ScanProgressReporter(
            \App\Library\ValueObjects\ScanPlan::fromGates(\App\Library\ValueObjects\ScanGates::scan(), []),
            $listener,
            new \App\Core\Utils\SystemMonotonicClock(),
            self::createStub(LoggerInterface::class),
        );
        $reporter->beginPhase(\App\Library\ValueObjects\ScanPhase::reconcile(), 0, 'building file list…');

        $this->pipeline()->reconcile(
            $this->rowPublisher,
            $reporter,
            new ScanScope(),
        );

        return $this->recordedMessages;
    }

    public function recordProgress(string $message): void
    {
        $this->recordedMessages[] = $message;
    }

    /**
     * Scans one new file under `$title` and returns the subfolders the reconcile recorded,
     * relative to the title folder's parent.
     *
     * @return list<string>
     */
    private function taggedSubfoldersRecordedFor(string $title, string $below): array
    {
        $directory = rtrim($title . '/' . $below, '/');
        self::assertTrue(is_dir($directory) || mkdir($directory, 0o777, true));
        $path = $directory . '/e01.mkv';
        file_put_contents($path, 'x');

        $this->snapshotRepository->method('markMissingLivePathsDeleted')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->mediaFileLifecycleRepository->method('softDeleteFile')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->titlePathCache = self::createStub(ScanTitlePathCache::class);
        $this->titlePathCache->method('resolve')->willReturn(\App\Core\Utils\PathNormalizer::normalize($title));
        $this->mediaFileRepository->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->mediaFileRepository->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $this->liveFileRegistrar->method('insertNewFileRow')
            ->willReturn(\App\Core\Models\Result::successWithObject(new RegisteredFileRow(mediaFileId: 8, mediaItemId: 4, titleId: 3, titleExistedBefore: false)));

        $recorded = [];
        $evidence = self::createStub(\App\Library\Libraries\TitleFolderEvidenceRepository::class);
        $evidence->method('noteTaggedSubfolders')->willReturnCallback(
            function (array $subfolders) use (&$recorded): \App\Core\Models\Result {
                $recorded = $subfolders;
                $this->titleFolderEvidenceCalls[] = 'note';

                return \App\Core\Models\Result::successWithInt(count($subfolders));
            },
        );
        $evidence->method('pruneTaggedSubfolders')->willReturnCallback(function (): \App\Core\Models\Result {
            $this->titleFolderEvidenceCalls[] = 'prune';

            return \App\Core\Models\Result::successWithInt(0);
        });
        $this->titleFolderEvidence = $evidence;

        $this->reconcile([$path], LiveFileSnapshot::empty());

        $parent = \App\Core\Utils\PathNormalizer::normalize(dirname($title));

        return array_values(array_map(static fn(mixed $subfolder): string => is_string($subfolder) ? substr($subfolder, strlen($parent) + 1) : '', $recorded));
    }

    private function pipeline(): ScannedFilePipeline
    {
        // One index for both, as the container gives them, so the listing the classifier
        // read during the walk is the one the missing filter reads after it.
        $directoryNames = new DirectoryNameIndex();

        $classifier = new FileChangeClassifier(
            $this->logger,
            $this->mediaFileRepository,
            $this->mediaFileLifecycleRepository,
            $this->edgeHashProcessor,
            $this->titlePathCache,
            new ResultHandler($this->logger),
            $directoryNames,
            self::titleMakingFileRule(),
        );

        return new ScannedFilePipeline(
            $this->logger,
            $this->fileSearch,
            $this->mediaTypeClassifier,
            $this->mediaFileRepository,
            $this->mediaFileLifecycleRepository,
            $this->mediaFileRemovalRepository,
            $this->identityResolver,
            $this->snapshotRepository,
            $this->writeTransaction,
            $this->titlePathCache,
            $this->titleMetadataParser,
            $this->mediainfoRepository,
            $this->regenerableCleaner,
            $this->liveFileRegistrar,
            $classifier,
            $this->unreadableFileRecord ?? self::unreadableFileRecordStub(),
            $this->followedLinkRecord ?? self::followedLinkRecordStub(),
            $this->libraryRegistry,
            $this->entryParsers(),
            new \App\Library\Scanner\ScanSlicePlanner($this->snapshotRepository, $this->logger, self::createStub(\App\Config\Registry\LibraryRegistry::class)),
            self::buildScanProgressReporterFactory(StubConnectionRegistry::allScanProviders()->providers()),
            $this->exclusionPolicyFactory(),
            self::createStub(OrphanedOutputTempSweeper::class),
            self::missingFilesGuardAt(
                $this->bulkDeleteGuardPercent,
                $this->mediaFileScopeRepository,
                function (): int {
                    $this->deletedSinceCalls++;

                    return $this->stillMissing;
                },
                $this->guardState,
                function (): int {
                    $this->markedSinceCalls++;

                    return array_shift($this->markedMeanwhile) ?? 0;
                },
                function (array $stored): void {
                    $this->storedGuardStates[] = $stored;
                },
            ),
            $directoryNames,
            $this->identityRepository,
            $this->identityPurgeRepository,
            $this->titleFolderEvidence ?? self::titleFolderEvidenceStub(),
            new \App\Core\Utils\ResultHandler($this->logger),
            $this->history,
            new \App\Library\Scanner\ShareMountPoints(
                $this->mountRecord ?? new \Tests\Support\Files\InMemoryMountPointRecord(),
                $this->mediaFileScopeRepository,
                $this->logger,
                $this->configuredMounts ?? new ConfiguredMounts('/nonexistent/fstab', '/nonexistent/mounts'),
                $this->mountTable ?? new \App\Core\Files\MountTable('/nonexistent/mounts'),
            ),
            $this->owedReads ?? self::createStub(\App\MediaManager\MediaManagerOwedReads::class),
            $this->mediaServerLibraryFills ?? self::createStub(\App\MediaServer\Sync\MediaServerLibraryFills::class),
            $this->movedTitleClaims ?? self::createStub(\App\Library\Identity\MovedTitleClaims::class),
            new EdgeHashFillPassFactory(
                new EdgeHashFiller($this->edgeHashProcessor, $this->mediaFileLifecycleRepository, new ResultHandler($this->logger)),
                new \App\Core\Utils\SystemMonotonicClock(),
            ),
            self::titleMakingFileRule(),
            self::idleUntitledFileAdopter(),
            new \App\Library\Cleanup\MissingFilesMarkedInTurns(
                $this->writeTransaction,
                $this->snapshotRepository,
                $this->history,
                $this->regenerableCleaner,
                new \App\Core\Database\WriteLockTurns(new \App\Core\Utils\SystemMonotonicClock()),
                new ResultHandler($this->logger),
                $this->logger,
            ),
            $this->mediaFileReleaseRepository,
            $this->volumeSettleWait ?? new \App\Library\Scanner\VolumeSettleWait(
                false,
                static fn(): bool => false,
                static fn(): bool => true,
                static fn(): float => 0.0,
                static function (): void {},
            ),
            $this->nfoWalkFactory,
            stillWritten: $this->stillWritten,
            unfinishedTrades: $this->unfinishedTrades,
        );
    }

    /** @param list<string> $lines */
    private function mountTableOf(array $lines): \App\Core\Files\MountTable
    {
        $table = $this->createTemporaryFile('mounts', 'mounts');
        file_put_contents($table, implode("\n", $lines) . "\n");

        return new \App\Core\Files\MountTable($table);
    }

    /**
     * Collects the pipeline's warnings from here on.
     *
     * @return \ArrayObject<int, string>
     */
    private function captureWarnings(): \ArrayObject
    {
        /** @var \ArrayObject<int, string> $warnings */
        $warnings = new \ArrayObject();
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(static function (string $message) use ($warnings): void {
            $warnings[] = $message;
        });
        $this->logger = $logger;

        return $warnings;
    }

    /** An fstab naming `$point`, with a mount table where nothing but the root is mounted. */
    private function unmountedFstabShareAt(string $point): ConfiguredMounts
    {
        $escaped = str_replace(' ', '\040', PathNormalizer::normalize($point));
        $fstab = $this->createTemporaryFile('fstab', 'fstab');
        file_put_contents($fstab, "//nas/media {$escaped} cifs soft,nofail 0 0\n");
        $table = $this->createTemporaryFile('mounts', 'mounts');
        file_put_contents($table, "/dev/sda1 / ext4 rw 0 0\n");

        return new ConfiguredMounts($fstab, $table);
    }

    /** A mount table holding systemd's automount line at `$point`, with a share on it when `$mounted`. */
    private function automountTable(string $point, bool $mounted): \App\Core\Files\MountTable
    {
        $escaped = str_replace(' ', '\040', $point);

        return $this->mountTableOf([
            '/dev/sda1 / ext4 rw 0 0',
            "systemd-1 {$escaped} autofs rw,relatime,fd=60,direct 0 0",
            ...($mounted ? ["//nas/share1 {$escaped} cifs rw 0 0"] : []),
        ]);
    }

    /**
     * The entry parsers over whichever episode parser the test set, read when the pipeline is
     * built, with the library notation stub and the real season folder reader.
     */
    private function entryParsers(): MediaKindEntryParsers
    {
        $episodeParserFactory = self::createStub(EpisodeParserFactory::class);
        $episodeParserFactory->method('create')->willReturn($this->realEpisodeParser ?? $this->episodeParser);
        $optionsFactory = self::createStub(LibraryOptionsFactory::class);
        $optionsFactory->method('create')->willReturn(new LibraryScanOptions(''));

        return new MediaKindEntryParsers(new SeriesEntryParser(
            $episodeParserFactory,
            $optionsFactory,
            $this->libraryRegistry,
            $this->titlePathResolver,
            $this->logger,
        ));
    }

    /** A record that writes nothing. */
    private static function followedLinkRecordStub(): \App\Library\Scanner\FollowedLinkRecord
    {
        $record = self::createStub(\App\Library\Scanner\FollowedLinkRecord::class);
        $record->method('replaceUnder')->willReturn(Result::successWithInt(0));

        return $record;
    }

    /** A record that calls every unreadable file news and forgets nothing. */
    private static function unreadableFileRecordStub(): \App\Library\Scanner\UnreadableFileRecord
    {
        $record = self::createStub(\App\Library\Scanner\UnreadableFileRecord::class);
        $record->method('remember')->willReturn(Result::successWithBool(true));
        $record->method('forgetUnreported')->willReturn(Result::successWithInt(0));

        return $record;
    }

    /** The policy the pipeline under test sees; {@see $exclusions} sets it per test. */
    private function exclusionPolicyFactory(): ScanExclusionPolicyFactory
    {
        $factory = self::createStub(ScanExclusionPolicyFactory::class);
        $factory->method('current')->willReturn($this->exclusions ?? ScanExclusionPolicy::none());

        return $factory;
    }

    /** A snapshot whose sole entry marks $path unchanged (forces a FastPath hit). */
    private function snapshotMatching(string $path): LiveFileSnapshot
    {
        $builder = new LiveFileSnapshotBuilder();
        $builder->add($path, 1, $this->realSize, $this->realMtime, '/title');
        return $builder->build();
    }

    private function titleMeta(): TitleMetadata
    {
        return new TitleMetadata('/title', 'Title', null, null, null);
    }

    /** A title folder evidence record that accepts every write. */
    private static function titleFolderEvidenceStub(): \App\Library\Libraries\TitleFolderEvidenceRepository
    {
        $evidence = self::createStub(\App\Library\Libraries\TitleFolderEvidenceRepository::class);
        $evidence->method('noteTaggedSubfolders')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $evidence->method('pruneTaggedSubfolders')->willReturn(\App\Core\Models\Result::successWithInt(0));

        return $evidence;
    }
}
