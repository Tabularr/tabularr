<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Clients;

use App\Config\SettingsRegistry;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Http\HttpClient;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\Servarr\ServarrClientProbe;
use Tests\Support\Logging\SpyLogger;

/**
 * Fences {@see AbstractServarrClient}. The shared transport every Sonarr/Radarr/Lidarr
 * client inherits.
 *
 * Two properties carry the whole class, and both fail invisibly.
 *
 * null is not `[]`. Every caller flattens a null return to an empty array, and an
 * empty array is a perfectly ordinary Servarr answer. A series with no episodes, an
 * artist with no track files. So the only thing distinguishing "the server did not
 * answer" from "the server answered with nothing" is that the failure paths return null
 * AND record it on the shared tracker. Lose either and a transient HTTP error reads as
 * "this title genuinely has no episodes."
 *
 * The failure tracker is what withholds the freshness stamp. ServarrSyncService
 * stamps `servarr_updated_at` before fetching a title's components and brackets those
 * fetches with the tracker's count; a non-zero delta withholds the stamp so the next
 * quick sync retries. A failure branch that forgets `recordFailure()` therefore leaves
 * the title looking freshly synced with its satellite rows missing, and the quick sync,
 * which only picks up titles with no satellite row at all, never comes back for it. That
 * is a bug this codebase has already shipped once; it survived until someone ran a manual
 * Force Update. Every failure branch below is pinned against exactly that.
 */
