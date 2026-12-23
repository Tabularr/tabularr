<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Tdarr;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Tdarr\TdarrProcessor;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Utils\Cast;
use App\Library\FileUse\EncoderQueueScope;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Logging\SpyLogger;

/**
 * Drives isFileBeingProcessed() over a mocked HttpClient. The two private fetch
 * routines (staged + active queue) and the normalize/match logic all land through
 * this single public entry point, so feeding endpoint-keyed JSON and asserting the
 * boolean pins: exact normalized-path matching, basename prefix fallback, the
 * empty-base-URL short-circuit, and the { "data":... } / { "array": [...] } wire
 * contract with its pagination stop.
 */
final class TdarrProcessorTest extends TestCase
{
    /** @var list<array{url: string, payload: array<array-key, mixed>}> */
    private array $posts = [];

    /** The clock {@see processorWithClock()} hands its processor. */
    private SettableMonotonicClock $clock;

    /**
     * A client whose post() returns a JSON body chosen by which endpoint the URL
     * hits. Each endpoint yields one page of rows (< pageSize → pagination stops).
     *
     * @param list<array<string, mixed>> $stagedRows
     * @param list<array<string, mixed>> $queuedRows
     * @return HttpClient&MockObject
     */
    private function clientReturning(array $stagedRows, array $queuedRows): HttpClient
    {
        /** @var HttpClient&MockObject $client */
        $client = self::createStub(HttpClient::class);
        $client->method('post')->willReturnCallback(
            function (string $url, array $headers, array $jsonBody = []) use ($stagedRows, $queuedRows): array {
                $this->posts[] = ['url' => $url, 'payload' => $jsonBody];
                $rows = str_contains($url, '/staged') ? $stagedRows : $queuedRows;
                return [
                    'ok'     => true,
                    'status' => 200,
                    'body'   => json_encode(['array' => $rows], JSON_THROW_ON_ERROR),
                    'error'  => null,
                ];
            },
        );

        return $client;
    }

    private function config(int $ttl = 0): Config&Stub
    {
        $config = self::createStub(Config::class);
        $config->method('getTdarrCacheTtl')->willReturn($ttl);
        return $config;
    }

