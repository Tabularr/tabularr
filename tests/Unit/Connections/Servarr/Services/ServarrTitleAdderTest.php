<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Services;

use App\Config\Model\MediaKind;
use App\Config\Model\SonarrSeriesType;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrQualityProfileClient;
use App\Connections\Servarr\Clients\ServarrTitleAddClient;
use App\Connections\Servarr\Services\ServarrConnectionContextFactory;
use App\Connections\Servarr\Services\ServarrTitleAdder;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Utils\ResultHandler;
use App\MediaManager\Models\MediaManagerAddDestination;
use App\MediaManager\Models\MediaManagerTitleAddition;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/**
 * Adds titles through a Sonarr, Radarr and Lidarr answered by a scripted HTTP client, and
 * checks what each add sends.
 */
final class ServarrTitleAdderTest extends TestCase
{
    use AssertsResults;

    /** @var array<string, string> Response bodies by URL path and query. */
    private array $answers = [];

    /** @var list<array{url: string, body: array<mixed>}> */
    private array $posts = [];

    public function testASeriesIsAddedUnderItsMappedRootWithItsProfileAndFolder(): void
    {
        $this->answer('/api/v3/rootfolder', [['path' => '/tv/'], ['path' => '/anime']]);
        $this->answer('/api/v3/qualityprofile', [['id' => 4, 'name' => 'HD-1080p'], ['id' => 7, 'name' => 'Anime Any']]);
        $this->answer('/api/v3/series/lookup?term=tvdb%3A81189', [['title' => 'Breaking Bad', 'tvdbId' => 81189, 'seriesType' => 'standard', 'seasons' => []]]);
        $adder = $this->adder('sonarr', [['remote' => '/tv', 'local' => '/media/Series/TV']]);

        $added = $adder->add($this->destination($adder), new MediaManagerTitleAddition(
            MediaKind::Series,
            'Breaking Bad',
            '/media/Series/TV/Breaking Bad (2008)',
            'hd-1080P',
            true,
            false,
            tvdbId: 81189,
            seasonFolders: false,
        ), false);

        self::assertSame(55, self::assertSucceeded($added));
        self::assertCount(1, $this->posts);
        $body = $this->posts[0]['body'];
        self::assertStringEndsWith('/api/v3/series', $this->posts[0]['url']);
        self::assertSame(4, $body['qualityProfileId'], 'The profile is matched by name without regard to case.');
        self::assertSame('/tv/', $body['rootFolderPath'], 'The root folder is sent as Tabularr spells it.');
        self::assertSame('/tv/Breaking Bad (2008)', $body['path']);
        self::assertFalse($body['seasonFolder']);
        self::assertSame('standard', $body['seriesType']);
        self::assertSame(['monitor' => 'all', 'searchForMissingEpisodes' => false, 'searchForCutoffUnmetEpisodes' => false], $body['addOptions']);
    }

    public function testAnAnimeSeriesIsAddedAsAnimeAndWithSearchWhenAsked(): void
    {
        $this->answer('/api/v3/rootfolder', [['path' => '/anime']]);
        $this->answer('/api/v3/qualityprofile', [['id' => 7, 'name' => 'Anime Any']]);
        $this->answer('/api/v3/series/lookup?term=tvdb%3A1', [['title' => 'Other', 'tvdbId' => 2], ['title' => 'Frieren', 'tvdbId' => 1]]);
        $adder = $this->adder('sonarr');

        self::assertSucceeded($adder->add($this->destination($adder), new MediaManagerTitleAddition(
            MediaKind::Series,
            'Frieren',
            '/anime/Frieren',
            'Anime Any',
            false,
            true,
            tvdbId: 1,
            seriesType: SonarrSeriesType::Anime,
        ), false));

        $body = $this->posts[0]['body'];
        self::assertSame('Frieren', $body['title'], 'The record whose id matches is the one added.');
        self::assertSame('anime', $body['seriesType']);
        self::assertFalse($body['monitored']);
        self::assertSame(['monitor' => 'none', 'searchForMissingEpisodes' => true, 'searchForCutoffUnmetEpisodes' => false], $body['addOptions']);
    }

