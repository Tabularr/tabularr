<?php

declare(strict_types=1);

namespace Tests\Integration\Backup;

use App\Backup\ConfigRestoreSection;
use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\ConfigSchema;
use App\Config\Loading\ConfigNormalizer;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationLock;
use App\Core\Database\Migration\MigrationState;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\Kernel\Definitions;
use DI\Container;
use DI\ContainerBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A restore's settings, applied to the restored tables by {@see ConfigRestoreSection} over the
 * application's own services and a migrated temporary database.
 *
 * A backup from a version with two stores carries the libraries and the connections in its
 * config.json snapshot, so the restore imports them into the restored tables once. A backup of one
 * store carries them in its tables alone. Either way the portable preferences come back, the
 * machine's wiring stays, and each connection keeps the permissions it had before the restore.
 */
final class ConfigRestoreSectionTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root;
    private string $configPath;
    private SqliteConnection $db;
    private Container $container;
    private string|false $previousDataDir;

    protected function setUp(): void
    {
        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory('config-restore'));
        $this->configPath = $this->root . '/config.json';
        $this->previousDataDir = getenv(AppDataRoot::ENV_VAR);
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        AppDataRoot::resetForTests();
        file_put_contents($this->configPath, (string) json_encode([
            'schema_version' => ConfigSchema::VERSION,
            'global_config'  => [
                // This machine's wiring. None of it may be touched by a restore.
                'db_dir'                    => $this->root,
                'log_dir'                   => 'C:/local/logs',
                'server.port'               => 7676,
                'mercure_publisher_jwt_key' => 'this-machines-secret',
                // And this machine's preferences, which the backup may replace.
                'skip_hidden'               => false,
                'mediainfo_workers'         => 2,
            ],
        ]));

        $logger = new SpyLogger();
        $this->db = new SqliteConnection($this->root . '/tabularr.db');
        (new SqliteConnectionFactory())->configure($this->db, $logger);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn($this->root . '/tabularr.db');
        $runtime = new RuntimeDatabase($logger, $this->root);
        $schema = new CacheSchema($logger);
        (new SchemaMigrator(new \App\Core\Utils\SystemMonotonicClock(), $main, $logger, $runtime, $schema, new MigrationState($this->root . '/migration.json'), new MigrationLock($this->root . '/migration.lock')))->migrate();

        $builder = new ContainerBuilder();
        $builder->addDefinitions(array_merge(
            Definitions\BackupDefinitions::definitions(),
            Definitions\ConnectionsDefinitions::definitions(),
            Definitions\CoreDefinitions::definitions(),
            Definitions\MediaInfoDefinitions::definitions(),
            Definitions\LibraryDefinitions::definitions(),
            Definitions\MediaServerDefinitions::definitions(),
            Definitions\MetadataProviderDefinitions::definitions(),
            Definitions\MediaProcessingDefinitions::definitions(),
            Definitions\RealtimeDefinitions::definitions(),
            Definitions\TasksDefinitions::definitions(),
            Definitions\UpdatesDefinitions::definitions(),
            Definitions\WebDefinitions::definitions(),
            Definitions\MediaManagerDefinitions::definitions(),
        ));
        $builder->addDefinitions([
            MainDatabase::class    => $main,
            Config::class          => new Config([], $this->configPath),
            LoggerInterface::class => $logger,
            RuntimeDatabase::class => $runtime,
            CacheSchema::class     => $schema,
        ]);
        $this->container = $builder->build();
    }

    protected function tearDown(): void
    {
        unset($this->container);
        $this->db->close();
        gc_collect_cycles();
        putenv($this->previousDataDir === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->previousDataDir);
        AppDataRoot::resetForTests();
        parent::tearDown();
    }

    /** @return iterable<string, array{mixed, bool}> */
    public static function schemaVersions(): iterable
    {
        yield 'newer numeric string' => [(string) (ConfigSchema::VERSION + 1), true];
        yield 'current numeric string' => [(string) ConfigSchema::VERSION, false];
        yield 'non-numeric string' => [(ConfigSchema::VERSION + 1) . 'invalid', false];
        yield 'absent version' => [null, false];
    }

    #[DataProvider('schemaVersions')]
    public function testOnlyANewerSchemaIsRefused(mixed $version, bool $refused): void
    {
        $before = file_get_contents($this->configPath);
        $notes = [];

        $result = $this->apply((string) json_encode(['schema_version' => $version]), $notes);

        self::assertSame($refused, $result->isInvalidArgumentFailure());
        self::assertSame($before, file_get_contents($this->configPath));
        self::assertSame(0, $this->liveRows('connections'));
    }

    /** @return iterable<string, array{string}> */
    public static function emptySnapshots(): iterable
    {
        yield 'missing snapshot' => [''];
        yield 'empty collections' => ['{"libraries":[],"connections":[]}'];
        yield 'unusable connections' => ['{"connections":[false,{}]}'];
        yield 'machine keys only' => ['{"global_config":{"db_dir":"other-host"}}'];
    }

    #[DataProvider('emptySnapshots')]
    public function testSnapshotsWithNoUsableSettingsWriteNothing(string $snapshot): void
    {
        $before = file_get_contents($this->configPath);
        $notes = [];

        $result = $this->apply($snapshot, $notes);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['libraries' => 0, 'connections' => 0, 'global' => 0, 'keys' => 0], $result->getValue());
        self::assertSame($before, file_get_contents($this->configPath));
        self::assertSame([0, 0], [$this->liveRows('connections'), $this->liveRows('libraries')]);
    }

    public function testANewerSnapshotIsRefusedBeforeAnythingIsWritten(): void
    {
        $snapshot = self::decoded($this->twoStoreSnapshot());
        $snapshot['schema_version'] = ConfigSchema::VERSION + 1;
        $before = file_get_contents($this->configPath);
        $notes = [];

        $result = $this->apply((string) json_encode($snapshot), $notes);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('were not applied. Update Tabularr, then restore the backup again.', $result->getMessage());
        self::assertSame($before, file_get_contents($this->configPath));
        self::assertSame([0, 0], [$this->liveRows('connections'), $this->liveRows('libraries')]);
        self::assertSame([$result->getMessage()], $notes);
    }

    /**
     * A backup from a version with two stores brings its connections back with their API keys,
     * because a backup restores the installation. Only one of the two has a usable key.
     */
    public function testATwoStoreBackupBringsItsConnectionsBackWithTheirKeys(): void
    {
        $notes = [];

        $result = $this->apply($this->twoStoreSnapshot(), $notes);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['libraries' => 1, 'connections' => 2, 'keys' => 1], array_intersect_key($result->getValue(), ['libraries' => 0, 'connections' => 0, 'keys' => 0]));
        self::assertSame('backup-era-key', $this->connection('sonarr_main')->apiKey);
        self::assertTrue($this->connection('sonarr_main')->enabled);
        self::assertFalse($this->connection('radarr_main')->enabled, 'The snapshot had it on with the template placeholder for a key.');
        self::assertContains('This connection was restored switched off, because Tabularr needs an API key before it can use it: Radarr Main.'
            . ' Enter the key on the ' . NameMark::of(SettingsPath::Connections->value) . NameMark::fromStars(' page, then turn on the connection\'s *Enabled* switch.'), $notes);
    }

    /** A backup snapshots config.json as it is on disk, so an editor's byte order mark rides along. */
    public function testASnapshotSavedWithAByteOrderMarkIsRestored(): void
    {
        $notes = [];

        self::assertTrue($this->apply("\xEF\xBB\xBF" . $this->twoStoreSnapshot(), $notes)->isSuccess());
        self::assertSame('backup-era-key', $this->connection('sonarr_main')->apiKey);
    }

    public function testAConnectionWhoseServiceNeedsNoKeyStaysSwitchedOn(): void
    {
        $notes = [];

        self::assertTrue($this->apply($this->twoStoreSnapshot(moreConnections: [
            'unmanic_main' => ['name' => 'Unmanic', 'type' => 'unmanic', 'enabled' => true, 'address' => 'nas.local', 'port' => 8888],
        ]), $notes)->isSuccess());

        self::assertTrue($this->connection('unmanic_main')->enabled);
        self::assertStringNotContainsString('Unmanic', implode(' ', $notes));
    }

    public function testTheKeylessNoteNamesEachConnectionAndWhatToDo(): void
    {
        $notes = [];

        self::assertTrue($this->apply($this->twoStoreSnapshot(moreConnections: [
            'lidarr_main' => ['name' => 'Lidarr Main', 'type' => 'lidarr', 'enabled' => true, 'address' => 'nas.local', 'port' => 8686, 'api_key' => 'replace-me'],
        ]), $notes)->isSuccess());

        self::assertContains('These connections were restored switched off, because Tabularr needs an API key before it can use them: Radarr Main and Lidarr Main.'
            . ' Enter each key on the ' . NameMark::of(SettingsPath::Connections->value) . NameMark::fromStars(' page, then turn on each connection\'s *Enabled* switch.'), $notes);
    }

    /** A restore lands on a machine whose media may not be mounted yet, so the path is noted and the library kept. */
    public function testLibrariesComeBackWithPathsThisMachineLacks(): void
    {
        $notes = [];

        self::assertTrue($this->apply($this->twoStoreSnapshot(), $notes)->isSuccess());

        self::assertSame(['series' => ['/srv/library/Series']], $this->storedPaths());
        self::assertContains('1 restored library path does not exist on this machine: /srv/library/Series. Fix them in ' . NameMark::of(SettingsPath::Libraries->value) . ' before scanning.', $notes);
    }

    /** A path that names no folder is noted, and its library comes back with the rest. */
    public function testAPathThatNamesNoFolderIsNotedAndItsLibraryComesBack(): void
    {
        $document = self::decoded($this->twoStoreSnapshot());
        $document['libraries'] = [...Cast::toList($document['libraries'] ?? []), ['id' => 'films', 'name' => 'Films', 'paths' => [['path' => ' /', 'media_type' => 'movie']]]];
        $notes = [];

        $result = $this->apply((string) json_encode($document), $notes);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(2, $result->getValue()['libraries']);
        self::assertSame(1, $this->db->querySingle("SELECT COUNT(*) FROM libraries WHERE config_key = 'films' AND deleted_at IS NULL"));
        self::assertContains('Library path cannot be empty for library: films. What the backup holds of it is kept. Correct the path on the ' . NameMark::of(SettingsPath::Libraries->value) . ' page.', $notes);
    }

    /**
     * The restored tables are the backup's, and the snapshot came with them, so a library the
     * tables hold and the snapshot does not name stays, and no file is taken out.
     */
    public function testALibraryTheRestoredTablesHoldStaysWhenTheSnapshotDoesNotNameIt(): void
    {
        $this->db->exec("INSERT INTO libraries (config_key, name) VALUES ('films', 'Films')");
        $this->db->exec("INSERT INTO library_paths (library_id, path, media_type) VALUES (last_insert_rowid(), '/srv/library/Films', 'movie')");
        $notes = [];

        self::assertTrue($this->apply($this->twoStoreSnapshot(), $notes)->isSuccess());

        self::assertSame(['films' => ['/srv/library/Films'], 'series' => ['/srv/library/Series']], $this->storedPaths());
    }

    /** The backup's work folders come back with it, and the count names the libraries alone. */
    public function testTheWorkFoldersComeBackAndAreNotCounted(): void
    {
        $document = self::decoded($this->twoStoreSnapshot());
        $document['libraries'] = [...Cast::toList($document['libraries'] ?? []), ['id' => 'downloads', 'name' => 'Downloads', 'kind' => 'work_folder', 'paths' => [['path' => '/downloads', 'media_type' => 'unknown']]]];
        $notes = [];

        $result = $this->apply((string) json_encode($document), $notes);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(1, $result->getValue()['libraries']);
        self::assertSame(['downloads' => ['/downloads'], 'series' => ['/srv/library/Series']], $this->storedPaths());
    }

    /** The preferences travel, and the machine's wiring stays, whichever store the backup had. */
    #[DataProvider('bothStores')]
    public function testPreferencesComeBackAndTheMachinesWiringStays(bool $twoStores): void
    {
        $notes = [];

        self::assertTrue($this->apply($twoStores ? $this->twoStoreSnapshot() : $this->oneStoreSnapshot(), $notes)->isSuccess());

        $document = self::decoded((string) file_get_contents($this->configPath));
        $global = Cast::toStringKeyedArray($document['global_config'] ?? []);
        self::assertSame([true, 6], [$global['skip_hidden'] ?? null, $global['mediainfo_workers'] ?? null]);
        self::assertSame([$this->root, 'C:/local/logs', 7676, 'this-machines-secret'], [$global['db_dir'] ?? null, $global['log_dir'] ?? null, $global['server.port'] ?? null, $global['mercure_publisher_jwt_key'] ?? null]);
        self::assertArrayNotHasKey('security_authentication_method', $global);
        self::assertArrayNotHasKey('libraries', $document, 'config.json holds no library after a restore.');
        self::assertArrayNotHasKey('connections', $document);
        self::assertSame(ConfigSchema::VERSION, $document['schema_version'] ?? null);
    }

    /** @return iterable<string, array{bool}> */
    public static function bothStores(): iterable
    {
        yield 'a backup from a version with two stores' => [true];
        yield 'a backup of one store' => [false];
    }

    /**
     * A copy of the database made by hand carries no snapshot. The restore has happened by now,
     * so that is a note and never a failure.
     */
    public function testABackupWithNoSnapshotRestoresNothingAndSaysSo(): void
    {
        $notes = [];

        $result = $this->apply('', $notes);

        self::assertTrue($result->isSuccess());
        self::assertSame(['This backup carried no copy of config.json, so the libraries and the connections are as its database holds them.'], $notes);
    }

    /** A snapshot that does not parse is left for a person rather than guessed at. */
    public function testASnapshotThatIsNotJsonIsLeftForAPerson(): void
    {
        $notes = [];

        $result = $this->apply('{"libraries": [', $notes);

        self::assertTrue($result->isSuccess());
        self::assertSame(0, $this->liveRows('libraries'));
        self::assertStringContainsString('not valid JSON', implode(' ', $notes));
    }

    /**
     * A restore creates no file in a library folder, even for a moment, and still names the path
     * this machine lacks. The folder's time is set an hour back first, so a file created and
     * deleted within the same second still moves it.
     */
    public function testARestoreLeavesALibraryFolderUntouched(): void
    {
        $folder = $this->root . '/Shows';
        mkdir($folder);
        file_put_contents($folder . '/Show (2020).mkv', '');
        $anHourAgo = time() - 3600;
        touch($folder, $anHourAgo);
        clearstatcache();
        $listingBefore = scandir($folder);
        $notes = [];

        $result = $this->apply($this->twoStoreSnapshot([
            ['path' => $folder, 'media_type' => 'series'],
            ['path' => '/srv/library/Gone', 'media_type' => 'series'],
        ]), $notes);

        clearstatcache();
        self::assertSame([true, $listingBefore, $anHourAgo], [$result->isSuccess(), scandir($folder), filemtime($folder)]);
        self::assertContains('1 restored library path does not exist on this machine: /srv/library/Gone. Fix them in ' . NameMark::of(SettingsPath::Libraries->value) . ' before scanning.', $notes);
    }

    /** A path naming a server only the snapshot carries keeps it, because the connections are imported first. */
    public function testAPathKeepsAServerOnlyTheSnapshotCarries(): void
    {
        $notes = [];

        self::assertTrue($this->apply($this->twoStoreSnapshot(
            [['path' => '/srv/library/Series', 'media_type' => 'series', 'media_servers' => ['plex_old']]],
            ['plex_old' => ['name' => 'Plex Old', 'type' => 'plex', 'address' => 'nas.local', 'api_key' => 'k']],
        ), $notes)->isSuccess());

        self::assertSame('plex_old', $this->db->querySingle('SELECT c.config_key FROM library_path_media_servers s JOIN connections c ON c.id = s.connection_id'));
    }

    /**
     * An import the tables refuse is a note, never a failure, because the database restore has
     * happened by now, and the preferences still come back.
     */
    public function testAnImportTheTablesRefuseIsANote(): void
    {
        $this->db->exec("CREATE TRIGGER refuse_connections BEFORE INSERT ON connections BEGIN SELECT RAISE(ABORT, 'connections table is unhappy'); END");
        $notes = [];

        $result = $this->apply($this->twoStoreSnapshot(), $notes);

        self::assertTrue($result->isSuccess(), 'The database restore already succeeded; this cannot undo it.');
        self::assertSame([0, 0, 4], [$result->getValue()['libraries'], $result->getValue()['connections'], $result->getValue()['global']]);
        self::assertStringContainsString("The settings of the backup's libraries and connections could not be applied: ", implode("\n", $notes));
        self::assertSame(0, $this->liveRows('libraries'));
    }

    /** A refused write of the preferences leaves config.json as it was, and says so. */
    public function testAFailedPreferencesWriteLeavesConfigJsonAsItWas(): void
    {
        $before = file_get_contents($this->configPath);
        mkdir($this->configPath . '.' . getmypid() . '.tmp');
        $notes = [];

        $result = $this->apply('{"global_config":{"skip_hidden":true}}', $notes);

        self::assertSame([true, ['libraries' => 0, 'connections' => 0, 'global' => 0, 'keys' => 0], $before], [
            $result->isSuccess(), $result->isSuccess() ? $result->getValue() : null, file_get_contents($this->configPath),
        ]);
        self::assertSame(["The backup's preferences could not be applied: Failed writing the replacement config.json."], $notes);
        rmdir($this->configPath . '.' . getmypid() . '.tmp');
    }

    /** @return iterable<string, array{array<string, mixed>|null, array<string, mixed>, list<string>, bool}> */
    public static function permissions(): iterable
    {
        $plex = ['name' => 'Plex', 'type' => 'plex', 'enabled' => true, 'address' => 'nas.local', 'port' => 32400, 'ssl' => false, 'api_key' => 'k'];
        $on = ['allowed_changes' => ['watch_history']];
        yield 'taken away since' => [$plex, $plex + $on, [], true];
        yield 'given since' => [$plex + $on, $plex, ['watch_history'], false];
        yield 'on then and now' => [$plex + $on, $plex + $on, ['watch_history'], false];
        yield 'another one given since' => [$plex + ['allowed_changes' => ['library_agents']], $plex + $on, ['library_agents'], true];
        yield 'the address moved back' => [['address' => 'other.local'] + $plex + $on, $plex + $on, [], true];
        yield 'another type under its id' => [['type' => 'emby'] + $plex + $on, $plex + $on, [], true];
        yield 'a connection that comes back' => [null, $plex + $on, [], true];
        yield 'one that comes back with nothing on' => [null, $plex, [], false];
        yield 'another spelling of the same address' => [$plex + $on, ['address' => 'NAS.local'] + $plex + $on, ['watch_history'], false];
    }

    /**
     * What Tabularr may change in a service is the say of the connection as it was before the
     * restore, and a backup grants none of it, whether its connections came in the snapshot or in
     * its tables.
     *
     * @param array<string, mixed>|null $now
     * @param array<string, mixed> $then
     * @param list<string> $kept
     */
    #[DataProvider('permissions')]
    public function testABackupBringsBackNoPermission(?array $now, array $then, array $kept, bool $named): void
    {
        $note = 'These permissions stay off, although the backup had them on, because a restore keeps the permissions each connection has now: Plex (Allow Writing Watch History).'
            . ' If Tabularr may make these changes, turn them on in the connection\'s settings on the ' . NameMark::of(SettingsPath::Connections->value) . ' page.';
        $before = $now === null ? [] : $this->connectionsFrom(['plex_main' => $now]);

        $fromSnapshot = [];
        self::assertTrue($this->apply($this->twoStoreSnapshot(null, ['plex_main' => $then]), $fromSnapshot, $before)->isSuccess());
        self::assertSame($kept, $this->allowed('plex_main'), 'from the snapshot');
        self::assertSame($named ? [$note] : [], self::permissionNotes($fromSnapshot));

        // The restored tables of a backup of one store hold the permissions the backup had.
        $this->db->exec("UPDATE connections SET settings_json = json_set(settings_json, '$.allowed_changes', json('" . json_encode($then['allowed_changes'] ?? []) . "')) WHERE config_key = 'plex_main'");
        $this->bumpConnections();
        $fromTables = [];
        self::assertTrue($this->apply($this->oneStoreSnapshot(), $fromTables, $before)->isSuccess());
        self::assertSame($kept, $this->allowed('plex_main'), 'from the tables');
        self::assertSame($named ? [$note] : [], self::permissionNotes($fromTables));
    }

    /**
     * Runs the section as a restore does, with the connections as they were before it.
     *
     * @param list<string> $notes
     * @param array<string, Connection> $before
     * @return Result<array{libraries: int, connections: int, global: int, keys: int}>
     */
    private function apply(string $snapshot, array &$notes, array $before = []): Result
    {
        $section = $this->container->get(ConfigRestoreSection::class);
        self::assertInstanceOf(ConfigRestoreSection::class, $section);

        return $section->apply($snapshot, $before, $notes);
    }

    /**
     * @param array<string, array<string, mixed>> $rows
     * @return array<string, Connection>
     */
    private function connectionsFrom(array $rows): array
    {
        $normalized = (new ConfigNormalizer())->normalizeConnections($rows);
        self::assertTrue($normalized->isSuccess(), $normalized->getMessage());

        return $normalized->getValue();
    }

    private function connection(string $id): Connection
    {
        $registry = $this->container->get(ConnectionRegistry::class);
        self::assertInstanceOf(ConnectionRegistry::class, $registry);
        $connection = $registry->getConnection($id);
        self::assertNotNull($connection, $id);

        return $connection;
    }

    /** @return list<string> */
    private function allowed(string $id): array
    {
        return array_map(static fn(\App\Connections\Registry\ConnectionChange $change): string => $change->value, $this->connection($id)->allowedChanges);
    }

    private function bumpConnections(): void
    {
        $cache = $this->container->get(\App\Core\Cache\VersionedCache::class);
        self::assertInstanceOf(\App\Core\Cache\VersionedCache::class, $cache);
        $cache->bump(\App\Core\Cache\CacheNamespace::CONFIG_CONNECTIONS)->log(self::createStub(\App\Core\Utils\ResultHandler::class), __METHOD__);
    }

    /**
     * @param list<string> $notes
     * @return list<string>
     */
    private static function permissionNotes(array $notes): array
    {
        return array_values(array_filter($notes, static fn(string $note): bool => str_contains($note, 'permissions stay off')));
    }

    private function liveRows(string $table): int
    {
        return Cast::toInt($this->db->querySingle("SELECT COUNT(*) FROM {$table} WHERE deleted_at IS NULL"));
    }

    /** @return array<string, list<string>> each library's live paths, by its id */
    private function storedPaths(): array
    {
        $rows = $this->db->query('SELECT l.config_key, p.path FROM libraries l JOIN library_paths p ON p.library_id = l.id WHERE l.deleted_at IS NULL AND p.deleted_at IS NULL ORDER BY l.config_key, p.path');
        self::assertNotFalse($rows);
        $paths = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $paths[Cast::toString($row['config_key'])][] = Cast::toString($row['path']);
        }

        return $paths;
    }

    /** @return array<string, mixed> */
    private static function decoded(string $json): array
    {
        $document = json_decode($json, true);
        self::assertIsArray($document);

        return Cast::toStringKeyedArray($document);
    }

    /**
     * The config.json of a version with two stores as it was on the machine when the backup was
     * taken: its libraries, its connections, its preferences, and another host's directories.
     *
     * @param list<array<string, mixed>>|null $paths the Series library's paths
     * @param array<string, array<string, mixed>> $moreConnections
     */
    private function twoStoreSnapshot(?array $paths = null, array $moreConnections = []): string
    {
        return (string) json_encode([
            'schema_version' => 4,
            'global_config'  => self::otherMachinesGlobal(),
            'path_mappings'  => ['client_filesystem' => 'windows', 'client_mounts' => ['Z:' => '/srv/library']],
            'connections'    => [
                'sonarr_main' => ['name' => 'Sonarr Main', 'type' => 'sonarr', 'enabled' => true, 'address' => 'nas.local', 'port' => 8989, 'ssl' => false, 'api_key' => 'backup-era-key'],
                'radarr_main' => ['name' => 'Radarr Main', 'type' => 'radarr', 'enabled' => true, 'address' => 'nas.local', 'port' => 7878, 'ssl' => false, 'api_key' => 'replace-me'],
                ...$moreConnections,
            ],
            'libraries'      => [[
                'id'    => 'series',
                'name'  => 'Series',
                'paths' => $paths ?? [['path' => '/srv/library/Series', 'media_type' => 'series']],
            ]],
        ], JSON_THROW_ON_ERROR);
    }

    /** The config.json of a version with one store, which holds no library and no connection. */
    private function oneStoreSnapshot(): string
    {
        return (string) json_encode([
            'schema_version' => ConfigSchema::VERSION,
            'global_config'  => self::otherMachinesGlobal(),
        ], JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private static function otherMachinesGlobal(): array
    {
        return [
            'db_dir'                         => '/srv/other-box/databases',
            'log_dir'                        => '/srv/other-box/logs',
            'server.port'                    => 9999,
            'mercure_publisher_jwt_key'      => 'the-other-boxes-secret',
            'security_authentication_method' => 'password',
            'skip_hidden'                    => true,
            'mediainfo_workers'              => 6,
        ];
    }
}
