<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Core\Events\EventRecorder;
use App\Core\Events\EventType;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultSnapshot;
use App\Tasks\Execution\Models\TaskRunSummary;
use App\Tasks\Execution\Models\TaskTerminalVerdict;
use App\Tasks\Execution\Support\TaskRunEventRecorder;
use App\Tasks\Execution\TaskJobLifecycle;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/**
 * A CLI-owned job ends the way a worker-run job does: the same job row, the closing line at
 * 100 percent, and the same Events page row.
 */
final class TaskJobLifecycleTest extends TestCase
{
    use \Tests\Support\Temp\CreatesTemporaryDirectories;

    /** @var list<array<mixed>> */
    private array $opened = [];
    /** @var list<array{int, int}> */
    private array $attachedPids = [];
    /** @var list<int> */
    private array $running = [];
    /** @var list<array{string, int, string}> */
    private array $openingProgress = [];
    /** @var list<array{int, string}> */
    private array $swept = [];

    public function testCliOpeningPersistsThePayloadAndAnnouncesItsIdentity(): void
    {
        $result = $this->lifecycle()->openCliJob(TaskKeys::scan('scan'), ['/media/tv', '/media/movies'], 'manual', ['run_all' => true]);
        self::assertTrue($result->isSuccess());
        self::assertSame(9, $result->getValue());
        self::assertSame('9', getenv('TASK_JOB_ID'));
        self::assertSame([[
            'preset_snapshots' => [], 'task_key' => TaskKeys::scan('scan'), 'status' => 'running', 'worker' => getmypid(),
            'target_paths' => ['/media/tv', '/media/movies'], 'trigger_source' => 'manual', 'options' => ['run_all' => true],
            'result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::System)->toArray(), 'result_columns' => [],
        ]], $this->opened);
        // The run is written running with this process as its worker, so nothing marks it later.
        self::assertSame([], $this->running);
        self::assertSame([], $this->attachedPids);
        self::assertSame([['running', 5, 'CLI task started.']], $this->openingProgress);
        self::assertSame([9, 'running', 5, '/media/tv', TaskKeys::scan('scan'), 'manual'], [
            $this->published[0]['task_job_id'], $this->published[0]['status'], $this->published[0]['percent'],
            $this->published[0]['current_file'], $this->published[0]['task_key'], $this->published[0]['trigger_source'],
        ]);
    }

    public function testFinalizationRetainsEveryIndependentResultCount(): void
    {
        $summary = new TaskRunSummary(total: 6, evaluated: 4, failed: 1, skipped: 1, changed: 0, matched: 3, wouldChange: 2, scopeFileCount: 9);
        self::assertTrue($this->lifecycle()->finalize(9, TaskKeys::scan('scan'), ['/media/tv'], TaskTerminalVerdict::fromOutcome($summary), $summary, 'manual')->isSuccess());
        self::assertSame([[
            'total' => 6, 'evaluated' => 4, 'failed' => 1, 'skipped' => 1, 'deferred' => 0, 'changed' => 0,
            'matched' => 3, 'would_change' => 2, 'scope_file_count' => 9,
        ]], $this->counts);
        self::assertSame('/media/tv', $this->published[0]['current_file']);
        self::assertSame('manual', $this->published[0]['trigger_source']);
    }

    /** A system count's new items are stored with the run, so its bar reads them as added. */
    public function testASystemCountStoresItsAddedItems(): void
    {
        $outcome = new SystemTaskOutcome('', count: new SystemTaskCount(8, 3181, 'file', 'files', 'changed', added: 3));
        self::assertTrue($this->lifecycle()->finalize(9, TaskKeys::scan('scan'), [], TaskTerminalVerdict::fromOutcome($outcome), $outcome)->isSuccess());
        self::assertSame([['total' => 3181, 'evaluated' => 3181, 'failed' => 0, 'changed' => 8, 'matched' => 3]], $this->counts);
    }

    /** @var list<array{0: int, 1: string, 2: ?string}> */
    private array $finished = [];

    /** @var list<array{0: string, 1: int, 2: string}> */
    private array $progress = [];

    /** @var list<array<string, mixed>> */
    private array $published = [];

