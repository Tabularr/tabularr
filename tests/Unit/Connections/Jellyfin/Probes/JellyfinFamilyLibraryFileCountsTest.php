<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Jellyfin\Probes;

use App\Config\Model\MediaKind;
use App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient;
use App\Connections\Jellyfin\Probes\JellyfinFamilyLibraryFileCounts;
use App\Connections\Registry\Connection;
use App\Connections\Registry\LibraryFileCount;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\TestCase;

/** Each Jellyfin or Emby library is counted by its item totals, and a library of another kind is left out. */
final class JellyfinFamilyLibraryFileCountsTest extends TestCase
{
    public function testEachLibraryIsCountedByTheTotalsOfItsFileAndTitleTypes(): void
    {
        $asked = [];
        $client = self::createStub(JellyfinFamilyApiClient::class);
        $client->method('getLibraries')->willReturn(Result::successWithArray([
            ['Name' => 'Movies', 'CollectionType' => 'movies', 'ItemId' => 'm', 'Locations' => ['/data/movies']],
            ['Name' => 'Shows', 'CollectionType' => 'tvshows', 'ItemId' => 's', 'Locations' => ['/data/tv', '/data/tv-hq']],
            ['Name' => 'Music', 'CollectionType' => 'music', 'ItemId' => 'a', 'Locations' => ['/data/music']],
            ['Name' => 'Mixed', 'CollectionType' => '', 'ItemId' => 'x', 'Locations' => ['/data/mixed']],
        ]));
        $totals = ['m:Movie' => 812, 's:Episode' => 9120, 's:Series' => 301, 'a:Audio' => 40200, 'a:MusicAlbum' => 2900];
        $client->method('probeLibraryTotal')->willReturnCallback(
            static function (string $baseUrl, string $token, string $parentId, array $itemTypes) use (&$asked, $totals): Result {
                self::assertCount(1, $itemTypes);
                $type = is_string($itemTypes[0] ?? null) ? $itemTypes[0] : '';
                $asked[] = $baseUrl . ' ' . $parentId . ':' . $type;
                return Result::successWithArray(['total' => $totals[$parentId . ':' . $type], 'server_time' => null]);
            },
        );

        $counts = (new JellyfinFamilyLibraryFileCounts($client, self::createStub(ResultHandler::class)))->count($this->connection(), static fn(array $folders): bool => true);

        self::assertTrue($counts->isSuccess(), $counts->getMessage());
        self::assertEquals([
            new LibraryFileCount('Movies', MediaKind::Movie, ['/data/movies'], 812, 812),
            new LibraryFileCount('Shows', MediaKind::Series, ['/data/tv', '/data/tv-hq'], 9120, 301),
            new LibraryFileCount('Music', MediaKind::Music, ['/data/music'], 40200, 2900),
        ], $counts->getValue());
        self::assertSame(array_map(static fn(string $item): string => 'http://jellyfin.test:8096 ' . $item, ['m:Movie', 's:Episode', 's:Series', 'a:Audio', 'a:MusicAlbum']), $asked);
    }

    public function testALibraryTheCallerDoesNotWantCostsNoCountRequest(): void
    {
        $client = $this->createMock(JellyfinFamilyApiClient::class);
        $client->method('getLibraries')->willReturn(Result::successWithArray([
            ['Name' => 'Movies', 'CollectionType' => 'movies', 'ItemId' => 'm', 'Locations' => ['/data/movies']],
            ['Name' => 'Shows', 'CollectionType' => 'tvshows', 'ItemId' => 's', 'Locations' => ['/data/tv']],
        ]));
        $client->expects(self::once())->method('probeLibraryTotal')->willReturn(Result::successWithArray(['total' => 812, 'server_time' => null]));

        $counts = (new JellyfinFamilyLibraryFileCounts($client, self::createStub(ResultHandler::class)))
            ->count($this->connection(), static fn(array $folders): bool => $folders === ['/data/movies']);

        self::assertTrue($counts->isSuccess(), $counts->getMessage());
        self::assertEquals([new LibraryFileCount('Movies', MediaKind::Movie, ['/data/movies'], 812, 812)], $counts->getValue());
    }

    public function testALibraryWhoseCountFailedIsLeftOutAndAFailedListFails(): void
    {
        $client = self::createStub(JellyfinFamilyApiClient::class);
        $client->method('getLibraries')->willReturn(Result::successWithArray([
            ['Name' => 'Movies', 'CollectionType' => 'movies', 'ItemId' => 'm', 'Locations' => ['/data/movies']],
            ['Name' => 'Shows', 'CollectionType' => 'tvshows', 'ItemId' => 's', 'Locations' => ['/data/tv']],
        ]));
        $client->method('probeLibraryTotal')->willReturnCallback(
            static fn(string $baseUrl, string $token, string $parentId): Result => $parentId === 's'
                ? Result::runtimeFailure('HTTP 500')
                : Result::successWithArray(['total' => 3, 'server_time' => null]),
        );
        $reader = new JellyfinFamilyLibraryFileCounts($client, self::createStub(ResultHandler::class));

        self::assertEquals([new LibraryFileCount('Movies', MediaKind::Movie, ['/data/movies'], 3, 3)], $reader->count($this->connection(), static fn(array $folders): bool => true)->getValue());

        $down = self::createStub(JellyfinFamilyApiClient::class);
        $down->method('getLibraries')->willReturn(Result::runtimeFailure('Connection refused'));
        self::assertTrue((new JellyfinFamilyLibraryFileCounts($down, self::createStub(ResultHandler::class)))->count($this->connection(), static fn(array $folders): bool => true)->isFailure());
    }

    private function connection(): Connection
    {
        return new Connection('jellyfin_main', 'Jellyfin', 'jellyfin', true, 'jellyfin.test', 8096, false, '', 'key-for-a-test', '');
    }
}
