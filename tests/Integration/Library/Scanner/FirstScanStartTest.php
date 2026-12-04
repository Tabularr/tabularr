<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Scanner;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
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
use App\Core\Utils\SystemMonotonicClock;
use App\Kernel\Definitions;
use App\Library\Libraries\LibraryFirstScans;
use App\Library\Scanner\LibraryScanner;
use App\Library\Services\LiveFileRegistrar;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanStart;
use DI\Container;
use DI\ContainerBuilder;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Only a library scan starts a library path's first scan, when it indexes a file of the path. A
 * file that a task registers through {@see LiveFileRegistrar::register()} starts nothing, so
 * the folder watcher, the triggers, and the schedules keep waiting for the person to press
 * Start First Scan. See docs/LIBRARY_SCAN_CONTRACT.md "First scan".
 *
 * The scans are the real {@see LibraryScanner} over the application's container and a migrated
 * database, with the reconcile gate alone, so nothing asks a connection or a provider.
 */
final class FirstScanStartTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root = '';
    private string $movies = '';
    private string $series = '';
    private ?Container $container = null;
    private ?SqliteConnection $db = null;
    private string|false $previousDataDir = false;

    protected function setUp(): void
    {
        $this->previousDataDir = getenv(AppDataRoot::ENV_VAR);
        $this->openLibrary();
    }

    protected function tearDown(): void
    {
        $this->container = null;
        $this->db?->close();
        $this->db = null;
        gc_collect_cycles();
        putenv($this->previousDataDir === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->previousDataDir);
        AppDataRoot::resetForTests();
        parent::tearDown();
    }

    public function testAFileATaskRegistersStartsNoFirstScan(): void
    {
        $film = $this->write($this->movies . '/Arrival (2016)/Arrival (2016).mkv');
        $registrar = $this->container()->get(LiveFileRegistrar::class);
        self::assertInstanceOf(LiveFileRegistrar::class, $registrar);

        self::assertNotNull($registrar->register($film, $this->movies . '/Arrival (2016)'));

        self::assertSame(1, $this->db()->querySingle('SELECT COUNT(*) FROM media_files WHERE deleted_at IS NULL'));
        self::assertSame(['Movies', 'Series'], $this->notStarted(), 'A file a task registered starts no library\'s first scan.');
    }

    /**
     * A scan of one title folder starts the path's first scan when it indexes the folder's file,
     * and stamps nothing, because it did not walk the whole path. A scan of the whole path
     * stamps it.
     */
    public function testAScanStartsThePathOfTheFileItIndexed(): void
    {
        $this->write($this->movies . '/Arrival (2016)/Arrival (2016).mkv');
        $this->write($this->movies . '/Past Lives (2023)/Past Lives (2023).mkv');
        $this->write($this->series . '/Severance (2022)/Season 01/Severance - S01E01.mkv');

        $this->scan([$this->movies . '/Arrival (2016)']);

        self::assertSame(['Series'], $this->notStarted());
        self::assertNull($this->db()->querySingle("SELECT first_scanned_at FROM library_paths WHERE path = '" . $this->movies . "'"));

        $this->scan();

        self::assertSame([], $this->notStarted());
        self::assertSame(0, $this->db()->querySingle('SELECT COUNT(*) FROM library_paths WHERE first_scanned_at IS NULL OR first_scan_started_at IS NULL'));
    }

    /** A scan that reaches a path but indexes no file there starts nothing, so a folder with only an unreadable name waits. */
    public function testAScanThatIndexesNoFileOfAPathStartsNothing(): void
    {
        $this->write($this->movies . '/Arrival (2016)/Arrival (2016).mkv');
        mkdir($this->series . '/Severance (2022)', 0777, true);

        $this->scan([$this->movies . '/Arrival (2016)', $this->series . '/Severance (2022)']);

        self::assertSame(['Series'], $this->notStarted());
    }

    /** @return list<string> The names of the libraries whose first scan has not started. */
    private function notStarted(): array
    {
        $firstScans = $this->container()->get(LibraryFirstScans::class);
        self::assertInstanceOf(LibraryFirstScans::class, $firstScans);
        $paths = $firstScans->notStartedPaths();
        self::assertTrue($paths->isSuccess(), $paths->getMessage());

        return array_column($paths->getValue(), 'name');
    }

    /** @param list<string> $directories */
    private function scan(array $directories = []): void
    {
        $config = $this->container()->get(Config::class);
        self::assertInstanceOf(Config::class, $config);
        $config->runOptions()->beginRun([
            'directories' => $directories,
            'files'       => [],
            'run_all'     => $directories === [],
        ]);
        $scanner = $this->container()->get(LibraryScanner::class);
        self::assertInstanceOf(LibraryScanner::class, $scanner);
        $result = $scanner->scan(new ScanGates(reconcileFiles: true), ScanStart::Person);
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    private function write(string $path): string
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $path . str_repeat('.', 64));

        return $path;
    }

    private function openLibrary(): void
    {
        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory('first-scan-start'));
        $this->movies = $this->root . '/Movies';
        $this->series = $this->root . '/Series';
        mkdir($this->movies);
        mkdir($this->series);
        mkdir($this->root . '/trash');
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        AppDataRoot::resetForTests();
        file_put_contents($this->root . '/config.json', json_encode([
            'schema_version' => 4,
            'global_config'  => ['db_dir' => $this->root, 'trash_dir' => $this->root . '/trash', 'library_cache_size_mb' => 0],
            'libraries'      => [],
            'connections'    => [],
        ], JSON_THROW_ON_ERROR) . "\n");
        $config = new Config([], $this->root . '/config.json');
        $logger = new SpyLogger();
        $this->db = new SqliteConnection($this->root . '/tabularr.db');
        (new SqliteConnectionFactory())->configure($this->db, self::createStub(LoggerInterface::class));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn($this->root . '/tabularr.db');
        $runtime = new RuntimeDatabase($logger, $this->root);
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
            MainDatabase::class        => $main,
            Config::class              => $config,
            LoggerInterface::class     => $logger,
            RuntimeDatabase::class     => $runtime,
            CacheSchema::class         => $schema,
            LibraryRegistry::class     => FixedLibraryRegistry::withPaths([
                new LibraryPath($this->movies, 'movie', 1, null, false),
                new LibraryPath($this->series, 'series', 1, null, false),
            ]),
            ConnectionRegistry::class  => StubConnectionRegistry::empty(),
        ]);
        $this->container = $builder->build();
        $this->db->exec("INSERT INTO libraries (id, config_key, name) VALUES (1, 'movies', 'Movies'), (2, 'series', 'Series')");
        $this->db->exec("INSERT INTO library_paths (library_id, path, media_type, title_depth) VALUES (1, '" . $this->movies . "', 'movie', 1)");
        $this->db->exec("INSERT INTO library_paths (library_id, path, media_type, title_depth) VALUES (2, '" . $this->series . "', 'series', 1)");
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
