<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\TrackEdit;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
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
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Kernel\Definitions;
use App\Library\Access\LibraryPathGuard;
use App\Library\Scanner\LibraryScanner;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanStart;
use App\MediaInfo\Services\MediaInfoService;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\TrackEdit\TrackEditLaunchPlanner;
use App\Tasks\User\Convert\EditTracks;
use DI\Container;
use DI\ContainerBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A preset-only Edit Tracks launch adds a named file no scan has found to the library first, as
 * Sonarr's and Radarr's triggers name a file the moment they import it. The file is added at the
 * path a library scan gives it, so the next scan finds the same row and adds no second one, and a
 * path that leaves every library, however it is spelled, is never added.
 *
 * The launch is the real {@see TrackEditLaunchPlanner} over the application's container and a
 * migrated database, with MediaInfo answered by a stub, because no media tool runs in a test, and
 * the scans are the real {@see LibraryScanner} with the reconcile gate alone.
 */
final class TrackEditLaunchNamedFileTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string SHOW = 'Severance (2022)';

    private string $root = '';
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

    /**
     * A file the launch adds lands on the title and the episode a scan gives it, and the next scan
     * finds its row and adds none, so it ends with the same rows as an episode only the scan found.
     */
    public function testAFileTheLaunchAddsHasTheRowsOfAFileAScanFound(): void
    {
        $named = $this->write($this->episode(1));
        $this->launch([$named]);
        self::assertSame([$named], $this->livePaths(), 'the launch adds the named file');

        $scanned = $this->write($this->episode(2));
        $this->scan();

        self::assertSame([$named, $scanned], $this->livePaths(), 'the scan adds only the file it found');
        self::assertSame($this->shape($scanned), $this->shape($named));
    }

    /**
     * A named path spelled another way than a scan spells it names the same file, so the launch adds
     * it at the scan's spelling, or finds the row a scan made, and no scan adds a second row.
     *
     * @return iterable<string, array{\Closure(string): string}>
     */
    public static function otherSpellings(): iterable
    {
        yield 'a folder named and left with ..' => [static fn(string $path): string => dirname($path, 2) . '/Season 01/../Season 01/' . basename($path)];
        yield 'a . for the same folder' => [static fn(string $path): string => dirname($path) . '/./' . basename($path)];
        yield 'two slashes' => [static fn(string $path): string => dirname($path) . '//' . basename($path)];
        if (DIRECTORY_SEPARATOR === '\\') {
            yield 'backslashes' => [static fn(string $path): string => str_replace('/', '\\', $path)];
        }
    }

    /** @param \Closure(string): string $spell */
    #[DataProvider('otherSpellings')]
    public function testANamedFileSpelledAnotherWayIsAddedOnceAtTheScansPath(\Closure $spell): void
    {
        $path = $this->write($this->episode(1));

        $this->launch([$spell($path)]);
        $this->scan();
        $this->launch([$spell($path)]);

        self::assertSame([$path], $this->livePaths());
    }

    /** A file the scan found first is the row a launch naming it another way finds. */
    /** @param \Closure(string): string $spell */
    #[DataProvider('otherSpellings')]
    public function testANamedFileSpelledAnotherWayFindsTheRowAScanMade(\Closure $spell): void
    {
        $path = $this->write($this->episode(1));
        $this->scan();

        $this->launch([$spell($path)]);

        self::assertSame([$path], $this->livePaths());
    }

    /**
     * A named path that leaves every library through `..` is never added, though its spelling starts
     * with a library's folder, and the launch reads nothing of the file.
     */
    public function testANamedPathThatLeavesTheLibraryIsNotAdded(): void
    {
        $outside = $this->write($this->root . '/outside/Severance (2022) - S01E01.mkv');
        self::assertFileExists($outside);
        $reads = [];

        $result = $this->compile([$this->series . '/' . self::SHOW . '/../../outside/' . basename($outside)], $reads);

        self::assertTrue($result->isFailure());
        self::assertSame(LibraryPathGuard::outsideLibraryRefusal($outside), $result->getMessage(), 'the refusal names the file outside the library');
        self::assertSame([], $this->livePaths());
        self::assertSame(0, $this->db()->querySingle('SELECT COUNT(*) FROM media_files'));
        self::assertSame([], $reads, 'no MediaInfo of the file is read');
    }

    /**
     * A folder the launch names, as Bazarr and a script name one, adds each video in it that no scan
     * has found yet, and plans it with the files the library holds, while a subtitle beside it waits
     * for the next scan and a video in a folder no scan walks, such as a NAS's `@eaDir`, is left out.
     * The next scan adds no second row of a video the launch added.
     */
    public function testAFolderTheLaunchNamesAddsTheVideosInItNoScanHasFound(): void
    {
        $scanned = $this->write($this->episode(1));
        $this->scan();
        $unscanned = $this->write($this->episode(2));
        $subtitle = $this->write(substr($unscanned, 0, -4) . '.en.srt');
        $this->write(dirname($unscanned) . '/@eaDir/' . basename($this->episode(3)));
        $reads = [];

        $this->launch([dirname($unscanned)], $reads);

        self::assertSame([$scanned, $unscanned], $this->livePaths());
        sort($reads);
        self::assertSame([$scanned, $unscanned], $reads, 'the launch plans both videos');

        $this->scan();

        self::assertSame([$scanned, $subtitle, $unscanned], $this->livePaths());
    }

    /**
     * A launch that reads its folders from the library, as File List Source has a person's and a
     * schedule's do, plans the files a scan has found and adds none.
     */
    public function testAFolderALaunchReadsFromTheLibraryAddsNothing(): void
    {
        $scanned = $this->write($this->episode(1));
        $this->scan();
        $this->write($this->episode(2));
        $reads = [];

        $this->launch([dirname($scanned)], $reads, walksFolders: false);

        self::assertSame([$scanned], $this->livePaths());
        self::assertSame([$scanned], $reads);
    }

    /**
     * A folder whose videos no scan has found would take a launch past its ceiling of files, so the
     * launch is refused before it adds any of them.
     */
    public function testAFolderOfMoreUnscannedVideosThanTheCeilingAddsNone(): void
    {
        $season = dirname($this->episode(1));
        mkdir($season, 0777, true);
        foreach (range(1, SettingsRegistry::TRACK_EDIT_LAUNCH_MAX_FILES + 1) as $number) {
            touch(sprintf('%s/%s - S01E%04d.mkv', $season, self::SHOW, $number));
        }

        $result = $this->compile([$season]);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('more than ' . SettingsRegistry::TRACK_EDIT_LAUNCH_MAX_FILES . ' files', $result->getMessage());
        self::assertSame([], $this->livePaths());
    }

    /**
     * A file still being written when the launch names it is added with the size it had then, and the
     * scan that finds it finished updates that row rather than adding a second one.
     */
    public function testAFileStillBeingWrittenIsOneRowOnceTheScanFindsItFinished(): void
    {
        $path = $this->write($this->episode(1));
        $this->launch([$path]);
        file_put_contents($path, str_repeat('more', 4096), FILE_APPEND);
        clearstatcache();
        // The write ended longer ago than the file-use check's hot window, so the scan reads the file
        // as finished. A time ahead of the clock would count as a copy still arriving.
        touch($path, time() - 2 * SettingsRegistry::FILE_USE_HOT_WINDOW_SECONDS);

        $this->scan();

        self::assertSame([$path], $this->livePaths());
        self::assertSame(filesize($path), $this->db()->querySingle('SELECT file_size FROM media_files WHERE deleted_at IS NULL'));
    }

    /**
     * Compiles an Edit Tracks launch over `$paths` as a trigger's launch does, which runs again over
     * the same files and walks a named folder unless `$walksFolders` says it reads the library.
     *
     * @param list<string> $paths
     * @param list<string> $reads collects each path whose MediaInfo the launch reads
     */
    private function launch(array $paths, array &$reads = [], bool $walksFolders = true): void
    {
        $this->compile($paths, $reads, $walksFolders)->log(new ResultHandler(new SpyLogger()), __METHOD__);
    }

    /**
     * The launch {@see launch()} compiles, with its result.
     *
     * @param list<string> $paths
     * @param list<string> $reads
     * @return Result<mixed>
     */
    private function compile(array $paths, array &$reads = [], bool $walksFolders = true): Result
    {
        $refresh = self::createStub(MediaInfoService::class);
        $refresh->method('bringStoredUpToDate')->willReturnCallback(static function (int $id, string $path) use (&$reads): Result {
            $reads[] = $path;

            return Result::successWithBool(false);
        });
        $this->container()->set(MediaInfoService::class, $refresh);
        $planner = $this->container()->make(TrackEditLaunchPlanner::class);
        self::assertInstanceOf(TrackEditLaunchPlanner::class, $planner);
        $preset = new TaskPreset(7, 'Language titles', TaskKeys::of(EditTracks::class), null, ['track_recipe' => ['version' => 2, 'audio' => ['names' => ['mode' => 'language_name']]]], '2026-01-01 00:00:00', '2026-01-01 00:00:00', null, null);

        // No MediaInfo row is stored, so the launch skips every file after it adds it, which is all
        // this test reads.
        return $planner->compile([$preset], [], $paths, repeats: true, walksFolders: $walksFolders);
    }

    private function scan(): void
    {
        $config = $this->container()->get(Config::class);
        self::assertInstanceOf(Config::class, $config);
        $config->runOptions()->beginRun(['directories' => [], 'files' => [], 'run_all' => true]);
        $scanner = $this->container()->get(LibraryScanner::class);
        self::assertInstanceOf(LibraryScanner::class, $scanner);
        $result = $scanner->scan(new ScanGates(reconcileFiles: true), ScanStart::Person);
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return list<string> */
    private function livePaths(): array
    {
        $paths = [];
        $rows = $this->db()->query('SELECT file_path FROM media_files WHERE deleted_at IS NULL ORDER BY file_path');
        self::assertNotFalse($rows);
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $paths[] = Cast::toString($row['file_path']);
        }

        return $paths;
    }

    /**
     * What the library holds of a file, without the ids, paths, names, and times that differ between
     * two episodes: its own row, its item, the item's entries, and each row of another table that
     * names the file.
     *
     * @return array<string, mixed>
     */
    private function shape(string $path): array
    {
        $db = $this->db();
        $id = (int) $db->querySingle("SELECT id FROM media_files WHERE deleted_at IS NULL AND file_path = '" . \SQLite3::escapeString($path) . "'");
        self::assertGreaterThan(0, $id);
        $volatile = ['id', 'file_path', 'filename', 'file_size', 'file_mtime', 'edge_hash', 'media_item_id', 'media_file_id', 'media_entry_id', 'created_at', 'updated_at', 'first_seen_at', 'last_seen_at', 'item_key', 'entry_number', 'release_title', 'scanned_at', 'indexed_at', 'parsed_from'];
        $shape = [];
        $tables = $db->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name");
        self::assertNotFalse($tables);
        while (($table = $tables->fetchArray(SQLITE3_ASSOC)) !== false) {
            $name = Cast::toString($table['name']);
            $columns = $db->query('PRAGMA table_info("' . $name . '")');
            self::assertNotFalse($columns);
            $names = [];
            while (($column = $columns->fetchArray(SQLITE3_ASSOC)) !== false) {
                $names[] = Cast::toString($column['name']);
            }
            $key = $name === 'media_files' ? 'id' : (in_array('media_file_id', $names, true) ? 'media_file_id' : null);
            if ($key === null) {
                continue;
            }
            $rows = $db->query('SELECT * FROM "' . $name . '" WHERE "' . $key . '" = ' . $id);
            self::assertNotFalse($rows);
            while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
                $shape[$name][] = array_diff_key($row, array_flip($volatile));
            }
        }
        $item = (int) $db->querySingle('SELECT media_item_id FROM media_files WHERE id = ' . $id);
        $shape['entries'] = (int) $db->querySingle('SELECT COUNT(*) FROM media_entry_items WHERE media_item_id = ' . $item);
        $shape['title'] = $db->querySingle('SELECT mt.title_path FROM media_items mi JOIN media_titles mt ON mt.id = mi.media_title_id WHERE mi.id = ' . $item);

        return $shape;
    }

    private function episode(int $number): string
    {
        return sprintf('%s/%s/Season 01/%s - S01E%02d.mkv', $this->series, self::SHOW, self::SHOW, $number);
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
        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory('track-launch-named'));
        $this->series = $this->root . '/Series';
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
            LibraryRegistry::class     => FixedLibraryRegistry::withPaths([new LibraryPath($this->series, 'series', 1, null, false)]),
            ConnectionRegistry::class  => StubConnectionRegistry::empty(),
        ]);
        $this->container = $builder->build();
        $this->db->exec("INSERT INTO libraries (id, config_key, name) VALUES (1, 'series', 'Series')");
        $this->db->exec("INSERT INTO library_paths (library_id, path, media_type, title_depth) VALUES (1, '" . $this->series . "', 'series', 1)");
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
