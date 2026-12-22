<?php

declare(strict_types=1);

namespace Tests\Integration\Contracts;

use App\Config\Model\MediaKind;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionTypeChangePurge;
use App\Connections\Registry\FolderWatchStatus;
use App\Connections\Registry\ScanRequests;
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
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Repositories\MediaManagerArtistFolderRepository;
use App\Connections\Servarr\Resolution\LidarrArtistResolver;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Services\ServarrRootFolderRecorder;
use App\Connections\Servarr\Services\ServarrSyncService;
use App\Connections\Servarr\Updates\ServarrOwedPathSender;
use App\Core\Cache\VersionedCache;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Http\HttpClient;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Exclusions\ScanExclusionPolicy;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Libraries\LibraryPathCache;
use App\Library\Merge\MetadataMergeService;
use App\Library\TitleNames\TitleNameRepository;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaManager\Repositories\MediaManagerTitleAbsenceRepository;
use App\MediaManager\Repositories\MediaManagerTitleRepository;
use App\MediaServer\FolderWatchStatusStore;
use App\MediaServer\MediaServerHeldFolders;
use App\MediaServer\MediaServerService;
use App\MediaServer\Notify\MediaServerNotifier;
use App\MediaServer\Repositories\MediaServerLibraryFillRepository;
use App\MediaServer\Repositories\MediaServerLibraryRepository;
use App\MediaServer\Repositories\MediaServerOwedReadRepository;
use App\MediaServer\Repositories\MediaServerSweepRepository;
use App\MediaServer\Repositories\MediaServerTargetRepository;
use App\MediaServer\Repositories\MediaServerTitleAbsenceRepository;
use App\MediaServer\Repositories\MediaServerUnmatchedSyncRepository;
use App\MediaServer\Sync\MediaServerAdapters;
use App\MediaServer\Sync\MediaServerLibrary;
use App\MediaServer\Sync\MediaServerLibraryFills;
use App\MediaServer\Sync\MediaServerOwedReads;
use App\MediaServer\Sync\MediaServerSync;
use App\MediaServer\Sync\MediaServerSyncPipeline;
use App\MediaServer\ValueObjects\MediaServerLibraryState;
use Tests\Support\Connections\ServarrSyncGraph;
use Tests\Support\Contracts\RecordedSyncDatabaseTest;
use Tests\Support\FakeMediaServerSyncAdapter;

/**
 * The scan rule itself: a plain scan that finds a new item fills it from every source before
 * it ends, and asks no source again about what that source already answered.
 *
 * Each source is driven through its plain scan entry point against a fake service and a
 * migrated database, and the test reads what the scan left in the tables. Lidarr is the case
 * where no tier but the track file probe can place an album, with too many artists unprobed
 * for the old capped sweep to run. A media server that has not scanned the file yet is the
 * case whose answer waits on the server, behind a record the answer ends. See
 * docs/LIBRARY_SCAN_CONTRACT.md.
 */
final class PlainScanFillsWhatItFindsTest extends RecordedSyncDatabaseTest
{
    private const int ARTISTS = 30;
    private const int OWNER = 30;
    private const string PLACED = '/music/Various/Album (2026)';
    private const string UNKNOWN = '/music/Nobody/Album (2026)';

