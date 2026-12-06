<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Plex\EpisodeOrders\PlexMetadataClient;
use App\Connections\Plex\EpisodeOrders\PlexShowOrders;
use App\Core\Http\HttpClient;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\MediaServer\EpisodeOrders\MediaServerShowOrdersRegistry;
use App\MediaServer\EpisodeOrders\OrderServerFactory;
use App\MediaServer\EpisodeOrders\OrderWish;
use App\Web\Services\EpisodeOrderReview;
use App\Web\Services\SetEpisodeOrderPreview;
use Tests\Support\EpisodeOrderDatabaseTest;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\StubConnectionRegistry;

/**
 * Every request an open of the Set Episode Order in Plex dialog sends, counted by host at a
 * stand-in that answers as Plex 1.43.3 and its metadata service do. The first open reads the series
 * from the server and the metadata service. A second open while the kept read holds asks the
 * server for its id and one batch of fingerprints, and asks Plex's metadata service, TMDB, and
 * TheTVDB nothing.
 */
final class SetEpisodeOrderOpenRequestsTest extends EpisodeOrderDatabaseTest
{
    private const string GUID = 'plex://show/5d9c0874705e7a001e6ddd35';

    /** @var list<string> every request, as "host path" */
    private array $requests = [];

    private int $updatedAt = 1_795_570_521;

    public function testASecondOpenAsksTheMetadataServiceTmdbAndTheTvdbNothing(): void
    {
        $this->open();
        $first = $this->byHost();
        self::assertGreaterThan(0, $first['metadata.provider.plex.tv'] ?? 0, 'The first open reads the order from the metadata service.');
        self::assertGreaterThan(0, $first['127.0.0.1:32400'] ?? 0);

        $this->requests = [];
        self::assertSame([], $this->service()->check($this->plex(), [1])->getValue());
        $this->open();

        self::assertSame(['127.0.0.1:32400' => 2], $this->byHost(), 'Only the server is asked, for its id and the fingerprints.');
        self::assertSame(['127.0.0.1:32400 /identity', '127.0.0.1:32400 /library/metadata/900'], $this->requests);
    }

    public function testAnOpenAfterARefreshInPlexReadsTheSeriesAgain(): void
    {
        $this->open();
        $this->updatedAt++;
        $this->requests = [];

        self::assertSame([1], $this->service()->check($this->plex(), [1])->getValue());
        $this->open();

        self::assertGreaterThan(0, $this->byHost()['metadata.provider.plex.tv'] ?? 0);
    }

    private function open(): void
    {
        $read = $this->service()->read($this->plex(), 1, OrderWish::of('order:tvdbDvd'));
        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertSame('', $read->getValue()->problem);
        self::assertNotNull($read->getValue()->plan);
    }

    /** @return array<string, int> */
    private function byHost(): array
    {
        $hosts = array_count_values(array_map(static fn(string $request): string => explode(' ', $request)[0], $this->requests));
        ksort($hosts);

        return $hosts;
    }

    private function plex(): \App\Connections\Registry\Connection
    {
        $connection = $this->service()->connection('plex-1');
        self::assertNotNull($connection);

        return $connection;
    }

    private function service(): SetEpisodeOrderPreview
    {
        $review = self::createStub(EpisodeOrderReview::class);
        $review->method('linesFor')->willReturn(Result::successWithArray([]));

        return $this->preview($review);
    }

    protected function orderServers(): OrderServerFactory
    {
        $http = self::createStub(HttpClient::class);
        $get = function (string $url): array {
            $parts = parse_url($url);
            $host = ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
            $this->requests[] = $host . ' ' . ($parts['path'] ?? '');

            return $this->answer($host, $parts['path'] ?? '', (string) ($parts['query'] ?? ''));
        };
        $http->method('get')->willReturnCallback($get);
        $http->method('getEach')->willReturnCallback(static fn(array $requests): array => array_map(static fn(mixed $request): array => $get(Cast::toString(Cast::toStringKeyedArray($request)['url'] ?? '')), $requests));
        $plex = new PlexShowOrders(new PlexApiClient(new SpyLogger(), $http), new PlexMetadataClient($http));

        return new OrderServerFactory(new MediaServerShowOrdersRegistry(['plex' => $plex]), StubConnectionRegistry::of([$this->connection()]));
    }

    /** @return array{ok: bool, status: int, body: string, error: string|null} */
    private function answer(string $host, string $path, string $query): array
    {
        if ($host === 'metadata.provider.plex.tv') {
            return str_contains($path, '/season-1/')
                ? self::container(['totalSize' => 2, 'Metadata' => [
                    ['ratingKey' => 'e1', 'guid' => 'plex://a', 'title' => 'One', 'parentIndex' => 1, 'index' => 1],
                    ['ratingKey' => 'e2', 'guid' => 'plex://c', 'title' => 'Two', 'parentIndex' => 1, 'index' => 2],
                ]])
                : self::container(['totalSize' => 1, 'Metadata' => [['ratingKey' => 'season-1', 'index' => 1]]]);
        }
        if ($host !== '127.0.0.1:32400') {
            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'No such host.'];
        }

        return match (true) {
            $path === '/identity'                       => self::container(['machineIdentifier' => 'server-a']),
            str_ends_with($path, '/prefs')              => self::container(['Setting' => [['id' => 'showOrdering', 'value' => 'tmdbAiring']]]),
            $path === '/library/all'                    => self::container(['Metadata' => [['ratingKey' => '900']]]),
            $path === '/library/metadata/900'           => self::container(['Metadata' => [[
                'ratingKey' => '900', 'type' => 'show', 'guid' => self::GUID, 'title' => 'Some Show', 'year' => 2019, 'librarySectionID' => 1, 'librarySectionTitle' => 'Library 1',
                'updatedAt' => $this->updatedAt, 'leafCount' => 2,
                'Preferences' => ['Setting' => [['id' => 'showOrdering', 'value' => '', 'enumValues' => ':Library default|tmdbAiring:The Movie Database|tvdbDvd:TheTVDB (DVD)']]],
            ]]]),
            str_ends_with($path, '/allLeaves')          => self::container(['totalSize' => 2, 'Metadata' => [
                ['ratingKey' => '5101', 'guid' => 'plex://a', 'title' => 'One', 'parentIndex' => 1, 'index' => 1, 'Media' => [['Part' => [['file' => '/data/Some Show/S01E01.mkv']]]]],
                ['ratingKey' => '5102', 'guid' => 'plex://b', 'title' => 'Two', 'parentIndex' => 1, 'index' => 2, 'Media' => [['Part' => [['file' => '/data/Some Show/S01E02.mkv']]]]],
            ]]),
            default                                     => ['ok' => false, 'status' => 404, 'body' => '', 'error' => 'Not found: ' . $path . '?' . $query],
        };
    }

    /**
     * @param array<string, mixed> $container
     * @return array{ok: bool, status: int, body: string, error: string|null}
     */
    private static function container(array $container): array
    {
        return ['ok' => true, 'status' => 200, 'body' => (string) json_encode(['MediaContainer' => $container]), 'error' => null];
    }
}