    private function registry(string $baseUrl, #[\SensitiveParameter] string $apiKey = ''): ConnectionRegistry&Stub
    {
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getEnabledConnections')->willReturn([new Connection('tdarr', 'Tdarr', 'tdarr', true, 'tdarr', 8265, false, '', $apiKey, '')]);
        $registry->method('buildConnectionBaseUrl')->willReturn($baseUrl);
        return $registry;
    }

    /** Both Tdarr endpoints receive the required headers, timeouts and wrapped payloads. */
    public function testRequestHeadersTimeoutsAndBothEndpointPayloads(): void
    {
        $client = $this->createMock(HttpClient::class);
        $requests = [];
        $client->expects($this->exactly(2))->method('post')->willReturnCallback(
            static function (string $url, array $headers, array $body, array $options) use (&$requests): array {
                $requests[] = [$url, $headers, $body, $options];
                return ['ok' => true, 'status' => 200, 'body' => '{"array":[]}', 'error' => null];
            },
        );
        $sut = new TdarrProcessor(new \App\Core\Utils\SystemMonotonicClock(), $this->config(), $this->registry('http://tdarr.invalid/'), self::createStub(LoggerInterface::class), $client);
        self::assertFalse($sut->isFileBeingProcessed('/library/a.mkv'));
        self::assertSame('http://tdarr.invalid/api/v2/client/staged', $requests[0][0]);
        self::assertSame(['Accept: application/json'], $requests[0][1]);
        self::assertSame(['connect_timeout' => 3, 'timeout' => 8, 'log_failure' => false], $requests[0][3]);
        self::assertIsArray($requests[0][2]['data']);
        self::assertSame(['filters' => [], 'sorts' => [], 'start' => 0, 'pageSize' => 200], array_diff_key($requests[0][2]['data'], ['opts' => true]));
        self::assertInstanceOf(\stdClass::class, $requests[0][2]['data']['opts']);
        self::assertSame('http://tdarr.invalid/api/v2/client/status-tables', $requests[1][0]);
        self::assertSame(['Accept: application/json'], $requests[1][1]);
        self::assertSame(['connect_timeout' => 3, 'timeout' => 8, 'log_failure' => false], $requests[1][3]);
        self::assertSame(['data' => [
            'filters' => [['id' => 'file', 'value' => '']], 'sorts' => [],
            'opts' => ['table' => 'table1'], 'start' => 0, 'pageSize' => 200,
        ]], $requests[1][2]);
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function apiKeyHeaders(): iterable
    {
        yield 'key' => ['tapi_abc123', ['Accept: application/json', 'X-Api-Key: tapi_abc123']];
        yield 'padded key' => ["  tapi_abc123\n", ['Accept: application/json', 'X-Api-Key: tapi_abc123']];
        yield 'no key' => ['', ['Accept: application/json']];
        yield 'blank key' => ['   ', ['Accept: application/json']];
    }

    /**
     * Both queue reads carry the connection's key as `X-Api-Key`, and no such header without one.
     *
     * @param list<string> $expectedHeaders
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('apiKeyHeaders')]
    public function testBothQueueReadsSendTheConnectionKey(string $apiKey, array $expectedHeaders): void
    {
        $client = $this->createMock(HttpClient::class);
        $sent = [];
        $client->expects($this->exactly(2))->method('post')->willReturnCallback(
            static function (string $url, array $headers) use (&$sent): array {
                $sent[] = $headers;
                return ['ok' => true, 'status' => 200, 'body' => '{"array":[]}', 'error' => null];
            },
        );
        $sut = new TdarrProcessor(new \App\Core\Utils\SystemMonotonicClock(), $this->config(), $this->registry('http://tdarr.invalid', $apiKey), self::createStub(LoggerInterface::class), $client);

        self::assertFalse($sut->isFileBeingProcessed('/library/a.mkv'));
        self::assertFalse($sut->lastRefreshFailed());
        self::assertSame([$expectedHeaders, $expectedHeaders], $sent);
    }

    /** A transport error that echoes the key reaches the log redacted. */
    public function testATransportErrorLogsTheKeyRedacted(): void
    {
        $client = self::createStub(HttpClient::class);
        $client->method('post')->willReturn(['ok' => false, 'status' => 0, 'body' => '', 'error' => 'refused X-Api-Key: tapi_secret99']);
        $logger = new SpyLogger();
        $sut = new TdarrProcessor(new \App\Core\Utils\SystemMonotonicClock(), $this->config(), $this->registry('http://tdarr.invalid', 'tapi_secret99'), $logger, $client);

        self::assertFalse($sut->isFileBeingProcessed('/library/a.mkv'));
        self::assertTrue($sut->lastRefreshFailed());
        $logged = implode("\n", $logger->messagesAt(LogLevel::Notice));
        self::assertStringContainsString('POST http://tdarr.invalid/api/v2/client/staged: ', $logged);
        self::assertStringNotContainsString('tapi_secret99', $logged);
    }

    /** @return iterable<string, array{string, int}> */
    public static function rejectedResponses(): iterable
    {
        yield 'missing queue' => ['{"message":"unexpected shape"}', 200];
        yield 'null queue' => ['{"array":null}', 200];
        yield 'scalar queue' => ['{"array":"busy"}', 200];
        yield 'object queue' => ['{"array":{"file":"/library/a.mkv"}}', 200];
        yield 'sparse queue' => ['{"array":{"1":{"file":"/library/a.mkv"}}}', 200];
        yield 'invalid JSON' => ['{', 200];
        yield 'scalar JSON' => ['true', 200];
        yield 'null JSON' => ['null', 200];
        yield 'HTTP boundary' => ['{"array":[{"_id":"/library/a.mkv"}]}', 400];
        yield 'HTTP message' => ['{"message":"refused","array":[]}', 503];
    }

    /** Invalid JSON, scalar responses and HTTP errors leave the queue unknown. */
    #[\PHPUnit\Framework\Attributes\DataProvider('rejectedResponses')]
    public function testInvalidResponsesKeepTheQueueUnknown(string $body, int $status): void
    {
        $client = self::createStub(HttpClient::class);
        $client->method('post')->willReturn(['ok' => false, 'status' => $status, 'body' => $body, 'error' => null]);
        $sut = $this->processorWithClock($client, 3600);
        self::assertFalse($sut->isFileBeingProcessed('/library/a.mkv'));
        self::assertTrue($sut->lastRefreshFailed());
    }

    /**
     * A malformed later page preserves the last complete snapshot and backs off the endpoint
     * that failed. The other endpoint keeps its own TTL.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('malformedQueuePages')]
    public function testMalformedPagesPreserveTheSnapshotAndBackOff(string $endpoint, string $body): void
    {
        $posts = 0;
        $failingPosts = 0;
        $client = self::createStub(HttpClient::class);
        $client->method('post')->willReturnCallback(
            static function (string $url, array $headers, array $payload) use (&$posts, &$failingPosts, $endpoint, $body): array {
                $posts++;
                if (str_ends_with($url, $endpoint)) {
                    $failingPosts++;
                }
                $rows = [['_id' => '/library/held.mkv']];
                if ($posts > 2) {
                    $rows = [];
                    if (str_ends_with($url, $endpoint)) {
                        self::assertIsArray($payload['data']);
                        if ($payload['data']['start'] !== 0) {
                            return ['ok' => true, 'status' => 200, 'body' => $body, 'error' => null];
                        }
                        $rows = array_fill(0, 200, ['_id' => '/library/partial.mkv']);
                    }
                }

                return ['ok' => true, 'status' => 200, 'body' => json_encode(['array' => $rows], JSON_THROW_ON_ERROR), 'error' => null];
            },
        );
        $sut = $this->processorWithClock($client);
        self::assertTrue($sut->isFileBeingProcessed('/library/held.mkv'));
        self::assertTrue($sut->isFileBeingProcessed('/library/held.mkv'));
        self::assertTrue($sut->lastRefreshFailed());
        $afterFailure = $failingPosts;
        self::assertFalse($sut->isFileBeingProcessed('/library/partial.mkv'));
        $this->clock->advance(9);
        self::assertTrue($sut->isFileBeingProcessed('/library/held.mkv'));
        self::assertSame($afterFailure, $failingPosts);
        $this->clock->advance(1);
        self::assertTrue($sut->isFileBeingProcessed('/library/held.mkv'));
        self::assertGreaterThan($afterFailure, $failingPosts);
    }

    /** @return iterable<string, array{string, string}> */
    public static function malformedQueuePages(): iterable
    {
        foreach (['staged', 'status-tables'] as $endpoint) {
            foreach (['missing' => '{}', 'scalar' => '{"array":false}', 'object' => '{"array":{"file":"/library/partial.mkv"}}'] as $shape => $body) {
                yield $endpoint . ' ' . $shape => ['/' . $endpoint, $body];
            }
        }
    }

    /** A non-error response honors primary paths before fallback ids and skips invalid rows. */
    public function testLastNonErrorStatusAndPathFieldPrecedence(): void
    {
        $client = self::createStub(HttpClient::class);
        $client->method('post')->willReturnCallback(static function (string $url): array {
            $rows = str_contains($url, '/staged')
                ? [null, 7, [], ['_id' => ''], ['_id' => 7],
                    ['originalLibraryFile' => ['file' => '/library/a.mkv'], '_id' => '/library/b.mkv']]
                : [null, 7, [], ['file' => ''], ['file' => 7],
                    ['file' => '/library/c.mkv', '_id' => '/library/d.mkv'], ['_id' => '/library/e.mkv']];
            return ['ok' => true, 'status' => 399, 'body' => json_encode(['array' => $rows], JSON_THROW_ON_ERROR), 'error' => null];
        });
        $sut = $this->processorWithClock($client, 3600);
        self::assertTrue($sut->isFileBeingProcessed('/library/a.mkv'));
        self::assertTrue($sut->isFileBeingProcessed('/library/c.mkv'));
        self::assertTrue($sut->isFileBeingProcessed('/library/e.mkv'));
        self::assertFalse($sut->isFileBeingProcessed('/library/b.mkv'));
        self::assertFalse($sut->isFileBeingProcessed('/library/d.mkv'));
        self::assertFalse($sut->lastRefreshFailed());
    }

    /** Pagination advances through three pages and restarts at zero for each endpoint. */
    public function testPaginationAdvancesAndRestartsAtZeroForTheOtherEndpoint(): void
    {
        $requests = [];
        $client = self::createStub(HttpClient::class);
        $client->method('post')->willReturnCallback(static function (string $url, array $headers, array $body) use (&$requests): array {
            self::assertIsArray($body['data']);
            self::assertIsInt($body['data']['start']);
            $requests[] = [$url, $body['data']['start']];
            $rows = $body['data']['start'] < 400
                ? array_fill(0, 200, ['_id' => '/library/f.mkv'])
                : [['_id' => str_contains($url, '/staged') ? '/library/s.mkv' : '/library/q.mkv']];
            return ['ok' => true, 'status' => 200, 'body' => json_encode(['array' => $rows], JSON_THROW_ON_ERROR), 'error' => null];
        });
        $sut = $this->processorWithClock($client, 3600);
        self::assertTrue($sut->isFileBeingProcessed('/library/s.mkv'));
        self::assertTrue($sut->isFileBeingProcessed('/library/q.mkv'));
        self::assertSame([
            ['http://tdarr:8265/api/v2/client/staged', 0],
            ['http://tdarr:8265/api/v2/client/staged', 200],
            ['http://tdarr:8265/api/v2/client/staged', 400],
            ['http://tdarr:8265/api/v2/client/status-tables', 0],
            ['http://tdarr:8265/api/v2/client/status-tables', 200],
            ['http://tdarr:8265/api/v2/client/status-tables', 400],
        ], $requests);
    }

    /** Prefix fallback begins at eight characters and normalizes letter case. */
    public function testPrefixFallbackStartsAtEightCharacters(): void
    {
        $sut = $this->processorWithClock($this->clientReturning(
            [['_id' => '/staged/abcdefgh.transcoded.mkv'], ['_id' => '/staged/abcdefg.transcoded.mkv']],
            [],
        ), 3600);
        self::assertTrue($sut->isFileBeingProcessed('/library/ABCDEFGH.mkv'));
        self::assertFalse($sut->isFileBeingProcessed('/library/ABCDEFG.mkv'));
    }

    /** A healthy cache refreshes when its TTL expires. */
    public function testHealthyCacheRefreshesAtTheExactTtlBoundary(): void
    {
        $sut = $this->processorWithClock($this->clientReturning([], []), 10);
        self::assertFalse($sut->isFileBeingProcessed('/library/a.mkv'));
        self::assertCount(2, $this->posts);
        $this->clock->advance(9);
        self::assertFalse($sut->isFileBeingProcessed('/library/a.mkv'));
        self::assertCount(2, $this->posts);
        $this->clock->advance(1);
        self::assertFalse($sut->isFileBeingProcessed('/library/a.mkv'));
        self::assertCount(4, $this->posts);
    }

    public function testMatchesStagedFileByNormalizedPathCaseAndSlashInsensitive(): void
    {
        $client = $this->clientReturning(
            [['originalLibraryFile' => ['file' => 'D:/media/Movies/Film.mkv']]],
            [],
        );
        $sut = new TdarrProcessor(new \App\Core\Utils\SystemMonotonicClock(), $this->config(), $this->registry('http://tdarr:8265'), self::createStub(LoggerInterface::class), $client);

        // Backslashes + different case must still match the normalized cached path.
        self::assertTrue($sut->isFileBeingProcessed('D:\\MEDIA\\movies\\FILM.mkv'));
    }

    public function testMatchesQueuedFileByExactPath(): void
    {
        $client = $this->clientReturning(
            [],
            [['file' => '/media/TV/Show/ep.mkv']],
        );
        $sut = new TdarrProcessor(new \App\Core\Utils\SystemMonotonicClock(), $this->config(), $this->registry('http://tdarr:8265'), self::createStub(LoggerInterface::class), $client);

        self::assertTrue($sut->isFileBeingProcessed('/media/TV/Show/ep.mkv'));
    }

    public function testMatchesByBasenamePrefixFallbackWhenFullPathDiffers(): void
    {
        // Cached path differs (different directory) but the tdarr basename starts
        // with the query's basename → the fallback prefix match fires. The query
        // deliberately carries uppercase: cached basenames are normalized to
        // lowercase, so an unlowered query basename would never match, which is
        // exactly the bug that made this fallback dead code for real filenames.
        $client = $this->clientReturning(
            [['originalLibraryFile' => ['file' => '/staging/Film.2020.BluRay.mkv']]],
            [],
        );
        $sut = new TdarrProcessor(new \App\Core\Utils\SystemMonotonicClock(), $this->config(), $this->registry('http://tdarr:8265'), self::createStub(LoggerInterface::class), $client);

        self::assertTrue($sut->isFileBeingProcessed('/media/Movies/Film.2020.mkv'));
    }

    public function testReturnsFalseWhenNoPathOrBasenameMatch(): void
    {
        $client = $this->clientReturning(
            [['originalLibraryFile' => ['file' => '/media/Movies/Other.mkv']]],
            [],
        );
        $sut = new TdarrProcessor(new \App\Core\Utils\SystemMonotonicClock(), $this->config(), $this->registry('http://tdarr:8265'), self::createStub(LoggerInterface::class), $client);

        self::assertFalse($sut->isFileBeingProcessed('/media/Movies/Unrelated.mkv'));
    }

    public function testReturnsFalseAndSkipsHttpWhenNoBaseUrlConfigured(): void
    {
        /** @var HttpClient&MockObject $client */
        $client = $this->createMock(HttpClient::class);
        $client->expects($this->never())->method('post');

        $sut = new TdarrProcessor(new \App\Core\Utils\SystemMonotonicClock(), $this->config(), $this->registry('   '), self::createStub(LoggerInterface::class), $client);

        self::assertFalse($sut->isFileBeingProcessed('/media/Movies/Film.mkv'));
    }

    /** Every enabled Tdarr connection with an address is asked, and each answers for itself. */
    public function testEveryEnabledTdarrConnectionIsAsked(): void
    {
        $down = new Connection('tdarr_a', 'Basement Tdarr', 'tdarr', true, 'a', 8265, false, '', '', '');
        $holder = new Connection('tdarr_b', 'Attic Tdarr', 'tdarr', true, 'b', 8265, false, '', '', '');
        $blank = new Connection('tdarr_c', 'Spare Tdarr', 'tdarr', true, '', 8265, false, '', '', '');
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getEnabledConnections')->willReturnMap([['tdarr', [$down, $holder, $blank]]]);
        $registry->method('buildConnectionBaseUrl')->willReturnCallback(
            static fn(Connection $connection): string => $connection->address === '' ? '' : 'http://' . $connection->address . ':8265',
        );
        $client = self::createStub(HttpClient::class);
        $client->method('post')->willReturnCallback(function (string $url): array {
            $this->posts[] = ['url' => $url, 'payload' => []];
            if (str_starts_with($url, 'http://a:')) {
                return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'connection refused'];
            }

            return ['ok' => true, 'status' => 200, 'body' => '{"array": [{"originalLibraryFile": {"file": "/media/Movies/Film.mkv"}}]}', 'error' => null];
        });
        $sut = new TdarrProcessor(new \App\Core\Utils\SystemMonotonicClock(), $this->config(), $registry, self::createStub(LoggerInterface::class), $client);

        self::assertSame([$down, $holder], $sut->connections());
        self::assertSame($holder, $sut->inProgressHolder('/media/Movies/Film.mkv'));
        self::assertSame($down, $sut->failedConnection(EncoderQueueScope::InProgress));
        self::assertSame(['http://a:8265/api/v2/client/staged', 'http://b:8265/api/v2/client/staged'], array_column($this->posts, 'url'));
    }

    public function testNoEnabledTdarrConnectionSendsNoRequest(): void
    {
        $empty = self::createStub(ConnectionRegistry::class);
        $empty->method('getEnabledConnections')->willReturn([]);
        /** @var HttpClient&MockObject $client */
        $client = $this->createMock(HttpClient::class);
        $client->expects($this->never())->method('post');

        $none = new TdarrProcessor(new \App\Core\Utils\SystemMonotonicClock(), $this->config(), $empty, self::createStub(LoggerInterface::class), $client);

        self::assertSame([[], false, false], [$none->connections(), $none->isFileBeingProcessed('/media/Movies/Film.mkv'), $none->lastRefreshFailed()]);
    }

    /** A Tdarr in a container reports its own mount path, which the connection's mappings translate. */
    public function testAContainerPathMatchesThroughTheConnectionsPathMappings(): void
    {
        $connection = new Connection('tdarr', 'Tdarr', 'tdarr', true, 'tdarr', 8265, false, '', '', '', [
            ['remote' => '/mnt/media', 'local' => 'Z:/'],
        ]);
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getEnabledConnections')->willReturn([$connection]);
        $registry->method('buildConnectionBaseUrl')->willReturn('http://tdarr:8265');
        $client = $this->clientReturning([], [['file' => '/mnt/media/Movies/Ep.mkv']]);
        $sut = new TdarrProcessor(new \App\Core\Utils\SystemMonotonicClock(), $this->config(3600), $registry, self::createStub(LoggerInterface::class), $client);

        self::assertTrue($sut->isFileBeingProcessed('Z:\\Movies\\Ep.mkv'));
        self::assertFalse($sut->isFileBeingProcessed('/mnt/media/Movies/Ep.mkv'));
    }

    public function testStagedFallsBackToIdWhenOriginalLibraryFileMissing(): void
    {
        $client = $this->clientReturning(
            [['_id' => '/media/Movies/FromId.mkv']],
            [],
        );
        $sut = new TdarrProcessor(new \App\Core\Utils\SystemMonotonicClock(), $this->config(), $this->registry('http://tdarr:8265'), self::createStub(LoggerInterface::class), $client);

        self::assertTrue($sut->isFileBeingProcessed('/media/Movies/FromId.mkv'));
    }

    public function testWrapsPayloadUnderDataKeyAndPostsBothEndpoints(): void
    {
        $client = $this->clientReturning([], []);
        $sut = new TdarrProcessor(new \App\Core\Utils\SystemMonotonicClock(), $this->config(), $this->registry('http://tdarr:8265/'), self::createStub(LoggerInterface::class), $client);

        $sut->isFileBeingProcessed('/media/Movies/Film.mkv');

        // Trailing slash trimmed, both verified endpoints hit, body wrapped as { data:... }.
        self::assertSame('http://tdarr:8265/api/v2/client/staged', $this->posts[0]['url']);
        self::assertSame('http://tdarr:8265/api/v2/client/status-tables', $this->posts[1]['url']);
        self::assertArrayHasKey('data', $this->posts[0]['payload']);
        $data = $this->posts[0]['payload']['data'];
        self::assertIsArray($data);
        self::assertArrayHasKey('start', $data);
        self::assertSame(200, $data['pageSize']);
    }

    public function testCachesAcrossCallsWithinTtl(): void
    {
        $client = $this->clientReturning(
            [['originalLibraryFile' => ['file' => '/media/Movies/Film.mkv']]],
            [],
        );
        // ttl > 0 with a cached timestamp → the second call must not re-fetch.
        $sut = new TdarrProcessor(new \App\Core\Utils\SystemMonotonicClock(), $this->config(3600), $this->registry('http://tdarr:8265'), self::createStub(LoggerInterface::class), $client);

        $sut->isFileBeingProcessed('/media/Movies/Film.mkv');
        $countAfterFirst = count($this->posts);
        $sut->isFileBeingProcessed('/media/Movies/Other.mkv');

        self::assertSame($countAfterFirst, count($this->posts));
    }

    //
    // Outage handling. "no answer" must never be stored as "nothing queued"
    //

    /**
     * A client whose post() fails (empty body, as HttpClient reports a connection
     * error). The shape of a Tdarr that is down or restarting.
     *
     * @return HttpClient&MockObject
     */
    private function failingClient(): HttpClient
    {
        /** @var HttpClient&MockObject $client */
        $client = self::createStub(HttpClient::class);
        $client->method('post')->willReturnCallback(
            function (string $url, array $headers, array $jsonBody = []): array {
                $this->posts[] = ['url' => $url, 'payload' => $jsonBody];
                return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'connection refused'];
            },
        );

        return $client;
    }

