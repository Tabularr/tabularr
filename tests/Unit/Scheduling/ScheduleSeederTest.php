<?php

declare(strict_types=1);

namespace Tests\Unit\Scheduling;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Scheduling\Models\Schedule;
use App\Scheduling\Models\ScheduleCadence;
use App\Scheduling\Models\SystemScheduleGroup;
use App\Scheduling\ScheduleRepository;
use App\Scheduling\ScheduleSeeder;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\BackUpDatabaseSystemTask;
use App\Tasks\System\DatabaseOptimizeSystemTask;
use App\Tasks\System\FileCleanupSystemTask;
use App\Tasks\System\PruneHistoryAndLogsSystemTask;
use App\Tasks\System\RecentChangesSyncSystemTask;
use App\Tasks\System\SyncTitleTagsSystemTask;
use App\Tasks\System\UpdateCheckSystemTask;
use App\Tasks\User\Convert\EditTracks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

final class ScheduleSeederTest extends TestCase
{
    /** The instant every seed in this file runs at unless a test names another. */
    private const string NOW = '2026-11-24 12:00:00 UTC';

    /** The local date of {@see NOW}, which a seeded daily schedule counts from. */
    private const string TODAY = '2026-11-24';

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
                run_days          TEXT,
                start_date        TEXT,
                enabled           INTEGER NOT NULL DEFAULT 1,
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

    public function testSeedsAllSystemSchedules(): void
    {
        $seeder = $this->createSeeder();
        self::assertTrue($seeder->ensureSystemSchedules()->isSuccess());

        $all = $this->repository->listAll()->getValue();
        self::assertCount(self::seededRowCount(), $all);
        foreach ($all as $schedule) {
            self::assertSame(Schedule::KIND_SYSTEM, $schedule->kind);
            self::assertNotNull($schedule->systemKey);
        }

        $deep = $this->findBySystemKey('deep-scan-and-update');
        self::assertNotNull($deep);
        self::assertSame(TaskKeys::scan('deep-scan-and-update'), $deep->taskKey);
        self::assertSame(ScheduleCadence::UNIT_MONTHS, $deep->intervalUnit);
        self::assertSame('1', $deep->runDays);
        self::assertSame('05:00', $deep->anchorTime);
        self::assertTrue($deep->enabled);
        self::assertSame(['scan_gates' => 'deep-scan-and-update'], $deep->options);

        // Named rather than left to the count above. A bare assertCount is satisfied by any
        // six rows, so it would go on passing if this one were renamed, retired, or pointed
        // at a task id that does not exist. And this is also the row an operator disables
        // to stop the app checking for updates, which is the only switch there is for that.
        $updateCheck = $this->findBySystemKey('update-check');
        self::assertNotNull($updateCheck, 'The update check must be seeded as a system schedule.');
        self::assertSame(TaskKeys::of(UpdateCheckSystemTask::class), $updateCheck->taskKey);
        self::assertSame(1, $updateCheck->intervalValue);
        self::assertSame(ScheduleCadence::UNIT_DAYS, $updateCheck->intervalUnit);
        self::assertTrue($updateCheck->enabled);

        // Named for the same reason: this is the row that deletes files, and the count
        // above would keep passing if it were retired or pointed at a task id that does
        // not exist. Seeded BEFORE maintenance so the sweeps are not competing with the
        // log-archive pass for the same disk.
        $fileCleanup = $this->findBySystemKey('file-cleanup');
        self::assertNotNull($fileCleanup, 'File cleanup must be seeded as a system schedule.');
        self::assertSame(TaskKeys::of(FileCleanupSystemTask::class), $fileCleanup->taskKey);
        self::assertSame(1, $fileCleanup->intervalValue);
        self::assertSame(ScheduleCadence::UNIT_DAYS, $fileCleanup->intervalUnit);
        self::assertSame('03:30', $fileCleanup->anchorTime);
        self::assertTrue($fileCleanup->enabled);

        // Named because a bare count would keep passing if this row were retired, pointed
        // at a different task, or folded into nightly maintenance. And VACUUM exclusive-
        // locking the whole file after a library change is the Plex pattern this row
        // exists to refuse. Every Monday at 00:30, before the backup at 01:00.
        $optimize = $this->findBySystemKey('database-optimize');
        self::assertNotNull($optimize, 'Optimize Databases must be seeded as a system schedule.');
        self::assertSame(TaskKeys::of(DatabaseOptimizeSystemTask::class), $optimize->taskKey);
        self::assertSame(ScheduleCadence::UNIT_WEEKS, $optimize->intervalUnit);
        self::assertSame('1', $optimize->runDays);
        self::assertSame('00:30', $optimize->anchorTime);
        self::assertTrue($optimize->enabled);
        self::assertSame([], $optimize->options);

        // Named for the same reason, and because its absence is what this row fixes:
        // Sync Title Tags was registered as a task and referenced by
        // nothing at all, so on a fresh install a Sonarr mapping never converged
        // until the user found the task and scheduled it by hand.
        $reconcile = $this->findBySystemKey('title-tag-reconcile');
        self::assertNotNull($reconcile, 'Sync Title Tags must be seeded as a system schedule.');
        self::assertSame(TaskKeys::of(SyncTitleTagsSystemTask::class), $reconcile->taskKey);
        self::assertSame(1, $reconcile->intervalValue);
        self::assertSame(ScheduleCadence::UNIT_DAYS, $reconcile->intervalUnit);
        self::assertSame('04:00', $reconcile->anchorTime);
        self::assertTrue($reconcile->enabled);
        self::assertSame([], $reconcile->options);
    }

