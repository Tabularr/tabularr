<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Services;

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
use App\Connections\Servarr\Models\ServarrCatalog;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Repositories\MediaManagerArtistFolderRepository;
use App\Connections\Servarr\Resolution\LidarrArtistResolver;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Services\ServarrRootFolderRecorder;
use App\Connections\Servarr\Services\ServarrSyncService;
use App\Connections\Servarr\Updates\ServarrOwedPathSender;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\ResultHandler;
use App\Library\Exclusions\ScanExclusionPolicy;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Merge\DeferredMerge;
use App\Library\Merge\MetadataMergeService;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaManager\Repositories\MediaManagerTitleAbsenceRepository;
use App\MediaManager\Repositories\MediaManagerTitleRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\ServarrSyncGraph;

/** Verifies shared track-file responses through both real file clients. */
final class LidarrTrackFileReuseTest extends TestCase
{
    /** @var list<string> */
    private array $requests = [];
    /** @var list<string> */
    private array $sourceReads = [];
    /** @var list<array{id: int, transaction: int, data: array<string, mixed>}> */
    private array $fileWrites = [];
    /** @var list<array{0: string, 1: int}> */
    private array $writes = [];
    /** @var list<int> */
    private array $albumIds = [];
    /** @var list<int> */
    private array $withdrawn = [];
    /** @var list<int> */
    private array $negativeProbes = [];
    private int $transaction = 0;
    private bool $inTransaction = false;
    private int $driftWarnings = 0;
    /** Whether a file write reports that it changed the stored row. */
    private bool $fileRowsChange = false;
    /** Whether the stored track files carry another letter case than Lidarr reports. */
    private bool $storedInOtherCase = false;
    /** @var list<list<int>> */
    private array $titlesRead = [];
    private ServarrFetchFailureTracker $failures;

    #[DataProvider('passShapes')]
    public function testOneResponseFeedsMatchingAndMappedFileSync(bool $force): void
    {
        $service = $this->service();
        $deferred = new DeferredMerge();
        $stats = $force
            ? $service->syncForce(deferredMerge: $deferred)
            : $service->syncChangedTitles('lidarr', ['Z:/Music/Artist/One'], deferredMerge: $deferred);

        self::assertSame(['http://lidarr.test/api/v1/trackfile?artistId=7'], $this->requests);
        self::assertSame($force ? [11, 12] : [11], $this->albumIds);
        self::assertSame($force ? [100, 200] : [100], $deferred->titleIds());
        self::assertSame($force ? 2 : 1, $stats->getUnchanged());
        // A first fill writes the files of the album it was handed, and a force pass the artist's.
        self::assertSame($force ? 2 : 1, $stats->getFilesFetched());
        self::assertSame($force ? 2 : 1, $stats->getFilesMatched());
        self::assertSame($force ? [10, 20] : [10], $stats->getUpsertedFileIds());
        self::assertSame($force ? [10, 20] : [10], array_column($this->fileWrites, 'id'));
        self::assertSame([], $stats->changedRows()->fileIds(), 'The stored rows held these values already.');
        self::assertSame([95], $this->fileWrites[0]['data']['custom_formats']);
        self::assertSame('FLAC', $this->fileWrites[0]['data']['quality_name']);
        self::assertSame('2026-09-01 12:00:00', $this->fileWrites[0]['data']['remote_added_at']);
        self::assertSame(120, $this->fileWrites[0]['data']['custom_format_score']);
        self::assertTrue($this->fileWrites[0]['data']['quality_cutoff_not_met']);
        self::assertSame([], $this->fileWrites[0]['data']['languages']);
        self::assertSame(1, $this->driftWarnings);
        self::assertSame([], $this->withdrawn);
        self::assertSame([], $this->negativeProbes);
        // Transaction 2 records the walked artist's folders in the artist folder cache. The file
        // rows come before the tracks, which find their entries through them.
        self::assertSame($force ? [
            ['tags', 1], ['formats', 3], ['file:10', 3], ['file:20', 3],
            ['volume:100', 4], ['track:100', 5], ['volume:200', 6], ['track:200', 7],
        ] : [
            ['tags', 1], ['formats', 3], ['file:10', 3],
            ['volume:100', 4], ['track:100', 5],
        ], $this->writes);
    }