    public function testAFailedFetchIsReportableInsteadOfLookingLikeAnEmptyQueue(): void
    {
        $sut = new TdarrProcessor(new \App\Core\Utils\SystemMonotonicClock(), $this->config(3600), $this->registry('http://tdarr:8265'), self::createStub(LoggerInterface::class), $this->failingClient());

        self::assertFalse($sut->isFileBeingProcessed('/media/Movies/Film.mkv'));
        self::assertTrue(
            $sut->lastRefreshFailed(),
            'the false above means "we could not check", and the caller must be able to tell',
        );
    }

    public function testAHealthyFetchReportsNoFailure(): void
    {
        $sut = new TdarrProcessor(new \App\Core\Utils\SystemMonotonicClock(), $this->config(3600), $this->registry('http://tdarr:8265'), self::createStub(LoggerInterface::class), $this->clientReturning([], []));

        $sut->isFileBeingProcessed('/media/Movies/Film.mkv');

        self::assertFalse($sut->lastRefreshFailed());
    }

    public function testNoTdarrConfiguredIsACompleteAnswerNotAFailure(): void
    {
        $sut = new TdarrProcessor(new \App\Core\Utils\SystemMonotonicClock(), $this->config(3600), $this->registry('   '), self::createStub(LoggerInterface::class), self::createStub(HttpClient::class));

        $sut->isFileBeingProcessed('/media/Movies/Film.mkv');

        self::assertFalse(
            $sut->lastRefreshFailed(),
            '"no Tdarr configured" genuinely means nothing is queued — that is knowledge, not blindness',
        );
    }

