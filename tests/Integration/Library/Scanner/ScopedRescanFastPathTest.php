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
use App\Library\Scanner\EdgeHashFiller;
use App\Library\Scanner\EdgeHashFillPass;
use App\Library\Scanner\EdgeHashProcessor;
use App\Library\Scanner\FileChangeClassifier;
use App\Library\Scanner\FileClass;
use App\Library\Scanner\FileSearch;
use App\Library\Scanner\ScanScopeNormalizer;
use App\Library\Scanner\ScanTitlePathCache;
use App\Library\ValueObjects\TitleMetadata;
use PHPUnit\Framework\TestCase;
use Tests\Support\Library\BuildsTitleMakingFileRules;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The acceptance criterion the whole separator work exists for
 * (docs/PATHS.md "The stored form"): a scoped rescan hits the fast path.
 *
 * Every piece of this is pinned somewhere already. The walk emits one separator
 * ({@see \Tests\Unit\Library\Scanner\FileSearchTest}), the scope normalizer answers in the stored
 * convention, the write boundary normalizes, the scope range finds rows
 * ({@see \Tests\Unit\Library\Files\LiveFileSnapshotRepositoryTest}), and the bug
 * still lived between them, because each half was individually correct in its own spelling.
 * So this asserts the composition end to end, with real objects and a real database:
 *
 * walk a real tree from a native-separator root
 * → store what it emitted, through the real repository
 * → scope a rescan to a SUBFOLDER, spelled natively, through ScanScopeNormalizer
 * → build the live snapshot from that scope, through the real SQL
 * → classify each walked file, through the real classifier
 *
 * and the assertion is the one number the bug moved: every file classifies `FastPath`, none
 * `New`. Before, the snapshot came back empty and every file was a slow-path relink.
 * Measured `FastPath=0 SlowPath=2` for the same two files that scan `FastPath=2` unscoped.
 *
 * On POSIX `DIRECTORY_SEPARATOR` is already `/`, so the native-spelling step is a no-op
 * there and this reduces to a plain composition test. That asymmetry is inherent: a backslash
 * is a legal filename character on Linux, so there is no honest way to fake the Windows
 * spelling on a host where it would mean something else. The storage half of the same
 * question IS asserted on both platforms, by the migration's own tests.
 */
final class ScopedRescanFastPathTest extends TestCase
{
    use BuildsTitleMakingFileRules;

    use \Tests\Support\AssertsResults;
    use CreatesTemporaryDirectories;

    private string $tempDir = '';
    private string $libraryRoot = '';
    private ?MainDatabase $mainDatabase = null;
    private string $now = '2026-08-16T10:00:00Z';

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('scoped-rescan') . '/scoped-rescan';
        $this->libraryRoot = $this->tempDir . '/lib/Anime';
        mkdir($this->libraryRoot . '/Show/Season 02', 0777, true);
        file_put_contents($this->libraryRoot . '/Show/ep1.mkv', 'first');
        file_put_contents($this->libraryRoot . '/Show/Season 02/ep2.mkv', 'second episode');

