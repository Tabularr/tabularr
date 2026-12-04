<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Probes;

use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\HeldLibrary;
use App\Connections\Registry\ScanRequests;
use App\Connections\Servarr\Probes\ServarrRootFolders;
use App\Core\Http\HttpClient;
use App\Core\Models\Result;
use App\Kernel\Definitions\ConnectionsDefinitions;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\FakeConnectionModule;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;

/** The Servarr root folder reader asks `rootfolder` on each type's API version. */
final class ServarrRootFoldersTest extends TestCase
{
    public function testItReadsEveryPathOnTheTypesApiVersion(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('[{"path":"/music"},{"path":"/music"},{"path":"/audiobooks"}]')]);
        $reader = new ServarrRootFolders();
        $result = self::roots($fixture, 'lidarr', 'key');

        self::assertTrue($result->isSuccess());

        self::assertSame(
            [['radarr', 'sonarr', 'lidarr'], ['/music', '/audiobooks'], 'http://fixture.invalid/api/v1/rootfolder'],
            [$reader->types(), $result->getValue(), $fixture->requests[0][1]],
        );
    }

    public function testAnUnreachableServiceIsAWarningNote(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('', 0, 'Connection refused')]);
        $result = self::roots($fixture, 'sonarr', '');

        self::assertSame([false, 'invalid_argument_failure', 'Sonarr could not be reached.', null, 'warning', null], Fixture::result($result));
    }

    public function testFailureMessageUsesTheCatalogLabel(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor('sonarr', ConnectionRole::MediaManager, 'Fake Server', 1234, null, ScanRequests::Off),
        ];
        ConnectionTypes::install([FakeConnectionModule::class]);
        try {
            $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('', 0, 'Connection refused')]);
            $result = self::roots($fixture, 'sonarr', '');
            self::assertTrue($result->isFailure());
            self::assertSame('Fake Server could not be reached.', $result->getMessage());
        } finally {
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        }
    }

    /** Each root folder is a library named after the folder, with no kind of its own. */
    public function testEachRootFolderIsALibraryNamedAfterIt(): void
    {
        $result = (new ServarrRootFolders())->libraries([['path' => '/mnt/media/anime/'], ['path' => 'D:\\TV'], ['path' => '/mnt/media/anime/']]);

        self::assertTrue($result->isSuccess());
        self::assertSame(
            [['anime', null, ['/mnt/media/anime/']], ['TV', null, ['D:\\TV']]],
            array_map(static fn(HeldLibrary $library): array => [$library->name, $library->kind, $library->folders], $result->getValue()),
        );
    }

    public function testATypeWithNoApiVersionAsksForNothing(): void
    {
        self::assertNull((new ServarrRootFolders())->request('tdarr', 'http://fixture.invalid', 'key'));
    }

    /** @return Result<list<string>> */
    private static function roots(Fixture $fixture, string $type, string $apiKey): Result
    {
        $reader = new ServarrRootFolders();
        $request = $reader->request($type, 'http://fixture.invalid', $apiKey);
        self::assertNotNull($request);

        return (new ConnectionHttp($fixture->http, $fixture->logger))->rootsFor($reader, $request);
    }
}
