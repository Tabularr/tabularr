<?php

declare(strict_types=1);

namespace Tests\Unit\Scheduling;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Scheduling\DatabaseOptimizeExpediter;
use App\Scheduling\Models\ScheduleCadence;
use App\Scheduling\ScheduleRepository;
use App\Tasks\System\DatabaseOptimizeSystemTask;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/**
 * Bringing Optimize Databases forward after an upgrade that rebuilt a table.
 *
 * Driven through a real ScheduleRepository on an in-memory database rather than a mock of
 * it, because the guarantee being tested is that the row moves only earlier, and that lives
 * in the repository's own statement.
 */
final class DatabaseOptimizeExpediterTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    private const string SYSTEM_KEY = 'database-optimize';

    /** Comfortably over the threshold, and the shape of what V72 left behind. */
    private const int A_REBUILD = 1_500_000_000;

    private SqliteConnection $db;

    private ScheduleRepository $repository;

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
                run_days    TEXT,
                start_date  TEXT,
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
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * The seeded row is up to seven days out, and a week at 7 GB is a week of a size that
     * has no explanation on the disk. The new time is the row's own anchor slot, so the
     * lock still lands where the schedule puts it.
     */
    public function testARebuildingUpgradeMovesTheScheduleToItsNextAnchorSlot(): void
    {
        $this->seedOptimizeSchedule(dueIn: '+6 days');

        $result = $this->expediter()->expediteAfterUpgrade(self::A_REBUILD);

        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue());
        self::assertSame($this->nextSevenAmSlot(), $this->storedNextDue());
    }

    /**
     * The row keeps its weekly interval. Only next_due_at moves, so the run after this one
     * is seven days later again rather than daily forever.
     */
    public function testTheCadenceItselfIsLeftAlone(): void
    {
        $this->seedOptimizeSchedule(dueIn: '+6 days');

        self::assertTrue($this->expediter()->expediteAfterUpgrade(self::A_REBUILD)->isSuccess());

        $read = $this->repository->getBySystemKey(self::SYSTEM_KEY);
        self::assertTrue($read->isSuccess());
        $schedule = $read->getValue();
        self::assertSame(7, $schedule->intervalValue);
        self::assertSame(ScheduleCadence::UNIT_DAYS, $schedule->intervalUnit);
        self::assertSame('07:00', $schedule->anchorTime);
    }

    /**
     * An ordinary step adds a column or an index and frees a handful of pages. Bringing a
     * whole-file VACUUM forward for that buys nothing and costs an exclusive lock.
     */
    public function testAnUpgradeThatFreedNothingLeavesTheScheduleWhereItIs(): void
    {
        $due = $this->seedOptimizeSchedule(dueIn: '+6 days');

        $result = $this->expediter()->expediteAfterUpgrade(0);

        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue());
        self::assertSame($due, $this->storedNextDue());
    }

    public function testAnUpgradeJustUnderTheThresholdLeavesTheScheduleWhereItIs(): void
    {
        $due = $this->seedOptimizeSchedule(dueIn: '+6 days');

        $result = $this->expediter()->expediteAfterUpgrade(SettingsRegistry::MIGRATION_OPTIMIZE_EXPEDITE_MIN_BYTES - 1);

        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue());
        self::assertSame($due, $this->storedNextDue());
    }

    /** A user who turned the schedule off has said what they want. */
    public function testADisabledScheduleIsNotTouchedAndNotEnabled(): void
    {
        $due = $this->seedOptimizeSchedule(dueIn: '+6 days', enabled: false);

        $result = $this->expediter()->expediteAfterUpgrade(self::A_REBUILD);

        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue());
        self::assertSame($due, $this->storedNextDue());
        self::assertFalse($this->repository->getBySystemKey(self::SYSTEM_KEY)->getValue()->enabled);
    }

    /**
     * A schedule already due sooner than the next anchor slot is left alone. The upgrade is
     * a reason to wait less, never a reason to wait more.
     */
    public function testAScheduleAlreadyDueSoonerIsNotPushedOut(): void
    {
        $due = $this->seedOptimizeSchedule(dueIn: '-1 hour');

        $result = $this->expediter()->expediteAfterUpgrade(self::A_REBUILD);

        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue());
        self::assertSame($due, $this->storedNextDue());
    }

    /**
     * The scheduler has not run on a brand-new install, so the row is not there yet. That is
     * an ordinary state and not a failure to report.
     */
    public function testAnUnseededScheduleIsNotAnError(): void
    {
        $result = $this->expediter()->expediteAfterUpgrade(self::A_REBUILD);

        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue());
    }

    private function expediter(): DatabaseOptimizeExpediter
    {
        $logger = self::createStub(LoggerInterface::class);

        return new DatabaseOptimizeExpediter(
            $this->repository,
            new ResultHandler($logger),
            new ByteFormatter(),
            $logger,
            \Tests\Support\Clock\ZonedScheduleClock::in(),
        );
    }

    /** Seeds the row the way ScheduleSeeder does, and returns its stored next_due_at. */
    private function seedOptimizeSchedule(string $dueIn, bool $enabled = true): string
    {
        $due = DbClock::fromTimestamp((new DateTimeImmutable($dueIn))->getTimestamp());
        $insert = $this->repository->insertSystemSchedule(
            self::SYSTEM_KEY,
            'Optimize Databases',
            TaskKeys::of(DatabaseOptimizeSystemTask::class),
            [],
            new ScheduleCadence(7, ScheduleCadence::UNIT_DAYS, '07:00'),
            $due,
        );
        self::assertTrue($insert->isSuccess());

        if (!$enabled) {
            self::assertTrue($this->repository->setEnabled($insert->getValue(), false)->isSuccess());
        }

        return $due;
    }

    private function storedNextDue(): string
    {
        return $this->repository->getBySystemKey(self::SYSTEM_KEY)->getValue()->nextDueAt;
    }

    /** The same slot the subject aims for, computed the same way the cadence does. */
    private function nextSevenAmSlot(): string
    {
        return (new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS, '07:00'))
            ->nextDueUtcAfter(new DateTimeImmutable('now'));
    }

    /** Verifies that the optimization threshold includes its exact boundary. */
    public function testTheExactFreedSpaceThresholdBringsTheScheduleForward(): void
    {
        $this->seedOptimizeSchedule(dueIn: '+6 days');
        $result = $this->expediter()->expediteAfterUpgrade(SettingsRegistry::MIGRATION_OPTIMIZE_EXPEDITE_MIN_BYTES);
        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue());
        self::assertSame($this->nextSevenAmSlot(), $this->storedNextDue());
    }


    /** Verifies that a refused due-time write stays a database failure. */
    public function testARefusedDueTimeWritePropagates(): void
    {
        $repository = self::createStub(\App\Scheduling\ScheduleRepository::class);
        $repository->method('existsBySystemKey')->willReturn(\App\Core\Models\Result::successWithBool(true));
        $repository->method('getBySystemKey')->willReturn(\App\Core\Models\Result::successWithObject(self::assertSucceeded(\App\Scheduling\Models\Schedule::fromRow(['id' => 1, 'enabled' => 1, 'anchor_time' => '07:00']))));
        $repository->method('bringNextDueForward')->willReturn(\App\Core\Models\Result::databaseFailure('Due-time write refused.'));
        $logger = self::createStub(\App\Core\Logging\LoggerInterface::class);
        $result = (new DatabaseOptimizeExpediter($repository, new \App\Core\Utils\ResultHandler($logger), new \App\Core\Utils\ByteFormatter(), $logger, \Tests\Support\Clock\ZonedScheduleClock::in()))->expediteAfterUpgrade(self::A_REBUILD);
        self::assertTrue($result->isDatabaseFailure());
        self::assertSame('Due-time write refused.', $result->getMessage());
    }

}
