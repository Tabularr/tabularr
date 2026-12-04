<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Files;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Library\Files\MediaFileRemovalRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The orphan-scope query behind "Purge Orphaned Files", run against a migrated database.
 *
 * The bug this covers hid behind stubs twice. Every unit-level caller of
 * {@see MediaFileRemovalRepository::collectOrphanedFileIds()} hands back a canned id list, so the
 * predicate that decides which ids those are was never asked anything, and the answer it
 * gives for an empty `library_paths` is the whole library. A test that stubs the
 * repository cannot see that, and a fixture that always configures a library path cannot
 * either.
 */
final class OrphanedFileScopeTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string SEED_TIME = '2026-01-01 00:00:00';

    private string $tempDir = '';

    private ?MainDatabase $mainDatabase = null;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('orphan-scope');
        $this->runMigration();
    }

    protected function tearDown(): void
    {
        $this->mainDatabase = null;
    }

    /**
     * With a library path configured, the collector answers with the rows outside it, and
     * only those.
     */
    public function testFilesOutsideEveryConfiguredPathAreCollected(): void
    {
        $libraryId = $this->seedLibrary('Movies');
        $this->seedLibraryPath($libraryId, '/media/movies');
        $inside = $this->seedFile('/media/movies/Film (2019)/Film.mkv');
        $outside = $this->seedFile('/media/old-movies/Film (2019)/Film.mkv');

        $result = $this->removalRepository()->collectOrphanedFileIds();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([$outside], $result->getValue());
        self::assertNotContains($inside, $result->getValue());
        self::assertSame('', $result->getMessage(), 'An ordinary collection explains nothing.');
    }

    /** A soft-deleted row under a configured path is history, not an orphan. */
    public function testASoftDeletedRowUnderAConfiguredPathIsNotOrphaned(): void
    {
        $libraryId = $this->seedLibrary('Movies');
        $this->seedLibraryPath($libraryId, '/media/movies');
        $fileId = $this->seedFile('/media/movies/Film (2019)/Film.mkv');
        $this->db()->exec("UPDATE media_files SET deleted_at = '" . self::SEED_TIME . "' WHERE id = {$fileId}");

        $result = $this->removalRepository()->collectOrphanedFileIds();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([], $result->getValue());
    }

    /**
     * The refusal. An empty `library_paths` is the shape a config mishap leaves behind,
     * and the subtraction that defines orphanhood turns it into the whole table.
     */
    public function testNoConfiguredPathCollectsNothingAndSaysWhy(): void
    {
        $this->seedFile('/media/movies/Film (2019)/Film.mkv');
        $this->seedFile('/media/shows/Show/S01E01.mkv');

        $result = $this->removalRepository()->collectOrphanedFileIds();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([], $result->getValue());
        self::assertSame(MediaFileRemovalRepository::NO_ORPHAN_SCOPE, $result->getMessage());
    }

    /** A soft-deleted library leaves its paths behind, and they stop counting with it. */
    public function testAPathWhoseLibraryIsSoftDeletedIsNoScopeAtAll(): void
    {
        $libraryId = $this->seedLibrary('Movies');
        $this->seedLibraryPath($libraryId, '/media/movies');
        $this->db()->exec("UPDATE libraries SET deleted_at = CURRENT_TIMESTAMP WHERE id = {$libraryId}");
        $this->seedFile('/media/movies/Film (2019)/Film.mkv');

        $result = $this->removalRepository()->collectOrphanedFileIds();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([], $result->getValue());
        self::assertSame(MediaFileRemovalRepository::NO_ORPHAN_SCOPE, $result->getMessage());
    }

    /** The number the dialog shows is the number the purge acts on. */
    public function testTheCountAgreesWithTheCollector(): void
    {
        $libraryId = $this->seedLibrary('Movies');
        $this->seedLibraryPath($libraryId, '/media/movies');
        $this->seedFile('/media/movies/Film (2019)/Film.mkv');
        $this->seedFile('/media/old-movies/A/A.mkv');
        $this->seedFile('/media/old-movies/B/B.mkv');

        $removalRepository = $this->removalRepository();

        self::assertSame(2, $removalRepository->countOrphanedFiles()->getValue());
        self::assertCount(2, $removalRepository->collectOrphanedFileIds()->getValue());
    }

    public function testTheCountRefusesWithoutAScopeToo(): void
    {
        $this->seedFile('/media/movies/Film (2019)/Film.mkv');

        $result = $this->removalRepository()->countOrphanedFiles();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(0, $result->getValue());
        self::assertSame(MediaFileRemovalRepository::NO_ORPHAN_SCOPE, $result->getMessage());
    }

    /** The health row counts live rows only, and stops at the limit it is given. */
    public function testTheLiveCountLeavesDeletedRowsOutAndStopsAtItsLimit(): void
    {
        $libraryId = $this->seedLibrary('Movies');
        $this->seedLibraryPath($libraryId, '/media/movies');
        $this->seedFile('/media/movies/Film (2019)/Film.mkv');
        $this->seedFile('/media/lectures/A/A.mkv');
        $this->seedFile('/media/lectures/B/B.mkv');
        $this->seedFile('/media/lectures/C/C.mkv');
        $deleted = $this->seedFile('/media/lectures/D/D.mkv');
        $this->db()->exec("UPDATE media_files SET deleted_at = '" . self::SEED_TIME . "' WHERE id = {$deleted}");

        $removalRepository = $this->removalRepository();

        self::assertSame(3, $removalRepository->countLiveOrphanedFiles(10)->getValue());
        self::assertSame(2, $removalRepository->countLiveOrphanedFiles(2)->getValue());
        self::assertSame(4, $removalRepository->countOrphanedFiles()->getValue());
    }

    public function testTheLiveCountIsZeroWithoutALibraryPath(): void
    {
        $this->seedFile('/media/lectures/A/A.mkv');

        $result = $this->removalRepository()->countLiveOrphanedFiles(10);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(0, $result->getValue());
    }

    /**
     * The rows of a title that a library claims are counted apart from its orphans, live and
     * deleted separately, and a title the list does not name is not counted.
     */
    public function testClaimedFilesOfTheGivenTitlesAreCountedLiveAndDeletedApart(): void
    {
        $libraryId = $this->seedLibrary('Movies');
        $this->seedLibraryPath($libraryId, '/media/movies');
        $titleId = $this->seedTitle('');
        $this->seedFileOnTitle($titleId, '/media/lectures/A/A.mkv');
        $this->seedFileOnTitle($titleId, '/media/movies/Film (2019)/Film.mkv');
        $this->seedFileOnTitle($titleId, '/media/movies/Film (2019)/Film.en.srt');
        $deleted = $this->seedFileOnTitle($titleId, '/media/movies/Film (2019)/Old.mkv');
        $this->db()->exec("UPDATE media_files SET deleted_at = '" . self::SEED_TIME . "' WHERE id = {$deleted}");
        $this->seedFile('/media/movies/Other (2020)/Other.mkv');

        $result = $this->removalRepository()->countClaimedFilesForTitles([$titleId]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['live' => 2, 'deleted' => 1], $result->getValue());
        self::assertSame(['live' => 0, 'deleted' => 0], $this->removalRepository()->countClaimedFilesForTitles([])->getValue());
    }

    // -- Fixtures

    private function seedTitle(string $titlePath): int
    {
        $db = $this->db();
        $stmt = $db->prepare(
            'INSERT INTO media_titles (title, title_path, created_at, updated_at)
             VALUES (:title, :title_path, :now, :now)',
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':title', 'Title', SQLITE3_TEXT);
        $stmt->bindValue(':title_path', $titlePath, SQLITE3_TEXT);
        $stmt->bindValue(':now', self::SEED_TIME, SQLITE3_TEXT);
        $stmt->execute();

        return (int) $db->lastInsertRowID();
    }

    /** A media_files row on its own item of the given title. */
    private function seedFileOnTitle(int $titleId, string $filePath): int
    {
        $db = $this->db();
        $db->exec(
            "INSERT INTO media_items (media_title_id, created_at, updated_at)
             VALUES ({$titleId}, '" . self::SEED_TIME . "', '" . self::SEED_TIME . "')",
        );
        $itemId = (int) $db->lastInsertRowID();

        $fileStmt = $db->prepare(
            'INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
             VALUES (:item, :path, :name, :ext, 1000, 1748000000, :now)',
        );
        self::assertNotFalse($fileStmt);
        $fileStmt->bindValue(':item', $itemId, SQLITE3_INTEGER);
        $fileStmt->bindValue(':path', $filePath, SQLITE3_TEXT);
        $fileStmt->bindValue(':name', basename($filePath), SQLITE3_TEXT);
        $fileStmt->bindValue(':ext', pathinfo($filePath, PATHINFO_EXTENSION), SQLITE3_TEXT);
        $fileStmt->bindValue(':now', self::SEED_TIME, SQLITE3_TEXT);
        $fileStmt->execute();

        return (int) $db->lastInsertRowID();
    }

    private function removalRepository(): MediaFileRemovalRepository
    {
        $mainDatabase = $this->mainDatabase();
        $logger = self::createStub(LoggerInterface::class);
        $runnerFactory = new SqliteRunnerFactory();

        return new MediaFileRemovalRepository(
            $mainDatabase,
            $logger,
            $runnerFactory,
        );
    }

    private function seedLibrary(string $name): int
    {
        $db = $this->db();
        $stmt = $db->prepare('INSERT INTO libraries (name) VALUES (:name)');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':name', $name, SQLITE3_TEXT);
        $stmt->execute();

        return (int) $db->lastInsertRowID();
    }

    private function seedLibraryPath(int $libraryId, string $path): void
    {
        $stmt = $this->db()->prepare('INSERT INTO library_paths (library_id, path) VALUES (:library_id, :path)');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':library_id', $libraryId, SQLITE3_INTEGER);
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $stmt->execute();
    }

    /** A media_files row and the identity rows its foreign keys need. */
    private function seedFile(string $filePath): int
    {
        $db = $this->db();

        $titleStmt = $db->prepare(
            'INSERT INTO media_titles (title, title_path, created_at, updated_at)
             VALUES (:title, :title_path, :now, :now)',
        );
        self::assertNotFalse($titleStmt);
        $titleStmt->bindValue(':title', 'Title', SQLITE3_TEXT);
        $titleStmt->bindValue(':title_path', dirname($filePath), SQLITE3_TEXT);
        $titleStmt->bindValue(':now', self::SEED_TIME, SQLITE3_TEXT);
        $titleStmt->execute();
        $titleId = (int) $db->lastInsertRowID();

        $db->exec(
            "INSERT INTO media_items (media_title_id, created_at, updated_at)
             VALUES ({$titleId}, '" . self::SEED_TIME . "', '" . self::SEED_TIME . "')",
        );
        $itemId = (int) $db->lastInsertRowID();

        $fileStmt = $db->prepare(
            'INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
             VALUES (:item, :path, :name, :ext, 1000, 1748000000, :now)',
        );
        self::assertNotFalse($fileStmt);
        $fileStmt->bindValue(':item', $itemId, SQLITE3_INTEGER);
        $fileStmt->bindValue(':path', $filePath, SQLITE3_TEXT);
        $fileStmt->bindValue(':name', basename($filePath), SQLITE3_TEXT);
        $fileStmt->bindValue(':ext', pathinfo($filePath, PATHINFO_EXTENSION), SQLITE3_TEXT);
        $fileStmt->bindValue(':now', self::SEED_TIME, SQLITE3_TEXT);
        $fileStmt->execute();

        return (int) $db->lastInsertRowID();
    }

    private function db(): SqliteConnection
    {
        return $this->mainDatabase()->getDb();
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