    /** @var list<array{type: string, message: string}> */
    private array $events = [];

    /** @var list<array<mixed>> */
    private array $counts = [];

    private string $label = '';

    private string|false $jobIdBefore = false;

    protected function setUp(): void
    {
        $this->jobIdBefore = getenv('TASK_JOB_ID');
    }

    /**
     * Opening a job publishes its id to the process environment, which outlives the test.
     * Left set, a later test's real logger writes that job's live file under its own data
     * root.
     */
    protected function tearDown(): void
    {
        putenv($this->jobIdBefore === false ? 'TASK_JOB_ID' : 'TASK_JOB_ID=' . $this->jobIdBefore);
    }

    public function testAnIncompleteScopeKeepsItsMessageAndClosesAtOneHundred(): void
    {
        $summary = new TaskRunSummary(
            total: 4,
            evaluated: 4,
            failed: 0,
            skipped: 0,
            changed: 1,
            closingSentence: 'Completed, but 1 folder could not be read.',
            scopeIncomplete: true,
        );

        self::assertTrue($this->lifecycle()->finalize(9, TaskKeys::scan('scan'), ['/media/tv'], TaskTerminalVerdict::fromOutcome($summary), $summary)->isSuccess());

        self::assertSame([[9, 'completed', 'Completed, but 1 folder could not be read.']], $this->finished);
        self::assertSame([['completed', 100, 'Completed, but 1 folder could not be read.']], $this->progress);
        self::assertSame(100, $this->published[0]['percent']);
        self::assertSame(4, $this->counts[0]['total']);
        self::assertSame(1, $this->counts[0]['changed']);
        self::assertSame(EventType::TaskFinished->value, $this->events[0]['type']);
    }

    public function testACleanRunKeepsNoMessageOnTheJob(): void
    {
        $summary = new TaskRunSummary(total: 2, evaluated: 2, failed: 0, skipped: 0, changed: 2);

        self::assertTrue($this->lifecycle()->finalize(9, TaskKeys::scan('scan'), [], TaskTerminalVerdict::fromOutcome($summary), $summary)->isSuccess());

        self::assertSame([[9, 'completed', null]], $this->finished);
        self::assertSame([[9, 'completed']], $this->swept);
        self::assertSame(100, $this->published[0]['percent']);
        self::assertNull($this->published[0]['current_file']);
    }

    public function testTheCurrentPidCanBeAttachedToAnExistingJob(): void
    {
        $result = $this->lifecycle()->attachWorkerPid(17);
        self::assertTrue($result->isSuccess());
        self::assertSame([[17, getmypid()]], $this->attachedPids);
    }

    /** A failure the CLI caught closes at 100 like the worker's, not at 0, and is named on the Events page. */
    /**
     * A failed run records its failure, and its closing event carries the percent its row
     * kept, which the repository leaves as the run reached it.
     */
    public function testAFailedRunRecordsAFailureAndClosesAtThePercentItReached(): void
    {
        self::assertTrue($this->lifecycle(storedPercent: 61)->finalize(9, TaskKeys::scan('scan'), [], TaskTerminalVerdict::failed('CLI task failed: boom'))->isSuccess());

        self::assertSame([[9, 'failed', 'CLI task failed: boom']], $this->finished);
        self::assertSame([['failed', 100, 'CLI task failed: boom']], $this->progress);
        self::assertSame(61, $this->published[0]['percent'] ?? null);
        self::assertSame(
            [['type' => EventType::TaskFailed->value, 'message' => sprintf("'%s' failed.", $this->label)]],
            $this->events,
        );
    }

    public function testOpeningACliJobRecordsItsStart(): void
    {
        $result = $this->lifecycle()->openCliJob(TaskKeys::scan('scan'), ['/media/tv']);

        self::assertTrue($result->isSuccess());
        self::assertSame(
            [['type' => EventType::TaskStarted->value, 'message' => sprintf("Started '%s' on 1 folder.", $this->label)]],
            $this->events,
        );
    }