    /**
 * Every seeded row, in full. The test above names four of the eight and
 * counts the rest, so the other four rows' cadence, anchor hour and options
 * were ungraded: an interval could move by a day and an options array could
 * be emptied with the suite green.
 *
 * The values matter individually. `scan_gates` is what separates a discovery
 * scan from a full reconciliation. An empty options array turns the weekly
 * "Scan & Update" into a plain scan that still reports success. And the
 * anchor hours are staggered on purpose (file cleanup at 03:30 runs its
 * sweeps half an hour before maintenance touches the same disk).
 *
 * @param array<string, mixed> $options
 */
    #[DataProvider('seededRows')]
    public function testEverySeededRowIsExactlyThis(
        string $systemKey,
        string $name,
        string $taskKey,
        int $intervalValue,
        string $anchorTime,
        array $options,
        string $intervalUnit = ScheduleCadence::UNIT_DAYS,
        ?string $runDays = null,
        ?string $startDate = self::TODAY,
    ): void {
        self::assertTrue($this->createSeeder()->ensureSystemSchedules()->isSuccess());

        $row = $this->findBySystemKey($systemKey);
        self::assertNotNull($row, $systemKey . ' must be seeded');
        self::assertSame($name, $row->scheduleName);
        self::assertSame($taskKey, $row->taskKey);
        self::assertSame($intervalValue, $row->intervalValue);
        self::assertSame($intervalUnit, $row->intervalUnit);
        self::assertSame($anchorTime, $row->anchorTime);
        self::assertSame($options, $row->options);
        self::assertSame($runDays, $row->runDays);
        self::assertSame($intervalUnit === ScheduleCadence::UNIT_DAYS ? $startDate : null, $row->startDate);
        self::assertFalse($row->isAutomatic(), 'A seeded schedule runs on the days it names, so none is seeded Automatic.');
        self::assertTrue($row->enabled);
    }

