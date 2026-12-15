<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Connections\Jellyfin\Cover\JellyfinFamilyArtworkClient;
use App\Connections\Jellyfin\Cover\JellyfinFamilyArtworkSource;
use App\Connections\Plex\Cover\PlexArtworkClient;
use App\Connections\Plex\Cover\PlexArtworkSource;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Servarr\Cover\ServarrArtworkSource;
use App\Connections\Servarr\Cover\ServarrCoverClient;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\ImageCache\ArtworkCacheStore;
use App\ImageCache\PosterFetchLane;
use App\Library\Artwork\ArtworkSourceRepository;
use App\Library\Artwork\CachedTitleArtwork;
use App\Library\Artwork\TitleSourceOrder;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Library\MetadataChoices\MetadataChoiceResolver;
use App\Library\MetadataChoices\TitleMetadataChoiceRepository;
use App\Library\Models\ArtworkFlags;
use App\MediaManager\MediaManagerArtworkSources;
use App\MediaServer\MediaServerArtworkSources;
use App\MediaServer\Repositories\MediaServerSweepRepository;
use App\MetadataProvider\MetadataProviderArtworkRegistry;
use App\Web\Controllers\MediaArtworkController;
use App\Web\Http\Request;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Artwork\TinyImages;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The same-origin artwork proxy. The security guarantee is that the browser only
 * ever hits `/media/{id}/artwork?type=…` and the controller decides everything
 * server-side: it rejects a malformed request before touching disk or upstreams,
 * serves a fresh disk-cache hit without re-fetching, treats an expired cache entry
 * as a miss, and 404s when no configured source resolves.
 *
 * The two artwork repositories and the cover clients are `final`, so this drives the
 * real `ArtworkSourceRepository`/`ConnectionRepository` against an in-memory SQLite
 * (empty source tables to nothing resolves) and builds the real cover clients over a
 * mocked HttpClient. `Config` points the on-disk cache at a temp directory.
 */
