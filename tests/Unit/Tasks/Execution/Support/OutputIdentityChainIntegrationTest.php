<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Support;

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
use App\Library\Cleanup\RegenerableFileDataCleaner;
use App\Library\Files\MediaFileEventRepository;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\FilmExtraKeyFollower;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\EdgeHashReader;
use App\Library\Services\LiveFileRegistrar;
use App\Library\Services\ProcessedFileLineageService;
use App\Tasks\Execution\Support\StaleTargetResolver;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\User\Convert\ConvertToMkv;
use App\Tasks\User\Subtitles\CleanEmbeddedSubtitles;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * End-to-end regression guard for the output-identity contract, at the DB level.
 *
 * Reproduces the original silent-failure bug: a mutating task renames a file (the
 * [CMvN] bump), so a chained webhook task that still targets the OLD path must
 * discover the renamed file. Not 0 files. This test wires the REAL lineage service
 * and StaleTargetResolver against a real SQLite library DB and proves the chain:
 *
 * record replacement (old to new) to media_file_events hop written to
 * old row soft-deleted, new row live on disk to StaleTargetResolver resolves the
 * old path to the new one.
 *
 * Before this contract landed, the rename was never recorded, the DB kept the dead
 * path, and the resolver "gave up" (0 files). The exact regression guarded here.
 */
final class OutputIdentityChainIntegrationTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private string $now = '2026-07-07T10:00:00Z';

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('identitychain');
    }

    public function testRecordedRenameLetsChainedTaskResolveOldPathToNew(): void
    {
        $db = $this->mainDatabase();
        $this->runMigration($db->getDb());

        // The imported file the first task received.
        $oldPath = $this->tempDir . '/Show/Episode - [WEBDL-1080p].mkv';
        // The [CMvN]-bumped name the install produced; only this exists on disk now.
        $newPath = $this->tempDir . '/Show/Episode - [WEBDL-1080p] [CMv1].mkv';
        mkdir($this->tempDir . '/Show', 0777, true);
        file_put_contents($newPath, 'PROCESSED');

        $oldId = $this->seedLiveFile($db->getDb(), $oldPath);

        // The reconciler's exact call: record the old to new replacement.
        $lineage = new ProcessedFileLineageService(
            $this->mediaFileLifecycleRepository($db),
            self::createStub(LoggerInterface::class),
            $this->regenerableCleaner(),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::createStub(EdgeHashReader::class),
            self::createStub(FilmExtraKeyFollower::class),
            self::createStub(LiveFileRegistrar::class),
            self::createStub(TitlePathResolver::class),
            new \Tests\Support\MediaInfo\RecordingMediaInfoHistory(),
            self::createStub(\App\Library\Identity\MediaIdentityRepository::class),
        );
        $replaceResult = $lineage->recordProcessedReplacement($oldPath, $newPath, 'processed', 'processor');
        self::assertTrue($replaceResult->isSuccess(), 'recordProcessedReplacement should succeed with a real new file on disk.');
        /** @var array{old_media_file_id: int, new_media_file_id: int} $ids */
        $ids = $replaceResult->getValue();
        self::assertSame($oldId, $ids['old_media_file_id']);
        $newId = $ids['new_media_file_id'];
        self::assertGreaterThan($oldId, $newId);

        // The run-history accounting writes the forward-replacement event hop.
        $events = new MediaFileEventRepository($db, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class));
        $events->record($oldId, $newId, 42, TaskKeys::of(ConvertToMkv::class), 'success')
            ->log(new ResultHandler(self::createStub(LoggerInterface::class)));

        // A chained webhook task still targets the OLD path (renamed away on disk).
        self::assertFalse(file_exists($oldPath));

        $resolver = new StaleTargetResolver(
            $this->mediaFileRepository($db),
            $events,
            $this->noContentionJobs(),
            self::createStub(\App\Library\TitleHistory\TitleHistoryRepository::class),
            self::createStub(LoggerInterface::class),
            new ResultHandler(self::createStub(LoggerInterface::class)),
        );

        $resolved = $resolver->resolve([$oldPath], TaskKeys::of(CleanEmbeddedSubtitles::class), 43);

        // The chained task discovers the RENAMED file. Not the dead path (0 files).
        self::assertSame([$newPath], $resolved);
    }

    public function testUnrecordedRenameGivesUpToDeadPath(): void
    {
        $db = $this->mainDatabase();
        $this->runMigration($db->getDb());

        $oldPath = $this->tempDir . '/Show/Episode.mkv';
        $newPath = $this->tempDir . '/Show/Episode [CMv1].mkv';
        mkdir($this->tempDir . '/Show', 0777, true);
        file_put_contents($newPath, 'PROCESSED');

        // Seed the old row but record NO replacement and NO event. The pre-contract
        // failure mode. The resolver has no chain to follow and no unambiguous item
        // candidate beyond the seeded (now-missing) row, so it gives up to the dead path.
        $this->seedLiveFile($db->getDb(), $oldPath);

        $events = new MediaFileEventRepository($db, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class));
        $resolver = new StaleTargetResolver(
            $this->mediaFileRepository($db),
            $events,
            $this->noContentionJobs(),
            self::createStub(\App\Library\TitleHistory\TitleHistoryRepository::class),
            self::createStub(LoggerInterface::class),
            new ResultHandler(self::createStub(LoggerInterface::class)),
        );

        $resolved = $resolver->resolve([$oldPath], TaskKeys::of(CleanEmbeddedSubtitles::class), 43);

        // No recorded lineage to the resolver cannot invent the new path; the chained
        // task is left with the dead target (the bug the contract prevents).
        self::assertSame([$oldPath], $resolved);
    }

    // DB wiring (mirrors MediaFileRepositoryCleanupTest)

    private function mainDatabase(): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);


        return new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
    }

    private function mediaFileRepository(MainDatabase $db): MediaFileRepository
    {
        return new MediaFileRepository($db, self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
    }

    private function mediaFileLifecycleRepository(MainDatabase $db): MediaFileLifecycleRepository
    {
        $logger = self::createStub(LoggerInterface::class);
        $runnerFactory = new SqliteRunnerFactory();

        $cache = self::createStub(VersionedCache::class);
        $cache->method('bump')->willReturn(Result::success());

        return new MediaFileLifecycleRepository(
            $db,
            $logger,
            $runnerFactory,
            new MediaWriteTransaction($db, $logger, $runnerFactory),
            new MediaFileRepository($db, $logger, $runnerFactory),
        );
    }

    private function regenerableCleaner(): RegenerableFileDataCleaner
    {
        $cleaner = self::createStub(RegenerableFileDataCleaner::class);
        $cleaner->method('purgeByMediaFileIds')->willReturn(Result::successWithArray([], '', LogLevel::Debug));
        $cleaner->method('purgeReplaced')->willReturn(Result::successWithArray([], '', LogLevel::Debug));
        return $cleaner;
    }

    private function noContentionJobs(): TaskQueueRepository
    {
        $jobs = self::createStub(TaskQueueRepository::class);
        $jobs->method('hasActiveJobForPath')->willReturn(Result::successWithBool(false, '', LogLevel::Debug));
        return $jobs;
    }

    private function runMigration(SqliteConnection $db): void
    {
        $taskDb = self::createStub(RuntimeDatabase::class);
        $taskDb->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));

        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($db);

        (new SchemaMigrator(new \App\Core\Utils\SystemMonotonicClock(), $libraryDb, self::createStub(LoggerInterface::class), $taskDb, $cacheDb, MigrationStates::temporary(), MigrationStates::temporaryLock()))->migrate();
    }

    private function seedLiveFile(SqliteConnection $db, string $filePath): int
    {
        $now = $this->now;
        $titlePath = dirname($filePath);

        $db->exec(
            "INSERT OR IGNORE INTO media_titles (title, title_path, created_at, updated_at)
             VALUES ('Test Title', '{$titlePath}', '{$now}', '{$now}')",
        );
        $titleId = (int) $db->querySingle("SELECT id FROM media_titles WHERE title_path = '{$titlePath}'");

        $db->exec(
            "INSERT INTO media_items (media_title_id, created_at, updated_at)
             VALUES ({$titleId}, '{$now}', '{$now}')",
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
}