    /**
     * A changed track file counts its own album's title updated, through the album the track
     * file names, and never an album the pass did not sync.
     */
    #[DataProvider('passShapes')]
    public function testAChangedTrackFileCountsItsAlbumUpdated(bool $force): void
    {
        $service = $this->service();
        $this->fileRowsChange = true;
        $stats = $force
            ? $service->syncForce(deferredMerge: new DeferredMerge())
            : $service->syncChangedTitles('lidarr', ['Z:/Music/Artist/One'], deferredMerge: new DeferredMerge());

        self::assertSame($force ? [100, 200] : [100], $stats->getUpdatedTitleIds());
        self::assertSame($force ? 2 : 1, $stats->getUpdated());
        self::assertSame(0, $stats->getUnchanged());
        self::assertSame($force ? [10, 20] : [10], $stats->changedRows()->fileIds());
        self::assertSame([], $stats->changedRows()->titleIds(), 'The album row held its values.');
    }

    #[DataProvider('passShapes')]
    public function testSharedFetchFailureLeavesBothConsumersIncomplete(bool $force): void
    {
        $service = $this->service(failed: true);
        $deferred = new DeferredMerge();
        $stats = $force
            ? $service->syncForce(deferredMerge: $deferred)
            : $service->syncChangedTitles('lidarr', ['Z:/Music/Artist/One'], deferredMerge: $deferred);

        self::assertCount(1, $this->requests);
        self::assertSame(1, $this->failures->count());
        self::assertSame($force ? [100, 200] : [100], $this->withdrawn);
        self::assertSame([], $this->albumIds);
        self::assertSame([], $this->fileWrites);
        self::assertSame([], $this->negativeProbes);
        self::assertSame([], $deferred->titleIds());
        self::assertSame(0, $stats->getFilesFetched());
    }

    public function testSuccessfulEmptyResponseKeepsTheNegativeProbeVerdict(): void
    {
        $service = $this->service(emptyResponse: true);
        $service->syncForce();

        self::assertCount(1, $this->requests);
        self::assertSame(0, $this->failures->count());
        self::assertSame([], $this->withdrawn);
        self::assertSame([100, 200], $this->negativeProbes);
        self::assertSame([], $this->fileWrites);
    }

    /**
     * Track files answered as a JSON object, as a proxy or an error page answers, are no list of
     * the artist's files. The walk counts a failed fetch, and no album is recorded as one Lidarr
     * holds no file for, where an empty list would.
     */
    public function testTrackFilesAnsweredAsAnObjectRecordNoNegativeVerdict(): void
    {
        foreach (['{}', '{"message":"Unauthorized"}'] as $body) {
            $this->negativeProbes = [];
            $this->service(body: $body)->syncForce();

            self::assertSame([], $this->negativeProbes, $body);
            self::assertGreaterThan(0, $this->failures->count(), $body);
        }
    }

    public function testAFailedSharedFetchIsRetriedByTheNextWalk(): void
    {
        $service = $this->service(failed: true);
        $service->syncForce();
        $service->syncChangedTitles('lidarr', ['Z:/Music/Artist/One']);

        self::assertCount(2, $this->requests);
        self::assertSame(2, $this->failures->count());
        self::assertSame([100, 200, 100], $this->withdrawn);
        self::assertSame([], $this->negativeProbes);
        self::assertSame([], $this->fileWrites);
    }

    public function testADeferredArtistDoesNotFetchWriteOrRecordNegatives(): void
    {
        $service = $this->service();
        $deferred = new DeferredMerge();
        $service->syncForce(skipTitleIds: [100, 200], deferredMerge: $deferred);

        self::assertSame([], $this->requests);
        self::assertSame([], $this->sourceReads);
        self::assertSame([], $this->writes);
        self::assertSame([], $this->negativeProbes);
        self::assertSame([], $deferred->titleIds());
    }

    public function testAnEmptyChangedTitleLedgerDoesNoRemoteWork(): void
    {
        $service = $this->service();
        $service->syncChangedTitles('lidarr', []);

        self::assertSame([], $this->requests);
        self::assertSame([], $this->sourceReads);
        self::assertSame([], $this->writes);
    }

    public function testTheNextWalkFetchesAgainInsteadOfKeepingTheArtistsPayload(): void
    {
        $service = $this->service();
        $service->syncForce(deferredMerge: new DeferredMerge());
        $service->syncForce(deferredMerge: new DeferredMerge());

        self::assertCount(2, $this->requests);
        self::assertSame([10, 20, 10, 20], array_column($this->fileWrites, 'id'));
        self::assertSame(1, $this->driftWarnings);
    }