#[AllowMockObjectsWithoutExpectations]
final class AbstractServarrClientTest extends TestCase
{
    private HttpClient&MockObject $httpClient;
    private ServarrFetchFailureTracker $fetchFailures;
    private SpyLogger $logger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->httpClient = $this->createMock(HttpClient::class);
        $this->fetchFailures = new ServarrFetchFailureTracker();
        $this->logger = new SpyLogger();
    }

    // The happy path

    /** A decoded JSON array comes back as-is. */
    public function testASuccessfulFetchReturnsTheDecodedArray(): void
    {
        $this->httpClient->method('get')->willReturn($this->response(body: '[{"id":1},{"id":2}]'));

        self::assertSame([['id' => 1], ['id' => 2]], $this->client()->fetch($this->context(), 'http://sonarr/api/v3/series'));
        self::assertSame(0, $this->fetchFailures->count(), 'A successful fetch must not be recorded as a failure.');
    }

    /**
     * An empty array is a real answer and must survive as one. Collapsing it to null
     * would make "this artist has no track files" look like a transport failure and
     * withhold the freshness stamp forever.
     */
    public function testAnEmptyJsonArrayIsARealAnswerNotAFailure(): void
    {
        $this->httpClient->method('get')->willReturn($this->response(body: '[]'));

        self::assertSame([], $this->client()->fetch($this->context(), 'http://sonarr/api/v3/episode'));
        self::assertSame(0, $this->fetchFailures->count());
    }

    /** The API key travels as Servarr's `X-Api-Key` header, on the URL it was asked for. */
    public function testTheRequestCarriesTheApiKeyHeader(): void
    {
        $this->httpClient->expects($this->once())->method('get')
            ->with('http://sonarr/api/v3/series', ['X-Api-Key: secret-key'])
            ->willReturn($this->response(body: '[]'));

        $this->client()->fetch($this->context(apiKey: 'secret-key'), 'http://sonarr/api/v3/series');
    }

    // Failure branches: null AND a recorded failure, every time

    /** A transport failure. */
    public function testATransportFailureReturnsNullAndIsRecorded(): void
    {
        $this->httpClient->method('get')
            ->willReturn($this->response(ok: false, status: 0, error: 'Connection refused'));

        self::assertNull($this->client()->fetch($this->context(), 'http://sonarr/api/v3/series'));
        self::assertSame(1, $this->fetchFailures->count());
    }

    /** A non-2xx status, which the transport reports without an error string. */
    public function testAnHttpErrorStatusReturnsNullAndIsRecorded(): void
    {
        $this->httpClient->method('get')->willReturn($this->response(ok: false, status: 401));

        self::assertNull($this->client()->fetch($this->context(), 'http://sonarr/api/v3/series'));
        self::assertSame(1, $this->fetchFailures->count());
        self::assertStringContainsString('401', $this->loggedText(), 'The status is the only clue to a 401 vs a 500.');
    }

    /** Malformed JSON. */
    public function testUndecodableJsonReturnsNullAndIsRecorded(): void
    {
        $this->httpClient->method('get')->willReturn($this->response(body: '{"id": 1,'));

        self::assertNull($this->client()->fetch($this->context(), 'http://sonarr/api/v3/series'));
        self::assertSame(1, $this->fetchFailures->count());
    }

    /**
     * Well-formed JSON that is not an array. `json_decode('null')` and `json_decode('5')`
     * both succeed, so without the shape check these would sail past the decode and be
     * handed to a caller that expects a list, or, for the literal `null`, be
     * indistinguishable from the class's own failure signal.
     */
    public function testWellFormedJsonThatIsNotAnArrayIsRejectedAndRecorded(): void
    {
        foreach (['null', '5', '"a string"', 'true'] as $index => $scalarJson) {
            $this->httpClient = $this->createMock(HttpClient::class);
            $this->httpClient->method('get')->willReturn($this->response(body: $scalarJson));
            $client = $this->client();

            self::assertNull(
                $client->fetch($this->context(), 'http://sonarr/api/v3/series'),
                $scalarJson . ' decoded to a non-array and must be rejected.',
            );
            self::assertSame($index + 1, $this->fetchFailures->count(), $scalarJson . ' was not recorded as a failure.');
        }
    }

    /** Every failed fetch adds to the count. The sync reads deltas, not a boolean. */
    public function testEachFailedFetchIncrementsTheCountSeparately(): void
    {
        $this->httpClient->method('get')->willReturn($this->response(ok: false, status: 500));
        $client = $this->client();

        $client->fetch($this->context(), 'http://sonarr/1');
        $client->fetch($this->context(), 'http://sonarr/2');
        $client->fetch($this->context(), 'http://sonarr/3');

        self::assertSame(3, $this->fetchFailures->count());
    }

    // The raw-body half

    /** The raw body is handed back untouched, with no decode attempted. */
    public function testTheRawBodyPathReturnsTheBodyVerbatim(): void
    {
        $this->httpClient->method('get')->willReturn($this->response(body: 'not json at all'));

        self::assertSame('not json at all', $this->client()->fetchRaw($this->context(), 'http://sonarr/api/v3/series'));
        self::assertSame(0, $this->fetchFailures->count(), 'The raw path does not judge the body.');
    }

    /** ...but it still owns the transport failure, tracker included. */
    public function testTheRawBodyPathRecordsTransportFailuresToo(): void
    {
        $this->httpClient->method('get')->willReturn($this->response(ok: false, status: 502));

        self::assertNull($this->client()->fetchRaw($this->context(), 'http://sonarr/api/v3/series'));
        self::assertSame(1, $this->fetchFailures->count());
    }

    // The streaming half

    /**
     * The returned stream is REWOUND. Radarr's bulk catalog is a 165 MB response written
     * straight into this sink; hand it back at EOF and the incremental decoder reads zero
     * bytes, which parses as an empty catalog. Nothing errors. The library just appears
     * to contain no movies.
     */
    public function testTheStreamedBodyComesBackRewoundAndReadable(): void
    {
        $this->httpClient->method('getToStream')->willReturnCallback(
            static function (string $url, $sink): array {
                self::assertIsResource($sink, 'The client must hand the transport an open sink.');
                fwrite($sink, '[{"id":1}]');

                return ['ok' => true, 'status' => 200, 'body' => '', 'error' => null, 'content_type' => 'application/json'];
            },
        );

        $stream = $this->client()->fetchStream($this->context(), 'http://radarr/api/v3/movie');

        self::assertIsResource($stream);
        self::assertSame(0, ftell($stream), 'A sink left at EOF reads as an empty catalog.');
        self::assertSame('[{"id":1}]', stream_get_contents($stream));
        fclose($stream);
    }

    /** The streamed path carries the same API key header. */
    public function testTheStreamedRequestCarriesTheApiKeyHeader(): void
    {
        $captured = [];
        $this->httpClient->method('getToStream')->willReturnCallback(
            static function (string $url, $sink, array $headers) use (&$captured): array {
                $captured = $headers;

                return ['ok' => true, 'status' => 200, 'body' => '', 'error' => null, 'content_type' => 'application/json'];
            },
        );

        $stream = $this->client()->fetchStream($this->context(apiKey: 'bulk-key'), 'http://radarr/api/v3/movie');
        self::assertIsResource($stream);
        fclose($stream);

        self::assertSame(['X-Api-Key: bulk-key'], $captured);
    }

    /**
     * A failed streamed fetch returns null, records the failure, AND closes the sink it
     * opened. The leak is the quiet part: under FrankenPHP worker mode the process never
     * dies, so one abandoned `php://temp` per failed bulk fetch accumulates for the life
     * of the worker. Each able to hold up to the spill threshold in memory.
     */
    public function testAFailedStreamedFetchClosesTheSinkItOpened(): void
    {
        $sink = null;
        $this->httpClient->method('getToStream')->willReturnCallback(
            static function (string $url, $handle) use (&$sink): array {
                $sink = $handle;

                return ['ok' => false, 'status' => 503, 'body' => '', 'error' => 'unavailable', 'content_type' => ''];
            },
        );

        $before = $this->openStreamCount();
        self::assertNull($this->client()->fetchStream($this->context(), 'http://radarr/api/v3/movie'));

        self::assertSame(1, $this->fetchFailures->count());
        // assertIsNotResource() is no good here: PHPUnit still types a closed handle as
        // a resource, so it passes whether or not the sink was closed.
        self::assertSame(
            'resource (closed)',
            get_debug_type($sink),
            'The temporary body stream was left open on the failure path.',
        );
        self::assertSame($before, $this->openStreamCount(), 'A failed streamed fetch leaked a stream.');
    }

    /**
     * The sink spills to disk past the registered threshold rather than holding an
     * arbitrary body in the heap. This is the whole reason the streamed path exists at
     * all, and both wrong answers are silent: `php://memory` never spills, so a 165 MB
     * catalog lands entirely in the heap, and `php://temp` with no `maxmemory` uses
     * PHP's own 2 MB default instead of the registered one. Either way the sync still
     * works, it just costs what this path was written to avoid.
     */
    public function testTheSinkIsATempStreamCappedAtTheRegisteredSpillThreshold(): void
    {
        $captured = [];
        $this->httpClient->method('getToStream')->willReturnCallback(
            static function (string $url, $handle) use (&$captured): array {
                self::assertIsResource($handle);
                $captured = stream_get_meta_data($handle);

                return ['ok' => true, 'status' => 200, 'body' => '', 'error' => null, 'content_type' => 'application/json'];
            },
        );

        $stream = $this->client()->fetchStream($this->context(), 'http://radarr/api/v3/movie');
        self::assertIsResource($stream);
        fclose($stream);

        self::assertSame('TEMP', $captured['stream_type'] ?? null, 'php://memory never spills to disk.');
        self::assertSame(
            'php://temp/maxmemory:' . SettingsRegistry::SERVARR_BULK_BODY_SPILL_BYTES,
            $captured['uri'] ?? null,
            'The spill threshold must come from the registry, not PHP\'s 2 MB default.',
        );
    }

    // Helpers

    /** Every log line this test's logger saw, joined. */
    private function loggedText(): string
    {
        $lines = [];
        foreach ($this->logger->entries as $entry) {
            $lines[] = is_array($entry['message']) ? implode(' ', $entry['message']) : $entry['message'];
        }

        return implode("\n", $lines);
    }

    /** Open stream resources, so a leak on a failure path is measurable rather than assumed. */
    private function openStreamCount(): int
    {
        return count(get_resources('stream'));
    }

    /**
     * @return array{ok: bool, status: int, body: string, error: ?string, content_type: string}
     */
    private function response(bool $ok = true, int $status = 200, string $body = '', ?string $error = null): array
    {
        return ['ok' => $ok, 'status' => $status, 'body' => $body, 'error' => $error, 'content_type' => 'application/json'];
    }

    private function context(string $apiKey = 'api-key'): ServarrContext
    {
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);

        return new ServarrContext($meta, '/media/TV', 'http://sonarr', $apiKey);
    }

    /** Built per call, since the collaborators are wired in at construction time. */
    private function client(): ServarrClientProbe
    {
        return new ServarrClientProbe($this->logger, $this->httpClient, $this->fetchFailures);
    }
}