        $this->runMigration();
    }

    protected function tearDown(): void
    {
        $this->mainDatabase = null;
    }

    public function testAScopedRescanOfASubfolderHitsTheFastPathForEveryFile(): void
    {
        // Scan 1: library-wide, from the root spelled the way the host spells one.
        $walked = $this->walk([$this->native($this->libraryRoot)]);
        self::assertCount(2, $walked, 'the walk must find both files');

        foreach ($walked as $path) {
            $this->storeAsScanned($path);
        }

        // Nothing stored carries a native separator, whatever the walk was handed. This is
        // the invariant the scope range depends on, asserted at its source rather than
        // inferred from the fast-path count below.
        self::assertSame(0, $this->countRows("SELECT COUNT(*) FROM media_files WHERE file_path GLOB '*\\*'"));
        self::assertSame(2, $this->countRows('SELECT COUNT(*) FROM media_files WHERE deleted_at IS NULL'));

        // Scan 2: scoped to a SUBFOLDER, spelled natively. A watcher-triggered rescan, or
        // a path pasted into the scan box. Same route a real run takes: the raw entry through
        // ScanScopeNormalizer, then straight into the scope query.
        $scope = ScanScopeNormalizer::normalizeDirectories([], [$this->native($this->libraryRoot . '/Show')]);
        $snapshot = $this->snapshotRepository()->getLiveFileSnapshotForScope($scope, []);

        self::assertSame(
            2,
            $snapshot->count(),
            'the scoped snapshot was EMPTY before this work — the count every fast path depends on',
        );

        // And the classification the scan actually counts. FastPath for both means
        // FastPath=2 New=0 in the run's own terms: nothing re-read, nothing re-registered.
        $classifier = $this->classifier();
        foreach ($walked as $path) {
            $classification = $classifier->classify($path, $snapshot);
            self::assertSame(
                FileClass::FastPath,
                $classification->class,
                'a file already stored under this scope must not be re-processed: ' . $path,
            );
        }
    }

    /**
     * The other half of the same guarantee, and the one that predates it: a walk started at a
     * SUBFOLDER must spell its files exactly as a walk of the whole library did, or a rescan
     * inserts every one of them a second time (measured as 2 files on disk → 4 live rows).
     *
     * That was closed one commit earlier, by anchoring the spelling to the library root
     * instead of to wherever the walk began. So this test passes on that baseline by design.
     * It is here because the two invariants are only useful together: one spelling per file is
     * what makes the scope range above find anything, and neither half is safe to relax while
     * the other holds.
     */
    public function testRescanningTheSameTreeDoesNotStoreASecondSpellingOfAnyFile(): void
    {
        foreach ($this->walk([$this->native($this->libraryRoot)]) as $path) {
            $this->storeAsScanned($path);
        }

        // A second walk, this time rooted at the subfolder. The depth that moved the
        // separator one level deeper and mint a second row for every file below it.
        $rescanned = $this->walk([$this->native($this->libraryRoot . '/Show')]);

        $stored = $this->livePaths();
        foreach ($rescanned as $path) {
            self::assertContains(
                $path,
                $stored,
                'the walk spelled a file differently than the stored row, so a rescan would insert it again',
            );
        }
        self::assertCount(2, $stored);
    }

    /**
     * A title folder that links to outside every library is walked, stored and rescanned under
     * the link's path.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('linkKinds')]
    public function testAScopedRescanOfALinkedTitleFolderHitsTheFastPathUnderTheLinkPath(string $kind): void
    {
        $target = $this->tempDir . '/outside/Linked Show';
        mkdir($target . '/Season 01', 0777, true);
        file_put_contents($target . '/ep3.mkv', 'third');
        file_put_contents($target . '/Season 01/ep4.mkv', 'fourth episode');
        $link = $this->libraryRoot . '/Linked Show';
        $this->createLink($kind, $target, $link);

        try {
            $walked = $this->walk([$this->native($link)]);
            self::assertSame([$link . '/Season 01/ep4.mkv', $link . '/ep3.mkv'], $walked);
            foreach ($walked as $path) {
                $this->storeAsScanned($path);
            }

            $scope = ScanScopeNormalizer::normalizeDirectories(
                $this->libraryRegistry()->getLibrariesAndWorkFolders(),
                [$this->native($link)],
            );
            self::assertSame([$link], $scope);
            $snapshot = $this->snapshotRepository()->getLiveFileSnapshotForScope($scope, []);
            self::assertSame(2, $snapshot->count());

            $classifier = $this->classifier();
            foreach ($walked as $path) {
                self::assertSame(FileClass::FastPath, $classifier->classify($path, $snapshot)->class, $path);
            }
        } finally {
            PHP_OS_FAMILY === 'Windows' ? @rmdir($link) : @unlink($link);
        }
    }

    /**
     * A scoped rescan fills the empty edge hash of the unchanged files under its scope, reading
     * each once, and the next rescan reads none.
     */
    public function testAScopedRescanFillsTheEmptyEdgeHashesOnce(): void
    {
        $walked = $this->walk([$this->native($this->libraryRoot)]);
        foreach ($walked as $path) {
            $this->storeAsScanned($path);
        }
        $before = $this->allRows();
        $scope = ScanScopeNormalizer::normalizeDirectories([], [$this->native($this->libraryRoot . '/Show')]);

        foreach ([2, 0] as $reads) {
            $logger = new \Tests\Support\Logging\SpyLogger();
            $fills = new EdgeHashFillPass(
                new EdgeHashFiller(new EdgeHashProcessor($logger), $this->fileLifecycleRepository(), new ResultHandler($logger)),
                new \App\Core\Utils\SystemMonotonicClock(),
            );
            $snapshot = $this->snapshotRepository()->getLiveFileSnapshotForScope($scope, []);
            foreach ($walked as $path) {
                self::assertSame(FileClass::FastPath, $this->classifier()->classify($path, $snapshot, $fills)->class);
            }
            self::assertCount($reads, preg_grep('/^Calculating edge hash for/', $logger->messagesAt(LogLevel::Debug)) ?: []);
        }

        $after = $this->allRows();
        self::assertSame(
            array_map(static fn(string $path): string => hash('xxh3', (string) file_get_contents($path), true), $walked),
            array_map(static fn(array $row): string => substr(RowCast::string($row['edge_hash']), 0, 8), $after),
        );
        $withoutHash = static fn(array $row): array => array_diff_key($row, ['edge_hash' => true]);
        self::assertSame(array_map($withoutHash, $before), array_map($withoutHash, $after));
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM media_file_events'));
    }

    /** @return list<array<string, mixed>> Every row, ordered by path. */
    private function allRows(): array
    {
        $result = $this->mainDatabase()->getDb()->query('SELECT * FROM media_files ORDER BY file_path');
        self::assertNotFalse($result);
        $rows = [];
        while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $rows[] = $row;
        }

        return $rows;
    }

    /** @return iterable<string, array{string}> */
    public static function linkKinds(): iterable
    {
        yield 'symlink' => ['symlink'];
        yield 'junction' => ['junction'];
    }

    private function createLink(string $kind, string $target, string $link): void
    {
        if ($kind === 'junction') {
            if (PHP_OS_FAMILY !== 'Windows') {
                self::markTestSkipped('Junctions require Windows.');
            }
            exec('cmd /c mklink /J "' . $this->native($link) . '" "' . $this->native($target) . '"', $output, $code);
            if ($code !== 0) {
                self::markTestSkipped('Cannot create a junction here.');
            }
        } elseif (!@symlink($target, $link)) {
            self::markTestSkipped('Cannot create a directory symlink here.');
        }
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
    private function storeAsScanned(string $path): void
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
            (int) filesize($path),
            null,
            (int) filemtime($path),
            $this->now,
        ));
    }

    /** The spelling the host's own APIs and its users produce. A no-op on POSIX. See the class docblock. */
    private function native(string $path): string
    {
        return str_replace('/', DIRECTORY_SEPARATOR, $path);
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
        // title_depth = 1, so 'Show' is the title folder and 'Season 02' sits below it. The
        // shape that makes a subfolder scope meaningfully narrower than the library.
        $library = new Library('lib', 'Anime', '', [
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

    private function countRows(string $sql): int
    {
        return RowCast::int($this->connection()->querySingle($sql));
    }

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