    /** The type Tabularr kept is sent as it is, over the one Sonarr's lookup answers by itself. */
    #[TestWith([SonarrSeriesType::Standard])]
    #[TestWith([SonarrSeriesType::Daily])]
    #[TestWith([SonarrSeriesType::Anime])]
    public function testASeriesIsAddedWithTheTypeItHad(SonarrSeriesType $type): void
    {
        $this->answer('/api/v3/rootfolder', [['path' => '/tv']]);
        $this->answer('/api/v3/qualityprofile', [['id' => 7, 'name' => 'Any']]);
        $this->answer('/api/v3/series/lookup?term=tvdb%3A1', [['title' => 'Show', 'tvdbId' => 1, 'seriesType' => $type === SonarrSeriesType::Standard ? 'anime' : 'standard']]);
        $adder = $this->adder('sonarr');

        self::assertSucceeded($adder->add($this->destination($adder), new MediaManagerTitleAddition(MediaKind::Series, 'Show', '/tv/Show', 'Any', true, false, tvdbId: 1, seriesType: $type), false));

        self::assertSame($type->value, $this->posts[0]['body']['seriesType']);
    }

    public function testATitleTheAppHoldsAlreadyIsANoOpAndSendsNothing(): void
    {
        $this->answer('/api/v3/rootfolder', [['path' => '/movies']]);
        $this->answer('/api/v3/qualityprofile', [['id' => 1, 'name' => 'Any']]);
        $this->answer('/api/v3/movie/lookup?term=tmdb%3A603', [['id' => 12, 'title' => 'The Matrix', 'tmdbId' => 603]]);
        $adder = $this->adder('radarr');

        $added = $adder->add($this->destination($adder), $this->movie(603), false);

        self::assertSame(ResultStatus::NoOp, $added->getStatus());
        self::assertSame('Radarr Main holds The Matrix already.', $added->getMessage());
        self::assertSame([], $this->posts);
    }

    public function testAMovieIsAddedMonitoredWithoutASearch(): void
    {
        $this->answer('/api/v3/rootfolder', [['path' => '/movies']]);
        $this->answer('/api/v3/qualityprofile', [['id' => 1, 'name' => 'Any']]);
        $this->answer('/api/v3/movie/lookup?term=tmdb%3A603', [['title' => 'The Matrix', 'tmdbId' => 603, 'minimumAvailability' => 'tba']]);
        $adder = $this->adder('radarr');

        self::assertSucceeded($adder->add($this->destination($adder), $this->movie(603), false));

        $body = $this->posts[0]['body'];
        self::assertSame('/movies/The Matrix (1999)', $body['path']);
        self::assertSame('released', $body['minimumAvailability']);
        self::assertSame(['monitor' => 'movieOnly', 'searchForMovie' => false], $body['addOptions']);
    }

    public function testADryRunLooksTheTitleUpAndSendsNothing(): void
    {
        $this->answer('/api/v3/rootfolder', [['path' => '/movies']]);
        $this->answer('/api/v3/qualityprofile', [['id' => 1, 'name' => 'Any']]);
        $this->answer('/api/v3/movie/lookup?term=tmdb%3A603', [['title' => 'The Matrix', 'tmdbId' => 603]]);
        $adder = $this->adder('radarr');

        self::assertSame(0, self::assertSucceeded($adder->add($this->destination($adder), $this->movie(603), true)));
        self::assertSame([], $this->posts);
    }

    public function testAMissingProfileOrRootFolderFailsAndSendsNothing(): void
    {
        $this->answer('/api/v3/rootfolder', [['path' => '/films']]);
        $this->answer('/api/v3/qualityprofile', [['id' => 1, 'name' => 'Any']]);
        $this->answer('/api/v3/movie/lookup?term=tmdb%3A603', [['title' => 'The Matrix', 'tmdbId' => 603]]);
        $adder = $this->adder('radarr');
        $destination = $this->destination($adder);

        $noRoot = $adder->add($destination, $this->movie(603), false);
        self::assertTrue($noRoot->isFailure());
        self::assertSame('Radarr Main has no root folder at /movies.', $noRoot->getMessage());

        $noProfile = $adder->add($destination, new MediaManagerTitleAddition(MediaKind::Movie, 'The Matrix', '/films/The Matrix', 'Ultra-HD', true, false, tmdbId: 603), false);
        self::assertTrue($noProfile->isFailure());
        self::assertSame('Radarr Main has no quality profile named Ultra-HD.', $noProfile->getMessage());
        self::assertSame([], $this->posts);
    }

