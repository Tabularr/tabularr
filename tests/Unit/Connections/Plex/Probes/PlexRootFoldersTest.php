<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Plex\Probes;

use App\Config\Model\MediaKind;
use App\Connections\Plex\Probes\PlexRootFolders;
use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\HeldLibrary;
use App\Core\Http\HttpClient;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;

/** The Plex root folder reader collects every section's locations. */
final class PlexRootFoldersTest extends TestCase
{
    public function testItReadsTheLocationsOfEverySection(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"MediaContainer":{"Directory":[{"Location":[{"path":"/movies"}]},{"Location":[{"path":"/tv"},{"path":"/movies"}]}]}}')]);
        $reader = new PlexRootFolders();
        $result = (new ConnectionHttp($fixture->http, $fixture->logger))->rootsFor($reader, $reader->request('plex', 'http://fixture.invalid', 'token'));

        self::assertTrue($result->isSuccess());

        self::assertSame(
            [['plex'], ['/movies', '/tv'], 'Section locations read.', ['Accept: application/json', 'X-Plex-Token: token']],
            [$reader->types(), $result->getValue(), $result->getMessage(), $fixture->requests[0][2]],
        );
    }

    /** Each movie, show, and music section is a library of its kind, and a photo section is left out. */
    public function testEachMediaSectionIsALibraryOfItsKind(): void
    {
        $result = (new PlexRootFolders())->libraries(['MediaContainer' => ['Directory' => [
            ['title' => 'TV Shows', 'type' => 'show', 'Location' => [['path' => '/tv'], ['path' => ' ']]],
            ['title' => 'Photos', 'type' => 'photo', 'Location' => [['path' => '/photos']]],
            ['title' => 'Music', 'type' => 'artist', 'Location' => [['path' => '/music']]],
            ['title' => 'Movies', 'type' => 'movie', 'Location' => [['path' => '/movies']]],
            ['title' => 'Nothing', 'type' => 'movie', 'Location' => []],
        ]]]);

        self::assertTrue($result->isSuccess());
        self::assertSame(
            [['TV Shows', MediaKind::Series, ['/tv']], ['Music', MediaKind::Music, ['/music']], ['Movies', MediaKind::Movie, ['/movies']]],
            array_map(static fn(HeldLibrary $library): array => [$library->name, $library->kind, $library->folders], $result->getValue()),
        );
    }
}
