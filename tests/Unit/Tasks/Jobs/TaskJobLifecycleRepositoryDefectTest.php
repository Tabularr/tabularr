<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Jobs;

use App\Core\Database\SqliteRunnerFactory;
use App\Core\Models\LogLevel;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultSnapshot;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\CreatesMigratedJobDatabase;

/** Pins rejected writes, atomic creation and terminal cancellation guards. */
final class TaskJobLifecycleRepositoryDefectTest extends TestCase
{
    use CreatesMigratedJobDatabase;

    private TaskJobLifecycleRepository $repo;

    protected function setUp(): void
    {
        $this->createJobDatabase();
        $factory = new SqliteRunnerFactory();
        $this->repo = new TaskJobLifecycleRepository(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->library,
            $factory,
            $this->logger,
            new TaskQueueRepository($this->library, $factory, $this->logger, new TaskRegistry(), resultHandler: new \App\Core\Utils\ResultHandler($this->logger), sameFile: new \App\Core\Files\SameFileOnDisk(null)),
            new \App\Tasks\Execution\History\JobListedFileRepository($this->library, $factory, $this->logger),
            self::createStub(\App\Tasks\Execution\Support\TaskEndNotifier::class),
            \Tests\Support\Tasks\StoppedRunLogs::inDirectory(),
            self::createStub(\App\Tasks\Execution\Support\StoppedRunEvent::class),
            self::createStub(\App\Tasks\Execution\Support\ClosingRunUpdate::class),
            self::createStub(\App\Tasks\Jobs\UnfinishedFirstScans::class),
        );
        $this->db->enableExceptions(false);
    }

    protected function tearDown(): void
    {
        $this->closeJobDatabase();
    }

    public function testRejectedFinalizationReturnsFailure(): void
    {
        $this->db->exec('INSERT INTO runtime.job_listed_files (job_id, seq, media_file_id) VALUES (1, 1, 10)');
        $this->db->exec("CREATE TRIGGER runtime.reject_write BEFORE UPDATE ON job_listed_files BEGIN SELECT RAISE(ABORT, 'rejected'); END");
        self::assertSame(['failure', 'database_failure'], $this->outcome($this->repo->finalizeUnresolvedJobFiles(1, 'completed')));
        self::assertSame(0, $this->db->querySingle('SELECT state FROM runtime.job_listed_files'));
    }

    public function testRejectedResolvedDiscoveryReturnsFailure(): void
    {
        $this->db->exec("CREATE TRIGGER runtime.reject_write BEFORE INSERT ON job_listed_files BEGIN SELECT RAISE(ABORT, 'rejected'); END");
        self::assertSame(['failure', 'database_failure'], $this->outcome($this->repo->seedJobFiles(1, [['mediaFileId' => 10, 'path' => '']])));
    }

    public function testRejectedPathDiscoveryReturnsFailure(): void
    {
        $this->db->exec("CREATE TRIGGER runtime.reject_write BEFORE INSERT ON job_files BEGIN SELECT RAISE(ABORT, 'rejected'); END");
        self::assertSame(['failure', 'database_failure'], $this->outcome($this->repo->seedJobFiles(1, [['mediaFileId' => 0, 'path' => '/media/a.mkv']])));
    }

