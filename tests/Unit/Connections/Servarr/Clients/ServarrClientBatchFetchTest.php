<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Clients;

use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Http\HttpClient;
use App\Core\Models\LogLevel;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\Servarr\ServarrClientProbe;
use Tests\Support\Logging\SpyLogger;

/**
 * {@see \App\Connections\Servarr\Clients\AbstractServarrClient::getJsonArrayBatch()}. The
 * concurrent sibling of `getJsonArray()`.
 *
 * The single-fetch path only ever has to answer "did this one work?", and the global
 * {@see ServarrFetchFailureTracker} counter is enough for that: the sync brackets one
 * title's fetches and withholds its freshness stamp if the count moved. A batch breaks
 * that arrangement, because a count of 1 across N titles says nothing about *which*
 * title. Everything below pins the answer: per-index outcomes, keyed by the caller's own keys.
 * Get it wrong in the generous direction and a partially-failed batch stamps every title fresh,
 * which is the permanent gap the tracker was written to prevent, now N titles wide instead of
 * one.
 */
#[AllowMockObjectsWithoutExpectations]
final class ServarrClientBatchFetchTest extends TestCase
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

    public function testEachIndexIsDecodedOnItsOwn(): void
    {
        $this->httpClient->method('getConcurrent')->willReturn([
            7  => $this->response(body: '[{"id":1}]'),
            9  => $this->response(body: '[]'),
            11 => $this->response(body: '[{"id":2},{"id":3}]'),
        ]);

        $decoded = $this->client()->fetchBatch($this->context(), [
            7  => 'http://lidarr/api/v1/track?albumId=7',
            9  => 'http://lidarr/api/v1/track?albumId=9',
            11 => 'http://lidarr/api/v1/track?albumId=11',
        ]);

        self::assertSame([7, 9, 11], array_keys($decoded));
        self::assertSame([['id' => 1]], $decoded[7]);
        // An empty array is a real answer here exactly as it is for the single fetch: an
        // album with no tracks. Collapsing it to null would withhold a stamp forever.
        self::assertSame([], $decoded[9]);
        self::assertSame([['id' => 2], ['id' => 3]], $decoded[11]);
        self::assertSame(0, $this->fetchFailures->count());
    }

    public function testOnlyTheFailedIndexIsNull(): void
    {
        // The case that matters. Two albums answered, one did not; the caller must be
        // able to keep the two and retry the one. A shape that reported "the batch had a
        // failure" would force it to discard all three or trust all three.
        $this->httpClient->method('getConcurrent')->willReturn([
            7  => $this->response(body: '[{"id":1}]'),
            9  => $this->response(ok: false, status: 0, error: 'Connection refused'),
            11 => $this->response(body: '[{"id":3}]'),
        ]);

        $decoded = $this->client()->fetchBatch($this->context(), [
            7  => 'http://lidarr/api/v1/track?albumId=7',
            9  => 'http://lidarr/api/v1/track?albumId=9',
            11 => 'http://lidarr/api/v1/track?albumId=11',
        ]);

        self::assertSame([['id' => 1]], $decoded[7]);
        self::assertNull($decoded[9]);
        self::assertSame([['id' => 3]], $decoded[11]);
        self::assertSame(1, $this->fetchFailures->count(), 'Exactly one fetch failed.');
        self::assertStringContainsString('Connection refused', implode("\n", $this->logger->messagesAt(LogLevel::Error)));
    }

    public function testAMalformedBodyFailsOnlyItsOwnIndex(): void
    {
        $this->httpClient->method('getConcurrent')->willReturn([
            0 => $this->response(body: '{not json'),
            1 => $this->response(body: '{"page":1}'),
            2 => $this->response(body: '[{"id":9}]'),
        ]);

        $decoded = $this->client()->fetchBatch($this->context(), [
            0 => 'http://lidarr/a',
            1 => 'http://lidarr/b',
            2 => 'http://lidarr/c',
        ]);

        self::assertNull($decoded[0], 'Undecodable JSON is a failed fetch.');
        // A JSON object decodes fine and *is* an array to PHP. The shape check is what
        // rejects it, same as the single path.
        self::assertSame(['page' => 1], $decoded[1]);
        self::assertSame([['id' => 9]], $decoded[2]);
        self::assertSame(1, $this->fetchFailures->count());
    }

    public function testAMissingResponseIsAFailureNotAnAbsentKey(): void
    {
        // The transport promises one response per URL; if it ever broke that promise, the
        // caller must still get an answer for every album it asked about. An absent key
        // is the one outcome that silently reads as "not asked for".
        $this->httpClient->method('getConcurrent')->willReturn([0 => $this->response(body: '[]')]);

        $decoded = $this->client()->fetchBatch($this->context(), [0 => 'http://lidarr/a', 1 => 'http://lidarr/b']);

        self::assertSame([0, 1], array_keys($decoded));
        self::assertNull($decoded[1]);
    }

    public function testASpeculativeBatchLogsWithoutCounting(): void
    {
        // A prefetch has a fallback: the per-item fetch that follows counts its own
        // failure. Counting here too would move the sync's bracket for a title whose data
        // actually arrived, withholding a stamp and re-syncing it on every future scan.
        $this->httpClient->method('getConcurrent')->willReturn([
            0 => $this->response(ok: false, status: 503, error: null),
        ]);

        $decoded = $this->client()->fetchBatch($this->context(), [0 => 'http://lidarr/a'], trackFailures: false);

        self::assertNull($decoded[0]);
        self::assertSame(0, $this->fetchFailures->count(), 'A speculative prefetch must not move the stamp bracket.');
        self::assertStringContainsString(
            'HTTP 503',
            implode("\n", $this->logger->messagesAt(LogLevel::Error)),
            'It still has to be visible in the log.',
        );
    }

    public function testAnEmptyBatchMakesNoRequest(): void
    {
        $this->httpClient->expects(self::never())->method('getConcurrent');

        self::assertSame([], $this->client()->fetchBatch($this->context(), []));
    }

    /** @return array{ok: bool, status: int, body: string, error: ?string, content_type: string} */
    private function response(bool $ok = true, int $status = 200, string $body = '', ?string $error = null): array
    {
        return ['ok' => $ok, 'status' => $status, 'body' => $body, 'error' => $error, 'content_type' => 'application/json'];
    }

    private function context(): ServarrContext
    {
        $meta = ServarrTypeMeta::forType('lidarr');
        self::assertNotNull($meta);

        return new ServarrContext($meta, '/media/Music', 'http://lidarr', 'api-key');
    }

    private function client(): ServarrClientProbe
    {
        return new ServarrClientProbe($this->logger, $this->httpClient, $this->fetchFailures);
    }
}