    /**
     * A track file in another letter case than the stored one pins its album and gets its row
     * on Windows and on a Mac, through the artist's own titles. On Linux the two spellings are
     * two files, and the titles are still read once, since another Unicode form would match.
     */
    #[DataProvider('hosts')]
    public function testTrackFilesInAnotherLetterCaseMatchOnlyWhereNamesFold(HostPlatform $platform, bool $folds): void
    {
        $this->storedInOtherCase = true;
        $service = $this->service(platform: $platform);
        $stats = $service->syncForce(deferredMerge: new DeferredMerge());

        self::assertSame($folds ? [11, 12] : [], $this->albumIds);
        self::assertSame($folds ? [10, 20] : [], array_column($this->fileWrites, 'id'));
        self::assertSame($folds ? 2 : 0, $stats->getFilesMatched());
        self::assertSame([[100, 200]], $this->titlesRead, 'The file sync reuses the read of the artist titles.');
    }

    /** @return iterable<string, array{HostPlatform, bool}> */
    public static function hosts(): iterable
    {
        yield 'windows' => [HostPlatform::Windows, true];
        yield 'macos' => [HostPlatform::MacOs, true];
        yield 'linux' => [HostPlatform::Linux, false];
    }

    /** @return iterable<string, array{bool}> */
    public static function passShapes(): iterable
    {
        yield 'force' => [true];
        yield 'quick' => [false];
    }

