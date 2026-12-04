<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Clients;

use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\ScanRequests;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrMonitorClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Http\HttpClient;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\MediaManager\Models\MonitorTarget;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\FakeConnectionModule;
use Tests\Support\Logging\SpyLogger;

/**
 * The monitor endpoints of Sonarr, Radarr and Lidarr, with the request shapes a lab run
 * answered 202 to on 2026-10-04, and a failed read that is never taken for an empty one.
 */
final class ServarrMonitorClientTest extends TestCase
{
    /** @var list<string> */
    private array $gets = [];
    /** @var list<array{url: string, body: array<string, mixed>}> */
    private array $puts = [];
    private int $putStatus = 202;

    /** @return iterable<string, array{string, MonitorTarget, string, string}> */
    public static function monitorEndpoints(): iterable
    {
        yield 'sonarr episodes' => ['sonarr', MonitorTarget::Episode, 'http://arr/api/v3/episode/monitor', 'episodeIds'];
        yield 'radarr movies' => ['radarr', MonitorTarget::Movie, 'http://arr/api/v3/movie/editor', 'movieIds'];
        yield 'lidarr albums' => ['lidarr', MonitorTarget::Album, 'http://arr/api/v1/album/monitor', 'albumIds'];
    }

    #[DataProvider('monitorEndpoints')]
    public function testSetMonitoredPutsTheIdsToTheProductsEndpoint(string $type, MonitorTarget $target, string $url, string $key): void
    {
        $set = $this->client(putStatus: 202)->setMonitored($this->context($type), $target, [58, 59], false);

        self::assertTrue($set->isSuccess(), $set->getMessage());
        self::assertSame([['url' => $url, 'body' => [$key => [58, 59], 'monitored' => false]]], $this->puts);
    }

    public function testARefusedWriteIsAFailureNamingTheItems(): void
    {
        $set = $this->client(putStatus: 500)->setMonitored($this->context('sonarr'), MonitorTarget::Episode, [58], false);

        self::assertTrue($set->isFailure());
        self::assertStringContainsString('could not unmonitor episode 58', $set->getMessage());
    }

    public function testNoIdsSendsNothing(): void
    {
        self::assertTrue($this->client()->setMonitored($this->context('sonarr'), MonitorTarget::Episode, [], false)->isNoOp());
        self::assertSame([], $this->puts);
    }

    public function testReadsAreShapedToWhatTheUnmonitorMatchesOn(): void
    {
        $client = $this->client(bodies: [
            'http://arr/api/v3/episodefile?seriesId=7' => [['id' => 1, 'path' => '/tv/a.mkv', 'size' => 9], ['path' => 'no id']],
            'http://arr/api/v3/episode?seriesId=7' => [['id' => 58, 'episodeFileId' => 1, 'monitored' => true], ['id' => 61, 'monitored' => true]],
            'http://arr/api/v3/movie/3' => ['id' => 3, 'monitored' => false, 'movieFile' => ['id' => 4, 'path' => '/m/a.mkv']],
            'http://arr/api/v1/trackfile?albumId=153' => [['id' => 2, 'path' => '/music/01.mp3', 'albumId' => 153]],
            'http://arr/api/v1/album/153' => ['id' => 153, 'monitored' => true],
        ]);

        self::assertSame([['id' => 1, 'path' => '/tv/a.mkv']], $client->episodeFiles($this->context('sonarr'), 7)->getValue());
        self::assertSame(
            [['id' => 58, 'episodeFileId' => 1, 'monitored' => true], ['id' => 61, 'episodeFileId' => 0, 'monitored' => true]],
            $client->episodes($this->context('sonarr'), 7)->getValue(),
        );
        self::assertSame(['monitored' => false, 'fileId' => 4, 'filePath' => '/m/a.mkv'], $client->movie($this->context('radarr'), 3)->getValue());
        self::assertSame([['id' => 2, 'path' => '/music/01.mp3']], $client->albumTrackFiles($this->context('lidarr'), 153)->getValue());
        self::assertTrue($client->albumMonitored($this->context('lidarr'), 153)->getValue());
    }

    /** A movie with no file answers no file rather than failing. */
    public function testAMovieWithoutAFileAnswersFileIdZero(): void
    {
        $client = $this->client(bodies: ['http://arr/api/v3/movie/3' => ['id' => 3, 'monitored' => true, 'hasFile' => false]]);

        self::assertSame(['monitored' => true, 'fileId' => 0, 'filePath' => ''], $client->movie($this->context('radarr'), 3)->getValue());
    }

    /** A read that failed is a failure, never an empty list the caller would take for no files. */
    public function testAFailedReadIsAFailure(): void
    {
        $client = $this->client();

        self::assertTrue($client->episodeFiles($this->context('sonarr'), 7)->isFailure());
        self::assertTrue($client->albumMonitored($this->context('lidarr'), 153)->isFailure());
        self::assertSame(['http://arr/api/v3/episodefile?seriesId=7', 'http://arr/api/v1/album/153'], $this->gets);
    }

