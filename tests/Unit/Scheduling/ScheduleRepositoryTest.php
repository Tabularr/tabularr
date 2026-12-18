<?php

declare(strict_types=1);

namespace Tests\Unit\Scheduling;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Scheduling\Models\Schedule;
use App\Scheduling\Models\ScheduleCadence;
use App\Scheduling\ScheduleRepository;
use App\Tasks\System\BackUpDatabaseSystemTask;
use App\Tasks\User\Convert\CleanTrackTitles;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

final class ScheduleRepositoryTest extends TestCase
{
    private SqliteConnection $db;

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
                next_due_at       TEXT    NOT NULL,
                last_run_at       TEXT,
                last_job_id       INTEGER,
                created_at        TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at        TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                off_reason        TEXT
            )",
        );
        $this->db->exec('CREATE TABLE schedule_task_presets (schedule_id INTEGER NOT NULL, position INTEGER NOT NULL, preset_id INTEGER NOT NULL, PRIMARY KEY (schedule_id, position), UNIQUE (schedule_id, preset_id))');
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * A schedule Tabularr turned off keeps its sentence while it stays off, through a save that
     * leaves it off too, and loses it when a person turns it on, by its switch or by a save.
     */
    public function testTheSentenceOfAScheduleTurnedOffLastsUntilItIsTurnedOn(): void
    {
        $repo = $this->createRepository();
        $cadence = new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS);
        foreach (['By switch', 'By save'] as $name) {
            self::assertTrue($repo->insertUserSchedule($name, 'task', null, [], [], $cadence, true, '2026-11-01 10:00:00')->isSuccess());
        }
        [$bySwitch, $bySave] = array_map(static fn($schedule): int => $schedule->id, $repo->listAll()->getValue());
        foreach ([$bySwitch, $bySave] as $id) {
            self::assertTrue($repo->turnOffWithReason($id, 'Turned off for a reason.')->isSuccess());
        }
        self::assertSame([[false, 'Turned off for a reason.'], [false, 'Turned off for a reason.']], array_map(static fn($schedule): array => [$schedule->enabled, $schedule->offReason], $repo->listAll()->getValue()));

        self::assertTrue($repo->setEnabled($bySwitch, false)->isSuccess());
        self::assertTrue($repo->updateUserSchedule($bySave, 'By save', 'task', null, [], [], $cadence, false, '2026-11-01 10:00:00')->isSuccess());
        self::assertSame(['Turned off for a reason.', 'Turned off for a reason.'], array_map(static fn($schedule): ?string => $schedule->offReason, $repo->listAll()->getValue()));

        self::assertTrue($repo->setEnabled($bySwitch, true)->isSuccess());
        self::assertTrue($repo->updateUserSchedule($bySave, 'By save', 'task', null, [], [], $cadence, true, '2026-11-01 10:00:00')->isSuccess());
        self::assertSame([[true, null], [true, null]], array_map(static fn($schedule): array => [$schedule->enabled, $schedule->offReason], $repo->listAll()->getValue()));
    }

    /**
     * The sentence says why Tabularr turned a schedule of one task off, so a schedule that a
     * person gives another task while it is off loses it, because it would name a task the
     * schedule no longer runs.
     */
    public function testTheSentenceOfAScheduleTurnedOffGoesWhenItsTaskChanges(): void
    {
        $repo = $this->createRepository();
        $cadence = new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS);
        self::assertTrue($repo->insertUserSchedule('Tags', 'task', null, [], [], $cadence, true, '2026-11-01 10:00:00')->isSuccess());
        $id = $repo->listAll()->getValue()[0]->id;
        self::assertTrue($repo->turnOffWithReason($id, 'Turned off for a reason.')->isSuccess());

        self::assertTrue($repo->updateUserSchedule($id, 'Tags', 'another task', null, [], [], $cadence, false, '2026-11-01 10:00:00')->isSuccess());

        self::assertSame([false, null], [$repo->listAll()->getValue()[0]->enabled, $repo->listAll()->getValue()[0]->offReason]);
    }

    public function testATargetPathThatIsNotUtf8KeepsItsBytes(): void
    {
        $repo = $this->createRepository();
        $cadence = new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS);

        self::assertTrue($repo->insertUserSchedule('Odd', 'scan', null, [], ["/media/\xFF"], $cadence, true, '2026-10-18 00:00:00')->isSuccess());

        self::assertSame(["/media/\xFF"], $repo->listAll()->getValue()[0]->targetPaths);
    }

    /** Updating preserves scalar IDs, empty selection, and ordered distinct positive IDs. */
    public function testUpdatesPreserveScalarNullAndListPresetIds(): void
    {
        $repo = $this->createRepository();
        $cadence = new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS);
        $insert = $repo->insertUserSchedule('Original', 'task', null, [], [], $cadence, true, '2026-11-01 10:00:00');
        self::assertTrue($insert->isSuccess());
        $id = $insert->getValue();

        foreach ([[7, [7]], [null, []], [[9, 9, 0, -1, 8], [9, 8]]] as [$input, $expected]) {
            $updated = $repo->updateUserSchedule($id, 'Updated', 'task', $input, [], [], $cadence, true, '2026-11-01 10:00:00');
            self::assertTrue($updated->isSuccess());
            $loaded = $repo->getById($id);
            self::assertTrue($loaded->isSuccess());
            self::assertSame($expected, $loaded->getValue()->presetIds);
        }
    }

    public function testInsertAndReadUserScheduleRoundTrips(): void
    {
        $repo = $this->createRepository();
        $cadence = new ScheduleCadence(3, ScheduleCadence::UNIT_DAYS, '02:30');

        $insert = $repo->insertUserSchedule(
            'Nightly clean',
            TaskKeys::of(CleanTrackTitles::class),
            7,
            ['scan_gates' => 'scan'],
            ['/tv', '/movies'],
            $cadence,
            true,
            '2026-07-10 02:30:00',
        );
        self::assertTrue($insert->isSuccess());
        $id = $insert->getValue();

        $getResult = $repo->getById($id);
        self::assertTrue($getResult->isSuccess());
        $schedule = $getResult->getValue();
        self::assertInstanceOf(Schedule::class, $schedule);
        self::assertSame('Nightly clean', $schedule->scheduleName);
        self::assertSame(Schedule::KIND_USER, $schedule->kind);
        self::assertSame(TaskKeys::of(CleanTrackTitles::class), $schedule->taskKey);
        self::assertSame(7, $schedule->presetId);
        self::assertSame(['scan_gates' => 'scan'], $schedule->options);
        self::assertSame(['/tv', '/movies'], $schedule->targetPaths);
        self::assertSame(3, $schedule->intervalValue);
        self::assertSame('days', $schedule->intervalUnit);
        self::assertSame('02:30', $schedule->anchorTime);
        self::assertTrue($schedule->enabled);
    }

    public function testExistsBySystemKey(): void
    {
        $repo = $this->createRepository();
        self::assertTrue($repo->insertSystemSchedule('library-scan', 'Library Scan', TaskKeys::scan('scan'), [], new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS, '02:00'), '2026-07-09 02:00:00')->isSuccess());

        self::assertTrue($repo->existsBySystemKey('library-scan')->getValue());
        self::assertFalse($repo->existsBySystemKey('does-not-exist')->getValue());
    }

    public function testAutomaticModeAndDerivedCadenceRoundTrip(): void
    {
        $repo = $this->createRepository();
        $inserted = $repo->insertSystemSchedule('scan-and-update', 'Scan & Update', TaskKeys::scan('scan-and-update'), [], new ScheduleCadence(7, 'days', '03:00'), '2026-10-01 10:00:00', 'automatic');
        self::assertTrue($inserted->isSuccess());
        $id = $inserted->getValue();
        $loaded = $repo->getById($id);
        self::assertTrue($loaded->isSuccess());
        self::assertTrue($loaded->getValue()->isAutomatic());
        self::assertTrue($repo->markFired($id, '2026-10-03 10:00:00', 12, new ScheduleCadence(2, 'days', '03:00'))->isSuccess());
        $loaded = $repo->getById($id);
        self::assertTrue($loaded->isSuccess());
        self::assertSame(2, $loaded->getValue()->intervalValue);
        self::assertSame('03:00', $loaded->getValue()->anchorTime);
        self::assertTrue($repo->advanceNextDue($id, '2026-10-06 10:00:00', new ScheduleCadence(3, 'days', '03:00'))->isSuccess());
        self::assertTrue($repo->updateSystemCadence($id, new ScheduleCadence(1, 'days', '04:00'), false, '2026-10-07 11:00:00', 'fixed')->isSuccess());
        $loaded = $repo->getById($id);
        self::assertTrue($loaded->isSuccess());
        self::assertFalse($loaded->getValue()->isAutomatic());
    }

    public function testGetBySystemKeyReturnsTheSeededRowOrAFailure(): void
    {
        $repo = $this->createRepository();
        self::assertTrue($repo->insertSystemSchedule('database-backup', 'Back Up Database', TaskKeys::of(BackUpDatabaseSystemTask::class), [], new ScheduleCadence(3, ScheduleCadence::UNIT_DAYS, '01:00'), '2026-07-12 01:00:00')->isSuccess());

        $found = $repo->getBySystemKey('database-backup');
        self::assertTrue($found->isSuccess());
        $schedule = $found->getValue();
        self::assertInstanceOf(Schedule::class, $schedule);
        self::assertSame('Back Up Database', $schedule->scheduleName);
        self::assertSame(Schedule::KIND_SYSTEM, $schedule->kind);
        self::assertSame(3, $schedule->intervalValue);
        self::assertSame('01:00', $schedule->anchorTime);

        // A missing key is a loud failure, never a silent null the caller must guess at.
        self::assertTrue($repo->getBySystemKey('does-not-exist')->isFailure());
    }

    public function testListEnabledExcludesDisabled(): void
    {
        $repo = $this->createRepository();
        $cadence = new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS);
        $enabledId = $repo->insertUserSchedule('on', 'task-a', null, [], [], $cadence, true, '2026-07-09 00:00:00')->getValue();
        $disabledId = $repo->insertUserSchedule('off', 'task-b', null, [], [], $cadence, false, '2026-07-09 00:00:00')->getValue();

        $enabled = $repo->listEnabled()->getValue();
        $ids = array_map(static fn(Schedule $s): int => $s->id, $enabled);
        self::assertContains($enabledId, $ids);
        self::assertNotContains($disabledId, $ids);
    }

    public function testMarkFiredStampsRunAndAdvancesDue(): void
    {
        $repo = $this->createRepository();
        $id = $repo->insertUserSchedule('run', 'task-a', null, [], [], new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS), true, '2026-07-09 00:00:00')->getValue();

        self::assertTrue($repo->markFired($id, '2026-07-10 00:00:00', 42)->isSuccess());

        $schedule = $repo->getById($id)->getValue();
        self::assertNotNull($schedule->lastRunAt);
        self::assertSame(42, $schedule->lastJobId);
        self::assertSame('2026-07-10 00:00:00', $schedule->nextDueAt);
    }

    public function testAdvanceNextDueDoesNotStampRun(): void
    {
        $repo = $this->createRepository();
        $id = $repo->insertUserSchedule('skip', 'task-a', null, [], [], new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS), true, '2026-07-09 00:00:00')->getValue();

        self::assertTrue($repo->advanceNextDue($id, '2026-07-10 00:00:00')->isSuccess());

        $schedule = $repo->getById($id)->getValue();
        self::assertNull($schedule->lastRunAt);
        self::assertNull($schedule->lastJobId);
        self::assertSame('2026-07-10 00:00:00', $schedule->nextDueAt);
    }

    public function testBringNextDueForwardMovesARowThatIsDueLater(): void
    {
        $repo = $this->createRepository();
        $id = $repo->insertUserSchedule('vacuum', 'task-a', null, [], [], new ScheduleCadence(7, ScheduleCadence::UNIT_DAYS, '07:00'), true, '2026-07-16 07:00:00')->getValue();

        $moved = $repo->bringNextDueForward($id, '2026-07-10 07:00:00');

        self::assertTrue($moved->isSuccess());
        self::assertTrue($moved->getValue());
        $schedule = $repo->getById($id)->getValue();
        self::assertSame('2026-07-10 07:00:00', $schedule->nextDueAt);
        // It changes when the next tick is due and nothing else. The interval, the run
        // history and the enabled state are not this statement's business.
        self::assertSame(7, $schedule->intervalValue);
        self::assertNull($schedule->lastRunAt);
    }

    /**
     * The comparison lives in the statement, so this path can never push a schedule further
     * out however it is called. A caller that has read a stale next_due_at is the case that
     * matters, because the scheduler fires rows between a read and a write.
     */
    public function testBringNextDueForwardRefusesToPushARowLater(): void
    {
        $repo = $this->createRepository();
        $id = $repo->insertUserSchedule('vacuum', 'task-a', null, [], [], new ScheduleCadence(7, ScheduleCadence::UNIT_DAYS, '07:00'), true, '2026-07-09 07:00:00')->getValue();

        $moved = $repo->bringNextDueForward($id, '2026-07-12 07:00:00');

        self::assertTrue($moved->isSuccess());
        self::assertFalse($moved->getValue(), 'A row already due sooner is left where it is.');
        self::assertSame('2026-07-09 07:00:00', $repo->getById($id)->getValue()->nextDueAt);
    }

    /**
     * Two runners that read the same due time race for one occurrence. The first claim moves
     * the row and the second, still holding the old due time, moves nothing.
     */
    public function testAnOccurrenceIsClaimedOnceFromTheDueTimeEachCallerRead(): void
    {
        $repo = $this->createRepository();
        $id = $repo->insertUserSchedule('backup', 'task-a', null, [], [], new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS, '01:00'), true, '2026-07-09 01:00:00')->getValue();

        $first = $repo->claimOccurrence($id, '2026-07-09 01:00:00', '2026-07-10 01:00:00');
        $second = $repo->claimOccurrence($id, '2026-07-09 01:00:00', '2026-07-10 01:00:30');

        self::assertTrue($first->isSuccess());
        self::assertTrue($first->getValue());
        self::assertTrue($second->isSuccess());
        self::assertFalse($second->getValue(), 'A caller holding the old due time claims nothing.');
        $schedule = $repo->getById($id)->getValue();
        self::assertSame('2026-07-10 01:00:00', $schedule->nextDueAt);
        self::assertNull($schedule->lastRunAt, 'A claim stamps no run.');
    }

    public function testDeleteRemovesUserButNotSystem(): void
    {
        $repo = $this->createRepository();
        $userId = $repo->insertUserSchedule('u', 'task-a', null, [], [], new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS), true, '2026-07-09 00:00:00')->getValue();
        $sysId = $repo->insertSystemSchedule('sys-key', 'Sys', 'system-task-prune', [], new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS, '04:00'), '2026-07-09 04:00:00')->getValue();

        self::assertTrue($repo->delete($userId)->isSuccess());
        self::assertTrue($repo->getById($userId)->isFailure(), 'user schedule should be gone');

        // Deleting a system schedule by id is a no-op. It must still exist.
        self::assertTrue($repo->delete($sysId)->isSuccess());
        self::assertTrue($repo->getById($sysId)->isSuccess(), 'system schedule must survive delete');
    }

    public function testUpdateUserScheduleIgnoresSystemRows(): void
    {
        $repo = $this->createRepository();
        $sysId = $repo->insertSystemSchedule('sys-key', 'Sys', 'system-task-prune', [], new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS, '04:00'), '2026-07-09 04:00:00')->getValue();

        // updateUserSchedule is scoped to kind='user'. This must not touch the system row.
        self::assertTrue($repo->updateUserSchedule($sysId, 'Hacked', 'evil-task', null, [], [], new ScheduleCadence(5, ScheduleCadence::UNIT_MINUTES), true, '2026-07-09 04:00:00')->isSuccess());

        $schedule = $repo->getById($sysId)->getValue();
        self::assertSame('Sys', $schedule->scheduleName);
        self::assertSame('system-task-prune', $schedule->taskKey);
    }

    public function testUpdateSystemCadenceUpdatesOnlyCadenceAndEnabled(): void
    {
        $repo = $this->createRepository();
        $sysId = $repo->insertSystemSchedule('sys-key', 'Sys', 'system-task-prune', ['a' => 1], new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS, '04:00'), '2026-07-09 04:00:00')->getValue();

        self::assertTrue($repo->updateSystemCadence($sysId, new ScheduleCadence(6, ScheduleCadence::UNIT_HOURS), false, '2026-07-09 10:00:00')->isSuccess());

        $schedule = $repo->getById($sysId)->getValue();
        self::assertSame(6, $schedule->intervalValue);
        self::assertSame('hours', $schedule->intervalUnit);
        self::assertNull($schedule->anchorTime);
        self::assertFalse($schedule->enabled);
        // Name/task/options untouched by a cadence update.
        self::assertSame('Sys', $schedule->scheduleName);
        self::assertSame(['a' => 1], $schedule->options);
    }

    private function createRepository(): ScheduleRepository
    {
        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($this->db);
        return new ScheduleRepository($libraryDb, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class), resultHandler: new \App\Core\Utils\ResultHandler(self::createStub(LoggerInterface::class)), );
    }

    /** Refused writes return database failures after SQLite rejects the statement. */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusedWrites')]
    public function testRefusedWriteIsNotReportedAsSuccess(string $operation, string $table, string $event, bool $missingTable): void
    {
        $repo = $this->createRepository();
        $cadence = new ScheduleCadence(1, 'days', '08:00');
        $user = $repo->insertUserSchedule('User', 'task', [7], [], [], $cadence, true, '2026-11-02 16:00:00');
        $system = $repo->insertSystemSchedule('system', 'System', 'task', [], $cadence, '2026-11-02 16:00:00');
        if ($user->isFailure() || $system->isFailure()) {
            self::fail('Schedule fixtures do not insert.');
        }
        $id = $user->getValue();
        $systemId = $system->getValue();
        if ($missingTable) {
            $this->db->exec('DROP TABLE ' . $table);
        } else {
            $this->db->exec("CREATE TRIGGER refuse_write BEFORE {$event} ON {$table} BEGIN SELECT RAISE(ABORT, 'write refused'); END");
        }
        $result = match ($operation) {
            'insertSystemSchedule' => $repo->insertSystemSchedule('new', 'New', 'task', [], $cadence, '2026-11-02 16:00:00'),
            'insertUserSchedule' => $repo->insertUserSchedule('New', 'task', [8], [], [], $cadence, true, '2026-11-02 16:00:00'),
            'alignSystemScheduleTaskKey' => $repo->alignSystemScheduleTaskKey('system', 'new-task'),
            'deleteSystemSchedulesNotIn' => $repo->deleteSystemSchedulesNotIn(['keep']),
            'renameSystemSchedule' => $repo->renameSystemSchedule($systemId, 'Renamed'),
            'deleteSystemScheduleByKey' => $repo->deleteSystemScheduleByKey('system'),
            'updateSystemCadence' => $repo->updateSystemCadence($systemId, $cadence, false, '2026-11-01 16:00:00'),
            'setEnabled' => $repo->setEnabled($id, false),
            'markFired' => $repo->markFired($id, '2026-11-01 16:00:00', 42),
            'advanceNextDue' => $repo->advanceNextDue($id, '2026-11-01 16:00:00'),
            'bringNextDueForward' => $repo->bringNextDueForward($id, '2026-11-01 16:00:00'),
            'delete' => $repo->delete($id),
            default => $repo->updateUserSchedule($id, 'Renamed', 'new-task', [8], [], [], $cadence, false, '2026-11-01 16:00:00'),
        };
        self::assertTrue($result->isDatabaseFailure(), $operation . ': ' . $result->getMessage());
    }

    /**
     * Supplies preparation and execution failures for every schedule write.
     * @return iterable<string, array{string, string, string, bool}>
     */
    public static function refusedWrites(): iterable
    {
        foreach ([
            'insertSystemSchedule' => ['schedules', 'INSERT'],
            'insertUserSchedule' => ['schedules', 'INSERT'],
            'alignSystemScheduleTaskKey' => ['schedules', 'UPDATE'],
            'deleteSystemSchedulesNotIn' => ['schedules', 'DELETE'],
            'renameSystemSchedule' => ['schedules', 'UPDATE'],
            'deleteSystemScheduleByKey' => ['schedules', 'DELETE'],
            'updateUserSchedule' => ['schedules', 'UPDATE'],
            'updateSystemCadence' => ['schedules', 'UPDATE'],
            'setEnabled' => ['schedules', 'UPDATE'],
            'markFired' => ['schedules', 'UPDATE'],
            'advanceNextDue' => ['schedules', 'UPDATE'],
            'bringNextDueForward' => ['schedules', 'UPDATE'],
            'delete' => ['schedules', 'DELETE'],
            'replacePresetLinks delete' => ['schedule_task_presets', 'DELETE'],
            'replacePresetLinks insert' => ['schedule_task_presets', 'INSERT'],
        ] as $operation => [$table, $event]) {
            if ($operation !== 'replacePresetLinks insert') {
                yield $operation . ' prepare' => [$operation, $table, $event, true];
            }
            yield $operation . ' execute' => [$operation, $table, $event, false];
        }
    }

    /** A refused preset replacement rolls back the schedule and its previous links. */
    public function testPresetFailureRollsBackTheEditableSchedule(): void
    {
        $repo = $this->createRepository();
        $cadence = new ScheduleCadence(1, 'days');
        $insert = $repo->insertUserSchedule('Original', 'task', [7, 8], [], [], $cadence, true, '2026-11-02 16:00:00');
        if ($insert->isFailure()) {
            self::fail($insert->getMessage());
        }
        $this->db->exec("CREATE TRIGGER refuse_link BEFORE INSERT ON schedule_task_presets WHEN NEW.preset_id = 10 BEGIN SELECT RAISE(ABORT, 'link refused'); END");
        $result = $repo->updateUserSchedule($insert->getValue(), 'Changed', 'changed-task', [9, 10], [], [], $cadence, false, '2026-11-01 16:00:00');
        self::assertTrue($result->isDatabaseFailure());
        $loaded = $repo->getById($insert->getValue());
        if ($loaded->isFailure()) {
            self::fail($loaded->getMessage());
        }
        self::assertSame(['Original', [7, 8]], [$loaded->getValue()->scheduleName, $loaded->getValue()->presetIds]);
    }

    /** Disabled schedules retain the local anchor across both daylight saving changes. */
    #[\PHPUnit\Framework\Attributes\DataProvider('daylightSavingTransitions')]
    public function testDisabledScheduleKeepsItsUtcDueTimeAcrossDaylightSaving(string $from, string $due): void
    {
        $repo = $this->createRepository();
        $cadence = new ScheduleCadence(1, 'days', '08:00');
        $next = $cadence->nextDueUtcAfter(new \DateTimeImmutable($from, new \DateTimeZone('America/Los_Angeles')));
        self::assertSame($due, $next);
        $insert = $repo->insertUserSchedule('Disabled', 'task', null, [], [], $cadence, false, $next);
        if ($insert->isFailure()) {
            self::fail($insert->getMessage());
        }
        $moved = $repo->bringNextDueForward($insert->getValue(), $due);
        $loaded = $repo->getById($insert->getValue());
        $enabled = $repo->listEnabled();
        if ($moved->isFailure() || $loaded->isFailure() || $enabled->isFailure()) {
            self::fail('Disabled schedule reads and writes succeed.');
        }
        self::assertSame([$due, false, [], false], [$loaded->getValue()->nextDueAt, $loaded->getValue()->enabled, $enabled->getValue(), $moved->getValue()]);
    }

    /**
     * Supplies the 23 hour and 25 hour local day transitions.
     * @return iterable<string, array{string, string}>
     */
    public static function daylightSavingTransitions(): iterable
    {
        yield 'spring' => ['2026-03-07 08:00:00', '2026-03-08 15:00:00'];
        yield 'fall' => ['2026-10-31 08:00:00', '2026-11-01 16:00:00'];
    }


    /** Verifies editable fields, normalized paths, and ordered preset identifiers. */
    public function testUserEditsRoundTripEveryFieldAndNormalizePaths(): void
    {
        $repo = $this->createRepository();
        // The repository's own normalization keeps positive ids in first order without duplicates.
        $insert = $repo->insertUserSchedule('  Original  ', '  task-a  ', [7, 7, 0, -2, 8], [], [], new ScheduleCadence(0, 'days'), false, '2026-11-01 10:00:00');
        self::assertTrue($insert->isSuccess());
        $id = $insert->getValue();
        $loaded = $repo->getById($id);
        self::assertTrue($loaded->isSuccess());
        self::assertSame(['Original', 'task-a', [7, 8], 1, false], [$loaded->getValue()->scheduleName, $loaded->getValue()->taskKey, $loaded->getValue()->presetIds, $loaded->getValue()->intervalValue, $loaded->getValue()->enabled]);
        foreach ([true, false] as $enabled) {
            $updated = $repo->updateUserSchedule($id, '  Edited  ', '  task-b  ', [9], ['depth' => 4], ['  /media/Movies  ', '', '  ', '/media/TV'], new ScheduleCadence(0, 'hours', '03:45'), $enabled, '2026-11-02 10:00:00');
            self::assertTrue($updated->isSuccess());
            $loaded = $repo->getById($id);
            self::assertTrue($loaded->isSuccess());
            $row = $loaded->getValue();
            self::assertSame(['Edited', 'task-b', [9], ['depth' => 4], ['/media/Movies', '/media/TV'], 1, 'hours', '03:45', $enabled, '2026-11-02 10:00:00'], [$row->scheduleName, $row->taskKey, $row->presetIds, $row->options, $row->targetPaths, $row->intervalValue, $row->intervalUnit, $row->anchorTime, $row->enabled, $row->nextDueAt]);
            self::assertSame($enabled ? 1 : 0, $this->db->querySingle('SELECT enabled FROM schedules WHERE id = ' . $id));
            $pathJson = $this->db->querySingle('SELECT target_paths_json FROM schedules WHERE id = ' . $id);
            self::assertIsString($pathJson);
            self::assertSame(['/media/Movies', '/media/TV'], json_decode($pathJson, true));
        }
    }

    /** Verifies independent name, task, and identifier validation. */
    public function testUserScheduleValidationRejectsEachBlankFieldAndZeroId(): void
    {
        $repo = $this->createRepository();
        foreach ([[' ', 'task'], ['Name', ' ']] as [$name, $task]) {
            self::assertTrue($repo->insertUserSchedule($name, $task, null, [], [], new ScheduleCadence(1, 'days'), true, '2026-11-01 10:00:00')->isFailure());
            self::assertTrue($repo->updateUserSchedule(1, $name, $task, null, [], [], new ScheduleCadence(1, 'days'), true, '2026-11-01 10:00:00')->isFailure());
        }
        self::assertTrue($repo->updateUserSchedule(0, 'Name', 'task', null, [], [], new ScheduleCadence(1, 'days'), true, '2026-11-01 10:00:00')->isFailure());
    }

    /** Verifies interval floors, enabled flags, and derived cadence writes. */
    public function testSystemCadenceAndEnableWritesStoreCanonicalValues(): void
    {
        $repo = $this->createRepository();
        $insert = $repo->insertSystemSchedule('probe', 'Probe', 'task', [], new ScheduleCadence(0, 'days'), '2026-11-01 10:00:00');
        self::assertTrue($insert->isSuccess());
        $id = $insert->getValue();
        foreach ([false, true] as $enabled) {
            self::assertTrue($repo->updateSystemCadence($id, new ScheduleCadence(0, 'hours'), $enabled, '2026-11-02 10:00:00')->isSuccess());
            self::assertSame($enabled ? 1 : 0, $this->db->querySingle('SELECT enabled FROM schedules WHERE id = ' . $id));
            self::assertTrue($repo->setEnabled($id, !$enabled)->isSuccess());
            self::assertSame($enabled ? 0 : 1, $this->db->querySingle('SELECT enabled FROM schedules WHERE id = ' . $id));
        }
        self::assertSame(1, $this->db->querySingle('SELECT interval_value FROM schedules WHERE id = ' . $id));
        foreach (['markFired', 'advanceNextDue'] as $method) {
            $unit = $method === 'markFired' ? 'minutes' : 'days';
            $cadence = new ScheduleCadence(5, $unit, '00:15');
            $result = $method === 'markFired' ? $repo->markFired($id, '2026-11-03 10:00:00', 42, $cadence) : $repo->advanceNextDue($id, '2026-11-04 10:00:00', $cadence);
            self::assertTrue($result->isSuccess());
            $loaded = $repo->getById($id);
            self::assertTrue($loaded->isSuccess());
            self::assertSame([5, $unit, null], [$loaded->getValue()->intervalValue, $loaded->getValue()->intervalUnit, $loaded->getValue()->anchorTime]);
        }
    }


    /** Verifies that pruning retains every requested system-key prefix. */
    public function testEveryPreservedPrefixProtectsItsSchedules(): void
    {
        $repo = $this->createRepository();
        foreach (['first:1', 'second:2', 'kept', 'removed'] as $key) {
            self::assertTrue($repo->insertSystemSchedule($key, $key, 'task', [], new ScheduleCadence(1, 'days'), '2026-11-01 10:00:00')->isSuccess());
        }
        self::assertTrue($repo->deleteSystemSchedulesNotIn(['kept'], ['first:', 'second:'])->isSuccess());
        $listed = $repo->listAll();
        self::assertTrue($listed->isSuccess());
        self::assertSame(['first:1', 'kept', 'second:2'], array_map(static fn(Schedule $schedule): ?string => $schedule->systemKey, $listed->getValue()));
    }

    /** Verifies that refused schedule writes release their transaction. */
    public function testARefusedScheduleWriteRollsBackBeforeTheNextWrite(): void
    {
        $repo = $this->createRepository();
        $cadence = new ScheduleCadence(1, 'days');
        $insert = $repo->insertUserSchedule('Original', 'task', [7], [], [], $cadence, true, '2026-11-01 10:00:00');
        self::assertTrue($insert->isSuccess());
        $id = $insert->getValue();
        foreach (['INSERT', 'UPDATE'] as $event) {
            $this->db->exec("CREATE TRIGGER refuse_schedule BEFORE " . $event . " ON schedules BEGIN SELECT RAISE(ABORT, 'write refused'); END");
            $result = $event === 'INSERT' ? $repo->insertUserSchedule('Refused', 'task', [8], [], [], $cadence, true, '2026-11-01 10:00:00') : $repo->updateUserSchedule($id, 'Refused', 'task', [8], [], [], $cadence, true, '2026-11-01 10:00:00');
            self::assertTrue($result->isDatabaseFailure());
            $this->db->exec('DROP TRIGGER refuse_schedule');
            $next = $repo->insertUserSchedule('Later', 'task', [9], [], [], $cadence, true, '2026-11-01 10:00:00');
            self::assertTrue($next->isSuccess(), $next->getMessage());
            $loaded = $repo->getById($id);
            self::assertTrue($loaded->isSuccess());
            self::assertSame(['Original', [7]], [$loaded->getValue()->scheduleName, $loaded->getValue()->presetIds]);
        }
    }

}
