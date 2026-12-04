<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Contracts;

use PHPUnit\Framework\TestCase;
use Tests\Support\Contracts\ContractFixture;
use Tests\Support\Contracts\ReplayHttpClient;

/**
 * The replay transport. Its whole value is that it answers ONE url. The one a live server
 * was actually asked. So the contract tests around it are testing the request production
 * builds and not merely the parsing of a body someone handed over.
 */
final class ReplayHttpClientTest extends TestCase
{
    public function testARecordedRequestIsAnsweredWithItsRecordedBodyAndStatus(): void
    {
        $client = new ReplayHttpClient([self::fixture('GET', 'http://sonarr.fixture/api/v3/tag', ['id' => 1])]);

        $response = $client->get('http://sonarr.fixture/api/v3/tag');

        self::assertTrue($response['ok']);
        self::assertSame(200, $response['status']);
        self::assertSame('{"id":1}', $response['body']);
        self::assertSame(['GET http://sonarr.fixture/api/v3/tag'], $client->servedRequests());
    }

    /**
     *  The point of the class. A URL with no recording is a transport failure and is
     * named. A transport that answered anything would let a client whose request drifted
     * pass every assertion downstream.
     */
    public function testAnUnrecordedRequestFailsAndIsNamed(): void
    {
        $client = new ReplayHttpClient([self::fixture('GET', 'http://sonarr.fixture/api/v3/tag', [])]);

        $response = $client->get('http://sonarr.fixture/api/v3/series');

        self::assertFalse($response['ok']);
        self::assertSame(0, $response['status']);
        self::assertSame(['GET http://sonarr.fixture/api/v3/series'], $client->unmatchedRequests());
        self::assertSame([], $client->servedRequests());
    }

    /**
     * Matching is exact, including the query string: `?type=1&start=0` and `?start=0&type=1`
     * are different requests to a server and must be different here.
     */
    public function testTheQueryStringIsPartOfTheMatch(): void
    {
        $client = new ReplayHttpClient([
            self::fixture('GET', 'http://plex.fixture/all?start=0&size=3', ['page' => 1]),
        ]);

        self::assertFalse($client->get('http://plex.fixture/all?size=3&start=0')['ok']);
        self::assertTrue($client->get('http://plex.fixture/all?start=0&size=3')['ok']);
    }

    public function testTheMethodIsPartOfTheMatch(): void
    {
        $client = new ReplayHttpClient([self::fixture('GET', 'http://sonarr.fixture/api/v3/series/1', [])]);

        self::assertFalse($client->request('DELETE', 'http://sonarr.fixture/api/v3/series/1')['ok']);
        self::assertSame(['DELETE http://sonarr.fixture/api/v3/series/1'], $client->unmatchedRequests());
    }

    /**
     * The concurrent path answers with the CALLER's keys, one entry per URL, because
     * callers line those up with their own titles by index and a gap would shift every one
     * of them onto the wrong record.
     */
    public function testTheConcurrentPathKeepsTheCallersKeysIncludingForMisses(): void
    {
        $client = new ReplayHttpClient([self::fixture('GET', 'http://lidarr.fixture/track?albumId=7', [['id' => 1]])]);

        $responses = $client->getConcurrent([
            7 => 'http://lidarr.fixture/track?albumId=7',
            9 => 'http://lidarr.fixture/track?albumId=9',
        ]);

        self::assertSame([7, 9], array_keys($responses));
        self::assertTrue($responses[7]['ok']);
        self::assertFalse($responses[9]['ok']);
    }

    /**
     * The streamed path leaves the body in the sink and returns it empty, exactly as the
     * real transport does. A caller that read it from the response would work here and
     * fail in production.
     */
    public function testTheStreamedPathWritesToTheSinkAndReturnsAnEmptyBody(): void
    {
        $client = new ReplayHttpClient([self::fixture('GET', 'http://radarr.fixture/api/v3/movie', [['id' => 1]])]);
        $sink = fopen('php://temp', 'w+b');
        self::assertIsResource($sink);

        $response = $client->getToStream('http://radarr.fixture/api/v3/movie', $sink);
        rewind($sink);
        $written = stream_get_contents($sink);
        fclose($sink);

        self::assertTrue($response['ok']);
        self::assertSame('', $response['body']);
        self::assertSame('[{"id":1}]', $written);
    }

    public function testAStreamedMissLeavesTheSinkEmpty(): void
    {
        $client = new ReplayHttpClient([]);
        $sink = fopen('php://temp', 'w+b');
        self::assertIsResource($sink);

        $client->getToStream('http://radarr.fixture/api/v3/movie', $sink);
        rewind($sink);
        $written = stream_get_contents($sink);
        fclose($sink);

        self::assertSame('', $written);
    }

    /**
     * A canned answer stands in for a request that cannot be recorded off a live server.
     * a destructive one. It is still keyed by the client's own URL.
     */
    public function testACannedAnswerServesARequestThatCannotBeRecorded(): void
    {
        $client = new ReplayHttpClient([]);
        $client->canned('DELETE', 'http://lidarr.fixture/api/v1/album/7', 200);

        $response = $client->request('DELETE', 'http://lidarr.fixture/api/v1/album/7');

        self::assertTrue($response['ok']);
        self::assertSame([], $client->unmatchedRequests());
        self::assertSame(['DELETE http://lidarr.fixture/api/v1/album/7'], $client->servedRequests());
    }

    public function testANon2xxRecordingIsReplayedAsAFailedResponseRatherThanASuccess(): void
    {
        $client = new ReplayHttpClient([self::fixture('GET', 'http://radarr.fixture/api/v3/importlistexclusion', [], 404)]);

        $response = $client->get('http://radarr.fixture/api/v3/importlistexclusion');

        self::assertFalse($response['ok']);
        self::assertSame(404, $response['status']);
    }

    public function testRecordedResponseHeadersReachTheClient(): void
    {
        $fixture = new ContractFixture(
            'jellyfin',
            'items-count-probe',
            '12.0.0',
            '2026-09-02T00:08:57+00:00',
            'count probe',
            'GET',
            'http://jellyfin.fixture/Items?Limit=0',
            [],
            200,
            ['date' => 'Wed, 02 Sep 2026 00:08:57 GMT'],
            ['TotalRecordCount' => 3],
            false,
            [],
        );
        $client = new ReplayHttpClient([$fixture]);

        $response = $client->get('http://jellyfin.fixture/Items?Limit=0');

        self::assertSame(['date' => 'Wed, 02 Sep 2026 00:08:57 GMT'], $response['headers'] ?? []);
    }

    private static function fixture(string $method, string $url, mixed $body, int $status = 200): ContractFixture
    {
        return new ContractFixture(
            'sonarr',
            'case',
            '4.0.19.3007',
            '2026-09-02T00:07:11+00:00',
            'a recorded exchange',
            $method,
            $url,
            [],
            $status,
            [],
            $body,
            false,
            [],
        );
    }
}
