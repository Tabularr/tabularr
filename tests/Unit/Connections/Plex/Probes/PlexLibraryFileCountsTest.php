<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Plex\Probes;

use App\Config\Model\MediaKind;
use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Plex\Probes\PlexLibraryFileCounts;
use App\Connections\Registry\Connection;
use App\Connections\Registry\LibraryFileCount;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\TestCase;

/** Each Plex section is counted by its item totals, one item asked for each, and a photo section is left out. */
final class PlexLibraryFileCountsTest extends TestCase
{
    public function testEachSectionIsCountedByTheTotalsOfItsFileAndTitleTypes(): void
    {
        $asked = [];
        $client = self::createStub(PlexApiClient::class);
        $client->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '1', 'type' => 'movie', 'title' => 'Movies', 'Location' => [['path' => '/data/movies']]],
            ['key' => '2', 'type' => 'show', 'title' => 'TV Shows', 'Location' => [['path' => '/data/tv'], ['path' => '/data/tv-hq']]],
            ['key' => '3', 'type' => 'artist', 'title' => 'Music', 'Location' => [['path' => '/data/music']]],
            ['key' => '4', 'type' => 'photo', 'title' => 'Photos', 'Location' => [['path' => '/data/photos']]],
        ]));
        $totals = ['1:1' => 812, '2:4' => 9120, '2:2' => 301, '3:10' => 40200, '3:9' => 2900];
        $client->method('getSectionItems')->willReturnCallback(
            static function (string $baseUrl, string $token, string $key, int $type, int $start, int $size) use (&$asked, $totals): Result {
                $asked[] = [$baseUrl, $key, $type, $start, $size];
                return Result::successWithArray(['items' => [], 'total' => $totals[$key . ':' . $type]]);
            },
        );

        $counts = (new PlexLibraryFileCounts($client, self::createStub(ResultHandler::class)))->count($this->connection(), static fn(array $folders): bool => true);

        self::assertTrue($counts->isSuccess(), $counts->getMessage());
        self::assertEquals([
            new LibraryFileCount('Movies', MediaKind::Movie, ['/data/movies'], 812, 812),
            new LibraryFileCount('TV Shows', MediaKind::Series, ['/data/tv', '/data/tv-hq'], 9120, 301),
            new LibraryFileCount('Music', MediaKind::Music, ['/data/music'], 40200, 2900),
        ], $counts->getValue());
        $u = 'http://plex.test:32400';
        self::assertSame([[$u, '1', 1, 0, 1], [$u, '2', 4, 0, 1], [$u, '2', 2, 0, 1], [$u, '3', 10, 0, 1], [$u, '3', 9, 0, 1]], $asked);
    }

    public function testASectionTheCallerDoesNotWantCostsNoCountRequest(): void
    {
        $client = $this->createMock(PlexApiClient::class);
        $client->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '1', 'type' => 'movie', 'title' => 'Movies', 'Location' => [['path' => '/data/movies']]],
            ['key' => '2', 'type' => 'show', 'title' => 'TV Shows', 'Location' => [['path' => '/data/tv']]],
        ]));
        $client->expects(self::once())->method('getSectionItems')->willReturn(Result::successWithArray(['items' => [], 'total' => 812]));

        $counts = (new PlexLibraryFileCounts($client, self::createStub(ResultHandler::class)))
            ->count($this->connection(), static fn(array $folders): bool => $folders === ['/data/movies']);

        self::assertTrue($counts->isSuccess(), $counts->getMessage());
        self::assertEquals([new LibraryFileCount('Movies', MediaKind::Movie, ['/data/movies'], 812, 812)], $counts->getValue());
    }

    public function testASectionWhoseCountFailedIsLeftOutAndAFailedListFails(): void
    {
        $client = self::createStub(PlexApiClient::class);
        $client->method('getSections')->willReturn(Result::successWithArray([
            ['key' => '1', 'type' => 'movie', 'title' => 'Movies', 'Location' => [['path' => '/data/movies']]],
            ['key' => '2', 'type' => 'show', 'title' => 'TV Shows', 'Location' => [['path' => '/data/tv']]],
        ]));
        $client->method('getSectionItems')->willReturnCallback(
            static fn(string $baseUrl, string $token, string $key): Result => $key === '1'
                ? Result::runtimeFailure('HTTP 500')
                : Result::successWithArray(['items' => [], 'total' => 7]),
        );
        $reader = new PlexLibraryFileCounts($client, self::createStub(ResultHandler::class));

        self::assertEquals([new LibraryFileCount('TV Shows', MediaKind::Series, ['/data/tv'], 7, 7)], $reader->count($this->connection(), static fn(array $folders): bool => true)->getValue());

        $down = self::createStub(PlexApiClient::class);
        $down->method('getSections')->willReturn(Result::runtimeFailure('Connection refused'));
        self::assertTrue((new PlexLibraryFileCounts($down, self::createStub(ResultHandler::class)))->count($this->connection(), static fn(array $folders): bool => true)->isFailure());
    }

    private function connection(): Connection
    {
        return new Connection('plex_main', 'Plex', 'plex', true, 'plex.test', 32400, false, '', 'token-for-a-test', '');
    }
}
