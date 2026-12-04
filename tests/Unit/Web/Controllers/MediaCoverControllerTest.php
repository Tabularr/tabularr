<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\Config;
use App\Config\SettingsRegistry;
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
use App\Core\Utils\ResultHandler;
use App\ImageCache\ArtworkCacheStore;
use App\MediaManager\MediaManagerArtworkSources;
use App\MediaServer\Repositories\MediaServerSweepRepository;
use App\Web\Controllers\MediaCoverController;
use App\Web\Http\Request;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Artwork\TinyImages;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The Servarr MediaCover proxy. Two behaviors are pinned without any upstream HTTP:
 * the request guard. An empty id/file or a filename that isn't `[a-zA-Z0-9_.-]+`
 * (i.e. any path-traversal or separator attempt) is a 400 before a single connection
 * is consulted. And the miss path: when no enabled connection resolves for the
 * requested service order, the proxy answers 404 (the cover client is never called).
 *
 * `ServarrCoverClient` (final readonly) and `ConnectionRepository` (final) are only
 * reached PAST the code under test here, so they are constructed real-but-inert (a
 * mocked HttpClient / an in-memory SQLite handle) and never actually invoked.
 */
#[AllowMockObjectsWithoutExpectations]
final class MediaCoverControllerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private ConnectionRegistry&MockObject $connectionRegistry;

    protected function setUp(): void
    {
        $this->connectionRegistry = $this->createMock(ConnectionRegistry::class);
        $this->cacheDir = $this->createTemporaryDirectory('cover-cache') . '/cover-cache';
    }

    protected function tearDown(): void
    {
        @rmdir($this->cacheDir . '/cache/artwork');
        @rmdir($this->cacheDir . '/cache');
    }

    private string $cacheDir = '';

    private function controller(?ArtworkCacheStore $artworkCacheStore = null, ?HttpClient $http = null, ?SqliteConnection $connectionDb = null): MediaCoverController
    {
        $db = self::createStub(MainDatabase::class);
        $db->method('getDb')->willReturn($connectionDb ?? new SqliteConnection(':memory:'));
        $connectionRepository = new ConnectionRepository(
            $db,
            new SqliteRunnerFactory(),
            self::createStub(LoggerInterface::class),
            new MediaServerSweepRepository($db, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class)),
            new \App\Connections\Registry\ConnectionDataClearRepository($db, self::createStub(LoggerInterface::class), new SqliteRunnerFactory()),
        );

        return new MediaCoverController(
            self::createStub(LoggerInterface::class),
            $this->connectionRegistry,
            $connectionRepository,
            // final readonly. Never invoked on the guard/miss paths under test.
            new MediaManagerArtworkSources(array_fill_keys(
                ['radarr', 'sonarr', 'lidarr'],
                new ServarrArtworkSource(new ServarrCoverClient($http ?? self::createStub(HttpClient::class))),
            )),
            $artworkCacheStore
                ?? new ArtworkCacheStore(self::createStub(Config::class), self::createStub(LoggerInterface::class)),
        );
    }

    /**
     * @param array<string, string> $route
     * @param array<string, mixed> $query
     */
    private function request(array $route, array $query = []): Request
    {
        return new Request('GET', '/api/mediacover', $query, [], [], $route);
    }

    // request guard. 400 before any connection is touched

    /** @return array<string, array{array<string, string>}> */
    public static function invalidRequests(): array
    {
        return [
            'empty id'             => [['id' => '', 'file' => 'poster.jpg']],
            'empty file'           => [['id' => '42', 'file' => '']],
            'parent traversal'     => [['id' => '42', 'file' => '../secret.env']],
            'forward slash'        => [['id' => '42', 'file' => 'sub/poster.jpg']],
            'back slash'           => [['id' => '42', 'file' => '..\\secret']],
            'space'                => [['id' => '42', 'file' => 'poster 1.jpg']],
        ];
    }

    /**
     * @param array<string, string> $route
     */
    #[DataProvider('invalidRequests')]
    public function testProxyRejectsAnInvalidCoverRequest(array $route): void
    {
        // The cover client must never be consulted for a malformed request.
        $this->connectionRegistry->expects(self::never())->method('getEnabledConnections');

        $response = $this->controller()->proxy($this->request($route));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('Invalid cover request', $response->getBody());
    }

    // miss path. A valid request with no resolvable connection is a 404

    public function testProxyReturns404WhenNoConnectionResolves(): void
    {
        // A well-formed filename clears the guard; with no enabled connections for
        // any service the candidate list is empty, so the proxy answers 404.
        $this->connectionRegistry->method('getEnabledConnections')->willReturn([]);

        $response = $this->controller()->proxy($this->request(
            ['id' => '42', 'file' => 'poster-500.jpg'],
            ['source' => 'movie'],
        ));

        self::assertSame(404, $response->getStatusCode());
        self::assertStringContainsString('not found', $response->getBody());
    }

    public function testProxyAcceptsADottedHyphenatedFilenamePastTheGuard(): void
    {
        // Proves the guard's allow-list admits legitimate MediaCover names: a
        // dotted/hyphenated/underscored name reaches the (empty) candidate loop
        // and yields 404, NOT the 400 a rejected name would.
        $this->connectionRegistry->method('getEnabledConnections')->willReturn([]);

        $response = $this->controller()->proxy($this->request(
            ['id' => 'mb_1234', 'file' => 'fanart-1280.0.jpg'],
        ));

        self::assertSame(404, $response->getStatusCode());
    }

    // buildServiceOrder. Connection-type preference per source hint

    /**
     * @param list<string> $expected
     */
    #[DataProvider('serviceOrderCases')]
    public function testBuildServiceOrderPrefersTheRightConnectionType(string $source, array $expected): void
    {
        $method = new \ReflectionMethod(MediaCoverController::class, 'buildServiceOrder');
        /** @var list<string> $order */
        $order = $method->invoke($this->controller(), $source);

        self::assertSame($expected, $order);
    }

    /** @return array<string, array{string, list<string>}> */
    public static function serviceOrderCases(): array
    {
        return [
            // Each kind asks the media managers whose library holds it, so a numeric id is
            // never sent to a media manager whose ids name other titles.
            'movie prefers radarr' => ['movie', ['radarr']],
            'series prefers sonarr' => ['series', ['sonarr']],
            'episode prefers sonarr' => ['episode', ['sonarr']],
            // Music album/track covers come from Lidarr (Phase H).
            'music prefers lidarr' => ['music', ['lidarr']],
            'album prefers lidarr' => ['album', ['lidarr']],
            'track prefers lidarr' => ['track', ['lidarr']],
            'a media manager type is tried alone' => ['sonarr', ['sonarr']],
            'an unknown hint tries every media manager' => ['', ['radarr', 'sonarr', 'lidarr']],
        ];
    }
    // The miss-cache key

    /**
     * The miss cache is keyed on the identity of a cover LOOKUP, and a key that
     * collapses two different lookups into one key answers 404 for a cover that exists.
     * Every separator in that key escaped a mutation baseline. With the underscores gone,
     * `{source: "so", id: "narr42"}` and `{source: "sonarr", id: "42"}` are the same
     * string, and a miss recorded for one silently suppresses the other for the whole TTL.
     *
     * Each case below differs from the baseline in exactly one field, so a key that stops
     * distinguishing that field fails here. The key is not observable directly; what is
     * observable is that a recorded miss short-circuits the SECOND request only when the
     * two are genuinely the same lookup. Asserted through the connection registry, which
     * a short-circuit never reaches.
     *
     * @param array<string, string> $route
     * @param array<string, mixed>  $query
     */
    #[DataProvider('lookupsThatDifferFromTheBaseline')]
    public function testAMissRecordedForOneLookupDoesNotSuppressADifferentOne(array $route, array $query): void
    {
        $store = new ArtworkCacheStore(self::configWithCacheDir($this->cacheDir), self::createStub(LoggerInterface::class));
        $this->connectionRegistry->method('getEnabledConnections')->willReturn([]);

        // First request: nothing resolves, so a miss is recorded for the baseline lookup.
        $baseline = $this->controller($store)->proxy($this->request(
            ['id' => '42', 'file' => 'poster.jpg'],
            ['source' => 'sonarr'],
        ));
        self::assertSame(404, $baseline->getStatusCode());

        // The second lookup differs in one field, so it must be looked up afresh.
        $this->connectionRegistry->expects(self::atLeastOnce())->method('getEnabledConnections');

        $response = $this->controller($store)->proxy($this->request($route, $query));
        self::assertSame(404, $response->getStatusCode(), 'still a miss, but reached after a real lookup');
    }

    /** @return array<string, array{array<string, string>, array<string, mixed>}> */
    public static function lookupsThatDifferFromTheBaseline(): array
    {
        return [
            'a different cover id'  => [['id' => '43', 'file' => 'poster.jpg'], ['source' => 'sonarr']],
            'a different filename'  => [['id' => '42', 'file' => 'fanart.jpg'], ['source' => 'sonarr']],
            'a different source'    => [['id' => '42', 'file' => 'poster.jpg'], ['source' => 'radarr']],
            // The boundary between source and id: with the separator gone these two
            // concatenate to the same string as the baseline.
            'the separator boundary between source and id' => [
                ['id' => 'narr42', 'file' => 'poster.jpg'],
                ['source' => 'so'],
            ],
            // The query is forwarded upstream verbatim, so it is part of the identity.
            'a query the baseline did not carry' => [
                ['id' => '42', 'file' => 'poster.jpg'],
                ['source' => 'sonarr', 'width' => '300'],
            ],
        ];
    }

    /**
     * The same lookup twice IS short-circuited. That is what the cache is for, and it is
     * the half a key that distinguishes nothing would still pass.
     */
    public function testARecordedMissSuppressesTheIdenticalLookup(): void
    {
        $store = new ArtworkCacheStore(self::configWithCacheDir($this->cacheDir), self::createStub(LoggerInterface::class));
        $this->connectionRegistry->method('getEnabledConnections')->willReturn([]);

        $first = $this->controller($store)->proxy($this->request(['id' => '42', 'file' => 'poster.jpg'], ['source' => 'sonarr']));
        self::assertSame(404, $first->getStatusCode());

        // A fresh registry that must never be asked: the second request is answered
        // from the recorded miss alone.
        $this->connectionRegistry = $this->createMock(ConnectionRegistry::class);
        $this->connectionRegistry->expects(self::never())->method('getEnabledConnections');

        $second = $this->controller($store)->proxy($this->request(['id' => '42', 'file' => 'poster.jpg'], ['source' => 'sonarr']));
        self::assertSame(404, $second->getStatusCode());
    }

    /** The query's ORDER is not part of the identity. It is sorted before it is hashed. */
    public function testTheQueryOrderIsNotPartOfTheLookupIdentity(): void
    {
        $store = new ArtworkCacheStore(self::configWithCacheDir($this->cacheDir), self::createStub(LoggerInterface::class));
        $this->connectionRegistry->method('getEnabledConnections')->willReturn([]);

        $first = $this->controller($store)->proxy($this->request(
            ['id' => '42', 'file' => 'poster.jpg'],
            ['source' => 'sonarr', 'width' => '300', 'height' => '450'],
        ));
        self::assertSame(404, $first->getStatusCode());

        $this->connectionRegistry = $this->createMock(ConnectionRegistry::class);
        $this->connectionRegistry->expects(self::never())->method('getEnabledConnections');

        $second = $this->controller($store)->proxy($this->request(
            ['id' => '42', 'file' => 'poster.jpg'],
            ['source' => 'sonarr', 'height' => '450', 'width' => '300'],
        ));
        self::assertSame(404, $second->getStatusCode());
    }

    /**
     * The 404 tells the browser how long not to ask again. Without that header every
     * missing poster is re-requested on every render of the table it sits in.
     */
    public function testTheNotFoundAnswerCarriesItsOwnCacheLifetime(): void
    {
        $this->connectionRegistry->method('getEnabledConnections')->willReturn([]);

        $response = $this->controller()->proxy($this->request(['id' => '42', 'file' => 'poster.jpg']));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame(
            'public, max-age=' . SettingsRegistry::MEDIA_ARTWORK_MISS_BROWSER_SECONDS,
            $response->getHeaders()['Cache-Control'] ?? null,
        );
    }

    /** A Config whose artwork cache directory is a real, writable scratch directory. */
    private static function configWithCacheDir(string $dir): Config
    {
        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn($dir);

        return $config;
    }

    /** The proxy selects the requested connection and strips its private query parameters. */
    public function testSpecificConnectionServesItsImageAndForwardsOnlyImageParameters(): void
    {
        $db = new SqliteConnection(':memory:');
        try {
            $db->exec('CREATE TABLE connections (id INTEGER, config_key TEXT, type TEXT, deleted_at TEXT)');
            $db->exec("INSERT INTO connections VALUES (8, 'selected', 'sonarr', NULL)");
            $connection = new Connection('selected', 'Selected', 'sonarr', true, 'unused.test', 8989, false, '', 'key', '');
            $this->connectionRegistry->method('getConnection')->willReturn($connection);
            $this->connectionRegistry->method('buildConnectionBaseUrl')->willReturn(' https://selected.test/base/ ');
            $http = self::createStub(HttpClient::class);
            $calls = [];
            $http->method('get')->willReturnCallback(static function (string $url, array $options) use (&$calls): array {
                $calls[] = [$url, $options];
                return ['ok' => true, 'status' => 200, 'body' => TinyImages::png(0x112233), 'content_type' => 'image/png', 'error' => null];
            });
            $store = new ArtworkCacheStore(self::configWithCacheDir($this->cacheDir), self::createStub(LoggerInterface::class));

            $response = $this->controller($store, $http, $db)->proxy($this->request(
                ['id' => '42', 'file' => 'poster-500.jpg'],
                ['source' => 'movie', 'connection_id' => 8, 'width' => 300],
            ));

            self::assertSame([
                200, ['Content-Type' => 'image/png', 'ETag' => self::tagOf(TinyImages::png(0x112233)), 'Cache-Control' => 'public, no-cache'], TinyImages::png(0x112233),
                [['https://selected.test/base/api/v3/MediaCover/42/poster-500.jpg?width=300', ['Accept: image/*', 'X-Api-Key: key']]],
            ], [$response->getStatusCode(), $response->getHeaders(), $response->getBody(), $calls]);
        } finally {
            $db->close();
        }
    }

    /** @return array<string, array{string, bool, string, string}> */
    public static function unusableConnections(): array
    {
        return [
            'disabled' => ['selected', false, 'https://selected.test', 'sonarr'],
            'missing config' => ['missing', true, 'https://selected.test', 'sonarr'],
            'empty key' => ['', true, 'https://selected.test', 'sonarr'],
            'empty base' => ['selected', true, ' ', 'sonarr'],
            'non HTTP base' => ['selected', true, 'file:///private', 'sonarr'],
        ];
    }

    /** An unavailable chosen connection returns a miss without fetching another image. */
    #[DataProvider('unusableConnections')]
    public function testAnUnavailableSpecificConnectionDoesNotUseAnotherImage(string $key, bool $enabled, string $base, string $type): void
    {
        $db = new SqliteConnection(':memory:');
        try {
            $db->exec('CREATE TABLE connections (id INTEGER, config_key TEXT, type TEXT, deleted_at TEXT)');
            $logger = self::createStub(LoggerInterface::class);
            $result = (new SqliteRunnerFactory())->createStatementRunner($db, $logger)->execute(
                'INSERT INTO connections VALUES (8, :key, :type, NULL)',
                [':key' => [$key, SQLITE3_TEXT], ':type' => [$type, SQLITE3_TEXT]],
                __METHOD__,
            )->log(new ResultHandler($logger), __METHOD__);
            if ($result->isFailure()) {
                self::fail($result->getMessage());
            }
            $this->connectionRegistry->method('getConnection')->willReturn($key === 'missing' ? null : new Connection('selected', 'Selected', $type, $enabled, '', 0, false, '', '', ''));
            $this->connectionRegistry->method('buildConnectionBaseUrl')->willReturn($base);
            $http = self::createStub(HttpClient::class);
            $calls = 0;
            $http->method('get')->willReturnCallback(static function () use (&$calls): array {
                $calls++;
                return ['ok' => true, 'status' => 200, 'body' => TinyImages::png(0x445566), 'content_type' => 'image/png', 'error' => null];
            });
            $store = new ArtworkCacheStore(self::configWithCacheDir($this->cacheDir), self::createStub(LoggerInterface::class));
            $response = $this->controller($store, $http, $db)->proxy($this->request(['id' => '42', 'file' => 'poster.jpg'], ['connection_id' => 8]));

            self::assertSame(
                [404, ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'public, max-age=60'], 'Cover image not found.', 0],
                [$response->getStatusCode(), $response->getHeaders(), $response->getBody(), $calls],
            );
        } finally {
            $db->close();
        }
    }

    /** Repeated connection URLs cause one attempt before the next candidate is tried. */
    public function testCandidateDeduplicationAndFallbackServeTheNextConnectionsImage(): void
    {
        $first = new Connection('first', 'First', 'radarr', true, '', 0, false, '', '', '');
        $second = new Connection('second', 'Second', 'radarr', true, '', 0, false, '', '', '');
        $invalid = new Connection('invalid', 'Invalid', 'radarr', true, '', 0, false, '', '', '');
        $this->connectionRegistry->method('getEnabledConnections')->willReturn([$invalid, $first, $first, $second]);
        $this->connectionRegistry->method('buildConnectionBaseUrl')->willReturnCallback(static fn(Connection $c): string => match ($c->id) {
            'first' => 'https://first.test/', 'second' => 'https://second.test/', default => 'invalid',
        });
        $http = self::createStub(HttpClient::class);
        $calls = [];
        $http->method('get')->willReturnCallback(static function (string $url) use (&$calls): array {
            $calls[] = $url;
            $found = str_starts_with($url, 'https://second.test/');
            return ['ok' => $found, 'status' => $found ? 200 : 404, 'body' => $found ? TinyImages::jpeg(0x778899) : '', 'content_type' => 'image/jpeg', 'error' => null];
        });
        $store = new ArtworkCacheStore(self::configWithCacheDir($this->cacheDir), self::createStub(LoggerInterface::class));
        $response = $this->controller($store, $http)->proxy($this->request(['id' => '42', 'file' => 'fanart.jpg'], ['source' => 'radarr']));

        self::assertSame([200, ['Content-Type' => 'image/jpeg', 'ETag' => self::tagOf(TinyImages::jpeg(0x778899)), 'Cache-Control' => 'public, no-cache'], TinyImages::jpeg(0x778899), [
            'https://first.test/api/v3/MediaCover/42/fanart.jpg', 'https://second.test/api/v3/MediaCover/42/fanart.jpg',
        ]], [$response->getStatusCode(), $response->getHeaders(), $response->getBody(), $calls]);
    }

    /**
     * A cover's address names no version, so the browser asks for it at every look, and a cover
     * that changed in the media manager shows at once, where a day's copy kept the old one. The
     * answer is a 304 with no body while the browser's copy is the cover.
     */
    public function testACoverIsAskedForAtEveryLookAndAnswered304WhileUnchanged(): void
    {
        $first = new Connection('first', 'First', 'radarr', true, '', 0, false, '', '', '');
        $this->connectionRegistry->method('getEnabledConnections')->willReturn([$first]);
        $this->connectionRegistry->method('buildConnectionBaseUrl')->willReturn('https://first.test/');
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturn(['ok' => true, 'status' => 200, 'body' => TinyImages::jpeg(0x445566), 'content_type' => 'image/jpeg', 'error' => null]);
        $store = new ArtworkCacheStore(self::configWithCacheDir($this->cacheDir), self::createStub(LoggerInterface::class));
        $controller = $this->controller($store, $http);

        $response = $controller->proxy($this->request(['id' => '42', 'file' => 'poster.jpg'], ['source' => 'radarr']));
        self::assertSame('public, no-cache', $response->getHeaders()['Cache-Control'] ?? null);

        $unchanged = $controller->proxy(new Request('GET', '/api/mediacover', ['source' => 'radarr'], ['If-None-Match' => self::tagOf(TinyImages::jpeg(0x445566))], [], ['id' => '42', 'file' => 'poster.jpg']));
        self::assertSame([304, ''], [$unchanged->getStatusCode(), $unchanged->getBody()]);
    }

    private static function tagOf(string $body): string
    {
        return '"' . substr(sha1($body), 0, 20) . '"';
    }
}