    /**
     * A command-line run on files records their folders as its targets, and its start names the
     * files it was started on, because the Events page says what the person ran it on.
     */
    public function testACliRunOnFilesNamesTheFilesItStartedOn(): void
    {
        $folder = $this->createTemporaryDirectory('cli-files');
        touch($folder . '/a.mkv');
        touch($folder . '/b.mkv');

        $result = $this->lifecycle()->openCliJob(TaskKeys::scan('scan'), [$folder], startedOn: [$folder . '/a.mkv', $folder . '/b.mkv']);

        self::assertTrue($result->isSuccess());
        self::assertSame(
            [['type' => EventType::TaskStarted->value, 'message' => sprintf("Started '%s' on 2 files.", $this->label)]],
            $this->events,
        );
    }

    private function lifecycle(?int $storedPercent = null): TaskJobLifecycle
    {
        $registry = new TaskRegistry();
        $definition = $registry->get(TaskKeys::scan('scan'));
        self::assertNotNull($definition);
        $this->label = $definition->getLabel();

        $repository = self::createStub(TaskJobLifecycleRepository::class);
        $repository->method('storedPercent')->willReturn($storedPercent);
        $repository->method('createJob')->willReturnCallback(function (array $payload): Result {
            $snapshot = $payload['result_snapshot'] ?? null;
            $payload['result_snapshot'] = $snapshot instanceof TaskResultSnapshot ? $snapshot->toArray() : $snapshot;
            if (($payload['worker'] ?? null) instanceof ProcessIdentity) {
                $payload['worker'] = $payload['worker']->pid;
            }
            $this->opened[] = $payload;
            return Result::successWithInt(9);
        });
        $repository->method('markRunning')->willReturnCallback(function (int $id): Result {
            $this->running[] = $id;
            return Result::successWithInt(1, '', LogLevel::Debug);
        });
        $repository->method('updateWorkerPid')->willReturnCallback(function (int $id, ProcessIdentity $worker): Result {
            $this->attachedPids[] = [$id, $worker->pid];
            return Result::successWithInt(1, '', LogLevel::Debug);
        });
        $repository->method('finalizeUnresolvedJobFiles')->willReturnCallback(function (int $jobId, string $status): Result {
            $this->swept[] = [$jobId, $status];
            return Result::successWithInt(0, '', LogLevel::Debug);
        });
        $repository->method('updateResultSnapshot')->willReturn(Result::successWithInt(1, '', LogLevel::Debug));
        $repository->method('updateResultCounts')->willReturnCallback(function (int $jobId, array $counts): Result {
            $this->counts[] = $counts;
            return Result::successWithInt(1, '', LogLevel::Debug);
        });
        $repository->method('markFinished')->willReturnCallback(function (int $jobId, string $status, ?string $error = null): Result {
            $this->finished[] = [$jobId, $status, $error];
            return Result::successWithInt(1, '', LogLevel::Debug);
        });
        $repository->method('updateProgress')->willReturnCallback(function (int $jobId, string $status, int $percent, string $message): Result {
            if ($status === 'running') {
                $this->openingProgress[] = [$status, $percent, $message];
            }
            if ($percent !== 5) {
                $this->progress[] = [$status, $percent, $message];
            }
            return Result::successWithInt(1, '', LogLevel::Debug);
        });

        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishTaskEvent')->willReturnCallback(function (int $jobId, MercureEvent $event): Result {
            $this->published[] = $event->toArray();
            return Result::success('', LogLevel::Debug);
        });

        $recorder = self::createStub(EventRecorder::class);
        $recorder->method('record')->willReturnCallback(function (EventType $type, string $message): void {
            $this->events[] = ['type' => $type->value, 'message' => $message];
        });

        $logger = self::createStub(LoggerInterface::class);

        return new TaskJobLifecycle(
            $repository,
            $publisher,
            new ResultHandler($logger),
            $logger,
            $registry,
            new TaskRunEventRecorder($recorder, self::createStub(\App\Tasks\Execution\Support\TaskEndNotifier::class), self::createStub(\App\Library\Paths\TitlePathResolver::class)),
            new \App\Core\Logging\LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), sys_get_temp_dir() . '/live-log-test'),
            self::createStub(\App\Tasks\Execution\AwaitedOutages::class),
            self::createStub(\App\Tasks\Jobs\RunFolderHold::class),
        );
    }
}
