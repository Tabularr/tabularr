<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionUseChange;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\MediaServer\Repositories\MediaServerSweepRepository;
use PHPUnit\Framework\TestCase;

final class ConnectionRepositoryTest extends TestCase
{
    private function createInMemoryDb(): SqliteConnection
    {
        $db = new SqliteConnection(':memory:');
        $db->exec(
            'CREATE TABLE connections (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                config_key TEXT NOT NULL UNIQUE,
                name TEXT NOT NULL,
                type TEXT NOT NULL,
                enabled INTEGER NOT NULL DEFAULT 1,
                address TEXT NOT NULL DEFAULT \'\',
                port INTEGER NOT NULL DEFAULT 0,
                ssl INTEGER NOT NULL DEFAULT 0,
                base_url TEXT NOT NULL DEFAULT \'\',
                api_key TEXT NOT NULL DEFAULT \'\',
                web_url TEXT NOT NULL DEFAULT \'\',
                properties_json TEXT NOT NULL DEFAULT \'{}\',
                settings_json TEXT NOT NULL DEFAULT \'{}\',
                position INTEGER NOT NULL DEFAULT 0,
                episodes_unread_since TEXT,
                deleted_at TEXT,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )',
        );
        $db->exec(\App\Core\Database\Schema\CurrentSchema::connectionDataClearsDdl());

