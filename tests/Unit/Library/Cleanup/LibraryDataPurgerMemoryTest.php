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
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Cleanup\BulkDeletionGuard;
use App\Library\Cleanup\LibraryDataPurger;
use App\Library\Cleanup\PurgeWorkTables;
use App\Library\Cleanup\RegenerableFileDataCleaner;
use App\Library\Cleanup\SearchIndexCompactor;
use App\Library\Cleanup\TaskFileHistoryPurge;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Files\MediaFileEventRepository;
use App\Library\Files\MediaFileRemovalRepository;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\MediaIdentityPurgeRepository;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\PeopleRepository;
use App\Library\Libraries\LibraryFirstScans;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\History\MediaInfoSnapshotRepository;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaServer\Repositories\MediaServerFileRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\MigrationStates;
use Tests\Support\RuntimeAttachment;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The purge of a library takes no more memory for a larger library.
 *
 * The purge of the Music library on a copy of a real database, 317,117 files, peaked at
 * 185 MB in a web worker that has 256 MB, because every id of the scope passed through PHP
 * several times over. It now runs from TEMP tables a batch at a time, so the memory it takes
 * is one batch's. Each library here holds titles of ten episodes, as a series library does.
 */
final class LibraryDataPurgerMemoryTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private const string NOW = '2026-12-06 00:00:00';

    /**
     * Batches smaller than both libraries, so each purge holds one full batch at its peak and
     * any difference between the two is memory that grows with the number of files.
     */
    private const int FILE_BATCH = 500;

    /** The title batch, smaller than both libraries for the same reason. */
    private const int TITLE_BATCH = 50;

    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('ldp-memory');
    }

    public function testAPurgeTakesNoMoreMemoryForMoreFiles(): void
    {
        $db = $this->migratedDatabase();
        $small = $this->seedLibrary($db, 1, 'Small', 100, 0, 0);
        $large = $this->seedLibrary($db, 2, 'Large', 3_000, 10_000, 100_000);
        $purger = $this->purger($db);

        $growth = [];
        foreach (['small' => $small, 'large' => $large] as $name => $libraryId) {
            gc_collect_cycles();
            memory_reset_peak_usage();
            $before = memory_get_usage();
            $counts = self::assertSucceeded($purger->purgeByLibrary($libraryId));
            $growth[$name] = memory_get_peak_usage() - $before;
            self::assertSame(
                $name === 'small' ? [1_000, 100] : [30_000, 3_000],
                [$counts['files_deleted'], $counts['titles_deleted']],
                'The ' . $name . ' library was not purged whole.',
            );
        }

        self::assertSame(0, (int) $db->querySingle('SELECT COUNT(*) FROM media_files'));
        self::assertLessThan(
            1_048_576,
            $growth['large'] - $growth['small'],
            sprintf('The purge of 30,000 files took %d bytes more than the purge of 1,000.', $growth['large'] - $growth['small']),
        );
    }

    /**
     * A library at `$root` of `$titles` titles of ten episodes each, one file each, whose ids
     * start after `$titleBase` and `$fileBase`.
     */
    private function seedLibrary(SqliteConnection $db, int $libraryId, string $name, int $titles, int $titleBase, int $fileBase): int
    {
        $root = $this->tempDir . '/' . $name;
        $files = $titles * 10;
        $now = self::NOW;
        $title = "{$titleBase} + ((i - 1) / 10) + 1";
        $statements = [
            "INSERT INTO libraries (id, name) VALUES ({$libraryId}, '{$name}')",
            "INSERT INTO library_paths (library_id, path) VALUES ({$libraryId}, '{$root}')",
            "WITH RECURSIVE t(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM t WHERE i < {$titles})
             INSERT INTO media_titles (id, title, title_path, created_at, updated_at)
             SELECT {$titleBase} + i, 'Title ' || i, '{$root}/Title ' || i, '{$now}', '{$now}' FROM t",
            "WITH RECURSIVE t(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM t WHERE i < {$titles})
             INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at)
             SELECT {$titleBase} + i, {$titleBase} + i, 1, '{$now}', '{$now}' FROM t",
            "WITH RECURSIVE f(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM f WHERE i < {$files})
             INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at)
             SELECT {$fileBase} + i, {$title}, {$title}, ((i - 1) % 10) + 1, '{$now}', '{$now}' FROM f",
            "WITH RECURSIVE f(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM f WHERE i < {$files})
             INSERT INTO media_items (id, media_title_id, created_at, updated_at)
             SELECT {$fileBase} + i, {$title}, '{$now}', '{$now}' FROM f",
            "WITH RECURSIVE f(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM f WHERE i < {$files})
             INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at)
             SELECT {$fileBase} + i, {$fileBase} + i, {$title}, 1, '{$now}' FROM f",
            "WITH RECURSIVE f(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM f WHERE i < {$files})
             INSERT INTO media_files (id, media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
             SELECT {$fileBase} + i, {$fileBase} + i, {$libraryId}, '{$root}/Title ' || (((i - 1) / 10) + 1) || '/E' || i || '.mkv',
                    'E' || i || '.mkv', 'mkv', 1000, 1748000000, '{$now}' FROM f",
        ];
        foreach ($statements as $sql) {
            self::assertTrue($db->exec($sql), $db->lastErrorMsg());
        }

        return $libraryId;
    }

    private function purger(SqliteConnection $db): LibraryDataPurger
    {
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($db);
        $logger = self::createStub(LoggerInterface::class);
        $runners = new SqliteRunnerFactory();
        $resultHandler = new ResultHandler($logger);
        $cache = self::createStub(VersionedCache::class);
        $cache->method('bump')->willReturn(Result::success());
        $taskFileHistory = self::createStub(TaskFileHistoryPurge::class);
        $taskFileHistory->method('deleteLastRunByMediaFileIds')->willReturn(Result::successWithInt(0));
        $taskFileHistory->method('deleteJobFilesByMediaFileIds')->willReturn(Result::successWithInt(0));
        $guardConfig = self::createStub(Config::class);
        $guardConfig->method('settingInt')->willReturn(50);

        return new LibraryDataPurger(
            new MediaFileScopeRepository($mainDatabase, $logger, $runners),
            new MediaFileRemovalRepository($mainDatabase, $logger, $runners),
            new MediaIdentityPurgeRepository($mainDatabase, $logger, $runners),
            new PeopleRepository($mainDatabase, $runners, $logger),
            new MediaWriteTransaction($mainDatabase, $logger, $runners),
            new RegenerableFileDataCleaner(
                new MediaInfoRepository($mainDatabase, $logger, $resultHandler, $runners, self::createStub(ScanExclusionPolicyFactory::class)),
                new MediaManagerSatelliteRepository($mainDatabase, $logger, $runners, $cache, new MediaIdentityRepository($mainDatabase, $logger, $runners), resultHandler: $resultHandler),
                new MediaServerFileRepository($mainDatabase, $runners, $logger),
                $resultHandler,
                $logger,
            ),
            new MediaFileEventRepository($mainDatabase, $runners, $logger),
            $taskFileHistory,
            new MediaInfoSnapshotRepository($mainDatabase, $runners, $logger),
            new SearchIndexCompactor($mainDatabase, $runners, $resultHandler, $logger),
            new BulkDeletionGuard($guardConfig),
            new LibraryFirstScans($mainDatabase, $runners, $logger, ProbeGuardFactory::probesEverything()),
            $resultHandler,
            $logger,
            new PurgeWorkTables($mainDatabase, $runners, $logger),
            fileBatch: self::FILE_BATCH,
            titleBatch: self::TITLE_BATCH,
        );
    }

    private function migratedDatabase(): SqliteConnection
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);
        $db = (new MainDatabase(new SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class)))->getDb();

        $runtime = self::createStub(RuntimeDatabase::class);
        $runtime->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));
        $cacheSchema = self::createStub(CacheSchema::class);
        $cacheSchema->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($db);
        (new SchemaMigrator(new SystemMonotonicClock(), $mainDatabase, self::createStub(LoggerInterface::class), $runtime, $cacheSchema, MigrationStates::temporary(), MigrationStates::temporaryLock()))->migrate();
        // A purge deletes the title's tag history from the runtime database, which the stub does not attach.
        RuntimeAttachment::ensure($db);

        return $db;
    }
}
