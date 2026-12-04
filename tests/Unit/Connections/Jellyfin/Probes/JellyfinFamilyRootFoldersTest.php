<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Jellyfin\Probes;

use App\Config\Model\MediaKind;
use App\Connections\Jellyfin\Probes\JellyfinFamilyRootFolders;
use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\HeldLibrary;
use App\Core\Http\HttpClient;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;

/** The Jellyfin family root folder reader reads the flat `Locations` strings of every virtual folder. */
final class JellyfinFamilyRootFoldersTest extends TestCase
{
    public function testItReadsTheLocationsOfEveryVirtualFolder(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('[{"Locations":["/movies","/tv"]},{"Locations":["/tv"]}]')]);
        $reader = new JellyfinFamilyRootFolders();
        $result = (new ConnectionHttp($fixture->http, $fixture->logger))->rootsFor($reader, $reader->request('emby', 'http://fixture.invalid', 'key'));

        self::assertTrue($result->isSuccess());

        self::assertSame(
            [['jellyfin', 'emby'], ['/movies', '/tv'], 'http://fixture.invalid/Library/VirtualFolders'],
            [$reader->types(), $result->getValue(), $fixture->requests[0][1]],
        );
    }

    public function testARefusedKeyNamesTheMediaServer(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{}', 403)]);
        $reader = new JellyfinFamilyRootFolders();
        $result = (new ConnectionHttp($fixture->http, $fixture->logger))->rootsFor($reader, $reader->request('jellyfin', 'http://fixture.invalid', 'key'));

        self::assertSame([true, 'The media server rejected the API key.'], [$result->isFailure(), $result->getMessage()]);
    }

    /** Each virtual folder is a library of its collection type, a mixed one has no kind, and photos are left out. */
    public function testEachVirtualFolderIsALibraryOfItsCollectionType(): void
    {
        $result = (new JellyfinFamilyRootFolders())->libraries([
            ['Name' => 'Shows', 'CollectionType' => 'tvshows', 'Locations' => ['/tv']],
            ['Name' => 'Photos', 'CollectionType' => 'photos', 'Locations' => ['/photos']],
            ['Name' => 'Mixed', 'Locations' => ['/mixed']],
            ['Name' => 'Films', 'CollectionType' => 'movies', 'Locations' => ['/movies', '/movies']],
            ['Name' => 'Box Sets', 'CollectionType' => 'boxsets', 'Locations' => ['/config/collections']],
        ]);

        self::assertTrue($result->isSuccess());
        self::assertSame(
            [['Shows', MediaKind::Series, ['/tv']], ['Mixed', null, ['/mixed']], ['Films', MediaKind::Movie, ['/movies']]],
            array_map(static fn(HeldLibrary $library): array => [$library->name, $library->kind, $library->folders], $result->getValue()),
        );
    }
}