    protected function setUp(): void
    {
        parent::setUp();

        self::assertTrue($this->db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        (new RuntimeSchema())->ensure($this->db);
        \Tests\Support\RuntimeOwedWorkViews::create($this->db);
    }

    public function testAPlainLidarrPassPlacesANewAlbumAndAnswersOneLidarrLacksInOneScan(): void
    {
        $service = $this->lidarrService();

        $service->syncChangedTitles('lidarr', [self::PLACED, self::UNKNOWN]);

        self::assertSame('30', $this->db->querySingle(
            'SELECT artist_remote_id FROM mediamanager_titles WHERE media_title_id = 1',
        ), 'The album no folder name or tag places is placed under its artist by the scan that found it.');
        self::assertSame(1, $this->db->querySingle(
            'SELECT count(*) FROM mediamanager_title_absences WHERE media_title_id = 2',
        ), 'The album no artist holds is answered as not in Lidarr by the same scan.');
        self::assertSame(0, $this->db->querySingle(
            "SELECT remote_artist_id FROM runtime.mediamanager_artist_folders WHERE folder_path = '/music/Nobody'",
        ), 'The answer is a negative row on the folder holding the album, so a later scan does not ask again.');
        self::assertSame([], array_values(array_filter(
            $this->requests,
            static fn(string $url): bool => str_contains($url, 'artistId=1&') || str_ends_with($url, 'trackfile?artistId=1'),
        )), 'An artist with a fresh probe is not asked again.');
    }

    public function testASecondPlainPassAsksNoArtistAgainForWhatTheFirstAnswered(): void
    {
        $service = $this->lidarrService();
        $service->syncChangedTitles('lidarr', [self::PLACED, self::UNKNOWN]);
        $this->requests = [];

        $service->syncChangedTitles('lidarr', [self::PLACED, self::UNKNOWN]);

        $trackFileReads = array_values(array_filter(
            $this->requests,
            static fn(string $url): bool => str_contains($url, '/trackfile?'),
        ));
        self::assertSame(['http://lidarr.fixture/api/v1/trackfile?artistId=30'], $trackFileReads);
    }

    /**
     * A new file a media server that neither watches its folders nor is asked to scan has not
     * listed leaves a record tied to its library's scan, which costs a plain scan nothing until
     * the server scans that library, and then the plain scan reads the title.
     */
    public function testAFileAMediaServerHasNotListedWaitsForItsLibrarysScanAndTheNextPlainScanReadsIt(): void
    {
        $this->seedTrackedFile(3, '/media/Movie (2026)/movie.mkv', 'Movie', 'movie');
        $this->execute("INSERT INTO connections (id, config_key, name, type) VALUES (4, 'plex_main', 'Plex', 'plex')");
        $plex = new Connection('plex_main', 'Plex', 'plex', true, 'plex.fixture', 32400, false, '', 'token', '', scanRequests: ScanRequests::Off);
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getEnabledConnections')->willReturnCallback(static fn(?string $type = null): array => $type === 'plex' ? [$plex] : []);
        $registry->method('buildConnectionBaseUrl')->willReturn('http://plex.fixture:32400');
        $paths = self::createStub(LibraryPathCache::class);
        $paths->method('getAll')->willReturn(\App\Core\Models\Result::successWithArray([['id' => 1, 'path' => '/media', 'media_type' => 'movie', 'title_depth' => 1, 'media_server_connection_ids' => [4]]]));
        $watch = self::createStub(FolderWatchStatusStore::class);
        $watch->method('statuses')->willReturn(['plex_main' => FolderWatchStatus::No]);
        $factory = new SqliteRunnerFactory();
        $pendingRepository = new MediaServerOwedReadRepository($this->main, $factory, $this->logger, new \App\Library\Owed\OwedWorkLedger($this->main, $this->logger, $factory));
        $misses = new MediaServerUnmatchedSyncRepository($this->main, $factory, $this->logger);
        $libraries = static fn(int $stamp): array => [new MediaServerLibrary('1', 'Movies', 'Plex/Movies', MediaKind::Movie, 'movie', ['/media'], [], new MediaServerLibraryState('1', 'u1', 'Movies', 'movie', $stamp, $stamp, $stamp))];
        $pipeline = new MediaServerSyncPipeline(
            $registry,
            new ConnectionRepository($this->main, $factory, $this->logger, self::createStub(ConnectionTypeChangePurge::class), self::createStub(\App\Connections\Registry\ConnectionDataClearRepository::class)),
            $paths,
            self::createStub(MediaServerLibraryRepository::class),
            new MediaServerSweepRepository($this->main, $factory, $this->logger),
            self::createStub(MediaServerTargetRepository::class),
            self::createStub(MetadataMergeService::class),
            new ResultHandler($this->logger),
            $this->logger,
            $misses,
            $pendingRepository,
            self::createStub(\App\Library\Identity\MusicTagIdentityRefiner::class),
            new \App\MediaServer\Repositories\MediaServerTagRepository($this->main, $factory, $this->logger),
            self::createStub(\App\MediaServer\MediaServerPause::class),
        );
        $reads = fn(FakeMediaServerSyncAdapter $adapter): MediaServerOwedReads => new MediaServerOwedReads(
            $pendingRepository,
            new \App\MediaServer\Sync\ReadableMediaServers($pendingRepository, $misses, $registry, $watch, new ResultHandler($this->logger)),
            $paths,
            new ResultHandler($this->logger),
            $this->logger,
            self::createStub(MediaServerNotifier::class),
            self::createStub(MediaServerHeldFolders::class),
            new MediaServerSync($pipeline, new MediaServerAdapters(['plex' => $adapter]), $this->logger),
            new MediaServerLibraryFills(new MediaServerLibraryFillRepository($this->main, $factory, $this->logger), self::createStub(\App\Library\Libraries\LibraryRepository::class), new ResultHandler($this->logger), $this->logger, self::createStub(\App\Connections\Registry\ConnectionRegistry::class)),
            new MediaServerTitleAbsenceRepository($this->main, $factory, $this->logger),
            new \App\MediaServer\Notify\ServerFolderReadWait(
                new \App\Connections\Registry\ConnectionRepository($this->main, $factory, $this->logger, self::createStub(\App\Connections\Registry\ConnectionTypeChangePurge::class), self::createStub(\App\Connections\Registry\ConnectionDataClearRepository::class)),
                new ResultHandler($this->logger),
            ),
            self::createStub(\App\MediaServer\Sync\RenamedSeriesEnds::class),
        );

        self::assertSame(1, $reads(new FakeMediaServerSyncAdapter($libraries(100)))->recordMisses([3], [MediaServerService::from('plex')], false));
        self::assertSame('1', $this->db->querySingle('SELECT remote_library_id FROM owed_media_server_reads'), 'The scan that found the file leaves a record tied to the library holding it.');

        $unscanned = new FakeMediaServerSyncAdapter($libraries(100));
        self::assertSame([], $reads($unscanned)->due(libraryScans: true)->titlePathsByConnection(MediaServerService::from('plex')), 'A library the server has not scanned since reads nothing.');
        self::assertSame(['listLibraries', 'libraryState'], $unscanned->calls);

        $scanned = new FakeMediaServerSyncAdapter($libraries(101));
        self::assertSame(['plex_main' => ['/media/Movie (2026)']], $reads($scanned)->due(libraryScans: true)->titlePathsByConnection(MediaServerService::from('plex')), 'Once the server has scanned it, the next plain scan reads the title.');

        $this->execute("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES (3, 4, 'plex', '9', '2026-11-15', '2026-11-15')");
        $listed = new FakeMediaServerSyncAdapter($libraries(102));
        $reads($listed)->due(libraryScans: true);
        self::assertSame(0, $this->db->querySingle('SELECT count(*) FROM owed_media_server_reads'), 'The listing is the answer, and it ends the record.');
        self::assertSame([], $listed->calls, 'An answered record costs no request.');
    }

    /**
     * The album's artist carries a Lidarr tag, and the plain scan that places the album also
     * counts it in that tag's title count, rather than leaving the count to the next force
     * sync. See F7, docs/LIBRARY_SCAN_CONTRACT.md.
     */
    public function testAPlainLidarrPassCountsTheNewAlbumsTagInTheSameScan(): void
    {
        $service = $this->lidarrService();

        $service->syncChangedTitles('lidarr', [self::PLACED, self::UNKNOWN]);

        self::assertSame(1, $this->db->querySingle(
            "SELECT title_count FROM mediamanager_tags WHERE connection_id = 1 AND remote_tag_id = '5'",
        ), "The tag the album's artist holds counts the album the same scan placed under it.");
    }

    private function lidarrService(): ServarrSyncService
    {
        $this->seedTrackedFile(1, self::PLACED . '/01 Track.flac', 'Album', 'album');
        $this->seedTrackedFile(2, self::UNKNOWN . '/01 Track.flac', 'Album', 'album');
        $this->execute("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'lidarr', 'Lidarr', 'lidarr')");
        // One artist was probed recently, so the cache is not cold, and every other artist
        // lacks a fresh probe.
        $this->execute(
            "INSERT INTO runtime.mediamanager_artist_folders (connection_id, folder_path, remote_artist_id, checked_at)
             VALUES (1, '/music/Artist 1', 1, datetime('now'))",
        );

        $http = $this->lidarrHttp();
        $factory = new SqliteRunnerFactory();
        $failures = new ServarrFetchFailureTracker();
        $resultHandler = new ResultHandler($this->logger);
        $repository = new MediaManagerSatelliteRepository(
            $this->main,
            $this->logger,
            $factory,
            self::createStub(VersionedCache::class),
            new MediaIdentityRepository($this->main, $this->logger, $factory),
            resultHandler: $resultHandler,
        );
        $transaction = new MediaWriteTransaction($this->main, $this->logger, $factory);
        $trackFiles = new LidarrTrackFileClient($this->logger, $http, $failures);
        $albums = new LidarrAlbumClient($this->logger, $http, $failures);
        $meta = ServarrTypeMeta::forType('lidarr');
        self::assertNotNull($meta);
        $contexts = self::createStub(ServarrContextProcessor::class);
        $contexts->method('create')->willReturnCallback(
            static fn(string $path): ServarrContext => new ServarrContext($meta, $path, 'http://lidarr.fixture', 'fixture-token', 1, 'Lidarr'),
        );
        $merge = self::createStub(MetadataMergeService::class);
        $merge->method('mergeTitles')->willReturn(Result::successWithInt(0));
        $policy = self::createStub(ScanExclusionPolicyFactory::class);
        $policy->method('current')->willReturn(ScanExclusionPolicy::fromLists([], [], [], []));
        $itemClient = new ServarrItemClient($this->logger, $http, $failures);

        return ServarrSyncGraph::service(
            $this->logger,
            $contexts,
            new ServarrBulkClient($this->logger, $http, $failures),
            $itemClient,
            new ServarrLookupClient($this->logger, $http, $failures, $itemClient),
            new ServarrTagClient($this->logger, $http, $failures),
            new SonarrEpisodeClient($this->logger, $http, $failures),
            $albums,
            new LidarrTrackClient($this->logger, $http, $failures),
            $trackFiles,
            new ServarrFilesClient($this->logger, $http, $failures),
            $repository,
            new MediaManagerTitleRepository($this->main, $this->logger, $factory, new TitleNameRepository($this->main, $this->logger, $factory)),
            new MediaManagerTitleAbsenceRepository($this->main, $this->logger, $factory),
            new ServarrQualityProfileClient($this->logger, $http, $failures),
            $merge,
            $transaction,
            $resultHandler,
            $failures,
            new LidarrArtistResolver(
                new MediaManagerArtistFolderRepository($this->main, $this->logger, $factory),
                $repository,
                $trackFiles,
                $transaction,
                $resultHandler,
                $this->logger,
                $albums,
            ),
            $policy,
            new ServarrCustomFormatClient($http, $this->logger),
            self::createStub(ServarrRootFolderRecorder::class),
            self::createStub(ServarrOwedPathSender::class),
            self::createStub(\App\MediaManager\MediaManagerOwedReads::class),
            self::createConfiguredStub(\App\Library\Identity\AbsoluteEpisodeLinks::class, ['linkTitle' => \App\Core\Models\Result::successWithArray([])]),
            self::createConfiguredStub(\App\MediaManager\SonarrFilePlacer::class, ['place' => \App\Core\Models\Result::successWithArray(['files' => [], 'entries' => []]), 'withAnotherFilesRecord' => \App\Core\Models\Result::successWithArray([])]),
            self::createConfiguredStub(\App\Connections\Servarr\Services\ServarrHistoryLookup::class, ['recentImports' => \App\Connections\Servarr\Models\ServarrHistoryImports::none()]),
            self::createStub(\App\Connections\Servarr\Resolution\ServarrTitlesElsewhere::class),
        );
    }

    /**
     * A Lidarr of thirty artists, each holding files in its own folder. The last also holds the
     * album in a folder named after no artist, and no artist holds the other album's folder.
     */
    private function lidarrHttp(): HttpClient
    {
        $answer = function (string $url): array {
            $this->requests[] = $url;
            $path = (string) parse_url($url, PHP_URL_PATH);
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $body = match (true) {
                str_ends_with($path, '/artist') => $this->artists(),
                str_ends_with($path, '/tag') => [['id' => 5, 'label' => 'favorite']],
                str_ends_with($path, '/trackfile') => $this->trackFiles((int) ($query['artistId'] ?? 0)),
                str_ends_with($path, '/album') && isset($query['albumIds']) => [[
                    'id' => 300, 'artistId' => self::OWNER, 'title' => 'Album',
                    'foreignAlbumId' => 'release-group-300', 'releaseDate' => '2026-01-01T00:00:00Z',
                ]],
                str_ends_with($path, '/track') => [[
                    'id' => 1, 'albumId' => 300, 'artistId' => self::OWNER, 'trackFileId' => 3000,
                    'mediumNumber' => 1, 'trackNumber' => '1', 'title' => 'Track',
                ]],
                default => [],
            };
            $json = json_encode($body, JSON_THROW_ON_ERROR);

            return ['ok' => true, 'status' => 200, 'body' => $json, 'error' => null, 'errno' => CURLE_OK, 'content_type' => 'application/json', 'headers' => []];
        };
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback($answer);
        $http->method('request')->willReturnCallback(static fn(string $method, string $url): array => $answer($url));
        $http->method('getConcurrent')->willReturnCallback(static fn(array $urls): array => array_map(static fn(mixed $url): array => $answer(Cast::toString($url)), $urls));
        $http->method('getToStream')->willReturnCallback(static function (string $url, $sink) use ($answer): array {
            self::assertIsResource($sink);
            $result = $answer($url);
            fwrite($sink, $result['body']);
            $result['body'] = '';

            return $result;
        });

        return $http;
    }

    /** @return list<array<string, mixed>> */
    private function artists(): array
    {
        $artists = [];
        for ($id = 1; $id <= self::ARTISTS; $id++) {
            $artists[] = [
                'id' => $id, 'artistName' => 'Artist ' . $id, 'path' => '/music/Artist ' . $id,
                'foreignArtistId' => 'artist-mbid-' . $id, 'statistics' => ['trackFileCount' => 1],
                'tags' => $id === self::OWNER ? [5] : [],
            ];
        }

        return $artists;
    }

    /** @return list<array<string, mixed>> */
    private function trackFiles(int $artistId): array
    {
        $files = [[
            'id' => $artistId * 100, 'artistId' => $artistId, 'albumId' => $artistId * 10,
            'path' => '/music/Artist ' . $artistId . '/Own Album/01.flac', 'quality' => ['quality' => ['name' => 'FLAC']],
        ]];
        if ($artistId === self::OWNER) {
            $files[] = [
                'id' => 3000, 'artistId' => self::OWNER, 'albumId' => 300,
                'path' => self::PLACED . '/01 Track.flac', 'quality' => ['quality' => ['name' => 'FLAC']],
            ];
        }

        return $files;
    }
}
