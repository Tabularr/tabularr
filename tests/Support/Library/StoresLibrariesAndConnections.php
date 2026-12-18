<?php

declare(strict_types=1);

namespace Tests\Support\Library;

use App\Config\Loading\ConfigNormalizer;
use App\Connections\Registry\StoredLibrariesAndConnections;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use Tests\Support\MigrationStates;

/**
 * Gives a unit test the store of the libraries and the connections over a database of its own, as
 * the registries read it in the app.
 *
 * The database is a migrated temporary file, and the rows are written as the store reads them: each
 * entry's fields that a column holds go into that column, and the rest into `settings_json`. A
 * connection is written as a save writes it, normalized first, so its port and flags are what a save
 * stores. The libraries are written as they are given, because a test may store what a save refuses,
 * such as a path whose connection is gone, and a path a save refused goes under the library's
 * {@see StoredLibrariesAndConnections::REFUSED_PATHS}, as a save keeps it.
 */
trait StoresLibrariesAndConnections
{
    private ?SqliteConnection $storedDb = null;

    private ?MainDatabase $storedMain = null;

    /**
     * The store over a new database in `$folder` that holds `$connections` and `$libraries`.
     *
     * @param array<string, array<string, mixed>> $connections keyed by the connection's key
     * @param list<array<string, mixed>> $libraries the entries, as the copy of the libraries spells them
     */
    private function storeLibrariesAndConnections(string $folder, array $connections, array $libraries): StoredLibrariesAndConnections
    {
        $logger = self::createStub(LoggerInterface::class);
        $this->storedDb?->close();
        $path = $folder . '/tabularr.db';
        @unlink($path);
        $db = new SqliteConnection($path);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $main->method('getDatabasePath')->willReturn($path);
        (new SchemaMigrator(new SystemMonotonicClock(), $main, $logger, new RuntimeDatabase($logger, $folder), new CacheSchema($logger), MigrationStates::temporary(), MigrationStates::temporaryLock()))->migrate();
        $this->storedDb = $db;
        $this->storedMain = $main;
        $this->storeConnections($connections);
        $this->storeLibraries($libraries);

        return new StoredLibrariesAndConnections($main, new SqliteRunnerFactory(), $logger);
    }

    /**
     * Replaces every stored library and connection with these, in the database the store reads, as a
     * save of the whole lists would leave it.
     *
     * @param array<string, array<string, mixed>> $connections
     * @param list<array<string, mixed>> $libraries
     */
    private function replaceStoredLibrariesAndConnections(array $connections, array $libraries): void
    {
        $db = $this->storedDatabase();
        foreach (['library_path_media_servers', 'library_paths', 'libraries', 'connections'] as $table) {
            self::assertTrue($db->exec('DELETE FROM ' . $table), $db->lastErrorMsg());
        }
        $this->storeConnections($connections);
        $this->storeLibraries($libraries);
    }