    /**
 * @return iterable<string, array{0: string, 1: string, 2: string, 3: int, 4: string, 5: array<string, mixed>, 6?: string, 7?: string|null, 8?: string|null}>
 */
    public static function seededRows(): iterable
    {
        yield 'library-scan' => ['library-scan', 'Library Scan', TaskKeys::scan('scan'), 1, '02:00', ['scan_gates' => 'scan']];
        yield 'scan-and-update' => ['scan-and-update', 'Scan & Update', TaskKeys::scan('scan-and-update'), 1, '03:00', ['scan_gates' => 'scan-and-update'], ScheduleCadence::UNIT_WEEKS, '1'];
        yield 'deep-scan-and-update' => ['deep-scan-and-update', 'Deep Scan & Update', TaskKeys::scan('deep-scan-and-update'), 1, '05:00', ['scan_gates' => 'deep-scan-and-update'], ScheduleCadence::UNIT_MONTHS, '1'];
        yield 'maintenance' => ['maintenance', 'Prune History and Logs', TaskKeys::of(PruneHistoryAndLogsSystemTask::class), 1, '04:00', []];
        yield 'file-cleanup' => ['file-cleanup', 'Clean Up Tabularr Data', TaskKeys::of(FileCleanupSystemTask::class), 1, '03:30', []];
        yield 'database-optimize' => ['database-optimize', 'Optimize Databases', TaskKeys::of(DatabaseOptimizeSystemTask::class), 1, '00:30', [], ScheduleCadence::UNIT_WEEKS, '1'];
        yield 'database-backup' => ['database-backup', 'Back Up Database', TaskKeys::of(BackUpDatabaseSystemTask::class), 3, '01:00', [], ScheduleCadence::UNIT_DAYS, null, ScheduleSeeder::BACKUP_START_DATE];
        yield 'title-tag-reconcile' => ['title-tag-reconcile', 'Sync Title Tags', TaskKeys::of(SyncTitleTagsSystemTask::class), 1, '04:00', []];
        yield 'update-check' => ['update-check', 'Check for Updates', TaskKeys::of(UpdateCheckSystemTask::class), 1, '06:00', []];
        yield 'metadata-provider-refresh' => ['metadata-provider-refresh', 'Get Recent Changes from Metadata Providers', TaskKeys::scan('refresh-metadata-providers'), 1, '06:30', ['scan_gates' => 'refresh-metadata-providers']];
        yield 'recent-changes' => ['recent-changes', 'Get Recent Changes from Managers and Servers', TaskKeys::of(RecentChangesSyncSystemTask::class), 15, '00:05', [], ScheduleCadence::UNIT_MINUTES, null, null];
        yield 'read-detailed-mediainfo' => ['read-detailed-mediainfo', 'Read Detailed MediaInfo', TaskKeys::of(\App\Tasks\System\ReadDetailedMediaInfoSystemTask::class), 15, '00:10', [], ScheduleCadence::UNIT_MINUTES, null, null];
    }

    public function testSeedingIsIdempotent(): void
    {
        $seeder = $this->createSeeder();
        self::assertTrue($seeder->ensureSystemSchedules()->isSuccess());
        self::assertTrue($seeder->ensureSystemSchedules()->isSuccess());

        self::assertCount(self::seededRowCount(), $this->repository->listAll()->getValue());
    }

    public function testUserEditedCadenceSurvivesReseeding(): void
    {
        $seeder = $this->createSeeder();
        self::assertTrue($seeder->ensureSystemSchedules()->isSuccess());

        // Find the library-scan system schedule and change its cadence + disable it.
        $scan = $this->findBySystemKey('library-scan');
        self::assertNotNull($scan);
        self::assertTrue($this->repository->updateSystemCadence($scan->id, new ScheduleCadence(12, ScheduleCadence::UNIT_HOURS), false, '2026-07-09 00:00:00')->isSuccess());

        // Re-seeding must not overwrite the user's edit.
        self::assertTrue($seeder->ensureSystemSchedules()->isSuccess());

        $reloaded = $this->findBySystemKey('library-scan');
        self::assertNotNull($reloaded);
        self::assertSame(12, $reloaded->intervalValue);
        self::assertSame('hours', $reloaded->intervalUnit);
        self::assertFalse($reloaded->enabled);
    }

