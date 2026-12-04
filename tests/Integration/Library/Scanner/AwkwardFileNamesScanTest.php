<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Scanner;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Config\Model\MountMap;
use App\Config\Registry\LibraryRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Files\LiveFileSnapshotRepository;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\DirectoryNameIndex;
use App\Library\Scanner\EdgeHashProcessor;
use App\Library\Scanner\FileChangeClassifier;
use App\Library\Scanner\FileClass;
use App\Library\Scanner\FileSearch;
use App\Library\Scanner\ScanTitlePathCache;
use App\Library\ValueObjects\TitleMetadata;
use PHPUnit\Framework\TestCase;
use Tests\Support\Library\BuildsTitleMakingFileRules;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A file whose name ends in a space or a dot, or begins with a space, keeps that name from the
 * walk to the row, and a second scan finds every such file unchanged, as the lab found.
 *
 * The composition is the one {@see ScopedRescanFastPathTest} runs: walk a real tree, store
 * what it emitted through the real repository, build the live snapshot through the real SQL,
 * and classify each walked file through the real classifier. Before, the write boundary
 * trimmed `E19.mkv ` to `E19.mkv`, the snapshot had no row for the walked name, and every scan
 * treated the file as new or as a rename of itself.
 *
 * Windows refuses a name that ends in a space or a dot, so the walk half needs a POSIX
 * filesystem and is skipped there. The storage half needs no disk and runs everywhere.
 */
final class AwkwardFileNamesScanTest extends TestCase
{
    use BuildsTitleMakingFileRules;

    use \Tests\Support\AssertsResults;
    use CreatesTemporaryDirectories;

    /** The names the lab's trap set carries, and the plain name one of them differs from by a space. */
    private const array NAMES = [
        'E19 - Trailing Space.mkv ',
        ' E20 - Leading Space.mkv',
        'E21 - Trailing Dot.mkv.',
        'E22 - Twin.mkv',
        'E22 - Twin.mkv ',
    ];

    private string $tempDir = '';
    private string $libraryRoot = '';
    private ?MainDatabase $mainDatabase = null;
    private string $now = '2026-10-10T10:00:00Z';

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('awkward-names') . '/awkward-names';
        $this->libraryRoot = $this->tempDir . '/lib/Series';
        mkdir($this->libraryRoot . '/Show (2020)', 0777, true);

