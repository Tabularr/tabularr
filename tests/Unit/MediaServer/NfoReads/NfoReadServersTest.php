<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\NfoReads;

use App\Config\Registry\LibraryRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionDataClearRepository;
use App\Connections\Registry\ConnectionRepository;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\MediaServer\MediaServerPause;
use App\MediaServer\NfoReads\MediaServerNfoReaders;
use App\MediaServer\NfoReads\NfoReadServers;
use App\MediaServer\Notify\RescanConnections;
use App\MediaServer\Notify\ServerKeyReader;
use PHPUnit\Framework\TestCase;
use Tests\Support\MediaServerSatelliteDatabase;
use Tests\Support\StubConnectionRegistry;

/** The items a server is asked to read the NFO files of come from its stored rows, and a paused server's rows are not used. */
final class NfoReadServersTest extends TestCase
{
    use MediaServerSatelliteDatabase;

    protected function setUp(): void
    {
        $this->setUpSatelliteDatabase();
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex', 'Plex', 'plex')");
        $db->exec("INSERT INTO media_titles (id, title, title_path, created_at, updated_at) VALUES (1, 'Movie', '/media/Movie', '2000-01-01', '2000-01-01')");
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (1, 1, 'plex', '1', '99', 'movie', '2000-01-01', '2000-01-01')");
    }

    public function testTheItemsAreTheStoredOnes(): void
    {
        $items = $this->servers()->items(1, 'plex');

        self::assertTrue($items->isSuccess(), $items->getMessage());
        self::assertSame([['library' => '1', 'id' => '99']], $items->getValue());
    }

    /** The stored ids of a server that answers as another one name the earlier server's items, so nothing is asked. */
    public function testAPausedServerGivesNoItems(): void
    {
        $this->db()->exec("UPDATE connections SET properties_json = '{\"plex.machine_identifier\":\"new\",\"mediaserver.changed_from\":\"old\"}' WHERE id = 1");

        $items = $this->servers()->items(1, 'plex');

        self::assertTrue($items->isFailure());
        self::assertStringStartsWith('Plex answers as another server', $items->getMessage());
    }

    /**
     * One Plex added by its IP address and by its plex.direct name, with the id it answered
     * recorded for both, is one server, so its NFO reads and its notify requests keep one gap.
     * Two servers on one host with different ports stay two.
     */
    public function testTheServerOfAConnectionIsTheIdItRecorded(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type, properties_json) VALUES
            (2, 'plex-direct', 'Plex Direct', 'plex', '{\"plex.machine_identifier\":\"abc123\"}'),
            (3, 'other', 'Other', 'plex', '{\"plex.machine_identifier\":\"def456\"}')");
        $db->exec("UPDATE connections SET properties_json = '{\"plex.machine_identifier\":\"abc123\"}' WHERE id = 1");
        $ip = new Connection('plex', 'Plex', 'plex', true, '192.168.1.10', 32400, false, '', 'key', '');
        $direct = new Connection('plex-direct', 'Plex Direct', 'plex', true, '192-168-1-10.abc123.plex.direct', 32400, true, '', 'key', '');
        $other = new Connection('other', 'Other', 'plex', true, '192.168.1.10', 32401, false, '', 'key', '');
        $servers = $this->servers(StubConnectionRegistry::of([$ip, $direct, $other]));

        $keys = $servers->keys();

        self::assertSame($servers->serverOf($ip, $keys), $servers->serverOf($direct, $keys));
        self::assertNotSame($servers->serverOf($ip, $keys), $servers->serverOf($other, $keys));
    }

    private function servers(?StubConnectionRegistry $registry = null): NfoReadServers
    {
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();
        $registry ??= StubConnectionRegistry::withTypes('plex');
        $connections = new ConnectionRepository($this->mainDatabase(), $factory, $logger, $this->sweeps(), new ConnectionDataClearRepository($this->mainDatabase(), $logger, $factory));

        return new NfoReadServers(
            $this->mainDatabase(),
            $logger,
            $factory,
            new RescanConnections(self::createStub(LibraryRegistry::class), $registry),
            $registry,
            new MediaServerNfoReaders([]),
            new MediaServerPause($connections, new ResultHandler($logger)),
            new ServerKeyReader($registry, $connections, new ResultHandler($logger)),
        );
    }
}