    public function testReseedingRealignsDriftedTaskKey(): void
    {
        $seeder = $this->createSeeder();
        self::assertTrue($seeder->ensureSystemSchedules()->isSuccess());

        // Simulate an install seeded before the scan family was split: the
        // "Scan & Update" schedule still points at the old base scan task id.
        $this->db->exec("UPDATE schedules SET task_key = '" . TaskKeys::scan('scan') . "' WHERE system_key = 'scan-and-update'");
        $drifted = $this->findBySystemKey('scan-and-update');
        self::assertNotNull($drifted);
        self::assertSame(TaskKeys::scan('scan'), $drifted->taskKey);

        // Re-seeding realigns the task_key without touching cadence/enabled.
        self::assertTrue($seeder->ensureSystemSchedules()->isSuccess());

        $reloaded = $this->findBySystemKey('scan-and-update');
        self::assertNotNull($reloaded);
        self::assertSame(TaskKeys::scan('scan-and-update'), $reloaded->taskKey);
        self::assertCount(self::seededRowCount(), $this->repository->listAll()->getValue());
    }

    public function testReseedingRemovesRetiredSystemSchedules(): void
    {
        $seeder = $this->createSeeder();
        self::assertTrue($seeder->ensureSystemSchedules()->isSuccess());

        // Simulate a row seeded by an older build whose system_key has since been
        // retired: it points at a task id the registry no longer knows, so the
        // seeder must remove it. While user schedules are never touched.
        $this->db->exec(
            "INSERT INTO schedules (schedule_name, kind, system_key, task_key, next_due_at)
             VALUES ('Music Identity Sweep', 'system', 'music-identity-sweep', 'system-music-identity-sweep', '2026-07-25 03:30:00')",
        );
        $this->db->exec(
            "INSERT INTO schedules (schedule_name, kind, task_key, next_due_at)
             VALUES ('My user schedule', 'user', '" . TaskKeys::of(EditTracks::class) . "', '2026-07-25 05:00:00')",
        );

        self::assertTrue($seeder->ensureSystemSchedules()->isSuccess());

        self::assertNull($this->findBySystemKey('music-identity-sweep'), 'The retired system row must be removed.');
        $names = array_map(static fn($schedule) => $schedule->scheduleName, $this->repository->listAll()->getValue());
        self::assertContains('My user schedule', $names, 'User schedules must survive system-row retirement.');
        self::assertCount(self::seededRowCount() + 1, $this->repository->listAll()->getValue());
    }

    public function testReseedingKeepsEachConnectionsTagSyncSchedule(): void
    {
        self::assertTrue($this->createSeeder()->ensureSystemSchedules()->isSuccess());
        $this->db->exec(
            "INSERT INTO schedules (schedule_name, kind, system_key, task_key, options_json, next_due_at)
             VALUES ('Sync Title Tags: Sonarr Main', 'system', 'title-tag-sync:4', '" . TaskKeys::of(SyncTitleTagsSystemTask::class) . "',
                     '{\"connection_ids\":[4]}', '2026-07-25 03:30:00')",
        );

        self::assertTrue($this->createSeeder()->ensureSystemSchedules()->isSuccess());

        self::assertNotNull($this->findBySystemKey('title-tag-sync:4'), 'The tag sync settings own this row, not the seeder.');
    }

    /**
 * The upgrade path off the two separate prune schedules. An install seeded by an
 * older build carries `task-db-prune` and `jobs-db-prune` rows pointing at task ids
 * the registry no longer publishes. They would sit in Settings to Schedules looking
 * live and silently fail every night. Re-seeding must retire both and leave the one
 * `maintenance` row that now does their work.
 */
    public function testRetiredPruneSchedulesAreReplacedByTheMergedMaintenanceRow(): void
    {
        $this->db->exec(
            "INSERT INTO schedules (schedule_name, kind, system_key, task_key, next_due_at)
             VALUES ('Task Database Pruning', 'system', 'task-db-prune', 'system-task-prune', '2026-07-25 04:00:00'),
                    ('Jobs Database Pruning', 'system', 'jobs-db-prune', 'system-jobs-prune', '2026-07-25 04:30:00')",
        );

        self::assertTrue($this->createSeeder()->ensureSystemSchedules()->isSuccess());

        self::assertNull($this->findBySystemKey('task-db-prune'));
        self::assertNull($this->findBySystemKey('jobs-db-prune'));

        $maintenance = $this->findBySystemKey('maintenance');
        self::assertNotNull($maintenance);
        self::assertSame(TaskKeys::of(PruneHistoryAndLogsSystemTask::class), $maintenance->taskKey);
        self::assertCount(self::seededRowCount(), $this->repository->listAll()->getValue());
    }

