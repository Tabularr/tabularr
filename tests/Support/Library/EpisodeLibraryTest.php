<?php

declare(strict_types=1);

namespace Tests\Support\Library;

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
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Kernel\Definitions;
use App\Library\Identity\RenumberedItems;
use App\Library\Scanner\LibraryScanner;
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
 * A library of series in a folder of its own, with a migrated database and the application's container, that a
 * test fills with files and scans. The scans read the files alone, with the reconcile gate, so nothing asks a
 * connection or a provider unless the test gives the container one.
 */
abstract class EpisodeLibraryTest extends TestCase
{
    use CreatesTemporaryDirectories;

    protected string $root = '';
    protected string $movies = '';
    protected string $series = '';
    protected ?Container $container = null;
    protected ?SqliteConnection $db = null;
    private string|false $previousDataDir = false;

    protected function setUp(): void
    {
        $this->previousDataDir = getenv(AppDataRoot::ENV_VAR);
        $this->openLibrary();
    }

    protected function tearDown(): void
    {
        LiveFileCounts::assertKeptWhereCounted($this->db);
        $this->container = null;
        $this->db?->close();
        $this->db = null;
        gc_collect_cycles();
        putenv($this->previousDataDir === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->previousDataDir);
        AppDataRoot::resetForTests();
        parent::tearDown();
    }

    protected string $season = '';

    protected function season(string $name = 'Season 01'): string
    {
        return $this->season = $this->series . '/Goedam (2020)/' . $name;
    }

    protected function move(string $from, string $to): string
    {
        self::assertTrue(rename($this->season . '/' . $from, $this->season . '/' . $to));
        clearstatcache();

        return $this->season . '/' . $to;
    }

    protected function renumbered(): RenumberedItems
    {
        $items = $this->container()->get(RenumberedItems::class);
        self::assertInstanceOf(RenumberedItems::class, $items);

        return $items;
    }

    /** @param non-empty-list<int> $episodes */
    protected function place(string $name, int $season, array $episodes): void
    {
        $placed = $this->renumbered()->place($this->fileId($name), $season, $episodes);
        self::assertTrue($placed->isSuccess(), $placed->getMessage());
    }

    protected function fileId(string $name): int
    {
        return $this->number("SELECT id FROM media_files WHERE deleted_at IS NULL AND filename = '" . $name . "'");
    }

    protected function item(string $name): int
    {
        return $this->number("SELECT media_item_id FROM media_files WHERE deleted_at IS NULL AND filename = '" . $name . "'");
    }

    protected function number(string $sql): int
    {
        return RowCast::int($this->db()->querySingle($sql));
    }

    /** @return array<string, list<string>> The episodes of each live file, by its name. */
    protected function places(): array
    {
        $places = [];
        foreach ($this->rows("SELECT mf.filename, printf('S%02dE%02d', v.number, e.number) AS episode FROM media_files mf LEFT JOIN media_entry_items mei ON mei.media_item_id = mf.media_item_id
            LEFT JOIN media_entries e ON e.id = mei.media_entry_id LEFT JOIN media_volumes v ON v.id = e.media_volume_id WHERE mf.deleted_at IS NULL ORDER BY mf.filename, mei.position") as $row) {
            $places[RowCast::string($row['filename'] ?? null)][] = RowCast::string($row['episode'] ?? null);
        }

        return $places;
    }

    /** @return list<string> */
    protected function episodes(): array
    {
        return array_map(static fn(array $row): string => RowCast::string($row['episode'] ?? null), $this->rows("SELECT printf('S%02dE%02d', v.number, e.number) AS episode FROM media_entries e JOIN media_volumes v ON v.id = e.media_volume_id ORDER BY 1"));
    }

    /** Has a person choose the provider's episode of the file on this episode. */
    protected function answer(string $episode, string $providerId): void
    {
        self::assertSame(2, sscanf($episode, 'S%dE%d', $season, $number));
        $entry = $this->number("SELECT e.id FROM media_entries e JOIN media_volumes v ON v.id = e.media_volume_id WHERE v.number = {$season} AND e.number = {$number}");
        self::assertTrue($this->db()->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, created_at, updated_at) VALUES ({$entry}, 'thetvdb', 'person', '{$providerId}', '2026-12-15 00:00:00', '2026-12-15 00:00:00')"));
    }

    /** @return array<string, string> The provider's episode a person chose, by episode. */
    protected function answers(): array
    {
        $answers = [];
        foreach ($this->rows("SELECT printf('S%02dE%02d', v.number, e.number) AS episode, m.provider_id FROM metadataprovider_entry_matches m JOIN media_entries e ON e.id = m.media_entry_id
            JOIN media_volumes v ON v.id = e.media_volume_id WHERE m.state = 'person' ORDER BY 1") as $row) {
            $answers[RowCast::string($row['episode'] ?? null)] = RowCast::string($row['provider_id'] ?? null);
        }

        return $answers;
    }

    /** @return list<array<string, mixed>> */
    protected function rows(string $sql): array
    {
        $result = $this->db()->query($sql);
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }

    /** @param list<string> $files */
    protected function scan(array $files = []): void
    {
        $config = $this->container()->get(Config::class);
        self::assertInstanceOf(Config::class, $config);
        $config->runOptions()->beginRun(['directories' => [], 'files' => $files, 'run_all' => $files === []]);
        $scanner = $this->container()->get(LibraryScanner::class);
        self::assertInstanceOf(LibraryScanner::class, $scanner);
        $result = $scanner->scan(new ScanGates(reconcileFiles: true, populateMediaInfo: false), ScanStart::Person);
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** Writes the file, and gives a rewritten file another modification time, as a later download does. */
    protected function write(string $path, string $bytes): string
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        $before = is_file($path) ? filemtime($path) : false;
        file_put_contents($path, $bytes);
        clearstatcache();
        if ($before !== false) {
            // An hour before its last time, so the scan reads it as changed and, past the file-use
            // check's hot window, as finished. A time ahead of the clock would count as a copy arriving.
            touch($path, $before - 3600);
        }

        return $path;
    }

    protected function openLibrary(): void
    {
        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory('renamed-episode-scan'));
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
        $builder->addDefinitions($this->definitions());
        $this->container = $builder->build();
        $this->db->exec("INSERT INTO libraries (id, config_key, name) VALUES (1, 'movies', 'Movies'), (2, 'series', 'Series')");
        $this->db->exec("INSERT INTO library_paths (library_id, path, media_type, title_depth) VALUES (1, '" . $this->movies . "', 'movie', 1)");
        $this->db->exec("INSERT INTO library_paths (library_id, path, media_type, title_depth) VALUES (2, '" . $this->series . "', 'series', 1)");
    }

    /** @return array<string, object> What the container gives a test in place of the application's own. */
    protected function definitions(): array
    {
        return [];
    }

    protected function container(): Container
    {
        self::assertNotNull($this->container);

        return $this->container;
    }

    protected function db(): SqliteConnection
    {
        self::assertNotNull($this->db);

        return $this->db;
    }
}
