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
use App\Core\Files\ConfiguredMounts;
use App\Core\Files\MountTable;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Kernel\Definitions;
use App\Library\Models\ScanStats;
use App\Library\Scanner\LibraryScanner;
use App\Library\Scanner\ShareMountPoints;
use App\Library\ValueObjects\LostRootReason;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanStart;

use function DI\autowire;

use DI\Container;
use DI\ContainerBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A share mounted on a library path, or on a folder inside a library, that is away while a file
 * is written into its bare mount point.
 *
 * A scan that once saw the share mounted recorded its mount point. While nothing is mounted
 * there, the scan leaves that folder out before it walks into it, so the file written into it
 * is not indexed and nothing indexed on the share is marked missing. Once the share is mounted
 * again, its files are the same rows as before.
 *
 * The scans are the real {@see LibraryScanner} over the application's container and a migrated
 * database, with the reconcile gate alone. The mount table is a file the test writes, and
 * "unmounting" the share moves its files out of the mount point, as an unmount hides them.
 */
final class AwayShareScanTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root = '';
    private string $movies = '';
    private string $mounts = '';
    private ?Container $container = null;
    private ?SqliteConnection $db = null;
    private string|false $previousDataDir = false;

    protected function setUp(): void
    {
        $this->previousDataDir = getenv(AppDataRoot::ENV_VAR);
    }

    protected function tearDown(): void
    {
        $this->container = null;
        if ($this->db !== null) {
            $this->db->close();
            $this->db = null;
        }
        gc_collect_cycles();
        putenv($this->previousDataDir === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->previousDataDir);
        AppDataRoot::resetForTests();
        parent::tearDown();
    }

    /** @return iterable<string, array{bool}> */
    public static function mountPoints(): iterable
    {
        yield 'a share mounted on a folder inside the library' => [false];
        yield 'a share mounted on the library path itself' => [true];
    }

    #[DataProvider('mountPoints')]
    public function testAFileWrittenIntoTheMountPointOfAShareThatIsAwayIsNotIndexed(bool $onTheLibraryPath): void
    {
        $this->openLibrary();
        $library = $onTheLibraryPath ? $this->root . '/Share' : $this->movies;
        $point = $onTheLibraryPath ? $library : $this->movies . '/Lift to Hell (2013)';
        $title = $onTheLibraryPath ? $library . '/Lift to Hell (2013)' : $point;
        $onShare = [$title . '/Lift to Hell (2013).mkv', $title . '/Extras/Trailer.mkv'];
        foreach ($onShare as $file) {
            $this->write($file);
        }
        $local = $this->write($this->movies . '/Arrival (2016)/Arrival (2016).mkv');
        $this->mount($point);
        $this->scan();
        $before = $this->liveRows();
        self::assertSame($this->sorted([...$onShare, $local]), array_keys($before));

        $hidden = $this->unmount($point);
        $stray = $this->write($title . '/Extras/Stray Clip.mkv');
        $away = $this->scan();

        self::assertArrayNotHasKey($stray, $this->allRows(), 'A file written into the bare mount point of a share that is away is not indexed.');
        self::assertSame($before, $this->liveRows(), 'Nothing indexed on the share that is away is marked missing.');
        if (!$onTheLibraryPath) {
            // A library path is refused before the walk, and a point inside one is left out of
            // the walk, so its rows are kept with the reason the warning gives.
            self::assertSame([$point], $away->getRootsLostDuringScan());
            self::assertSame([$point => LostRootReason::RecordedUnmounted], $away->getLostRootReasons());
            self::assertSame(2, $away->getKeptWithLostRoots());
        }

        // Mounting the share again hides the stray file under it, as a mount does.
        $this->mountAgain($point, $hidden, $stray);
        $this->scan();

        self::assertSame($before, $this->liveRows(), 'The files come back as the same rows once the share is mounted again.');
        self::assertArrayNotHasKey($stray, $this->allRows());
    }

    private function openLibrary(): void
    {
        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory('away-share-scan'));
        $this->movies = $this->root . '/Movies';
        $this->mounts = $this->root . '/mounts';
        mkdir($this->movies);
        mkdir($this->root . '/Share');
        mkdir($this->root . '/trash');
        file_put_contents($this->mounts, "/dev/sda1 / ext4 rw 0 0\n");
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
                new LibraryPath($this->root . '/Share', 'movie', 1, null, false),
            ]),
            ConnectionRegistry::class  => StubConnectionRegistry::empty(),
            // The mount table this test writes, and no fstab, so only the record of what an
            // earlier scan saw mounted says where a share belongs.
            ShareMountPoints::class    => autowire()
                ->constructorParameter('configured', new ConfiguredMounts($this->root . '/no-fstab', $this->mounts, [], []))
                ->constructorParameter('table', new MountTable($this->mounts)),
        ]);
        $this->container = $builder->build();
        $this->db->exec("INSERT INTO libraries (id, config_key, name) VALUES (1, 'library', 'Library')");
        $this->db->exec("INSERT INTO library_paths (library_id, path, media_type, title_depth) VALUES (1, '" . $this->movies . "', 'movie', 1)");
        $this->db->exec("INSERT INTO library_paths (library_id, path, media_type, title_depth) VALUES (1, '" . $this->root . "/Share', 'movie', 1)");
    }

    /** Lists an NFS share mounted at `$point` in the mount table. */
    private function mount(string $point): void
    {
        file_put_contents($this->mounts, "/dev/sda1 / ext4 rw 0 0\nnas:/films " . str_replace(' ', '\\040', $point) . " nfs4 rw 0 0\n");
    }

    /**
     * Takes the share's line out of the mount table and moves its files out of the mount point,
     * which is left as an empty folder, and returns where they went.
     */
    private function unmount(string $point): string
    {
        file_put_contents($this->mounts, "/dev/sda1 / ext4 rw 0 0\n");
        $hidden = $this->root . '/on-the-server';
        rename($point, $hidden);
        mkdir($point);

        return $hidden;
    }

    /** Moves the stray file out of sight and the share's files back, and lists the share again. */
    private function mountAgain(string $point, string $hidden, string $stray): void
    {
        unlink($stray);
        $this->removeTree($point);
        rename($hidden, $point);
        $this->mount($point);
    }

    private function removeTree(string $folder): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            /** @var \SplFileInfo $entry */
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($folder);
    }

    private function scan(): ScanStats
    {
        self::assertNotNull($this->container);
        $config = $this->container->get(Config::class);
        self::assertInstanceOf(Config::class, $config);
        $config->runOptions()->beginRun(['directories' => [], 'files' => [], 'run_all' => true]);
        $scanner = $this->container->get(LibraryScanner::class);
        self::assertInstanceOf(LibraryScanner::class, $scanner);
        $result = $scanner->scan(new ScanGates(reconcileFiles: true), ScanStart::Person);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $stats = $result->getValue();
        self::assertInstanceOf(ScanStats::class, $stats);

        return $stats;
    }

    private function write(string $path): string
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $path . str_repeat('.', 64));

        return $path;
    }

    /**
     * Every file row that is not marked missing, by path, with its id.
     *
     * @return array<string, int>
     */
    private function liveRows(): array
    {
        return $this->rows('SELECT id, file_path FROM media_files WHERE deleted_at IS NULL ORDER BY file_path');
    }

    /** @return array<string, int> Every file row, missing or not, by path. */
    private function allRows(): array
    {
        return $this->rows('SELECT id, file_path FROM media_files ORDER BY file_path');
    }

    /** @return array<string, int> */
    private function rows(string $sql): array
    {
        self::assertNotNull($this->db);
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[RowCast::string($row['file_path'])] = RowCast::int($row['id']);
        }

        return $rows;
    }

    /**
     * @param list<string> $paths
     * @return list<string>
     */
    private function sorted(array $paths): array
    {
        sort($paths, SORT_STRING);

        return $paths;
    }
}
