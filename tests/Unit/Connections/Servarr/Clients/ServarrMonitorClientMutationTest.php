<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Clients;

use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrMonitorClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Http\HttpClient;
use App\MediaManager\Models\MonitorTarget;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;

/** Pins monitor defaults and keeps valid rows after malformed rows. */
final class ServarrMonitorClientMutationTest extends TestCase
{
    public function testEpisodeRowsKeepIdOneAndDefaultMissingFlags(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('[null,{}, {"id":0}, {"id":1}, {"id":2,"monitored":true,"episodeFileId":7}]')]);
        $client = new ServarrMonitorClient($fixture->logger, $fixture->http, new ServarrFetchFailureTracker());
        $result = $client->episodes(self::context('sonarr'), 1);
        self::assertTrue($result->isSuccess());
        self::assertSame([['id' => 1, 'episodeFileId' => 0, 'monitored' => false], ['id' => 2, 'episodeFileId' => 7, 'monitored' => true]], $result->getValue());
    }

    public function testFileRowsContinueAfterAnInvalidId(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('[null,{}, {"id":0}, {"id":1,"path":"/one"}, {"id":2,"path":"/two"}]')]);
        $client = new ServarrMonitorClient($fixture->logger, $fixture->http, new ServarrFetchFailureTracker());
        $result = $client->albumTrackFiles(self::context('lidarr'), 1);
        self::assertTrue($result->isSuccess());
        self::assertSame([['id' => 1, 'path' => '/one'], ['id' => 2, 'path' => '/two']], $result->getValue());
    }

    public function testMissingMonitoredFlagsDefaultToFalse(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{}')]);
        $client = new ServarrMonitorClient($fixture->logger, $fixture->http, new ServarrFetchFailureTracker());
        $movie = $client->movie(self::context('radarr'), 1);
        self::assertTrue($movie->isSuccess());
        self::assertSame(['monitored' => false, 'fileId' => 0, 'filePath' => ''], $movie->getValue());
        $album = $client->albumMonitored(self::context('lidarr'), 1);
        self::assertTrue($album->isSuccess());
        self::assertFalse($album->getValue());
    }

    public function testSuccessMessagesDescribeBothMonitorDirections(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response()]);
        $client = new ServarrMonitorClient($fixture->logger, $fixture->http, new ServarrFetchFailureTracker());
        self::assertSame('Sonarr monitors episode 1, 2.', $client->setMonitored(self::context('sonarr'), MonitorTarget::Episode, [1, 2], true)->getMessage());
        self::assertSame('Sonarr no longer monitors episode 1, 2.', $client->setMonitored(self::context('sonarr'), MonitorTarget::Episode, [1, 2], false)->getMessage());
    }

    private static function context(string $type): ServarrContext
    {
        $meta = ServarrTypeMeta::forType($type);
        self::assertNotNull($meta);
        return new ServarrContext($meta, '/media', 'https://fixture.invalid', 'key');
    }
}
