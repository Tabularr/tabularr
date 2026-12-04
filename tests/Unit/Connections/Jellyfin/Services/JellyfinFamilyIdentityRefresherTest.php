<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Jellyfin\Services;

use App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient;
use App\Connections\Jellyfin\Services\JellyfinFamilyIdentityRefresher;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaServer\Repositories\MediaServerSweepRepository;
use PHPUnit\Framework\TestCase;

/**
 * The refresher is the single owner of "discover a Jellyfin/Emby server id and store it",
 * reached from both the library walk and the connection save path. Its whole job is a
 * side effect on `connections.properties_json`, so every case here asserts that column.
 */
final class JellyfinFamilyIdentityRefresherTest extends TestCase
{
    public function testTheDiscoveredIdIsMergedOntoTheConnectionRow(): void
    {
        $db = $this->createDb();
        $id = $this->insertConnection($db, 'emby-main', 'emby', 'sekrit');

        $this->refresher($db, $this->apiAnswering('5f7b04a82b92ae14e7f812b710ff2025'))
            ->refresh($id, 'http://emby.test:8097', 'sekrit');

        self::assertSame(
            '{"mediaserver.server_id":"5f7b04a82b92ae14e7f812b710ff2025"}',
            $this->propertiesOf($db, $id),
        );

        $db->close();
    }

    /**
     * The column is shared with Plex's machine identifier, so this must be a MERGE. A
     * plain overwrite would silently drop whatever another provider had discovered.
     */
    public function testExistingPropertiesSurviveTheMerge(): void
    {
        $db = $this->createDb();
        $id = $this->insertConnection($db, 'jf-main', 'jellyfin', 'sekrit');
        $db->exec("UPDATE connections SET properties_json = '{\"plex.machine_identifier\":\"keep-me\"}' WHERE id = {$id}");

        $this->refresher($db, $this->apiAnswering('ea0dbe7ecd711889fd4472971ac73efd'))
            ->refresh($id, 'http://jf.test:8096', 'sekrit');

        $properties = json_decode($this->propertiesOf($db, $id), true);
        self::assertIsArray($properties);
        self::assertSame('keep-me', $properties['plex.machine_identifier'] ?? null);
        self::assertSame('ea0dbe7ecd711889fd4472971ac73efd', $properties['mediaserver.server_id'] ?? null);

        $db->close();
    }

    /**
     * A probe failure must leave the row ALONE, not blank the key.
     *
     * The link builder reads '' as "not discovered yet" and falls back to the bare
     * `?id=` link. So writing an empty value on a transient outage would downgrade a
     * working Emby link and keep it broken until the next successful probe.
     */
    public function testAFailedProbeLeavesTheRowUntouched(): void
    {
        $db = $this->createDb();
        $id = $this->insertConnection($db, 'emby-main', 'emby', 'sekrit');
        $db->exec("UPDATE connections SET properties_json = '{\"mediaserver.server_id\":\"previously-discovered\"}' WHERE id = {$id}");

        $api = self::createStub(JellyfinFamilyApiClient::class);
        $api->method('getServerId')->willReturn(
            Result::runtimeFailure('server unreachable', LogLevel::Warning)->withCategory('test'),
        );

        $this->refresher($db, $api)->refresh($id, 'http://emby.test:8097', 'sekrit');

        self::assertSame('{"mediaserver.server_id":"previously-discovered"}', $this->propertiesOf($db, $id));

        $db->close();
    }

    /**
     * A connection with no credential cannot be probed, and the client rejects an empty
     * token anyway. So the request must never be made.
     */
    public function testAConnectionWithoutACredentialIsNotProbed(): void
    {
        $db = $this->createDb();
        $id = $this->insertConnection($db, 'emby-main', 'emby', '');

        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->expects(self::never())->method('getServerId');

        $this->refresher($db, $api)->refresh($id, 'http://emby.test:8097', '');

        self::assertSame('{}', $this->propertiesOf($db, $id));

        $db->close();
    }

    /**
     * `refreshAll()` is what the connection save path calls: it must resolve each
     * enabled Jellyfin/Emby connection from its CONFIG key to its table row on its own.
     */
    public function testRefreshAllResolvesEachEnabledFamilyConnectionByConfigKey(): void
    {
        $db = $this->createDb();
        $embyId = $this->insertConnection($db, 'emby-main', 'emby', 'sekrit');
        $jellyfinId = $this->insertConnection($db, 'jf-main', 'jellyfin', 'sekrit');

        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getEnabledConnections')->willReturnCallback(
            static fn(string $type): array => [
                new Connection($type === 'emby' ? 'emby-main' : 'jf-main', 'S', $type, true, 'host', 0, false, '', 'sekrit', ''),
            ],
        );
        $registry->method('buildConnectionBaseUrl')->willReturn('http://host:8096');