    public function testATitleTheLookupDoesNotFindFails(): void
    {
        $this->answer('/api/v3/rootfolder', [['path' => '/movies']]);
        $this->answer('/api/v3/qualityprofile', [['id' => 1, 'name' => 'Any']]);
        $this->answer('/api/v3/movie/lookup?term=tmdb%3A603', []);
        $adder = $this->adder('radarr');

        $added = $adder->add($this->destination($adder), $this->movie(603), false);

        self::assertSame('Radarr Main found nothing with TMDB ID 603.', $added->getMessage());
    }

    public function testAnArtistIsAddedWithTheRootsMetadataProfileMonitoringOnlyTheNamedAlbums(): void
    {
        $this->answer('/api/v1/rootfolder', [['path' => '/music', 'defaultMetadataProfileId' => 3]]);
        $this->answer('/api/v1/qualityprofile', [['id' => 2, 'name' => 'Lossless']]);
        $this->answer('/api/v1/metadataprofile', [['id' => 1], ['id' => 3]]);
        $this->answer('/api/v1/artist/lookup?term=lidarr%3Aa74b1b7f-71a5-4011-9441-d0b5e4122711', [['artistName' => 'Radiohead', 'foreignArtistId' => 'a74b1b7f-71a5-4011-9441-d0b5e4122711']]);
        $adder = $this->adder('lidarr');

        self::assertSucceeded($adder->add($this->destination($adder), new MediaManagerTitleAddition(
            MediaKind::Music,
            'Radiohead',
            '/music/Radiohead',
            'Lossless',
            true,
            false,
            musicbrainzArtistId: 'A74B1B7F-71A5-4011-9441-D0B5E4122711',
            albumsToMonitor: ['b1392450-e666-3926-a536-22c65f834433'],
        ), false));

        $body = $this->posts[0]['body'];
        self::assertStringEndsWith('/api/v1/artist', $this->posts[0]['url']);
        self::assertSame(3, $body['metadataProfileId']);
        self::assertSame('/music/Radiohead', $body['path']);
        self::assertTrue($body['monitored']);
        self::assertSame([
            'monitor'                => 'all',
            'albumsToMonitor'        => ['b1392450-e666-3926-a536-22c65f834433'],
            'searchForMissingAlbums' => false,
        ], $body['addOptions']);
    }

    public function testAnArtistWithNoMonitoredAlbumIsAddedUnmonitored(): void
    {
        $this->answer('/api/v1/rootfolder', [['path' => '/music', 'defaultMetadataProfileId' => 1]]);
        $this->answer('/api/v1/qualityprofile', [['id' => 2, 'name' => 'Any']]);
        $this->answer('/api/v1/metadataprofile', [['id' => 1]]);
        $this->answer('/api/v1/artist/lookup?term=lidarr%3Aa74b1b7f-71a5-4011-9441-d0b5e4122711', [['artistName' => 'Radiohead', 'foreignArtistId' => 'a74b1b7f-71a5-4011-9441-d0b5e4122711']]);
        $adder = $this->adder('lidarr');

        self::assertSucceeded($adder->add($this->destination($adder), new MediaManagerTitleAddition(
            MediaKind::Music,
            'Radiohead',
            '/music/Radiohead',
            'Any',
            false,
            false,
            musicbrainzArtistId: 'a74b1b7f-71a5-4011-9441-d0b5e4122711',
        ), false));

        $body = $this->posts[0]['body'];
        self::assertFalse($body['monitored']);
        self::assertSame(['monitor' => 'none', 'albumsToMonitor' => [], 'searchForMissingAlbums' => false], $body['addOptions']);
    }

