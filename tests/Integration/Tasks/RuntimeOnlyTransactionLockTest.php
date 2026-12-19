<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks;

use App\Core\Database\PlannerStatisticsRefresher;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Tasks\Execution\TaskCatalogTable;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\Logging\TaskLogRepository;
use App\Tasks\Results\TaskResultRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SQLite3;
use Tests\Support\AssertsResults;
use Tests\Support\Tasks\CreatesMigratedJobDatabase;

/** Exercises runtime-only repository transactions with competing main and runtime writers. */
final class RuntimeOnlyTransactionLockTest extends TestCase
{
    use AssertsResults;
    use CreatesMigratedJobDatabase;

    protected function setUp(): void
    {
        $this->createJobDatabase();
        self::assertTrue($this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            VALUES (10, '/one.mkv', 'one.mkv', 'mkv', 10, 1, CURRENT_TIMESTAMP),
                (11, '/two.mkv', 'two.mkv', 'mkv', 10, 1, CURRENT_TIMESTAMP),
                (12, '/three.mkv', 'three.mkv', 'mkv', 10, 1, CURRENT_TIMESTAMP)"));
        self::assertTrue($this->db->exec("INSERT INTO runtime.job_files (id, job_id, media_file_id, matched, data_json)
            VALUES (1, 1, 10, 1, '{}'), (2, 1, 11, 1, '{}'), (3, 1, 12, 1, '{}')"));
        self::assertTrue($this->db->exec('INSERT INTO runtime.job_listed_files (job_id, seq, media_file_id, job_file_id)
            VALUES (1, 1, 10, 1), (1, 2, 11, 2), (1, 3, 12, 3)'));
        self::assertTrue($this->db->exec("INSERT INTO runtime.job_data_groups (job_id, group_key, data_json) VALUES (1, 'group', '{}')"));
    }

    protected function tearDown(): void
    {
        $this->closeJobDatabase();
    }

    /** Every moved callback permits a main commit while its runtime transaction remains open. */
    #[DataProvider('callers')]
    public function testMainWriterCommitsDuringCallback(string $caller, string $event, string $table): void
    {
        $other = new SqliteConnection($this->directory . '/tabularr.db');
        $other->busyTimeout(0);
        $writes = [];
        self::assertTrue($this->db->createFunction('probe_main_write', static function () use ($other, &$writes): int {
            $writes[] = $other->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('lock-probe', 'written')
                ON CONFLICT(setting_key) DO UPDATE SET setting_value = setting_value || '.'");
            return 1;
        }, 0));
        self::assertTrue($this->db->exec('CREATE TRIGGER runtime.probe_main_write BEFORE ' . $event . ' ON ' . $table
            . ' BEGIN SELECT probe_main_write(); END'));

        try {
            self::assertSucceeded($this->invoke($caller, $this->logger));
            self::assertNotEmpty($writes);
            self::assertNotContains(false, $writes);
            self::assertSame('written' . str_repeat('.', count($writes) - 1), $other->querySingle("SELECT setting_value FROM app_settings WHERE setting_key = 'lock-probe'"));
            $this->assertComplete($caller);
        } finally {
            $other->close();
        }
    }

    /** A runtime cookie bump permits main writes while the main cookie bump retains its lock. */
    public function testCookieBumpLocksOnlyItsRuntimeSchema(): void
    {
        $other = new SqliteConnection($this->directory . '/tabularr.db');
        $other->busyTimeout(0);
        $writes = [];
        $this->db->setAuthorizer(static function (int $action, ?string $table, ?string $column, ?string $schema) use ($other, &$writes): int {
            if ($action === SQLite3::CREATE_TABLE && $table === '__planner_stats_bump') {
                self::assertNotNull($schema);
                $writes[$schema] = $other->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('cookie-probe', 'written')");
            }
            return SQLite3::OK;
        });
        $before = $this->db->querySingle('PRAGMA runtime.schema_version');

        try {
            $refresher = new PlannerStatisticsRefresher($this->library, new SqliteRunnerFactory(), $this->logger, new ResultHandler($this->logger));
            self::assertSucceeded($refresher->run());
            self::assertSame(['main' => false, 'runtime' => true], $writes);
            self::assertGreaterThan($before, $this->db->querySingle('PRAGMA runtime.schema_version'));
            self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM runtime.sqlite_master WHERE name = '__planner_stats_bump'"));
        } finally {
            $this->db->setAuthorizer(null);
            $other->close();
        }
    }

    /** A busy runtime lock retries before the callback and commits all rows after its release. */
    #[DataProvider('contentionCases')]
    public function testRuntimeContentionCommitsCompleteBatch(string $caller, bool $exceptions): void
    {
        $blocker = new SqliteConnection($this->directory . '/runtime.db');
        self::assertTrue($blocker->exec('BEGIN IMMEDIATE'));
        $this->db->busyTimeout(0);
        $this->db->enableExceptions($exceptions);
        $logger = self::createStub(LoggerInterface::class);
        $retries = 0;
        $logger->method('debug')->willReturnCallback(static function (string $message) use ($blocker, &$retries): void {
            if (!str_contains($message, 'busy/locked')) {
                return;
            }
            $retries++;
            self::assertSame(3, $blocker->querySingle("SELECT COUNT(*) FROM job_files WHERE raw_output IS NULL AND matched = 1 AND status = 'queued'"));
            self::assertTrue($blocker->exec('COMMIT'));
        });

        try {
            self::assertSucceeded($this->invoke($caller, $logger));
            self::assertSame(1, $retries);
            $this->assertComplete($caller);
        } finally {
            $blocker->close();
        }
    }

    /** A held runtime lock remains a retryable claim outcome after the runner exhausts retries. */
    public function testClaimReportsRuntimeContentionWithoutPlantingMarker(): void
    {
        $blocker = new SqliteConnection($this->directory . '/runtime.db');
        self::assertTrue($blocker->exec('BEGIN IMMEDIATE'));
        $this->db->busyTimeout(0);
        try {
            self::assertFalse(self::assertSucceeded($this->invoke('claim', $this->logger)));
            self::assertSame(0, $blocker->querySingle('SELECT COUNT(*) FROM job_listed_files WHERE state = 1'));
        } finally {
            self::assertTrue($blocker->exec('ROLLBACK'));
            $blocker->close();
        }
    }

    /** A concurrent PID and cancel-status update leaves the committed marker exclusive to its live worker. */
    public function testClaimKeepsExclusivityAcrossConcurrentJobUpdate(): void
    {
        $other = new SqliteConnection($this->directory . '/tabularr.db');
        $other->busyTimeout(0);
        self::assertTrue($this->db->exec("UPDATE jobs SET status = 'running' WHERE id = 2"));
        self::assertTrue($this->db->exec('INSERT INTO runtime.job_listed_files (job_id, seq, media_file_id) VALUES (2, 1, 10)'));
        self::assertTrue($this->db->createFunction('change_job', static function () use ($other): int {
            $statement = $other->prepare("UPDATE jobs SET status = 'cancel_requested', worker_pid = :pid WHERE id = 1");
            self::assertNotFalse($statement);
            $statement->bindValue(':pid', getmypid(), SQLITE3_INTEGER);
            $result = $statement->execute();
            self::assertNotFalse($result);
            $result->finalize();
            $statement->close();
            return 1;
        }, 0));
        self::assertTrue($this->db->exec('CREATE TRIGGER runtime.change_job BEFORE UPDATE OF state ON job_listed_files
            WHEN NEW.job_id = 1 BEGIN SELECT change_job(); END'));

        try {
            self::assertTrue(self::assertSucceeded($this->invoke('claim', $this->logger)));
            $queue = new TaskQueueRepository($this->library, new SqliteRunnerFactory(), $this->logger, new TaskRegistry(), new ResultHandler($this->logger), sameFile: new \App\Core\Files\SameFileOnDisk(null));
            self::assertFalse(self::assertSucceeded($queue->tryClaimFileForProcessing(2, 10, null)));
            self::assertSame(0, $this->db->querySingle('SELECT state FROM runtime.job_listed_files WHERE job_id = 2'));
        } finally {
            $other->close();
        }
    }

    /** @return array<string, array{string, string, string}> */
    public static function callers(): array
    {
        return [
            'file logs' => ['logs', 'UPDATE OF raw_output', 'job_files'],
            'file claim' => ['claim', 'UPDATE OF state', 'job_listed_files'],
            'file ids' => ['ids', 'INSERT', 'job_listed_files'],
            'file paths' => ['paths', 'INSERT', 'job_files'],
            'result cleanup' => ['results', 'UPDATE OF data_json', 'job_files'],
            'task catalog' => ['catalog', 'INSERT', 'tasks'],
        ];
    }

    /** @return iterable<string, array{string, bool}> */
    public static function contentionCases(): iterable
    {
        foreach (['ids', 'catalog', 'logs', 'claim', 'results'] as $caller) {
            foreach ([false, true] as $exceptions) {
                yield $caller . ($exceptions ? ' throws' : ' returns false') => [$caller, $exceptions];
            }
        }
    }

    /** @return Result<mixed> Runs the real caller on the shared migrated connection. */
    private function invoke(string $caller, LoggerInterface $logger): Result
    {
        $factory = new SqliteRunnerFactory();
        $registry = new TaskRegistry();
        $queue = new TaskQueueRepository($this->library, $factory, $logger, $registry, new ResultHandler($logger), sameFile: new \App\Core\Files\SameFileOnDisk(null));
        $lifecycle = new TaskJobLifecycleRepository(new SystemMonotonicClock(), $this->library, $factory, $logger, $queue, new \App\Tasks\Execution\History\JobListedFileRepository($this->library, $factory, $logger), self::createStub(\App\Tasks\Execution\Support\TaskEndNotifier::class), \Tests\Support\Tasks\StoppedRunLogs::inDirectory(), self::createStub(\App\Tasks\Execution\Support\StoppedRunEvent::class), self::createStub(\App\Tasks\Execution\Support\ClosingRunUpdate::class), self::createStub(\App\Tasks\Jobs\UnfinishedFirstScans::class));
        return match ($caller) {
            'logs' => (new TaskLogRepository($this->library, $logger, $factory))->writeFileLogBatch([
                ['jobFileId' => 1, 'rawOutput' => 'one'], ['jobFileId' => 2, 'rawOutput' => 'two'], ['jobFileId' => 3, 'rawOutput' => 'three'],
            ]),
            'claim' => $queue->tryClaimFileForProcessing(1, 10, null),
            'ids' => $lifecycle->seedJobFiles(2, array_map(static fn(int $id): array => ['mediaFileId' => $id, 'path' => ''], [10, 11, 12])),
            'paths' => $lifecycle->seedJobFiles(2, array_map(static fn(string $path): array => ['mediaFileId' => 0, 'path' => $path], ['/five.mkv', '/four.mkv', '/six.mkv'])),
            'results' => (new TaskResultRepository($this->library, $factory, $logger, new \App\Tasks\Execution\History\JobListedFileRepository($this->library, $factory, $logger)))->deleteForJob(1),
            'catalog' => (new TaskCatalogTable($this->library, $factory, $logger, $registry))->sync(),
            default => self::fail('Unknown runtime caller: ' . $caller),
        };
    }

    /** Checks every row expected from the selected callback after a successful commit. */
    private function assertComplete(string $caller): void
    {
        switch ($caller) {
            case 'logs':
                self::assertSame('one,two,three', $this->db->querySingle('SELECT group_concat(raw_output) FROM runtime.job_files ORDER BY id'));
                break;
            case 'claim':
                self::assertSame(1, $this->db->querySingle('SELECT state FROM runtime.job_listed_files WHERE job_id = 1 AND seq = 1'));
                break;
            case 'ids':
            case 'paths':
                self::assertSame(3, $this->db->querySingle('SELECT COUNT(*) FROM runtime.job_listed_files WHERE job_id = 2'));
                break;
            case 'results':
                self::assertSame(3, $this->db->querySingle('SELECT COUNT(*) FROM runtime.job_files WHERE matched IS NULL AND data_json IS NULL'));
                self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM runtime.job_data_groups'));
                break;
            case 'catalog':
                self::assertSame(count((new TaskRegistry())->all()), $this->db->querySingle('SELECT COUNT(*) FROM runtime.tasks'));
                break;
        }
    }
}
