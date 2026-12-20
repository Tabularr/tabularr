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
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\Library\Files\LiveFileSnapshotRepository;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\FilePlace;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\ScanScopeResolver;
use App\Library\ValueObjects\TitleMetadata;
use PHPUnit\Framework\TestCase;
use SQLite3;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Scanning a folder that has been deleted, end to end over a real database.
 *
 * The change it fences is one line of classification. A scope directory that is not on disk
 * stays in the scope when the library path owning it is on disk, and every unit test of that
 * line asserts the classification itself. None of them can answer the question that decides
 * whether the feature does anything: do the rows under that folder come back from the database
 * when the scan asks for them?
 *
 * They cannot, because the failure mode is not a wrong branch. It is a right branch carrying a
 * string spelled the way the caller typed it rather than the way the rows are stored.
 * `PathNormalizer::prefixRange()` is case-sensitive by construction, so a scope entry one case
 * or one separator away from its rows produces an empty snapshot, and an empty snapshot is
 * indistinguishable from a folder that never held anything. There is no error, no warning, a
 * clean success, and the deletion is not reconciled. Only real SQL against real stored rows can
 * tell those apart, which is why this lives here rather than beside the resolver.
 *
 * The composition under test is the one a run performs. The folder is deleted from disk.
 * ScanScopeResolver classifies it, over real config, a real library registry and real disk. The
 * snapshot is built from that scope, through the real scoped SQL. The rows it produced are the
 * ones the reconcile phase marks missing.
 *
 * Then comes the half that makes it safe to do at all. Putting the folder back returns the scope
 * to an ordinary available directory, with the identity the soft-delete never touched still
 * sitting there to be restored onto.
 *
 * The per-path `file_exists()` confirmation that stands between the snapshot and the soft-delete
 * ({@see \App\Library\Scanner\ScannedFilePipeline::finalizeMissingFiles()}) is not stubbed
 * away. The files really are gone from a real temp tree, so the same answer it gives in
 * production is the one the assertions below rely on.
 */
final class DeletedFolderReconcileTest extends TestCase
{
    use \Tests\Support\AssertsResults;
    use CreatesTemporaryDirectories;

    private string $tempDir = '';
    private string $libraryRoot = '';
    private string $titleFolder = '';
    private ?MainDatabase $mainDatabase = null;
    private string $now = '2026-08-24T10:00:00Z';

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('deleted-folder') . '/deleted-folder';
        $this->libraryRoot = $this->tempDir . '/lib/Series';
        $this->titleFolder = $this->libraryRoot . '/Second Time is a Charm (2019)';

        mkdir($this->titleFolder . '/Season 01', 0777, true);
        file_put_contents($this->titleFolder . '/Season 01/ep1.mkv', 'first');
        file_put_contents($this->titleFolder . '/Season 01/ep2.mkv', 'second');
        // A sibling title that is NOT deleted. Reconciling one folder must not reach it.
        // a scope range that is one byte too wide takes the whole library with it.
        mkdir($this->libraryRoot . '/Still Here (2022)', 0777, true);
        file_put_contents($this->libraryRoot . '/Still Here (2022)/ep1.mkv', 'untouched');

