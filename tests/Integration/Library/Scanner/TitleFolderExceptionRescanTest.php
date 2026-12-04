<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Scanner;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Config\Model\MountMap;
use App\Config\Model\TitleFolderException;
use App\Config\Registry\LibraryRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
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
use App\Library\Scanner\ScanScopeNormalizer;
use App\Library\Scanner\ScanTitlePathCache;
use App\Library\ValueObjects\TitleMetadata;
use PHPUnit\Framework\TestCase;
use Tests\Support\Library\BuildsTitleMakingFileRules;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Verifies that a plain path scan, the one the path dialog's Scan This Path starts, relinks the
 * files a new title folder exception moves, as docs/LIBRARY_SCAN_CONTRACT.md "Title folder
 * exceptions" says.
 *
 * The walk is not `run_all`, and nothing about the files changes on disk. The live snapshot's
 * fast path compares the title path a file resolves to, so the files below the exception miss
 * it and relink, and every other file still takes it. Real walk, repositories, snapshot SQL and
 * classifier run over a migrated database.
 */
final class TitleFolderExceptionRescanTest extends TestCase
{
    use BuildsTitleMakingFileRules;

    use \Tests\Support\AssertsResults;
    use CreatesTemporaryDirectories;

    private string $tempDir = '';
    private string $libraryRoot = '';
    private ?MainDatabase $mainDatabase = null;

    /** @var list<TitleFolderException> The exceptions the library path holds right now. */
    private array $exceptions = [];

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('title-folder-exception-rescan') . '/rescan';
        $this->libraryRoot = $this->tempDir . '/lib/TV';
        foreach (['Kids/Bluey/Bluey S01E01.mkv', 'Kids/Peppa Pig/Peppa Pig S01E01.mkv', 'Show A/Show A S01E01.mkv'] as $relative) {
            $path = $this->libraryRoot . '/' . $relative;
            mkdir(dirname($path), 0777, true);
            file_put_contents($path, $relative);
        }

        $this->runMigration();
    }

    protected function tearDown(): void
    {
        $this->mainDatabase = null;
    }

    /** Adding `Kids` as Directly Under Folder relinks its two shows on a plain scan, and the ordinary show stays on the fast path. */
    public function testAPlainScanRelinksTheFilesANewExceptionMoves(): void
    {
        foreach ($this->walk() as $path) {
            $this->storeAsScanned($path);
        }
        self::assertSame(['TV/Kids', 'TV/Show A'], $this->titlePaths());

        $this->exceptions = [new TitleFolderException('Kids', 1)];
        $snapshot = $this->snapshotRepository()->getLiveFileSnapshotForScope(
            ScanScopeNormalizer::normalizeDirectories([], [$this->libraryRoot]),
            [],
        );
        $classifier = $this->classifier();

        $outcomes = [];
        foreach ($this->walk() as $path) {
            $classification = $classifier->classify($path, $snapshot);
            $outcomes[substr($path, strlen($this->libraryRoot) + 1)] = [
                $classification->class,
                $classification->scannedFile === null ? null : substr($classification->scannedFile->titlePath, strlen($this->libraryRoot) + 1),
            ];
        }

        self::assertSame([
            'Kids/Bluey/Bluey S01E01.mkv'         => [FileClass::Relinked, 'Kids/Bluey'],
            'Kids/Peppa Pig/Peppa Pig S01E01.mkv' => [FileClass::Relinked, 'Kids/Peppa Pig'],
            'Show A/Show A S01E01.mkv'            => [FileClass::FastPath, null],
        ], $outcomes);
    }

    /**
     * A plain walk of the library root, as a scan of one path runs it.
     *
     * @return list<string>
     */
    private function walk(): array
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getFiles')->willReturn([]);
        $runOptions->method('getDirectories')->willReturn([$this->libraryRoot]);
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

    /** Registers a walked file at the title the current layout resolves, as the pipeline does. */
    private function storeAsScanned(string $path): void
    {
        $titlePath = $this->titlePathResolver()->getTitlePath($path);
        $logger = self::createStub(LoggerInterface::class);
        $identity = new MediaIdentityRepository($this->mainDatabase(), $logger, new SqliteRunnerFactory());
        $existing = $identity->findTitleByPath($titlePath)->getValue();
        $titleId = $existing !== null
            ? RowCast::int($existing['id'])
            : self::assertSucceeded($identity->createTitle(new TitleMetadata($titlePath, basename($titlePath), null, null, null), '2026-10-29T10:00:00Z'));
        $item = $identity->findOrCreateTitleItem($titleId, 1, '2026-10-29T10:00:00Z');
        self::assertTrue($item->isSuccess(), $item->getMessage());

        self::assertSucceeded($this->fileLifecycleRepository()->insertMediaFile(
            $item->getValue(),
            $path,
            basename($path),
            'mkv',
            (int) filesize($path),
            null,
            (int) filemtime($path),
            '2026-10-29T10:00:00Z',
        ));
    }

    /** @return list<string> The stored title paths below the library's parent, in order. */
    private function titlePaths(): array
    {
        $paths = [];
        $rows = $this->mainDatabase()->getDb()->query('SELECT title_path FROM media_titles ORDER BY title_path');
        self::assertNotFalse($rows);
        while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
            $paths[] = substr(RowCast::string($row['title_path'] ?? null), strlen(dirname($this->libraryRoot)) + 1);
        }
        $rows->finalize();

        return $paths;
    }

    private function classifier(): FileChangeClassifier
    {
        $logger = self::createStub(LoggerInterface::class);

        return new FileChangeClassifier(
            $logger,
            new MediaFileRepository($this->mainDatabase(), $logger, new SqliteRunnerFactory()),
            $this->fileLifecycleRepository(),
            self::createStub(EdgeHashProcessor::class),
            new ScanTitlePathCache($this->titlePathResolver(), $logger),
            new ResultHandler($logger),
            new DirectoryNameIndex(),
            self::titleMakingFileRule(),
            self::createStub(\App\Library\Scanner\EpisodeSpanCheck::class),
        );
    }

    private function titlePathResolver(): TitlePathResolver
    {
        $config = self::createStub(Config::class);
        $config->method('getMountMap')->willReturn(new MountMap([]));

        return new TitlePathResolver($this->libraryRegistry(), new MountMapResolver($config, self::createStub(LoggerInterface::class)));
    }

    /** A TV path read directly under the path, holding the exceptions set so far. */
    private function libraryRegistry(): LibraryRegistry
    {
        $configured = [new Library('tv', 'TV', '', [
            new LibraryPath($this->libraryRoot, 'series', 1, null, false, titleFolderExceptions: $this->exceptions),
        ])];
        $registry = self::createStub(LibraryRegistry::class);
        $registry->method('getLibraries')->willReturn($configured);
        $registry->method('getLibrariesAndWorkFolders')->willReturn($configured);

        return $registry;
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
        return new LiveFileSnapshotRepository($this->mainDatabase(), self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
    }

    private function mainDatabase(): MainDatabase
    {
        if ($this->mainDatabase === null) {
            $config = self::createStub(Config::class);
            $config->method('getDbDir')->willReturn($this->tempDir);
            $this->mainDatabase = new MainDatabase(new SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
        }

        return $this->mainDatabase;
    }

    private function runMigration(): void
    {
        $taskDb = self::createStub(RuntimeDatabase::class);
        $taskDb->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));
        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        (new SchemaMigrator(
            new SystemMonotonicClock(),
            $this->mainDatabase(),
            self::createStub(LoggerInterface::class),
            $taskDb,
            $cacheDb,
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();
    }
}