    /** @param array<string, array<string, mixed>> $connections */
    private function storeConnections(array $connections): void
    {
        $db = $this->storedDatabase();
        $normalized = (new ConfigNormalizer())->normalizeConnections($connections);
        $entries = [];
        if ($normalized->isSuccess()) {
            foreach ($normalized->getValue() as $connection) {
                $entries[$connection->id] = $connection->toConfigArray();
            }
        } else {
            $entries = $connections;
        }
        $position = RowCast::int($db->querySingle('SELECT COUNT(*) FROM connections'));
        foreach ($entries as $key => $entry) {
            $statement = $db->prepare('INSERT INTO connections (config_key, name, type, enabled, address, port, ssl, base_url, api_key, web_url, settings_json, position)
                VALUES (:key, :name, :type, :enabled, :address, :port, :ssl, :base_url, :api_key, :web_url, :settings, :position)');
            self::assertNotFalse($statement);
            $statement->bindValue(':key', (string) $key);
            $statement->bindValue(':name', RowCast::string($entry['name'] ?? $key));
            $statement->bindValue(':type', RowCast::string($entry['type'] ?? ''));
            $statement->bindValue(':enabled', ($entry['enabled'] ?? true) ? 1 : 0, SQLITE3_INTEGER);
            $statement->bindValue(':address', RowCast::string($entry['address'] ?? ''));
            $statement->bindValue(':port', RowCast::int($entry['port'] ?? 0), SQLITE3_INTEGER);
            $statement->bindValue(':ssl', ($entry['ssl'] ?? false) ? 1 : 0, SQLITE3_INTEGER);
            $statement->bindValue(':base_url', RowCast::string($entry['base_url'] ?? ''));
            $statement->bindValue(':api_key', RowCast::string($entry['api_key'] ?? ''));
            $statement->bindValue(':web_url', RowCast::string($entry['web_url'] ?? ''));
            $statement->bindValue(':settings', self::settingsJson($entry, StoredLibrariesAndConnections::CONNECTION_COLUMNS));
            $statement->bindValue(':position', $position++, SQLITE3_INTEGER);
            self::assertNotFalse($statement->execute(), $db->lastErrorMsg());
        }
    }

    /** @param list<array<string, mixed>> $libraries */
    private function storeLibraries(array $libraries): void
    {
        $db = $this->storedDatabase();
        $position = RowCast::int($db->querySingle('SELECT COUNT(*) FROM libraries'));
        foreach ($libraries as $library) {
            $statement = $db->prepare('INSERT INTO libraries (config_key, name, description, kind, settings_json, position)
                VALUES (:key, :name, :description, :kind, :settings, :position)');
            self::assertNotFalse($statement);
            $statement->bindValue(':key', RowCast::string($library['id'] ?? ''));
            $statement->bindValue(':name', RowCast::string($library['name'] ?? $library['id'] ?? ''));
            $statement->bindValue(':description', RowCast::string($library['description'] ?? ''));
            $statement->bindValue(':kind', RowCast::string($library['kind'] ?? 'library'));
            // A path a save refused is kept in the library's settings, as its entry was written.
            $refused = $library[StoredLibrariesAndConnections::REFUSED_PATHS] ?? [];
            $settings = self::settingsJson($library, StoredLibrariesAndConnections::LIBRARY_COLUMNS);
            if (is_array($refused) && $refused !== []) {
                $settings = Json::encodeValue([...Json::decodeArrayOrEmpty($settings), StoredLibrariesAndConnections::REFUSED_PATHS => array_values($refused)]) ?? '{}';
            }
            $statement->bindValue(':settings', $settings);
            $statement->bindValue(':position', $position++, SQLITE3_INTEGER);
            self::assertNotFalse($statement->execute(), $db->lastErrorMsg());
            $libraryId = $db->lastInsertRowID();
            $paths = is_array($library['paths'] ?? null) ? $library['paths'] : [];
            foreach (array_values($paths) as $index => $path) {
                self::assertIsArray($path);
                $this->storePath($libraryId, $index, $path);
            }
        }
    }

    /** @param array<array-key, mixed> $path */
    private function storePath(int $libraryId, int $position, array $path): void
    {
        $db = $this->storedDatabase();
        $statement = $db->prepare('INSERT INTO library_paths (library_id, path, media_type, title_depth, media_manager_connection_id, settings_json, position)
            VALUES (:library, :path, :media_type, :depth, (SELECT id FROM connections WHERE config_key = :manager AND deleted_at IS NULL), :settings, :position)');
        self::assertNotFalse($statement);
        $statement->bindValue(':library', $libraryId, SQLITE3_INTEGER);
        $statement->bindValue(':path', RowCast::string($path['path'] ?? ''));
        $statement->bindValue(':media_type', RowCast::string($path['media_type'] ?? 'unknown'));
        $statement->bindValue(':depth', RowCast::int($path['title_depth'] ?? 1), SQLITE3_INTEGER);
        $statement->bindValue(':manager', RowCast::string($path['connection_id'] ?? $path['connection_config_key'] ?? ''));
        $statement->bindValue(':settings', self::settingsJson($path, StoredLibrariesAndConnections::PATH_COLUMNS));
        $statement->bindValue(':position', $position, SQLITE3_INTEGER);
        self::assertNotFalse($statement->execute(), $db->lastErrorMsg());
        $pathId = $db->lastInsertRowID();
        $servers = is_array($path['media_servers'] ?? null) ? $path['media_servers'] : [];
        foreach ($servers as $server) {
            $insert = $db->prepare('INSERT INTO library_path_media_servers (library_path_id, connection_id, created_at)
                SELECT :path, id, CURRENT_TIMESTAMP FROM connections WHERE config_key = :server AND deleted_at IS NULL');
            self::assertNotFalse($insert);
            $insert->bindValue(':path', $pathId, SQLITE3_INTEGER);
            $insert->bindValue(':server', RowCast::string($server));
            self::assertNotFalse($insert->execute(), $db->lastErrorMsg());
        }
    }

    /** The main database the store reads, for a repository a test writes through. */
    private function storedMainDatabase(): MainDatabase
    {
        self::assertNotNull($this->storedMain, 'storeLibrariesAndConnections() makes the database first.');

        return $this->storedMain;
    }

    private function storedDatabase(): SqliteConnection
    {
        self::assertNotNull($this->storedDb, 'storeLibrariesAndConnections() makes the database first.');

        return $this->storedDb;
    }

    /**
     * @param array<array-key, mixed> $entry
     * @param list<string> $columns
     */
    private static function settingsJson(array $entry, array $columns): string
    {
        $settings = array_diff_key($entry, array_flip($columns));

        return $settings === [] ? '{}' : (Json::encodeValue($settings) ?? '{}');
    }
}