    /**
     * The original bug: a failed refresh stored empty sets and stamped a full TTL,
     * so a Tdarr blip turned into a whole cache window of confident "this file is
     * free". The known-good snapshot must survive an outage.
     */
    public function testAFailedRefreshKeepsTheLastKnownGoodQueueInsteadOfEmptyingIt(): void
    {
        /** @var HttpClient&MockObject $client */
        $client = self::createStub(HttpClient::class);
        $client->method('post')->willReturnCallback(
            function (string $url, array $headers, array $jsonBody = []): array {
                $this->posts[] = ['url' => $url, 'payload' => $jsonBody];
                // One refresh hits both endpoints, so posts 1-2 are the healthy
                // snapshot and everything after them is the outage.
                if (count($this->posts) > 2) {
                    return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'connection refused'];
                }
                $rows = str_contains($url, '/staged')
                    ? [['originalLibraryFile' => ['file' => '/media/Movies/Film.mkv']]]
                    : [];
                return [
                    'ok'     => true,
                    'status' => 200,
                    'body'   => json_encode(['array' => $rows], JSON_THROW_ON_ERROR),
                    'error'  => null,
                ];
            },
        );

        // ttl 0 → every call re-fetches, so call two lands on the failing client.
        $sut = new TdarrProcessor(new \App\Core\Utils\SystemMonotonicClock(), $this->config(0), $this->registry('http://tdarr:8265'), self::createStub(LoggerInterface::class), $client);

