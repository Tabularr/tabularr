<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\History;

use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileEventRepository;
use App\Tasks\Execution\History\TaskRunHistory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Tasks\CreatesMigratedJobDatabase;

/** Exercises flush locks with real competing SQLite connections. */
final class TaskRunHistoryLockTest extends TestCase
{
    use AssertsResults;
    use CreatesMigratedJobDatabase;

    /** @var array<string, string|false> */
    private array $previousEnvironment;

    protected function setUp(): void
    {
        $this->previousEnvironment = ['TASK_ID' => getenv('TASK_ID'), 'TASK_JOB_ID' => getenv('TASK_JOB_ID')];
        putenv('TASK_ID=scan');
        putenv('TASK_JOB_ID=1');
        $this->createJobDatabase();
        self::assertTrue($this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            VALUES (10, '/one.mkv', 'one.mkv', 'mkv', 10, 1, CURRENT_TIMESTAMP),
                (11, '/two.mkv', 'two.mkv', 'mkv', 10, 1, CURRENT_TIMESTAMP),
                (12, '/three.mkv', 'three.mkv', 'mkv', 10, 1, CURRENT_TIMESTAMP)"));
        self::assertTrue($this->db->exec('INSERT INTO runtime.job_listed_files (job_id, seq, media_file_id) VALUES (1, 1, 10), (1, 2, 11), (1, 3, 12)'));
    }

    protected function tearDown(): void
    {
        $this->closeJobDatabase();
        foreach ($this->previousEnvironment as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
    }

    /** A status-only flush permits a main write while its callback holds the runtime write lock. */
    public function testStatusOnlyFlushLeavesMainWritable(): void
    {
        $this->assertMainWriteDuringFlush(false, true);
    }

    /** Any history entry keeps the immediate lock even when the first entry is status-only. */
    public function testMixedFlushKeepsMainLocked(): void
    {
        $this->assertMainWriteDuringFlush(true, false);
    }

    /** A busy runtime lock retries before any entry changes and then commits the complete batch. */
    #[DataProvider('exceptionModes')]
    public function testRuntimeContentionCommitsEveryEntry(bool $exceptions): void
    {
        $blocker = new SqliteConnection($this->directory . '/runtime.db');
        self::assertTrue($blocker->exec('BEGIN IMMEDIATE'));
        $this->db->busyTimeout(0);
        $this->db->enableExceptions($exceptions);
        $logger = self::createStub(LoggerInterface::class);
        $retries = 0;
        $logger->method('debug')->willReturnCallback(function (string $message) use ($blocker, &$retries): void {
            if (!str_contains($message, 'addResolvedBatch busy/locked')) {
                return;
            }
            $retries++;
            self::assertSame(0, $blocker->querySingle('SELECT COUNT(*) FROM job_listed_files WHERE state = 4'));
            self::assertTrue($blocker->exec('COMMIT'));
        });

        try {
            $result = $this->history($logger)->addResolvedBatch($this->entries());
            self::assertTrue($result->isSuccess());
            self::assertSame([0, 0, 0], $result->getValue());
            self::assertSame(1, $retries);
            self::assertSame([3, 0], [$blocker->querySingle('SELECT COUNT(*) FROM job_listed_files WHERE state = 4'), $blocker->querySingle('SELECT COUNT(*) FROM job_files')]);
            self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM task_processed_files'));
        } finally {
            $blocker->close();
        }
    }

    /** @return array<string, array{bool}> */
    public static function exceptionModes(): array
    {
        return ['return false' => [false], 'throw' => [true]];
    }

    /** Runs a competing main write inside a trigger reached by the batch callback. */
    private function assertMainWriteDuringFlush(bool $writeHistory, bool $expected): void
    {
        $other = new SqliteConnection($this->directory . '/tabularr.db');
        $other->busyTimeout(0);
        self::assertTrue($other->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('wo273', 'before')"));
        $writes = [];
        self::assertTrue($this->db->createFunction('probe_main_write', static function () use ($other, &$writes): int {
            $writes[] = $other->exec("UPDATE app_settings SET setting_value = 'written' WHERE setting_key = 'wo273'");
            return 1;
        }, 0));
        self::assertTrue($this->db->exec('CREATE TRIGGER runtime.probe_main_write BEFORE UPDATE OF state ON job_listed_files
            BEGIN SELECT probe_main_write(); END'));
        $entries = $this->entries($writeHistory);

        try {
            self::assertSucceeded($this->history($this->logger)->addResolvedBatch($entries));
            self::assertSame([$expected, $expected, $expected], $writes);
            self::assertSame($expected ? 'written' : 'before', $other->querySingle("SELECT setting_value FROM app_settings WHERE setting_key = 'wo273'"));
            self::assertSame($writeHistory ? 1 : 0, $this->db->querySingle('SELECT COUNT(*) FROM task_processed_files'));
            self::assertSame(3, $this->db->querySingle('SELECT COUNT(*) FROM runtime.job_listed_files WHERE state = 4'));
        } finally {
            $other->close();
        }
    }

    /** @return list<array{mediaFileId: int, status: string, writeHistory: bool}> */
    private function entries(bool $writeHistory = false): array
    {
        return array_map(static fn(int $id): array => ['mediaFileId' => $id, 'status' => 'skipped', 'writeHistory' => $id === 11 && $writeHistory], [10, 11, 12]);
    }

    /** Builds the real history writer on the migrated connection. */
    private function history(LoggerInterface $logger): TaskRunHistory
    {
        $factory = new SqliteRunnerFactory();
        return new TaskRunHistory(
            $logger,
            $this->library,
            $factory,
            new MediaFileEventRepository($this->library, $factory, $logger),
            new ResultHandler($logger),
            new \App\Tasks\Execution\History\JobListedFileRepository($this->library, $factory, $logger),
            \Tests\Support\TrashRecordRepositoryFactory::trashCopies($this->library, \Tests\Support\TrashLocationsFactory::forConfig(self::createStub(\App\Config\Config::class)), $logger),
            \Tests\Support\TrashRecordRepositoryFactory::trackReverts($this->library, $logger),
        );
    }
}