        $this->runMigration();
    }

    protected function tearDown(): void
    {
        $this->mainDatabase = null;
    }

    /**
     * The whole point, in one run: delete the folder, scope a scan to it, and the files
     * indexed under it are the ones, and the only ones, the reconcile phase gets handed.
     */
    public function testDeletingAFolderReconcilesExactlyTheFilesIndexedUnderIt(): void
    {
        $deletedFiles = [
            $this->titleFolder . '/Season 01/ep1.mkv',
            $this->titleFolder . '/Season 01/ep2.mkv',
        ];
        $survivor = $this->libraryRoot . '/Still Here (2022)/ep1.mkv';
        foreach ([...$deletedFiles, $survivor] as $path) {
            $this->storeAsScanned($path);
        }
        self::assertCount(3, $this->livePaths());

        $this->deleteDirectory($this->titleFolder);

        // The pre-flight, over the real disk it is asking about.
        $scope = $this->resolver([$this->titleFolder])->resolve();
        self::assertSame([$this->titleFolder], $scope->vanishedDirectories);
        self::assertFalse(
            $scope->isFullyUnavailable(),
            'this used to end the run as "Nothing to scan — none of these paths could be opened"',
        );

        // The snapshot the reconcile phase compares the walk against. The walk produces
        // nothing under a folder that is gone, so every path here is one it will report
        // missing, and an empty snapshot would mean the deletion did nothing at all.
        $snapshot = $this->snapshotRepository()->getLiveFileSnapshotForScope($scope->directories, $scope->files);
        $missing = array_keys($snapshot->pathToIdMap());
        sort($missing);

        self::assertSame($deletedFiles, $missing);

        // And the step that acts on it, unstubbed: the files really are gone, so the
        // confirmation filter keeps all of them.
        $confirmed = array_values(array_filter($missing, static fn(string $p): bool => !file_exists($p)));
        self::assertSame($deletedFiles, $confirmed);

        $marked = self::assertSucceeded($this->snapshotRepository()->markMissingLivePathsDeleted($confirmed, $this->now));

        self::assertSame(2, $marked);
        self::assertSame([$survivor], $this->livePaths(), 'the sibling title must not be touched');
    }

    /**
     * What makes the deletion safe to act on at all: it is a SOFT delete. The rows keep
     * their ids and their `media_items` link, so nothing that referred to them dangles and
     * the history survives, which is exactly the promise the closing sentence makes to
     * the user ({@see \App\Library\Scanner\ScanOutcomeSentence}).
     */
    public function testTheReconcileIsASoftDeleteThatKeepsIdentity(): void
    {
        $file = $this->titleFolder . '/Season 01/ep1.mkv';
        $this->storeAsScanned($file);
        $idBefore = $this->fileIdOf($file);

        $this->deleteDirectory($this->titleFolder);
        $scope = $this->resolver([$this->titleFolder])->resolve();
        // Asserted before the soft-delete, not inferred from it: a scope that fell through
        // to fully-unavailable would leave `directories` empty, and an empty scope is an
        // UNSCOPED snapshot. Every live row in the library, which would satisfy the
        // assertions below for entirely the wrong reason.
        self::assertSame([$this->titleFolder], $scope->vanishedDirectories);
        $snapshot = $this->snapshotRepository()->getLiveFileSnapshotForScope($scope->directories, $scope->files);
        self::assertSucceeded($this->snapshotRepository()->markMissingLivePathsDeleted(array_keys($snapshot->pathToIdMap()), $this->now));

        self::assertSame($idBefore, $this->fileIdOf($file), 'the row is still there, and still itself');
        self::assertSame(1, $this->countRows(
            "SELECT COUNT(*) FROM media_files WHERE file_path = '" . SQLite3::escapeString($file) . "'"
                . ' AND deleted_at IS NOT NULL AND media_item_id IS NOT NULL',
        ));
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM media_titles'), 'identity is never swept by a scan');
    }

    /**
     * The other half of "recoverable": a folder restored to disk stops being a deletion.
     * The scope goes back to being an ordinary available directory, so the next scan walks
     * it normally and the rows it left behind are there to be restored onto rather than
     * inserted a second time.
     */
    public function testRestoringTheFolderMakesItAnOrdinaryScopeAgain(): void
    {
        $file = $this->titleFolder . '/Season 01/ep1.mkv';
        $this->storeAsScanned($file);

        $this->deleteDirectory($this->titleFolder);
        $gone = $this->resolver([$this->titleFolder])->resolve();
        self::assertSame([$this->titleFolder], $gone->vanishedDirectories);

        mkdir($this->titleFolder . '/Season 01', 0777, true);
        file_put_contents($file, 'first');

        $back = $this->resolver([$this->titleFolder])->resolve();

        self::assertSame([], $back->vanishedDirectories);
        self::assertSame([$this->titleFolder], $back->directories);
        self::assertSame([], array_column($back->unavailableDirectories, 'path'));
        // The row the deletion would have soft-deleted is still addressable at the same
        // path, which is what a restore relinks onto instead of minting a new one.
        self::assertSame(
            [$file],
            array_keys($this->snapshotRepository()
                ->getLiveFileSnapshotForScope($back->directories, $back->files)
                ->pathToIdMap()),
        );
    }

    /**
     * A title folder left empty on disk, as a right drag's Move here leaves it, reconciles its
     * rows like a deleted one. The real ledger says files are indexed under it, and the library
     * root beside it still holds a title, so the empty-root refusal does not apply.
     */
    public function testEmptyingAFolderReconcilesTheFilesIndexedUnderIt(): void
    {
        $moved = [
            $this->titleFolder . '/Season 01/ep1.mkv',
            $this->titleFolder . '/Season 01/ep2.mkv',
        ];
        $survivor = $this->libraryRoot . '/Still Here (2022)/ep1.mkv';
        foreach ([...$moved, $survivor] as $path) {
            $this->storeAsScanned($path);
        }

        $this->deleteDirectory($this->titleFolder);
        mkdir($this->titleFolder);

        $scope = $this->resolver([$this->titleFolder])->resolve();
        self::assertSame([$this->titleFolder], $scope->directories, 'this used to end the run as "The folder is there but empty"');
        self::assertSame([], array_column($scope->unavailableDirectories, 'path'));

        $snapshot = $this->snapshotRepository()->getLiveFileSnapshotForScope($scope->directories, $scope->files);
        $missing = array_keys($snapshot->pathToIdMap());
        sort($missing);
        self::assertSame($moved, $missing);

        self::assertSame(2, self::assertSucceeded($this->snapshotRepository()->markMissingLivePathsDeleted($missing, $this->now)));
        self::assertSame([$survivor], $this->livePaths(), 'the sibling title must not be touched');
    }

    /**
     * ️ The dead mount, over a real filesystem rather than a mocked `is_dir()`. With the
     * library path itself gone there is nothing to vouch for the storage, so the old
     * refusal stands and the rows are left exactly where they are. The behavior that
     * stops an unplugged drive emptying a library.
     */
    public function testAMissingLibraryPathStillRefusesToReconcileAnything(): void
    {
        $file = $this->titleFolder . '/Season 01/ep1.mkv';
        $this->storeAsScanned($file);

        $this->deleteDirectory($this->libraryRoot);

        $scope = $this->resolver([$this->titleFolder])->resolve();

        self::assertSame([], $scope->vanishedDirectories);
        self::assertSame([$this->titleFolder], array_column($scope->unavailableDirectories, 'path'));
        self::assertTrue($scope->isFullyUnavailable(), 'the run must fail rather than reconcile a dead mount');
        self::assertSame([$file], $this->livePaths());
    }

    // Wiring

    /** @param list<string> $directories */
    private function resolver(array $directories): ScanScopeResolver
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDirectories')->willReturn($directories);
        $runOptions->method('getFiles')->willReturn([]);
        $runOptions->method('isRunAll')->willReturn(false);

        // The real repository: this suite drives a real database, and the empty-root
        // rule's ledger half must answer from the same rows the reconcile reads.
        return new ScanScopeResolver(
            $runOptions,
            $this->libraryRegistry(),
            self::createStub(LoggerInterface::class),
            $this->fileScopeRepository(),
            \Tests\Support\Files\InMemoryMountPointRecord::noShares($this->fileScopeRepository()),
        );
    }

    /**
     * Register a walked file the way the pipeline does. A title at the configured depth,
     * an item under it, and the row through the real repository, so the write boundary's
     * normalization is part of what is under test rather than something the seed skips.
     */
    private function storeAsScanned(string $path): void
    {
        $titlePath = $this->titlePathResolver()->getTitlePath($path);
        self::assertNotSame('', $titlePath, 'the library must own the seeded path: ' . $path);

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
        $itemResult = $identity->lineOf(FilePlace::unidentified($titleId), $this->now);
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

    private function libraryRegistry(): LibraryRegistry
    {
        // title_depth = 1, so the title folder is the level a deletion arrives at and
        // 'Season 01' sits below it. The shape a watcher event actually produces.
        $library = new Library('lib', 'Series', '', [
            new LibraryPath($this->libraryRoot, 'series', 1, null, false),
        ]);

        $registry = self::createStub(LibraryRegistry::class);
        $configured = [$library];
        $registry->method('getLibraries')->willReturn($configured);
        $registry->method('getLibrariesAndWorkFolders')->willReturn($configured);

        return $registry;
    }

    private function titlePathResolver(): TitlePathResolver
    {
        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $config->method('getMountMap')->willReturn(new MountMap([]));

        return new TitlePathResolver(
            $this->libraryRegistry(),
            new MountMapResolver($config, self::createStub(LoggerInterface::class)),
        );
    }

    private function fileScopeRepository(): MediaFileScopeRepository
    {
        $db = $this->mainDatabase();
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();

        return new MediaFileScopeRepository($db, $logger, $factory);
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
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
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

    private function fileIdOf(string $path): int
    {
        return $this->countRows(
            "SELECT id FROM media_files WHERE file_path = '" . SQLite3::escapeString($path) . "'",
        );
    }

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

    private function deleteDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $items = scandir($path);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $current = $path . '/' . $item;
            if (is_dir($current)) {
                $this->deleteDirectory($current);
                continue;
            }

            @chmod($current, 0777);
            @unlink($current);
        }

        @rmdir($path);
    }
}