        self::assertTrue($sut->isFileBeingProcessed('/media/Movies/Film.mkv'), 'known-good snapshot');

        self::assertTrue(
            $sut->isFileBeingProcessed('/media/Movies/Film.mkv'),
            'Tdarr going down must not release the files it was already holding',
        );
        self::assertTrue($sut->lastRefreshFailed());
    }

    /**
     * A truncated queue reads as "these files are free", so a mid-pagination
     * failure discards the whole fetch rather than keeping the pages that
     * arrived. Page 1 fills exactly one pageSize (200) so pagination continues
     * into a page 2 that fails.
     */
    public function testAFailedPageDiscardsTheWholeFetchRatherThanTrustingAPartialQueue(): void
    {
        $firstPage = [];
        for ($i = 0; $i < 200; $i++) {
            $firstPage[] = ['originalLibraryFile' => ['file' => '/media/Movies/Film' . $i . '.mkv']];
        }

        /** @var HttpClient&MockObject $client */
        $client = self::createStub(HttpClient::class);
        $client->method('post')->willReturnCallback(
            function (string $url, array $headers, array $jsonBody = []) use ($firstPage): array {
                $start = 0;
                if (isset($jsonBody['data']) && is_array($jsonBody['data'])) {
                    $start = Cast::toInt($jsonBody['data']['start'] ?? 0);
                }
                if ($start > 0) {
                    return ['ok' => false, 'status' => 500, 'body' => '', 'error' => 'boom'];
                }
                return [
                    'ok'     => true,
                    'status' => 200,
                    'body'   => json_encode(['array' => $firstPage], JSON_THROW_ON_ERROR),
                    'error'  => null,
                ];
            },
        );

        $sut = new TdarrProcessor(new \App\Core\Utils\SystemMonotonicClock(), $this->config(3600), $this->registry('http://tdarr:8265'), self::createStub(LoggerInterface::class), $client);

        self::assertFalse($sut->isFileBeingProcessed('/media/Movies/Film0.mkv'));
        self::assertTrue($sut->lastRefreshFailed(), 'a half-read queue is no answer at all');
    }

    /**
     * The prefix fallback is a deliberate near-match, but on a short stem it is
     * mostly coincidence. "ep" would claim every "episode.…" in the queue.
     */
    public function testTheBasenamePrefixFallbackIgnoresVeryShortStems(): void
    {
        $client = $this->clientReturning(
            [['originalLibraryFile' => ['file' => '/staging/ep01.remux.mkv']]],
            [],
        );
        $sut = new TdarrProcessor(new \App\Core\Utils\SystemMonotonicClock(), $this->config(), $this->registry('http://tdarr:8265'), self::createStub(LoggerInterface::class), $client);

        self::assertFalse($sut->isFileBeingProcessed('/media/TV/ep01.mkv'));
    }

    //
    // Outage retry pacing. A failed attempt is not free, so it must back off
    //

    /**
     * A processor whose clock the test drives, so the refresh/backoff schedule
     * can be asserted without real sleeps.
     */
    private function processorWithClock(HttpClient $client, int $ttl = 0): TdarrProcessor
    {
        $this->clock = new SettableMonotonicClock(1_000_000.0);

        return new TdarrProcessor($this->clock, $this->config($ttl), $this->registry('http://tdarr:8265'), self::createStub(LoggerInterface::class), $client);
    }

    /** The production processor retries failed refreshes on the injected monotonic clock. */
    public function testInjectedMonotonicClockControlsRetryExpiry(): void
    {
        $clock = new SettableMonotonicClock(0.0);
        $processor = new TdarrProcessor(
            $clock,
            $this->config(3600),
            $this->registry('http://tdarr:8265'),
            self::createStub(LoggerInterface::class),
            $this->failingClient(),
        );
        $processor->isFileBeingProcessed('/media/Film.mkv');
        $requests = count($this->posts);
        self::assertGreaterThan(0, $requests);
        $clock->advance(\App\Config\SettingsRegistry::FILE_USE_REMOTE_RETRY_SECONDS - 0.25);
        $processor->isFileBeingProcessed('/media/Film.mkv');
        self::assertCount($requests, $this->posts);
        $clock->advance(0.25);
        $processor->isFileBeingProcessed('/media/Film.mkv');
        self::assertCount(2 * $requests, $this->posts);
    }

    /**
     * Every failed attempt blocks the caller for up to the HTTP timeout, so even
     * a ttl of 0 ("no caching") must not mean re-dialing a dead Tdarr per file.
     */
    public function testAFailedRefreshIsNotRetriedImmediatelyEvenWithTtlZero(): void
    {
        $sut = $this->processorWithClock($this->failingClient(), 0);

        $sut->isFileBeingProcessed('/media/Movies/Film.mkv');
        $countAfterFirst = count($this->posts);
        $sut->isFileBeingProcessed('/media/Movies/Film.mkv');

        self::assertSame(
            $countAfterFirst,
            count($this->posts),
            'the second call landed inside the retry window and must not re-dial a dead Tdarr',
        );
    }

    public function testConsecutiveFailuresDoubleTheRetryWaitUpToTheCap(): void
    {
        $sut = $this->processorWithClock($this->failingClient(), 0);

        // Walk the schedule: after N failed refreshes the next attempt is due
        // base×2^(N-1) later, capped. Just before each boundary nothing fires;
        // at the boundary exactly one refresh attempt does.
        $expectedWaits = [10, 20, 40, 80, 120, 120];
        foreach ($expectedWaits as $i => $wait) {
            $attemptsBefore = count($this->posts);
            $sut->isFileBeingProcessed('/media/Movies/Film.mkv');
            self::assertGreaterThan($attemptsBefore, count($this->posts), "failure #" . ($i + 1) . " re-dialed");

            $attemptsAfter = count($this->posts);
            $this->clock->advance($wait - 1);
            $sut->isFileBeingProcessed('/media/Movies/Film.mkv');
            self::assertSame($attemptsAfter, count($this->posts), "wait #" . ($i + 1) . " should still be backing off at {$wait}s - 1");

            $this->clock->advance(1);
        }
    }

    public function testASuccessfulRefreshResetsTheBackoffToTheBaseWait(): void
    {
        /** @var HttpClient&MockObject $client */
        $client = self::createStub(HttpClient::class);
        $client->method('post')->willReturnCallback(
            function (string $url, array $headers, array $jsonBody = []): array {
                $this->posts[] = ['url' => $url, 'payload' => $jsonBody];
                // Failed refreshes short-circuit after one post, a healthy one
                // makes two (staged + queued): attempts 1-2 are the first outage
                // (posts 1-2), the recovery refresh is posts 3-4, and everything
                // after is the second outage.
                $n = count($this->posts);
                if ($n === 3 || $n === 4) {
                    return ['ok' => true, 'status' => 200, 'body' => json_encode(['array' => []], JSON_THROW_ON_ERROR), 'error' => null];
                }
                return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'connection refused'];
            },
        );

        $sut = $this->processorWithClock($client, 0);

        // Two failures walk the backoff to 20s…
        $sut->isFileBeingProcessed('/media/Movies/Film.mkv');
        $this->clock->advance(10);
        $sut->isFileBeingProcessed('/media/Movies/Film.mkv');

        // …then Tdarr comes back (ttl 0 → the next call refreshes and succeeds)…
        $this->clock->advance(20);
        $sut->isFileBeingProcessed('/media/Movies/Film.mkv');
        self::assertFalse($sut->lastRefreshFailed());

        // …and the next outage starts over at the base wait, not at 40s.
        $sut->isFileBeingProcessed('/media/Movies/Film.mkv');
        $attempts = count($this->posts);
        $this->clock->advance(10);
        $sut->isFileBeingProcessed('/media/Movies/Film.mkv');
        self::assertGreaterThan($attempts, count($this->posts), 'after a recovery the backoff must restart at the base wait');
    }

    /**
     * A downed Tdarr fails the staged fetch after the full HTTP timeout; asking
     * the second endpoint would pay that timeout twice for an answer already
     * known to be incomplete.
     */
    public function testAnOutageDialsOnlyTheFirstEndpointPerAttempt(): void
    {
        $sut = new TdarrProcessor(new \App\Core\Utils\SystemMonotonicClock(), $this->config(3600), $this->registry('http://tdarr:8265'), self::createStub(LoggerInterface::class), $this->failingClient());

        $sut->isFileBeingProcessed('/media/Movies/Film.mkv');

        self::assertCount(1, $this->posts, 'the failed staged fetch must short-circuit the queue fetch');
        self::assertStringContainsString('/staged', $this->posts[0]['url']);
    }

    /**
     * Exhausting the page cap means rows beyond it were never read. The same
     * truncated-queue answer as a mid-pagination failure, and it must be treated
     * identically rather than trusted as complete.
     */
    public function testExhaustingThePageCapIsAFailedFetchNotATruncatedAnswer(): void
    {
        $fullPage = [];
        for ($i = 0; $i < 200; $i++) {
            $fullPage[] = ['originalLibraryFile' => ['file' => '/media/Movies/Film' . $i . '.mkv']];
        }
        $body = json_encode(['array' => $fullPage], JSON_THROW_ON_ERROR);

        /** @var HttpClient&MockObject $client */
        $client = self::createStub(HttpClient::class);
        $client->method('post')->willReturnCallback(
            function (string $url, array $headers, array $jsonBody = []) use ($body): array {
                $this->posts[] = ['url' => $url, 'payload' => $jsonBody];
                // Always a full page → pagination never sees a short page.
                return ['ok' => true, 'status' => 200, 'body' => $body, 'error' => null];
            },
        );

        $sut = new TdarrProcessor(new \App\Core\Utils\SystemMonotonicClock(), $this->config(3600), $this->registry('http://tdarr:8265'), self::createStub(LoggerInterface::class), $client);

        self::assertFalse($sut->isFileBeingProcessed('/media/Movies/Film0.mkv'));
        self::assertTrue($sut->lastRefreshFailed(), 'a queue longer than the page cap is no answer at all');
        self::assertCount(200, $this->posts);
    }

    /** The in-progress level reads the staged list only, never the transcode queue. */
    public function testTheInProgressLevelNeverReadsTheQueue(): void
    {
        $client = $this->clientReturning([['_id' => '/media/Movies/Busy.mkv']], [['file' => '/media/Movies/Waiting.mkv']]);
        $sut = new TdarrProcessor(new \App\Core\Utils\SystemMonotonicClock(), $this->config(3600), $this->registry('http://tdarr:8265'), self::createStub(LoggerInterface::class), $client);

        self::assertTrue($sut->isFileBeingProcessed('/media/Movies/Busy.mkv', EncoderQueueScope::InProgress));
        self::assertFalse($sut->isFileBeingProcessed('/media/Movies/Waiting.mkv', EncoderQueueScope::InProgress));
        self::assertFalse($sut->isFileBeingProcessed('/media/Movies/Busy.mkv', EncoderQueueScope::Off));
        self::assertSame(['http://tdarr:8265/api/v2/client/staged'], array_column($this->posts, 'url'));
    }

    /**
     * A file a worker takes after the first read is seen within the in-progress TTL, even
     * when the cache TTL is an hour, while the queue keeps the cache TTL.
     */
    public function testTheInProgressSetRefreshesOnItsShortTtl(): void
    {
        $staged = [];
        $client = self::createStub(HttpClient::class);
        $client->method('post')->willReturnCallback(
            function (string $url) use (&$staged): array {
                $this->posts[] = ['url' => $url, 'payload' => []];
                $rows = str_contains($url, '/staged') ? $staged : [];
                return ['ok' => true, 'status' => 200, 'body' => json_encode(['array' => $rows], JSON_THROW_ON_ERROR), 'error' => null];
            },
        );
        $sut = $this->processorWithClock($client, 3600);

        self::assertFalse($sut->isFileBeingProcessed('/media/Movies/Late.mkv'));
        $staged = [['_id' => '/media/Movies/Late.mkv']];
        $this->clock->advance(SettingsRegistry::FILE_USE_ENCODER_IN_PROGRESS_TTL_SECONDS - 1);
        self::assertFalse($sut->isFileBeingProcessed('/media/Movies/Late.mkv'));
        $this->clock->advance(1);
        self::assertTrue($sut->isFileBeingProcessed('/media/Movies/Late.mkv'));

        $urls = array_column($this->posts, 'url');
        self::assertCount(2, array_filter($urls, static fn(string $url): bool => str_contains($url, '/staged')));
        self::assertCount(1, array_filter($urls, static fn(string $url): bool => str_contains($url, '/status-tables')));
    }
}
