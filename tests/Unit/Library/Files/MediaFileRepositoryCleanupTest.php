<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Files;

use App\Config\Config;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Library\Files\LiveFileSnapshotRepository;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRemovalRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\MediaIdentityPurgeRepository;
use App\Library\Identity\MediaIdentityRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Tests for the media_files cleanup methods. Soft-delete/collect/relink on
 * {@see MediaFileRepository}, ref-counted identity deletes on
 * {@see MediaIdentityPurgeRepository}, and missing-path reconcile on
 * {@see LiveFileSnapshotRepository}.
 */
final class MediaFileRepositoryCleanupTest extends TestCase
{
    use \Tests\Support\AssertsResults;
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private string $now = '2026-06-24T10:00:00Z';

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('cleanup-test');
    }

    // Identity durability (this session's core fix)

    // A scan must never delete identity rows or null media_item_id just
    // because every file for that item went missing. See docs/MEDIA_IDENTITY.md.
    // deleteOrphanedMediaTitlesInScope() (the method responsible for the
    // original bug) has been removed entirely; these tests lock in the
    // replacement behavior at the primitive markMissingLivePathsDeleted() uses.

    public function testAllFilesMissingPreservesIdentityAndMediaItemLink(): void
    {
        $filePath = $this->tempDir . '/only-copy.mkv';
        $db = $this->createDatabaseConnection();
        $this->runMigration($db);
        $fileId = $this->seedLiveFile($db, $filePath);

        $itemId = (int) $db->querySingle("SELECT media_item_id FROM media_files WHERE id = {$fileId}");
        $titleId = (int) $db->querySingle("SELECT media_title_id FROM media_items WHERE id = {$itemId}");
        self::assertGreaterThan(0, $itemId);
        self::assertGreaterThan(0, $titleId);

        $repo = $this->createLiveFileSnapshotRepository();
        $updated = self::assertSucceeded($repo->markMissingLivePathsDeleted([$filePath], $this->now));
        self::assertSame(1, $updated);

        // File is soft-deleted...
        $row = $db->querySingle("SELECT deleted_at, deleted_reason, media_item_id FROM media_files WHERE id = {$fileId}", true);
        self::assertIsArray($row);
        self::assertNotNull($row['deleted_at']);
        self::assertSame('missing', $row['deleted_reason']);

        // ...but media_item_id must be untouched, and identity rows must survive,
        // even though this was the item's ONLY file and it is now gone.
        self::assertSame($itemId, Cast::toInt($row['media_item_id']), 'media_item_id must survive a missing-file soft-delete.');
        self::assertSame(1, (int) $db->querySingle("SELECT COUNT(*) FROM media_items WHERE id = {$itemId}"), 'media_items row must survive with zero live files.');
        self::assertSame(1, (int) $db->querySingle("SELECT COUNT(*) FROM media_titles WHERE id = {$titleId}"), 'media_titles row must survive with zero live files.');
    }

    public function testMediaIdentityRepositoryNoLongerExposesScanTimeIdentityPurge(): void
    {
        // Regression guard: deleteOrphanedMediaTitlesInScope() was the method
        // that auto-purged identity on every scan reconcile. It must never be
        // reintroduced as a callable method on either identity repository.
        foreach ([MediaIdentityRepository::class, MediaIdentityPurgeRepository::class] as $repositoryClass) {
            self::assertFalse(
                method_exists($repositoryClass, 'deleteOrphanedMediaTitlesInScope'),
                'deleteOrphanedMediaTitlesInScope() must stay removed — automatic per-scan identity purge is the exact bug this session fixed.',
            );
        }
    }

    // softDeleteFilesUnderPath

    public function testSoftDeleteFilesUnderPathRefusesEmptyPath(): void
    {
        $removalRepo = $this->createMediaFileRemovalRepository();
        $result = $removalRepo->softDeleteFilesUnderPath('', $this->now, 'library_path_deleted');
        self::assertTrue($result->isFailure());
        self::assertStringContainsString('requires a non-empty path', $result->getMessage());
    }

    public function testSoftDeleteFilesUnderPathRefusesWhitespacePath(): void
    {
        $removalRepo = $this->createMediaFileRemovalRepository();
        $result = $removalRepo->softDeleteFilesUnderPath('   ', $this->now, 'library_path_deleted');
        self::assertTrue($result->isFailure());
        self::assertStringContainsString('requires a non-empty path', $result->getMessage());
    }

    public function testSoftDeleteFilesUnderPathScopesCorrectly(): void
    {
        $moviesDir = $this->tempDir . '/lib/movies';
        $tvDir = $this->tempDir . '/lib/tv';
        mkdir($moviesDir, 0777, true);
        mkdir($tvDir, 0777, true);

        $movieFile = $moviesDir . '/movie1.mkv';
        $movieFile2 = $moviesDir . '/movie2.mkv';
        $tvFile = $tvDir . '/show.mkv';

        $db = $this->createDatabaseConnection();
        $this->runMigration($db);
        $this->seedLiveFile($db, $movieFile);
        $this->seedLiveFile($db, $movieFile2);
        $this->seedLiveFile($db, $tvFile);

        $removalRepo = $this->createMediaFileRemovalRepository();
        $result = $removalRepo->softDeleteFilesUnderPath($moviesDir, $this->now, 'library_path_deleted');

        self::assertTrue($result->isSuccess());
        /** @var list<int> $ids */
        $ids = $result->getValue();
        self::assertCount(2, $ids, 'Only the two movie files should be soft-deleted.');

        // Assert movie files are deleted, tv file is not.
        $movieLive = $db->querySingle("SELECT COUNT(*) FROM media_files WHERE file_path = '{$movieFile}' AND deleted_at IS NULL");
        self::assertSame(0, (int) $movieLive);

        $movie2Live = $db->querySingle("SELECT COUNT(*) FROM media_files WHERE file_path = '{$movieFile2}' AND deleted_at IS NULL");
        self::assertSame(0, (int) $movie2Live);

        $tvLive = $db->querySingle("SELECT COUNT(*) FROM media_files WHERE file_path = '{$tvFile}' AND deleted_at IS NULL");
        self::assertSame(1, (int) $tvLive);

        // Check deleted_reason was set.
        $reason = $db->querySingle("SELECT deleted_reason FROM media_files WHERE file_path = '{$movieFile}'");
        self::assertSame('library_path_deleted', $reason);
    }

    public function testSoftDeleteFilesUnderPathLeavesKeptPathsLive(): void
    {
        $root = $this->tempDir . '/lib';
        $db = $this->createDatabaseConnection();
        $this->runMigration($db);
        $this->seedLiveFile($db, $root . '/loose.mkv');
        $this->seedLiveFile($db, $root . '/movies/movie.mkv');
        $this->seedLiveFile($db, $root . '/tv/show.mkv');
        $this->seedLiveFile($db, $root . '/movies-extra/clip.mkv');

        $ids = self::assertSucceeded($this->createMediaFileRemovalRepository()->softDeleteFilesUnderPath($root, $this->now, 'library_deleted', [$root . '/movies', $root . '/tv']));

        $live = $db->querySingle('SELECT group_concat(file_path, \'|\') FROM (SELECT file_path FROM media_files WHERE deleted_at IS NULL ORDER BY file_path)');
        self::assertSame([2, $root . '/movies/movie.mkv|' . $root . '/tv/show.mkv'], [is_array($ids) ? count($ids) : null, $live]);
    }

    public function testSoftDeleteFilesUnderPathNoOpWhenNoLiveFiles(): void
    {
        $db = $this->createDatabaseConnection();
        $this->runMigration($db);
        $removalRepo = $this->createMediaFileRemovalRepository();
        $result = $removalRepo->softDeleteFilesUnderPath('/nonexistent/path', $this->now, 'library_path_deleted');

        self::assertTrue($result->isSuccess());
        /** @var list<int> $ids */
        $ids = $result->getValue();
        self::assertSame([], $ids);
    }

    // relinkMediaFileItem

    public function testRelinkMediaFileItem(): void
    {
        $filePath = $this->tempDir . '/relink-test.mkv';
        $db = $this->createDatabaseConnection();
        $this->runMigration($db);
        $fileId = $this->seedLiveFile($db, $filePath);

        // Null the link first.
        $db->exec("UPDATE media_files SET media_item_id = NULL WHERE id = {$fileId}");

        $nullCheck = $db->querySingle("SELECT media_item_id FROM media_files WHERE id = {$fileId}");
        self::assertNull($nullCheck);

        // Create a new media_item to relink to.
        $now = $this->now;
        $db->exec("INSERT INTO media_titles (title, title_path, created_at, updated_at) VALUES ('Relink Title', '{$this->tempDir}/relink', '{$now}', '{$now}')");
        $titleId = (int) $db->lastInsertRowID();
        $db->exec("INSERT INTO media_items (media_title_id, created_at, updated_at) VALUES ({$titleId}, '{$now}', '{$now}')");
        $newItemId = (int) $db->lastInsertRowID();

        $lifecycleRepo = $this->createMediaFileLifecycleRepository();
        $result = $lifecycleRepo->relinkMediaFileItem($fileId, $newItemId);

        self::assertTrue($result->isSuccess());

        $relinked = $db->querySingle("SELECT media_item_id FROM media_files WHERE id = {$fileId}");
        self::assertSame($newItemId, (int) $relinked);
    }

    // deleteOrphanedMediaItems

    public function testDeleteOrphanedMediaItemsRefCounted(): void
    {
        $db = $this->createDatabaseConnection();
        $this->runMigration($db);

        // Seed two files sharing one media_item.
        $sharedDir = $this->tempDir . '/shared';
        mkdir($sharedDir, 0777, true);
        $file1 = $sharedDir . '/file1.mkv';
        $file2 = $sharedDir . '/file2.mkv';

        $fileId1 = $this->seedLiveFile($db, $file1);
        $fileId2 = $this->seedLiveFile($db, $file2);

        // Make them share the same media_item_id.
        $rawItemId = $db->querySingle("SELECT media_item_id FROM media_files WHERE id = {$fileId1}");
        $itemId = (int) $rawItemId;
        $db->exec("UPDATE media_files SET media_item_id = {$itemId} WHERE id = {$fileId2}");

        // Null the link on file1 only.
        $db->exec("UPDATE media_files SET media_item_id = NULL WHERE id = {$fileId1}");

        $repo = $this->createMediaIdentityPurgeRepository();

        // Candidate list includes the shared item, but file2 still references it. Should NOT delete.
        $result = $repo->deleteOrphanedMediaItems([(int) $itemId]);
        self::assertTrue($result->isSuccess());
        self::assertSame(0, $result->getValue(), 'Item should survive because file2 still references it.');

        // Now null file2's link as well.
        $db->exec("UPDATE media_files SET media_item_id = NULL WHERE id = {$fileId2}");

        $result2 = $repo->deleteOrphanedMediaItems([(int) $itemId]);
        self::assertTrue($result2->isSuccess());
        self::assertSame(1, $result2->getValue(), 'Now truly orphaned — should be deleted.');
    }

    // getDistinctMediaItemIdsForFiles

    public function testGetDistinctMediaItemIdsForFiles(): void
    {
        $db = $this->createDatabaseConnection();
        $this->runMigration($db);

        $dir = $this->tempDir . '/distinct';
        mkdir($dir, 0777, true);
        $file1 = $dir . '/a.mkv';
        $file2 = $dir . '/b.mkv';

        $id1 = $this->seedLiveFile($db, $file1);
        $id2 = $this->seedLiveFile($db, $file2);

        // Make them share the same media_item.
        $rawItemId = $db->querySingle("SELECT media_item_id FROM media_files WHERE id = {$id1}");
        $itemId = (int) $rawItemId;
        $db->exec("UPDATE media_files SET media_item_id = {$itemId} WHERE id = {$id2}");

        $removalRepo = $this->createMediaFileRemovalRepository();
        $result = $removalRepo->getDistinctMediaItemIdsForFiles([$id1, $id2]);

        self::assertTrue($result->isSuccess());
        /** @var list<int> $ids */
        $ids = $result->getValue();
        self::assertCount(1, $ids, 'Shared media_item_id should be deduplicated.');
        self::assertSame((int) $itemId, $ids[0]);
    }

    // Helpers

    private function seedLiveFile(SqliteConnection $db, string $filePath): int
    {
        $now = $this->now;
        $titlePath = dirname($filePath);

        $db->exec(
            "INSERT OR IGNORE INTO media_titles (title, title_path, created_at, updated_at)
             VALUES ('Test Title', '{$titlePath}', '{$now}', '{$now}')",
        );

        $titleResult = $db->query("SELECT id FROM media_titles WHERE title_path = '{$titlePath}'");
        self::assertNotFalse($titleResult);
        /** @var array{id: int} $titleRow */
        $titleRow = $titleResult->fetchArray(SQLITE3_ASSOC);
        self::assertIsArray($titleRow);
        $mediaTitleId = $titleRow['id'];
        $titleResult->finalize();

        $db->exec(
            "INSERT INTO media_items (media_title_id, created_at, updated_at)
             VALUES ({$mediaTitleId}, '{$now}', '{$now}')",
        );
        $mediaItemId = (int) $db->lastInsertRowID();

        $filename = basename($filePath);
        $ext = pathinfo($filename, PATHINFO_EXTENSION);

        $db->exec(
            "INSERT INTO media_files
                (media_item_id, library_id, file_path, filename, file_extension,
                 file_size, file_mtime, created_at)
             VALUES ({$mediaItemId}, NULL, '{$filePath}', '{$filename}', '{$ext}',
                     100000, 1748000000, '{$now}')",
        );

        return (int) $db->lastInsertRowID();
    }

    private function runMigration(SqliteConnection $db): void
    {
        $taskDb = self::createStub(RuntimeDatabase::class);
        $taskDb->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));

        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($db);

        $migrator = new SchemaMigrator(new \App\Core\Utils\SystemMonotonicClock(), $libraryDb, self::createStub(LoggerInterface::class), $taskDb, $cacheDb, MigrationStates::temporary(), MigrationStates::temporaryLock());
        $migrator->migrate();
    }

    private function createMediaFileLifecycleRepository(): MediaFileLifecycleRepository
    {
        $mainDatabase = $this->createMainDatabase();
        $logger = self::createStub(LoggerInterface::class);
        $runnerFactory = new SqliteRunnerFactory();

        return new MediaFileLifecycleRepository(
            $mainDatabase,
            $logger,
            $runnerFactory,
            $this->createWriteTransaction($mainDatabase, $logger, $runnerFactory),
            new MediaFileRepository($mainDatabase, $logger, $runnerFactory),
        );
    }

    private function createMediaFileRemovalRepository(): MediaFileRemovalRepository
    {
        $mainDatabase = $this->createMainDatabase();
        $logger = self::createStub(LoggerInterface::class);
        $runnerFactory = new SqliteRunnerFactory();

        return new MediaFileRemovalRepository(
            $mainDatabase,
            $logger,
            $runnerFactory,
        );
    }

    /**
     * Every commit bumps FIELD_POPULATION; a mock whose bump() always succeeds is
     * enough here (the bump behavior is pinned by MediaWriteTransactionTest).
     */
    private function createWriteTransaction(MainDatabase $db, LoggerInterface $logger, SqliteRunnerFactory $factory): MediaWriteTransaction
    {
        $cache = self::createStub(VersionedCache::class);
        $cache->method('bump')->willReturn(Result::success());
        return new MediaWriteTransaction($db, $logger, $factory);
    }

    private function createMediaIdentityPurgeRepository(): MediaIdentityPurgeRepository
    {
        return new MediaIdentityPurgeRepository(
            $this->createMainDatabase(),
            self::createStub(LoggerInterface::class),
            new SqliteRunnerFactory(),
        );
    }

    private function createLiveFileSnapshotRepository(): LiveFileSnapshotRepository
    {
        return new LiveFileSnapshotRepository(
            $this->createMainDatabase(),
            self::createStub(LoggerInterface::class),
            new SqliteRunnerFactory(),
        );
    }

    private function createDatabaseConnection(): SqliteConnection
    {
        return $this->createMainDatabase()->getDb();
    }

    private function createMainDatabase(): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);


        return new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
    }
}