#[AllowMockObjectsWithoutExpectations]
final class MediaArtworkControllerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private SqliteConnection $db;
    private ConnectionRegistry&MockObject $connectionRegistry;
    private AppSettingsRepository&MockObject $appSettings;
    private Config&Stub $config;
    private HttpClient&MockObject $httpClient;
    private string $dataDir;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        // Minimal shapes for the two winning-row lookups; left empty so both resolve
        // to null (the "no source" path) without a prepare failure.
        $this->db->exec('CREATE TABLE mediamanager_titles (media_title_id INTEGER, remote_id TEXT, artist_remote_id TEXT, connection_id INTEGER, artwork_flags INTEGER)');
        $this->db->exec('CREATE TABLE media_titles (id INTEGER, kind TEXT)');
        $this->db->exec('CREATE TABLE mediaserver_titles (media_title_id INTEGER, remote_id TEXT, connection_id INTEGER, service TEXT, remote_library_id TEXT, library_type TEXT, id INTEGER, artwork_flags INTEGER, artist_remote_id TEXT, remote_updated_at TEXT, matched_another_work INTEGER NOT NULL DEFAULT 0)');
        $this->db->exec('CREATE TABLE connections (id INTEGER, config_key TEXT, type TEXT, deleted_at TEXT, enabled INTEGER NOT NULL DEFAULT 1)');

        $this->connectionRegistry = $this->createMock(ConnectionRegistry::class);
        $this->appSettings = $this->createMock(AppSettingsRepository::class);
        $this->config = self::createStub(Config::class);
        $this->httpClient = $this->createMock(HttpClient::class);

        $this->dataDir = $this->createTemporaryDirectory('artwork');
        $this->config->method('getDataDir')->willReturn($this->dataDir);
        $this->config->method('getDbDir')->willReturn($this->dataDir);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * The artwork cache's key prefix, read from the LIVE constant.
     *
     * These paths used to hardcode `v2_`. Bumping SOURCE_POLICY_VERSION. Which is the
     * correct thing to do whenever the source list changes. Then made every
     * "serves a cache hit without consulting any source" test miss the cache and fall
     * through to the real fetch path, which is a confusing way to be told the fixture is
     * stale. Deriving it means a future bump needs no test edit.
     */
    private static function cachePrefix(): string
    {
        return 'v' . CachedTitleArtwork::SOURCE_POLICY_VERSION . '_';
    }

    private function controller(): MediaArtworkController
    {
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $factory = new SqliteRunnerFactory();
        $logger = self::createStub(LoggerInterface::class);
        $order = new TitleSourceOrder(
            new MetadataSourcePrecedence($this->appSettings, new ResultHandler($logger)),
            new MetadataChoiceResolver(new TitleMetadataChoiceRepository($mainDatabase, $logger, $factory), $this->config, new \App\Library\MetadataChoices\LibraryPathChoices(\Tests\Support\Config\FixedLibraryRegistry::of([]))),
            new ResultHandler($logger),
        );

        return new MediaArtworkController(new CachedTitleArtwork(
            $logger,
            new \App\Library\Artwork\TitleArtworkResolver(
                $logger,
                $this->connectionRegistry,
                new ConnectionRepository($mainDatabase, $factory, $logger, new MediaServerSweepRepository($mainDatabase, $factory, $logger), new \App\Connections\Registry\ConnectionDataClearRepository($mainDatabase, $logger, $factory)),
                new MediaManagerArtworkSources(array_fill_keys(
                    ['radarr', 'sonarr', 'lidarr'],
                    new ServarrArtworkSource(new ServarrCoverClient($this->httpClient)),
                )),
                new MediaServerArtworkSources([
                    'plex' => new PlexArtworkSource(new PlexArtworkClient($this->httpClient, new \Tests\Support\Logging\SpyLogger())),
                    ...array_fill_keys(['jellyfin', 'emby'], new JellyfinFamilyArtworkSource(new JellyfinFamilyArtworkClient($this->httpClient, new \Tests\Support\Logging\SpyLogger()))),
                ]),
                new MetadataProviderArtworkRegistry([]),
                $sources = new ArtworkSourceRepository($mainDatabase, $factory, $logger),
                $providers = new \App\Library\Artwork\ProviderArtworkSources($sources, $this->connectionRegistry, $order),
                $order,
                new \App\Library\Artwork\TitleArtworkFactsReader($sources, $providers, $order),
                new ResultHandler($logger),
                new \App\Library\Artwork\FolderCoverReader(self::createStub(\App\Core\Process\CommandRunner::class), \Tests\Support\ToolPaths::offPath(), new ResultHandler($logger), $logger, \Tests\Support\Files\ProbeGuardFactory::probesEverything(), \Tests\Support\ToolAvailabilityFactory::configured()),
            ),
            new ArtworkCacheStore($this->config, $logger),
        ), new PosterFetchLane($this->dataDir . '/poster-fetch.lock'));
    }

    private function request(string $id, string $type = 'poster'): Request
    {
        return new Request('GET', '/media/' . $id . '/artwork', ['type' => $type], [], [], ['id' => $id]);
    }

    /** Seed the on-disk cache in the controller's own `contentType\nbody` format. */
    private function seedCache(int $id, string $type, string $contentType, string $body): string
    {
        $dir = $this->dataDir . '/cache/artwork';
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        $path = $dir . '/' . self::cachePrefix() . $id . '_' . $type . '.cache';
        file_put_contents($path, $contentType . "\n" . $body);
        return $path;
    }

    // request validation

    public function testRejectsANonPositiveMediaTitleId(): void
    {
        $response = $this->controller()->proxy($this->request('0'));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('Invalid artwork request.', $response->getBody());
    }

    public function testRejectsAnUnknownArtType(): void
    {
        $response = $this->controller()->proxy($this->request('5', 'screenshot'));

        self::assertSame(400, $response->getStatusCode());
    }

    // disk cache

    public function testServesAFreshCacheHitWithoutConsultingAnySource(): void
    {
        $this->seedCache(5, 'poster', 'image/png', 'PNGDATA');
        $this->appSettings->method('getByKey')->willReturn(Result::databaseFailure('no settings'));
        $this->httpClient->expects(self::never())->method('get');

        $response = $this->controller()->proxy($this->request('5', 'poster'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('PNGDATA', $response->getBody());
        self::assertSame('image/png', $response->getHeaders()['Content-Type'] ?? null);
    }

    /** An expired image is served at once, and once the page has it the sources are asked, which hold none. */
    public function testAnExpiredImageIsServedAndAskedAboutAfter(): void
    {
        $path = $this->seedCache(5, 'poster', 'image/png', 'STALE');
        touch($path, time() - SettingsRegistry::MEDIA_ARTWORK_ASK_AGAIN_SECONDS - 100);
        $this->appSettings->method('getByKey')->willReturn(Result::databaseFailure('no settings'));

        $response = $this->controller()->proxy($this->request('5', 'poster'));
        self::assertSame([200, 'STALE'], [$response->getStatusCode(), $response->getBody()]);
        self::assertCount(1, $response->afterSendWork());
        ($response->afterSendWork()[0])();

        self::assertSame(404, $this->controller()->proxy($this->request('5', 'poster'))->getStatusCode());
    }

    /** An address with a version is kept for a day, and any other is asked for at every look. */
    public function testABrowserAsksAgainForAnAddressWithNoVersion(): void
    {
        $this->appSettings->method('getByKey')->willReturn(Result::databaseFailure('no settings'));
        $this->seedCache(5, 'poster', 'image/png', 'PNGDATA');
        $versioned = $this->controller()->proxy(new Request('GET', '/media/5/artwork', ['type' => 'poster', 'v' => '7'], [], [], ['id' => '5']));
        $plain = $this->controller()->proxy($this->request('5', 'poster'));
        $tag = $plain->getHeaders()['ETag'] ?? '';
        $same = $this->controller()->proxy(new Request('GET', '/media/5/artwork', ['type' => 'poster'], ['If-None-Match' => $tag], [], ['id' => '5']));

        self::assertSame(['public, max-age=86400', 'public, no-cache'], [$versioned->getHeaders()['Cache-Control'] ?? '', $plain->getHeaders()['Cache-Control'] ?? '']);
        self::assertSame([304, '', $tag], [$same->getStatusCode(), $same->getBody(), $same->getHeaders()['ETag'] ?? '']);
    }

    /** A card's poster to fetch answers 503 while another request fetches one, and a held one is served. */
    public function testACardsPosterIsFetchedOneAtATime(): void
    {
        $this->appSettings->method('getByKey')->willReturn(Result::databaseFailure('no settings'));
        $lane = new PosterFetchLane($this->dataDir . '/poster-fetch.lock');
        $taken = $lane->take();
        $this->seedCache(6, 'poster', 'image/png', 'PNGDATA');
        $request = static fn(string $id): Request => new Request('GET', '/media/' . $id . '/artwork', ['type' => 'poster', 'lane' => '1'], [], [], ['id' => $id]);

        self::assertSame(503, $this->controller()->proxy($request('5'))->getStatusCode());
        self::assertSame(200, $this->controller()->proxy($request('6'))->getStatusCode());
        self::assertIsResource($taken);
        $lane->leave($taken);
        self::assertSame(404, $this->controller()->proxy($request('5'))->getStatusCode());
    }

    /**
     * The detail panel's picture waits for the same lane a card's does, so a slow source never
     * holds both workers, and the panel asks again on a 503.
     */
    public function testThePanelsPictureIsFetchedOneAtATimeToo(): void
    {
        $this->appSettings->method('getByKey')->willReturn(Result::databaseFailure('no settings'));
        $lane = new PosterFetchLane($this->dataDir . '/poster-fetch.lock');
        $taken = $lane->take();
        self::assertIsResource($taken);

        foreach (['poster', 'fanart'] as $type) {
            self::assertSame(503, $this->controller()->proxy($this->request('5', $type))->getStatusCode(), $type);
        }
        $lane->leave($taken);
        self::assertSame(404, $this->controller()->proxy($this->request('5'))->getStatusCode());
    }

    public function testReturnsNotFoundWhenNoConfiguredSourceResolves(): void
    {
        // Cache miss + empty source tables to both fetchers yield null to 404.
        $this->appSettings->method('getByKey')->willReturn(Result::databaseFailure('no settings'));

        $response = $this->controller()->proxy($this->request('5', 'fanart'));

        self::assertSame(404, $response->getStatusCode());
        self::assertStringContainsString('Artwork not found.', $response->getBody());
    }

    public function testKnownAbsentArtworkSkipsEveryUpstreamRequestAndRecordsAMiss(): void
    {
        $this->db->exec("INSERT INTO media_titles (id, kind) VALUES (5, 'movie')");
        $this->db->exec('INSERT INTO mediamanager_titles (media_title_id, remote_id, connection_id, artwork_flags) VALUES (5, 50, 1, 0)');
        $this->db->exec("INSERT INTO mediaserver_titles (id, media_title_id, remote_id, connection_id, service, remote_library_id, library_type, artwork_flags) VALUES (1, 5, '500', 2, 'plex', '1', 'movie', 0)");
        $this->appSettings->method('getByKey')->willReturn(Result::databaseFailure('no settings'));
        $this->httpClient->expects(self::never())->method('get');

        $response = $this->controller()->proxy($this->request('5', 'poster'));

        self::assertSame(404, $response->getStatusCode());
        self::assertFileExists($this->missPath(5, 'poster'));
    }

    public function testUnknownArtworkFlagsStillAttemptTheUpstreamFetch(): void
    {
        $this->db->exec("INSERT INTO media_titles (id, kind) VALUES (5, 'movie')");
        $this->db->exec('INSERT INTO connections (id, config_key, type) VALUES (1, \'radarr_main\', \'radarr\')');
        $this->db->exec('INSERT INTO mediamanager_titles (media_title_id, remote_id, connection_id, artwork_flags) VALUES (5, 50, 1, NULL)');
        $connection = new Connection('radarr_main', 'Radarr', 'radarr', true, 'radarr.test', 7878, false, '', '', '');
        $this->connectionRegistry->expects(self::atLeastOnce())->method('getConnection')->with('radarr_main')->willReturn($connection);
        $this->connectionRegistry->expects(self::atLeastOnce())->method('buildConnectionBaseUrl')->with($connection)->willReturn('http://radarr.test:7878');
        $this->appSettings->method('getByKey')->willReturn(Result::databaseFailure('no settings'));
        $this->httpClient->expects(self::atLeastOnce())->method('get')->willReturn([
            'ok' => false,
            'status' => 404,
            'body' => '',
            'error' => null,
            'content_type' => 'text/plain',
        ]);

        $response = $this->controller()->proxy($this->request('5', 'poster'));

        self::assertSame(404, $response->getStatusCode());
    }

    public function testLidarrFanartChecksTheArtistSpecificFlag(): void
    {
        $this->db->exec("INSERT INTO media_titles (id, kind) VALUES (5, 'album')");
        $this->db->exec('INSERT INTO mediamanager_titles (media_title_id, remote_id, artist_remote_id, connection_id, artwork_flags) VALUES (5, 50, 60, 1, ' . ArtworkFlags::FANART . ')');
        $this->appSettings->method('getByKey')->willReturn(Result::databaseFailure('no settings'));
        $this->httpClient->expects(self::never())->method('get');

        $response = $this->controller()->proxy($this->request('5', 'fanart'));

        self::assertSame(404, $response->getStatusCode());
    }

    // negative cache

    /**
     * Reaching a 404 costs ~25 upstream requests (ServarrCoverClient walks 2 filename
     * candidates × 6 path variants × 2 API-key placements, then Plex is tried). Not
     * recording that made every page load repeat all of them for the same title.
     */
    public function testA404RecordsTheMissOnDisk(): void
    {
        $this->appSettings->method('getByKey')->willReturn(Result::databaseFailure('no settings'));

        $this->controller()->proxy($this->request('5', 'poster'));

        self::assertFileExists($this->missPath(5, 'poster'));
    }

    public function testACachedMissAnswers404WithoutConsultingAnySource(): void
    {
        $this->seedMiss(5, 'poster');
        // A miss is compared with what the title would come from now, which reads the source
        // order, and no source is asked.
        $this->appSettings->method('getByKey')->willReturn(Result::databaseFailure('no settings'));
        $this->httpClient->expects(self::never())->method('get');

        $response = $this->controller()->proxy($this->request('5', 'poster'));

        self::assertSame(404, $response->getStatusCode());
    }

    /**
     * Without a Cache-Control the browser re-requests a known-absent image on every
     * render. And the library backdrop cycler re-points its <img> every 8 seconds, so
     * an idle page kept generating traffic for artwork that does not exist.
     *
     * An address without a version stays the same when the artwork arrives, so a browser keeps
     * its 404 only for a minute. Kept for the six hours the server remembers a miss, it hid a
     * poster that Get Latest had brought, because Get Latest clears the server's record and
     * cannot clear the browser's.
     */
    public function testTheNotFoundResponseOfAnAddressWithNoVersionIsKeptByTheBrowserForAMinute(): void
    {
        $this->seedMiss(5, 'poster');
        $this->appSettings->method('getByKey')->willReturn(Result::databaseFailure('no settings'));

        $response = $this->controller()->proxy($this->request('5', 'poster'));

        self::assertSame(60, SettingsRegistry::MEDIA_ARTWORK_MISS_BROWSER_SECONDS);
        self::assertSame(
            'public, max-age=' . SettingsRegistry::MEDIA_ARTWORK_MISS_BROWSER_SECONDS,
            $response->getHeaders()['Cache-Control'] ?? null,
        );
    }

    /** An address that names a recorded miss changes when the miss ends, so a browser keeps its 404 as long as the server does. */
    public function testTheNotFoundResponseOfAnAddressThatNamesTheMissIsKeptAsLongAsTheMiss(): void
    {
        $this->seedMiss(5, 'poster');
        $this->appSettings->method('getByKey')->willReturn(Result::databaseFailure('no settings'));
        $versioned = new Request(method: 'GET', path: '/media/5/artwork', routeParams: ['id' => '5'], query: ['type' => 'poster', 'v' => 'n1']);

        self::assertSame(
            'public, max-age=' . SettingsRegistry::MEDIA_ARTWORK_MISS_CACHE_TTL_SECONDS,
            $this->controller()->proxy($versioned)->getHeaders()['Cache-Control'] ?? null,
        );
    }

    /**
     * A card asks without a version while its source is still to be asked, so its 404 is kept by no
     * browser, and one naming a recorded miss is kept as any other.
     */
    public function testACardsUnversionedNotFoundIsNotKept(): void
    {
        $this->seedMiss(5, 'poster');
        $this->appSettings->method('getByKey')->willReturn(Result::databaseFailure('no settings'));
        $card = new Request(method: 'GET', path: '/media/5/artwork', routeParams: ['id' => '5'], query: ['type' => 'poster', 'lane' => '1']);
        $versioned = new Request(method: 'GET', path: '/media/5/artwork', routeParams: ['id' => '5'], query: ['type' => 'poster', 'lane' => '1', 'v' => 'n1']);

        self::assertSame('no-store', $this->controller()->proxy($card)->getHeaders()['Cache-Control'] ?? null);
        self::assertSame('public, max-age=' . SettingsRegistry::MEDIA_ARTWORK_MISS_CACHE_TTL_SECONDS, $this->controller()->proxy($versioned)->getHeaders()['Cache-Control'] ?? null);
    }

    /**
     * The miss TTL is deliberately short so artwork added upstream is picked up the
     * same day rather than staying invisible for the hit TTL's full week.
     */
    public function testAnExpiredMissIsRetriedUpstream(): void
    {
        $path = $this->seedMiss(5, 'poster');
        touch($path, time() - SettingsRegistry::MEDIA_ARTWORK_MISS_CACHE_TTL_SECONDS - 100);
        // Consulted again to the short-circuit did not apply.
        $this->appSettings->expects(self::atLeastOnce())->method('getByKey')
            ->willReturn(Result::databaseFailure('no settings'));

        $response = $this->controller()->proxy($this->request('5', 'poster'));

        self::assertSame(404, $response->getStatusCode());
    }

    /** A real image outranks a miss recorded for the same key before it existed. */
    public function testAnImageCacheHitWinsOverAStaleMissForTheSameKey(): void
    {
        $this->seedCache(5, 'poster', 'image/png', 'PNGDATA');
        $this->seedMiss(5, 'poster');
        $this->appSettings->method('getByKey')->willReturn(Result::databaseFailure('no settings'));
        $this->httpClient->expects(self::never())->method('get');

        $response = $this->controller()->proxy($this->request('5', 'poster'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('PNGDATA', $response->getBody());
    }

    private function missPath(int $id, string $type): string
    {
        return $this->dataDir . '/cache/artwork/' . self::cachePrefix() . $id . '_' . $type . '.miss';
    }

    /** Seed a recorded miss. An empty file whose mtime is the whole payload. */
    private function seedMiss(int $id, string $type): string
    {
        $path = $this->missPath($id, $type);
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, '');
        return $path;
    }

    /** @return array<string, array{string, string, string, string}> */
    public static function upstreamArtwork(): array
    {
        return [
            'servarr poster' => ['radarr', 'poster', '/api/v3/MediaCover/50/poster-500.jpg', 'image/png'],
            'plex banner' => ['plex', 'banner', '/library/metadata/500/banner', 'image/webp'],
            'jellyfin backdrop' => ['jellyfin', 'fanart', '/Items/500/Images/Backdrop?maxWidth=1280&quality=90', 'image/jpeg'],
            'emby poster' => ['emby', 'poster', '/Items/500/Images/Primary?maxWidth=500&quality=90', 'image/png'],
        ];
    }

    /** Fetching artwork stores the image before another request reads it from disk. */
    #[DataProvider('upstreamArtwork')]
    public function testAnUpstreamImageIsServedAndCached(string $service, string $type, string $route, string $contentType): void
    {
        $this->db->exec("INSERT INTO media_titles VALUES (5, 'movie')");
        $this->db->exec("INSERT INTO connections (id, config_key, type, deleted_at) VALUES (1, 'selected', '" . $service . "', NULL)");
        if ($service === 'radarr') {
            $this->db->exec('INSERT INTO mediamanager_titles VALUES (5, 50, NULL, 1, 7)');
        } else {
            $this->db->exec("INSERT INTO mediaserver_titles (media_title_id, remote_id, connection_id, service, remote_library_id, library_type, id, artwork_flags, artist_remote_id) VALUES (5, '500', 1, '" . $service . "', '1', 'movie', 1, 7, NULL)");
        }
        $this->appSettings->method('getByKey')->willReturn(Result::successWithArray(['value' => [$service === 'radarr' ? 'servarr' : $service]]));
        $connection = new Connection('selected', 'Selected', $service, true, '', 0, false, '', 'key', '');
        $this->connectionRegistry->method('getConnection')->willReturn($connection);
        $this->connectionRegistry->method('buildConnectionBaseUrl')->willReturn('https://selected.test/base/');
        $calls = [];
        $this->httpClient->method('get')->willReturnCallback(static function (string $url, array $headers) use (&$calls, $contentType): array {
            $calls[] = [$url, $headers];
            return ['ok' => true, 'status' => 200, 'body' => TinyImages::of($contentType), 'content_type' => $contentType, 'error' => null];
        });
        $controller = $this->controller();
        $first = $controller->proxy($this->request('5', $type));
        $second = $controller->proxy($this->request('5', $type));
        $expectedHeaders = match ($service) {
            'plex' => ['Accept: image/*', 'X-Plex-Token: key'],
            'jellyfin', 'emby' => ['Accept: image/*', 'Authorization: MediaBrowser Token="key"', 'X-Emby-Token: key'],
            default => ['Accept: image/*', 'X-Api-Key: key'],
        };

        self::assertSame([
            200, ['Content-Type' => $contentType, 'ETag' => '"' . substr(sha1(TinyImages::of($contentType)), 0, 20) . '"', 'Cache-Control' => 'public, no-cache'], TinyImages::of($contentType),
            200, ['Content-Type' => $contentType, 'ETag' => '"' . substr(sha1(TinyImages::of($contentType)), 0, 20) . '"', 'Cache-Control' => 'public, no-cache'], TinyImages::of($contentType),
            [['https://selected.test/base' . $route, $expectedHeaders]],
        ], [$first->getStatusCode(), $first->getHeaders(), $first->getBody(), $second->getStatusCode(), $second->getHeaders(), $second->getBody(), $calls]);
    }

    /**
     * A page of cards asks in the lane, as the panel does. One request fetches a poster at a time,
     * another is told to come back, and a poster the cache holds is served without the lane.
     */
    public function testACardsPosterIsFetchedByOneRequestAtATime(): void
    {
        $this->appSettings->method('getByKey')->willReturn(Result::databaseFailure('no settings'));
        $lane = new PosterFetchLane($this->dataDir . '/poster-fetch.lock');
        $held = $lane->take();
        self::assertIsResource($held);
        $request = new Request('GET', '/media/5/artwork', ['type' => 'poster', 'lane' => '1'], [], [], ['id' => '5']);

        $busy = $this->controller()->proxy($request);
        self::assertSame([503, '1', 'no-store'], [$busy->getStatusCode(), $busy->getHeaders()['Retry-After'] ?? null, $busy->getHeaders()['Cache-Control'] ?? null]);
        self::assertSame(503, $this->controller()->proxy($this->request('5', 'poster'))->getStatusCode(), 'The panel waits for the lane too.');

        $this->seedCache(5, 'poster', 'image/png', 'HELD');
        self::assertSame('HELD', $this->controller()->proxy($request)->getBody());

        $lane->leave($held);
        $free = $lane->take();
        self::assertIsResource($free);
        $lane->leave($free);
    }

    /** An empty cached MIME type uses the JPEG response default. */
    public function testCachedImageWithoutAMimeTypeUsesJpeg(): void
    {
        $this->seedCache(5, 'poster', '', 'cached image');
        $this->appSettings->method('getByKey')->willReturn(Result::databaseFailure('no settings'));
        $response = $this->controller()->proxy($this->request('5'));

        self::assertSame(
            [200, ['Content-Type' => 'image/jpeg', 'ETag' => '"' . substr(sha1('cached image'), 0, 20) . '"', 'Cache-Control' => 'public, no-cache'], 'cached image'],
            [$response->getStatusCode(), $response->getHeaders(), $response->getBody()],
        );
    }
}