    public function testARefusedAddFailsWithWhatTheAppRefused(): void
    {
        $this->answer('/api/v3/rootfolder', [['path' => '/movies']]);
        $this->answer('/api/v3/qualityprofile', [['id' => 1, 'name' => 'Any']]);
        $this->answer('/api/v3/movie/lookup?term=tmdb%3A603', [['title' => 'The Matrix', 'tmdbId' => 603]]);
        $this->answers['POST /api/v3/movie'] = '[{"propertyName":"Path","errorMessage":"Path is already configured for an existing movie"}]';
        $adder = $this->adder('radarr');

        $added = $adder->add($this->destination($adder), $this->movie(603), false);

        self::assertTrue($added->isFailure());
        self::assertSame('Radarr Main refused the add (HTTP 400): Path is already configured for an existing movie.', $added->getMessage());
    }

    public function testAConnectionThatIsGoneOrOffHasNoDestination(): void
    {
        $adder = $this->adder('sonarr');
        self::assertSame('The connection that held the title is gone from Tabularr.', $adder->destination(99)->getMessage());

        $off = $this->adder('sonarr', enabled: false);
        self::assertSame('Sonarr Main is turned off.', $off->destination(1)->getMessage());
    }

    private function movie(int $tmdbId): MediaManagerTitleAddition
    {
        return new MediaManagerTitleAddition(MediaKind::Movie, 'The Matrix', '/movies/The Matrix (1999)', 'Any', true, false, tmdbId: $tmdbId);
    }

    /** @param array<mixed> $body */
    private function answer(string $path, array $body): void
    {
        $this->answers[$path] = (string) json_encode($body);
    }

    private function destination(ServarrTitleAdder $adder): MediaManagerAddDestination
    {
        return self::assertSucceeded($adder->destination(1));
    }

    /** @param list<array{remote: string, local: string}> $mappings */
    private function adder(string $type, array $mappings = [], bool $enabled = true): ServarrTitleAdder
    {
        $name = ucfirst($type) . ' Main';
        $connection = new Connection('conn-' . $type, $name, $type, $enabled, 'arr.test', 80, false, '', 'key', '', $mappings);
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnections')->willReturn([$connection]);
        $registry->method('buildConnectionBaseUrl')->willReturn('http://arr.test');
        $satellites = self::createStub(MediaManagerSatelliteRepository::class);
        $satellites->method('getConnectionIdByConfigKey')->willReturn(Result::successWithInt(1));

        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(fn(string $url): array => $this->respond('GET', $url, null));
        $http->method('post')->willReturnCallback(fn(string $url, array $headers, array $body): array => $this->respond('POST', $url, $body));
        $logger = self::createStub(LoggerInterface::class);
        $failures = new ServarrFetchFailureTracker();

        return new ServarrTitleAdder(
            $registry,
            new ServarrConnectionContextFactory($registry),
            $satellites,
            new ServarrTitleAddClient($logger, $http, $failures),
            new ServarrQualityProfileClient($logger, $http, $failures),
            new ResultHandler($logger),
        );
    }

    /**
     * @param array<mixed>|null $body
     * @return array{ok: bool, status: int, body: string, error: ?string, errno: int, content_type: string}
     */
    private function respond(string $method, string $url, ?array $body): array
    {
        $path = substr($url, strlen('http://arr.test'));
        if ($method === 'POST') {
            $this->posts[] = ['url' => $url, 'body' => $body ?? []];
            $refusal = $this->answers['POST ' . $path] ?? null;

            return $refusal === null
                ? ['ok' => true, 'status' => 201, 'body' => '{"id":55}', 'error' => null, 'errno' => 0, 'content_type' => 'application/json']
                : ['ok' => false, 'status' => 400, 'body' => $refusal, 'error' => null, 'errno' => 0, 'content_type' => 'application/json'];
        }
        $answer = $this->answers[$path] ?? null;

        return $answer === null
            ? ['ok' => false, 'status' => 404, 'body' => '', 'error' => null, 'errno' => 0, 'content_type' => '']
            : ['ok' => true, 'status' => 200, 'body' => $answer, 'error' => null, 'errno' => 0, 'content_type' => 'application/json'];
    }
}
