<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Cleanup;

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
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\LibraryPathDeletionCleaner;
use App\Library\Cleanup\RegenerableFileDataCleaner;
use App\Library\Files\MediaFileRemovalRepository;
use App\Library\Files\MediaWriteTransaction;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Integration tests for LibraryPathDeletionCleaner.
 */
final class LibraryPathDeletionCleanerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private string $now = '2026-06-24T10:00:00Z';

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('lpdc-test');
    }


    // Test (a): Path removal soft-deletes files but KEEPS identity intact


    /**
     * Scenario:
     *  - media_title "Shared Title" with two episodes
     *  - Episode 1 (S01E01): single file under /deleted/. Path removed
     *  - Episode 2 (S01E02): single file under /live/   . Still configured
     *
     * After softDeleteFilesForRemovedPath('/deleted/', …):
     *  - /deleted/ file is soft-deleted but KEEPS its media_item_id link
     *    (removal is recoverable. Re-adding the path revives the identity)
     *  - Episode 1's media_item + media_episode + media_title all survive
     *  - Episode 2 is fully untouched
     *  - mediainfo_* + mediamanager_files for /deleted/ file are gone (regenerable)
     */
    public function testPathRemovalKeepsIdentityAndLink(): void
    {
        $deletedPath = $this->tempDir . '/deleted';
        $livePath = $this->tempDir . '/live';
        mkdir($deletedPath, 0777, true);
        mkdir($livePath, 0777, true);

        $titlePath = $this->tempDir . '/SharedTitle';
        mkdir($titlePath, 0777, true);

        $deletedFile = $deletedPath . '/S01E01.mkv';
        $liveFile = $livePath . '/S01E02.mkv';

        $db = $this->createDatabaseConnection();
        $this->runMigration($db);

        // Seed title + 2 episodes + 2 files.
        [$titleId, $ep1Id, $item1Id, $file1Id] = $this->seedEpisodeWithFile($db, $titlePath, $deletedFile, 1, 1);
        [$titleId2, $ep2Id, $item2Id, $file2Id] = $this->seedEpisodeWithFile($db, $titlePath, $liveFile, 1, 2, $titleId);
        self::assertSame($titleId, $titleId2, 'Both episodes should share the same title.');

        // Seed mediainfo_general_tracks + mediamanager_files for both files.
        $this->seedMediaInfoGeneral($db, $file1Id);
        $this->seedServarrFile($db, $file1Id, 100);
        $this->seedMediaInfoGeneral($db, $file2Id);
        $this->seedServarrFile($db, $file2Id, 200);

        // Assert pre-conditions.
        self::assertSame(1, $this->countLiveFiles($db, $deletedFile));
        self::assertSame(1, $this->countLiveFiles($db, $liveFile));
        self::assertSame(1, $this->countRows($db, 'mediainfo_general_tracks', 'media_file_id', $file1Id));
        self::assertSame(1, $this->countRows($db, 'mediamanager_files', 'media_file_id', $file1Id));

        // Run the cleaner
        $cleaner = $this->createCleaner($db);
        $result = $cleaner->softDeleteFilesForRemovedPath($deletedPath, $this->now, 'library_path_deleted');

        self::assertTrue($result->isSuccess(), 'Cleaner should succeed.');

        /** @var array{soft_deleted:int, mediainfo:int, mediamanager:int} $counts */
        $counts = $result->getValue();
        self::assertSame(1, $counts['soft_deleted'], 'One file should be soft-deleted.');
        self::assertSame(1, $counts['mediainfo'], 'One mediainfo row should be purged.');
        self::assertSame(1, $counts['mediamanager'], 'One mediamanager_files row should be purged.');

        // Post-condition assertions

        // Deleted file: soft-deleted, media_item_id PRESERVED, mediainfo/servarr gone.
        $file1Row = $db->querySingle("SELECT deleted_at, deleted_reason, media_item_id FROM media_files WHERE id = {$file1Id}", true);
        self::assertIsArray($file1Row);
        self::assertNotNull($file1Row['deleted_at'], 'Deleted file must have deleted_at.');
        self::assertSame('library_path_deleted', $file1Row['deleted_reason']);
        self::assertSame($item1Id, Cast::toInt($file1Row['media_item_id']), 'media_item_id must be preserved (identity kept for recovery).');

        self::assertSame(0, $this->countRows($db, 'mediainfo_general_tracks', 'media_file_id', $file1Id), 'mediainfo_general_tracks must be gone.');
        self::assertSame(0, $this->countRows($db, 'mediamanager_files', 'media_file_id', $file1Id), 'mediamanager_files must be gone.');

        // Episode 1 identity chain: fully preserved. Only the episode id needs a null check
        // -- the seed helper returns it as `?int` and the item id as `int`.
        self::assertNotNull($ep1Id);
        self::assertSame(1, $this->countRows($db, 'media_items', 'id', $item1Id), 'Item must survive path removal.');
        self::assertSame(1, $this->countRows($db, 'media_entries', 'id', $ep1Id), 'Episode member must survive path removal.');

        // Episode 2 + its item + title: survive.
        self::assertNotNull($ep2Id);
        self::assertSame(1, $this->countRows($db, 'media_items', 'id', $item2Id), 'Live episode item must survive.');
        self::assertSame(1, $this->countRows($db, 'media_entries', 'id', $ep2Id), 'Live episode member must survive.');
        self::assertSame(1, $this->countRows($db, 'media_titles', 'id', $titleId), 'Shared title must survive.');

        // Live file untouched.
        self::assertSame(1, $this->countLiveFiles($db, $liveFile));
        self::assertSame(1, $this->countRows($db, 'mediainfo_general_tracks', 'media_file_id', $file2Id));
        self::assertSame(1, $this->countRows($db, 'mediamanager_files', 'media_file_id', $file2Id));
    }


    // Test (b): Deleting all paths of a library keeps identity rows too


    public function testFullLibraryDeletionKeepsIdentityRows(): void
    {
        $libPath = $this->tempDir . '/library';
        mkdir($libPath, 0777, true);

        $titlePath = $this->tempDir . '/FullLibTitle';
        mkdir($titlePath, 0777, true);

        $file1 = $libPath . '/Movie1.mkv';
        $file2 = $libPath . '/Movie2.mkv';

        $db = $this->createDatabaseConnection();
        $this->runMigration($db);

        // Seed two independent files (two items, one title).
        [$titleId, $ep1Id, $item1Id, $file1Id] = $this->seedEpisodeWithFile($db, $titlePath, $file1, null, null);
        [$titleId2, $ep2Id, $item2Id, $file2Id] = $this->seedEpisodeWithFile($db, $titlePath, $file2, null, null, $titleId);
        self::assertSame($titleId, $titleId2);

        $this->seedMediaInfoGeneral($db, $file1Id);
        $this->seedServarrFile($db, $file1Id, 300);
        $this->seedMediaInfoGeneral($db, $file2Id);
        $this->seedServarrFile($db, $file2Id, 400);

        // Run the cleaner
        $cleaner = $this->createCleaner($db);
        $result = $cleaner->softDeleteFilesForRemovedPath($libPath, $this->now, 'library_deleted');

        self::assertTrue($result->isSuccess());

        /** @var array{soft_deleted:int, mediainfo:int, mediamanager:int} $counts */
        $counts = $result->getValue();
        self::assertSame(2, $counts['soft_deleted']);
        self::assertSame(2, $counts['mediainfo']);
        self::assertSame(2, $counts['mediamanager']);

        // All identity rows survive. A mis-edited library definition is recoverable.
        self::assertSame(1, $this->countRows($db, 'media_items', 'id', $item1Id));
        self::assertSame(1, $this->countRows($db, 'media_items', 'id', $item2Id));
        self::assertSame(1, $this->countRows($db, 'media_titles', 'id', $titleId));

        // Files soft-deleted with correct reason, links PRESERVED, regenerable data gone.
        foreach ([$file1Id => $item1Id, $file2Id => $item2Id] as $fid => $itemId) {
            $row = $db->querySingle("SELECT deleted_at, deleted_reason, media_item_id FROM media_files WHERE id = {$fid}", true);
            self::assertIsArray($row);
            self::assertNotNull($row['deleted_at']);
            self::assertSame('library_deleted', $row['deleted_reason']);
            self::assertSame($itemId, Cast::toInt($row['media_item_id']), 'media_item_id must be preserved.');
            self::assertSame(0, $this->countRows($db, 'mediainfo_general_tracks', 'media_file_id', $fid));
            self::assertSame(0, $this->countRows($db, 'mediamanager_files', 'media_file_id', $fid));
        }
    }


    // Helpers


    /**
     * Seeds a media_title + optional media_episode + media_item + media_file.
     *
     * @return array{int, ?int, int, int}  [titleId, episodeId|null, itemId, fileId]
     */
    private function seedEpisodeWithFile(
        SqliteConnection $db,
        string  $titlePath,
        string  $filePath,
        ?int    $season = null,
        ?int    $episodeNum = null,
        ?int    $reuseTitleId = null,
    ): array {
        if ($reuseTitleId !== null) {
            $titleId = $reuseTitleId;
        } else {
            $db->exec(
                "INSERT INTO media_titles (title, title_path, created_at, updated_at)
                 VALUES ('Test Title', '{$titlePath}', '{$this->now}', '{$this->now}')",
            );
            $titleId = (int) $db->lastInsertRowID();
        }

        $memberId = null;
        if ($season !== null && $episodeNum !== null) {
            // Find-or-create the season group (two episodes of one title share it).
            $db->exec(
                "INSERT OR IGNORE INTO media_volumes (media_title_id, number, created_at, updated_at)
                 VALUES ({$titleId}, {$season}, '{$this->now}', '{$this->now}')",
            );
            $groupResult = $db->query(
                "SELECT id FROM media_volumes WHERE media_title_id = {$titleId} AND number = {$season}",
            );
            self::assertNotFalse($groupResult);
            $groupRow = $groupResult->fetchArray(SQLITE3_ASSOC);
            self::assertIsArray($groupRow);
            $groupId = \App\Core\Utils\Cast::toInt($groupRow['id']);
            $db->exec(
                "INSERT INTO media_entries (media_volume_id, media_title_id, number, created_at, updated_at)
                 VALUES ({$groupId}, {$titleId}, {$episodeNum}, '{$this->now}', '{$this->now}')",
            );
            $memberId = (int) $db->lastInsertRowID();
        }

        // v23: media_items no longer carries media_entry_id; the item-to-entry link
        // lives in the media_entry_items junction (created below when episodic).
        $db->exec(
            "INSERT INTO media_items (media_title_id, created_at, updated_at)
             VALUES ({$titleId}, '{$this->now}', '{$this->now}')",
        );
        $itemId = (int) $db->lastInsertRowID();

        if ($memberId !== null) {
            $db->exec(
                "INSERT INTO media_entry_items
                    (media_entry_id, media_item_id, media_title_id, position, created_at)
                 VALUES ({$memberId}, {$itemId}, {$titleId}, 1, '{$this->now}')",
            );
        }

        $filename = basename($filePath);
        $ext = pathinfo($filename, PATHINFO_EXTENSION);
        $db->exec(
            "INSERT INTO media_files
                (media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
             VALUES ({$itemId}, NULL, '{$filePath}', '{$filename}', '{$ext}', 100000, 1748000000, '{$this->now}')",
        );
        $fileId = (int) $db->lastInsertRowID();

        return [$titleId, $memberId, $itemId, $fileId];
    }

    private function seedMediaInfoGeneral(SqliteConnection $db, int $mediaFileId): void
    {
        $db->exec(
            "INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, file_size, created_at, updated_at)
             VALUES ({$mediaFileId}, 1748000000, 100000, 100000, '{$this->now}', '{$this->now}')",
        );
    }

    private function seedServarrFile(SqliteConnection $db, int $mediaFileId, int $servarrFileId): void
    {
        $db->exec("INSERT OR IGNORE INTO connections (id, config_key, name, type) VALUES (1, 'sonarr-1', 'Sonarr', 'sonarr')");
        $db->exec(
            "INSERT INTO mediamanager_files (media_file_id, remote_file_id, created_at, updated_at, connection_id, service)
             VALUES ({$mediaFileId}, {$servarrFileId}, '{$this->now}', '{$this->now}', 1, 'sonarr')",
        );
    }

    private function countLiveFiles(SqliteConnection $db, string $filePath): int
    {
        $row = $db->querySingle(
            "SELECT COUNT(*) FROM media_files WHERE file_path = '{$filePath}' AND deleted_at IS NULL",
        );
        return $row !== null ? (int) $row : 0;
    }

    private function countRows(SqliteConnection $db, string $table, string $column, int $id): int
    {
        $row = $db->querySingle(
            "SELECT COUNT(*) FROM {$table} WHERE {$column} = {$id}",
        );
        return $row !== null ? (int) $row : 0;
    }

    private function createCleaner(SqliteConnection $db): LibraryPathDeletionCleaner
    {
        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($db);

        $logger = self::createStub(LoggerInterface::class);
        $runnerFactory = new SqliteRunnerFactory();
        $cache = self::createStub(VersionedCache::class);
        $cache->method('bump')->willReturn(Result::success());
        $mediaWriteTransaction = new MediaWriteTransaction($libraryDb, $logger, $runnerFactory);
        $mediaFileRemovalRepository = new MediaFileRemovalRepository($libraryDb, $logger, $runnerFactory);

        // RegenerableFileDataCleaner is mocked, but its callback performs real DB
        // deletions so the test can verify the rows are gone. The counts it returns
        // must carry every key the real cleaner returns
        // ({@see RegenerableFileDataCleaner::purgeByMediaFileIds()}): the caller reads
        // all three by name, so a stub that is one key short does not fail the test.
        // It fills the run with "Undefined array key" warnings instead.
        $regenerableCleaner = self::createStub(RegenerableFileDataCleaner::class);
        $regenerableCleaner->method('purgeByMediaFileIds')
            ->willReturnCallback(function (array $ids) use ($db): Result {
                $miCount = 0;
                $svCount = 0;
                $msCount = 0;
                foreach ($ids as $id) {
                    $intId = Cast::toInt($id);
                    foreach (['mediainfo_general_tracks', 'mediainfo_video_tracks', 'mediainfo_audio_tracks', 'mediainfo_text_tracks'] as $table) {
                        $db->exec("DELETE FROM {$table} WHERE media_file_id = {$intId}");
                        $miCount += $db->changes();
                    }
                    $db->exec("DELETE FROM mediamanager_files WHERE media_file_id = {$intId}");
                    $svCount += $db->changes();
                    $db->exec("DELETE FROM mediaserver_files WHERE media_file_id = {$intId}");
                    $msCount += $db->changes();
                }

                return Result::successWithArray([
                    'mediainfo'   => $miCount,
                    'mediamanager'     => $svCount,
                    'mediaserver' => $msCount,
                ]);
            });

        return new LibraryPathDeletionCleaner(
            $mediaFileRemovalRepository,
            $mediaWriteTransaction,
            $regenerableCleaner,
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::createStub(LoggerInterface::class),
        );
    }

    // DB infra (mirrors existing test pattern)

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
}
