<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Connections\Jellyfin\Cover\JellyfinFamilyCastPhotoSource;
use App\Connections\Plex\Cover\PlexCastPhotoSource;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Tmdb\TmdbArtwork;
use App\Connections\Tmdb\TmdbModule;
use App\Connections\Tvdb\TvdbArtwork;
use App\Connections\Tvdb\TvdbModule;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use App\ImageCache\ArtworkCacheStore;
use App\ImageCache\CoverImage;
use App\ImageCache\PosterFetchLane;
use App\MediaServer\MediaServerCastPhotoSources;
use App\MetadataProvider\MetadataProviderArtworkRegistry;
use App\MetadataProvider\MetadataProviderImageKeys;
use App\Web\Controllers\PersonPhotoController;
use App\Web\Http\Request;
use App\Web\Repositories\PersonPhotoRepository;
use DI\Container;

use function DI\factory;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Artwork\TinyImages;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Exercises the photo route over real SQLite reads and a real disk cache. */
final class PersonPhotoControllerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private SqliteConnection $db;
    private HttpClient&MockObject $http;
    private Container $container;
    private string $directory;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec('CREATE TABLE people (id INTEGER PRIMARY KEY, photo_url TEXT)');
        $this->db->exec('CREATE TABLE media_title_people (id INTEGER PRIMARY KEY, media_title_id INTEGER, person_id INTEGER, updated_at TEXT, provider_connection_id INTEGER, provider_photo_path TEXT)');
        $this->db->exec('CREATE TABLE mediaserver_titles (media_title_id INTEGER, connection_id INTEGER, service TEXT)');
        $this->db->exec('CREATE TABLE connections (id INTEGER PRIMARY KEY, config_key TEXT, type TEXT, deleted_at TEXT, enabled INTEGER NOT NULL DEFAULT 1)');
        $config = self::createStub(Config::class);
        $this->directory = $directory = $this->createTemporaryDirectory('person-photo');
        $config->method('getDataDir')->willReturn($directory);
        $mainDb = self::createStub(MainDatabase::class);
        $mainDb->method('getDb')->willReturn($this->db);
        $this->http = $this->createMock(HttpClient::class);
        $this->container = new Container([
            PosterFetchLane::class => new PosterFetchLane($directory . '/poster-fetch.lock'),
            Config::class => $config,
            MainDatabase::class => $mainDb,
            LoggerInterface::class => self::createStub(LoggerInterface::class),
            ConnectionRegistry::class => self::createStub(ConnectionRegistry::class),
            HttpClient::class => $this->http,
            MetadataProviderArtworkRegistry::class => new MetadataProviderArtworkRegistry([]),
            MediaServerCastPhotoSources::class => factory(static function (Container $container): MediaServerCastPhotoSources {
                $plex = $container->get(PlexCastPhotoSource::class);
                self::assertInstanceOf(PlexCastPhotoSource::class, $plex);
                return new MediaServerCastPhotoSources(['plex' => $plex]);
            }),
        ]);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** @phpstan-impure */
    private function controller(): PersonPhotoController
    {
        $controller = $this->container->make(PersonPhotoController::class);
        self::assertInstanceOf(PersonPhotoController::class, $controller);
        return $controller;
    }

    private function cache(): ArtworkCacheStore
    {
        $cache = $this->container->get(ArtworkCacheStore::class);
        self::assertInstanceOf(ArtworkCacheStore::class, $cache);
        return $cache;
    }

    /**
     * A photo whose address names its version is kept by the browser for a day, because the cast
     * panel gives another address once the photo comes from another address. A photo without one
     * is asked for at every look and answered 304 while the browser's copy is the photo, so a
     * photo that changed shows at once, where a day's copy kept the old one.
     */
    public function testAVersionedPhotoIsKeptADayAndAnyOtherIsAskedForAtEveryLook(): void
    {
        $url = 'https://metadata-static.plex.tv/7/people/headshot.jpg';
        $this->seedPhoto($url);
        $this->linkPlex();
        $this->http->expects(self::once())->method('get')->willReturn(self::upstream());
        $tag = '"' . substr(sha1(TinyImages::jpeg()), 0, 20) . '"';

        $versioned = $this->controller()->proxy(new Request('GET', '/people/7/photo', ['v' => PersonPhotoRepository::photoVersion($url)], [], [], ['id' => '7']));
        self::assertSame('public, max-age=' . SettingsRegistry::MEDIA_ARTWORK_BROWSER_CACHE_SECONDS, $versioned->getHeaders()['Cache-Control'] ?? null);

        $plain = $this->controller()->proxy($this->request());
        self::assertSame('public, no-cache', $plain->getHeaders()['Cache-Control'] ?? null);

        $unchanged = $this->controller()->proxy(new Request('GET', '/people/7/photo', [], ['If-None-Match' => $tag], [], ['id' => '7']));
        self::assertSame([304, ''], [$unchanged->getStatusCode(), $unchanged->getBody()]);
    }

    private function request(string $id = '7'): Request
    {
        return new Request('GET', '/people/' . $id . '/photo', [], [], [], ['id' => $id]);
    }

    private function seedPhoto(?string $url): void
    {
        $statement = $this->db->prepare('INSERT INTO people (id, photo_url) VALUES (7, :url)');
        self::assertNotFalse($statement);
        $statement->bindValue(':url', $url, $url === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $result = $statement->execute();
        self::assertNotFalse($result);
        $result->finalize();
        $statement->close();
    }

    /** @return array{ok: bool, status: int, body: string, error: ?string, errno: int, content_type: string} */
    private static function upstream(int $status = 200, ?string $body = null, string $contentType = 'image/jpeg', bool $ok = true): array
    {
        return ['ok' => $ok, 'status' => $status, 'body' => $body ?? TinyImages::jpeg(), 'error' => null, 'errno' => 0, 'content_type' => $contentType];
    }

    /**
     * A cast photo its source has to be asked for waits for the lane a card's poster takes, so a
     * slow source never holds both workers. It answers 503 and asks no source while another
     * picture is fetched.
     */
    public function testAPhotoToFetchWaitsForTheLane(): void
    {
        $this->seedPhoto('https://metadata-static.plex.tv/7/people/headshot.jpg');
        $lane = $this->container->get(PosterFetchLane::class);
        self::assertInstanceOf(PosterFetchLane::class, $lane);
        $taken = $lane->take();
        self::assertIsResource($taken);
        $this->http->expects(self::never())->method('get');

        $response = $this->controller()->proxy($this->request());

        $lane->leave($taken);
        self::assertSame(503, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
    }

    public function testAllowedHostIsFetchedOnceAndThenServedFromDisk(): void
    {
        $url = 'https://metadata-static.plex.tv/7/people/headshot.jpg';
        $this->seedPhoto($url);
        $this->linkPlex();
        $this->http->expects(self::once())->method('get')->with($url, ['Accept: image/*'], [
            'connect_timeout' => SettingsRegistry::PLEX_ARTWORK_CONNECT_TIMEOUT_SECONDS,
            'timeout' => SettingsRegistry::PLEX_ARTWORK_FETCH_TIMEOUT_SECONDS,
            'follow_location' => false,
            'max_bytes' => SettingsRegistry::PERSON_PHOTO_MAX_BYTES,
            // A failed read writes its one ConnectionFailure line, so the HTTP client writes none.
            'log_failure' => false,
        ])->willReturn(self::upstream());

        foreach ([$this->controller(), $this->controller()] as $controller) {
            $response = $controller->proxy($this->request());
            self::assertSame(200, $response->getStatusCode());
            self::assertSame(TinyImages::jpeg(), $response->getBody());
            self::assertSame(['Content-Type' => 'image/jpeg', 'ETag' => '"' . substr(sha1(TinyImages::jpeg()), 0, 20) . '"', 'Cache-Control' => 'public, no-cache'], $response->getHeaders());
        }
        self::assertSame(TinyImages::jpeg(), $this->cache()->read('person:7')?->image?->body);
    }

    /** @return iterable<string, array{string}> */
    public static function refusedUrls(): iterable
    {
        yield 'untrusted host' => ['https://example.org/photo.jpg'];
        yield 'host suffix' => ['https://metadata-static.plex.tv.evil.example/photo.jpg'];
        yield 'userinfo' => ['https://metadata-static.plex.tv@evil.example/photo.jpg'];
        yield 'credentials on allowed host' => ['https://user:pass@metadata-static.plex.tv/photo.jpg'];
        yield 'http' => ['http://metadata-static.plex.tv/photo.jpg'];
        yield 'alternate port' => ['https://metadata-static.plex.tv:444/photo.jpg'];
        yield 'protocol relative' => ['//metadata-static.plex.tv/photo.jpg'];
        yield 'file scheme' => ['file:///etc/passwd'];
        yield 'local address' => ['http://127.0.0.1/admin'];
        yield 'backslash' => ['https://metadata-static.plex.tv\\@evil.example/photo.jpg'];
        yield 'control byte' => ["/photo\r\nX-Plex-Token: injected"];
        yield 'fragment' => ['https://metadata-static.plex.tv/photo.jpg#fragment'];
        yield 'malformed URL' => ['https://[broken'];
    }

    #[DataProvider('refusedUrls')]
    public function testRefusedUrlMakesNoRequest(string $url): void
    {
        $this->seedPhoto($url);
        $this->http->expects(self::never())->method('get');
        self::assertSame(404, $this->controller()->proxy($this->request())->getStatusCode());
        self::assertTrue($this->cache()->read('person:7')?->isMiss());
    }

    /** @return iterable<string, array{int, string, string, bool}> */
    public static function failedFetches(): iterable
    {
        yield 'offline' => [0, '', '', false];
        yield 'not found' => [404, 'missing', 'text/plain', false];
        yield 'redirect' => [302, 'redirect', 'image/jpeg', true];
        yield 'html' => [200, '<html>error</html>', 'text/html', true];
        yield 'html labeled as an image' => [200, '<html>a page</html>', 'image/jpeg', true];
        yield 'svg' => [200, '<svg/>', 'image/svg+xml', true];
        yield 'empty image' => [200, '', 'image/jpeg', true];
        yield 'transport failure with partial body' => [200, 'partial', 'image/jpeg', false];
    }

    #[DataProvider('failedFetches')]
    public function testFailedFetchIsCached(int $status, string $body, string $contentType, bool $ok): void
    {
        $this->seedPhoto('https://metadata-static.plex.tv/photo.jpg');
        $this->linkPlex();
        $this->http->expects(self::once())->method('get')->willReturn(self::upstream($status, $body, $contentType, $ok));
        $controller = $this->controller();
        for ($i = 0; $i < 2; $i++) {
            $response = $controller->proxy($this->request());
            self::assertSame(404, $response->getStatusCode());
            self::assertSame('public, max-age=' . SettingsRegistry::MEDIA_ARTWORK_MISS_BROWSER_SECONDS, $response->getHeaders()['Cache-Control']);
        }
        self::assertTrue($this->cache()->read('person:7')?->isMiss());
    }

    /**
     * Each source of a cast photo with the address it stored, asked as the cast panel asks it.
     *
     * @return array<string, array{type: string, photo: string}>
     */
    private static function photoSources(): array
    {
        return [
            'the Plex image host' => ['type' => 'plex', 'photo' => 'https://metadata-static.plex.tv/photo.jpg'],
            'a Plex connection' => ['type' => 'plex', 'photo' => '/library/metadata/1/thumb/2'],
            'Jellyfin' => ['type' => 'jellyfin', 'photo' => 'jellyfin://linked/Items/p1/Images/Primary?tag=abc'],
            'Emby' => ['type' => 'emby', 'photo' => 'emby://linked/Items/7/Images/Primary?tag=abc'],
            'TMDB' => ['type' => TmdbModule::TYPE, 'photo' => '/person.jpg'],
            'TheTVDB' => ['type' => TvdbModule::TYPE, 'photo' => '/banners/person/1/primary.jpg'],
        ];
    }

    /** @return iterable<string, array{string, int, string, string, bool}> */
    public static function answersWithoutAPhoto(): iterable
    {
        foreach (array_keys(self::photoSources()) as $source) {
            yield $source . ' does not answer' => [$source, 0, '', '', true];
            yield $source . ' answers with an error' => [$source, 503, 'busy', 'text/html', true];
            yield $source . ' refuses the key' => [$source, 401, '', '', true];
            yield $source . ' sends a web page' => [$source, 200, '<html>', 'text/html', true];
            yield $source . ' says it has no photo' => [$source, 404, 'missing', 'text/plain', false];
        }
    }

    /**
     * A source that did not answer may hold the photo, so it is asked again after an hour, as for a
     * title's poster. One that answers that it has none is asked again after six hours.
     */
    #[DataProvider('answersWithoutAPhoto')]
    public function testASourceThatDidNotAnswerIsAskedAgainAfterAnHour(string $source, int $status, string $body, string $contentType, bool $afterAnHour): void
    {
        ['type' => $type, 'photo' => $photo] = self::photoSources()[$source];
        $isProvider = in_array($type, [TmdbModule::TYPE, TvdbModule::TYPE], true);
        $this->seedPhoto($isProvider ? null : $photo);
        $this->useSource($type, $isProvider ? $photo : null);
        $this->http->expects(self::once())->method('get')->willReturn(self::upstream($status, $body, $contentType, $status === 200));
        $request = $isProvider ? new Request('GET', '/people/7/photo', ['source' => 'provider'], [], [], ['id' => '7']) : $this->request();

        self::assertSame(404, $this->controller()->proxy($request)->getStatusCode());
        self::assertSame(404, $this->controller()->proxy($request)->getStatusCode(), 'The miss is kept, so the source is asked once.');

        $this->assertAskedAgainAfter($afterAnHour, ($isProvider ? MetadataProviderImageKeys::PERSON_PREFIX : 'person:') . '7');
    }

    /** Where several connections are asked, one that did not answer is enough for the hour, although another says it has no photo. */
    public function testOneConnectionThatDidNotAnswerIsEnoughForTheHour(): void
    {
        $this->seedPhoto('/library/metadata/1/thumb/2');
        $this->useSource('plex', null, ['linked', 'second']);
        $answers = array_map(static fn(int $status): array => self::upstream($status, '', '', false), [0, 404, 404, 0]);
        $this->http->expects(self::exactly(4))->method('get')->willReturnOnConsecutiveCalls(...$answers);

        foreach (['the first did not answer', 'the second did not answer'] as $case) {
            self::assertSame(404, $this->controller()->proxy($this->request())->getStatusCode(), $case);
            $this->assertAskedAgainAfter(true, 'person:7');
            $this->cache()->deleteKeysUnder(['person_']);
        }
    }

    /**
     * Puts connections of one type in use that hold a title person 7 is credited on, or whose credit
     * names the provider's photo.
     *
     * @param list<string> $keys
     */
    private function useSource(string $type, ?string $providerPhoto, array $keys = ['linked']): void
    {
        foreach ($keys as $index => $key) {
            $id = $index + 1;
            $this->db->exec("INSERT INTO connections (id, config_key, type) VALUES ({$id}, '{$key}', '{$type}')");
            $this->db->exec("INSERT INTO mediaserver_titles VALUES (42, {$id}, '{$type}')");
        }
        $this->db->exec("INSERT INTO media_title_people (media_title_id, person_id, updated_at, provider_connection_id, provider_photo_path) VALUES (42, 7, '2026-12-15 00:00:00', " . ($providerPhoto === null ? 'NULL, NULL' : "1, '{$providerPhoto}'") . ')');
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnection')->willReturnCallback(static fn(?string $key): Connection => new Connection((string) $key, 'Source', $type, true, '127.0.0.1', 8096, false, '', 'aaaa.bbbb.cccc', ''));
        $registry->method('buildConnectionBaseUrl')->willReturn('http://127.0.0.1:8096');
        $this->container->set(ConnectionRegistry::class, $registry);
        $logger = self::createStub(LoggerInterface::class);
        $family = new JellyfinFamilyCastPhotoSource($registry, $this->http, $logger);
        $this->container->set(MediaServerCastPhotoSources::class, new MediaServerCastPhotoSources(['plex' => new PlexCastPhotoSource($registry, $this->http, $logger), 'jellyfin' => $family, 'emby' => $family]));
        $this->container->set(MetadataProviderArtworkRegistry::class, new MetadataProviderArtworkRegistry([TmdbModule::TYPE => new TmdbArtwork($this->http), TvdbModule::TYPE => new TvdbArtwork($this->http)]));
    }

    /** Asserts that the miss under the key ends an hour after it was recorded, or six hours after. */
    private function assertAskedAgainAfter(bool $anHour, string $key): void
    {
        $misses = glob($this->directory . '/cache/artwork/*.miss') ?: [];
        self::assertCount(1, $misses);
        clearstatcache();
        $ends = (int) filemtime($misses[0]) + SettingsRegistry::MEDIA_ARTWORK_MISS_CACHE_TTL_SECONDS - time();
        self::assertEqualsWithDelta($anHour ? SettingsRegistry::MEDIA_ARTWORK_UNANSWERED_RETRY_SECONDS : SettingsRegistry::MEDIA_ARTWORK_MISS_CACHE_TTL_SECONDS, $ends, 5);
        self::assertTrue($this->cache()->read($key)?->isMiss());
        touch($misses[0], (int) filemtime($misses[0]) - $ends - 5);
        clearstatcache();
        self::assertNull($this->cache()->read($key), 'The source is asked again once the miss is over.');
    }

    public function testMissingPhotoAndUnknownPersonReturn404WithoutFetching(): void
    {
        $this->seedPhoto(null);
        $this->http->expects(self::never())->method('get');
        $controller = $this->controller();
        foreach (['7', '999', '0', '-1', 'invalid'] as $id) {
            self::assertSame(404, $controller->proxy($this->request($id))->getStatusCode());
        }
    }

    /** Seeds one linked Plex connection and unrelated or deleted alternatives. */
    private function seedConnections(): void
    {
        $this->db->exec("INSERT INTO connections (id, config_key, type, deleted_at) VALUES (1, 'unrelated', 'plex', NULL), (2, 'deleted', 'plex', '2026-10-03'), (3, 'sonarr', 'sonarr', NULL), (4, 'linked', 'plex', NULL)");
        $this->db->exec('INSERT INTO media_title_people (media_title_id, person_id) VALUES (42, 7), (43, 8)');
        $this->db->exec("INSERT INTO mediaserver_titles VALUES (43, 1, 'plex'), (42, 2, 'plex'), (42, 3, 'sonarr'), (42, 4, 'plex'), (42, 4, 'plex')");
    }

    /** Seeds the connections and answers the linked Plex connection as one in use. */
    private function linkPlex(bool $enabled = true): void
    {
        $this->seedConnections();
        $this->db->exec('UPDATE connections SET enabled = ' . ($enabled ? 1 : 0) . ' WHERE id = 4');
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnection')->willReturn(self::connection($enabled));
        $this->container->set(ConnectionRegistry::class, $registry);
    }

    /**
     * A photo Plex gave on its public image host is fetched only while a Plex connection that holds a
     * title the person is credited on is in use, so turning that Plex off asks Plex's host nothing.
     */
    public function testAPublicPlexPhotoIsNotFetchedWhileThePlexThatGaveItIsOff(): void
    {
        $this->seedPhoto('https://metadata-static.plex.tv/7/people/headshot.jpg');
        $this->linkPlex(false);
        $this->http->expects(self::never())->method('get');

        self::assertSame(404, $this->controller()->proxy($this->request())->getStatusCode());
    }

    /** A photo Tabularr already holds still shows while the connection that gave it is off, and nothing is fetched. */
    public function testAHeldPhotoShowsWhileItsConnectionIsOff(): void
    {
        $url = 'https://metadata-static.plex.tv/7/people/headshot.jpg';
        $this->seedPhoto($url);
        $this->linkPlex(false);
        $this->http->expects(self::never())->method('get');
        $this->cache()->storeImage('person:7', $this->held(), substr(sha1($url), 0, 16));

        $response = $this->controller()->proxy($this->request());

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(TinyImages::jpeg(2), $response->getBody());
    }

    /**
     * The photo of a provider connection in use is fetched although a provider connection that is off
     * credits the person with a newer one, because a connection that is off is never asked.
     */
    public function testAProviderPhotoComesFromAConnectionInUse(): void
    {
        $this->seedPhoto(null);
        $this->db->exec("INSERT INTO connections (id, config_key, type, enabled) VALUES (5, 'tmdb', 'themoviedb', 1), (6, 'tmdb-off', 'themoviedb', 0)");
        $this->db->exec("INSERT INTO media_title_people (media_title_id, person_id, updated_at, provider_connection_id, provider_photo_path) VALUES
            (1, 7, '2026-11-01 00:00:00', 5, '/older.jpg'), (2, 7, '2026-11-13 00:00:00', 6, '/newer.jpg')");
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnection')->willReturnCallback(static fn(?string $key): Connection => new Connection(
            (string) $key,
            'TMDB',
            TmdbModule::TYPE,
            $key === 'tmdb',
            '',
            443,
            true,
            '',
            'aaaa.bbbb.cccc',
            '',
        ));
        $this->container->set(ConnectionRegistry::class, $registry);
        $this->container->set(MetadataProviderArtworkRegistry::class, new MetadataProviderArtworkRegistry([TmdbModule::TYPE => new TmdbArtwork($this->http)]));
        $this->http->expects(self::once())->method('get')->with('https://image.tmdb.org/t/p/w185/older.jpg')->willReturn(self::upstream(200, TinyImages::jpeg(1)));
        $request = new Request('GET', '/people/7/photo', ['source' => 'provider'], [], [], ['id' => '7']);

        self::assertSame(TinyImages::jpeg(1), $this->controller()->proxy($request)->getBody());
    }

    /** A provider photo whose only connection is off is never fetched, and shows only when Tabularr holds it. */
    public function testAProviderPhotoWhoseOnlyConnectionIsOffIsNotFetched(): void
    {
        $this->seedPhoto(null);
        $this->db->exec("INSERT INTO connections (id, config_key, type, enabled) VALUES (6, 'tmdb-off', 'themoviedb', 0)");
        $this->db->exec("INSERT INTO media_title_people (media_title_id, person_id, updated_at, provider_connection_id, provider_photo_path) VALUES (2, 7, '2026-11-13 00:00:00', 6, '/newer.jpg')");
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnection')->willReturn(new Connection('tmdb-off', 'TMDB', TmdbModule::TYPE, false, '', 443, true, '', 'aaaa.bbbb.cccc', ''));
        $this->container->set(ConnectionRegistry::class, $registry);
        $this->container->set(MetadataProviderArtworkRegistry::class, new MetadataProviderArtworkRegistry([TmdbModule::TYPE => new TmdbArtwork($this->http)]));
        $this->http->expects(self::never())->method('get');
        $request = new Request('GET', '/people/7/photo', ['source' => 'provider'], [], [], ['id' => '7']);

        self::assertSame(404, $this->controller()->proxy($request)->getStatusCode());

        $this->cache()->storeImage(MetadataProviderImageKeys::PERSON_PREFIX . '7', $this->held(), substr(sha1('tmdb-off /newer.jpg'), 0, 16));

        self::assertSame(TinyImages::jpeg(2), $this->controller()->proxy($request)->getBody());
    }

    private function held(): CoverImage
    {
        $image = CoverImage::fromFetchedBytes(TinyImages::jpeg(2));
        self::assertInstanceOf(CoverImage::class, $image);

        return $image;
    }

    private static function connection(bool $enabled = true, string $token = 'private-token'): Connection
    {
        return new Connection('linked', 'Plex', 'plex', $enabled, '127.0.0.1', 32400, false, '/plex', $token, '');
    }

    public function testRelativePhotoUsesOnlyLinkedPlexConnectionWithServerSideToken(): void
    {
        $this->seedPhoto('/library/metadata/123/thumb?version=2');
        $this->seedConnections();
        $registry = $this->createMock(ConnectionRegistry::class);
        $registry->expects(self::once())->method('getConnection')->with('linked')->willReturn(self::connection());
        $registry->expects(self::once())->method('buildConnectionBaseUrl')->willReturn('http://127.0.0.1:32400/plex');
        $this->container->set(ConnectionRegistry::class, $registry);
        $this->http->expects(self::once())->method('get')->with(
            'http://127.0.0.1:32400/plex/library/metadata/123/thumb?version=2',
            ['Accept: image/*', 'X-Plex-Token: private-token'],
            self::callback(static fn(array $options): bool => $options['follow_location'] === false),
        )->willReturn(self::upstream(200, TinyImages::png(), 'image/png; charset=binary'));
        $response = $this->controller()->proxy($this->request());
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(TinyImages::png(), $response->getBody());
        self::assertSame('image/png', $response->getHeaders()['Content-Type']);
        self::assertStringNotContainsString('private-token', json_encode($response->getHeaders(), JSON_THROW_ON_ERROR));
    }

    /**
     * A page asks the provider only for a person no other source has a photo of. The newest
     * credit's photo is fetched once from TMDB's image host, at the profile size, and cached
     * under the provider's own key.
     */
    public function testAProviderPhotoIsFetchedOnceFromTheProviderAndCachedUnderItsOwnKey(): void
    {
        $this->seedPhoto(null);
        $this->db->exec("INSERT INTO connections (id, config_key, type) VALUES (5, 'tmdb', 'themoviedb')");
        $this->db->exec("INSERT INTO media_title_people (media_title_id, person_id, updated_at, provider_connection_id, provider_photo_path) VALUES
            (1, 7, '2026-11-01 00:00:00', 5, '/older.jpg'), (2, 7, '2026-11-13 00:00:00', 5, '/newer.jpg')");
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnection')->willReturn(new Connection('tmdb', 'TMDB', TmdbModule::TYPE, true, '', 443, true, '', 'aaaa.bbbb.cccc', ''));
        $this->container->set(ConnectionRegistry::class, $registry);
        $this->container->set(MetadataProviderArtworkRegistry::class, new MetadataProviderArtworkRegistry([TmdbModule::TYPE => new TmdbArtwork($this->http)]));
        $this->http->expects(self::once())->method('get')->with('https://image.tmdb.org/t/p/w185/newer.jpg')->willReturn(self::upstream(200, TinyImages::jpeg(1)));
        $request = new Request('GET', '/people/7/photo', ['source' => 'provider'], [], [], ['id' => '7']);

        self::assertSame(TinyImages::jpeg(1), $this->controller()->proxy($request)->getBody());
        self::assertSame(TinyImages::jpeg(1), $this->controller()->proxy($request)->getBody());
        self::assertSame(TinyImages::jpeg(1), $this->cache()->read(MetadataProviderImageKeys::PERSON_PREFIX . '7')?->image?->body);
        self::assertNull($this->cache()->read('person:7'));
    }

    public function testRelativePhotoWithoutLinkedConnectionMakesNoRequest(): void
    {
        $this->seedPhoto('/library/metadata/123/thumb');
        $this->http->expects(self::never())->method('get');
        self::assertSame(404, $this->controller()->proxy($this->request())->getStatusCode());
    }

    /** @return iterable<string, array{bool, string}> */
    public static function unusableConnections(): iterable
    {
        yield 'disabled' => [false, 'private-token'];
        yield 'keyless' => [true, ''];
        yield 'placeholder key' => [true, Connection::PLACEHOLDER_API_KEY];
    }

    #[DataProvider('unusableConnections')]
    public function testDisabledAndKeylessConnectionsMakeNoRequest(bool $enabled, string $token): void
    {
        $this->seedPhoto('/library/metadata/123/thumb');
        $this->seedConnections();
        $registry = $this->createMock(ConnectionRegistry::class);
        $registry->expects(self::once())->method('getConnection')->with('linked')->willReturn(self::connection($enabled, $token));
        $registry->expects(self::never())->method('buildConnectionBaseUrl');
        $this->container->set(ConnectionRegistry::class, $registry);
        $this->http->expects(self::never())->method('get');
        self::assertSame(404, $this->controller()->proxy($this->request())->getStatusCode());
    }

    public function testRepositoryReadsKnownUrlAndDeduplicatesOnlyLinkedPlexConnections(): void
    {
        $this->http->expects(self::never())->method('get');
        $this->seedPhoto('https://metadata-static.plex.tv/photo.jpg');
        $this->seedConnections();
        $repository = $this->container->get(PersonPhotoRepository::class);
        self::assertInstanceOf(PersonPhotoRepository::class, $repository);
        self::assertSame('https://metadata-static.plex.tv/photo.jpg', $repository->fetchPhotoUrl(7));
        self::assertNull($repository->fetchPhotoUrl(999));
        self::assertSame(['plex' => ['linked']], $repository->fetchLinkedConnectionKeys(7, ['plex']));
        self::assertSame([], $repository->fetchLinkedConnectionKeys(999, ['plex']));
    }
}
