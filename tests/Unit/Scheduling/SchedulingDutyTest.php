<?php

declare(strict_types=1);

namespace Tests\Unit\Scheduling;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionTypeChangePurge;
use App\Core\Background\RunnerStartupWait;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Scheduling\IdleMemoryReleaser;
use App\Scheduling\Models\Schedule;
use App\Scheduling\Models\ScheduleCadence;
use App\Scheduling\RemovedTaskSchedules;
use App\Scheduling\ScheduledTaskLauncher;
use App\Scheduling\ScheduleRepository;
use App\Scheduling\ScheduleSeeder;
use App\Scheduling\SchedulingDuty;
use App\Scheduling\TitleTagSyncSchedules;
use App\Scheduling\TitleTagSyncScheduleSkips;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\System\SyncTitleTagsSystemTask;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Tests\Support\Tasks\TaskKeys;

/**
 * Exercises the per-schedule decision in SchedulingDuty::fireDue(). Fires,
 * overlap-skip, and no-op-launch. Against a real ScheduleRepository so the DB
 * effect (markFired vs advanceNextDue) is asserted, not mocked.
 *
 * The duty was SchedulerRunner, a process of its own. Its lease, loop and recycle
 * moved to BackgroundRunner (see BackgroundRunnerTest); these decisions did not
 * change at all, which is what the untouched assertions below are asserting.
 */
final class SchedulingDutyTest extends TestCase
{
    use \Tests\Support\AssertsResults;
    use \Tests\Support\Temp\CreatesTemporaryDirectories;

