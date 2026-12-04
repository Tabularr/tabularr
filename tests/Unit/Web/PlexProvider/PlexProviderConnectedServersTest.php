<?php

declare(strict_types=1);

namespace Tests\Unit\Web\PlexProvider;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionDataClearRepository;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionTypeChangePurges;
use App\Core\Utils\ResultHandler;
use App\MediaManager\Repositories\MediaManagerConnectionPurge;
use App\MediaServer\ProviderSetup\MediaServerProviderSetup;
use App\MediaServer\ProviderSetup\MediaServerProviderSetups;
use App\Web\PlexProvider\PlexProviderConnectedServers;
use App\Web\PlexProvider\PlexProviderServers;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\StubConnectionRegistry;

/** The ids of the connected servers that keep their lines of Last Asked, read from the connections' rows. */
final class PlexProviderConnectedServersTest extends LibraryMutationDatabaseTest
{
    public function testTheRecordedIdOfEachUsablePlexConnectionIsRead(): void
    {
        $this->exec(<<<'SQL'
            INSERT INTO connections (id, config_key, name, type, properties_json) VALUES
                (1, 'plex-1', 'Attic', 'plex', '{"plex.machine_identifier": "attic-id"}'),
                (2, 'plex-2', 'Den', 'plex', '{}'),
                (3, 'plex-3', 'Off', 'plex', '{"plex.machine_identifier": "off-id"}'),
                (4, 'jellyfin-4', 'Jelly', 'jellyfin', '{"mediaserver.server_id": "jelly-id"}')
            SQL);
        $registry = StubConnectionRegistry::of([
            new Connection('plex-1', 'Attic', 'plex', true, 'attic', 32400, false, '', 'key', ''),
            new Connection('plex-2', 'Den', 'plex', true, 'den', 32400, false, '', 'key', ''),
            new Connection('plex-3', 'Off', 'plex', false, 'off', 32400, false, '', 'key', ''),
            new Connection('jellyfin-4', 'Jelly', 'jellyfin', true, 'jelly', 8096, false, '', 'key', ''),
        ]);
        $setup = self::createStub(MediaServerProviderSetup::class);
        $setup->method('types')->willReturn(['plex']);

        self::assertSame(['attic-id'], $this->ids(new PlexProviderServers($registry, new MediaServerProviderSetups(['plex' => $setup]))));
    }

    public function testNothingIsReadWithoutAConnection(): void
    {
        self::assertSame([], $this->ids(new PlexProviderServers(StubConnectionRegistry::of([]), new MediaServerProviderSetups([]))));
    }

    /** @return list<string> */
    private function ids(PlexProviderServers $servers): array
    {
        $repository = new ConnectionRepository(
            $this->main,
            $this->factory,
            $this->logger,
            new ConnectionTypeChangePurges(new MediaManagerConnectionPurge($this->main, $this->logger, $this->factory)),
            new ConnectionDataClearRepository($this->main, $this->logger, $this->factory),
        );

        return (new PlexProviderConnectedServers($servers, $repository, new ResultHandler($this->logger)))->ids();
    }
}
