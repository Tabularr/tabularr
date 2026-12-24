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
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Kernel\Definitions;
use App\Library\Identity\TitleMerge;
use App\Library\Libraries\Location\MediaLocationMoveRepository;
use App\Library\Models\ScanStats;
use App\Library\Scanner\LibraryScanner;
use App\Library\TitleHistory\TitleChangeCause;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanStart;
use App\Tasks\User\Rename\MovedTitleFolder;
use DI\Container;
use DI\ContainerBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A title folder that takes back a name its own title left. A folder renamed by hand gives a new
 * title, and the next library scan merges the old one into it, so the old name is then held only by
 * the merged title. When Tabularr renames the folder back, the two titles trade their folders, the
 * library scans after it split nothing, and Split Apart and Merge Again still give both back. See
 * docs/MEDIA_IDENTITY.md "A folder that takes back a name its title left".
 *
 * The scans are the real {@see LibraryScanner} over the application's container and a migrated
 * database, with the reconcile gate alone, so nothing asks a connection or a provider.
 */
final class MergedTitleFolderScanTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root = '';
    private ?Container $container = null;
    private ?SqliteConnection $db = null;
    private string|false $previousDataDir = false;
    private int $contentSerial = 0;

    /** @var array<string, string> The type of each path, keyed by its folder name. */
    private array $types = ['Movies' => 'movie', 'Shows' => 'series', 'Albums' => 'music'];

    protected function setUp(): void
    {
        $this->previousDataDir = getenv(AppDataRoot::ENV_VAR);
        $this->openLibrary();
    }

    protected function tearDown(): void
    {
        $this->closeLibrary();
        putenv($this->previousDataDir === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->previousDataDir);
        AppDataRoot::resetForTests();
        parent::tearDown();
    }

    /** @return iterable<string, array{string, string, list<string>}> The name the folder takes back, the name a person gave it, and its files. */
    public static function folders(): iterable
    {
        yield 'a movie' => ['Movies/Heat (1995)', 'Movies/Heat (1995) X', ['Heat.mkv', 'Heat.en.srt']];
        yield 'a movie with an ID' => ['Movies/Heat (1995) {tmdb-949}', 'Movies/Heat', ['Heat.mkv']];
        yield 'a series' => ['Shows/Firefly (2002) {tvdb-78874}', 'Shows/Firefly', ['Season 01/Firefly - S01E01.mkv', 'Season 01/Firefly - S01E01.en.srt', 'Season 01/Firefly - S01E02.mkv']];
        yield 'an album' => ['Albums/Bloom (2012)', 'Albums/Bloom', ['01 - Myth.flac', '02 - Wild.flac']];
    }

    /** @param list<string> $files */
    #[DataProvider('folders')]
    public function testAFolderTakesBackTheNameItsTitleLeftAndTheScansAfterItSplitNothing(string $first, string $byHand, array $files): void
    {
        [$merged, $kept] = $this->renamedByHand($first, $byHand, $files);
        $live = $this->liveFiles();

        $this->renamedByTabularr($byHand, $first);

        self::assertSame([$merged => $byHand, $kept => $first], $this->titleFolders());
        self::assertSame($kept, $this->mergedInto($merged));
        self::assertSame(array_keys($live), array_keys($this->liveFiles()), 'Each file keeps its row.');

        $this->scan();
        $this->scan();

        self::assertSame([$merged => $byHand, $kept => $first], $this->titleFolders());
        self::assertSame($kept, $this->mergedInto($merged), 'A library scan does not split the two.');
        self::assertSame(array_map(static fn(string $file): array => [$first . '/' . $file, $kept], $files), $this->inOrderOf($files, $first, $this->liveFiles()));
        self::assertSame(array_keys($live), array_keys($this->liveFiles()));
        self::assertSame([[$merged, $first], [$kept, $byHand]], $this->folderRows(), 'One row for each title names the folder it had.');
    }

    /**
     * The files took their lines along when the folder was renamed by hand, so Split Apart gives the first
     * title back without them. A file that was gone before the rename never moved, so it goes back.
     *
     * @param list<string> $files
     */
    #[DataProvider('folders')]
    public function testSplitApartAndMergeAgainStillGiveBothTitlesBack(string $first, string $byHand, array $files): void
    {
        $goneBefore = $this->root . '/' . $first . '/' . match (explode('/', $first)[0]) {
            'Shows'  => 'Season 01/Firefly - S01E09.mkv',
            'Albums' => '09 - Irene.flac',
            default  => 'Heat.fr.srt',
        };
        $this->writeAt($goneBefore);
        $this->writeAt($this->root . '/' . $first . '/' . $files[0]);
        $this->scan();
        unlink($goneBefore);
        $this->scan();
        $this->db?->exec("UPDATE media_files SET deleted_at = datetime('now', '-10 days') WHERE deleted_at IS NOT NULL");
        [$merged, $kept] = $this->renamedByHand($first, $byHand, $files);
        $versions = $this->rowsOf($kept);
        $this->renamedByTabularr($byHand, $first);
        $this->scan();

        $split = $this->service(TitleMerge::class)->split($merged, TitleChangeCause::person(), true, '2026-12-20 10:00:00');
        self::assertTrue($split->isSuccess(), $split->getMessage());

        self::assertNull($this->mergedInto($merged));
        self::assertSame(1, $this->goneFilesOf($merged), 'The first title has the file that never moved back.');
        self::assertSame($versions - 1, $this->rowsOf($kept), 'Every version of the files that moved stays with them.');
        $this->scan();
        self::assertSame([$merged => $byHand, $kept => $first], $this->titleFolders());
        self::assertNull($this->mergedInto($merged), 'A person\'s split stays.');
        self::assertSame(array_fill(0, count($files), $kept), array_column($this->inOrderOf($files, $first, $this->liveFiles()), 1));

        $again = $this->service(TitleMerge::class)->mergeAgain($merged, $kept, '2026-12-20 11:00:00');
        self::assertTrue($again->isSuccess(), $again->getMessage());
        $this->scan();

        self::assertSame($kept, $this->mergedInto($merged));
        self::assertSame([$merged => $byHand, $kept => $first], $this->titleFolders());
        self::assertSame([0, $versions], [$this->goneFilesOf($merged), $this->rowsOf($kept)]);
    }

    /** A folder renamed by hand twice was merged twice, and takes back either name. */
    public function testAFolderTakesBackANameFromBeforeASecondMerge(): void
    {
        [$first, $second] = $this->renamedByHand('Movies/Heat (1995)', 'Movies/Heat A', ['Heat.mkv']);
        rename($this->root . '/Movies/Heat A', $this->root . '/Movies/Heat B');
        $this->scan();
        $third = $this->titleAt('Movies/Heat B');
        self::assertSame([$second, $third], [$this->mergedInto($first), $this->mergedInto($second)]);

        $this->renamedByTabularr('Movies/Heat B', 'Movies/Heat (1995)');
        $this->scan();

        self::assertSame([$first => 'Movies/Heat B', $second => 'Movies/Heat A', $third => 'Movies/Heat (1995)'], $this->titleFolders());
        self::assertSame([$second, $third], [$this->mergedInto($first), $this->mergedInto($second)]);

        $this->renamedByTabularr('Movies/Heat (1995)', 'Movies/Heat A');
        $this->scan();

        self::assertSame([$first => 'Movies/Heat B', $second => 'Movies/Heat (1995)', $third => 'Movies/Heat A'], $this->titleFolders());
        self::assertSame([$second, $third], [$this->mergedInto($first), $this->mergedInto($second)]);
    }

    /**
     * A title folder takes a name that was a path of a library once, whether a task renames it or a task
     * meets a file of a folder that was renamed already, because a removed path holds no name (824 2).
     */
    public function testAFolderTakesTheNameOfARemovedLibraryPath(): void
    {
        $this->writeAt($this->root . '/Movies/Heat (1995)/Heat.mkv');
        $this->scan();
        $title = $this->titleAt('Movies/Heat (1995)');
        foreach (['Heat A', 'Heat A/Extras'] as $removed) {
            $this->db?->exec("INSERT INTO library_paths (library_id, path, deleted_at) SELECT MIN(id), '{$this->root}/Movies/{$removed}', '2026-10-01 00:00:00' FROM libraries");
        }

        $this->renamedByTabularr('Movies/Heat (1995)', 'Movies/Heat A');

        $renamed = $this->titleFolders();
        $this->scan();
        self::assertSame([[$title => 'Movies/Heat A'], [$title => 'Movies/Heat A']], [$renamed, $this->titleFolders()], 'A library scan after the rename changes nothing.');
        self::assertSame([['Movies/Heat A/Heat.mkv', $title]], array_values($this->liveFiles()));
        self::assertSame(2, RowCast::int($this->value('SELECT COUNT(*) FROM library_paths WHERE deleted_at IS NOT NULL')), 'The removed paths stay as they were.');
    }

    /** A name held by another title, or by a title merged into another title, stays taken. */
    public function testANameAnotherTitleHoldsStaysTaken(): void
    {
        $this->renamedByHand('Movies/Heat (1995)', 'Movies/Heat A', ['Heat.mkv']);
        $this->writeAt($this->root . '/Movies/Moon (2009)/Moon.mkv');
        $this->scan();
        $moves = $this->service(MediaLocationMoveRepository::class);
        $titlesAt = fn(string $folder, string $from): int => $moves->conflictsUnder($this->root . '/' . $folder, $from === '' ? '' : $this->root . '/' . $from)->getValue()['titles'];

        self::assertSame(0, $titlesAt('Movies/Heat (1995)', 'Movies/Heat A'));
        self::assertSame(1, $titlesAt('Movies/Heat (1995)', 'Movies/Moon (2009)'), 'Merged into another title.');
        self::assertSame(1, $titlesAt('Movies/Moon (2009)', 'Movies/Heat A'), 'Another title.');
        self::assertSame(1, $titlesAt('Movies/Heat (1995)', ''), 'No folder moves there.');
    }

    /**
     * Sonarr or Radarr renaming the folder back by itself, or a person, leaves one title that holds
     * the files and the other merged into it once the library scans have settled them.
     */
    public function testAFolderRenamedBackOutsideTabularrLeavesNoSecondTitle(): void
    {
        [$first, $second] = $this->renamedByHand('Movies/Heat (1995)', 'Movies/Heat A', ['Heat.mkv']);
        $this->renamedByTabularr('Movies/Heat A', 'Movies/Heat (1995)');
        $this->scan();

        rename($this->root . '/Movies/Heat (1995)', $this->root . '/Movies/Heat A');
        $this->scan();
        $this->scan();

        self::assertSame([$first => 'Movies/Heat A', $second => 'Movies/Heat (1995)'], $this->titleFolders());
        self::assertSame([null, $first], [$this->mergedInto($first), $this->mergedInto($second)]);
        self::assertSame([['Movies/Heat A/Heat.mkv', $first]], array_values($this->liveFiles()));
    }

    /**
     * Scans a folder, renames it as a person does, and scans again, which merges the first title
     * into the one the new folder made.
     *
     * @param list<string> $files
     * @return array{int, int} The merged title and the one it is merged into.
     */
    private function renamedByHand(string $first, string $byHand, array $files): array
    {
        foreach ($files as $file) {
            $this->writeAt($this->root . '/' . $first . '/' . $file);
        }
        $this->scan();
        $merged = $this->titleAt($first);
        rename($this->root . '/' . $first, $this->root . '/' . $byHand);
        $this->scan();
        $kept = $this->titleAt($byHand);
        self::assertSame($kept, $this->mergedInto($merged));

        return [$merged, $kept];
    }

    /** Renames the folder on the disk and has the stored paths follow, as the rename tasks do. */
    private function renamedByTabularr(string $from, string $to): void
    {
        $conflicts = $this->service(MediaLocationMoveRepository::class)->conflictsUnder($this->root . '/' . $to, $this->root . '/' . $from);
        self::assertTrue($conflicts->isSuccess(), $conflicts->getMessage());
        self::assertSame(['live_files' => 0, 'titles' => 0, 'library_paths' => 0], $conflicts->getValue());
        rename($this->root . '/' . $from, $this->root . '/' . $to);
        $followed = $this->service(MovedTitleFolder::class)->follow($this->root . '/' . $from, $this->root . '/' . $to);
        self::assertTrue($followed->isSuccess(), $followed->getMessage());
    }

    private function titleAt(string $folder): int
    {
        return RowCast::int($this->value("SELECT id FROM media_titles WHERE title_path = '" . $this->root . '/' . $folder . "'"));
    }

    private function mergedInto(int $titleId): ?int
    {
        return RowCast::nullableInt($this->value('SELECT merged_into_id FROM media_titles WHERE id = ' . $titleId));
    }

    private function goneFilesOf(int $titleId): int
    {
        return RowCast::int($this->value('SELECT COUNT(*) FROM media_files f JOIN media_items i ON i.id = f.media_item_id WHERE f.deleted_at IS NOT NULL AND i.media_title_id = ' . $titleId));
    }

    private function rowsOf(int $titleId): int
    {
        return RowCast::int($this->value('SELECT COUNT(*) FROM media_files f JOIN media_items i ON i.id = f.media_item_id WHERE i.media_title_id = ' . $titleId));
    }

    /** @return array<int, string> Each title's folder, by title. */
    private function titleFolders(): array
    {
        $folders = [];
        foreach ($this->rows('SELECT id, title_path FROM media_titles ORDER BY id') as $row) {
            $folders[RowCast::int($row['id'])] = $this->relative(RowCast::string($row['title_path']));
        }

        return $folders;
    }

    /** @return array<int, array{string, int}> Each live file's path and title, by its row. */
    private function liveFiles(): array
    {
        $files = [];
        foreach ($this->rows('SELECT f.id, f.file_path, i.media_title_id FROM media_files f JOIN media_items i ON i.id = f.media_item_id WHERE f.deleted_at IS NULL ORDER BY f.id') as $row) {
            $files[RowCast::int($row['id'])] = [$this->relative(RowCast::string($row['file_path'])), RowCast::int($row['media_title_id'])];
        }

        return $files;
    }

    /**
     * @param list<string> $files
     * @param array<int, array{string, int}> $live
     * @return list<array{string, int}>
     */
    private function inOrderOf(array $files, string $folder, array $live): array
    {
        $byPath = array_column($live, null, 0);
        self::assertCount(count($files), $byPath);

        return array_map(static fn(string $file): array => $byPath[$folder . '/' . $file] ?? ['', 0], $files);
    }

    /** @return list<array{int, string}> Each folder row of the Title History: the title, and the folder it had. */
    private function folderRows(): array
    {
        return array_map(
            fn(array $row): array => [RowCast::int($row['media_title_id']), $this->relative(RowCast::string($row['value']))],
            $this->rows('SELECT media_title_id, value FROM media_title_events WHERE action = 1 ORDER BY id'),
        );
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private function service(string $class): object
    {
        $service = $this->container()->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }

    private function openLibrary(): void
    {
        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory('merged-title-folder'));
        foreach (array_keys($this->types) as $folder) {
            mkdir($this->root . '/' . $folder);
        }
        mkdir($this->root . '/trash');
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        AppDataRoot::resetForTests();
        file_put_contents($this->root . '/config.json', json_encode([
            'schema_version' => 4,
            'global_config'  => ['db_dir' => $this->root, 'trash_dir' => $this->root . '/trash', 'library_cache_size_mb' => 0],
            'libraries'      => [],
            'connections'    => [],
        ], JSON_THROW_ON_ERROR) . "\n");
        $this->db = new SqliteConnection($this->root . '/tabularr.db');
        (new SqliteConnectionFactory())->configure($this->db, self::createStub(LoggerInterface::class));
        $logger = new SpyLogger();
        $main = $this->mainDatabase();
        $runtime = new RuntimeDatabase($logger, $this->root);
        (new SchemaMigrator(
            new SystemMonotonicClock(),
            $main,
            $logger,
            $runtime,
            new CacheSchema($logger),
            new MigrationState($this->root . '/migration.json'),
            new MigrationLock($this->root . '/migration.lock'),
        ))->migrate();
        $this->db->exec("INSERT INTO libraries (id, config_key, name) VALUES (1, 'library', 'Library')");
        foreach ($this->types as $folder => $type) {
            $this->db->exec("INSERT INTO library_paths (library_id, path, media_type, title_depth) VALUES (1, '" . $this->root . '/' . $folder . "', '" . $type . "', 1)");
        }
        $this->buildContainer();
    }

    private function buildContainer(): void
    {
        $logger = new SpyLogger();
        $paths = [];
        foreach ($this->types as $folder => $type) {
            $paths[] = new LibraryPath($this->root . '/' . $folder, $type, 1, null, false);
        }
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
            MainDatabase::class        => $this->mainDatabase(),
            Config::class              => new Config([], $this->root . '/config.json'),
            LoggerInterface::class     => $logger,
            RuntimeDatabase::class     => new RuntimeDatabase($logger, $this->root),
            CacheSchema::class         => new CacheSchema($logger),
            LibraryRegistry::class     => FixedLibraryRegistry::withPaths($paths),
            ConnectionRegistry::class  => StubConnectionRegistry::empty(),
        ]);
        $this->container = $builder->build();
    }

    private function mainDatabase(): MainDatabase
    {
        self::assertNotNull($this->db);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn($this->root . '/tabularr.db');

        return $main;
    }

    private function closeLibrary(): void
    {
        $this->container = null;
        if ($this->db !== null) {
            $this->db->close();
            $this->db = null;
        }
        gc_collect_cycles();
    }

    private function container(): Container
    {
        self::assertNotNull($this->container);

        return $this->container;
    }

    /**
     * A plain scan of every library, or of the given folders and files.
     *
     * @param list<string> $directories
     * @param list<string> $files
     */
    private function scan(array $directories = [], array $files = []): ScanStats
    {
        $config = $this->container()->get(Config::class);
        self::assertInstanceOf(Config::class, $config);
        $config->runOptions()->beginRun([
            'directories' => $directories,
            'files'       => $files,
            'run_all'     => $directories === [] && $files === [],
        ]);
        $scanner = $this->container()->get(LibraryScanner::class);
        self::assertInstanceOf(LibraryScanner::class, $scanner);
        $result = $scanner->scan(new ScanGates(reconcileFiles: true), ScanStart::Person);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $stats = $result->getValue();
        self::assertInstanceOf(ScanStats::class, $stats);

        return $stats;
    }

    /** Writes a file with bytes of its own and a modified time no earlier write had, so a scan sees that a second write changed it. */
    private function writeAt(string $path): string
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $path . '#' . (++$this->contentSerial) . str_repeat('.', 64));
        touch($path, time() - 3600 + $this->contentSerial);

        return $path;
    }

    private function relative(string $path): string
    {
        return substr($path, strlen($this->root) + 1);
    }

    private function value(string $sql): mixed
    {
        self::assertNotNull($this->db);

        return $this->db->querySingle($sql);
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        self::assertNotNull($this->db);
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }
        $result->finalize();

        return $rows;
    }
}