        return $db;
    }

    private function createRepository(SqliteConnection $db, ?ConnectionUseChange $useChange = null): ConnectionRepository
    {
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($db);

        $logger = self::createStub(LoggerInterface::class);
        foreach ([
            'mediamanager_files', 'mediamanager_entries', 'mediamanager_volumes',
            'mediamanager_titles', 'media_title_names', 'mediamanager_tags',
            'mediamanager_auto_tag_rules', 'mediamanager_custom_formats', 'mediamanager_owed_paths',
        ] as $table) {
            $db->exec('CREATE TABLE IF NOT EXISTS ' . $table . ' (id INTEGER PRIMARY KEY, connection_id INTEGER)');
        }
        $db->exec('CREATE TABLE IF NOT EXISTS mediamanager_file_custom_formats (mediamanager_file_id INTEGER, mediamanager_custom_format_id INTEGER)');

        return new ConnectionRepository($mainDatabase, new SqliteRunnerFactory(), $logger, new MediaServerSweepRepository($mainDatabase, new SqliteRunnerFactory(), $logger), new \App\Connections\Registry\ConnectionDataClearRepository($mainDatabase, $logger, new SqliteRunnerFactory()), $useChange);
    }

    /** @param array{config_key: string, name: string, type: string, address: string, enabled?: int, port?: int, ssl?: int, base_url?: string, api_key?: string, web_url?: string} $row */
    private function insertConnection(SqliteConnection $db, array $row): int
    {
        $stmt = $db->prepare(
            'INSERT INTO connections (config_key, name, type, enabled, address, port, ssl, base_url, api_key, web_url, deleted_at)
             VALUES (:config_key, :name, :type, :enabled, :address, :port, :ssl, :base_url, :api_key, :web_url, NULL)',
        );
        self::assertNotFalse($stmt, 'Failed to prepare insert');

        $stmt->bindValue(':config_key', $row['config_key'], SQLITE3_TEXT);
        $stmt->bindValue(':name', $row['name'], SQLITE3_TEXT);
        $stmt->bindValue(':type', $row['type'], SQLITE3_TEXT);
        $stmt->bindValue(':enabled', Cast::toInt($row['enabled'] ?? 1), SQLITE3_INTEGER);
        $stmt->bindValue(':address', $row['address'], SQLITE3_TEXT);
        $stmt->bindValue(':port', Cast::toInt($row['port'] ?? 0), SQLITE3_INTEGER);
        $stmt->bindValue(':ssl', Cast::toInt($row['ssl'] ?? 0), SQLITE3_INTEGER);
        $stmt->bindValue(':base_url', $row['base_url'] ?? '', SQLITE3_TEXT);
        $stmt->bindValue(':api_key', $row['api_key'] ?? '', SQLITE3_TEXT);
        $stmt->bindValue(':web_url', $row['web_url'] ?? '', SQLITE3_TEXT);

        $result = $stmt->execute();
        self::assertNotFalse($result, 'Failed to insert connection');

        return (int) $db->lastInsertRowID();
    }

    /** What a media server showed before it was off is not judged until a sync has read it. */
    public function testAConnectionTurnedOnAgainWaitsForItsFirstRead(): void
    {
        $db = $this->createInMemoryDb();
        $repository = $this->createRepository($db);
        $since = static function (bool $enabled) use ($repository, $db): ?string {
            $synced = $repository->syncFromConfig([new Connection('plex', 'Plex', 'plex', $enabled, '10.0.0.1', 32400, false, '', '', '')]);
            self::assertTrue($synced->isSuccess(), $synced->getMessage());
            $value = $db->querySingle("SELECT episodes_unread_since FROM connections WHERE config_key = 'plex'");

            return is_string($value) ? $value : null;
        };

        self::assertNull($since(true), 'A new one has nothing from before.');
        self::assertNull($since(true));
        self::assertNull($since(false));
        self::assertNotNull($since(true));
        $db->exec("UPDATE connections SET episodes_unread_since = '2026-11-25 08:00:00'");
        self::assertSame('2026-11-25 08:00:00', $since(true), 'A save of a connection that is on starts nothing again.');
        $db->exec('UPDATE connections SET episodes_unread_since = NULL, deleted_at = CURRENT_TIMESTAMP');
        self::assertNotNull($since(true), 'One that was gone waits too.');
    }

    // listConnections()

    public function testListConnectionsReturnsEmptyWhenNoRows(): void
    {
        $db = $this->createInMemoryDb();

        $repo = $this->createRepository($db);
        $result = $repo->listConnections();

        self::assertTrue($result->isSuccess());
        self::assertSame([], $result->getValue());
    }

    public function testListConnectionsReturnsAllActiveRows(): void
    {
        $db = $this->createInMemoryDb();
        $this->insertConnection($db, [
            'config_key' => 'sonarr-main',
            'name'       => 'Sonarr Main',
            'type'       => 'sonarr',
            'address'    => '192.168.1.10',
            'port'       => 8989,
        ]);
        $this->insertConnection($db, [
            'config_key' => 'radarr-main',
            'name'       => 'Radarr Main',
            'type'       => 'radarr',
            'address'    => '192.168.1.11',
            'port'       => 7878,
        ]);

        // Soft-delete the second one
        $db->exec("UPDATE connections SET deleted_at = CURRENT_TIMESTAMP WHERE config_key = 'radarr-main'");

        $repo = $this->createRepository($db);
        $result = $repo->listConnections();

        self::assertTrue($result->isSuccess());
        /** @var list<array{config_key: string, name: string, type: string}> $rows */
        $rows = $result->getValue();
        self::assertCount(1, $rows);
    }

    // listStates()

    public function testListStatesKeepsDisabledAndDeletedRowsByIdWithTheirNames(): void
    {
        $db = $this->createInMemoryDb();
        $live = $this->insertConnection($db, ['config_key' => 'sa', 'name' => 'Sonarr A', 'type' => 'sonarr', 'address' => 'a', 'port' => 8989]);
        $off = $this->insertConnection($db, ['config_key' => 'sb', 'name' => 'Sonarr B', 'type' => 'sonarr', 'address' => 'b', 'port' => 8989, 'enabled' => 0]);
        $gone = $this->insertConnection($db, ['config_key' => 'pb', 'name' => 'Plex B', 'type' => 'plex', 'address' => 'c', 'port' => 32400]);
        $db->exec("UPDATE connections SET deleted_at = CURRENT_TIMESTAMP WHERE config_key = 'pb'");

        $result = $this->createRepository($db)->listStates();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([
            $live => ['name' => 'Sonarr A', 'enabled' => true, 'deleted' => false],
            $off => ['name' => 'Sonarr B', 'enabled' => false, 'deleted' => false],
            $gone => ['name' => 'Plex B', 'enabled' => true, 'deleted' => true],
        ], $result->getValue());
    }

    // getIdByConfigKey()

    public function testGetIdByConfigKeyReturnsIdForExistingKey(): void
    {
        $db = $this->createInMemoryDb();
        $id = $this->insertConnection($db, [
            'config_key' => 'sonarr-main',
            'name'       => 'Sonarr Main',
            'type'       => 'sonarr',
            'address'    => '192.168.1.10',
            'port'       => 8989,
        ]);

        $repo = $this->createRepository($db);
        $result = $repo->getIdByConfigKey('sonarr-main');

        self::assertTrue($result->isSuccess());
        self::assertSame($id, $result->getValue());
    }

    public function testGetIdByConfigKeyReturnsZeroForMissingKey(): void
    {
        $db = $this->createInMemoryDb();

        $repo = $this->createRepository($db);
        $result = $repo->getIdByConfigKey('nonexistent');

        self::assertTrue($result->isSuccess());
        self::assertSame(0, $result->getValue());
    }

    public function testGetIdByConfigKeyReturnsZeroForDeletedConnection(): void
    {
        $db = $this->createInMemoryDb();
        $this->insertConnection($db, [
            'config_key' => 'sonarr-main',
            'name'       => 'Sonarr Main',
            'type'       => 'sonarr',
            'address'    => '192.168.1.10',
            'port'       => 8989,
        ]);
        $db->exec("UPDATE connections SET deleted_at = CURRENT_TIMESTAMP WHERE config_key = 'sonarr-main'");

        $repo = $this->createRepository($db);
        $result = $repo->getIdByConfigKey('sonarr-main');

        self::assertTrue($result->isSuccess());
        self::assertSame(0, $result->getValue());
    }

    // resolveById()

    public function testResolveByIdReturnsConfigKeyAndLowercasedType(): void
    {
        $db = $this->createInMemoryDb();
        $id = $this->insertConnection($db, [
            'config_key' => 'radarr-main',
            'name'       => 'Radarr Main',
            'type'       => 'RADARR',
            'address'    => '192.168.1.11',
            'port'       => 7878,
        ]);

        $repo = $this->createRepository($db);
        $result = $repo->resolveById($id);

        self::assertTrue($result->isSuccess());
        self::assertSame(['config_key' => 'radarr-main', 'type' => 'radarr'], $result->getValue());
    }

    public function testResolveByIdReturnsNullForMissingId(): void
    {
        $db = $this->createInMemoryDb();

        $repo = $this->createRepository($db);
        $result = $repo->resolveById(999);

        self::assertTrue($result->isSuccess());
        self::assertNull($result->getValue());
    }

    public function testResolveByIdReturnsNullForDeletedConnection(): void
    {
        $db = $this->createInMemoryDb();
        $id = $this->insertConnection($db, [
            'config_key' => 'sonarr-main',
            'name'       => 'Sonarr Main',
            'type'       => 'sonarr',
            'address'    => '192.168.1.10',
            'port'       => 8989,
        ]);
        $db->exec("UPDATE connections SET deleted_at = CURRENT_TIMESTAMP WHERE config_key = 'sonarr-main'");

        $repo = $this->createRepository($db);
        $result = $repo->resolveById($id);

        self::assertTrue($result->isSuccess());
        self::assertNull($result->getValue());
    }

    /**
     * Each connection names the id its server answered with, whichever type recorded it. A
     * connection that recorded none, an empty one, or one that was deleted is left out.
     */
    public function testServerIdsAreTheRecordedOnesByConfigKey(): void
    {
        $db = $this->createInMemoryDb();
        foreach (['plex-ip' => 'plex', 'plex-direct' => 'plex', 'jellyfin' => 'jellyfin', 'emby' => 'emby', 'new' => 'plex', 'blank' => 'jellyfin', 'gone' => 'plex'] as $key => $type) {
            $this->insertConnection($db, ['config_key' => $key, 'name' => $key, 'type' => $type, 'address' => $key]);
        }
        self::assertTrue($db->exec(<<<'SQL'
            UPDATE connections SET properties_json = CASE config_key
                WHEN 'plex-ip' THEN '{"plex.machine_identifier":"abc123"}'
                WHEN 'plex-direct' THEN '{"plex.machine_identifier":"abc123","plex.version":"1.42.0"}'
                WHEN 'jellyfin' THEN '{"mediaserver.server_id":"f00d"}'
                WHEN 'emby' THEN '{"mediaserver.server_id":"beef","mediaserver.changed_from":"cafe"}'
                WHEN 'blank' THEN '{"mediaserver.server_id":""}'
                WHEN 'gone' THEN '{"plex.machine_identifier":"old"}'
                ELSE properties_json END
            SQL));
        self::assertTrue($db->exec("UPDATE connections SET deleted_at = '2026-01-01' WHERE config_key = 'gone'"));

        $ids = $this->createRepository($db)->serverIdsByConfigKey();

        self::assertTrue($ids->isSuccess(), $ids->getMessage());
        self::assertSame(['plex-ip' => 'abc123', 'plex-direct' => 'abc123', 'jellyfin' => 'f00d', 'emby' => 'beef'], $ids->getValue());
    }

    public function testMergePropertiesPreservesExistingKeysAndOverwritesNamedKeys(): void
    {
        $db = $this->createInMemoryDb();
        $id = $this->insertConnection($db, [
            'config_key' => 'plex-main',
            'name'       => 'Plex',
            'type'       => 'plex',
            'address'    => 'plex.local',
            'port'       => 32400,
        ]);
        self::assertTrue($db->exec(
            "UPDATE connections SET properties_json = '{\"existing\":\"kept\",\"plex.machine_identifier\":\"old\"}' WHERE id = {$id}",
        ));

        $repo = $this->createRepository($db);
        $result = $repo->mergeProperties($id, [
            'plex.machine_identifier' => 'new',
            'plex.version' => '1.42.0',
        ]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $stored = $db->querySingle("SELECT properties_json FROM connections WHERE id = {$id}");
        self::assertSame(
            [
                'existing' => 'kept',
                'plex.machine_identifier' => 'new',
                'plex.version' => '1.42.0',
            ],
            json_decode(is_string($stored) ? $stored : '', true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function testSyncFromConfigPreservesDiscoveredProperties(): void
    {
        $db = $this->createInMemoryDb();
        $id = $this->insertConnection($db, [
            'config_key' => 'plex-main',
            'name'       => 'Plex',
            'type'       => 'plex',
            'address'    => 'plex.local',
            'port'       => 32400,
        ]);
        self::assertTrue($db->exec(
            "UPDATE connections SET properties_json = '{\"plex.machine_identifier\":\"machine-id\"}' WHERE id = {$id}",
        ));

        $repo = $this->createRepository($db);
        $result = $repo->syncFromConfig([
            new Connection('plex-main', 'Updated Plex', 'plex', true, 'plex.local', 32400, false, '', 'token', ''),
        ]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(
            '{"plex.machine_identifier":"machine-id"}',
            $db->querySingle("SELECT properties_json FROM connections WHERE id = {$id}"),
        );
    }

    // syncFromConfig()

    /**
     * A sync names every connection it took into use or out of it, in its own transaction: one turned
     * off, one turned on, one deleted, one gone from config.json, and one brought back. A save that
     * changes nothing else of a connection, or adds one that is off, names none.
     */
    public function testASyncTellsWhichConnectionsItTookIntoUseOrOutOfIt(): void
    {
        $db = $this->createInMemoryDb();
        $told = new class implements ConnectionUseChange {
            /** @var list<list<int>> */
            public array $calls = [];

            public function changed(array $connectionIds): Result
            {
                $this->calls[] = $connectionIds;

                return Result::success();
            }
        };
        $repository = $this->createRepository($db, $told);
        $tmdb = static fn(string $key, bool $on): Connection => new Connection($key, 'TMDB ' . $key, 'themoviedb', $on, '', 0, false, '', '', '');

        self::syncOrFail($repository, [$tmdb('old', true), $tmdb('new', true), $tmdb('spare', false)]);
        $ids = array_map(static fn(string $key): int => Cast::toInt($db->querySingle("SELECT id FROM connections WHERE config_key = '" . $key . "'")), ['old', 'new', 'spare']);
        self::assertSame([$ids[0], $ids[1]], $told->calls[0], 'Two connections came into use and the one that is off did not.');

        self::syncOrFail($repository, [$tmdb('old', true), $tmdb('new', true), $tmdb('spare', false)]);
        self::assertCount(1, $told->calls, 'A save that changes nothing names none.');

        self::syncOrFail($repository, [$tmdb('old', false), $tmdb('new', true), $tmdb('spare', true)]);
        self::assertSame([$ids[0], $ids[2]], $told->calls[1], 'One turned off and one turned on.');

        self::syncOrFail($repository, [$tmdb('old', false), $tmdb('spare', true)], ['new']);
        self::assertSame([$ids[1]], $told->calls[2], 'A deleted connection leaves use.');

        self::syncOrFail($repository, [$tmdb('old', false)]);
        self::assertCount(3, $told->calls, 'A connection a save leaves out stays as it was, so it stays in use.');
    }

    /** A sync whose listener fails writes nothing, so the change and its debt commit together. */
    public function testASyncWhoseListenerFailsChangesNothing(): void
    {
        $db = $this->createInMemoryDb();
        $refusing = new class implements ConnectionUseChange {
            public function changed(array $connectionIds): Result
            {
                return Result::databaseFailure('The debt was not written.');
            }
        };
        $this->insertConnection($db, ['config_key' => 'tmdb', 'name' => 'TMDB', 'type' => 'themoviedb', 'address' => '']);

        $synced = $this->createRepository($db, $refusing)->syncFromConfig([new Connection('tmdb', 'TMDB', 'themoviedb', false, '', 0, false, '', '', '')]);

        self::assertTrue($synced->isFailure());
        self::assertSame(1, Cast::toInt($db->querySingle("SELECT enabled FROM connections WHERE config_key = 'tmdb'")), 'The connection is still on.');
    }

    public function testSyncFromConfigInsertsNewConnections(): void
    {
        $db = $this->createInMemoryDb();
        $repo = $this->createRepository($db);

        $connections = [
            new Connection('sonarr-main', 'Sonarr Main', 'sonarr', true, '192.168.1.10', 8989, false, '', 'abc123', ''),
        ];

        $result = $repo->syncFromConfig($connections);
        self::assertTrue($result->isSuccess());

        // Verify the connection was inserted
        $listResult = $repo->listConnections();
        /** @var list<array{config_key: string, type: string, name: string, address: string, ssl: bool}> $rows */
        $rows = $listResult->isSuccess() ? $listResult->getValue() : [];
        self::assertCount(1, $rows);
        self::assertSame('sonarr-main', $rows[0]['config_key']);
        self::assertSame('sonarr', $rows[0]['type']);
    }

    public function testSyncFromConfigUpdatesExistingConnection(): void
    {
        $db = $this->createInMemoryDb();
        $this->insertConnection($db, [
            'config_key' => 'sonarr-main',
            'name'       => 'Old Name',
            'type'       => 'sonarr',
            'address'    => '192.168.1.10',
            'port'       => 8989,
        ]);

        $repo = $this->createRepository($db);

        $connections = [
            new Connection('sonarr-main', 'Updated Name', 'sonarr', true, '192.168.1.20', 8989, true, '/sonarr', 'new-key', ''),
        ];

        $result = $repo->syncFromConfig($connections);
        self::assertTrue($result->isSuccess());

        $listResult = $repo->listConnections();
        /** @var list<array{config_key: string, type: string, name: string, address: string, ssl: bool}> $rows */
        $rows = $listResult->isSuccess() ? $listResult->getValue() : [];
        self::assertCount(1, $rows);
        self::assertSame('Updated Name', $rows[0]['name']);
        self::assertSame('192.168.1.20', $rows[0]['address']);
        self::assertTrue($rows[0]['ssl']);
    }

    /**
     * Kind-proof backstop: re-typing a connection.
     * via delete-and-recreate (this upsert resurrects the soft-deleted row under the
     * SAME numeric id) or a hand-edited config.json. Must purge the satellite rows the
     * old service wrote. The new service's connection-scoped sweeps walk different
     * library ids and can never touch them, so without the purge dead per-service data
     * would surface in columns, filters and the artwork proxy forever.
     */
    public function testSyncFromConfigPurgesSatelliteRowsWhenAResurrectedConnectionChangesType(): void
    {
        $db = $this->createInMemoryDb();
        $this->createMediaServerSatelliteTables($db);
        $id = $this->insertConnection($db, [
            'config_key' => 'media',
            'name'       => 'Media',
            'type'       => 'plex',
            'address'    => '192.168.1.10',
            'port'       => 32400,
        ]);
        $db->exec("INSERT INTO mediaserver_titles (connection_id, service) VALUES ({$id}, 'plex')");
        $db->exec("INSERT INTO mediaserver_files (connection_id, service) VALUES ({$id}, 'plex')");
        $db->exec("INSERT INTO mediaserver_libraries (connection_id, service) VALUES ({$id}, 'plex')");
        // The delete-and-recreate workflow the UI's rejection message instructs:
        $db->exec("UPDATE connections SET deleted_at = CURRENT_TIMESTAMP WHERE id = {$id}");

        $repo = $this->createRepository($db);
        $result = $repo->syncFromConfig([
            new Connection('media', 'Media', 'jellyfin', true, '192.168.1.10', 8096, false, '', 'key', ''),
        ]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        // Same row resurrected under the new type…
        self::assertSame($id, (int) $db->querySingle("SELECT id FROM connections WHERE config_key = 'media' AND deleted_at IS NULL AND type = 'jellyfin'"));
        // …and the old service's satellite rows are gone with it.
        self::assertSame(0, (int) $db->querySingle('SELECT COUNT(*) FROM mediaserver_titles'));
        self::assertSame(0, (int) $db->querySingle('SELECT COUNT(*) FROM mediaserver_files'));
        self::assertSame(0, (int) $db->querySingle('SELECT COUNT(*) FROM mediaserver_libraries'));
    }

    /** The purge must NOT fire on an ordinary same-type update. Satellites survive a rename/re-address. */
    public function testSyncFromConfigKeepsSatelliteRowsOnASameTypeUpdate(): void
    {
        $db = $this->createInMemoryDb();
        $this->createMediaServerSatelliteTables($db);
        $id = $this->insertConnection($db, [
            'config_key' => 'media',
            'name'       => 'Media',
            'type'       => 'plex',
            'address'    => '192.168.1.10',
            'port'       => 32400,
        ]);
        $db->exec("INSERT INTO mediaserver_titles (connection_id, service) VALUES ({$id}, 'plex')");

        $repo = $this->createRepository($db);
        $result = $repo->syncFromConfig([
            new Connection('media', 'Renamed', 'plex', true, '192.168.1.99', 32400, false, '', 'key', ''),
        ]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(1, (int) $db->querySingle('SELECT COUNT(*) FROM mediaserver_titles'));
    }

    /** Minimal shapes of the seven satellite tables the type-change purge deletes from. */
    private function createMediaServerSatelliteTables(SqliteConnection $db): void
    {
        foreach ([
            'mediaserver_titles', 'mediaserver_volumes', 'mediaserver_entries',
            'mediaserver_files', 'mediaserver_labels', 'mediaserver_collections',
            'mediaserver_libraries',
        ] as $table) {
            $db->exec("CREATE TABLE {$table} (connection_id INTEGER NOT NULL, service TEXT NOT NULL)");
        }
    }

    public function testASaveDeletesOnlyTheConnectionsItNamesDeleted(): void
    {
        $db = $this->createInMemoryDb();
        $this->insertConnection($db, [
            'config_key' => 'sonarr-main',
            'name'       => 'Sonarr Main',
            'type'       => 'sonarr',
            'address'    => '192.168.1.10',
            'port'       => 8989,
        ]);
        $this->insertConnection($db, [
            'config_key' => 'radarr-main',
            'name'       => 'Radarr Main',
            'type'       => 'radarr',
            'address'    => '192.168.1.11',
            'port'       => 7878,
        ]);

        $repo = $this->createRepository($db);

        // A save that leaves radarr-main out leaves it alone, and one that names it deleted
        // deletes it, because only a person's delete removes a connection.
        $connections = [
            new Connection('sonarr-main', 'Sonarr Main', 'sonarr', true, '192.168.1.10', 8989, false, '', 'abc', ''),
        ];

        self::assertTrue($repo->syncFromConfig($connections)->isSuccess());
        $kept = $repo->listConnections();
        self::assertCount(2, $kept->isSuccess() ? $kept->getValue() : []);

        $result = $repo->syncFromConfig($connections, ['radarr-main']);
        self::assertTrue($result->isSuccess());

        $listResult = $repo->listConnections();
        /** @var list<array{config_key: string}> $rows */
        $rows = $listResult->isSuccess() ? $listResult->getValue() : [];
        self::assertCount(1, $rows);
        self::assertSame('sonarr-main', $rows[0]['config_key']);
    }

    public function testSyncFromConfigRollsBackPartialWritesOnFailure(): void
    {
        // A CHECK constraint lets the first (valid) connection insert succeed and
        // the second one fail mid-transaction. This proves two things at once:
        // the statement error surfaces as a failure (never swallowed as success),
        // and the whole batch rolls back rather than committing the partial write.
        $db = new SqliteConnection(':memory:');
        $db->exec(
            'CREATE TABLE connections (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                config_key TEXT NOT NULL UNIQUE,
                name TEXT NOT NULL,
                type TEXT NOT NULL CHECK (type <> \'bad\'),
                enabled INTEGER NOT NULL DEFAULT 1,
                address TEXT NOT NULL DEFAULT \'\',
                port INTEGER NOT NULL DEFAULT 0,
                ssl INTEGER NOT NULL DEFAULT 0,
                base_url TEXT NOT NULL DEFAULT \'\',
                api_key TEXT NOT NULL DEFAULT \'\',
                web_url TEXT NOT NULL DEFAULT \'\',
                properties_json TEXT NOT NULL DEFAULT \'{}\',
                settings_json TEXT NOT NULL DEFAULT \'{}\',
                position INTEGER NOT NULL DEFAULT 0,
                episodes_unread_since TEXT,
                deleted_at TEXT,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )',
        );
        $db->exec(\App\Core\Database\Schema\CurrentSchema::connectionDataClearsDdl());

        $repo = $this->createRepository($db);
        $connections = [
            new Connection('good', 'Good', 'sonarr', true, '10.0.0.1', 8989, false, '', 'k1', ''),
            new Connection('bad', 'Bad', 'bad', true, '10.0.0.2', 7878, false, '', 'k2', ''),
        ];

        $result = $repo->syncFromConfig($connections);
        self::assertTrue($result->isFailure(), 'A CHECK violation must surface as a failure');

        $count = $db->querySingle('SELECT COUNT(*) FROM connections');
        self::assertSame(0, $count, 'The valid first insert must roll back with the failing batch');
    }

    public function testMissingConnectionTableReportsEveryReadFailure(): void
    {
        $db = $this->createInMemoryDb();
        $db->exec('DROP TABLE connections');
        $repo = $this->createRepository($db);
        try {
            self::assertSame([true, true, true, true], [
                $repo->getIdByConfigKey('sonarr')->isDatabaseFailure(), $repo->resolveById(1)->isDatabaseFailure(),
                $repo->listStates()->isDatabaseFailure(), $repo->listConnections()->isDatabaseFailure(),
            ]);
        } finally {
            $db->close();
        }
    }

    public function testARefusedUpdateRollsBackTheEarlierInsertAndKeepsTheConnection(): void
    {
        $db = $this->createInMemoryDb();
        $this->insertConnection($db, ['config_key' => 'existing', 'name' => 'Original', 'type' => 'sonarr', 'address' => 'localhost']);
        $db->exec("CREATE TRIGGER refuse_update BEFORE UPDATE ON connections BEGIN SELECT RAISE(ABORT, 'update refused'); END");
        try {
            $result = $this->createRepository($db)->syncFromConfig([
                new Connection('new', 'New', 'sonarr', true, 'localhost', 8989, false, '', '', ''),
                new Connection('existing', 'Replacement', 'sonarr', true, 'localhost', 8989, false, '', '', ''),
            ]);
            self::assertSame([true, 1, 'Original'], [
                $result->isDatabaseFailure(), $db->querySingle('SELECT COUNT(*) FROM connections'),
                $db->querySingle("SELECT name FROM connections WHERE config_key = 'existing'"),
            ]);
            self::assertStringContainsString('update refused', $result->getMessage());
        } finally {
            $db->close();
        }
    }

    public function testARefusedTransactionBeginIsReportedWithoutDeletingConnections(): void
    {
        $db = $this->createInMemoryDb();
        $this->insertConnection($db, ['config_key' => 'existing', 'name' => 'Original', 'type' => 'sonarr', 'address' => 'localhost']);
        $db->setAuthorizer(static fn(int $action): int => $action === \SQLite3::TRANSACTION ? \SQLite3::DENY : \SQLite3::OK);
        try {
            $result = $this->createRepository($db)->syncFromConfig([]);
            self::assertSame([true, null], [
                $result->isDatabaseFailure(), $db->querySingle('SELECT deleted_at FROM connections'),
            ]);
            self::assertSame('Failed saving the connections.', $result->getMessage());
        } finally {
            $db->setAuthorizer(null);
            $db->close();
        }
    }

    public function testSyncNormalizesEveryFieldOnInsertAndUpdate(): void
    {
        $db = $this->createInMemoryDb();
        $repository = $this->createRepository($db);
        $connection = new Connection(
            '  fixture  ',
            '  Fixture  ',
            ' PLEX ',
            false,
            ' host.invalid ',
            123,
            true,
            ' /base ',
            ' fixture-key ',
            ' https://web.invalid ',
        );
        foreach ([1, 2] as $pass) {
            $result = $repository->syncFromConfig([$connection]);
            self::assertTrue($result->isSuccess());
            self::assertSame(['synced_count' => 1, 'missing' => [], 'retyped_keys' => []], $result->getValue());
            $rows = $repository->listConnections();
            self::assertTrue($rows->isSuccess());
            self::assertSame([[
                'id' => 1, 'config_key' => 'fixture', 'name' => 'Fixture', 'type' => 'plex',
                'enabled' => false, 'address' => 'host.invalid', 'port' => 123, 'ssl' => true,
                'base_url' => '/base', 'api_key' => 'fixture-key', 'web_url' => 'https://web.invalid',
            ]], $rows->getValue());
            $id = $repository->getIdByConfigKey(' fixture ');
            self::assertTrue($id->isSuccess());
            self::assertSame(1, $id->getValue());
        }
        $db->close();
    }

    /**
     * Syncs these connections and fails the test when the sync does not succeed.
     *
     * @param list<Connection> $connections
     * @param list<string> $deleted
     */
    private static function syncOrFail(ConnectionRepository $repository, array $connections, array $deleted = []): void
    {
        $synced = $repository->syncFromConfig($connections, $deleted);
        self::assertTrue($synced->isSuccess(), $synced->getMessage());
    }
}