    /** @param array<string, array<mixed>> $bodies Answers by URL; any other URL answers 503. */
    private function client(array $bodies = [], int $putStatus = 202): ServarrMonitorClient
    {
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(function (string $url) use ($bodies): array {
            $this->gets[] = $url;

            return isset($bodies[$url])
                ? ['ok' => true, 'status' => 200, 'body' => (string) json_encode($bodies[$url]), 'error' => null, 'content_type' => 'application/json']
                : ['ok' => false, 'status' => 503, 'body' => '', 'error' => 'unreachable', 'content_type' => ''];
        });
        $this->putStatus = $putStatus;
        $http->method('put')->willReturnCallback($this->recordPut(...));

        return new ServarrMonitorClient(new SpyLogger(), $http, new ServarrFetchFailureTracker());
    }

    /**
     * @param array<int, string> $headers
     * @param array<string, mixed> $body
     * @return array{ok: bool, status: int, body: string, error: null, content_type: string}
     */
    private function recordPut(string $url, array $headers, array $body): array
    {
        $this->puts[] = ['url' => $url, 'body' => $body];

        return ['ok' => $this->putStatus < 300, 'status' => $this->putStatus, 'body' => '[]', 'error' => null, 'content_type' => 'application/json'];
    }

    private function context(string $type): ServarrContext
    {
        $meta = ServarrTypeMeta::forType($type);
        self::assertNotNull($meta);

        return new ServarrContext($meta, '/title', 'http://arr', 'key', 1, 'Main', [], \App\Connections\Registry\ScanRequests::All);
    }

    /** The folder of an episode is its series' path, of a movie its own path, and of an album its artist's path. */
    public function testTheFolderOfAnItemIsReadFromItsOwner(): void
    {
        $episode = $this->client([
            'http://arr/api/v3/episode/5' => ['id' => 5, 'seriesId' => 2],
            'http://arr/api/v3/series/2' => ['id' => 2, 'path' => '/tv/Show'],
        ])->folderOf($this->context('sonarr'), MonitorTarget::Episode, 5);
        $movie = $this->client(['http://arr/api/v3/movie/9' => ['id' => 9, 'path' => '/movies/Film']])
            ->folderOf($this->context('radarr'), MonitorTarget::Movie, 9);
        $album = $this->client([
            'http://arr/api/v1/album/4' => ['id' => 4, 'artistId' => 3],
            'http://arr/api/v1/artist/3' => ['id' => 3, 'path' => '/music/Band'],
        ])->folderOf($this->context('lidarr'), MonitorTarget::Album, 4);

        self::assertTrue($episode->isSuccess() && $movie->isSuccess() && $album->isSuccess());
        self::assertSame(['/tv/Show', '/movies/Film', '/music/Band'], [$episode->getValue(), $movie->getValue(), $album->getValue()]);
    }

    /**
     * No folder is believed from a read that goes unanswered, a record of another id, an owner
     * that goes unread, or a record with no path, so the caller monitors nothing on a guess.
     */
    public function testAFolderIsNotBelievedFromAnAnswerThatIsNotTheItem(): void
    {
        $sonarr = $this->context('sonarr');
        $cases = [
            'nothing answers' => [],
            'another id answers' => ['http://arr/api/v3/episode/5' => ['id' => 6, 'seriesId' => 2]],
            'the series goes unread' => ['http://arr/api/v3/episode/5' => ['id' => 5, 'seriesId' => 2]],
            'the episode names no series' => ['http://arr/api/v3/episode/5' => ['id' => 5]],
            'another series answers' => ['http://arr/api/v3/episode/5' => ['id' => 5, 'seriesId' => 2], 'http://arr/api/v3/series/2' => ['id' => 3, 'path' => '/tv/Other']],
            'the series has no path' => ['http://arr/api/v3/episode/5' => ['id' => 5, 'seriesId' => 2], 'http://arr/api/v3/series/2' => ['id' => 2, 'path' => '']],
        ];
        foreach ($cases as $why => $bodies) {
            self::assertTrue($this->client($bodies)->folderOf($sonarr, MonitorTarget::Episode, 5)->isFailure(), $why);
        }
    }

    public function testFailedWriteMessageUsesTheCatalogLabel(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor('sonarr', ConnectionRole::MediaManager, 'Fake Server', 1234, null, ScanRequests::Off),
        ];
        ConnectionTypes::install([FakeConnectionModule::class]);
        try {
            $result = $this->client(putStatus: 500)->setMonitored($this->context('sonarr'), MonitorTarget::Episode, [58], false);
            self::assertTrue($result->isFailure());
            self::assertStringStartsWith('Fake Server could not unmonitor episode 58:', $result->getMessage());
        } finally {
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        }
    }

    public function testSuccessfulWriteMessageUsesTheCatalogLabel(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor('sonarr', ConnectionRole::MediaManager, 'Fake Server', 1234, null, ScanRequests::Off),
        ];
        ConnectionTypes::install([FakeConnectionModule::class]);
        try {
            $result = $this->client(putStatus: 202)->setMonitored($this->context('sonarr'), MonitorTarget::Episode, [58], false);
            self::assertTrue($result->isSuccess());
            self::assertSame('Fake Server no longer monitors episode 58.', $result->getMessage());
        } finally {
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        }
    }

    public function testFailedFileReadMessageUsesTheCatalogLabel(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor('sonarr', ConnectionRole::MediaManager, 'Fake Server', 1234, null, ScanRequests::Off),
        ];
        ConnectionTypes::install([FakeConnectionModule::class]);
        try {
            $result = $this->client()->episodeFiles($this->context('sonarr'), 7);
            self::assertTrue($result->isFailure());
            self::assertSame('Fake Server did not answer with the files of series 7.', $result->getMessage());
        } finally {
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        }
    }

}