    /**
 * A seeded schedule showing up under "Other" means someone added a definition
 * and not a {@see SystemScheduleGroup} mapping. Visible rather than silently
 * filed under whichever group happened to be the fallback. But still wrong,
 * so this fails the build instead of waiting for someone to notice the page.
 *
 * The reverse is the leftover mapping: a retired key still in KEY_GROUPS would
 * keep a heading alive for a row that no longer exists.
 */
    public function testSeededKeysAndDisplayGroupsAreTheSameSet(): void
    {
        self::assertTrue($this->createSeeder()->ensureSystemSchedules()->isSuccess());

        $seeded = [];
        foreach ($this->repository->listAll()->getValue() as $schedule) {
            self::assertNotNull($schedule->systemKey);
            $seeded[] = $schedule->systemKey;
            self::assertNotSame(
                SystemScheduleGroup::Other,
                SystemScheduleGroup::forSystemKey($schedule->systemKey),
                $schedule->systemKey . ' has no SystemScheduleGroup mapping; it would render under Other.',
            );
        }

        $keyGroups = (new \ReflectionClass(SystemScheduleGroup::class))->getConstant('KEY_GROUPS');
        self::assertIsArray($keyGroups);
        $mapped = array_keys($keyGroups);
        sort($seeded);
        sort($mapped);
        self::assertSame($mapped, $seeded, 'SystemScheduleGroup::KEY_GROUPS and ScheduleSeeder definitions must name the same keys.');
    }

    private function findBySystemKey(string $key): ?Schedule
    {
        foreach ($this->repository->listAll()->getValue() as $schedule) {
            if ($schedule->systemKey === $key) {
                return $schedule;
            }
        }
        return null;
    }

    public function testSeededSchedulesRunOnTheSameDaysWhateverDayTheyAreSeeded(): void
    {
        // Seeded on a Thursday afternoon in Berlin, every seeded calendar names its own day.
        self::assertTrue($this->createSeeder('Europe/Berlin', '2026-11-26 15:00:00 UTC')->ensureSystemSchedules()->isSuccess());

        self::assertSame('2026-11-29 23:30:00', $this->findBySystemKey('database-optimize')?->nextDueAt, 'Monday 00:30 in Berlin.');
        self::assertSame('2026-11-30 02:00:00', $this->findBySystemKey('scan-and-update')?->nextDueAt, 'Monday 03:00 in Berlin.');
        self::assertSame('2026-12-01 04:00:00', $this->findBySystemKey('deep-scan-and-update')?->nextDueAt, 'The 1st at 05:00 in Berlin.');
        // 2026-11-27 is 330 days after 2026-01-01, so the backup's next run is that night.
        self::assertSame('2026-11-27 00:00:00', $this->findBySystemKey('database-backup')?->nextDueAt, '01:00 in Berlin on 2026-11-27.');
    }

    public function testTwoInstallsSeededOnDifferentDaysBackUpOnTheSameNights(): void
    {
        self::assertTrue($this->createSeeder('UTC', '2026-11-24 12:00:00 UTC')->ensureSystemSchedules()->isSuccess());
        $first = $this->findBySystemKey('database-backup')?->nextDueAt;
        $this->db->exec('DELETE FROM schedules');
        self::assertTrue($this->createSeeder('UTC', '2026-11-25 12:00:00 UTC')->ensureSystemSchedules()->isSuccess());

        self::assertSame('2026-11-27 01:00:00', $first);
        self::assertSame('2026-11-27 01:00:00', $this->findBySystemKey('database-backup')?->nextDueAt);
    }