        $this->runMigration();
    }

    protected function tearDown(): void
    {
        $this->mainDatabase = null;
    }

    /** Every name is stored as given and found again by its exact spelling, twins apart. */
    public function testEveryNameIsStoredAndLookedUpExactly(): void
    {
        $paths = array_map(fn(string $name): string => $this->libraryRoot . '/Show (2020)/' . $name, self::NAMES);
        foreach ($paths as $path) {
            $this->storeRow($path, 1, 1);
        }

        $snapshot = $this->snapshotRepository()->getLiveFileSnapshotForScope([$this->libraryRoot], []);
        $ids = array_map(static fn(string $path): ?int => $snapshot->mediaFileIdForPath($path), $paths);

        $sorted = $paths;
        sort($sorted);
        self::assertSame([$sorted, \count($paths)], [$this->livePaths(), \count(array_unique(array_filter($ids)))]);
        self::assertNull($snapshot->mediaFileIdForPath($this->libraryRoot . '/Show (2020)/E19 - Trailing Space.mkv'));
    }

    /** The walk emits each name whole, the row keeps it, and a second scan does nothing. */
    public function testASecondScanFindsEveryAwkwardNameUnchanged(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Windows cannot hold a name that ends in a space or a dot; the lab runs this on Linux.');
        }
        foreach (self::NAMES as $index => $name) {
            file_put_contents($this->libraryRoot . '/Show (2020)/' . $name, str_repeat('x', $index + 1));
        }

        $walked = $this->walk([$this->libraryRoot]);
        $expected = array_map(fn(string $name): string => $this->libraryRoot . '/Show (2020)/' . $name, self::NAMES);
        sort($expected);
        self::assertSame($expected, $walked, 'the walk must emit every name whole');

        foreach ($walked as $path) {
            $this->storeRow($path, (int) filesize($path), (int) filemtime($path));
        }
        self::assertSame($expected, $this->livePaths());

        $snapshot = $this->snapshotRepository()->getLiveFileSnapshotForScope([$this->libraryRoot], []);
        $classifier = $this->classifier();
        $classes = array_map(
            fn(string $path): FileClass => $classifier->classify($path, $snapshot)->class,
            $walked,
        );
        self::assertSame(array_fill(0, \count($walked), FileClass::FastPath), $classes);
    }

    // The scan's own steps, in the order a run performs them

    /**
     * @param list<string> $directories
     * @return list<string>
     */
    private function walk(array $directories): array
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getFiles')->willReturn([]);
        $runOptions->method('getDirectories')->willReturn($directories);
        $runOptions->method('isRunAll')->willReturn(false);

        $search = new FileSearch(
            self::createStub(LoggerInterface::class),
            $runOptions,
            $this->libraryRegistry(),
            self::createStub(ScanExclusionPolicyFactory::class),
        );
        $search->search();

        $files = $search->getFiles();
        sort($files);

        return $files;
    }

    /**
     * Register a walked file the way the pipeline does. A title at the configured depth, an
     * item under it, and the row through the real repository, so the write boundary's
     * normalization is part of what is under test rather than something the seed skips.
     */
    private function storeRow(string $path, int $size, int $mtime): void
    {
        $titlePath = $this->titlePathResolver()->getTitlePath($path);
        self::assertNotSame('', $titlePath, 'the library must own the walked path: ' . $path);

        $identity = new MediaIdentityRepository(
            $this->mainDatabase(),
            self::createStub(LoggerInterface::class),
            new SqliteRunnerFactory(),
        );
        $existing = $identity->findTitleByPath($titlePath)->getValue();
        $titleId = $existing !== null
            ? \App\Core\Utils\RowCast::int($existing['id'])
            : self::assertSucceeded($identity->createTitle(
                new TitleMetadata($titlePath, basename($titlePath), null, null, null),
                $this->now,
            ));
        $itemResult = $identity->findOrCreateTitleItem($titleId, 1, $this->now);
        self::assertTrue($itemResult->isSuccess(), $itemResult->getMessage());

        self::assertSucceeded($this->fileLifecycleRepository()->insertMediaFile(
            $itemResult->getValue(),
            $path,
            basename($path),
            'mkv',
            $size,
            null,
            $mtime,
            $this->now,
        ));
    }

    // Wiring

    private function classifier(): FileChangeClassifier
    {
        return new FileChangeClassifier(
            self::createStub(LoggerInterface::class),
            $this->fileRepository(),
            $this->fileLifecycleRepository(),
            // A fast-path hit is answered from the snapshot before the repository is consulted
            // at all, which is what the scoped snapshot is for, so the processor is never reached.
            self::createStub(EdgeHashProcessor::class),
            new ScanTitlePathCache($this->titlePathResolver(), self::createStub(LoggerInterface::class)),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            new DirectoryNameIndex(),
            self::titleMakingFileRule(),
            self::createStub(\App\Library\Scanner\EpisodeSpanCheck::class),
        );
    }

    private function titlePathResolver(): TitlePathResolver
    {
        // A real resolver over an empty mount map: no client-mount rewriting, so
        // resolveForMatch() is the plain canonical normalize this test wants to exercise
        // rather than stub out.
        $config = self::createStub(Config::class);
        $config->method('getMountMap')->willReturn(new MountMap([]));

        return new TitlePathResolver(
            $this->libraryRegistry(),
            new MountMapResolver($config, self::createStub(LoggerInterface::class)),
        );
    }

    private function libraryRegistry(): LibraryRegistry
    {
        // title_depth = 1, so 'Show (2020)' is the title folder.
        $library = new Library('lib', 'Series', '', [
            new LibraryPath($this->libraryRoot, 'series', 1, null, false),
        ]);

        $registry = self::createStub(LibraryRegistry::class);
        $configured = [$library];
        $registry->method('getLibraries')->willReturn($configured);
        $registry->method('getLibrariesAndWorkFolders')->willReturn($configured);

        return $registry;
    }

    private function fileRepository(): MediaFileRepository
    {
        $db = $this->mainDatabase();
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();

        return new MediaFileRepository($db, $logger, $factory);
    }

    private function fileLifecycleRepository(): MediaFileLifecycleRepository
    {
        $db = $this->mainDatabase();
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();

        return new MediaFileLifecycleRepository($db, $logger, $factory, new MediaWriteTransaction($db, $logger, $factory), new MediaFileRepository($db, $logger, $factory));
    }

    private function snapshotRepository(): LiveFileSnapshotRepository
    {
        return new LiveFileSnapshotRepository(
            $this->mainDatabase(),
            self::createStub(LoggerInterface::class),
            new SqliteRunnerFactory(),
        );
    }

    private function mainDatabase(): MainDatabase
    {
        if ($this->mainDatabase !== null) {
            return $this->mainDatabase;
        }

        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);


        $this->mainDatabase = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));

        return $this->mainDatabase;
    }

    private function runMigration(): void
    {
        $taskDb = self::createStub(RuntimeDatabase::class);
        $taskDb->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));

        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        (new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->mainDatabase(),
            self::createStub(LoggerInterface::class),
            $taskDb,
            $cacheDb,
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();
    }

    // Reads

    /** @return list<string> */
    private function livePaths(): array
    {
        $paths = [];
        $rows = $this->connection()->query('SELECT file_path FROM media_files WHERE deleted_at IS NULL ORDER BY file_path');
        self::assertNotFalse($rows);
        while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
            $paths[] = RowCast::string($row['file_path'] ?? null);
        }
        $rows->finalize();

        return $paths;
    }

    private function connection(): SqliteConnection
    {
        return $this->mainDatabase()->getDb();
    }
}