    /** Builds one mapped artist with two albums and one excluded file. */
    private function service(bool $failed = false, bool $emptyResponse = false, ?HostPlatform $platform = null, ?string $body = null): ServarrSyncService
    {
        $this->failures = new ServarrFetchFailureTracker();
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function (string $message): void {
            if (str_starts_with($message, 'Unknown lidarr file field(s)')) {
                $this->driftWarnings++;
            }
        });
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(function (string $url, array $headers) use ($failed, $emptyResponse, $body): array {
            self::assertFalse($this->inTransaction);
            self::assertSame(['X-Api-Key: test-key'], $headers);
            $this->requests[] = $url;
            return [
                'ok' => !$failed, 'status' => $failed ? 503 : 200, 'error' => $failed ? 'unavailable' : null,
                'body' => $body ?? json_encode($emptyResponse || $failed ? [] : $this->payload(), JSON_THROW_ON_ERROR),
            ];
        });
        $trackFiles = new LidarrTrackFileClient($logger, $http, $this->failures);
        $files = new ServarrFilesClient($logger, $http, $this->failures);
        $meta = ServarrTypeMeta::forType('lidarr');
        self::assertNotNull($meta);
        $context = new ServarrContext($meta, 'Z:/Music/Artist', 'http://lidarr.test', 'test-key', 1, 'Lidarr', [
            ['remote' => '/remote/music', 'local' => 'Z:/Music'],
        ]);
        $contexts = self::createStub(ServarrContextProcessor::class);
        $contexts->method('create')->willReturn($context);
        $titles = [
            ['id' => 100, 'title_path' => 'Z:/Music/Artist/One'],
            ['id' => 200, 'title_path' => 'Z:/Music/Artist/Two'],
        ];
        $repository = self::createStub(MediaManagerSatelliteRepository::class);
        $repository->method('findAllTitles')->willReturn($titles);
        $repository->method('findTitlesNeedingSync')->willReturn([$titles[0]]);
        $repository->method('findTitlesAtPaths')->willReturn([$titles[0]]);
        $repository->method('findTitleIdAmongFilePaths')->willReturnCallback($this->findTitleId(...));
        $repository->method('findMediaFileIdAmongPaths')->willReturnCallback($this->findFileId(...));
        $repository->method('liveFilesOfTitles')->willReturnCallback($this->liveFilesOfTitles(...));
        $repository->method('holdsRetiredFileAmongPaths')->willReturn(Result::successWithBool(false));
        $repository->method('upsertMediaTags')->willReturnCallback(function (): Result {
            $this->recordWrite('tags');
            return Result::successWithInt(0);
        });
        $repository->method('refreshMediaTagTitleCounts')->willReturn(Result::successWithInt(0));
        $repository->method('findVolumeId')->willReturnCallback(static fn(int $titleId): int => $titleId);
        $repository->method('upsertVolume')->willReturnCallback(function (int $volumeId): bool {
            $this->recordWrite('volume:' . $volumeId);
            return false;
        });
        // Each album's track joins its title's entry through the file Lidarr links to it.
        $repository->method('trackEntryIdsByRemoteFileId')->willReturnCallback(static fn(int $titleId): array => ['5' => $titleId]);
        $repository->method('upsertTrack')->willReturnCallback(function (int $entryId): int {
            $this->recordWrite('track:' . $entryId);
            return 0;
        });
        $repository->method('upsertServarrCustomFormats')->willReturnCallback(function (int $connection, array $formats): void {
            self::assertSame([['id' => 95, 'name' => 'Lossless']], $formats);
            $this->recordWrite('formats');
        });
        $repository->method('upsertFile')->willReturnCallback($this->writeFile(...));
        $titleRepository = self::createStub(MediaManagerTitleRepository::class);
        $titleRepository->method('release')->willReturn(Result::successWithBool(false));
        $titleRepository->method('heldTitleIds')->willReturn(Result::successWithArray([]));
        $titleRepository->method('holdsTitle')->willReturn(Result::successWithBool(true));
        $titleRepository->method('markTitleSyncIncomplete')->willReturnCallback(function (int $id): Result {
            self::assertTrue($this->inTransaction);
            $this->withdrawn[] = $id;
            return Result::success();
        });
        $probes = self::createStub(MediaManagerTitleAbsenceRepository::class);
        $probes->method('forget')->willReturn(Result::success());
        $probes->method('recordUnmatched')->willReturnCallback($this->recordUnmatched(...));
        $bulk = self::createStub(ServarrBulkClient::class);
        $bulk->method('getAllItemsByPath')->willReturnCallback(function (): ServarrCatalog {
            $this->sourceReads[] = 'artists';
            return ServarrCatalog::fromItems(['/remote/music/Artist' => ['id' => 7, 'path' => '/remote/music/Artist', 'artistName' => 'Artist']]);
        });
        $tags = self::createStub(ServarrTagClient::class);
        $tags->method('getAllTags')->willReturnCallback(function (): array {
            $this->sourceReads[] = 'tags';
            return [];
        });
        $albums = self::createStub(LidarrAlbumClient::class);
        $albums->method('getAlbumsByIds')->willReturnCallback($this->getAlbums(...));
        $tracks = self::createStub(LidarrTrackClient::class);
        $tracks->method('getTracks')->willReturn([1 => ['id' => 1, 'mediumNumber' => 1, 'trackNumber' => '1', 'trackFileId' => 5]]);
        $transaction = self::createStub(MediaWriteTransaction::class);
        $transaction->method('run')->willReturnCallback(function (callable $operation): mixed {
            self::assertFalse($this->inTransaction);
            $this->transaction++;
            $this->inTransaction = true;
            try {
                return $operation();
            } finally {
                $this->inTransaction = false;
            }
        });
        $policy = self::createStub(ScanExclusionPolicyFactory::class);
        $policy->method('current')->willReturn(ScanExclusionPolicy::fromLists([], [], [], ['Z:/Music/*/excluded.flac']));
        $formats = self::createStub(ServarrCustomFormatClient::class);
        $formats->method('list')->willReturn(Result::successWithArray([]));
        $merge = $this->createMock(MetadataMergeService::class);
        $merge->expects(self::never())->method('mergeTitles');
        $resolver = new LidarrArtistResolver(
            self::recordingFolderRepository(),
            $repository,
            $trackFiles,
            $transaction,
            new ResultHandler($logger),
            $logger,
            self::createStub(LidarrAlbumClient::class),
        );
        return ServarrSyncGraph::service(
            $logger,
            $contexts,
            $bulk,
            self::createStub(ServarrItemClient::class),
            self::createStub(ServarrLookupClient::class),
            $tags,
            self::createStub(SonarrEpisodeClient::class),
            $albums,
            $tracks,
            $trackFiles,
            $files,
            $repository,
            $titleRepository,
            $probes,
            self::createStub(ServarrQualityProfileClient::class),
            $merge,
            $transaction,
            new ResultHandler($logger),
            $this->failures,
            $resolver,
            $policy,
            $formats,
            self::createStub(ServarrRootFolderRecorder::class),
            self::createStub(ServarrOwedPathSender::class),
            self::createStub(\App\MediaManager\MediaManagerOwedReads::class),
            self::createConfiguredStub(\App\Library\Identity\AbsoluteEpisodeLinks::class, ['linkTitle' => \App\Core\Models\Result::successWithArray([])]),
            self::createConfiguredStub(\App\MediaManager\SonarrFilePlacer::class, ['place' => \App\Core\Models\Result::successWithArray(['files' => [], 'entries' => []]), 'withAnotherFilesRecord' => \App\Core\Models\Result::successWithArray([])]),
            self::createConfiguredStub(\App\Connections\Servarr\Services\ServarrHistoryLookup::class, ['recentImports' => \App\Connections\Servarr\Models\ServarrHistoryImports::none()]),
            self::createStub(\App\Connections\Servarr\Resolution\ServarrTitlesElsewhere::class),
            $platform,
        );
    }

    /** @return list<array<string, mixed>> */
    private function payload(): array
    {
        $common = [
            'artistId' => 7, 'dateAdded' => '2026-09-01T12:00:00Z',
            'quality' => ['quality' => ['name' => 'FLAC']],
            'customFormats' => [['id' => 95, 'name' => 'Lossless']],
            'customFormatScore' => 120, 'qualityCutoffNotMet' => true, 'futureField' => 'inert',
        ];
        return [
            $common + ['id' => 1, 'albumId' => 11, 'path' => '/remote/music/Artist/One/track.flac'],
            $common + ['id' => 2, 'albumId' => 12, 'path' => '/remote/music/Artist/Two/track.flac'],
            $common + ['id' => 3, 'albumId' => 11, 'path' => '/remote/music/Artist/One/excluded.flac'],
        ];
    }

    /**
     * @param list<string> $paths
     * @return Result<int>
     */
    private function findTitleId(array $paths): Result
    {
        self::assertFalse($this->inTransaction);
        self::assertStringStartsWith('Z:/Music/Artist/', $paths[0]);
        if ($this->storedInOtherCase) {
            return Result::successWithInt(0);
        }
        return Result::successWithInt(str_contains($paths[0], '/One/') ? 100 : 200);
    }

    /**
     * @param list<string> $paths
     * @return Result<int>
     */
    private function findFileId(array $paths): Result
    {
        self::assertFalse($this->inTransaction);
        self::assertSame(1, count($paths));
        self::assertStringStartsWith('Z:/Music/Artist/', $paths[0]);
        self::assertStringNotContainsString('excluded', $paths[0]);
        if ($this->storedInOtherCase) {
            return Result::successWithInt(0);
        }
        return Result::successWithInt(str_contains($paths[0], '/One/') ? 10 : 20);
    }

    /**
     * The stored spellings of both albums' track files, whichever titles are asked for.
     *
     * @param list<int> $titleIds
     * @return Result<list<array{media_file_id: int, media_title_id: int, file_path: string}>>
     */
    private function liveFilesOfTitles(array $titleIds): Result
    {
        self::assertFalse($this->inTransaction);
        $this->titlesRead[] = $titleIds;
        return Result::successWithArray([
            ['media_file_id' => 10, 'media_title_id' => 100, 'file_path' => 'Z:/Music/Artist/one/TRACK.flac'],
            ['media_file_id' => 20, 'media_title_id' => 200, 'file_path' => 'Z:/Music/Artist/two/Track.flac'],
        ]);
    }

    /** @param array<string, mixed> $data */
    private function writeFile(int $id, int $connection, array $data): bool
    {
        $this->recordWrite('file:' . $id);
        $this->fileWrites[] = ['id' => $id, 'transaction' => $this->transaction, 'data' => $data];

        return $this->fileRowsChange;
    }

    /**
     * @param list<int> $ids
     * @return Result<null>
     */
    private function recordUnmatched(array $ids): Result
    {
        $this->negativeProbes = $ids;
        return Result::success();
    }

    /**
     * @param list<int> $ids
     * @return array<int, array<string, mixed>>
     */
    private function getAlbums(ServarrContext $context, array $ids): array
    {
        $this->albumIds = $ids;
        return [
            11 => ['id' => 11, 'title' => 'One', 'media' => [['mediumNumber' => 1]]],
            12 => ['id' => 12, 'title' => 'Two', 'media' => [['mediumNumber' => 1]]],
        ];
    }

    /** Records a write inside the active transaction. */
    private function recordWrite(string $label): void
    {
        self::assertTrue($this->inTransaction);
        $this->writes[] = [$label, $this->transaction];
    }

    /** An artist folder cache whose writes all succeed, for a walk that records its folders. */
    private static function recordingFolderRepository(): MediaManagerArtistFolderRepository
    {
        $ok = Result::successWithInt(0, 'test', LogLevel::Debug)->withCategory('test');
        $repository = self::createStub(MediaManagerArtistFolderRepository::class);
        $repository->method('recordArtistFolders')->willReturn($ok);
        $repository->method('recordNoArtist')->willReturn($ok);
        $repository->method('pruneOlderThan')->willReturn($ok);

        return $repository;
    }
}
