<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Libraries;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Background\BackgroundSupervisor;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationLock;
use App\Core\Database\Migration\MigrationState;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\SystemMonotonicClock;
use App\Kernel\Definitions;
use App\Library\Cleanup\HeldConfigRemoval;
use App\Library\Libraries\LibraryRepository;
use App\Library\Services\LibraryConfigSyncService;
use App\MediaServer\MediaServerIdentityRefresh;
use App\Web\Services\ConnectionFirstFill;
use DI\Container;
use DI\ContainerBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A library path moved from one library to another in one save keeps everything it had, because
 * its files stay where they are on disk.
 *
 * The save is the real {@see LibraryConfigSyncService::saveLibraries()} over the application's
 * container, a migrated database and a config.json, so the library rows, the path rows and the
 * file rows are written as a person's save writes them. Each file under the moved path has a
 * MediaInfo row, a media manager row and a media server row, which the deletion cleaner would
 * remove if the save read the path as removed.
 */
final class LibraryPathMoveTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string FIRST_SCAN = '2026-11-01 10:00:00';
    private const string NOW = '2026-12-01 10:00:00';
    private const string FILLED = '2026-11-02 10:00:00';

    private string $root = '';
    private string $moved = '';
    private string $kept = '';
    private string $other = '';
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

    /** @return iterable<string, array{bool}> */
    public static function orders(): iterable
    {
        yield 'the library it moves to listed first' => [true];
        yield 'the library it moves to listed last' => [false];
    }

    /**
     * The moved path keeps its row, so its first scan, its media servers and its own settings
     * stay, and every file under it stays live with its item, its MediaInfo, its media manager
     * row and its media server row, in the library it moved to. The other paths of both libraries
     * keep their rows and their files.
     */
    #[DataProvider('orders')]
    public function testAMovedPathKeepsItsRowAndEveryFileUnderIt(bool $targetFirst): void
    {
        $before = $this->state();
        $this->db()->exec("INSERT INTO \"runtime\".mediaserver_library_fills (library_id, connection_id, filled_at) VALUES (" . $this->libraryId('movies') . ', ' . $this->connectionId('plex') . ", '" . self::FILLED . "')");
        $firstFill = $this->container()->get(ConnectionFirstFill::class);
        self::assertInstanceOf(ConnectionFirstFill::class, $firstFill);

        $serving = $firstFill->beforeSave();
        $saved = $this->sync()->saveLibraries($this->entries(moved: true, targetFirst: $targetFirst));
        $queued = $firstFill->afterSave($serving);

        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        self::assertSame([], $queued, 'A move queues no task.');
        self::assertSame(0, $this->db()->querySingle('SELECT COUNT(*) FROM "runtime".tasks'), 'A move queues no task.');
        self::assertSame(
            [$this->libraryId('films') . ' ' . self::FILLED, $this->libraryId('movies') . ' ' . self::FILLED],
            $this->fills(),
            'Plex keeps its record of the moved files under the library they moved to, so no scan reads them again as a first fill.',
        );
        $films = $this->libraryId('films');
        $expected = $before;
        $expected['paths'][$this->moved]['library_id'] = $films;
        foreach ($expected['files'] as $path => $file) {
            if (str_starts_with($path, $this->moved . '/')) {
                $expected['files'][$path]['library_id'] = $films;
            }
        }
        self::assertSame($expected, $this->state());
        self::assertSame([], $this->firstScansWaiting(), 'The moved path does not wait for Start First Scan.');
    }

    /**
     * The move endpoint answers before the files under the path are pointed at the library they
     * joined, so its save leaves them and names the path, and the follow-up points them after
     * the answer is sent. Only the moved path is named, because the other paths kept their
     * library.
     */
    public function testASaveThatDefersTheAffinityNamesTheMovedPathAndLeavesItsFiles(): void
    {
        $movies = $this->libraryId('movies');
        $underPath = "file_path LIKE '" . $this->moved . "/%'";
        $files = $this->db()->querySingle('SELECT COUNT(*) FROM media_files WHERE library_id = ' . $movies . ' AND ' . $underPath);
        self::assertGreaterThan(0, $files);

        $saved = $this->sync()->saveLibraries($this->entries(moved: true), deferAffinity: true);

        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        $value = $saved->getValue();
        self::assertIsArray($value);
        self::assertSame([$this->moved], $value['affinity_paths'] ?? null);
        self::assertSame($files, $this->db()->querySingle('SELECT COUNT(*) FROM media_files WHERE library_id = ' . $movies . ' AND ' . $underPath));

        $repository = $this->container()->get(LibraryRepository::class);
        self::assertInstanceOf(LibraryRepository::class, $repository);
        self::assertTrue($repository->recomputeMediaFileLibraryAffinityUnder([$this->moved])->isSuccess());
        self::assertSame($files, $this->db()->querySingle('SELECT COUNT(*) FROM media_files WHERE library_id = ' . $this->libraryId('films') . ' AND ' . $underPath));
    }

    /**
     * The follow-up writes the files of a large moved path in chunks of at most
     * {@see SettingsRegistry::LIBRARY_AFFINITY_CHUNK_FILES} files, one write each, so a person's own
     * write waits behind one chunk rather than behind the whole path. A folder that holds more
     * files than a chunk is written alone.
     */
    public function testTheFilesOfALargeMovedPathAreWrittenInChunks(): void
    {
        $movies = $this->libraryId('movies');
        $this->db()->exec('BEGIN');
        $statement = $this->db()->prepare('INSERT INTO media_files (file_path, filename, file_extension, file_size, file_mtime, library_id, created_at) VALUES (:path, :name, \'mkv\', 5, 1, :library, \'' . self::NOW . '\')');
        self::assertNotFalse($statement);
        $folders = ['Big Folder' => 25_000];
        for ($folder = 0; $folder < 150; $folder++) {
            $folders['Folder ' . $folder] = 300;
        }
        foreach ($folders as $folder => $count) {
            for ($file = 0; $file < $count; $file++) {
                $statement->bindValue(':path', $this->moved . '/' . $folder . '/' . $file . '.mkv', SQLITE3_TEXT);
                $statement->bindValue(':name', $file . '.mkv', SQLITE3_TEXT);
                $statement->bindValue(':library', $movies, SQLITE3_INTEGER);
                self::assertNotFalse($statement->execute());
                $statement->reset();
            }
        }
        $this->db()->exec('COMMIT');
        $underPath = "file_path LIKE '" . $this->moved . "/%'";
        self::assertSame(70_003, $this->db()->querySingle('SELECT COUNT(*) FROM media_files WHERE library_id = ' . $movies . ' AND ' . $underPath));

        $saved = $this->sync()->saveLibraries($this->entries(moved: true), deferAffinity: true);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        $repository = $this->container()->get(LibraryRepository::class);
        self::assertInstanceOf(LibraryRepository::class, $repository);
        $recompute = $repository->recomputeMediaFileLibraryAffinityUnder([$this->moved]);

        self::assertTrue($recompute->isSuccess(), $recompute->getMessage());
        $value = $recompute->getValue();
        self::assertIsArray($value);
        self::assertSame(70_003, $value['updated_rows'] ?? null);
        // 150 folders of 300 files fill three writes of up to 20,000 files, the folder of 25,000 is
        // written alone, and the three films join one of the three.
        self::assertSame(4, $value['chunks'] ?? null, 'The files of the moved path were not written in chunks.');
        self::assertSame(70_003, $this->db()->querySingle('SELECT COUNT(*) FROM media_files WHERE library_id = ' . $this->libraryId('films') . ' AND ' . $underPath));
    }

    /**
     * A config.json edited by hand that moves the path holding most of the files is applied at the
     * next start, because the bulk deletion guard counts only what the config stops covering, and
     * the moved path is still covered.
     */
    public function testAMoveMadeInConfigJsonIsNotHeldByTheBulkDeletionGuard(): void
    {
        $before = $this->state();
        $this->writeConfig($this->entries(moved: true, targetFirst: false));

        // A start reads config.json anew, and the cache of this container's registry stands in for
        // the process a start replaces.
        $cache = $this->container()->get(VersionedCache::class);
        self::assertInstanceOf(VersionedCache::class, $cache);
        self::assertTrue($cache->bump(CacheNamespace::CONFIG_LIBRARIES)->isSuccess());
        // Unforced, as a start runs it, because only that pass is guarded.
        $synced = $this->sync()->syncFromConfigIfNeeded();

        self::assertTrue($synced->isSuccess() && !$synced->isNoOp(), $synced->getMessage());
        self::assertSame($this->libraryId('films'), $this->state()['paths'][$this->moved]['library_id']);
        self::assertSame(
            $before['files'][$this->moved . '/Arrival (2016)/Arrival (2016).mkv']['media_item_id'],
            $this->state()['files'][$this->moved . '/Arrival (2016)/Arrival (2016).mkv']['media_item_id'],
        );
        self::assertSame(0, $this->db()->querySingle('SELECT COUNT(*) FROM media_files WHERE deleted_at IS NOT NULL'));
        self::assertNull($this->db()->querySingle("SELECT setting_value FROM app_settings WHERE setting_key = '" . HeldConfigRemoval::KEY_AFFECTED . "' AND deleted_at IS NULL"), 'No removal is held.');
    }

    /**
     * A path moved into a library that retired a row of it keeps one row there, the row it
     * brought with its first scan, so the next save of that library works.
     *
     * Movies holds two paths, a new library takes one of them with Move to Library, the path is
     * removed from the new library and added to Movies again, which gives it a new row, and Move
     * to Library takes that row back to the new library, which still holds the retired one. Were
     * the retired row kept, the next save would read it for the path, revive it beside the live
     * one, and the database would refuse the save.
     */
    public function testAPathMovedIntoALibraryThatRetiredItKeepsOneRowAndTheNextSaveWorks(): void
    {
        $uhd = static fn(array $paths): array => ['id' => 'movies-uhd', 'name' => 'Movies UHD', 'paths' => $paths];
        $movies = fn(array $paths): array => ['id' => 'movies', 'name' => 'Movies', 'paths' => $paths];
        $films = ['id' => 'films', 'name' => 'Films', 'paths' => [$this->pathEntry($this->other)]];
        $moved = $this->pathEntry($this->moved);
        $kept = $this->pathEntry($this->kept);

        foreach ([
            'the new library' => [$movies([$moved, $kept]), $films, $uhd([])],
            'Move to Library' => [$movies([$kept]), $films, $uhd([$moved])],
            'the path removed from the new library' => [$movies([$kept]), $films, $uhd([])],
            'the path added to Movies again' => [$movies([$kept, $moved]), $films, $uhd([])],
            'Move to Library again' => [$movies([$kept]), $films, $uhd([$moved])],
        ] as $step => $entries) {
            $saved = $this->sync()->saveLibraries($entries);
            self::assertTrue($saved->isSuccess(), $step . ': ' . $saved->getMessage());
        }

        $rows = $this->pathRows($this->libraryId('movies-uhd'), $this->moved);
        self::assertCount(1, $rows, 'The library the path moved to holds one row of it.');
        self::assertNull($rows[0]['deleted_at']);
        self::assertSame(self::FIRST_SCAN, $rows[0]['first_scan_started_at'], 'The path keeps its first scan.');

        $saved = $this->sync()->saveLibraries([$movies([$kept]), $films, $uhd([$moved]), ['id' => 'foreign-shows', 'name' => 'Foreign Shows', 'paths' => []]]);

        self::assertTrue($saved->isSuccess(), 'The next save of the libraries works: ' . $saved->getMessage());
        self::assertSame($rows, $this->pathRows($this->libraryId('movies-uhd'), $this->moved));
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function retiredRows(): iterable
    {
        yield 'the retired row spelled as the live one' => ['same', null];
        yield 'the retired row spelled in other letter cases' => ['upper', null];
        yield 'the retired row holding the first scan the live one lacks' => ['same', self::FIRST_SCAN];
    }

    /**
     * A library that already holds a live row and a retired row of one path, which a move left
     * before the move folded them, saves, because the sync keeps the live row and never revives the retired one, whatever
     * order the database reads them in and in whatever letter case the retired row spells the path.
     * The save folds the retired row into the live one, which keeps the first scan either had.
     */
    #[DataProvider('retiredRows')]
    public function testASaveKeepsTheLiveRowOfAPathThatAlsoHasARetiredRow(string $spelling, ?string $retiredFirstScan): void
    {
        $movies = $this->libraryId('movies');
        $live = $this->pathRows($movies, $this->moved);
        self::assertCount(1, $live);
        if ($retiredFirstScan !== null) {
            $this->db()->exec('UPDATE library_paths SET first_scan_started_at = NULL WHERE id = ' . Cast::toInt($live[0]['id']));
        }
        $retiredPath = $spelling === 'upper' ? strtoupper($this->moved) : $this->moved;
        $insert = $this->db()->prepare("INSERT INTO library_paths (library_id, path, media_type, title_depth, deleted_at, first_scan_started_at) VALUES (:library, :path, 'movie', 1, '2026-11-20 10:00:00', :started)");
        self::assertNotFalse($insert);
        $insert->bindValue(':library', $movies, SQLITE3_INTEGER);
        $insert->bindValue(':path', $retiredPath, SQLITE3_TEXT);
        $insert->bindValue(':started', $retiredFirstScan, $retiredFirstScan === null ? SQLITE3_NULL : SQLITE3_TEXT);
        self::assertNotFalse($insert->execute());

        $saved = $this->sync()->saveLibraries($this->entries(moved: false));

        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        $rows = $this->pathRows($movies, $this->moved);
        self::assertCount(1, $rows, 'The retired row is folded into the live one.');
        self::assertSame($live[0]['id'], $rows[0]['id'], 'The live row stays the path\'s row.');
        self::assertNull($rows[0]['deleted_at']);
        self::assertSame(self::FIRST_SCAN, $rows[0]['first_scan_started_at'], 'The path keeps the first scan it had.');
    }

    /**
     * A save the database refuses tells the reader which library and which path it could not
     * save, and that nothing was saved, rather than only that the database reported an error. The
     * database's own words stay in the cause, which the log keeps.
     */
    public function testAFailedSaveNamesTheLibraryAndThePathItCouldNotSave(): void
    {
        $before = $this->state();
        self::assertTrue($this->db()->exec(
            "CREATE TRIGGER refuse_the_move BEFORE UPDATE OF library_id ON library_paths
             BEGIN SELECT RAISE(ABORT, 'refused for the test'); END",
        ));

        $saved = $this->sync()->saveLibraries($this->entries(moved: true));

        self::assertTrue($saved->isFailure());
        $expected = 'Tabularr could not save the path "' . PathNormalizer::forDisplay($this->moved) . '" of the library "Films", because the database refused the change. Nothing was saved, and the log has the reason the database gave.';
        self::assertSame($expected, $saved->getMessage());
        self::assertSame($expected, ReaderMessage::of($saved));
        self::assertStringContainsString('refused for the test', (string) $saved->getCause()?->getMessage());
        self::assertSame($before, $this->state(), 'Nothing was saved.');
    }

    /**
     * A path entry of config.json, a movie folder Radarr manages.
     *
     * @return array<string, mixed>
     */
    private function pathEntry(string $path): array
    {
        return ['path' => $path, 'media_type' => 'movie', 'title_depth' => 1, 'connection_id' => 'radarr', 'media_servers' => [], 'inotify_enabled' => false];
    }

    /**
     * Every row of the library that holds the path, in any letter case, live or retired.
     *
     * @return list<array<string, mixed>>
     */
    private function pathRows(int $libraryId, string $path): array
    {
        $statement = $this->db()->prepare('SELECT id, path, deleted_at, first_scan_started_at FROM library_paths WHERE library_id = :library AND lower(path) = lower(:path) ORDER BY id');
        self::assertNotFalse($statement);
        $statement->bindValue(':library', $libraryId, SQLITE3_INTEGER);
        $statement->bindValue(':path', $path, SQLITE3_TEXT);
        $result = $statement->execute();
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * The rows a move must leave as they were, apart from the library the moved path and its
     * files belong to.
     *
     * @return array{paths: array<string, array<string, mixed>>, files: array<string, array<string, mixed>>}
     */
    private function state(): array
    {
        $paths = [];
        $rows = $this->db()->query('SELECT lp.id, lp.library_id, lp.path, lp.media_type, lp.title_depth, lp.media_manager_connection_id, lp.first_scan_started_at, lp.deleted_at,
                (SELECT group_concat(c.config_key) FROM library_path_media_servers lpms JOIN connections c ON c.id = lpms.connection_id WHERE lpms.library_path_id = lp.id) AS servers
              FROM library_paths lp WHERE lp.deleted_at IS NULL ORDER BY lp.path');
        self::assertNotFalse($rows);
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $paths[Cast::toString($row['path'])] = $row;
        }
        $files = [];
        $rows = $this->db()->query('SELECT mf.id, mf.file_path, mf.library_id, mf.media_item_id, mf.deleted_at,
                (SELECT COUNT(*) FROM mediainfo_general_tracks g WHERE g.media_file_id = mf.id) AS mediainfo,
                (SELECT COUNT(*) FROM mediamanager_files m WHERE m.media_file_id = mf.id) AS manager,
                (SELECT COUNT(*) FROM mediaserver_files s WHERE s.media_file_id = mf.id) AS server
              FROM media_files mf ORDER BY mf.file_path');
        self::assertNotFalse($rows);
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $files[Cast::toString($row['file_path'])] = $row;
        }

        return ['paths' => $paths, 'files' => $files];
    }

    /** @return list<string> each library Plex holds a record of, with the time it settled */
    private function fills(): array
    {
        $rows = $this->db()->query('SELECT library_id, filled_at FROM "runtime".mediaserver_library_fills ORDER BY library_id DESC');
        self::assertNotFalse($rows);
        $fills = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $fills[] = Cast::toString($row['library_id']) . ' ' . Cast::toString($row['filled_at']);
        }

        return $fills;
    }

    /** @return list<string> the paths whose first scan has not started */
    private function firstScansWaiting(): array
    {
        $rows = $this->db()->query('SELECT path FROM library_paths WHERE deleted_at IS NULL AND first_scan_started_at IS NULL ORDER BY path');
        self::assertNotFalse($rows);
        $paths = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $paths[] = Cast::toString($row['path']);
        }

        return $paths;
    }

    /**
     * The two libraries: Movies holds the moved path and one it keeps, and Films one other path.
     * With `$moved` the moved path is the last path of Films.
     *
     * @return list<array<string, mixed>>
     */
    private function entries(bool $moved, bool $targetFirst = false): array
    {
        $path = fn(string $path, array $servers): array => [
            'path' => $path, 'media_type' => 'movie', 'title_depth' => 1, 'connection_id' => 'radarr',
            'media_servers' => $servers, 'inotify_enabled' => false,
        ];
        $movies = ['id' => 'movies', 'name' => 'Movies', 'paths' => $moved ? [$path($this->kept, [])] : [$path($this->moved, ['plex']), $path($this->kept, [])]];
        $films = ['id' => 'films', 'name' => 'Films', 'paths' => $moved ? [$path($this->other, []), $path($this->moved, ['plex'])] : [$path($this->other, [])]];

        return $targetFirst ? [$films, $movies] : [$movies, $films];
    }

    private function openLibrary(): void
    {
        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory('library-path-move'));
        $this->moved = $this->root . '/Movies 4K';
        $this->kept = $this->root . '/Movies';
        $this->other = $this->root . '/Films';
        foreach ([$this->root . '/trash', $this->moved, $this->kept, $this->other] as $folder) {
            mkdir($folder);
        }
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        AppDataRoot::resetForTests();
        $this->writeConfig([]);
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
        $this->container = $builder->build();

        // A start applies config.json, connections and libraries both, as a start does.
        $this->writeConfig($this->entries(moved: false));
        $synced = $this->sync()->syncFromConfigIfNeeded(true);
        self::assertTrue($synced->isSuccess(), $synced->getMessage());
        $this->db()->exec("UPDATE library_paths SET first_scan_started_at = '" . self::FIRST_SCAN . "'");
        foreach ([$this->moved . '/Arrival (2016)/Arrival (2016).mkv', $this->moved . '/Dune (2021)/Dune (2021).mkv', $this->moved . '/Heat (1995)/Heat (1995).mkv',
            $this->kept . '/Alien (1979)/Alien (1979).mkv', $this->other . '/Up (2009)/Up (2009).mkv'] as $index => $file) {
            $this->addFile($index + 1, $file);
        }
        $affinity = $this->db()->exec('UPDATE media_files SET library_id = (SELECT lp.library_id FROM library_paths lp WHERE media_files.file_path LIKE lp.path || \'/%\' AND lp.deleted_at IS NULL)');
        self::assertTrue($affinity);
    }

    /** A live file with its title, its item, a MediaInfo row, a Radarr row and a Plex row. */
    private function addFile(int $id, string $path): void
    {
        mkdir(dirname($path), 0777, true);
        file_put_contents($path, 'video');
        $radarr = $this->connectionId('radarr');
        $plex = $this->connectionId('plex');
        $folder = dirname($path);
        $name = basename($path);
        foreach ([
            "INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES ($id, '$name', '$folder', 'movie', '" . self::NOW . "', '" . self::NOW . "')",
            "INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES ($id, $id, '" . self::NOW . "', '" . self::NOW . "')",
            "INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, media_item_id, created_at) VALUES ($id, '$path', '$name', 'mkv', 5, 1, $id, '" . self::NOW . "')",
            "INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size) VALUES ($id, 1, 5)",
            "INSERT INTO mediamanager_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES ($id, $radarr, 'radarr', '$id', '" . self::NOW . "', '" . self::NOW . "')",
            "INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES ($id, $plex, 'plex', '$id', '" . self::NOW . "', '" . self::NOW . "')",
        ] as $sql) {
            self::assertTrue($this->db()->exec($sql), $this->db()->lastErrorMsg() . ' in ' . $sql);
        }
    }

    /** @param list<array<string, mixed>> $libraries */
    private function writeConfig(array $libraries): void
    {
        file_put_contents($this->root . '/config.json', json_encode([
            'schema_version' => 4,
            'global_config'  => ['db_dir' => $this->root, 'trash_dir' => $this->root . '/trash', 'library_cache_size_mb' => 0],
            'libraries'      => $libraries,
            'connections'    => [
                ['id' => 'radarr', 'name' => 'Radarr', 'type' => 'radarr', 'enabled' => true, 'address' => '127.0.0.1', 'port' => 9, 'api_key' => 'test-key'],
                ['id' => 'plex', 'name' => 'Plex', 'type' => 'plex', 'enabled' => true, 'address' => '127.0.0.1', 'port' => 9, 'api_key' => 'test-key'],
            ],
        ], JSON_THROW_ON_ERROR) . "\n");
    }

    private function libraryId(string $key): int
    {
        $id = $this->db()->querySingle("SELECT id FROM libraries WHERE config_key = '$key' AND deleted_at IS NULL");
        self::assertIsInt($id);

        return $id;
    }

    private function connectionId(string $key): int
    {
        $id = $this->db()->querySingle("SELECT id FROM connections WHERE config_key = '$key' AND deleted_at IS NULL");
        self::assertIsInt($id, "The connection $key has a row.");

        return $id;
    }

    private function sync(): LibraryConfigSyncService
    {
        $sync = $this->container()->get(LibraryConfigSyncService::class);
        self::assertInstanceOf(LibraryConfigSyncService::class, $sync);

        return $sync;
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
