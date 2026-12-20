<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\SameFileOnDisk;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Files\MediaFileRepository;
use App\Library\Services\WorkFolderService;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\History\JobListedFileRepository;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\QueuedJobGate;
use App\Tasks\Execution\Support\StoppedRunEvent;
use App\Tasks\Execution\Support\TaskEndNotifier;
use App\Tasks\Execution\TaskConnectionPreflight;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskToolPreflight;
use App\Tasks\Execution\TaskWorkerLauncher;
use App\Tasks\Jobs\ScanFoldersOwedRepository;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use SQLite3;
use Tests\Support\AssertsResults;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Library\TaskFirstScanGateFactory;
use Tests\Support\LibraryPathGuardFactory;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Tasks\StoppedRunLogs;
use Tests\Support\Tasks\StoredRuns;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolAvailabilityFactory;

/**
 * Two scan launches of one kind that find no waiting scan at the same moment, each in its own process
 * with its own connection to the database, leave one waiting scan, because a launch finds or queues
 * its waiting scan inside one write transaction. Found and queued in two steps, each launch queued a
 * scan of its own.
 */
#[AllowMockObjectsWithoutExpectations]
final class TaskHandlerTwoLaunchesAtOnceTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private string $file;

    /** @var list<SqliteConnection> */
    private array $connections = [];

    protected function setUp(): void
    {
        $this->file = $this->createTemporaryDirectory('two-launches') . '/tabularr.db';
        $setup = $this->connect(5000);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($setup);
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        (new RuntimeSchema())->ensure($setup);
        // A library scan runs for hours, so every launch behind it waits.
        StoredRuns::open($setup);
        self::assertTrue($setup->exec(sprintf(
            "INSERT INTO stored_runs (id, task_key, status, target_paths_json, trigger_source, origin, options_json, worker_pid, started_at)
             VALUES (1, '%s', 'running', '[\"/media/Movies\",\"/media/Series\"]', 'scan-all', 'scan-all', '{\"scan_gates\":\"scan\"}', %d, CURRENT_TIMESTAMP)",
            TaskKeys::scan('scan'),
            getmypid(),
        )));
    }

    protected function tearDown(): void
    {
        foreach ($this->connections as $connection) {
            $connection->close();
        }
    }

    public function testTwoLaunchesThatFindNoWaitingScanAtOnceLeaveOne(): void
    {
        $first = $this->connect(5000);
        $second = $this->connect(20);
        $other = $this->handler($second);
        $otherAnswer = null;
        $fired = false;
        // The second launch runs while the first is about to queue its scan, as another worker's can.
        $first->setAuthorizer(function (int $action, ?string $table) use (&$fired, &$otherAnswer, $other): int {
            if ($action === SQLite3::INSERT && $table === 'jobs' && !$fired) {
                $fired = true;
                $otherAnswer = $other->launch(self::sonarr('/media/Series/Show B'));
            }

            return SQLite3::OK;
        });

        $firstJob = self::jobIdOf($this->handler($first)->launch(self::sonarr('/media/Series/Show A')));
        $first->setAuthorizer(null);
        self::assertTrue($fired);
        self::assertInstanceOf(Result::class, $otherAnswer);
        // A launch that met the first one's write waits for it, as the second worker's would, and then
        // finds the scan it queued.
        $secondJob = $otherAnswer->isSuccess() ? self::jobIdOf($otherAnswer) : self::jobIdOf($other->launch(self::sonarr('/media/Series/Show B')));

        self::assertSame(1, Cast::toInt($first->querySingle("SELECT COUNT(*) FROM jobs WHERE status = 'queued'")), 'One scan waits.');
        self::assertSame($firstJob, $secondJob);
        self::assertSame(2, Cast::toInt($first->querySingle('SELECT COUNT(*) FROM scan_owed_folders WHERE job_id = ' . $firstJob)));
    }

    /** @return array<string, mixed> */
    private static function sonarr(string $folder): array
    {
        return ['task_key' => TaskKeys::scan('scan'), 'trigger_source' => 'sonarr', 'writer_handover' => true, 'options' => [], 'target_paths' => [$folder]];
    }

    /** @param Result<mixed> $launched */
    private static function jobIdOf(Result $launched): int
    {
        return Cast::toInt(Cast::toStringKeyedArray(self::assertSucceeded($launched))['job_id'] ?? 0);
    }

    private function connect(int $busyMs): SqliteConnection
    {
        $db = new SqliteConnection($this->file);
        $db->busyTimeout($busyMs);
        $db->exec('PRAGMA journal_mode = WAL');
        self::assertTrue($db->exec("ATTACH DATABASE '" . SqliteConnection::escapeString(dirname($this->file) . '/runtime.db') . "' AS runtime"));
        $this->connections[] = $db;

        return $db;
    }

    /** A worker's launch door on its own connection. */
    private function handler(SqliteConnection $db): TaskHandler
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();
        $results = new ResultHandler($logger);
        $registry = new TaskRegistry();
        $queue = new TaskQueueRepository($main, $factory, $logger, $registry, $results, sameFile: new SameFileOnDisk(null));
        $lifecycle = new TaskJobLifecycleRepository(new SystemMonotonicClock(), $main, $factory, $logger, $queue, new JobListedFileRepository($main, $factory, $logger), self::createStub(TaskEndNotifier::class), StoppedRunLogs::inDirectory(), self::createStub(StoppedRunEvent::class), self::createStub(\App\Tasks\Execution\Support\ClosingRunUpdate::class), self::createStub(\App\Tasks\Jobs\UnfinishedFirstScans::class));
        $gate = self::createStub(QueuedJobGate::class);
        $gate->method('claimNextEligible')->willReturn(null);
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturn(4);
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishJobQueued')->willReturn(Result::success());

        return new TaskHandler(
            $registry,
            new TaskJobRepository(new SystemMonotonicClock(), $main, $factory, $logger, $results, $registry),
            $lifecycle,
            $queue,
            self::createStub(TaskPresetRepository::class),
            self::createStub(TaskWorkerLauncher::class),
            self::createStub(MediaFileRepository::class),
            $results,
            $logger,
            $publisher,
            $config,
            $gate,
            new TaskToolPreflight(ToolAvailabilityFactory::configured()),
            new TaskConnectionPreflight(StubConnectionRegistry::allScanProviders()->providers()),
            TaskFirstScanGateFactory::none(),
            LibraryPathGuardFactory::withRoots(['/media/Movies', '/media/Series'], ['/work/Downloads']),
            FixedWritePolicy::readAndWrite(),
            new LaunchOptionSanitizer($logger),
            self::createStub(WorkFolderService::class),
            new ScanFoldersOwedRepository($main, $factory, $logger, $registry, $results, new SameFileOnDisk(null)),
        );
    }
}
