<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Core\Database\SqliteRunnerFactory;
use App\Core\Events\EventRecorder;
use App\Core\Logging\LiveLogSink;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\History\JobListedFileRepository;
use App\Tasks\Execution\Support\StoppedRunEvent;
use App\Tasks\Execution\Support\TaskEndNotifier;
use App\Tasks\Execution\Support\TaskRunEventRecorder;
use App\Tasks\Execution\TaskJobLifecycle;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Process\NoSuchProcess;
use Tests\Support\Tasks\CreatesMigratedJobDatabase;
use Tests\Support\Tasks\StoppedRunLogs;
use Tests\Support\Tasks\TaskKeys;

/**
 * A command-line scan or batch task opens its run as running, so no drain can claim the run
 * and start a second worker for it while the command is about to run it.
 *
 * The test holds the command right after its run's row is written, which is where a slow disk
 * or a busy machine can hold it, and lets a drain claim the run and that drain's worker reach
 * its own claim in that moment. A run created as queued and marked running a moment later lets
 * both claims through, so the worker runs the run while the command runs it too.
 */
final class CliRunOpensRunningTest extends TestCase
{
    use CreatesMigratedJobDatabase;

    private string|false $jobIdBefore = false;

    protected function setUp(): void
    {
        $this->jobIdBefore = getenv('TASK_JOB_ID');
        $this->createJobDatabase();
        $this->db->enableExceptions(false);
    }

    protected function tearDown(): void
    {
        $this->closeJobDatabase();
        putenv($this->jobIdBefore === false ? 'TASK_JOB_ID' : 'TASK_JOB_ID=' . $this->jobIdBefore);
    }

    public function testNoDrainCanClaimACommandLineRunWhileTheCommandOpensIt(): void
    {
        $factory = new SqliteRunnerFactory();
        $resultHandler = new ResultHandler($this->logger);
        $queue = new TaskQueueRepository($this->library, $factory, $this->logger, new TaskRegistry(), resultHandler: $resultHandler, sameFile: new \App\Core\Files\SameFileOnDisk(null));
        $claims = [];
        $repository = new class (
            new SystemMonotonicClock(),
            $this->library,
            $factory,
            $this->logger,
            $queue,
            new JobListedFileRepository($this->library, $factory, $this->logger),
            self::createStub(TaskEndNotifier::class),
            StoppedRunLogs::inDirectory(),
            self::createStub(StoppedRunEvent::class),
            self::createStub(\App\Tasks\Execution\Support\ClosingRunUpdate::class),
            self::createStub(\App\Tasks\Jobs\UnfinishedFirstScans::class),
        ) extends TaskJobLifecycleRepository {
            /** @var ?\Closure(int): void */
            public ?\Closure $afterCreate = null;

            public function createJob(array $payload): Result
            {
                $created = parent::createJob($payload);
                if ($created->isSuccess() && $this->afterCreate !== null) {
                    ($this->afterCreate)((int) $created->getValue());
                }

                return $created;
            }
        };
        $repository->afterCreate = static function (int $jobId) use ($queue, $repository, &$claims): void {
            // A drain claims the run for a worker it starts, and that worker claims it in turn.
            $claims['drain'] = $queue->claimQueuedJob($jobId, NoSuchProcess::PID, [], ProcessIdentity::none())->getValue();
            $claims['worker'] = $repository->markClaimedRunning($jobId)->getValue();
        };

        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishTaskEvent')->willReturn(Result::success());
        $lifecycle = new TaskJobLifecycle(
            $repository,
            $publisher,
            $resultHandler,
            $this->logger,
            new TaskRegistry(),
            new TaskRunEventRecorder(self::createStub(EventRecorder::class), self::createStub(TaskEndNotifier::class), self::createStub(\App\Library\Paths\TitlePathResolver::class)),
            new LiveLogSink(new SystemMonotonicClock(), $this->directory . '/live'),
            self::createStub(\App\Tasks\Execution\AwaitedOutages::class),
            self::createStub(\App\Tasks\Jobs\RunFolderHold::class),
        );

        $opened = $lifecycle->openCliJob(TaskKeys::scan('scan'), ['/media/tv']);

        self::assertTrue($opened->isSuccess(), $opened->getMessage());
        self::assertSame(['drain' => false, 'worker' => 0], $claims, 'no drain and no worker may claim a run the command opened');
        $row = $this->db->querySingle('SELECT status, worker_pid, started_at IS NOT NULL AS started FROM jobs WHERE id = ' . (int) $opened->getValue(), true);
        self::assertIsArray($row);
        self::assertSame('running', $row['status']);
        self::assertSame(getmypid(), $row['worker_pid'], 'the run names the command as its worker from the start');
        self::assertSame(1, $row['started']);
    }
}