    public function testAnEmptyDueTimeIsWorkedOutFromNow(): void
    {
        self::assertTrue($this->createSeeder('UTC', '2026-11-24 12:00:00 UTC')->ensureSystemSchedules()->isSuccess());
        // What the schema step leaves on a seeded row it moved to its new days, with the due
        // time of the old cadence long gone.
        $this->db->exec("UPDATE schedules SET next_due_at = '' WHERE system_key = 'database-optimize'");

        self::assertTrue($this->createSeeder('UTC', '2026-11-25 09:00:00 UTC')->ensureSystemSchedules()->isSuccess());

        self::assertSame('2026-11-30 00:30:00', $this->findBySystemKey('database-optimize')?->nextDueAt);
    }

    public function testAnEveryNDaysRowWithoutAStartDateKeepsTheDaysItRunsOn(): void
    {
        // A person's every-7-days schedule whose next run is a Thursday at 07:00 Berlin time,
        // which is 06:00 UTC.
        $this->db->exec(
            "INSERT INTO schedules (schedule_name, kind, task_key, interval_value, interval_unit, anchor_time, next_due_at)
             VALUES ('Weekly Edit', 'user', '" . TaskKeys::of(EditTracks::class) . "', 7, 'days', '07:00', '2026-11-26 06:00:00')",
        );

        self::assertTrue($this->createSeeder('Europe/Berlin', '2026-11-24 12:00:00 UTC')->ensureSystemSchedules()->isSuccess());

        $row = $this->findByName('Weekly Edit');
        self::assertNotNull($row);
        self::assertSame('2026-11-26', $row->startDate, 'The local date of its next run.');
        self::assertSame('2026-11-26 06:00:00', $row->nextDueAt, 'Its due time stays as it was.');
        // A made-up run on a Saturday leaves it on Thursdays.
        $after = $row->cadence()->nextDueAfter(new \DateTimeImmutable('2026-11-28 14:05:00', new \DateTimeZone('Europe/Berlin')));
        self::assertSame('2026-12-03 07:00 Thu', $after->format('Y-m-d H:i D'));
    }

    public function testAnUnanchoredDaysRowAndAMinutesRowGetNoStartDate(): void
    {
        $this->db->exec(
            "INSERT INTO schedules (schedule_name, kind, system_key, task_key, interval_value, interval_unit, anchor_time, next_due_at)
             VALUES ('Sync Title Tags: Sonarr', 'system', 'title-tag-sync:4', '" . TaskKeys::of(SyncTitleTagsSystemTask::class) . "', 2, 'days', NULL, '2026-11-26 06:00:00')",
        );

        self::assertTrue($this->createSeeder()->ensureSystemSchedules()->isSuccess());

        self::assertNull($this->findBySystemKey('title-tag-sync:4')?->startDate);
        self::assertNull($this->findBySystemKey('recent-changes')?->startDate);
    }

    private function findByName(string $name): ?Schedule
    {
        foreach ($this->repository->listAll()->getValue() as $schedule) {
            if ($schedule->scheduleName === $name) {
                return $schedule;
            }
        }
        return null;
    }

    private function createSeeder(string $zone = 'UTC', string $instant = self::NOW): ScheduleSeeder
    {
        return new ScheduleSeeder($this->repository, self::createStub(ResultHandler::class), self::createStub(LoggerInterface::class), new TaskRegistry(), \Tests\Support\Clock\ZonedScheduleClock::in($zone, $instant));
    }

    /**
 * How many rows {@see seededRows()} currently names. Count assertions follow this
 * rather than a magic number, so adding a definition without updating the provider
 * fails the per-row test instead of a later count that no longer describes anything.
 */
    private static function seededRowCount(): int
    {
        return iterator_count(self::seededRows());
    }
}
