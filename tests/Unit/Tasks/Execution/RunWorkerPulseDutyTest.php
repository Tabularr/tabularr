<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LiveLogSink;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\ProcessPresence;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\Events\TaskWorkerEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultSnapshot;
use App\Tasks\Execution\RunWorkerPulseDuty;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\System\RereadMediaInfoSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The background runner tells an open Task Dashboard whether each running run's worker still
 * works. On the live server on 2026-11-28 a card said "no update for 3m" while Sync Recent
 * Changes read thousands of titles and logged debug lines nobody saw, and a person took the
 * run for hung. A run that logged any line lately works, one that wrote nothing for the
 * silent limit may be stuck, and one whose worker is gone may be stuck at once. On real SQLite.
 */
final class RunWorkerPulseDutyTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const int NOW = 1_795_300_000;

    private SqliteConnection $db;
    private TaskJobRepository $jobs;
    private TaskJobLifecycleRepository $lifecycle;
    private LiveLogSink $liveLog;
    private SettableMonotonicClock $clock;
    /** @var array<int, ProcessPresence> what the process table says of each run's worker, by run */
    private array $presence = [];
    /** @var list<array<string, mixed>> */
    private array $published = [];
    /** @var list<array{int, mixed, mixed, mixed}> the closing progress events, as job, status, percent, and message */
    private array $closings = [];
    /** @var array<int, true> the pids whose process is stopped */
    private array $stopped = [];
    /** The time now in seconds since the epoch, as the duty reads it. */
    private int $now = self::NOW;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        self::assertTrue($this->db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $logger = new SpyLogger();
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        (new RuntimeSchema())->ensure($this->db);
        $factory = new SqliteRunnerFactory();
        $handler = new ResultHandler($logger);
        $this->jobs = new TaskJobRepository(new \App\Core\Utils\SystemMonotonicClock(), $main, $factory, $logger, taskRegistry: new TaskRegistry(), resultHandler: $handler);
        $this->lifecycle = new TaskJobLifecycleRepository(new \App\Core\Utils\SystemMonotonicClock(), $main, $factory, $logger, new TaskQueueRepository($main, $factory, $logger, new TaskRegistry(), resultHandler: $handler, sameFile: new \App\Core\Files\SameFileOnDisk(null)), new \App\Tasks\Execution\History\JobListedFileRepository($main, $factory, $logger), self::createStub(\App\Tasks\Execution\Support\TaskEndNotifier::class), \Tests\Support\Tasks\StoppedRunLogs::inDirectory(), self::createStub(\App\Tasks\Execution\Support\StoppedRunEvent::class), self::createStub(\App\Tasks\Execution\Support\ClosingRunUpdate::class), self::createStub(\App\Tasks\Jobs\UnfinishedFirstScans::class));
        $this->liveLog = new LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->createTemporaryDirectory('pulse-live'));
        $this->clock = new SettableMonotonicClock();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** A run whose row stood still for 20 minutes while it logged a debug line a moment ago works. */
    public function testARunThatLoggedAnyLineLatelyIsWorkingWhateverItsRowSays(): void
    {
        $id = $this->seedRunning(rowQuietSeconds: 1200);
        self::assertTrue(touch($this->liveLog->activeFile($id), self::NOW - 4));

        self::assertTrue($this->duty()->tick()->isSuccess());

        self::assertSame([['task_job_id' => $id, 'worker' => 'working', 'quiet_seconds' => 4]], $this->pulses());
    }

    /** A run whose row moved lately works, though it logged nothing. */
    public function testARunWhoseRowMovedLatelyIsWorking(): void
    {
        $id = $this->seedRunning(rowQuietSeconds: 30);

        self::assertTrue($this->duty()->tick()->isSuccess());

        self::assertSame([['task_job_id' => $id, 'worker' => 'working', 'quiet_seconds' => 30]], $this->pulses());
    }

    /** A worker that wrote nothing at all for the silent limit, such as one that was stopped, may be stuck. */
    public function testARunThatWroteNothingForTheSilentLimitIsSilent(): void
    {
        $limit = SettingsRegistry::RUN_WORKER_SILENT_LIMIT_SECONDS;
        $working = $this->seedRunning(rowQuietSeconds: $limit + 600);
        self::assertTrue(touch($this->liveLog->activeFile($working), self::NOW - $limit + 1));
        $silent = $this->seedRunning(rowQuietSeconds: $limit + 600);
        self::assertTrue(touch($this->liveLog->activeFile($silent), self::NOW - $limit));

        self::assertTrue($this->duty()->tick()->isSuccess());

        self::assertSame([
            ['task_job_id' => $working, 'worker' => 'working', 'quiet_seconds' => $limit - 1],
            ['task_job_id' => $silent, 'worker' => 'silent', 'quiet_seconds' => $limit],
        ], $this->pulses());
    }

    /** A worker whose process is gone may be stuck at once, however lately it wrote. */
    public function testARunWhoseWorkerIsGoneSaysSoAtOnce(): void
    {
        $id = $this->seedRunning(rowQuietSeconds: 2);
        $this->presence[$id] = ProcessPresence::Gone;

        self::assertTrue($this->duty()->tick()->isSuccess());

        self::assertSame([['task_job_id' => $id, 'worker' => 'gone', 'quiet_seconds' => 2]], $this->pulses());
    }

    /**
     * A worker whose process is stopped, as by SIGSTOP, runs no code, so its run may be stuck at
     * once rather than after the silent limit. On guest 565 on 2026-11-28 a stopped worker read
     * as working for minutes, because it had written its row a moment before it was stopped.
     */
    public function testARunWhoseWorkerIsStoppedSaysSoAtOnce(): void
    {
        $stopped = $this->seedRunning(rowQuietSeconds: 2);
        $working = $this->seedRunning(rowQuietSeconds: 2);
        $this->stopped[$stopped + 1000] = true;

        self::assertTrue($this->duty()->tick()->isSuccess());

        self::assertSame([
            ['task_job_id' => $stopped, 'worker' => 'stopped', 'quiet_seconds' => 2],
            ['task_job_id' => $working, 'worker' => 'working', 'quiet_seconds' => 2],
        ], $this->pulses());
    }

    /** A run asked to stop is still running and gets its pulse, and a queued or finished run gets none. */
    public function testOnlyRunsWhoseWorkerStartedAndHasNotEndedThemArePulsed(): void
    {
        $canceling = $this->seedRunning(rowQuietSeconds: 10);
        $this->db->exec("UPDATE jobs SET status = 'cancel_requested' WHERE id = " . $canceling);
        $finished = $this->seedRunning(rowQuietSeconds: 10);
        $this->db->exec("UPDATE jobs SET status = 'completed' WHERE id = " . $finished);
        $queued = $this->lifecycle->createJob(['result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation), 'task_key' => TaskKeys::of(RereadMediaInfoSystemTask::class), 'target_paths' => ['/media/a.mkv']]);
        self::assertTrue($queued->isSuccess());

        self::assertTrue($this->duty()->tick()->isSuccess());

        self::assertSame([['task_job_id' => $canceling, 'worker' => 'working', 'quiet_seconds' => 10]], $this->pulses());
    }

    /**
     * A run the reaper ended gets one closing progress event, so its card leaves Active Now, while
     * a run that still runs gets none. On guest 565 on 2026-11-28 the reaper failed a run one
     * second after its worker was killed and published nothing, so the card said Running and
     * that its stopped worker may be stuck until the page was loaded again.
     */
    public function testARunThatEndedSinceTheLastPassGetsItsClosingEventOnce(): void
    {
        $reaped = $this->seedRunning(rowQuietSeconds: 5);
        $running = $this->seedRunning(rowQuietSeconds: 5);
        $duty = $this->duty();
        self::assertTrue($duty->tick()->isSuccess());
        $this->db->exec("UPDATE jobs SET status = 'failed', percent = 10, error_message = 'The task stopped.' WHERE id = " . $reaped);

        $this->clock->advance((float) SettingsRegistry::RUN_WORKER_PULSE_SECONDS);
        self::assertTrue($duty->tick()->isSuccess());
        $this->clock->advance((float) SettingsRegistry::RUN_WORKER_PULSE_SECONDS);
        self::assertTrue($duty->tick()->isSuccess());

        self::assertSame([[$reaped, 'failed', 10, 'The task stopped.']], $this->closings);
        self::assertSame([$reaped, $running, $running, $running], array_column($this->pulses(), 'task_job_id'));
    }

    /**
     * A run that started and ended between two passes was never pulsed, so when its own end event
     * is lost while the Task Dashboard stays connected, only this pass can close its card. Each
     * pass closes every run that ended since the one before it, once, and leaves a run that ended
     * earlier alone.
     */
    public function testARunThatStartedAndEndedBetweenTwoPassesGetsItsClosingEventOnce(): void
    {
        $earlier = $this->seedEnded(endedAgoSeconds: 2 * SettingsRegistry::RUN_WORKER_PULSE_SECONDS, status: 'completed');
        $duty = $this->duty();
        self::assertTrue($duty->tick()->isSuccess());
        self::assertSame([], $this->closings, 'a run that ended before the pass that came first is left alone');

        $this->now += SettingsRegistry::RUN_WORKER_PULSE_SECONDS;
        $short = $this->seedEnded(endedAgoSeconds: 4, status: 'completed');
        $canceled = $this->seedEnded(endedAgoSeconds: 3, status: 'canceled');
        $this->clock->advance((float) SettingsRegistry::RUN_WORKER_PULSE_SECONDS);
        self::assertTrue($duty->tick()->isSuccess());
        $this->now += SettingsRegistry::RUN_WORKER_PULSE_SECONDS;
        $this->clock->advance((float) SettingsRegistry::RUN_WORKER_PULSE_SECONDS);
        self::assertTrue($duty->tick()->isSuccess());

        self::assertEqualsCanonicalizing([[$short, 'completed', 100, 'Done.'], [$canceled, 'canceled', 100, 'Done.']], $this->closings);
        self::assertNotContains($earlier, array_column($this->closings, 0));
        self::assertSame([], $this->pulses(), 'an ended run gets no pulse');
    }

    /** A run that ended in the same second as a pass is closed by that pass or the next, and only once. */
    public function testARunThatEndedInThePassSecondIsClosedOnce(): void
    {
        $duty = $this->duty();
        self::assertTrue($duty->tick()->isSuccess());
        $ended = $this->seedEnded(endedAgoSeconds: 0, status: 'failed');

        foreach ([1, 2] as $pass) {
            $this->now += SettingsRegistry::RUN_WORKER_PULSE_SECONDS;
            $this->clock->advance((float) SettingsRegistry::RUN_WORKER_PULSE_SECONDS);
            self::assertTrue($duty->tick()->isSuccess(), 'pass ' . $pass);
        }

        self::assertSame([$ended], array_column($this->closings, 0));
    }

    public function testAPassWaitsForItsPulseInterval(): void
    {
        $duty = $this->duty();
        self::assertSame(0, $duty->secondsUntilNextTick());
        self::assertTrue($duty->tick()->isSuccess());
        $this->clock->advance(5.0);

        self::assertSame(SettingsRegistry::RUN_WORKER_PULSE_SECONDS - 5, $duty->secondsUntilNextTick());
        self::assertTrue($duty->tick()->isNoOp());
    }

    private function duty(): RunWorkerPulseDuty
    {
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishTaskWorker')->willReturnCallback(function (TaskWorkerEvent $event): Result {
            $this->published[] = $event->toArray();

            return Result::success();
        });
        $publisher->method('publishTaskEvent')->willReturnCallback(function (int $jobId, \App\Realtime\Mercure\MercureEvent $event): Result {
            $payload = $event->toArray();
            $this->closings[] = [$jobId, $payload['status'] ?? null, $payload['percent'] ?? null, $payload['message'] ?? null];

            return Result::success();
        });

        return new RunWorkerPulseDuty(
            $this->jobs,
            $this->liveLog,
            $publisher,
            new \App\Tasks\Execution\Support\ClosingRunUpdate($this->jobs, $publisher, new ResultHandler(new SpyLogger())),
            $this->clock,
            new ResultHandler(new SpyLogger()),
            fn(ProcessIdentity $worker): ProcessPresence => $this->presence[$this->jobOf($worker)] ?? ProcessPresence::Running,
            fn(): int => $this->now,
            fn(int $pid): bool => isset($this->stopped[$pid]),
        );
    }

    /** @return list<array{task_job_id: mixed, worker: mixed, quiet_seconds: mixed}> */
    private function pulses(): array
    {
        return array_map(static fn(array $event): array => [
            'task_job_id'   => $event['task_job_id'],
            'worker'        => $event['worker'],
            'quiet_seconds' => $event['quiet_seconds'],
        ], $this->published);
    }

    /** Each seeded run's worker has a pid of its own, 1000 above the run's id. */
    private function jobOf(ProcessIdentity $worker): int
    {
        return $worker->pid - 1000;
    }

    /** A run that ran and ended `$endedAgoSeconds` before the time now, with the line "Done.". */
    private function seedEnded(int $endedAgoSeconds, string $status): int
    {
        $id = $this->seedRunning(rowQuietSeconds: $endedAgoSeconds);
        $this->db->exec(sprintf(
            "UPDATE jobs SET status = '%s', percent = 100, latest_log_line = 'Done.', finished_at = '%s' WHERE id = %d",
            $status,
            DbClock::fromTimestamp($this->now - $endedAgoSeconds),
            $id,
        ));

        return $id;
    }

    private function seedRunning(int $rowQuietSeconds): int
    {
        $created = $this->lifecycle->createJob(['result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation), 'task_key' => TaskKeys::of(RereadMediaInfoSystemTask::class), 'target_paths' => ['/media/a.mkv']]);
        self::assertTrue($created->isSuccess());
        $id = $created->getValue();
        self::assertTrue($this->lifecycle->markRunning($id)->isSuccess());
        self::assertTrue($this->lifecycle->updateWorkerPid($id, new ProcessIdentity($id + 1000, 'mark'))->isSuccess());
        $this->db->exec(sprintf("UPDATE jobs SET updated_at = '%s' WHERE id = %d", DbClock::fromTimestamp($this->now - $rowQuietSeconds), $id));

        return $id;
    }
}
