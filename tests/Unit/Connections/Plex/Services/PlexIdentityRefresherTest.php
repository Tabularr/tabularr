<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Plex\Services;

use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Plex\Services\PlexIdentityRefresher;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionDataClearRepository;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaServer\Repositories\MediaServerSweepRepository;
use PHPUnit\Framework\TestCase;

/** A connection save stores the id each enabled Plex server answers with, and a silent server changes nothing. */
final class PlexIdentityRefresherTest extends TestCase
{
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec("CREATE TABLE connections (id INTEGER PRIMARY KEY, config_key TEXT, name TEXT, type TEXT, properties_json TEXT NOT NULL DEFAULT '{}', deleted_at TEXT, updated_at TEXT)");
        $this->db->exec('CREATE TABLE mediaserver_titles (connection_id INTEGER)');
        $this->db->exec("INSERT INTO connections (id, config_key, type, properties_json) VALUES (1, 'a', 'plex', '{}'), (2, 'b', 'plex', '{\"plex.machine_identifier\":\"old\",\"watches_folders\":\"no\"}'), (3, 'c', 'plex', '{\"plex.machine_identifier\":\"c-id\"}')");
        $this->db->exec('INSERT INTO mediaserver_titles VALUES (2)');
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testEachServerThatAnswersHasItsIdStoredAndAChangedOneIsMarked(): void
    {
        $this->refresh([$this->connection('missing'), $this->connection('a'), $this->connection('b'), $this->connection('c'), $this->connection('no-token', '  ')]);

        self::assertSame(['plex.machine_identifier' => 'a-id'], $this->properties(1));
        self::assertSame(['plex.machine_identifier' => 'b-id', 'watches_folders' => 'no', 'mediaserver.changed_from' => 'old'], $this->properties(2));
        self::assertSame(['plex.machine_identifier' => 'c-id'], $this->properties(3));
    }

    public function testAServerThatDoesNotAnswerChangesNothingAndTheNextOneIsAsked(): void
    {
        $this->refresh([$this->connection('b'), $this->connection('a')], silent: 'b');

        self::assertSame(['plex.machine_identifier' => 'old', 'watches_folders' => 'no'], $this->properties(2));
        self::assertSame(['plex.machine_identifier' => 'a-id'], $this->properties(1));
    }

    /** @param list<Connection> $connections */
    private function refresh(array $connections, string $silent = ''): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $factory = new SqliteRunnerFactory();
        $repository = new ConnectionRepository($main, $factory, $logger, new MediaServerSweepRepository($main, $factory, $logger), new ConnectionDataClearRepository($main, $logger, $factory));
        $registry = $this->createMock(ConnectionRegistry::class);
        $registry->expects(self::once())->method('getEnabledConnections')->with('plex')->willReturn($connections);
        $registry->method('buildConnectionBaseUrl')->willReturnCallback(static fn(Connection $connection): string => 'http://' . $connection->id);
        $client = self::createStub(PlexApiClient::class);
        $client->method('getIdentity')->willReturnCallback(function (string $url, string $token) use ($silent): Result {
            self::assertSame('token', $token);
            self::assertContains($url, ['http://a', 'http://b', 'http://c'], 'A connection with no row or no token is not asked.');

            return $url === 'http://' . $silent ? Result::runtimeFailure('silent') : Result::successWithString(substr($url, 7) . '-id');
        });
        (new PlexIdentityRefresher($client, $repository, $registry, new ResultHandler($logger)))->refreshAll();
    }

    private function connection(string $key, string $token = ' token '): Connection
    {
        return new Connection($key, $key, 'plex', true, 'host', 0, false, '', $token, '');
    }

    /** @return array<mixed> */
    private function properties(int $id): array
    {
        $stored = $this->db->querySingle('SELECT properties_json FROM connections WHERE id = ' . $id);
        self::assertIsString($stored);
        $properties = json_decode($stored, true);
        self::assertIsArray($properties);

        return $properties;
    }
}
