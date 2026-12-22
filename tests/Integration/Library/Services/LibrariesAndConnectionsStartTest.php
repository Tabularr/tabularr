<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Services;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\Writing\LibrariesAndConnectionsCopy;
use App\Core\Background\BackgroundSupervisor;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationLock;
use App\Core\Database\Migration\MigrationState;
use App\Core\Database\Migration\OtherRootsCopy;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\Migration\SharedCopyGuard;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Kernel\Definitions;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Services\LibrariesAndConnectionsSave;
use App\Library\Services\LibrariesAndConnectionsStart;
use App\Library\Services\LibrariesKeptAside;
use App\MediaServer\MediaServerIdentityRefresh;
use DI\Container;
use DI\ContainerBuilder;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * What a start does about the libraries and the connections, over the application's container and
 * a migrated database: the database is their one store, and a start imports a document only after
 * an update from a version with two stores and into a new database.
 */
final class LibrariesAndConnectionsStartTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string NOW = '2026-12-01 10:00:00';

    private string $root = '';
    private string $databaseFolder = '';
    private ?Container $container = null;
    private ?SqliteConnection $db = null;
    private ?SpyLogger $logger = null;
    private string|false $previousDataDir = false;

    protected function setUp(): void
    {
        $this->previousDataDir = getenv(AppDataRoot::ENV_VAR);
        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory('one-store-start'));
        $this->databaseFolder = $this->root . '/databases';
        foreach ([$this->root . '/trash', $this->databaseFolder, $this->root . '/Movies', $this->root . '/Shows'] as $folder) {
            mkdir($folder);
        }
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        AppDataRoot::resetForTests();
    }

    protected function tearDown(): void
    {
        $this->container = null;
        $this->db?->close();
        $this->db = null;
        gc_collect_cycles();
        putenv($this->previousDataDir === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->previousDataDir);
        AppDataRoot::setSeedConfigPathForTests(null);
        AppDataRoot::resetForTests();
        parent::tearDown();
    }

    /**
     * The first start after an update from a version with two stores imports config.json's blocks a
     * last time, writes the copy, and writes config.json at schema 5 without them.
     */
    public function testAnUpdateMovesTheBlocksOfConfigJsonIntoTheDatabaseAndTheCopy(): void
    {
        $this->writeConfig(4, $this->libraries(['Movies', 'Shows']), $this->connections());
        $this->open();

        $started = $this->start()->run();

        self::assertTrue($started->isSuccess(), $started->getMessage());
        self::assertSame(['movies', 'shows'], $this->liveLibraries());
        self::assertSame(['plex', 'radarr'], $this->liveConnections());
        $config = $this->readJson($this->root . '/config.json');
        self::assertSame(5, $config['schema_version'] ?? null);
        self::assertArrayNotHasKey('libraries', $config);
        self::assertArrayNotHasKey('connections', $config);
        self::assertIsArray($config['global_config'] ?? null);
        self::assertSame($this->root . '/trash', $config['global_config']['trash_dir'] ?? null, 'The machine\'s wiring stays in config.json.');
        $copy = $this->readJson($this->copyPath());
        self::assertSame(LibrariesAndConnectionsCopy::FORMAT, $copy['format'] ?? null);
        self::assertSame(['movies', 'shows'], array_column(is_array($copy['libraries'] ?? null) ? $copy['libraries'] : [], 'id'));
        self::assertSame(['plex', 'radarr'], $this->sortedKeys($copy['connections'] ?? null));
        self::assertFileDoesNotExist($this->root . '/' . LibrariesAndConnectionsStart::KEPT_ASIDE_FILE);
    }

    /**
     * An update whose config.json would take more files out of the Media Table than the bulk
     * deletion guard allows keeps the libraries the database holds, keeps config.json as it was in
     * the file Settings, Status names, and still writes config.json at schema 5, because a start
     * cannot wait for a person.
     */
    public function testAnUpdateThatWouldTakeTooManyFilesKeepsTheTablesAndKeepsConfigJsonAside(): void
    {
        $this->writeConfig(4, $this->libraries(['Movies', 'Shows']), $this->connections());
        $this->open();
        self::assertTrue($this->start()->run()->isSuccess());
        $this->addFiles('Shows', 40);
        $this->addFiles('Movies', 10);
        $this->writeConfig(4, $this->libraries(['Movies']), $this->connections());

        $started = $this->start()->run();

        self::assertTrue($started->isSuccess(), $started->getMessage());
        self::assertSame(['movies', 'shows'], $this->liveLibraries(), 'The library config.json left out keeps its row.');
        self::assertSame(50, $this->db()->querySingle('SELECT COUNT(*) FROM media_files WHERE deleted_at IS NULL'), 'No file left the Media Table.');
        $keptAside = $this->root . '/' . LibrariesAndConnectionsStart::KEPT_ASIDE_FILE;
        self::assertFileExists($keptAside);
        self::assertSame(['movies'], array_column(is_array($this->readJson($keptAside)['libraries'] ?? null) ? $this->readJson($keptAside)['libraries'] : [], 'id'));
        $config = $this->readJson($this->root . '/config.json');
        self::assertSame(5, $config['schema_version'] ?? null);
        self::assertArrayNotHasKey('libraries', $config);
        self::assertSame('40', $this->setting(LibrariesKeptAside::KEY_AFFECTED));
        self::assertSame($keptAside, $this->setting(LibrariesKeptAside::KEY_KEPT_FILE));
    }

    /**
     * With the Bulk Delete Guard turned off, an update takes out the library config.json left
     * out, as the version before would have, and keeps nothing aside.
     */
    public function testAnUpdateWithTheGuardOffTakesOutTheLibraryConfigJsonLeftOut(): void
    {
        $this->writeConfig(4, $this->libraries(['Movies', 'Shows']), $this->connections());
        $this->open(['library.bulk_delete_guard_percent' => 100]);
        self::assertTrue($this->start()->run()->isSuccess());
        $this->addFiles('Shows', 40);
        $this->addFiles('Movies', 10);
        $this->writeConfig(4, $this->libraries(['Movies']), $this->connections());

        $started = $this->start()->run();

        self::assertTrue($started->isSuccess(), $started->getMessage());
        self::assertSame(['movies'], $this->liveLibraries());
        self::assertSame(10, $this->db()->querySingle('SELECT COUNT(*) FROM media_files WHERE deleted_at IS NULL'));
        self::assertFileDoesNotExist($this->root . '/' . LibrariesAndConnectionsStart::KEPT_ASIDE_FILE);
        self::assertArrayNotHasKey('libraries', $this->readJson($this->root . '/config.json'));
    }

    /**
     * An update whose removal cannot be counted takes nothing out, because an unmeasured removal
     * never reads as small enough, and leaves config.json with its blocks for the next start.
     */
    public function testAnUpdateWhoseRemovalCannotBeCountedTakesNothingOutAndTriesAgain(): void
    {
        $scope = self::createStub(MediaFileScopeRepository::class);
        $scope->method('countLiveFilesUnderPaths')->willReturn(Result::databaseFailure('database is locked'));
        $scope->method('countLiveFiles')->willReturn(Result::databaseFailure('database is locked'));
        $this->writeConfig(4, $this->libraries(['Movies', 'Shows']), $this->connections());
        $this->open(services: [MediaFileScopeRepository::class => $scope]);
        self::assertTrue($this->start()->run()->isSuccess());
        $this->addFiles('Shows', 40);
        $this->writeConfig(4, $this->libraries(['Movies']), $this->connections());

        self::assertTrue($this->start()->run()->isSuccess(), 'A start goes on, because the libraries the database holds still serve.');

        self::assertNotNull($this->logger);
        self::assertCount(1, array_filter($this->logger->messagesAt(LogLevel::Error), static fn(string $message): bool => str_contains($message, 'the next start tries again')));
        self::assertSame(['movies', 'shows'], $this->liveLibraries());
        self::assertSame(40, $this->db()->querySingle('SELECT COUNT(*) FROM media_files WHERE deleted_at IS NULL'));
        $config = $this->readJson($this->root . '/config.json');
        self::assertSame(4, $config['schema_version'] ?? null);
        self::assertSame(['movies'], array_column(is_array($config['libraries'] ?? null) ? $config['libraries'] : [], 'id'));
    }

    /**
     * The first start after an update brings back, turned off and with their data, the connections
     * the version before stopped using without showing them, after it imports config.json, so each
     * takes a name no connection config.json brought holds, Settings lists each, the copy holds
     * it, and the Events page names them.
     */
    public function testAnUpdateBringsBackTheConnectionsAnEarlierVersionHid(): void
    {
        $this->writeConfig(4, $this->libraries(['Movies', 'Shows']), $this->connections());
        $this->open();
        foreach ([
            "INSERT INTO connections (config_key, name, type, enabled, address, port, api_key, deleted_at, properties_json) VALUES ('sonarr', 'Sonarr', 'sonarr', 1, '127.0.0.1', 9, 'k', '" . self::NOW . "', '{\"config.missing\":{}}')",
            "INSERT INTO connections (config_key, name, type, enabled, address, port, api_key, deleted_at, properties_json) VALUES ('plex@jellyfin', 'Plex', 'jellyfin', 1, '127.0.0.1', 9, 'k', '" . self::NOW . "', '{\"config.missing\":{}}')",
        ] as $sql) {
            self::assertTrue($this->db()->exec($sql), $this->db()->lastErrorMsg());
        }

        $started = $this->start()->run();

        self::assertTrue($started->isSuccess(), $started->getMessage());
        self::assertSame(['plex', 'plex-jellyfin', 'radarr', 'sonarr'], $this->liveConnections());
        self::assertSame(['Plex (Jellyfin)', 'Sonarr'], $this->column('SELECT name FROM connections WHERE enabled = 0 AND deleted_at IS NULL ORDER BY name'));
        self::assertSame(['plex', 'plex-jellyfin', 'radarr', 'sonarr'], $this->sortedKeys($this->readJson($this->copyPath())['connections'] ?? null));
        self::assertNotNull($this->logger);
        self::assertSame(
            [NameMark::fromStars('An earlier version of Tabularr stopped using Sonarr and Plex without showing them, so Tabularr brought them back, turned off and with their data, and *Settings* lists Plex as Plex (Jellyfin). Turn them on or delete them in *Settings*, on the *Connections* page.')],
            array_values(array_filter($this->logger->messagesAt(LogLevel::Warning), static fn(string $message): bool => str_starts_with($message, 'An earlier version'))),
        );
    }

    /**
     * A config.json an older install left in the program folder seeds a data root that has none,
     * and the first start moves its libraries and connections into the database and the copy, as
     * it moves those of a config.json the data root held.
     */
    public function testAConfigJsonInTheProgramFolderBringsItsLibrariesAndConnections(): void
    {
        $this->writeConfig(4, $this->libraries(['Movies', 'Shows']), $this->connections());
        $seed = $this->root . '/program-config.json';
        self::assertTrue(rename($this->root . '/config.json', $seed));
        AppDataRoot::setSeedConfigPathForTests($seed);
        $this->open();

        $started = $this->start()->run();

        self::assertTrue($started->isSuccess(), $started->getMessage());
        self::assertSame(['movies', 'shows'], $this->liveLibraries());
        self::assertSame(['plex', 'radarr'], $this->liveConnections());
        $config = $this->readJson($this->root . '/config.json');
        self::assertSame(5, $config['schema_version'] ?? null);
        self::assertArrayNotHasKey('libraries', $config);
        self::assertSame(['plex', 'radarr'], $this->sortedKeys($this->readJson($this->copyPath())['connections'] ?? null));
    }

    /**
     * A connection an earlier version kept in use under a retired `key@type` ID is no connection in
     * use until the start brings it back, so the import of config.json does not save it again as a
     * new connection that is turned on, and it comes back once, turned off.
     */
    public function testAnUpdateBringsBackAConnectionUnderARetiredIdOnce(): void
    {
        $this->writeConfig(4, $this->libraries(['Movies']), $this->connections());
        $this->open();
        self::assertTrue($this->db()->exec("INSERT INTO connections (config_key, name, type, enabled, address, port, api_key, deleted_at, properties_json) VALUES ('emby@jellyfin', 'Emby', 'jellyfin', 1, '127.0.0.1', 9, 'k', NULL, '{}')"), $this->db()->lastErrorMsg());

        $started = $this->start()->run();

        self::assertTrue($started->isSuccess(), $started->getMessage());
        self::assertSame(['emby-jellyfin:Emby:0', 'plex:Plex:1', 'radarr:Radarr:1'], $this->column("SELECT config_key || ':' || name || ':' || enabled FROM connections WHERE deleted_at IS NULL ORDER BY config_key"));
        self::assertSame(3, $this->db()->querySingle('SELECT COUNT(*) FROM connections'));
        self::assertNotNull($this->logger);
        self::assertSame([], $this->logger->messagesAt(LogLevel::Error));
    }

    /** Once the database is the one store, a hand edit of config.json or of the copy changes nothing. */
    public function testAHandEditOfConfigJsonOrOfTheCopyChangesNothing(): void
    {
        $this->writeConfig(4, $this->libraries(['Movies', 'Shows']), $this->connections());
        $this->open();
        self::assertTrue($this->start()->run()->isSuccess());
        $copyBefore = (string) file_get_contents($this->copyPath());

        $config = $this->readJson($this->root . '/config.json');
        $config['libraries'] = $this->libraries(['Movies']);
        $config['connections'] = [];
        file_put_contents($this->root . '/config.json', json_encode($config, JSON_THROW_ON_ERROR));
        file_put_contents($this->copyPath(), json_encode(['format' => LibrariesAndConnectionsCopy::FORMAT, 'connections' => (object) [], 'libraries' => []], JSON_THROW_ON_ERROR));
        $started = $this->start()->run();

        self::assertTrue($started->isSuccess(), $started->getMessage());
        self::assertSame(['movies', 'shows'], $this->liveLibraries());
        self::assertSame(['plex', 'radarr'], $this->liveConnections());
        self::assertNotSame($copyBefore, (string) file_get_contents($this->copyPath()), 'The start leaves the edited copy as it is.');
    }

    /**
     * A new database, as after Start New Database or a database that was lost, takes the libraries
     * and the connections from the copy, with what the copy keeps of each connection's settings.
     */
    public function testANewDatabaseImportsTheCopy(): void
    {
        $this->writeConfig(5, null, null);
        $connections = $this->connections();
        $connections['plex']['allowed_changes'] = ['watch_history'];
        file_put_contents($this->copyPath(), json_encode([
            'format'      => LibrariesAndConnectionsCopy::FORMAT,
            'connections' => $connections,
            'libraries'   => $this->libraries(['Movies', 'Shows']),
        ], JSON_THROW_ON_ERROR));
        $this->open();

        $started = $this->start()->run();

        self::assertTrue($started->isSuccess(), $started->getMessage());
        self::assertSame(['movies', 'shows'], $this->liveLibraries());
        self::assertSame(['plex', 'radarr'], $this->liveConnections());
        $settings = $this->db()->querySingle("SELECT settings_json FROM connections WHERE config_key = 'plex'");
        self::assertIsString($settings);
        self::assertStringContainsString('watch_history', $settings);
    }

    /**
     * A person who removes every library and every connection and then starts a new database gets
     * none of them back, because each removal wrote the copy from what the database held then, so
     * the copy the new database reads holds none.
     */
    public function testANewDatabaseAfterEveryLibraryAndConnectionWasRemovedStaysEmpty(): void
    {
        $this->writeConfig(5, null, null);
        file_put_contents($this->copyPath(), json_encode([
            'format'      => LibrariesAndConnectionsCopy::FORMAT,
            'connections' => $this->connections(),
            'libraries'   => $this->libraries(['Movies', 'Shows']),
        ], JSON_THROW_ON_ERROR));
        $this->open();
        self::assertTrue($this->start()->run()->isSuccess());
        self::assertSame(['movies', 'shows'], $this->liveLibraries());
        $save = $this->container()->get(LibrariesAndConnectionsSave::class);
        self::assertInstanceOf(LibrariesAndConnectionsSave::class, $save);

        $libraries = $save->saveLibraries([], requirePathsExist: false, keepUnsubmittedWorkFolders: false);
        self::assertTrue($libraries->isSuccess(), $libraries->getMessage());
        $connections = $save->saveConnections([], ['plex', 'radarr']);
        self::assertTrue($connections->isSuccess(), $connections->getMessage());
        self::assertSame([[], []], [$this->liveLibraries(), $this->liveConnections()]);
        $copy = $this->readJson($this->copyPath());
        self::assertSame([[], []], [is_array($copy['libraries'] ?? null) ? $copy['libraries'] : null, $this->sortedKeys($copy['connections'] ?? null)], 'The removals wrote the copy empty.');

        $this->db()->close();
        foreach (glob($this->databaseFolder . '/tabularr.db*') ?: [] as $file) {
            unlink($file);
        }
        $this->open();
        self::assertTrue($this->start()->run()->isSuccess());

        self::assertSame([[], []], [$this->liveLibraries(), $this->liveConnections()]);
    }

    /**
     * A config.json from a version with two stores whose blocks name no library and no connection
     * leaves a new database empty, so the move writes no copy from it, and the copy's libraries and
     * connections go into the new database whole.
     */
    public function testAMoveThatImportsNothingLeavesTheCopyToTheNewDatabase(): void
    {
        $this->writeConfig(4, [], []);
        file_put_contents($this->copyPath(), json_encode([
            'format'      => LibrariesAndConnectionsCopy::FORMAT,
            'connections' => $this->connections(),
            'libraries'   => $this->libraries(['Movies', 'Shows']),
        ], JSON_THROW_ON_ERROR));
        $this->open();

        $started = $this->start()->run();

        self::assertTrue($started->isSuccess(), $started->getMessage());
        self::assertSame(['movies', 'shows'], $this->liveLibraries());
        self::assertSame(['plex', 'radarr'], $this->liveConnections());
        $copy = $this->readJson($this->copyPath());
        self::assertSame(['movies', 'shows'], array_column(is_array($copy['libraries'] ?? null) ? $copy['libraries'] : [], 'id'));
        self::assertSame(['plex', 'radarr'], $this->sortedKeys($copy['connections'] ?? null));
        $config = $this->readJson($this->root . '/config.json');
        self::assertSame(5, $config['schema_version'] ?? null);
        self::assertArrayNotHasKey('libraries', $config);
    }

    /**
     * A database that holds a removed library is not new, so the copy is not imported into it,
     * because the person removed that library from this database.
     */
    public function testADatabaseWithOnlyARemovedLibraryIsNotNew(): void
    {
        $this->writeConfig(5, null, null);
        file_put_contents($this->copyPath(), json_encode([
            'format'      => LibrariesAndConnectionsCopy::FORMAT,
            'connections' => $this->connections(),
            'libraries'   => $this->libraries(['Movies']),
        ], JSON_THROW_ON_ERROR));
        $this->open();
        self::assertTrue($this->db()->exec("INSERT INTO libraries (config_key, name, deleted_at, created_at, updated_at) VALUES ('old', 'Old', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')"));

        self::assertTrue($this->start()->run()->isSuccess());

        self::assertSame([], $this->liveLibraries());
        self::assertSame([], $this->liveConnections());
    }

    /**
     * A data root with no shared-copy marker of its own, whose `db_dir` names a folder that holds
     * one, opens another data root's copy, so it imports neither its config.json nor its copy.
     */
    public function testARootThatOpensAnotherRootsCopyImportsNothingIntoIt(): void
    {
        $this->writeConfig(4, $this->libraries(['Movies']), $this->connections());
        file_put_contents($this->copyPath(), json_encode([
            'format'      => LibrariesAndConnectionsCopy::FORMAT,
            'connections' => $this->connections(),
            'libraries'   => $this->libraries(['Shows']),
        ], JSON_THROW_ON_ERROR));
        file_put_contents($this->databaseFolder . '/' . SharedCopyGuard::MARKER_FILE_NAME, json_encode(['reference_checkout' => $this->root . '/checkout'], JSON_THROW_ON_ERROR));
        $this->open();
        $otherRoot = $this->container()->get(OtherRootsCopy::class);
        self::assertInstanceOf(OtherRootsCopy::class, $otherRoot);
        self::assertTrue($otherRoot->applies());

        self::assertFalse($this->start()->run()->isFailure());

        self::assertSame([], $this->liveLibraries());
        self::assertSame([], $this->liveConnections());
        self::assertSame(4, $this->readJson($this->root . '/config.json')['schema_version'] ?? null, 'Its config.json is left as it was.');
    }

    /**
     * @param array<string, mixed> $settings the settings the database holds, as a start reads them
     * @param array<string, mixed> $services services that stand in for the application's own
     */
    private function open(array $settings = [], array $services = []): void
    {
        $config = new Config([], $this->root . '/config.json');
        if ($settings !== []) {
            $config->setDatabaseSettings($settings);
        }
        $logger = new SpyLogger();
        $this->logger = $logger;
        $databasePath = $this->databaseFolder . '/tabularr.db';
        $this->db = new SqliteConnection($databasePath);
        (new SqliteConnectionFactory())->configure($this->db, self::createStub(LoggerInterface::class));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn($databasePath);
        $runtime = new RuntimeDatabase($logger, $this->databaseFolder);
        $schema = new CacheSchema($logger);
        (new SchemaMigrator(
            new SystemMonotonicClock(),
            $main,
            $logger,
            $runtime,
            $schema,
            new MigrationState($this->root . '/migration.json'),
            new MigrationLock($this->root . '/migration.lock'),
        ))->migrate();

        $supervisor = self::createStub(BackgroundSupervisor::class);
        $supervisor->method('ensureRunning')->willReturn(Result::success());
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
            MainDatabase::class               => $main,
            Config::class                     => $config,
            LoggerInterface::class            => $logger,
            RuntimeDatabase::class            => $runtime,
            CacheSchema::class                => $schema,
            BackgroundSupervisor::class       => $supervisor,
            MediaServerIdentityRefresh::class => self::createStub(MediaServerIdentityRefresh::class),
        ]);
        if ($services !== []) {
            $builder->addDefinitions($services);
        }
        $this->container = $builder->build();
    }

    /**
     * @param list<array<string, mixed>>|null $libraries null leaves the block out
     * @param array<string, array<string, mixed>>|null $connections null leaves the block out
     */
    private function writeConfig(int $schema, ?array $libraries, ?array $connections): void
    {
        $document = [
            'schema_version' => $schema,
            'global_config'  => ['db_dir' => $this->databaseFolder, 'trash_dir' => $this->root . '/trash', 'library_cache_size_mb' => 0],
        ];
        if ($libraries !== null) {
            $document['libraries'] = $libraries;
        }
        if ($connections !== null) {
            $document['connections'] = $connections;
        }
        file_put_contents($this->root . '/config.json', json_encode($document, JSON_THROW_ON_ERROR) . "\n");
    }

    /**
     * @param list<string> $folders
     * @return list<array<string, mixed>>
     */
    private function libraries(array $folders): array
    {
        return array_map(fn(string $folder): array => [
            'id'    => strtolower($folder),
            'name'  => $folder,
            'paths' => [['path' => $this->root . '/' . $folder, 'media_type' => $folder === 'Shows' ? 'series' : 'movie']],
        ], $folders);
    }

    /** @return array<string, array<string, mixed>> */
    private function connections(): array
    {
        return [
            'radarr' => ['name' => 'Radarr', 'type' => 'radarr', 'enabled' => true, 'address' => '127.0.0.1', 'port' => 9, 'api_key' => 'test-key'],
            'plex'   => ['name' => 'Plex', 'type' => 'plex', 'enabled' => true, 'address' => '127.0.0.1', 'port' => 9, 'api_key' => 'test-key'],
        ];
    }

    /** Live files under a library's folder, each with its title and item. */
    private function addFiles(string $folder, int $count): void
    {
        $library = $this->db()->querySingle("SELECT id FROM libraries WHERE config_key = '" . strtolower($folder) . "' AND deleted_at IS NULL");
        self::assertIsInt($library);
        $first = (int) $this->db()->querySingle('SELECT COALESCE(MAX(id), 0) FROM media_files') + 1;
        for ($id = $first; $id < $first + $count; $id++) {
            $title = $this->root . '/' . $folder . '/Title ' . $id;
            $path = $title . '/Title ' . $id . '.mkv';
            foreach ([
                "INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES ($id, 'Title $id', '$title', 'movie', '" . self::NOW . "', '" . self::NOW . "')",
                "INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES ($id, $id, '" . self::NOW . "', '" . self::NOW . "')",
                "INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, media_item_id, library_id, created_at) VALUES ($id, '$path', 'Title $id.mkv', 'mkv', 5, 1, $id, $library, '" . self::NOW . "')",
            ] as $sql) {
                self::assertTrue($this->db()->exec($sql), $this->db()->lastErrorMsg() . ' in ' . $sql);
            }
        }
    }

    /** @return list<string> */
    private function liveLibraries(): array
    {
        return $this->column('SELECT config_key FROM libraries WHERE deleted_at IS NULL ORDER BY config_key');
    }

    /** @return list<string> */
    private function liveConnections(): array
    {
        return $this->column('SELECT config_key FROM connections WHERE deleted_at IS NULL ORDER BY config_key');
    }

    /** @return list<string> */
    private function column(string $sql): array
    {
        $result = $this->db()->query($sql);
        self::assertNotFalse($result);
        $values = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $values[] = RowCast::string($row[0]);
        }

        return $values;
    }

    private function setting(string $key): ?string
    {
        $value = $this->db()->querySingle("SELECT setting_value FROM app_settings WHERE setting_key = '$key' AND deleted_at IS NULL");

        return is_string($value) ? $value : null;
    }

    /** @return list<string> */
    private function sortedKeys(mixed $value): array
    {
        $keys = is_array($value) ? array_map('strval', array_keys($value)) : [];
        sort($keys);

        return $keys;
    }

    /** @return array<string, mixed> */
    private function readJson(string $path): array
    {
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function copyPath(): string
    {
        return LibrariesAndConnectionsCopy::pathBeside($this->root . '/config.json');
    }

    private function start(): LibrariesAndConnectionsStart
    {
        $start = $this->container()->get(LibrariesAndConnectionsStart::class);
        self::assertInstanceOf(LibrariesAndConnectionsStart::class, $start);

        return $start;
    }

    private function container(): Container
    {
        self::assertNotNull($this->container);

        return $this->container;
    }

    private function db(): SqliteConnection
    {
        self::assertNotNull($this->db);

        return $this->db;
    }
}