        $this->refresher($db, $this->apiAnswering('shared-id'), $registry)->refreshAll();

        self::assertSame('{"mediaserver.server_id":"shared-id"}', $this->propertiesOf($db, $embyId));
        self::assertSame('{"mediaserver.server_id":"shared-id"}', $this->propertiesOf($db, $jellyfinId));

        $db->close();
    }


    /** Incomplete connection coordinates cannot probe or modify a row. */
    public function testInvalidIdsAndWhitespaceCoordinatesDoNotProbe(): void
    {
        $db = $this->createDb();
        $id = $this->insertConnection($db, 'jf-main', 'jellyfin', 'token');
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->expects(self::never())->method('getServerId');
        $refresher = $this->refresher($db, $api);
        $refresher->refresh(0, 'http://host', 'token');
        $refresher->refresh($id, '   ', 'token');
        $refresher->refresh($id, 'http://host', '   ');
        self::assertSame('{}', $this->propertiesOf($db, $id));
        $db->close();
    }

    /** Refreshing configured connections trims credentials and skips an unresolved row. */
    public function testRefreshAllUsesTrimmedCredentialsAndContinuesAfterAMissingRow(): void
    {
        $db = $this->createDb();
        $id = $this->insertConnection($db, 'jf-main', 'jellyfin', 'token');
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getEnabledConnections')->willReturnCallback(static fn(string $type): array => $type === 'jellyfin' ? [
            new Connection('missing', 'Missing', 'jellyfin', true, 'host', 0, false, '', ' token ', ''),
            new Connection('jf-main', 'Jellyfin', 'jellyfin', true, 'host', 0, false, '', ' token ', ''),
        ] : []);
        $registry->method('buildConnectionBaseUrl')->willReturn('http://host');
        $api = $this->createMock(JellyfinFamilyApiClient::class);
        $api->expects(self::once())->method('getServerId')->with('http://host', 'token')->willReturn(Result::successWithString('server'));
        $this->refresher($db, $api, $registry)->refreshAll();
        self::assertSame('{"mediaserver.server_id":"server"}', $this->propertiesOf($db, $id));
        $db->close();
    }

    // helpers

    private function apiAnswering(string $serverId): JellyfinFamilyApiClient
    {
        $api = self::createStub(JellyfinFamilyApiClient::class);
        $api->method('getServerId')->willReturn(Result::successWithString($serverId, '', LogLevel::Debug));

        return $api;
    }

    private function refresher(
        SqliteConnection      $db,
        JellyfinFamilyApiClient $api,
        ?ConnectionRegistry   $registry = null,
    ): JellyfinFamilyIdentityRefresher {
        $logger = self::createStub(LoggerInterface::class);
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($db);

        // ConnectionRepository is final. The real one runs against the seeded table.
        $connectionRepository = new ConnectionRepository(
            $mainDatabase,
            new SqliteRunnerFactory(),
            $logger,
            new MediaServerSweepRepository($mainDatabase, new SqliteRunnerFactory(), $logger),
            new \App\Connections\Registry\ConnectionDataClearRepository($mainDatabase, $logger, new SqliteRunnerFactory()),
        );

        return new JellyfinFamilyIdentityRefresher(
            $api,
            $connectionRepository,
            $registry ?? self::createStub(ConnectionRegistry::class),
            new ResultHandler($logger),
        );
    }

    private function createDb(): SqliteConnection
    {
        $db = new SqliteConnection(':memory:');
        $db->exec(
            "CREATE TABLE connections (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                config_key TEXT NOT NULL UNIQUE,
                name TEXT NOT NULL DEFAULT '',
                type TEXT NOT NULL,
                enabled INTEGER NOT NULL DEFAULT 1,
                api_key TEXT NOT NULL DEFAULT '',
                properties_json TEXT NOT NULL DEFAULT '{}',
                deleted_at TEXT,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",
        );

        return $db;
    }

    private function insertConnection(SqliteConnection $db, string $configKey, string $type, string $apiKey): int
    {
        $stmt = $db->prepare(
            'INSERT INTO connections (config_key, type, api_key) VALUES (:config_key, :type, :api_key)',
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':config_key', $configKey, SQLITE3_TEXT);
        $stmt->bindValue(':type', $type, SQLITE3_TEXT);
        $stmt->bindValue(':api_key', $apiKey, SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());

        return (int) $db->lastInsertRowID();
    }

    private function propertiesOf(SqliteConnection $db, int $id): string
    {
        $row = $db->querySingle('SELECT properties_json FROM connections WHERE id = ' . $id, true);
        self::assertIsArray($row);
        self::assertIsString($row['properties_json'] ?? null);

        return $row['properties_json'];
    }
}
