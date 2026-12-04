<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Migration;

use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Loading\ConfigNormalizer;
use App\Config\Migration\LibraryMediaServersMigration;
use App\Config\Migration\LibraryProjection;
use App\Config\Model\MountMap;
use App\Config\Writing\ConfigJsonStore;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Writing `media_servers` into each library path from the state it had before the key.
 *
 * A path that opted out gets None, a path with a list keeps it, and an Automatic path gets
 * the servers that list a live file under it. An Automatic path with no evidence gets None
 * and one warning. A path that already carries the key is the user's choice and is never
 * rewritten, and a document restored without the key is migrated again.
 */
final class LibraryMediaServersMigrationTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private string $configPath;
    private SqliteConnection $db;
    private SpyLogger $logger;
    private int $projections = 0;

    /** @var list<Connection> */
    private array $connections;

    protected function setUp(): void
    {
        $this->configPath = $this->createTemporaryDirectory('library-media-servers-migration') . '/config.json';
        $this->logger = new SpyLogger();
        $this->db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();

        $this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES
            (1, 'plex_main', 'Plex Main', 'plex'), (2, 'plex_music', 'Plex Music', 'plex'),
            (3, 'jf_main', 'Jellyfin', 'jellyfin'), (4, 'sonarr_main', 'Sonarr', 'sonarr')");
        $this->connections = [
            $this->connection('plex_main', 'plex'),
            $this->connection('plex_music', 'plex'),
            $this->connection('jf_main', 'jellyfin'),
            $this->connection('sonarr_main', 'sonarr'),
        ];

        // Series/A: Plex Main lists a live file, Jellyfin lists only a deleted one.
        $this->listedFile(1, '/media/Series/A/Show/e1.mkv', [1]);
        $this->listedFile(2, '/media/Series/A/Show/e2.mkv', [3], deleted: true);
        // Series/A-HQ sorts beside Series/A and must not count for it.
        $this->listedFile(3, '/media/Series/A-HQ/Show/e1.mkv', [2]);
        $this->listedFile(4, '/media/Series/A0/Show/e1.mkv', [2]);
        // Music: Plex Music and Jellyfin.
        $this->listedFile(5, '/media/Music/Artist/Album/01.flac', [2, 3]);
        // Series/B has a file no server lists.
        $this->listedFile(6, '/media/Series/B/Show/e1.mkv', []);
    }

    public function testEachSourceStateGetsItsList(): void
    {
        $this->writeDocument($this->preUpgradeLibraries());

        self::assertSame(8, self::assertSucceeded($this->migration()->run()));
        self::assertSame([
            '/media/Series/A'    => ['plex_main'],
            '/media/Series/A-HQ' => ['plex_music'],
            '/media/Series/B'    => [],
            '/media/Series/C'    => [],
            '/media/Series/D'    => ['jf_main'],
            '/media/Series/E'    => ['plex_music'],
            '/media/Music'       => ['jf_main', 'plex_music'],
            '/work'              => [],
            '/media/Series/F'    => [],
        ], $this->listsByPath());
        self::assertSame(1, $this->projections, 'the tables follow the file once');
    }

    public function testTheRetiredKeysAreRemovedFromEveryMigratedPath(): void
    {
        $this->writeDocument($this->preUpgradeLibraries());

        self::assertSucceeded($this->migration()->run());

        foreach ($this->paths() as $path) {
            self::assertArrayNotHasKey('media_server_connection_ids', $path);
            if ($path['path'] !== '/media/Series/E') {
                self::assertArrayNotHasKey('media_servers_disabled', $path);
            }
        }
    }

    /** One warning per Automatic path with no evidence, and none for a work folder or an opt-out. */
    public function testAnAutomaticPathWithNoEvidenceWarnsOnce(): void
    {
        $this->writeDocument($this->preUpgradeLibraries());

        self::assertSucceeded($this->migration()->run());
        self::assertSucceeded($this->migration()->run());

        self::assertSame([
            'Library path /media/Series/B has no media server after the upgrade, because no server lists a file under it.'
                . ' Open the path in ' . SettingsPath::Libraries->value . ' to see which servers have its folder.',
            'Library path /media/Series/F has no media server after the upgrade, because no server lists a file under it.'
                . ' Open the path in ' . SettingsPath::Libraries->value . ' to see which servers have its folder.',
        ], $this->logger->messagesAt(LogLevel::Warning));
    }

    public function testAnInstallWithNoMediaServerWarnsAboutNothing(): void
    {
        $this->connections = [$this->connection('sonarr_main', 'sonarr')];
        $this->writeDocument([['id' => 'series', 'name' => 'Series', 'paths' => [
            ['path' => '/media/Series/B', 'media_type' => 'series'],
        ]]], connections: ['sonarr_main' => ['type' => 'sonarr', 'address' => 'localhost']]);

        self::assertSame(1, self::assertSucceeded($this->migration()->run()));
        self::assertSame(['/media/Series/B' => []], $this->listsByPath());
        self::assertSame([], $this->logger->messagesAt(LogLevel::Warning));
    }

    /** The second boot finds every key and reads the document without writing it. */
    public function testAMigratedDocumentIsLeftAlone(): void
    {
        $this->writeDocument($this->preUpgradeLibraries());
        self::assertSucceeded($this->migration()->run());
        $after = (string) file_get_contents($this->configPath);

        self::assertSame(0, self::assertSucceeded($this->migration()->run()));
        self::assertSame($after, (string) file_get_contents($this->configPath));
        self::assertSame(1, $this->projections);
    }

    /** A config.json restored from a backup taken before the key existed is migrated again. */
    public function testARestoredDocumentWithoutTheKeyIsMigrated(): void
    {
        $this->writeDocument($this->preUpgradeLibraries());
        self::assertSucceeded($this->migration()->run());
        $this->writeDocument([['id' => 'series', 'name' => 'Series', 'paths' => [
            ['path' => '/media/Series/A', 'media_type' => 'series'],
        ]]]);

        self::assertSame(1, self::assertSucceeded($this->migration()->run()));
        self::assertSame(['/media/Series/A' => ['plex_main']], $this->listsByPath());
    }

    /**
     * Without evidence every Automatic path would read as None, so nothing is written. The
     * retired keys stay for ConfigNormalizer to read, and the failure is an Error, which the
     * Events page lists.
     */
    public function testAFailedEvidenceReadWritesNothing(): void
    {
        $this->writeDocument($this->preUpgradeLibraries());
        $before = (string) file_get_contents($this->configPath);
        $this->db->exec('DROP TABLE mediaserver_files');

        $result = $this->migration()->run();

        self::assertTrue($result->isFailure());
        self::assertSame(LogLevel::Error, $result->getLogLevel());
        self::assertStringContainsString('config.json keeps its old media server settings, and the next start tries again', $result->getMessage());
        self::assertNotNull($result->getCause(), 'the database error travels with it');
        self::assertSame($before, (string) file_get_contents($this->configPath));
        self::assertSame(0, $this->projections);
        $lists = $this->listsByPath();
        self::assertSame('absent', $lists['/media/Series/A']);
        self::assertSame(['plex_music'], $lists['/media/Series/E'], 'a path that had the key keeps it');

        $document = (new ConfigDocumentLoader())->load($this->configPath)->getValue();
        $normalizer = new ConfigNormalizer();
        $connections = self::assertSucceeded($normalizer->normalizeConnections((array) $document['connections']));
        $read = [];
        foreach (self::assertSucceeded($normalizer->normalizeLibraries((array) $document['libraries'], $connections)) as $library) {
            foreach ($library->paths as $path) {
                $read[$path->path] = $path->mediaServers;
            }
        }
        self::assertSame(['plex_main', 'plex_music', 'jf_main'], $read['/media/Series/A'], 'an Automatic path keeps every server');
        self::assertSame(['jf_main'], $read['/media/Series/D']);
        self::assertSame([], $read['/media/Series/C']);
    }

    /** The next start reads the evidence once it is readable again and migrates every path. */
    public function testTheNextStartRetriesAFailedEvidenceRead(): void
    {
        $this->writeDocument($this->preUpgradeLibraries());
        $this->db->exec('ALTER TABLE mediaserver_files RENAME TO mediaserver_files_unreadable');
        $failed = $this->migration()->run();
        self::assertTrue($failed->isFailure());
        $this->db->exec('ALTER TABLE mediaserver_files_unreadable RENAME TO mediaserver_files');

        self::assertSame(8, self::assertSucceeded($this->migration()->run()));
        self::assertSame([
            '/media/Series/A'    => ['plex_main'],
            '/media/Series/A-HQ' => ['plex_music'],
            '/media/Series/B'    => [],
            '/media/Series/C'    => [],
            '/media/Series/D'    => ['jf_main'],
            '/media/Series/E'    => ['plex_music'],
            '/media/Music'       => ['jf_main', 'plex_music'],
            '/work'              => [],
            '/media/Series/F'    => [],
        ], $this->listsByPath());
        self::assertSame(1, $this->projections);
    }

    public function testAnUnreadableDocumentIsAFailure(): void
    {
        file_put_contents($this->configPath, '{ not json');

        self::assertTrue($this->migration()->run()->isFailure());
    }

    /** A settings bundle from before the key is migrated in memory, and config.json is not touched. */
    public function testBundleLibrariesAreMigratedWithoutWritingConfig(): void
    {
        $this->writeDocument([]);
        $before = (string) file_get_contents($this->configPath);

        $result = $this->migration()->migrateBundleLibraries([
            ['id' => 'series', 'name' => 'Series', 'paths' => [
                ['path' => '/media/Series/A', 'media_type' => 'series'],
                ['path' => '/media/Series/B', 'media_type' => 'series', 'media_servers_disabled' => true],
                ['path' => '/media/Series/E', 'media_type' => 'series', 'media_servers' => ['plex_music']],
            ]],
        ], []);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([['id' => 'series', 'name' => 'Series', 'paths' => [
            ['path' => '/media/Series/A', 'media_type' => 'series', 'media_servers' => ['plex_main']],
            ['path' => '/media/Series/B', 'media_type' => 'series', 'media_servers' => []],
            ['path' => '/media/Series/E', 'media_type' => 'series', 'media_servers' => ['plex_music']],
        ]]], $result->getValue());
        self::assertSame($before, (string) file_get_contents($this->configPath));
        self::assertSame(0, $this->projections);
    }

    /**
     * A bundle imports its connections before its libraries, so a path naming a server only
     * the bundle carries keeps it, and a key that is no media server is still dropped.
     */
    public function testABundlePathKeepsAServerOnlyTheBundleCarries(): void
    {
        $this->writeDocument([]);

        $result = $this->migration()->migrateBundleLibraries([
            ['id' => 'series', 'name' => 'Series', 'paths' => [
                ['path' => '/media/Series/G', 'media_type' => 'series', 'media_server_connection_ids' => ['emby_new', 'radarr_new', 'jf_main']],
            ]],
        ], [
            ['id' => 'emby_new', 'name' => 'Emby', 'type' => 'emby'],
            ['id' => 'radarr_new', 'name' => 'Radarr', 'type' => 'radarr'],
        ]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(
            ['emby_new', 'jf_main'],
            self::firstPath($result->getValue())['media_servers'] ?? null,
        );
    }

    /** A restore reads the snapshot's connections as config.json keys them, by id. */
    public function testARestoredSnapshotPathKeepsAServerOnlyTheSnapshotCarries(): void
    {
        $this->writeDocument([]);

        $result = $this->migration()->migrateRestoredLibraries([
            ['id' => 'series', 'name' => 'Series', 'paths' => [
                ['path' => '/media/Series/G', 'media_type' => 'series', 'media_server_connection_ids' => ['emby_old']],
            ]],
        ], ['emby_old' => ['name' => 'Emby', 'type' => 'emby']]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['emby_old'], self::firstPath($result->getValue())['media_servers'] ?? null);
    }

    /** One warning per unserved path names the restore, so the Events page says where it came from. */
    public function testARestoredAutomaticPathWithNoEvidenceWarnsForTheRestore(): void
    {
        $this->writeDocument([]);

        self::assertTrue($this->migration()->migrateRestoredLibraries([
            ['id' => 'series', 'name' => 'Series', 'paths' => [['path' => '/media/Series/B', 'media_type' => 'series']]],
        ], [])->isSuccess());

        self::assertSame(
            ['Library path /media/Series/B has no media server after the restore, because no server lists a file under it.'
                . ' Open the path in ' . SettingsPath::Libraries->value . ' to see which servers have its folder.'],
            $this->logger->messagesAt(LogLevel::Warning),
        );
    }

    // helpers

    /** @return list<array<string, mixed>> */
    private function preUpgradeLibraries(): array
    {
        return [
            ['id' => 'series', 'name' => 'Series', 'paths' => [
                ['path' => '/media/Series/A', 'media_type' => 'series'],
                ['path' => '/media/Series/A-HQ', 'media_type' => 'series', 'media_server_connection_ids' => []],
                ['path' => '/media/Series/B', 'media_type' => 'series'],
                ['path' => '/media/Series/C', 'media_type' => 'series', 'media_servers_disabled' => true, 'media_server_connection_ids' => ['plex_main']],
                ['path' => '/media/Series/D', 'media_type' => 'series', 'media_server_connection_ids' => ['jf_main', 'gone']],
                ['path' => '/media/Series/E', 'media_type' => 'series', 'media_servers' => ['plex_music'], 'media_servers_disabled' => true],
            ]],
            ['id' => 'music', 'name' => 'Music', 'paths' => [
                ['path' => '/media/Music/', 'media_type' => 'music'],
            ]],
            ['id' => 'work', 'name' => 'Work', 'kind' => 'work_folder', 'paths' => [
                ['path' => '/work', 'media_type' => 'unknown'],
            ]],
            ['id' => 'empty', 'name' => 'Empty', 'paths' => [
                ['path' => '/media/Series/F', 'media_type' => 'series'],
            ]],
        ];
    }

    /**
     * @param list<array<string, mixed>> $libraries
     * @param array<string, array<string, mixed>>|null $connections
     */
    private function writeDocument(array $libraries, ?array $connections = null): void
    {
        file_put_contents($this->configPath, (string) json_encode([
            'schema_version' => 3,
            'global_config'  => ['trash_dir' => '/tmp/trash'],
            'connections'    => $connections ?? [
                'plex_main'   => ['type' => 'plex', 'address' => 'localhost'],
                'plex_music'  => ['type' => 'plex', 'address' => 'localhost'],
                'jf_main'     => ['type' => 'jellyfin', 'address' => 'localhost'],
                'sonarr_main' => ['type' => 'sonarr', 'address' => 'localhost'],
            ],
            'libraries'      => $libraries,
        ], JSON_THROW_ON_ERROR));
    }

    /** @return list<array<string, mixed>> */
    private function paths(): array
    {
        $result = (new ConfigDocumentLoader())->load($this->configPath);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $paths = [];
        foreach ((array) ($result->getValue()['libraries'] ?? []) as $library) {
            self::assertIsArray($library);
            foreach ((array) ($library['paths'] ?? []) as $path) {
                self::assertIsArray($path);
                /** @var array<string, mixed> $path */
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /** @return array<string, mixed> */
    private function listsByPath(): array
    {
        $lists = [];
        foreach ($this->paths() as $path) {
            $lists[rtrim(is_string($path['path'] ?? null) ? $path['path'] : '', '/')] = $path['media_servers'] ?? 'absent';
        }

        return $lists;
    }

    /**
     * @param array<array-key, mixed> $libraries
     * @return array<array-key, mixed>
     */
    private static function firstPath(array $libraries): array
    {
        $library = $libraries[0] ?? null;
        self::assertIsArray($library);
        $paths = $library['paths'] ?? null;
        self::assertIsArray($paths);
        self::assertIsArray($paths[0] ?? null);

        return $paths[0];
    }

    /** @param list<int> $connectionIds */
    private function listedFile(int $id, string $filePath, array $connectionIds, bool $deleted = false): void
    {
        $deletedAt = $deleted ? "'2026-10-01 00:00:00'" : 'NULL';
        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, deleted_at, created_at)
            VALUES ({$id}, '{$filePath}', '" . basename($filePath) . "', 'mkv', 1, 1, {$deletedAt}, '2026-10-01 00:00:00')");
        foreach ($connectionIds as $connectionId) {
            $this->db->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at)
                VALUES ({$id}, {$connectionId}, 'plex', '{$id}-{$connectionId}', '2026-10-01', '2026-10-01')");
        }
    }

    private function connection(string $id, string $type): Connection
    {
        return new Connection($id, $id, $type, true, 'localhost', 1, false, '', 'key', '');
    }

    private function migration(): LibraryMediaServersMigration
    {
        $resultHandler = new ResultHandler(self::createStub(LoggerInterface::class));
        $versionedCache = self::createStub(VersionedCache::class);
        $versionedCache->method('bump')->willReturn(Result::successWithInt(1));

        $config = self::createStub(Config::class);
        $config->method('getConfigJsonPath')->willReturn($this->configPath);
        $config->method('getMountMap')->willReturn(new MountMap([]));

        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnections')->willReturn($this->connections);

        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);

        $projection = new class ($this->projections) implements LibraryProjection {
            public function __construct(private int &$count) {}

            public function projectLibrariesFromConfig(): Result
            {
                $this->count++;

                return Result::success('projected');
            }
        };

        return new LibraryMediaServersMigration(
            new ConfigJsonStore(new ConfigDocumentLoader(), new ConfigNormalizer(), $versionedCache, $resultHandler),
            new ConfigDocumentLoader(),
            $config,
            $registry,
            $main,
            new SqliteRunnerFactory(),
            $versionedCache,
            $projection,
            $this->logger,
            $resultHandler,
        );
    }
}
