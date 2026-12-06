<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\Execution;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\SameFileOnDisk;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Libraries\LibraryFirstScans;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\History\JobListedFileRepository;
use App\Tasks\Execution\Support\ClosingRunUpdate;
use App\Tasks\Execution\Support\StoppedRunEvent;
use App\Tasks\Execution\Support\TaskEndNotifier;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\Jobs\UnfinishedFirstScans;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A run's progress between its milestones goes without its row while another connection holds
 * the main database's write lock, so a scan that hands over a file it read waits for no media
 * server step's write, and the run's milestones still wait and write.
 *
 * MEDIAINFO-WRITE-WAITS left 82 hand-overs of 0.5 s or more, up to 5.24 s, in a Scan & Update of
 * 10,000 changed files, each of one file, while a media server step wrote beside MediaInfo. The
 * scan's per-file hook moves the progress bar, whose write to the `jobs` row waited out the busy
 * timeout behind that step's transaction.
 */
final class ProgressWriteUnderAHeldDatabaseTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** The busy timeout the reporter's connection waits here, which a write that waits shows. */
    private const int BUSY_TIMEOUT_MS = 3_000;

    private SqliteConnection $db;

    private ?SqliteConnection $holder = null;

    private MainDatabase $main;

    private SpyLogger $logger;

    private string $path = '';

    protected function setUp(): void
    {
        $directory = $this->createTemporaryDirectory('progress-held-');
        $this->path = $directory . '/tabularr.db';
        $this->db = new SqliteConnection($this->path);
        self::assertTrue($this->db->exec('PRAGMA journal_mode = WAL'));
        self::assertTrue($this->db->exec("ATTACH DATABASE '" . $directory . "/runtime.db' AS runtime"));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $this->main = $main;
        $this->logger = new SpyLogger();
        (new CurrentSchema($main, new SchemaDdlOperations($main, $this->logger)))->create();
        (new RuntimeSchema())->ensure($this->db);
        self::assertTrue($this->db->busyTimeout(self::BUSY_TIMEOUT_MS));
    }

    protected function tearDown(): void
    {
        $this->holder?->close();
        $this->db->close();
    }

    public function testTheProgressBetweenMilestonesDoesNotWaitForAHeldDatabase(): void
    {
        self::assertTrue($this->db->exec("INSERT INTO jobs (task_key, status) VALUES ('" . TaskKeys::scan('scan') . "', 'running')"));
        $jobId = $this->db->lastInsertRowID();
        $clock = new SettableMonotonicClock();
        $mercure = self::createStub(MercurePublisher::class);
        $mercure->method('publishTaskEvent')->willReturn(Result::success());
        $reporter = new TaskProgressReporter($clock, $this->lifecycle(), $mercure, new ResultHandler($this->logger), $jobId, TaskKeys::scan('scan'));
        $reporter->emit('running', 10, 'Reading the first file.');
        self::assertSame('Reading the first file.', $this->latestLine($jobId));

        $this->holdTheDatabase();
        $clock->advance(1.0);
        $started = hrtime(true);
        $reporter->emit('running', 11, 'Reading the second file.');
        $seconds = (hrtime(true) - $started) / 1e9;

        self::assertLessThan(1.0, $seconds, sprintf('The progress between milestones waited %.2f s for the held database.', $seconds));
        $this->releaseTheDatabase();
        self::assertSame('Reading the first file.', $this->latestLine($jobId), 'The left-out write wrote nothing.');
        self::assertSame(self::BUSY_TIMEOUT_MS, $this->busyTimeout(), 'The connection keeps its busy timeout.');

        $clock->advance(1.0);
        $reporter->emit('running', 12, 'Reading the third file.');
        self::assertSame('Reading the third file.', $this->latestLine($jobId), 'The next write carries the row.');
    }

    /** A milestone waits for the lock and writes once the other connection lets it go. */
    public function testAMilestoneStillWaitsAndWrites(): void
    {
        self::assertTrue($this->db->exec("INSERT INTO jobs (task_key, status) VALUES ('" . TaskKeys::scan('scan') . "', 'running')"));
        $jobId = $this->db->lastInsertRowID();
        $this->holdTheDatabase();

        $result = $this->lifecycle()->updateProgress($jobId, 'running', 10, 'Left out while the database is held.', unlessBusy: true);
        self::assertTrue($result->isNoOp(), 'A write between milestones is left out while the lock is held.');
        $this->releaseTheDatabase();

        self::assertTrue($this->lifecycle()->updateProgress($jobId, 'completed', 100, 'Done.')->isSuccess());
        self::assertSame('Done.', $this->latestLine($jobId));
    }

    private function holdTheDatabase(): void
    {
        $this->holder = new SqliteConnection($this->path);
        self::assertTrue($this->holder->exec('BEGIN IMMEDIATE'));
    }

    private function releaseTheDatabase(): void
    {
        $holder = $this->holder;
        self::assertNotNull($holder);
        self::assertTrue($holder->exec('ROLLBACK'));
        $holder->close();
        $this->holder = null;
    }

    private function latestLine(int $jobId): mixed
    {
        return $this->db->querySingle('SELECT latest_log_line FROM jobs WHERE id = ' . $jobId);
    }

    private function busyTimeout(): mixed
    {
        return $this->db->querySingle('PRAGMA busy_timeout');
    }

    private function lifecycle(): TaskJobLifecycleRepository
    {
        $factory = new SqliteRunnerFactory();

        return new TaskJobLifecycleRepository(
            new SystemMonotonicClock(),
            $this->main,
            $factory,
            $this->logger,
            new TaskQueueRepository($this->main, $factory, $this->logger, new TaskRegistry(), resultHandler: new ResultHandler($this->logger), sameFile: new SameFileOnDisk(null)),
            new JobListedFileRepository($this->main, $factory, $this->logger),
            self::createStub(TaskEndNotifier::class),
            \Tests\Support\Tasks\StoppedRunLogs::inDirectory(),
            self::createStub(StoppedRunEvent::class),
            self::createStub(ClosingRunUpdate::class),
            new UnfinishedFirstScans(
                new LibraryFirstScans($this->main, $factory, $this->logger, ProbeGuardFactory::probesEverything()),
                new TaskJobRepository(new SystemMonotonicClock(), $this->main, $factory, $this->logger, new ResultHandler($this->logger), new TaskRegistry()),
                new TaskRegistry(),
                new ResultHandler($this->logger),
            ),
        );
    }
}
