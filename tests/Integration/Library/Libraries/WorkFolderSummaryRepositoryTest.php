<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Libraries;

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
use App\Library\Libraries\WorkFolderSummary;
use App\Library\Libraries\WorkFolderSummaryRepository;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The work folders Settings, Libraries lists, read against the migrated schema with
 * `runtime.db` attached, because the statement joins across both and names an index by hand.
 */
final class WorkFolderSummaryRepositoryTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir = '';

    private ?MainDatabase $mainDatabase = null;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('work-folder-summaries');
        $this->runMigration();
        $attached = (new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->tempDir))->ensureAttached($this->db());
        self::assertTrue($attached->isSuccess(), 'runtime.db must attach: ' . $attached->getMessage());
    }

    protected function tearDown(): void
    {
        $this->mainDatabase = null;
    }

    /** Only work folders that are not removed are listed, with live files counted and nothing else. */
    public function testEachWorkFolderIsListedWithItsLiveFileCount(): void
    {
        $library = $this->seedLibrary('series', 'Series', 'library', '/media/Series');
        $this->seedFile($library, '/media/Series/Show/e01.mkv');
        $downloads = $this->seedLibrary('downloads', 'downloads', 'work_folder', '/work/downloads');
        $this->seedFile($downloads, '/work/downloads/a.srt');
        $this->seedFile($downloads, '/work/downloads/b.srt');
        $gone = $this->seedFile($downloads, '/work/downloads/c.srt');
        $this->db()->exec("UPDATE media_files SET deleted_at = '2026-09-01 00:00:00' WHERE id = {$gone}");
        $removed = $this->seedLibrary('old', 'old', 'work_folder', '/work/old');
        $this->db()->exec("UPDATE libraries SET deleted_at = '2026-09-01 00:00:00' WHERE id = {$removed}");

        $result = $this->repository()->listSummaries();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertEquals([new WorkFolderSummary($downloads, 'downloads', 'downloads', '/work/downloads', 2, null)], $result->getValue());
    }

    /**
     * Last use is the later of a run that listed the file and a processed-file record, because
     * the list is pruned with the task history and the processed-file record is not.
     */
    public function testLastUseIsTheLaterOfTheRunAndTheProcessedRecord(): void
    {
        $downloads = $this->seedLibrary('downloads', 'downloads', 'work_folder', '/work/downloads');
        $file = $this->seedFile($downloads, '/work/downloads/a.srt');
        $taskKey = TaskKeys::of(CleanSubtitleFiles::class);
        $this->db()->exec(
            "INSERT INTO task_processed_files (task_key, media_file_id, status, job_id, updated_at)
             VALUES ('{$taskKey}', {$file}, 'success', NULL, '2026-09-10 10:00:00')",
        );

        self::assertSame('2026-09-10 10:00:00', $this->onlySummary()->lastUsedAt);

        $this->db()->exec(
            "INSERT INTO jobs (id, task_key, status, started_at) VALUES (2, '{$taskKey}', 'completed', '2026-09-20 10:00:00');
             INSERT INTO \"runtime\".\"job_listed_files\" (job_id, seq, media_file_id, state) VALUES (2, 1, {$file}, 3)",
        );

        self::assertSame('2026-09-20 10:00:00', $this->onlySummary()->lastUsedAt);
    }

    private function onlySummary(): WorkFolderSummary
    {
        $result = $this->repository()->listSummaries();
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $summaries = $result->getValue();
        self::assertCount(1, $summaries);

        return $summaries[0];
    }

    private function seedLibrary(string $key, string $name, string $kind, string $path): int
    {
        $db = $this->db();
        $stmt = $db->prepare('INSERT INTO libraries (config_key, name, kind) VALUES (:key, :name, :kind)');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':key', $key, SQLITE3_TEXT);
        $stmt->bindValue(':name', $name, SQLITE3_TEXT);
        $stmt->bindValue(':kind', $kind, SQLITE3_TEXT);
        $stmt->execute();
        $libraryId = (int) $db->lastInsertRowID();

        $pathStmt = $db->prepare('INSERT INTO library_paths (library_id, path) VALUES (:id, :path)');
        self::assertNotFalse($pathStmt);
        $pathStmt->bindValue(':id', $libraryId, SQLITE3_INTEGER);
        $pathStmt->bindValue(':path', $path, SQLITE3_TEXT);
        $pathStmt->execute();

        return $libraryId;
    }

    private function seedFile(int $libraryId, string $filePath): int
    {
        $db = $this->db();
        $stmt = $db->prepare(
            "INSERT INTO media_files (library_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
             VALUES (:library, :path, :name, :ext, 1000, 1748000000, '2026-01-01 00:00:00')",
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':library', $libraryId, SQLITE3_INTEGER);
        $stmt->bindValue(':path', $filePath, SQLITE3_TEXT);
        $stmt->bindValue(':name', basename($filePath), SQLITE3_TEXT);
        $stmt->bindValue(':ext', pathinfo($filePath, PATHINFO_EXTENSION), SQLITE3_TEXT);
        $stmt->execute();

        return (int) $db->lastInsertRowID();
    }

    private function repository(): WorkFolderSummaryRepository
    {
        return new WorkFolderSummaryRepository($this->mainDatabase(), new SqliteRunnerFactory(), self::createStub(LoggerInterface::class));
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
        $runtime = self::createStub(RuntimeDatabase::class);
        $runtime->method('ensureAttached')
            ->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));
        $cache = self::createStub(CacheSchema::class);
        $cache->method('ensure')
            ->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        (new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->mainDatabase(),
            self::createStub(LoggerInterface::class),
            $runtime,
            $cache,
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();
    }
}
