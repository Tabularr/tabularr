<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Jobs;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskHistoryFilter;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Tasks\User\Subtitles\FixSubtitleFiles;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * {@see TaskJobRepository::bulkDelete()} on the real schema, whose foreign keys refuse to
 * delete a job that still holds staged output, and whose active jobs a worker still writes.
 */
final class TaskJobRepositoryBulkDeleteTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private MainDatabase $library;
    private SqliteConnection $db;
    private TaskJobRepository $repository;

    protected function setUp(): void
    {
        $tempDir = $this->createTemporaryDirectory('bulk-delete');
        $logger = self::createStub(LoggerInterface::class);

        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($tempDir);
        $this->library = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, $logger);
        (new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->library,
            $logger,
            new RuntimeDatabase($logger, $tempDir),
            new CacheSchema($logger),
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();
        $this->db = $this->library->getDb();

        $this->exec("INSERT INTO jobs (id, task_key, status) VALUES
            (1, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'completed'), (2, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'completed'), (3, '" . TaskKeys::of(FixSubtitleFiles::class) . "', 'completed')");
        $this->exec("INSERT INTO job_settings (job_id, settings_json) VALUES (1, '{}'), (2, '{}')");
        $this->exec("INSERT INTO staged_outputs (job_id, task_key, media_file_id, source_path, source_size, source_mtime, outputs_json, staged_at)
            VALUES (2, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 10, '/tv/a.mkv', 1, 1, '[]', '2026-09-26 00:00:00')");
        $this->exec("INSERT INTO \"runtime\".\"job_files\" (job_id, media_file_id, status) VALUES (1, 10, 'evaluated'), (2, 10, 'evaluated')");

        $this->repository = new TaskJobRepository(new \App\Core\Utils\SystemMonotonicClock(), $this->library, new SqliteRunnerFactory(), $logger, taskRegistry: new TaskRegistry(), resultHandler: new \App\Core\Utils\ResultHandler($logger), );
    }

    protected function tearDown(): void
    {
        $this->library->close();
    }

    public function testAJobHoldingStagedOutputIsKeptWithItsHistoryAndSettings(): void
    {
        $result = $this->repository->bulkDelete([1, 2, 3, 99]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['deleted' => 2, 'kept' => 1, 'active' => 0], $result->getValue());
        self::assertSame([2], $this->ids('SELECT id FROM jobs ORDER BY id'));
        self::assertSame([2], $this->ids('SELECT job_id FROM job_settings'));
        self::assertSame([2], $this->ids('SELECT job_id FROM "runtime"."job_files"'));
        self::assertSame([2], $this->ids('SELECT job_id FROM staged_outputs'));
    }

    public function testNothingIsDeletedWhenEveryJobHoldsStagedOutput(): void
    {
        self::assertSame(['deleted' => 0, 'kept' => 1, 'active' => 0], $this->repository->bulkDelete([2])->getValue());
    }

    /**
     * A queued, starting, running or cancel-requested job keeps its row and run data, so a
     * staged output its worker writes later still finds its job.
     */
    public function testAnActiveJobIsKeptWithItsHistory(): void
    {
        $this->exec("INSERT INTO jobs (id, task_key, status) VALUES
            (4, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'queued'), (5, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'starting'),
            (6, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'running'), (7, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'cancel_requested'), (8, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'failed')");
        $this->exec("INSERT INTO \"runtime\".\"job_files\" (job_id, media_file_id, status) VALUES (6, 11, 'processing'), (8, 11, 'failed')");

        $result = $this->repository->bulkDelete([4, 5, 6, 7, 8]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['deleted' => 1, 'kept' => 0, 'active' => 4], $result->getValue());
        self::assertSame([1, 2, 3, 4, 5, 6, 7], $this->ids('SELECT id FROM jobs ORDER BY id'));
        self::assertSame([1, 2, 6], $this->ids('SELECT DISTINCT job_id FROM "runtime"."job_files" ORDER BY job_id'));

        $this->exec("INSERT INTO staged_outputs (job_id, task_key, media_file_id, source_path, source_size, source_mtime, outputs_json, staged_at)
            VALUES (6, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 11, '/tv/b.mkv', 1, 1, '[]', '2026-09-26 00:00:00')");
    }

    /** A running job that already staged output counts as active, which is what it waits on first. */
    public function testARunningJobHoldingStagedOutputCountsAsActive(): void
    {
        $this->exec("UPDATE jobs SET status = 'running' WHERE id = 2");

        self::assertSame(['deleted' => 0, 'kept' => 0, 'active' => 1], $this->repository->bulkDelete([2])->getValue());
    }

    /**
     * Select all resolves every run the filter matches, active and staged ones included, and
     * the delete keeps those as it keeps them in a list of ids.
     */
    public function testEveryRunTheFilterMatchesKeepsTheActiveAndStagedRuns(): void
    {
        $this->exec("INSERT INTO jobs (id, task_key, status) VALUES
            (4, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'queued'), (5, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'running'), (6, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'failed')");
        $matching = $this->repository->historyJobIds(new TaskHistoryFilter());
        self::assertTrue($matching->isSuccess(), $matching->getMessage());
        self::assertEqualsCanonicalizing([1, 2, 3, 4, 5, 6], $matching->getValue());

        $result = $this->repository->bulkDelete($matching->getValue());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['deleted' => 3, 'kept' => 1, 'active' => 2], $result->getValue());
        self::assertSame([2, 4, 5], $this->ids('SELECT id FROM jobs ORDER BY id'));
    }

    /** A filtered Select All deletes only the runs that filter matches. */
    public function testOnlyTheRunsTheFilterMatchesAreDeleted(): void
    {
        $this->exec("INSERT INTO jobs (id, task_key, status) VALUES (4, '" . TaskKeys::of(FixSubtitleFiles::class) . "', 'failed'), (5, '" . TaskKeys::of(CleanSubtitleFiles::class) . "', 'failed')");
        $matching = $this->repository->historyJobIds(new TaskHistoryFilter(status: 'failed', search: 'Fix Subtitle', matchingTaskKeys: [TaskKeys::of(FixSubtitleFiles::class)]));
        self::assertTrue($matching->isSuccess(), $matching->getMessage());

        $result = $this->repository->bulkDelete($matching->getValue());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['deleted' => 1, 'kept' => 0, 'active' => 0], $result->getValue());
        self::assertSame([1, 2, 3, 5], $this->ids('SELECT id FROM jobs ORDER BY id'));
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $sql . ' | ' . $this->db->lastErrorMsg());
    }

    /** @return list<int> */
    private function ids(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        $ids = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $ids[] = RowCast::int($row[0]);
        }
        $result->finalize();

        return $ids;
    }
}
