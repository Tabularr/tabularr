<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Clients;

use App\Config\SettingsRegistry;
use App\Connections\Servarr\Clients\ServarrCommandClient;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrFilesClient;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Clients\ServarrLookupClient;
use App\Connections\Servarr\Clients\ServarrRenamePreviewClient;
use App\Connections\Servarr\Clients\ServarrTagClient;
use App\Connections\Servarr\Clients\ServarrTitleAddClient;
use App\Connections\Servarr\Clients\SonarrEpisodeClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Http\HttpClient;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\Servarr\ServarrClientProbe;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;
use Tests\Support\Logging\SpyLogger;

/**
 * A read of one title or one setting from Sonarr, Radarr or Lidarr carries its own read limit,
 * so a manager that accepts the connection and never answers costs a task that limit for each
 * title and not the two minutes of any request. A lookup Sonarr or Radarr forwards to its
 * metadata service, a rename preview, and a command keep the limit of any request.
 */
final class ServarrReadLimitTest extends TestCase
{
    public function testTheReadLimitIsShorterThanTheLimitOfAnyRequest(): void
    {
        self::assertLessThan(SettingsRegistry::HTTP_TIMEOUT_SECONDS, SettingsRegistry::SERVARR_READ_TIMEOUT_SECONDS);
        self::assertGreaterThan(SettingsRegistry::HTTP_CONNECT_TIMEOUT_SECONDS, SettingsRegistry::SERVARR_READ_TIMEOUT_SECONDS);
    }

    public function testATitleReadCarriesTheReadLimit(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"id":14}')]);
        $client = new ServarrItemClient($fixture->logger, $fixture->http, new ServarrFetchFailureTracker());
        $client->getItem(self::context(), 14);
        self::assertTrue($client->findItem(self::context(), 14)->isSuccess());

        self::assertCount(2, $fixture->requests);
        foreach ($fixture->requests as $request) {
            self::assertSame(self::readLimit(), $request[3]);
        }
    }

    public function testAListOfOneTitleCarriesTheReadLimit(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('[{"id":1}]')]);
        $tracker = new ServarrFetchFailureTracker();
        (new SonarrEpisodeClient($fixture->logger, $fixture->http, $tracker))->getEpisodes(self::context(), 14);
        (new ServarrFilesClient($fixture->logger, $fixture->http, $tracker))->getFiles(self::context(), 14);
        self::assertTrue((new ServarrTagClient($fixture->logger, $fixture->http, $tracker))->getTagDetail(self::context())->isSuccess());

        self::assertCount(3, $fixture->requests);
        foreach ($fixture->requests as $request) {
            self::assertSame('get', $request[0]);
            self::assertSame(self::readLimit(), $request[3]);
        }
    }

    public function testReadsInFlightTogetherCarryTheReadLimit(): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::exactly(2))->method('getConcurrent')
            ->with(self::anything(), ['X-Api-Key: fixture-key'], self::readLimit())
            ->willReturn([14 => Fixture::response('{"id":14}')]);
        $tracker = new ServarrFetchFailureTracker();
        (new ServarrItemClient(new SpyLogger(), $http, $tracker))->readItems(self::context(), [14]);
        (new ServarrClientProbe(new SpyLogger(), $http, $tracker))->fetchBatch(self::context(), [14 => 'https://fixture.invalid/api/v3/series/14']);
    }

    public function testALookupOrARenamePreviewKeepsTheLimitOfAnyRequest(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('[{"id":11}]')]);
        $failures = new ServarrFetchFailureTracker();
        $item = new ServarrItemClient($fixture->logger, $fixture->http, $failures);
        (new ServarrLookupClient($fixture->logger, $fixture->http, $failures, $item))->getLookupItem(self::context(), '123');
        self::assertTrue((new ServarrTitleAddClient($fixture->logger, $fixture->http, $failures))->lookup(self::context(), 'tvdb:123')->isSuccess());
        (new ServarrRenamePreviewClient($fixture->logger, $fixture->http, $failures))->getPreview(self::context(), 4);

        self::assertCount(3, $fixture->requests);
        foreach ($fixture->requests as $request) {
            self::assertSame(['max_bytes' => SettingsRegistry::SERVARR_RESPONSE_MAX_BYTES, 'timeout' => SettingsRegistry::HTTP_TIMEOUT_SECONDS, 'log_failure' => false], $request[3]);
        }
    }

    public function testACommandKeepsTheLimitOfAnyRequest(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"id":5,"name":"RescanSeries","status":"queued"}')]);
        $sent = (new ServarrCommandClient($fixture->logger, $fixture->http, new ServarrFetchFailureTracker()))->send(self::context(), ['name' => 'RescanSeries']);
        self::assertTrue($sent->isSuccess());

        self::assertCount(1, $fixture->requests);
        self::assertSame('post', $fixture->requests[0][0]);
        $options = $fixture->requests[0][4] ?? [];
        self::assertIsArray($options);
        self::assertArrayNotHasKey('timeout', $options);
    }

    /** @return array{max_bytes: int, timeout: int} */
    private static function readLimit(): array
    {
        return ['max_bytes' => SettingsRegistry::SERVARR_RESPONSE_MAX_BYTES, 'timeout' => SettingsRegistry::SERVARR_READ_TIMEOUT_SECONDS, 'log_failure' => false];
    }

    private static function context(): ServarrContext
    {
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);

        return new ServarrContext($meta, '/media', 'https://fixture.invalid', 'fixture-key');
    }
}