    public function testSnapshotFailureRollsBackItsJob(): void
    {
        $this->db->exec("CREATE TRIGGER reject_snapshot BEFORE INSERT ON job_preset_snapshots BEGIN SELECT RAISE(ABORT, 'rejected'); END");
        $result = $this->repo->createJob(['result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation), 'task_key' => 'scan', 'preset_snapshots' => [['preset_name' => 'First', 'task_key' => 'scan']]]);
        self::assertSame([['failure', 'database_failure'], 2], [
            $this->outcome($result), $this->db->querySingle('SELECT COUNT(*) FROM jobs'),
        ]);
    }

    public function testDuplicateDiscoveryCountsOnlyNewRows(): void
    {
        $this->db->exec('INSERT INTO runtime.job_listed_files (job_id, seq, media_file_id, state) VALUES (1, 1, 10, 2)');
        self::assertSame(['success', 1], $this->outcome($this->repo->seedJobFiles(1, [['mediaFileId' => 10, 'path' => ''], ['mediaFileId' => 11, 'path' => '']])));
        self::assertSame('1:10:2,2:11:0', $this->db->querySingle("SELECT group_concat(seq || ':' || media_file_id || ':' || state) FROM (SELECT * FROM runtime.job_listed_files ORDER BY seq)"));
    }

    public function testCancelRequestLeavesCompletedWithErrorsTerminal(): void
    {
        $this->db->exec("UPDATE jobs SET status = 'completed_with_errors' WHERE id = 1");
        self::assertSame(['success', 0], $this->outcome($this->repo->requestCancel(1)));
    }

    public function testForcedCancelLeavesCompletedWithErrorsTerminal(): void
    {
        $this->db->exec("UPDATE jobs SET status = 'completed_with_errors' WHERE id = 1");
        self::assertSame(['success', 0], $this->outcome($this->repo->forceCancelFinalize(1)));
    }

    /** Both cancellation methods preserve the finished row and its result metadata. */
    public function testCompletedWithErrorsSurvivesBothCancelMethods(): void
    {
        $this->db->exec("UPDATE jobs SET status = 'completed_with_errors', percent = 100,
            error_message = 'One file failed.', result_total = 2, result_evaluated = 1,
            result_failed = 1, finished_at = '2026-01-01 00:00:00',
            updated_at = '2026-01-01 00:00:00' WHERE id = 1");
        $before = $this->db->querySingle('SELECT * FROM jobs WHERE id = 1', true);

        self::assertSame(['success', 0], $this->outcome($this->repo->requestCancel(1)));
        self::assertSame($before, $this->db->querySingle('SELECT * FROM jobs WHERE id = 1', true));
        self::assertSame(['success', 0], $this->outcome($this->repo->forceCancelFinalize(1, 'Canceled by user.')));
        self::assertSame($before, $this->db->querySingle('SELECT * FROM jobs WHERE id = 1', true));
    }

    /** A rejected second snapshot removes both the job and its first snapshot. */
    public function testLaterSnapshotFailureRollsBackAllCreationWrites(): void
    {
        $this->db->exec("CREATE TRIGGER reject_snapshot BEFORE INSERT ON job_preset_snapshots
            WHEN NEW.position = 1 BEGIN SELECT RAISE(ABORT, 'rejected'); END");
        $result = $this->repo->createJob(['result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation), 'task_key' => 'scan', 'preset_snapshots' => [
            ['preset_name' => 'First', 'task_key' => 'scan'],
            ['preset_name' => 'Second', 'task_key' => 'scan'],
        ]]);

        self::assertSame(['failure', 'database_failure'], $this->outcome($result));
        self::assertSame(2, $this->db->querySingle('SELECT COUNT(*) FROM jobs'));
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM job_preset_snapshots'));
    }

    /** A snapshot prepare failure rolls back the inserted job. */
    public function testSnapshotPrepareFailureRollsBackItsJob(): void
    {
        $this->db->setAuthorizer(static fn(int $action, ?string $table): int
            => $action === 18 && $table === 'job_preset_snapshots' ? \Pdo\Sqlite::DENY : \Pdo\Sqlite::OK);
        $result = $this->repo->createJob(['result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation), 'task_key' => 'scan', 'preset_snapshots' => [
            ['preset_name' => 'First', 'task_key' => 'scan'],
        ]]);

        self::assertSame(['failure', 'database_failure'], $this->outcome($result));
        self::assertSame(2, $this->db->querySingle('SELECT COUNT(*) FROM jobs'));
    }

    /** A rejected later discovery row rolls back the earlier row in the batch. */
    #[DataProvider('discoveryMethods')]
    public function testLaterDiscoveryFailureRollsBackTheBatch(string $method): void
    {
        $this->db->exec("CREATE TRIGGER runtime.reject_list BEFORE INSERT ON job_listed_files
            WHEN NEW.media_file_id = 11 BEGIN SELECT RAISE(ABORT, 'rejected'); END");
        $this->db->exec("CREATE TRIGGER runtime.reject_path BEFORE INSERT ON job_files
            WHEN NEW.file_path = '/media/b.mkv' BEGIN SELECT RAISE(ABORT, 'rejected'); END");
        $result = $method === 'ids'
            ? $this->repo->seedJobFiles(1, [['mediaFileId' => 10, 'path' => ''], ['mediaFileId' => 11, 'path' => '']])
            : $this->repo->seedJobFiles(1, [['mediaFileId' => 0, 'path' => '/media/a.mkv'], ['mediaFileId' => 0, 'path' => '/media/b.mkv']]);

        self::assertSame(['failure', 'database_failure'], $this->outcome($result));
        self::assertSame([0, 0], [
            $this->db->querySingle('SELECT COUNT(*) FROM runtime.job_listed_files'),
            $this->db->querySingle('SELECT COUNT(*) FROM runtime.job_files'),
        ]);
    }

    /** @return array<string, array{string}> */
    public static function discoveryMethods(): array
    {
        return ['resolved' => ['ids'], 'paths' => ['paths']];
    }

    /** A rejected bookkeeping write names its operation and logs once when the caller consumes it. */
    #[DataProvider('bookkeepingMethods')]
    public function testRejectedWriteLogsOnceAtTheCaller(string $method, string $failure): void
    {
        $this->db->exec('INSERT INTO runtime.job_listed_files (job_id, seq, media_file_id) VALUES (1, 1, 12)');
        // A seeded id writes the list, a path its job_files row, and the sweep updates the list.
        $table = $method === 'paths' ? 'job_files' : 'job_listed_files';
        if ($failure === 'prepare') {
            $action = $method === 'finalize' ? 23 : 18;
            $this->db->setAuthorizer(static fn(int $code, ?string $name): int
                => $code === $action && $name === $table ? \Pdo\Sqlite::DENY : \Pdo\Sqlite::OK);
        } else {
            $verb = $method === 'finalize' ? 'UPDATE' : 'INSERT';
            $this->db->exec('CREATE TRIGGER runtime.reject_write BEFORE ' . $verb
                . ' ON ' . $table . " BEGIN SELECT RAISE(ABORT, 'rejected'); END");
        }
        $this->logger->entries = [];
        $result = match ($method) {
            'ids' => $this->repo->seedJobFiles(1, [['mediaFileId' => 10, 'path' => '']]),
            'paths' => $this->repo->seedJobFiles(1, [['mediaFileId' => 0, 'path' => '/media/a.mkv']]),
            default => $this->repo->finalizeUnresolvedJobFiles(1, 'completed'),
        };
        self::assertSame(['failure', 'database_failure'], $this->outcome($result));
        self::assertStringContainsString($method === 'finalize' ? 'Could not sweep the files a run never reached' : 'Could not list the run\'s files', $result->getMessage());
        // The statement runner logs the statement's own line. The returned failure logs once.
        self::assertCount(1, $this->logger->messagesAt(LogLevel::Error));
        $this->logger->entries = [];
        $handler = new ResultHandler($this->logger);
        $result->log($handler, __METHOD__)->log($handler, __METHOD__);
        self::assertSame([$result->getMessage()], $this->logger->messagesAt(LogLevel::Error));
    }

    /** @return array<string, array{string, string}> */
    public static function bookkeepingMethods(): array
    {
        $cases = [];
        foreach (['ids', 'paths', 'finalize'] as $method) {
            foreach (['prepare', 'execute'] as $failure) {
                $cases[$method . ' ' . $failure] = [$method, $failure];
            }
        }
        return $cases;
    }
}
