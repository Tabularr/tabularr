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
use App\Library\Libraries\LibraryRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The read the boot-time config sync sizes its removal with, run against a real database.
 *
 * Every unit test of the sync stubs this repository, so the SQL behind
 * {@see LibraryRepository::capturePathsForRemovedLibraries()} is covered nowhere else. It
 * names the library paths a config.json stops covering, and every live row under those
 * paths is soft-deleted. The sync now refuses when this read fails, which turns a query
 * that cannot prepare into an install that never applies its config, so the query runs
 * here for real.
 */
final class ConfiguredRemovalCaptureTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir = '';
    private ?MainDatabase $mainDatabase = null;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('removal-capture');
        $this->runMigration();
    }

    protected function tearDown(): void
    {
        $this->mainDatabase = null;
    }

    public function testAConfigThatStillNamesEveryPathRemovesNothing(): void
    {
        $this->insertLibrary('tv', '/media/tv');

        $result = $this->repository()->capturePathsForRemovedLibraries([$this->library('tv', ['/media/tv'])]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([], $result->getValue());
    }

    /** A path that names no folder may stand for any the database holds of its library, so none is removed. */
    public function testALibraryWithAPathThatNamesNoFolderKeepsWhatIsStored(): void
    {
        $this->insertLibrary('tv', '/media/tv');
        $this->insertPath('tv', '/media/tv-4k');
        $this->insertLibrary('movies', '/media/movies');
        $libraries = [
            new Library('tv', 'tv', '', [new LibraryPath('/media/tv', 'series', 1, null, false)], refusedPaths: [['path' => ' /']]),
            new Library('movies', 'movies', '', [], refusedPaths: [['path' => ' /']]),
        ];

        self::assertSame([], $this->repository()->capturePathsForRemovedLibraries($libraries)->getValue());
        $synced = $this->repository()->syncFromConfig($libraries);

        self::assertTrue($synced->isSuccess(), $synced->getMessage());
        self::assertSame(['library_path_deleted' => [], 'library_deleted' => []], $synced->getValue()['removed_paths']);
        self::assertSame(3, $this->mainDatabase()->getDb()->querySingle('SELECT COUNT(*) FROM library_paths WHERE deleted_at IS NULL'));
        self::assertSame(2, $this->mainDatabase()->getDb()->querySingle('SELECT COUNT(*) FROM libraries WHERE deleted_at IS NULL'));
    }

    public function testALibraryMissingFromTheConfigHasEveryPathCaptured(): void
    {
        $this->insertLibrary('tv', '/media/tv');
        $this->insertLibrary('movies', '/media/movies');

        $result = $this->repository()->capturePathsForRemovedLibraries([$this->library('tv', ['/media/tv'])]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['/media/movies'], $result->getValue());
    }

    public function testAPathDroppedFromALibraryThatStaysIsCaptured(): void
    {
        $this->insertLibrary('tv', '/media/tv');
        $this->insertPath('tv', '/media/tv-4k');

        $result = $this->repository()->capturePathsForRemovedLibraries([$this->library('tv', ['/media/tv'])]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['/media/tv-4k'], $result->getValue());
    }

    /**
     * A path another library configures now, or configures a folder above, keeps its files, so
     * it is not captured, and the bulk deletion guard does not hold a move of a large path. One
     * that only a library the config adds names is still captured, as is one no library
     * configures, so a config.json that renames every library is still held.
     */
    public function testAPathAnotherLibraryConfiguresNowIsNotCaptured(): void
    {
        $this->insertLibrary('tv', '/media/tv');
        $this->insertPath('tv', '/media/tv-4k');
        $this->insertPath('tv', '/media/archive/tv');
        $this->insertPath('tv', '/media/old');
        $this->insertLibrary('uhd', '/media/uhd');

        $result = $this->repository()->capturePathsForRemovedLibraries([
            $this->library('tv', ['/media/tv']),
            $this->library('uhd', ['/media/uhd', '/media/tv-4k', '/media/archive']),
            $this->library('fresh', ['/media/old']),
        ]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['/media/old'], $result->getValue());
    }

    /** An empty config removes everything, which is the shape the guard exists for. */
    public function testAConfigNamingNoLibraryCapturesEveryPath(): void
    {
        $this->insertLibrary('tv', '/media/tv');
        $this->insertLibrary('movies', '/media/movies');

        $result = $this->repository()->capturePathsForRemovedLibraries([]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['/media/tv', '/media/movies'], $result->getValue());
    }

    /** A soft-deleted path is already gone, so it is not captured a second time. */
    public function testASoftDeletedPathIsNotCaptured(): void
    {
        $this->insertLibrary('tv', '/media/tv');
        $this->insertPath('tv', '/media/tv-old', deleted: true);

        $result = $this->repository()->capturePathsForRemovedLibraries([$this->library('tv', ['/media/tv'])]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([], $result->getValue());
    }

    // -- Fixtures

    /** @param list<string> $paths */
    private function library(string $key, array $paths): Library
    {
        return new Library($key, ucfirst($key), '', array_map(
            static fn(string $path): LibraryPath => new LibraryPath($path, 'movie', 1, null, false),
            $paths,
        ));
    }

    private function insertLibrary(string $configKey, string $path): void
    {
        $db = $this->mainDatabase()->getDb();
        $stmt = $db->prepare(
            'INSERT INTO libraries (config_key, name) VALUES (:key, :name)',
        );
        self::assertNotFalse($stmt, 'fixture insert must prepare: ' . $db->lastErrorMsg());
        $stmt->bindValue(':key', $configKey, SQLITE3_TEXT);
        $stmt->bindValue(':name', ucfirst($configKey), SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute(), 'fixture insert must run: ' . $db->lastErrorMsg());

        $this->insertPath($configKey, $path);
    }

    private function insertPath(string $configKey, string $path, bool $deleted = false): void
    {
        $db = $this->mainDatabase()->getDb();
        $stmt = $db->prepare(
            'INSERT INTO library_paths (library_id, path, deleted_at)
             VALUES ((SELECT id FROM libraries WHERE config_key = :key), :path, :deleted)',
        );
        self::assertNotFalse($stmt, 'fixture insert must prepare: ' . $db->lastErrorMsg());
        $stmt->bindValue(':key', $configKey, SQLITE3_TEXT);
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $stmt->bindValue(':deleted', $deleted ? '2026-01-01 00:00:00' : null, $deleted ? SQLITE3_TEXT : SQLITE3_NULL);
        self::assertNotFalse($stmt->execute(), 'fixture insert must run: ' . $db->lastErrorMsg());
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
        $taskDb->method('ensureAttached')
            ->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));

        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')
            ->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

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