    private SqliteConnection $db;
    private ScheduleRepository $repository;
    private TitleTagSyncScheduleSkips $tagSyncSkips;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec(
            "CREATE TABLE schedules (
                id                INTEGER PRIMARY KEY AUTOINCREMENT,
                schedule_name     TEXT    NOT NULL,
                kind              TEXT    NOT NULL DEFAULT 'user',
                system_key        TEXT    UNIQUE,
                task_key           TEXT    NOT NULL,
                preset_id         INTEGER,
                options_json      TEXT    NOT NULL DEFAULT '{}',
                options_version   INTEGER NOT NULL DEFAULT 0,
                name_kind         TEXT,
                name_prefix       TEXT    NOT NULL DEFAULT '',
                name_suffix       TEXT    NOT NULL DEFAULT '',
                target_paths_json TEXT    NOT NULL DEFAULT '[]',
                interval_value    INTEGER NOT NULL DEFAULT 1,
                interval_mode TEXT NOT NULL DEFAULT 'fixed',
                interval_unit     TEXT    NOT NULL DEFAULT 'days',
                anchor_time       TEXT,
                run_days          TEXT,
                start_date        TEXT,
                enabled           INTEGER NOT NULL DEFAULT 1,
                off_reason        TEXT,
                next_due_at       TEXT    NOT NULL,
                last_run_at       TEXT,
                last_job_id       INTEGER,
                created_at        TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at        TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",
        );
        $this->db->exec('CREATE TABLE schedule_task_presets (schedule_id INTEGER NOT NULL, position INTEGER NOT NULL, preset_id INTEGER NOT NULL, PRIMARY KEY (schedule_id, position), UNIQUE (schedule_id, preset_id))');
        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($this->db);
        $this->repository = new ScheduleRepository($libraryDb, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class), resultHandler: new \App\Core\Utils\ResultHandler(self::createStub(LoggerInterface::class)), );
        $this->db->exec('CREATE TABLE connections (id INTEGER PRIMARY KEY, name TEXT NOT NULL, enabled INTEGER NOT NULL DEFAULT 1, deleted_at TEXT)');
        $this->tagSyncSkips = new TitleTagSyncScheduleSkips(
            $this->repository,
            new ConnectionRepository($libraryDb, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class), self::createStub(ConnectionTypeChangePurge::class), new \App\Connections\Registry\ConnectionDataClearRepository($libraryDb, self::createStub(LoggerInterface::class), new SqliteRunnerFactory())),
        );
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testFiresAndStampsRunWhenNoPreviousJobActive(): void
    {
        $id = $this->insertSchedule();

        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        $launcher->expects(self::once())->method('launch')->willReturn(Result::successWithInt(77));

        $runner = $this->makeRunner($launcher, self::createStub(TaskJobRepository::class));
        $this->invokeFireDue($runner, $this->load($id));

        $schedule = $this->load($id);
        self::assertSame(77, $schedule->lastJobId);
        self::assertNotNull($schedule->lastRunAt);
    }

    /**
     * A connection's own tag sync waits, with no job, while its connection is disabled or deleted.
     */
    public function testATagSyncScheduleOfADisabledOrDeletedConnectionAdvancesWithoutARun(): void
    {
        $this->db->exec("INSERT INTO connections (id, name, enabled, deleted_at) VALUES (7, 'Sonarr 4K', 0, NULL), (8, 'Plex B', 1, '2026-07-01 00:00:00')");
        $cadence = new ScheduleCadence(30, ScheduleCadence::UNIT_MINUTES);
        $disabled = $this->repository->insertSystemSchedule(TitleTagSyncSchedules::keyFor(7), 'Sync Title Tags: Sonarr 4K', TaskKeys::of(SyncTitleTagsSystemTask::class), ['connection_ids' => [7]], $cadence, '2026-07-09 11:00:00')->getValue();
        $deleted = $this->repository->insertSystemSchedule(TitleTagSyncSchedules::keyFor(8), 'Sync Title Tags: Plex B', TaskKeys::of(SyncTitleTagsSystemTask::class), ['connection_ids' => [8]], $cadence, '2026-07-09 11:00:00')->getValue();

        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        $launcher->expects(self::never())->method('launch');
        $runner = $this->makeRunner($launcher, self::createStub(TaskJobRepository::class));
        foreach ([$disabled, $deleted] as $id) {
            $this->invokeFireDue($runner, $this->load($id));

            $after = $this->load($id);
            self::assertSame('2026-07-09 12:30:00', $after->nextDueAt, 'the due time moves to the next occurrence');
            self::assertNull($after->lastJobId);
            self::assertNull($after->lastRunAt);
            self::assertTrue($after->enabled, 'the row keeps its pause, which belongs to the user');
        }
        self::assertEquals(
            [$disabled => 'Skipped while Sonarr 4K is disabled.', $deleted => 'Skipped while Plex B is deleted.'],
            $this->tagSyncSkips->reasons()->getValue(),
        );
    }

    /** A schedule of a retired task advances with no launch, which would fail on every occurrence. */
    public function testAScheduleOfARetiredTaskAdvancesWithoutALaunch(): void
    {
        $retired = array_key_last(TaskRegistry::RETIRED_KEYS);
        $id = $this->repository->insertUserSchedule('Weekly check', $retired, null, [], [], new ScheduleCadence(30, ScheduleCadence::UNIT_MINUTES), true, '2026-07-09 11:00:00')->getValue();

        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        $launcher->expects(self::never())->method('launch');
        $this->invokeFireDue($this->makeRunner($launcher, self::createStub(TaskJobRepository::class)), $this->load($id));

        $after = $this->load($id);
        self::assertSame('2026-07-09 12:30:00', $after->nextDueAt);
        self::assertNull($after->lastJobId);
        self::assertTrue($after->enabled, 'the schedule stays as its owner left it');
        self::assertSame(
            [$id => 'Will not run: ' . TaskRegistry::RETIRED_KEYS[$retired] . ' is no longer a task.'],
            (new RemovedTaskSchedules(new TaskRegistry()))->reasons([$after]),
        );
    }

    /**
     * A person's schedule of a task that can no longer run on one is turned off on the next
     * pass, whether or not it is due, and it stays in the table with the reason on its row.
     */
    public function testAPassTurnsOffAPersonsScheduleOfATaskThatCanNoLongerRunOnOne(): void
    {
        $cadence = new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS);
        $due = $this->repository->insertUserSchedule('Nightly Remux', TaskKeys::of(\App\Tasks\User\Convert\Remux::class), null, [], ['/media/series'], $cadence, true, '2026-07-09 11:00:00')->getValue();
        $later = $this->repository->insertUserSchedule('Retime Later', TaskKeys::of(\App\Tasks\User\Subtitles\SyncSubtitleFiles::class), null, [], ['/media/series'], $cadence, true, '2099-01-01 03:00:00')->getValue();
        $kept = $this->repository->insertUserSchedule('Integrity Later', TaskKeys::of(\App\Tasks\User\Check\CheckVideoIntegrity::class), null, [], ['/media/series'], $cadence, true, '2099-01-01 03:00:00')->getValue();
        $retiredKey = array_key_last(TaskRegistry::RETIRED_KEYS);
        $retired = $this->repository->insertUserSchedule('Weekly check', $retiredKey, null, [], [], $cadence, true, '2099-01-01 03:00:00')->getValue();

        $seeder = self::createStub(ScheduleSeeder::class);
        $seeder->method('ensureSystemSchedules')->willReturn(Result::success());
        $releaser = self::createStub(IdleMemoryReleaser::class);
        $releaser->method('releaseIfIdle')->willReturn(Result::success());
        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        $launcher->expects(self::never())->method('launch');
        $logger = new \Tests\Support\Logging\SpyLogger();
        $registry = new TaskRegistry();
        $duty = new SchedulingDuty(
            new \Tests\Support\Clock\SettableMonotonicClock(0.0),
            $this->repository,
            $seeder,
            $launcher,
            self::createStub(TaskJobRepository::class),
            self::createStub(TaskHandler::class),
            $releaser,
            $this->tagSyncSkips,
            self::createStub(Config::class),
            self::createStub(ResultHandler::class),
            $logger,
            $this->automatic(),
            $this->scanSkips(self::createStub(TaskJobRepository::class)),
            $this->recentChangesSkips(),
            $this->detailedMediaInfoSkips(),
            \Tests\Support\Clock\ZonedScheduleClock::in(),
            $this->hydrator(),
            new RemovedTaskSchedules($registry),
            new \App\Scheduling\UnschedulableTaskSchedules($registry, self::createStub(\App\Tasks\Execution\TaskPresetRepository::class), self::createStub(ResultHandler::class), \Tests\Support\StubConnectionRegistry::allScanProviders()->providers()),
            $this->startupWaitOver(),
            time(),
        );

        self::assertTrue($duty->tick()->isSuccess());

        self::assertFalse($this->load($due)->enabled);
        self::assertFalse($this->load($later)->enabled, 'a schedule that is not due yet is turned off too');
        self::assertTrue($this->load($kept)->enabled, 'a schedule of a task that may run on one stays on');
        self::assertFalse($this->load($retired)->enabled, 'a schedule of a task that no longer exists is turned off too');
        self::assertSame('2026-07-09 11:00:00', $this->load($due)->nextDueAt, 'nothing else about the row changes');
        $warnings = array_values(array_filter($logger->entries, static fn(array $entry): bool => $entry['level'] === \App\Core\Models\LogLevel::Warning));
        self::assertCount(3, $warnings, 'each schedule is said once, as a warning the Events page lists');
        self::assertSame(
            'The schedule "Weekly check" is turned off. ' . TaskRegistry::RETIRED_KEYS[$retiredKey] . ' is no longer a task. The schedule stays off, and you can change its task or delete it.',
            \App\Core\Utils\Cast::toString($warnings[2]['message'] ?? ''),
        );
        self::assertStringStartsWith(
            'The schedule "Nightly Remux" is turned off. Remux can no longer run on a schedule, because it does the same work on every file at each run',
            \App\Core\Utils\Cast::toString($warnings[0]['message']),
        );
    }

    /** A System Schedules row runs its task whatever the task answers about a person's schedule. */
    public function testASystemScheduleRunsATaskThatAPersonsScheduleCannot(): void
    {
        $id = $this->repository->insertSystemSchedule('made-up-system-row', 'Install Update', TaskKeys::of(\App\Tasks\System\InstallUpdateSystemTask::class), [], new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS), '2026-07-09 11:00:00')->getValue();

        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        $launcher->expects(self::once())->method('launch')->willReturn(Result::successWithInt(5));
        $this->invokeFireDue($this->makeRunner($launcher, self::createStub(TaskJobRepository::class)), $this->load($id));

        self::assertSame(5, $this->load($id)->lastJobId);
    }

    /**
     * With only TMDB and TheTVDB, Get Recent Changes from Managers and Servers has nothing to ask,
     * so its due run is passed over with no launch and no log line, and its next run moves on, so
     * it runs by itself once a media manager or a media server is added.
     */
    public function testAScheduleWhoseTaskNeedsAConnectionThatIsNotThereIsPassedOverQuietly(): void
    {
        $id = $this->repository->insertSystemSchedule(ScheduleSeeder::RECENT_CHANGES, 'Get Recent Changes from Managers and Servers', TaskKeys::of(\App\Tasks\System\RecentChangesSyncSystemTask::class), [], new ScheduleCadence(15, ScheduleCadence::UNIT_MINUTES), '2026-07-09 11:00:00')->getValue();
        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        $launcher->expects(self::never())->method('launch');
        $logger = new \Tests\Support\Logging\SpyLogger();

        $this->invokeFireDue($this->makeRunner($launcher, self::createStub(TaskJobRepository::class), logger: $logger, connections: \Tests\Support\StubConnectionRegistry::withTypes('tmdb', 'tvdb')->providers()), $this->load($id));

        self::assertSame([], $logger->entries, 'A schedule waiting for a connection writes no log line.');
        self::assertTrue($this->load($id)->enabled, 'It stays on, so it runs once a connection is added.');
        self::assertNotSame('2026-07-09 11:00:00', $this->load($id)->nextDueAt);

        $withSonarr = new \App\Scheduling\UnschedulableTaskSchedules(new TaskRegistry(), self::createStub(\App\Tasks\Execution\TaskPresetRepository::class), self::createStub(ResultHandler::class), \Tests\Support\StubConnectionRegistry::withTypes('tmdb', 'sonarr')->providers());
        self::assertSame('', $withSonarr->connectionReason($this->load($id)), 'With a Sonarr, the same row runs.');
    }

    public function testATagSyncScheduleFiresAgainOnceItsConnectionIsBack(): void
    {
        $this->db->exec("INSERT INTO connections (id, name, enabled, deleted_at) VALUES (7, 'Sonarr 4K', 1, NULL)");
        $id = $this->repository->insertSystemSchedule(TitleTagSyncSchedules::keyFor(7), 'Sync Title Tags: Sonarr 4K', TaskKeys::of(SyncTitleTagsSystemTask::class), ['connection_ids' => [7]], new ScheduleCadence(30, ScheduleCadence::UNIT_MINUTES), '2026-07-09 11:00:00')->getValue();

        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        $launcher->expects(self::once())->method('launch')->willReturn(Result::successWithInt(41));
        $this->invokeFireDue($this->makeRunner($launcher, self::createStub(TaskJobRepository::class)), $this->load($id));

        self::assertSame(41, $this->load($id)->lastJobId);
        self::assertSame([], $this->tagSyncSkips->reasons()->getValue());
    }

    public function testSkipsWhenPreviousJobStillActive(): void
    {
        $id = $this->insertSchedule();
        // Give it a previous job id that is still "running".
        self::assertTrue($this->repository->markFired($id, '2026-07-09 00:00:00', 5)->isSuccess());

        $jobRepo = self::createStub(TaskJobRepository::class);
        $jobRepo->method('getById')->willReturn(Result::successWithObject(self::assertSucceeded(TaskJob::fromRow(['id' => 5, 'status' => 'running']))));

        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        $launcher->expects(self::never())->method('launch'); // overlap to must not fire

        $runner = $this->makeRunner($launcher, $jobRepo);
        $before = $this->load($id);
        $this->invokeFireDue($runner, $before);

        $after = $this->load($id);
        self::assertSame(5, $after->lastJobId, 'previous job id unchanged');
        // next_due advanced past the old value even though we skipped.
        self::assertNotSame($before->nextDueAt, $after->nextDueAt);
    }

    /** A canceling previous run still blocks the next scheduled run. */
    public function testCancelingPreviousRunBlocksOverlap(): void
    {
        $id = $this->insertSchedule();
        self::assertTrue($this->repository->markFired($id, '2026-07-09 00:00:00', 5)->isSuccess());
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('getById')->willReturn(Result::successWithObject(self::assertSucceeded(TaskJob::fromRow(['id' => 5, 'status' => 'cancel_requested']))));
        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        $launcher->expects(self::never())->method('launch');
        $before = $this->load($id);

        $this->invokeFireDue($this->makeRunner($launcher, $jobs), $before);

        self::assertSame(5, $this->load($id)->lastJobId);
        self::assertNotSame($before->nextDueAt, $this->load($id)->nextDueAt);
    }

    public function testNoOpLaunchAdvancesWithoutStampingRun(): void
    {
        $id = $this->insertSchedule();

        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        // 0 = task engine reports work already active to treat like a skip.
        $launcher->expects(self::once())->method('launch')->willReturn(Result::successWithInt(0));

        $runner = $this->makeRunner($launcher, self::createStub(TaskJobRepository::class));
        $this->invokeFireDue($runner, $this->load($id));

        $schedule = $this->load($id);
        self::assertNull($schedule->lastRunAt, 'no-op launch must not stamp a run');
        self::assertNull($schedule->lastJobId);
    }

    /**
 * The no-op launch has to leave next_due_at in the FUTURE, and only the two
 * negatives were asserted. A no-op means the task engine says this work is already
 * active; without the advance the row stays due, so the next tick launches it again,
 * and the one after that. A schedule hammering the engine every 30 seconds for as
 * long as the original run lasts.
 *
 * Kills `SchedulingDuty.php:339:MethodCallRemoval`.
 */
    public function testANoOpLaunchStillAdvancesNextDue(): void
    {
        $id = $this->insertSchedule();

        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        $launcher->expects(self::once())->method('launch')->willReturn(Result::successWithInt(0));

        $before = $this->load($id);
        $this->invokeFireDue($this->makeRunner($launcher, self::createStub(TaskJobRepository::class)), $before);

        self::assertNotSame($before->nextDueAt, $this->load($id)->nextDueAt, 'a no-op must not leave the row due');
    }

    /**
 * A schedule that has never run has no previous job to overlap with, so the
 * overlap check must answer "no" WITHOUT a job lookup. Widening the guard to a
 * conjunction sends `null` into `getById(int)`, which is a TypeError out of the
 * background runner's tick. Every schedule after it in the pass is skipped.
 *
 * Kills `SchedulingDuty.php:350:LogicalOr` and `:350:LessThanOrEqualTo`.
 */
    public function testAScheduleWithNoPreviousJobIsNotProbedForAnOverlap(): void
    {
        $jobRepo = $this->createMock(TaskJobRepository::class);
        $jobRepo->expects(self::never())->method('getById');

        $duty = $this->makeRunner(self::createStub(ScheduledTaskLauncher::class), $jobRepo);
        $method = new ReflectionMethod($duty, 'isPreviousRunActive');

        foreach ([null, 0, -1] as $lastJobId) {
            self::assertFalse(
                $method->invoke($duty, $this->scheduleWithLastJobId($lastJobId)),
                var_export($lastJobId, true),
            );
        }
    }

    /** A Schedule model carrying a given `last_job_id`, straight from a row. */
    private function scheduleWithLastJobId(?int $lastJobId): Schedule
    {
        return self::assertSucceeded(Schedule::fromRow([
            'id'             => 1,
            'schedule_name'  => 'nightly',
            'task_key'        => 'task-a',
            'interval_value' => 1,
            'interval_unit'  => 'days',
            'next_due_at'    => '2026-07-01 02:00:00',
            'last_job_id'    => $lastJobId,
        ]));
    }

    /**
 * A SCHEDULE DUE AT EXACTLY THE BOOT SECOND IS A NORMAL RUN, NOT A MISSED ONE.
 *
 * `$dueTs >= $this->bootTs` is the whole of "was the app there when it came due?",
 * and the boot second belongs on the "yes" side: the runner is up at that instant.
 * Narrowing it to `>` sends that occurrence down the missed path, where it is held
 * for an hour (catch-up on) or dropped entirely (catch-up off). For a schedule that
 * was never missed. Boot is also the single busiest second for due times, because a
 * restart is what makes a backlog visible.
 *
 * Kills `SchedulingDuty.php:227:GreaterThanOrEqualTo`.
 */
    public function testAnOccurrenceDueAtExactlyTheBootSecondFiresAsANormalRun(): void
    {
        $id = $this->insertSchedule();
        $bootTs = (new DateTimeImmutable('2026-07-09 02:00:00'))->getTimestamp();

        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        $launcher->expects(self::once())->method('launch')
            ->with(self::anything(), ScheduledTaskLauncher::TRIGGER_SCHEDULE)
            ->willReturn(Result::successWithInt(91));

        $duty = $this->makeRunner($launcher, self::createStub(TaskJobRepository::class), $bootTs);
        $this->invokeFireDueOrHold(
            $duty,
            $this->load($id),
            new DateTimeImmutable('2026-07-09 02:00:30'),
            $bootTs,
            true,
        );

        self::assertSame(91, $this->load($id)->lastJobId);
    }

    /**
 * The other boundary in the same decision: for a genuinely missed occurrence, a
 * regular one that comes due at EXACTLY this instant counts as due. `<=` vs `<`
 * decides whether the schedule fires now or is held as a catch-up. And the whole
 * reason this branch exists is to stop a fast cadence being frozen for an hour after
 * every restart.
 *
 * The comparison is against the injected `$now`, not the wall clock, so the two
 * timestamps really are equal rather than equal-if-the-second-does-not-tick.
 *
 * Kills `SchedulingDuty.php:235:LessThanOrEqualTo`.
 */
    public function testAFreshOccurrenceLandingExactlyOnNowCountsAsDue(): void
    {
        // "every 15 minutes", due long before boot: a missed occurrence.
        $id = $this->repository->insertUserSchedule(
            'quarter-hourly',
            'task-a',
            null,
            [],
            [],
            new ScheduleCadence(15, ScheduleCadence::UNIT_MINUTES),
            true,
            '2026-07-01 02:00:00',
        )->getValue();

        $bootTs = (new DateTimeImmutable('2026-07-09 12:00:00'))->getTimestamp();
        // 15 minutes after boot is the first regular occurrence. Make that exactly now.
        $now = new DateTimeImmutable('2026-07-09 12:15:00');

        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        $launcher->expects(self::once())->method('launch')
            ->with(self::anything(), ScheduledTaskLauncher::TRIGGER_SCHEDULE)
            ->willReturn(Result::successWithInt(92));

        // A normal fire is the END of the decision: falling through would ALSO hold the
        // schedule and write the "was missed while the app was down" breadcrumb for a run
        // that just happened. Kills `SchedulingDuty.php:240:ReturnRemoval`.
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('debug')->with('Fired "quarter-hourly" → job #92 (next due 2026-07-09 12:30:00 UTC).');

        $duty = $this->makeRunner($launcher, self::createStub(TaskJobRepository::class), $bootTs, $logger);
        $this->invokeFireDueOrHold($duty, $this->load($id), $now, $bootTs - 3600, true);

        self::assertSame(92, $this->load($id)->lastJobId, 'A regular occurrence due right now is due.');
    }

    /**
 * THE TICK'S OWN GUARD: A SCHEDULE THAT IS NOT DUE YET MUST NOT BE TOUCHED.
 *
 * `$dueTs === null || $dueTs > $nowTs` is what separates the rows this pass acts on
 * from the rest of the table. Turning the disjunction into a conjunction makes it
 * unsatisfiable. A null due time is never greater than a timestamp. So nothing is
 * ever skipped and every enabled schedule in the table fires on every pass,
 * regardless of when it is next due.
 *
 * Kills `SchedulingDuty.php:177:LogicalOr`.
 */
    public function testATickLeavesAScheduleThatIsNotDueYetAlone(): void
    {
        $future = gmdate('Y-m-d H:i:s', time() + 86_400);
        $id = $this->repository->insertUserSchedule(
            'tomorrow',
            'task-a',
            null,
            [],
            [],
            new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS, '02:00'),
            true,
            $future,
        )->getValue();

        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        $launcher->expects(self::never())->method('launch');

        self::assertTrue($this->makeTickableRunner($launcher, catchUpMissed: true)->tick()->isSuccess());
        self::assertSame($future, $this->load($id)->nextDueAt, 'a row that is not due must not move');
    }

    /**
     * A clock that ran a year ahead and was set right leaves due times a year away. Its
     * interval cannot put one that far, so the pass moves it to its next time from now
     * rather than waiting a year with nothing run.
     */
    public function testADueTimeFartherAwayThanItsIntervalIsMovedBackToItsNextTime(): void
    {
        $ahead = gmdate('Y-m-d H:i:s', time() + 365 * 86_400);
        $id = $this->repository->insertUserSchedule(
            'nightly',
            'task-a',
            null,
            [],
            [],
            new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS, '02:00'),
            true,
            $ahead,
        )->getValue();

        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        $launcher->expects(self::never())->method('launch');

        self::assertTrue($this->makeTickableRunner($launcher, catchUpMissed: true)->tick()->isSuccess());
        $due = \App\Core\Utils\DbClock::parse($this->load($id)->nextDueAt);
        self::assertNotNull($due);
        self::assertGreaterThan(time(), $due, 'the moved time is still ahead, so nothing fires at once');
        self::assertLessThanOrEqual(time() + 86_400 + 3_600, $due, 'the next 02:00 from now, not a year away');
    }

    /** An hourly cadence is held to its hour, and a daylight saving hour is no reason to move it. */
    public function testADueTimeWithinItsIntervalAndAnHourIsLeftAlone(): void
    {
        $due = gmdate('Y-m-d H:i:s', time() + 2 * 3_600 - 60);
        $id = $this->repository->insertUserSchedule(
            'hourly',
            'task-a',
            null,
            [],
            [],
            new ScheduleCadence(1, ScheduleCadence::UNIT_HOURS, '00:15'),
            true,
            $due,
        )->getValue();

        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        $launcher->expects(self::never())->method('launch');

        self::assertTrue($this->makeTickableRunner($launcher, catchUpMissed: true)->tick()->isSuccess());
        self::assertSame($due, $this->load($id)->nextDueAt);
    }

    /**
 * ...and skipping it must not end the pass. `listEnabled()` walks the table in
 * `kind`-then-name order, so one early-sorting row that is not due yet would leave
 * every schedule behind it unfired for as long as that row stays in the future.
 * A scheduler that looks alive (the pass completes, and says so) and runs nothing.
 *
 * Kills `SchedulingDuty.php:178:Continue_`.
 */
    public function testAScheduleThatIsNotDueYetDoesNotEndThePass(): void
    {
        self::assertTrue($this->repository->insertUserSchedule(
            'archive sweep',
            'task-a',
            null,
            [],
            [],
            new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS, '02:00'),
            true,
            gmdate('Y-m-d H:i:s', time() + 86_400),
        )->isSuccess());
        // Sorts after it, and is long overdue. With catch-up off the pass realigns it.
        $dueId = $this->repository->insertUserSchedule(
            'zebra nightly',
            'task-a',
            null,
            [],
            [],
            new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS, '02:00'),
            true,
            '2026-07-01 02:00:00',
        )->getValue();

        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        $launcher->expects(self::never())->method('launch');

        $before = $this->load($dueId);
        self::assertTrue($this->makeTickableRunner($launcher, catchUpMissed: false)->tick()->isSuccess());

        self::assertNotSame(
            $before->nextDueAt,
            $this->load($dueId)->nextDueAt,
            'the due row behind the not-due one was never reached',
        );
    }

    /**
 * THE HOLD ENDS AT EXACTLY boot + SCHEDULE_MISSED_CATCHUP_DELAY_SECONDS.
 *
 * Both sides of this comparison are injected. `$now` is a parameter and `bootTs` a
 * constructor argument. So the equal case is a real test rather than a bet on the
 * second not ticking over. `<` vs `<=` is the difference between a make-up run
 * happening at the top of the hour and being deferred by another whole tick, on the
 * one occurrence per restart that the hold exists for.
 *
 * Kills `SchedulingDuty.php:249:LessThan`.
 */
    public function testTheHoldIsOverAtExactlyTheReleaseSecond(): void
    {
        // Daily at 02:00 with `now` at 13:00: the next regular run is 13 h away, well
        // outside the dedup window, so the make-up genuinely runs.
        $id = $this->insertSchedule();
        $now = new DateTimeImmutable('2026-07-09 13:00:00');
        $bootTs = $now->getTimestamp() - SettingsRegistry::SCHEDULE_MISSED_CATCHUP_DELAY_SECONDS;

        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        $launcher->expects(self::once())->method('launch')
            ->with(self::anything(), ScheduledTaskLauncher::TRIGGER_CATCHUP)
            ->willReturn(Result::successWithInt(93));

        $duty = $this->makeRunner($launcher, self::createStub(TaskJobRepository::class), $bootTs);
        $this->invokeFireDueOrHold($duty, $this->load($id), $now, $bootTs - 3600, true);

        self::assertSame(93, $this->load($id)->lastJobId);
    }

    /** A clock correction cannot move the local missed-run hold. */
    public function testCatchUpHoldIgnoresWallClockStepsInBothDirections(): void
    {
        $id = $this->insertSchedule();
        $boot = (new DateTimeImmutable('2026-07-09 12:00:00'))->getTimestamp();
        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        $launcher->expects(self::once())->method('launch')->willReturn(Result::successWithInt(94));
        $duty = $this->makeRunner($launcher, self::createStub(TaskJobRepository::class), $boot);
        $clock = (new \ReflectionProperty($duty, 'monotonicClock'))->getValue($duty);
        self::assertInstanceOf(\Tests\Support\Clock\SettableMonotonicClock::class, $clock);
        $decision = new ReflectionMethod($duty, 'fireDueOrHold');
        $decision->invoke($duty, $this->load($id), new DateTimeImmutable('2026-07-09 18:00:00'), $boot - 3600, true);
        self::assertNull($this->load($id)->lastJobId);
        $clock->advance(SettingsRegistry::SCHEDULE_MISSED_CATCHUP_DELAY_SECONDS);
        $decision->invoke($duty, $this->load($id), new DateTimeImmutable('2026-07-09 11:00:00'), $boot - 3600, true);
        self::assertSame(94, $this->load($id)->lastJobId);
    }

    /**
 * THE DEDUP WINDOW INCLUDES ITS OWN EDGE.
 *
 * Once the hold is over, a make-up run whose regular occurrence is already inside the
 * dedup window is dropped. Running now and again a moment later is the same work
 * twice. At exactly the window, the answer is "drop it", and `<=` vs `<` is the whole
 * of that. Both operands come from the injected `$now`, so the boundary is exact.
 *
 * Kills `SchedulingDuty.php:258:LessThanOrEqualTo`.
 */
    public function testACatchUpIsDroppedWhenTheRegularRunIsExactlyTheDedupWindowAway(): void
    {
        // Daily at 02:00, asked at 01:00: the next regular run is exactly 3600 s away,
        // which is SCHEDULE_MISSED_CATCHUP_DEDUP_WINDOW_SECONDS.
        $id = $this->insertSchedule();
        $now = new DateTimeImmutable('2026-07-09 01:00:00');
        self::assertSame(
            SettingsRegistry::SCHEDULE_MISSED_CATCHUP_DEDUP_WINDOW_SECONDS,
            (new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS, '02:00'))->nextDueAfter($now)->getTimestamp()
                - $now->getTimestamp(),
            'the fixture must stand exactly on the window, or this test proves nothing',
        );

        // Booted two hours ago, so the hold is over and the row is genuinely missed.
        $bootTs = $now->getTimestamp() - 7200;

        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        $launcher->expects(self::never())->method('launch');

        $duty = $this->makeRunner($launcher, self::createStub(TaskJobRepository::class), $bootTs);
        $before = $this->load($id);
        $this->invokeFireDueOrHold($duty, $before, $now, $bootTs - 3600, true);

        $after = $this->load($id);
        self::assertNotSame($before->nextDueAt, $after->nextDueAt, 'the dropped catch-up still realigns');
        self::assertNull($after->lastRunAt);
    }

    /**
 * The three pieces of reconciliation a pass owes the rest of the app, none of which
 * has an observable effect on the schedules table. So nothing failed when each was
 * deleted. `resumePendingJobs()` is the crash-recovery path (a worker killed
 * mid-job leaves rows nobody else will pick up), the seeder is what puts the
 * built-in schedules in a fresh database, and the idle valve is what returns the web
 * tier's caches on an unattended box.
 *
 * Kills `SchedulingDuty.php:138:LogicalNot`, `:140:MethodCallRemoval`,
 * `:143:MethodCallRemoval` and `:154:MethodCallRemoval`.
 */
    public function testAPassSeedsResumesAndRunsTheIdleValve(): void
    {
        $seeder = $this->createMock(ScheduleSeeder::class);
        $seeder->expects(self::once())->method('ensureSystemSchedules')->willReturn(Result::success());

        $taskHandler = $this->createMock(TaskHandler::class);
        $taskHandler->expects(self::once())->method('resumePendingJobs');

        $releaser = $this->createMock(IdleMemoryReleaser::class);
        $releaser->expects(self::once())->method('releaseIfIdle')->willReturn(Result::success());

        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturn(false);

        $duty = new SchedulingDuty(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->repository,
            $seeder,
            self::createStub(ScheduledTaskLauncher::class),
            self::createStub(TaskJobRepository::class),
            $taskHandler,
            $releaser,
            $this->tagSyncSkips,
            $config,
            self::createStub(ResultHandler::class),
            self::createStub(LoggerInterface::class),
            $this->automatic(),
            $this->scanSkips(self::createStub(TaskJobRepository::class)),
            $this->recentChangesSkips(),
            $this->detailedMediaInfoSkips(),
            \Tests\Support\Clock\ZonedScheduleClock::in(),
            $this->hydrator(),
            new RemovedTaskSchedules(new TaskRegistry()),
            new \App\Scheduling\UnschedulableTaskSchedules(new TaskRegistry(), self::createStub(\App\Tasks\Execution\TaskPresetRepository::class), self::createStub(ResultHandler::class), \Tests\Support\StubConnectionRegistry::allScanProviders()->providers()),
            $this->startupWaitOver(),
            time(),
        );

        self::assertTrue($duty->tick()->isSuccess());
    }

    /**
 * A duty that has never ticked is due immediately. The host asks how long to wait
 * before the first pass, and any answer but 0 delays every schedule by that much on
 * every start.
 *
 * Kills `SchedulingDuty.php:107:DecrementInteger`.
 */
    public function testAFreshDutyIsDueToTickImmediately(): void
    {
        self::assertSame(
            0,
            $this->makeRunner(self::createStub(ScheduledTaskLauncher::class), self::createStub(TaskJobRepository::class))
                ->secondsUntilNextTick(),
        );
    }

    public function testAutomaticFiresAndBothOverlapSkipsStoreTheDerivedInterval(): void
    {
        foreach (['fire', 'own', 'family', 'failure', 'fixed'] as $case) {
            $this->automaticFails = $case === 'failure';
            $inserted = $this->repository->insertSystemSchedule('scan-and-update', 'Scan & Update', TaskKeys::scan('scan-and-update'), [], new ScheduleCadence(7, 'days', '03:00'), '2026-07-09 03:00:00', $case === 'fixed' ? 'fixed' : 'automatic');
            self::assertTrue($inserted->isSuccess());
            $id = $inserted->getValue();
            if ($case === 'own') {
                self::assertTrue($this->repository->markFired($id, '2026-07-09 03:00:00', 5)->isSuccess());
            }
            $jobs = self::createStub(TaskJobRepository::class);
            // The family case is a Scan & Update of every library, which covers the schedule.
            $family = self::assertSucceeded(TaskJob::fromRow(['id' => 6, 'task_key' => TaskKeys::scan('scan-and-update'), 'status' => 'running', 'target_paths_json' => '[]', 'options_json' => '{}']));
            $jobs->method('listActiveJobs')->willReturn(Result::successWithArray($case === 'family' ? [$family] : []));
            $jobs->method('countActiveByTaskKey')->willReturnCallback(static fn(string $task): Result => Result::successWithInt($case === 'family' && $task === TaskKeys::scan('scan-and-update') ? 1 : 0));
            $jobs->method('getById')->willReturn(Result::successWithObject(self::assertSucceeded(TaskJob::fromRow(['id' => 5, 'status' => 'running']))));
            $launcher = $this->createMock(ScheduledTaskLauncher::class);
            $fires = !in_array($case, ['own', 'family'], true);
            $launcher->expects($fires ? self::once() : self::never())->method('launch')->willReturn(Result::successWithInt(77));
            $this->invokeFireDue($this->makeRunner($launcher, $jobs), $this->load($id));
            $row = $this->load($id);
            self::assertSame(in_array($case, ['failure', 'fixed'], true) ? 7 : 2, $row->intervalValue);
            self::assertSame('days', $row->intervalUnit);
            self::assertSame('03:00', $row->anchorTime);
            $days = in_array($case, ['failure', 'fixed'], true) ? 7 : 2;
            self::assertSame((new ScheduleCadence($days, 'days', '03:00'))->nextDueUtcAfter(new DateTimeImmutable('2026-07-09 12:00:00')), $row->nextDueAt);
            self::assertSame($fires ? 77 : ($case === 'own' ? 5 : null), $row->lastJobId);
            self::assertTrue($this->repository->deleteSystemScheduleByKey('scan-and-update')->isSuccess());
        }
    }

    public function testDeepRunSupersedesEitherIntervalModeInsideTheWindow(): void
    {
        self::assertTrue($this->repository->insertSystemSchedule('deep-scan-and-update', 'Deep', TaskKeys::scan('deep-scan-and-update'), [], new ScheduleCadence(30, 'days', '05:00'), '2026-07-10 05:00:00')->isSuccess());
        foreach (['fixed', 'automatic'] as $mode) {
            $inserted = $this->repository->insertSystemSchedule('scan-and-update', 'Scan', TaskKeys::scan('scan-and-update'), [], new ScheduleCadence(7, 'days', '03:00'), '2026-07-09 03:00:00', $mode);
            self::assertTrue($inserted->isSuccess());
            $jobs = self::createStub(TaskJobRepository::class);
            $jobs->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));
            $launcher = $this->createMock(ScheduledTaskLauncher::class);
            $launcher->expects(self::never())->method('launch');
            $this->invokeFireDue($this->makeRunner($launcher, $jobs), $this->load($inserted->getValue()));
            self::assertNull($this->load($inserted->getValue())->lastJobId);
            self::assertSame($mode === 'automatic' ? 2 : 7, $this->load($inserted->getValue())->intervalValue);
            self::assertTrue($this->repository->deleteSystemScheduleByKey('scan-and-update')->isSuccess());
        }
    }

    // The calendar: a made-up run, an Automatic interval, and a start date ahead

    /**
     * An every-7-days schedule that counts from a Monday, made up on a Wednesday afternoon,
     * stays on Mondays. Counting seven days from the made-up run put it on Wednesdays.
     */
    public function testAMadeUpRunLeavesAnEverySevenDaysScheduleOnItsOwnWeekday(): void
    {
        $id = $this->repository->insertUserSchedule('Mondays', 'task-a', null, [], [], new ScheduleCadence(7, ScheduleCadence::UNIT_DAYS, '03:00', null, '2026-11-23'), true, '2026-11-23 03:00:00')->getValue();
        $this->backdate($id);
        $now = new DateTimeImmutable('2026-11-25 14:05:00', new \DateTimeZone('UTC'));
        $bootTs = $now->getTimestamp() - 7200;

        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        $launcher->expects(self::once())->method('launch')->with(self::anything(), ScheduledTaskLauncher::TRIGGER_CATCHUP)->willReturn(Result::successWithInt(12));
        $this->invokeFireDueOrHold($this->makeRunner($launcher, self::createStub(TaskJobRepository::class), $bootTs), $this->load($id), $now, $bootTs - 86400, true);

        self::assertSame('2026-11-30 03:00:00', $this->load($id)->nextDueAt);
    }

    /** The same for a weekly schedule on its weekday. */
    public function testAMadeUpRunLeavesAWeeklyScheduleOnItsWeekday(): void
    {
        $id = $this->repository->insertUserSchedule('Weekly', 'task-a', null, [], [], new ScheduleCadence(1, ScheduleCadence::UNIT_WEEKS, '00:30', '1'), true, '2026-11-23 00:30:00')->getValue();
        $this->backdate($id);
        $now = new DateTimeImmutable('2026-11-25 14:05:00', new \DateTimeZone('UTC'));
        $bootTs = $now->getTimestamp() - 7200;

        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        $launcher->expects(self::once())->method('launch')->willReturn(Result::successWithInt(13));
        $this->invokeFireDueOrHold($this->makeRunner($launcher, self::createStub(TaskJobRepository::class), $bootTs), $this->load($id), $now, $bootTs - 86400, true);

        self::assertSame('2026-11-30 00:30:00', $this->load($id)->nextDueAt);
    }

    /**
     * An Automatic interval of two days counts from the schedule's start date, so the day it
     * is worked out on does not move the days it runs on.
     */
    public function testAnAutomaticIntervalCountsFromTheStartDate(): void
    {
        $id = $this->repository->insertSystemSchedule('scan-and-update', 'Scan & Update', TaskKeys::scan('scan-and-update'), ['scan_gates' => 'scan-and-update'], new ScheduleCadence(2, ScheduleCadence::UNIT_DAYS, '03:00', null, '2026-11-23'), '2026-11-25 03:00:00', Schedule::MODE_AUTOMATIC)->getValue();
        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        $launcher->expects(self::once())->method('launch')->willReturn(Result::successWithInt(14));

        $method = new ReflectionMethod(SchedulingDuty::class, 'fireDue');
        $method->invoke($this->makeRunner($launcher, self::createStub(TaskJobRepository::class)), $this->load($id), new DateTimeImmutable('2026-11-26 14:05:00', new \DateTimeZone('UTC')));

        self::assertSame('2026-11-27 03:00:00', $this->load($id)->nextDueAt, 'Day 4 from 2026-11-23, not two days from the 26th.');
        self::assertSame('2026-11-23', $this->load($id)->startDate);
    }

    /**
     * A start date a month ahead puts the first run farther away than the interval does, and
     * that is not a clock that was set back.
     */
    public function testAStartDateAheadIsNotTakenForAClockSetBack(): void
    {
        $start = gmdate('Y-m-d', time() + 40 * 86_400);
        $due = $start . ' 01:00:00';
        $id = $this->repository->insertUserSchedule('later', 'task-a', null, [], [], new ScheduleCadence(3, ScheduleCadence::UNIT_DAYS, '01:00', null, $start), true, $due)->getValue();

        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        $launcher->expects(self::never())->method('launch');

        self::assertTrue($this->makeTickableRunner($launcher, catchUpMissed: true)->tick()->isSuccess());
        self::assertSame($due, $this->load($id)->nextDueAt);
    }

    /** A weekly schedule six days away is within its own week. */
    public function testAWeeklyDueTimeSixDaysAwayIsLeftAlone(): void
    {
        $due = gmdate('Y-m-d H:i:s', time() + 6 * 86_400);
        $id = $this->repository->insertUserSchedule('weekly', 'task-a', null, [], [], new ScheduleCadence(1, ScheduleCadence::UNIT_WEEKS, gmdate('H:i', time() + 6 * 86_400), gmdate('N', time() + 6 * 86_400)), true, $due)->getValue();

        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        $launcher->expects(self::never())->method('launch');

        self::assertTrue($this->makeTickableRunner($launcher, catchUpMissed: true)->tick()->isSuccess());
        self::assertSame($due, $this->load($id)->nextDueAt);
    }

    /**
     * An occurrence from before the schedule existed was never one of its runs, so it is not
     * made up however long ago Tabularr started. The schedule goes to its next run.
     */
    public function testAnOccurrenceFromBeforeTheScheduleExistedIsNotMadeUp(): void
    {
        $id = $this->repository->insertUserSchedule('Mondays', 'task-a', null, [], [], new ScheduleCadence(1, ScheduleCadence::UNIT_WEEKS, '00:30', '1'), true, '2026-11-23 00:30:00')->getValue();
        $this->db->exec("UPDATE schedules SET created_at = '2026-11-24 10:00:00' WHERE id = " . $id);
        $now = new DateTimeImmutable('2026-11-25 14:00:00', new \DateTimeZone('UTC'));
        $bootTs = $now->getTimestamp() - 7200;

        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        $launcher->expects(self::never())->method('launch');
        $this->invokeFireDueOrHold($this->makeRunner($launcher, self::createStub(TaskJobRepository::class), $bootTs), $this->load($id), $now, (int) strtotime('2026-11-23 00:30:00 UTC'), true);

        self::assertSame('2026-11-30 00:30:00', $this->load($id)->nextDueAt);
        self::assertNull($this->load($id)->lastRunAt);
    }

    /** Sets a schedule's creation well before the instants a test uses. */
    private function backdate(int $id): void
    {
        $this->db->exec("UPDATE schedules SET created_at = '2026-01-01 00:00:00' WHERE id = " . $id);
    }

    private bool $automaticFails = false;

    private ?\Tests\Support\Tasks\FixedBackgroundRoom $room = null;

    private function automatic(): \App\Scheduling\AutomaticScheduleInterval
    {
        $resolver = self::createStub(\App\Scheduling\AutomaticScheduleInterval::class);
        $resolver->method('isEligible')->willReturnCallback(static fn(Schedule $schedule): bool => $schedule->isSystem() && in_array($schedule->systemKey, ['scan-and-update', 'deep-scan-and-update'], true));
        $resolver->method('resolve')->willReturnCallback(fn(): Result => $this->automaticFails
            ? Result::databaseFailure('History unavailable.')
            : Result::successWithObject(new \App\Config\Automatic\AutomaticValue('2', 'Measured interval.')));
        return $resolver;
    }

    private function scanSkips(TaskJobRepository $jobs): \App\Scheduling\ScanScheduleSkips
    {
        if ($jobs instanceof \PHPUnit\Framework\MockObject\Stub) {
            $jobs->method('listActiveJobs')->willReturn(Result::successWithArray([]));
        }
        $firstScans = self::createStub(\App\Library\Libraries\LibraryFirstScans::class);
        $firstScans->method('unstampedPaths')->willReturn(Result::successWithArray([]));

        return new \App\Scheduling\ScanScheduleSkips($this->repository, $jobs, new ResultHandler(self::createStub(LoggerInterface::class)), new TaskRegistry(), new \App\Config\Registry\ProviderAvailability(self::createStub(\App\Connections\Registry\ConnectionRegistry::class)), $firstScans, self::createStub(\App\Library\Libraries\LibraryRepository::class));
    }

    /**
     * Without memory for the read the schedule makes no run and no history row, and asks again in a
     * minute, so the read starts as soon as there is room instead of at the next quarter hour.
     */
    public function testTheDetailedReadAsksAgainInAMinuteWhileThereIsNoMemoryForIt(): void
    {
        $id = $this->repository->insertSystemSchedule(ScheduleSeeder::READ_DETAILED_MEDIAINFO, 'Read Detailed MediaInfo', TaskKeys::of(\App\Tasks\System\ReadDetailedMediaInfoSystemTask::class), [], new ScheduleCadence(15, ScheduleCadence::UNIT_MINUTES), '2026-07-09 11:00:00')->getValue();
        $room = $this->room = new \Tests\Support\Tasks\FixedBackgroundRoom(hasRoom: false);
        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        $launcher->expects(self::once())->method('launch')->willReturn(Result::successWithInt(77));
        $runner = $this->makeRunner($launcher, self::createStub(TaskJobRepository::class));

        $this->invokeFireDue($runner, $this->load($id));
        $waiting = $this->load($id);
        self::assertSame('2026-07-09 12:01:00', $waiting->nextDueAt);
        self::assertNull($waiting->lastRunAt);

        $room->hasRoom = true;
        $this->invokeFireDue($runner, $waiting);
        self::assertSame(77, $this->load($id)->lastJobId);
    }

    private function detailedMediaInfoSkips(): \App\Scheduling\DetailedMediaInfoScheduleSkips
    {
        $repository = self::createStub(\App\MediaInfo\Database\MediaInfoRepository::class);
        $repository->method('hasFastReadFiles')->willReturn(Result::successWithBool(true));
        $scans = self::createStub(\App\Tasks\Jobs\ActiveLibraryScans::class);
        $scans->method('any')->willReturn(Result::successWithBool(false));

        return new \App\Scheduling\DetailedMediaInfoScheduleSkips(
            self::createStub(Config::class),
            $repository,
            $scans,
            self::createStub(\App\Core\Files\SilentShares::class),
            self::createStub(\App\Core\Files\UnreachableRootGuard::class),
            self::createStub(\App\Config\Registry\LibraryRegistry::class),
            $this->room ??= new \Tests\Support\Tasks\FixedBackgroundRoom(),
        );
    }

    private function recentChangesSkips(): \App\Scheduling\RecentChangesScheduleSkips
    {
        return new \App\Scheduling\RecentChangesScheduleSkips(
            self::createStub(TaskJobRepository::class),
            new TaskRegistry(),
            self::createStub(\App\Config\Registry\LibraryRegistry::class),
            self::createStub(\App\Library\RecentChanges\RecentChangesSync::class),
        );
    }

    private function insertSchedule(): int
    {
        $id = $this->repository->insertUserSchedule(
            'nightly',
            'task-a',
            null,
            [],
            [],
            new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS, '02:00'),
            true,
            '2026-07-01 02:00:00',
        )->getValue();
        // Made before the 2026-07 instants the tests use, so a missed run is one it had.
        $this->backdate($id);

        return $id;
    }

    /** A startup wait that ended long ago, for a duty that reads the real clocks. */
    private function startupWaitOver(): RunnerStartupWait
    {
        return new RunnerStartupWait($this->createTemporaryDirectory('runner-start') . '/' . RunnerStartupWait::FILE_NAME, 'this-launch', static fn(): int => 0, new \Tests\Support\Clock\SettableMonotonicClock(10_000.0));
    }

    private function load(int $id): Schedule
    {
        return $this->repository->getById($id)->getValue();
    }

    private function invokeFireDue(SchedulingDuty $duty, Schedule $schedule): void
    {
        $method = new ReflectionMethod($duty, 'fireDue');
        $method->invoke($duty, $schedule, new DateTimeImmutable('2026-07-09 12:00:00'));
    }

    /**
     * A duty whose monotonic clock reads 0 at its boot. `$launchStartedBeforeBoot` is how long
     * before that boot the first runner of the server's launch started, as a recycled runner's
     * successor finds it on file, and null for the first runner of a new launch, which records
     * its start as it boots.
     */
    private function makeRunner(
        ScheduledTaskLauncher $launcher,
        TaskJobRepository     $jobRepo,
        ?int                  $bootTs = null,
        ?LoggerInterface      $logger = null,
        ?\App\Config\Registry\ProviderAvailability $connections = null,
        ?int                  $launchStartedBeforeBoot = null,
    ): SchedulingDuty {
        $clock = new \Tests\Support\Clock\SettableMonotonicClock(0.0);
        $startFile = $this->createTemporaryDirectory('runner-start') . '/' . RunnerStartupWait::FILE_NAME;
        file_put_contents($startFile, (string) json_encode(['launch' => 'this-launch', 'started_clock' => (float) -($launchStartedBeforeBoot ?? 0), 'started_at' => 0]));

        return new SchedulingDuty(
            $clock,
            $this->repository,
            self::createStub(ScheduleSeeder::class),
            $launcher,
            $jobRepo,
            self::createStub(TaskHandler::class),
            self::createStub(IdleMemoryReleaser::class),
            $this->tagSyncSkips,
            self::createStub(Config::class),
            self::createStub(ResultHandler::class),
            $logger ?? self::createStub(LoggerInterface::class),
            $this->automatic(),
            $this->scanSkips($jobRepo),
            $this->recentChangesSkips(),
            $this->detailedMediaInfoSkips(),
            \Tests\Support\Clock\ZonedScheduleClock::in(),
            $this->hydrator(),
            new RemovedTaskSchedules(new TaskRegistry()),
            new \App\Scheduling\UnschedulableTaskSchedules(new TaskRegistry(), self::createStub(\App\Tasks\Execution\TaskPresetRepository::class), self::createStub(ResultHandler::class), $connections ?? \Tests\Support\StubConnectionRegistry::allScanProviders()->providers()),
            new RunnerStartupWait($startFile, 'this-launch', static fn(): int => 0, $clock),
            $bootTs,
        );
    }

    // Delayed catch-up for schedules missed while the app was down

    // "Missed" is decided by one comparison: due before this process booted. These drive
    // fireDueOrHold() directly (the tick's own loop only reads rows and compares clocks),
    // with the boot instant injected so a schedule can be placed on either side of it.

    /**
 * The regression pin for everything below: a schedule that came due while the runner
 * was UP is not missed, and must still fire the moment it is due.
 */
    public function testAnOccurrenceDueAfterBootFiresImmediately(): void
    {
        $id = $this->insertSchedule();
        $now = new DateTimeImmutable('2026-07-09 12:00:00');

        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        $launcher->expects(self::once())->method('launch')
            ->with(self::anything(), ScheduledTaskLauncher::TRIGGER_SCHEDULE)
            ->willReturn(Result::successWithInt(91));

        // Booted an hour before the due time, so the app was running when it arrived.
        $runner = $this->makeRunner($launcher, self::createStub(TaskJobRepository::class), $now->getTimestamp() - 3600);
        $this->invokeFireDueOrHold($runner, $this->load($id), $now, $now->getTimestamp() - 60, true);

        self::assertSame(91, $this->load($id)->lastJobId);
    }

    /**
     * A runner that a recycle starts just after a due time, within a launch of the server whose
     * first runner started earlier, fires it at once as a normal run, because the app was there
     * and only the recycle's gap passed it. Both edges of the grace are pinned.
     *
     * @return iterable<string, array{int}>
     */
    public static function dueTimesInsideTheGrace(): iterable
    {
        yield 'a recycle, 4 s before boot' => [4];
        yield 'a crashed runner relaunched once its lease is stale, 2 min before boot' => [120];
        yield 'the edge of the grace' => [SettingsRegistry::SCHEDULE_MISSED_GRACE_SECONDS];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('dueTimesInsideTheGrace')]
    public function testAnOccurrenceARecyclePassedFiresAtOnce(int $secondsBeforeBoot): void
    {
        $id = $this->insertSchedule();
        $now = new DateTimeImmutable('2026-07-09 12:00:00');
        $bootTs = $now->getTimestamp() - 1;

        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        $launcher->expects(self::once())->method('launch')
            ->with(self::anything(), ScheduledTaskLauncher::TRIGGER_SCHEDULE, 0)
            ->willReturn(Result::successWithInt(77));

        $runner = $this->makeRunner($launcher, self::createStub(TaskJobRepository::class), $bootTs, launchStartedBeforeBoot: 3600);
        $this->invokeFireDueOrHold($runner, $this->load($id), $now, $bootTs - $secondsBeforeBoot, true);

        self::assertSame(77, $this->load($id)->lastJobId);
    }

    /**
     * A schedule whose time fell in the minutes before a new launch's first runner started, as
     * after a restart or an update just past a daily scan's time, waits for the end of the
     * startup wait, so the person who opens the pages first meets a calm app. Its run is queued
     * now with what is left of the wait, so the Schedules page moves on to its next time and the
     * Tasks page shows when the run starts.
     *
     * @return iterable<string, array{int}>
     */
    public static function dueTimesBeforeALaunch(): iterable
    {
        yield 'a second before the start' => [1];
        yield 'the edge of the grace' => [SettingsRegistry::SCHEDULE_MISSED_GRACE_SECONDS];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('dueTimesBeforeALaunch')]
    public function testAnOccurrenceDueJustBeforeANewLaunchWaitsForTheEndOfTheStartupWait(int $secondsBeforeBoot): void
    {
        $id = $this->insertSchedule();
        $now = new DateTimeImmutable('2026-07-09 12:00:00');
        $bootTs = $now->getTimestamp() - 20;

        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        $launcher->expects(self::once())->method('launch')
            ->with(self::anything(), ScheduledTaskLauncher::TRIGGER_SCHEDULE, SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 20)
            ->willReturn(Result::successWithInt(78));

        $runner = $this->makeRunner($launcher, self::createStub(TaskJobRepository::class), $bootTs);
        $this->invokeFireDueOrHold($runner, $this->load($id), $now, $bootTs - $secondsBeforeBoot, true);

        self::assertSame(78, $this->load($id)->lastJobId, 'The occurrence is taken, so it is queued once.');
    }

    /** A time at the runner's first start, or after it, finds the app there and runs at once. */
    public function testAnOccurrenceDueAtTheLaunchsFirstStartRunsAtOnce(): void
    {
        $id = $this->insertSchedule();
        $now = new DateTimeImmutable('2026-07-09 12:00:00');
        $bootTs = $now->getTimestamp() - 20;

        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        $launcher->expects(self::once())->method('launch')
            ->with(self::anything(), ScheduledTaskLauncher::TRIGGER_SCHEDULE, 0)
            ->willReturn(Result::successWithInt(79));

        $this->invokeFireDueOrHold($this->makeRunner($launcher, self::createStub(TaskJobRepository::class), $bootTs), $this->load($id), $now, $bootTs, true);

        self::assertSame(79, $this->load($id)->lastJobId);
    }

    /**
     * A runner that a recycle starts inside the startup wait finds a time from before the launch's
     * first start, which its predecessor did not take, still waiting for the end of the same
     * wait, even where that time lies more than the grace before its own boot.
     */
    public function testARecycleInsideTheStartupWaitKeepsTheWaitOfATimeBeforeTheLaunch(): void
    {
        $id = $this->insertSchedule();
        $now = new DateTimeImmutable('2026-07-09 12:00:00');
        $bootTs = $now->getTimestamp() - 10;

        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        $launcher->expects(self::once())->method('launch')
            ->with(self::anything(), ScheduledTaskLauncher::TRIGGER_SCHEDULE, SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 190)
            ->willReturn(Result::successWithInt(80));

        // The launch's first runner started 180 s before this one booted, and the time fell 14 min
        // before that start, so 17 min before this boot.
        $runner = $this->makeRunner($launcher, self::createStub(TaskJobRepository::class), $bootTs, launchStartedBeforeBoot: 180);
        $this->invokeFireDueOrHold($runner, $this->load($id), $now, $bootTs - 180 - 840, true);

        self::assertSame(80, $this->load($id)->lastJobId);
    }

    /** One second past the grace the occurrence was missed while the app was down, and is held. */
    public function testAnOccurrenceDueJustPastTheGraceIsHeldAsMissed(): void
    {
        $id = $this->insertSchedule();
        $now = new DateTimeImmutable('2026-07-09 12:00:00');
        $bootTs = $now->getTimestamp() - 1;

        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        $launcher->expects(self::never())->method('launch');

        $runner = $this->makeRunner($launcher, self::createStub(TaskJobRepository::class), $bootTs);
        $before = $this->load($id);
        $this->invokeFireDueOrHold($runner, $before, $now, $bootTs - SettingsRegistry::SCHEDULE_MISSED_GRACE_SECONDS - 1, true);

        self::assertSame($before->nextDueAt, $this->load($id)->nextDueAt, 'a held schedule must not be realigned');
    }

    /**
     * A runner and its successor that both read the row before either fired it launch the
     * occurrence once. The second holds the due time the first already moved on from.
     */
    public function testTwoRunnersInSuccessionFireAnOccurrenceOnce(): void
    {
        $id = $this->insertSchedule();
        $now = new DateTimeImmutable('2026-07-09 12:00:00');
        $read = $this->load($id);

        $first = $this->createMock(ScheduledTaskLauncher::class);
        $first->expects(self::once())->method('launch')->willReturn(Result::successWithInt(31));
        $second = $this->createMock(ScheduledTaskLauncher::class);
        $second->expects(self::never())->method('launch');

        $this->invokeFireDueOrHold($this->makeRunner($first, self::createStub(TaskJobRepository::class), $now->getTimestamp() - 3600), $read, $now, $now->getTimestamp() - 60, true);
        $this->invokeFireDueOrHold($this->makeRunner($second, self::createStub(TaskJobRepository::class), $now->getTimestamp() - 30), $read, $now, $now->getTimestamp() - 60, true);

        self::assertSame(31, $this->load($id)->lastJobId);
    }

    public function testAMissedScheduleIsHeldAndLeftUntouchedDuringTheDelay(): void
    {
        $id = $this->insertSchedule();
        $now = new DateTimeImmutable('2026-07-09 10:30:00');
        $bootTs = $now->getTimestamp() - 1800; // booted 30 min ago; hold is 1 h

        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        $launcher->expects(self::never())->method('launch');

        $runner = $this->makeRunner($launcher, self::createStub(TaskJobRepository::class), $bootTs);
        $before = $this->load($id);
        $this->invokeFireDueOrHold($runner, $before, $now, $bootTs - 3600, true);

        $after = $this->load($id);
        self::assertSame($before->nextDueAt, $after->nextDueAt, 'a held schedule must not be realigned');
        self::assertNull($after->lastRunAt);
    }

    /**
 * Once the hold expires the make-up run happens. And carries its own trigger source,
 * so the task dashboard can say why a scan started at an hour nothing is scheduled for.
 */
    public function testAMissedScheduleFiresAsCatchUpOnceTheHoldExpires(): void
    {
        // Daily at 02:00, so at 13:00 the next regular run is 13 h away. Far outside the
        // dedup window, which is what makes this the catch-up case rather than a skip.
        $id = $this->insertSchedule();
        $now = new DateTimeImmutable('2026-07-09 13:00:00');
        $bootTs = $now->getTimestamp() - 7200; // booted 2 h ago; hold has passed

        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        $launcher->expects(self::once())->method('launch')
            ->with(self::anything(), ScheduledTaskLauncher::TRIGGER_CATCHUP)
            ->willReturn(Result::successWithInt(55));

        $runner = $this->makeRunner($launcher, self::createStub(TaskJobRepository::class), $bootTs);
        $this->invokeFireDueOrHold($runner, $this->load($id), $now, $bootTs - 3600, true);

        self::assertSame(55, $this->load($id)->lastJobId);
    }

    /**
 * The dedup half: running the make-up and then running again on cadence minutes later
 * is the same work twice, so inside the window the catch-up is dropped.
 */
    public function testAMissedScheduleSkipsItsCatchUpWhenTheNextRegularRunIsImminent(): void
    {
        // Daily at 02:00 with "now" at 01:30. The regular run is 30 min away.
        $id = $this->insertSchedule();
        $now = new DateTimeImmutable('2026-07-09 01:30:00');
        $bootTs = $now->getTimestamp() - 7200;

        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        $launcher->expects(self::never())->method('launch');

        $runner = $this->makeRunner($launcher, self::createStub(TaskJobRepository::class), $bootTs);
        $before = $this->load($id);
        $this->invokeFireDueOrHold($runner, $before, $now, $bootTs - 3600, true);

        $after = $this->load($id);
        self::assertNotSame($before->nextDueAt, $after->nextDueAt, 'the row must be realigned');
        self::assertNull($after->lastRunAt, 'a skipped catch-up must not stamp a run');
        self::assertStringContainsString('2026-07-09 02:00', $after->nextDueAt);
    }

    /** Catch-up turned off: the missed occurrence is dropped immediately, never held. */
    public function testCatchUpDisabledRealignsWithoutRunningOrWaiting(): void
    {
        $id = $this->insertSchedule();
        $now = new DateTimeImmutable('2026-07-09 10:00:00');
        $bootTs = $now->getTimestamp() - 60; // still well inside the hold window

        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        $launcher->expects(self::never())->method('launch');

        // "Catch-up is off" is a decision, not a stage: falling through from it would
        // realign the row AND then log a hold for the run it just dropped, which is the
        // one line an operator would read as "it is still coming".
        // Kills `SchedulingDuty.php:245:ReturnRemoval`.
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('verbose')->with('"nightly" missed while offline — catch-up is turned off. Next run 2026-07-10 02:00:00 UTC.');

        $runner = $this->makeRunner($launcher, self::createStub(TaskJobRepository::class), $bootTs, $logger);
        $before = $this->load($id);
        $this->invokeFireDueOrHold($runner, $before, $now, $bootTs - 3600, false);

        $after = $this->load($id);
        self::assertNotSame($before->nextDueAt, $after->nextDueAt);
        self::assertNull($after->lastRunAt);
    }

    /**
 * A fast cadence must not be frozen for an hour by a miss. Once a regular occurrence
 * comes round after boot the schedule is simply due, and fires as a normal run.
 */
    public function testAFreshOccurrenceDuringTheHoldFiresAsANormalRun(): void
    {
        $id = $this->repository->insertUserSchedule(
            'every-15',
            'task-a',
            null,
            [],
            [],
            new ScheduleCadence(15, ScheduleCadence::UNIT_MINUTES, null),
            true,
            '2026-07-01 02:00:00',
        )->getValue();

        // Booted 20 minutes ago: the next 15-minute occurrence after boot has passed.
        $now = new DateTimeImmutable('2026-07-09 12:20:00');
        $bootTs = $now->getTimestamp() - 1200;

        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        $launcher->expects(self::once())->method('launch')
            ->with(self::anything(), ScheduledTaskLauncher::TRIGGER_SCHEDULE)
            ->willReturn(Result::successWithInt(12));

        $runner = $this->makeRunner($launcher, self::createStub(TaskJobRepository::class), $bootTs);
        $this->invokeFireDueOrHold($runner, $this->load($id), $now, $bootTs - 3600, true);

        self::assertSame(12, $this->load($id)->lastJobId);
    }

    /**
 * The hold spans ~120 passes. A breadcrumb per pass is the flood the silent
 * rate-limiter branch in tick() exists to prevent, so it is written once.
 */
    public function testTheHeldBreadcrumbIsWrittenOncePerScheduleNotPerTick(): void
    {
        $id = $this->insertSchedule();
        $now = new DateTimeImmutable('2026-07-09 10:30:00');
        $bootTs = $now->getTimestamp() - 1800;

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('verbose')->with('"nightly" was missed while Tabularr was down (due 2026-07-01 02:00:00 UTC). Holding its catch-up run until 2026-07-09 11:00:00 UTC.');

        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        $launcher->expects(self::never())->method('launch');

        $runner = $this->makeRunner($launcher, self::createStub(TaskJobRepository::class), $bootTs, $logger);
        $schedule = $this->load($id);
        for ($pass = 0; $pass < 5; $pass++) {
            $this->invokeFireDueOrHold($runner, $schedule, $now, $bootTs - 3600, true);
        }
    }

    // tick() wiring

    // The cases above drive the decision directly. These two drive the real pass, so the
    // parts only tick() owns are covered: that it reads the setting at all, and that it
    // hands the schedule's own due time to the decision. Both are silent when wrong. A
    // setting never read simply looks like the default, and the wrong due time looks like
    // a schedule that is merely early.

    public function testATickHoldsAMissedScheduleWhenCatchUpIsOn(): void
    {
        $id = $this->insertSchedule(); // due 2026-07-01, long before this process booted

        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        $launcher->expects(self::never())->method('launch');

        $before = $this->load($id);
        $pass = $this->makeTickableRunner($launcher, catchUpMissed: true)->tick();

        self::assertTrue($pass->isSuccess(), 'the pass must complete, not bail early');
        self::assertSame($before->nextDueAt, $this->load($id)->nextDueAt, 'a held row must not move');
    }

    public function testATickRealignsAMissedScheduleWhenCatchUpIsOff(): void
    {
        $id = $this->insertSchedule();

        $launcher = $this->createMock(ScheduledTaskLauncher::class);
        $launcher->expects(self::never())->method('launch');

        $before = $this->load($id);
        $pass = $this->makeTickableRunner($launcher, catchUpMissed: false)->tick();

        self::assertTrue($pass->isSuccess(), 'the pass must complete, not bail early');
        $after = $this->load($id);
        self::assertNotSame($before->nextDueAt, $after->nextDueAt, 'the setting was not read');
        self::assertNull($after->lastRunAt);
    }

    /** A duty whose collaborators are all stubbed well enough for a real tick() pass. */
    private function makeTickableRunner(ScheduledTaskLauncher $launcher, bool $catchUpMissed): SchedulingDuty
    {
        $seeder = self::createStub(ScheduleSeeder::class);
        $seeder->method('ensureSystemSchedules')->willReturn(Result::success());

        $releaser = self::createStub(IdleMemoryReleaser::class);
        $releaser->method('releaseIfIdle')->willReturn(Result::success());

        $config = $this->createMock(Config::class);
        $config->expects(self::atLeastOnce())->method('settingBool')->with('schedules.run_missed_on_startup')->willReturn($catchUpMissed);

        return new SchedulingDuty(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->repository,
            $seeder,
            $launcher,
            self::createStub(TaskJobRepository::class),
            self::createStub(TaskHandler::class),
            $releaser,
            $this->tagSyncSkips,
            $config,
            self::createStub(ResultHandler::class),
            self::createStub(LoggerInterface::class),
            $this->automatic(),
            $this->scanSkips(self::createStub(TaskJobRepository::class)),
            $this->recentChangesSkips(),
            $this->detailedMediaInfoSkips(),
            \Tests\Support\Clock\ZonedScheduleClock::in(),
            $this->hydrator(),
            new RemovedTaskSchedules(new TaskRegistry()),
            new \App\Scheduling\UnschedulableTaskSchedules(new TaskRegistry(), self::createStub(\App\Tasks\Execution\TaskPresetRepository::class), self::createStub(ResultHandler::class), \Tests\Support\StubConnectionRegistry::allScanProviders()->providers()),
            $this->startupWaitOver(),
            // Booted just now, so the fixture's 2026-07-01 due time is "missed".
            time(),
        );
    }

    /** A settings hydrator that finds nothing new. */
    private function hydrator(): \App\Config\Loading\ConfigSettingsHydrator
    {
        $hydrator = self::createStub(\App\Config\Loading\ConfigSettingsHydrator::class);
        $hydrator->method('hydrate')->willReturn(Result::success());

        return $hydrator;
    }

    private function invokeFireDueOrHold(
        SchedulingDuty    $duty,
        Schedule          $schedule,
        DateTimeImmutable $now,
        int               $dueTs,
        bool              $catchUpMissed,
    ): void {
        $clock = (new \ReflectionProperty($duty, 'monotonicClock'))->getValue($duty);
        self::assertInstanceOf(\Tests\Support\Clock\SettableMonotonicClock::class, $clock);
        $boot = (new \ReflectionProperty($duty, 'bootTs'))->getValue($duty);
        self::assertIsInt($boot);
        $clock->now = (float) ($now->getTimestamp() - $boot);
        $method = new ReflectionMethod($duty, 'fireDueOrHold');
        $method->invoke($duty, $schedule, $now, $dueTs, $catchUpMissed);
    }

    /** Verifies that repeated passes seed schedules once per process. */
    public function testASecondPassDoesNotSeedAgain(): void
    {
        $seeder = $this->createMock(ScheduleSeeder::class);
        $seeder->expects(self::once())->method('ensureSystemSchedules')->willReturn(Result::success());
        $releaser = self::createStub(IdleMemoryReleaser::class);
        $releaser->method('releaseIfIdle')->willReturn(Result::success());
        $duty = new SchedulingDuty(new \App\Core\Utils\SystemMonotonicClock(), $this->repository, $seeder, self::createStub(ScheduledTaskLauncher::class), self::createStub(TaskJobRepository::class), self::createStub(TaskHandler::class), $releaser, $this->tagSyncSkips, self::createStub(Config::class), self::createStub(ResultHandler::class), self::createStub(LoggerInterface::class), $this->automatic(), $this->scanSkips(self::createStub(TaskJobRepository::class)), $this->recentChangesSkips(), $this->detailedMediaInfoSkips(), \Tests\Support\Clock\ZonedScheduleClock::in(), $this->hydrator(), new RemovedTaskSchedules(new TaskRegistry()), new \App\Scheduling\UnschedulableTaskSchedules(new TaskRegistry(), self::createStub(\App\Tasks\Execution\TaskPresetRepository::class), self::createStub(ResultHandler::class), \Tests\Support\StubConnectionRegistry::allScanProviders()->providers()), $this->startupWaitOver(), time());
        self::assertTrue($duty->tick()->isSuccess());
        (new \ReflectionProperty($duty, 'lastTickAt'))->setValue($duty, (hrtime(true) / 1_000_000_000) - 30);
        self::assertTrue($duty->tick()->isSuccess());
    }

}
