<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Libraries;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryFirstScans;
use App\Library\Libraries\LibraryRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A library path that is removed and added again keeps the start of its first scan while its
 * files are still recorded, so it does not wait for Start First Scan again. A path whose
 * scanned data was purged has no start and no files, so it waits as a new path does. The same
 * holds for a new library at the folder of a removed one. See docs/LIBRARY_SCAN_CONTRACT.md
 * "First scan".
 */
final class LibraryPathReaddedFirstScanTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir = '';
    private ?MainDatabase $mainDatabase = null;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('readded-first-scan');
        $this->runMigration();
    }

    protected function tearDown(): void
    {
        $this->mainDatabase = null;
    }

    public function testAPathRemovedAndAddedAgainToItsLibraryKeepsItsStart(): void
    {
        $this->sync([$this->library('movies', ['/media/Movies', '/media/Films'])]);
        $this->startedByAScan('/media/Movies');
        $this->sync([$this->library('movies', ['/media/Films'])]);

        $this->sync([$this->library('movies', ['/media/Movies', '/media/Films'])]);

        self::assertSame(['/media/Films'], $this->notStartedPaths());
    }

    public function testANewLibraryAtTheFolderOfARemovedOneKeepsItsStartWhileItsFilesAreRecorded(): void
    {
        $this->sync([$this->library('movies', ['/media/Movies'])]);
        $this->startedByAScan('/media/Movies');
        $this->sync([]);

        $this->sync([$this->library('films', ['/media/Movies'])]);

        self::assertSame([], $this->notStartedPaths());
    }

    /**
     * A new library at a folder inside a removed library's folder, whose files are still
     * recorded, keeps the removed path's start too, because the removed library's first scan read
     * that folder. A new library at a folder inside it that holds no recorded file waits, and so
     * does one at a folder that only starts with the removed folder's name.
     */
    public function testANewLibraryInsideTheFolderOfARemovedOneKeepsItsStartWhileItsFilesAreRecorded(): void
    {
        $this->sync([$this->library('videos', ['/media/Videos'])]);
        $this->startedByAScan('/media/Videos', '/media/Videos/Movies/Film (2020)/film.mkv');
        $this->sync([]);

        $this->sync([
            $this->library('movies', ['/media/Videos/Movies']),
            $this->library('shows', ['/media/Videos/Shows']),
            $this->library('more', ['/media/Videos More']),
        ]);

        self::assertSame(['/media/Videos More', '/media/Videos/Shows'], $this->notStartedPaths());
    }

    public function testAPathWhoseScannedDataWasPurgedWaitsWhenItIsAddedAgain(): void
    {
        $this->sync([$this->library('movies', ['/media/Movies'])]);
        $this->startedByAScan('/media/Movies');
        self::assertTrue($this->firstScans()->forgetLibrary($this->libraryId('movies'))->isSuccess());
        $this->db()->exec('DELETE FROM media_files');
        $this->sync([]);

        $this->sync([$this->library('movies', ['/media/Movies'])]);
        self::assertSame(['/media/Movies'], $this->notStartedPaths(), 'The same library waits again.');

        $this->sync([]);
        $this->sync([$this->library('films', ['/media/Movies'])]);
        self::assertSame(['/media/Movies'], $this->notStartedPaths(), 'A new library at the folder waits too.');
    }

    public function testANewLibraryAtAFolderWhoseRemovedFilesArePurgedWaits(): void
    {
        $this->sync([$this->library('movies', ['/media/Movies'])]);
        $this->startedByAScan('/media/Movies');
        $this->sync([]);
        $this->db()->exec('DELETE FROM media_files');

        $this->sync([$this->library('films', ['/media/Movies'])]);

        self::assertSame(['/media/Movies'], $this->notStartedPaths());
    }

    /** What a library scan leaves on a path whose file it indexed: the file row and the start. */
    private function startedByAScan(string $path, ?string $file = null): void
    {
        $file ??= $path . '/Film (2020)/film.mkv';
        $id = $this->db()->querySingle("SELECT id FROM library_paths WHERE deleted_at IS NULL AND path = '" . $path . "'");
        self::assertIsInt($id);
        self::assertSame(1, $this->firstScans()->recordStarted($id)->getValue());
        self::assertTrue($this->db()->exec(
            "INSERT INTO media_files (file_path, filename, file_extension, file_size, file_mtime, created_at)
             VALUES ('" . $file . "', 'film.mkv', 'mkv', 1, 1, CURRENT_TIMESTAMP)",
        ));
    }

    /** @return list<string> */
    private function notStartedPaths(): array
    {
        $paths = $this->firstScans()->notStartedPaths();
        self::assertTrue($paths->isSuccess(), $paths->getMessage());

        return array_column($paths->getValue(), 'path');
    }

    /** @param list<Library> $libraries */
    private function sync(array $libraries): void
    {
        $synced = $this->repository()->syncFromConfig($libraries);
        self::assertTrue($synced->isSuccess(), $synced->getMessage());
    }

    private function libraryId(string $key): int
    {
        $id = $this->db()->querySingle("SELECT id FROM libraries WHERE config_key = '" . $key . "'");
        self::assertIsInt($id);

        return $id;
    }

    /** @param list<string> $paths */
    private function library(string $key, array $paths): Library
    {
        return new Library($key, ucfirst($key), '', array_map(
            static fn(string $path): LibraryPath => new LibraryPath($path, 'movie', 1, null, false),
            $paths,
        ));
    }

    private function firstScans(): LibraryFirstScans
    {
        return new LibraryFirstScans($this->mainDatabase(), new SqliteRunnerFactory(), self::createStub(LoggerInterface::class), ProbeGuardFactory::probesEverything());
    }

    private function repository(): LibraryRepository
    {
        $cache = self::createStub(VersionedCache::class);
        $cache->method('bump')->willReturn(Result::success('', LogLevel::Debug));

        return new LibraryRepository(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->mainDatabase(),
            new SqliteRunnerFactory(),
            self::createStub(LoggerInterface::class),
            $cache,
            self::createStub(ResultHandler::class),
        );
    }

    private function db(): \App\Core\Database\SqliteConnection
    {
        return $this->mainDatabase()->getDb();
    }

    private function mainDatabase(): MainDatabase
    {
        if ($this->mainDatabase !== null) {
            return $this->mainDatabase;
        }
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(self::createStub(RunOptions::class));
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
}
