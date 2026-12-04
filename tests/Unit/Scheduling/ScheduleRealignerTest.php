<?php

declare(strict_types=1);

namespace Tests\Unit\Scheduling;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Scheduling\Models\ScheduleCadence;
use App\Scheduling\ScheduleRealigner;
use App\Scheduling\ScheduleRepository;
use App\Tasks\System\PruneHistoryAndLogsSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/**
 * After restoring a backup, the first scheduled action must not be taking a database backup.
 *
 * A restore replaces `schedules.next_due_at` with the ledger the backup was taken with, so
 * every row is overdue and {@see \App\Scheduling\SchedulingDuty}'s catch-up-once rule fires
 * all of them within one 30-second tick. These tests pin the two halves of the answer: an
 * already-due row is pushed to its next real occurrence, and a row that is genuinely not due
 * yet is not touched (which is what stops a "fix" that simply resets every schedule and
 * silently moves the user's cadence).
 */
final class ScheduleRealignerTest extends TestCase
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
                options_json      TEXT    NOT NULL DEFAULT '{}',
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
                updated_at        TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",
        );
        $this->db->exec(
            'CREATE TABLE schedule_task_presets (schedule_id INTEGER NOT NULL, position INTEGER NOT NULL,'
            . ' preset_id INTEGER NOT NULL, PRIMARY KEY (schedule_id, position), UNIQUE (schedule_id, preset_id))',
        );
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testAnOverdueScheduleIsPushedToItsNextOccurrenceInsteadOfFiring(): void
    {
        // Exactly the shape a restore lands: a three-day-old backup's due time for the
        // seeded database-backup schedule.
        $this->insertSchedule('Back Up Database', 'database-backup', '2026-08-10 01:00:00', 3, '01:00');

        $realigned = $this->realigner()->realignOverdue();

        self::assertTrue($realigned->isSuccess());
        self::assertSame(['Back Up Database'], $realigned->getValue());

        $nextDue = DbClock::parse($this->nextDueOf('Back Up Database'));
        self::assertNotNull($nextDue);
        self::assertGreaterThan(time(), $nextDue, 'A realigned schedule must land in the future.');
    }

    public function testTheNewDueTimeIsTheCadenceItsOwnNextOccurrence(): void
    {
        // Proves the realign delegates to ScheduleCadence rather than inventing arithmetic:
        // "every 3 days at 01:00" must land on an 01:00, not on "now + 3 days".
        $this->insertSchedule('Back Up Database', 'database-backup', '2026-08-10 01:00:00', 3, '01:00');

        self::assertTrue($this->realigner()->realignOverdue()->isSuccess());

        $expected = (new ScheduleCadence(3, ScheduleCadence::UNIT_DAYS, '01:00'))
            ->nextDueUtcAfter(new \DateTimeImmutable('now'));
        self::assertSame($expected, $this->nextDueOf('Back Up Database'));
    }

    public function testAScheduleThatIsNotDueYetIsLeftAlone(): void
    {
        // The guard against a "fix" that resets the whole table: a backup taken an hour ago
        // carries due times that are still in the future, and moving those would silently
        // shift the user's next run.
        $future = gmdate('Y-m-d H:i:s', time() + 86400);
        $this->insertSchedule('Library Scan', 'library-scan', $future, 1, '02:00');

        $realigned = $this->realigner()->realignOverdue();

        self::assertTrue($realigned->isSuccess());
        self::assertSame([], $realigned->getValue());
        self::assertSame($future, $this->nextDueOf('Library Scan'));
    }

    public function testADisabledScheduleIsRealignedToo(): void
    {
        // It cannot fire while disabled, but it fires the instant it is switched on. The
        // same surprise, one user action later instead of one scheduler tick.
        $this->insertSchedule('Scan & Update', 'scan-and-update', '2026-08-01 03:00:00', 7, '03:00', enabled: false);

        $realigned = $this->realigner()->realignOverdue();

        self::assertTrue($realigned->isSuccess());
        self::assertSame(['Scan & Update'], $realigned->getValue());
        $nextDue = DbClock::parse($this->nextDueOf('Scan & Update'));
        self::assertNotNull($nextDue);
        self::assertGreaterThan(time(), $nextDue);
    }

    public function testARowWithAnUnreadableDueTimeIsRepairedRatherThanSkipped(): void
    {
        // The scheduler skips such a row forever, so it would never fire again. Writing a
        // real due time is strictly a repair. And this is the branch a "> now" comparison
        // written without thinking about null would silently drop.
        $this->insertSchedule('Broken', TaskKeys::of(PruneHistoryAndLogsSystemTask::class), '', 1, '04:00');

        $realigned = $this->realigner()->realignOverdue();

        self::assertTrue($realigned->isSuccess());
        self::assertSame(['Broken'], $realigned->getValue());
        self::assertNotSame('', $this->nextDueOf('Broken'));
    }

    public function testEveryOverdueRowIsMovedNotJustTheFirst(): void
    {
        // A restore lands the whole ledger overdue at once; stopping after one would leave
        // the rest to fire on the next tick, which is the original bug with extra steps.
        $this->insertSchedule('Library Scan', 'library-scan', '2026-08-01 02:00:00', 1, '02:00');
        $this->insertSchedule('Back Up Database', 'database-backup', '2026-08-01 01:00:00', 3, '01:00');
        $this->insertSchedule('Prune History and Logs', 'maintenance', '2026-08-01 04:00:00', 1, '04:00');

        $realigned = $this->realigner()->realignOverdue();
        self::assertTrue($realigned->isSuccess());

        // Sorted before comparing: the order is the repository's listing order, which is
        // not this test's subject and would make it fail for the wrong reason.
        $names = $realigned->getValue();
        sort($names);
        self::assertSame(['Back Up Database', 'Library Scan', 'Prune History and Logs'], $names);
        foreach (['Library Scan', 'Back Up Database', 'Prune History and Logs'] as $name) {
            $nextDue = DbClock::parse($this->nextDueOf($name));
            self::assertNotNull($nextDue);
            self::assertGreaterThan(time(), $nextDue, $name . ' was left overdue.');
        }
    }

    public function testAnUnreadableSchedulesTableIsAFailureNotASilentNoOp(): void
    {
        // A restored database can be a schema behind. The caller turns this into a note on
        // the restore report; reporting "0 realigned" instead would claim work that never
        // happened.
        $this->db->exec('DROP TABLE schedules');

        $realigned = $this->realigner()->realignOverdue();

        self::assertTrue($realigned->isFailure());
    }

    private function realigner(?LoggerInterface $logger = null): ScheduleRealigner
    {
        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($this->db);

        return new ScheduleRealigner(
            new ScheduleRepository($libraryDb, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class), resultHandler: new \App\Core\Utils\ResultHandler(self::createStub(LoggerInterface::class)), ),
            self::createStub(ResultHandler::class),
            $logger ?? self::createStub(LoggerInterface::class),
            \Tests\Support\Clock\ZonedScheduleClock::in(),
        );
    }

    private function insertSchedule(
        string $name,
        string $systemKey,
        string $nextDueAt,
        int $intervalValue,
        string $anchorTime,
        bool $enabled = true,
    ): void {
        $stmt = $this->db->prepare(
            "INSERT INTO schedules (schedule_name, kind, system_key, task_key, interval_value, interval_unit,"
            . " anchor_time, enabled, next_due_at) VALUES (:name, 'system', :key, :task, :interval, 'days',"
            . ' :anchor, :enabled, :due)',
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':name', $name, SQLITE3_TEXT);
        $stmt->bindValue(':key', $systemKey, SQLITE3_TEXT);
        $stmt->bindValue(':task', 'system-' . $systemKey, SQLITE3_TEXT);
        $stmt->bindValue(':interval', $intervalValue, SQLITE3_INTEGER);
        $stmt->bindValue(':anchor', $anchorTime, SQLITE3_TEXT);
        $stmt->bindValue(':enabled', $enabled ? 1 : 0, SQLITE3_INTEGER);
        $stmt->bindValue(':due', $nextDueAt, SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());
    }

    private function nextDueOf(string $name): string
    {
        $stmt = $this->db->prepare('SELECT next_due_at FROM schedules WHERE schedule_name = :name');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':name', $name, SQLITE3_TEXT);
        $result = $stmt->execute();
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_ASSOC);
        $result->finalize();
        self::assertIsArray($row);
        self::assertIsString($row['next_due_at']);

        return $row['next_due_at'];
    }
    /**
 * A ROW THAT IS NOT DUE YET IS SKIPPED, NOT A REASON TO STOP.
 *
 * {@see testAScheduleThatIsNotDueYetIsLeftAlone()} has one row in the table, where
 * "skip it" and "stop here" are the same answer. A real restore has the whole
 * schedules table, and `listAll()` walks it in `kind`-then-name order. So a single
 * future-dated row whose name sorts early would leave every overdue row behind it
 * exactly as the restore wrote it. That is the firing storm this class exists to
 * prevent, hidden behind a success message that names the schedules it did move.
 *
 * The names are chosen for that ordering rather than for flavor: "Archive Sweep"
 * has to be READ before "Back Up Database" for the difference to exist at all.
 *
 * Kills `ScheduleRealigner.php:97:Continue_`.
 */
    public function testAFutureDatedScheduleDoesNotStopTheRestFromBeingRealigned(): void
    {
        $this->insertSchedule('Archive Sweep', 'archive-sweep', gmdate('Y-m-d H:i:s', time() + 86400), 1, '02:00');
        $this->insertSchedule('Back Up Database', 'database-backup', '2026-08-10 01:00:00', 3, '01:00');

        $realigned = $this->realigner()->realignOverdue();

        self::assertTrue($realigned->isSuccess());
        self::assertSame(['Back Up Database'], $realigned->getValue(), 'the overdue row behind the future one');
    }

    /**
 * The summary line is written when something moved and NOT when nothing did. A
 * restore of an up-to-date backup realigns nothing, and "Realigned 0 overdue
 * schedule(s)" in the log at INFO reads as a restore that rewrote the user's
 * cadences.
 *
 * Kills `ScheduleRealigner.php:114:NotIdentical`.
 */
    public function testTheSummaryIsLoggedOnlyWhenSomethingActuallyMoved(): void
    {
        $this->insertSchedule('Archive Sweep', 'archive-sweep', gmdate('Y-m-d H:i:s', time() + 86400), 1, '02:00');

        $quiet = $this->createMock(LoggerInterface::class);
        $quiet->expects(self::never())->method('info');
        $quiet->expects(self::never())->method('verbose');
        self::assertSame([], $this->realigner($quiet)->realignOverdue()->getValue());

        $this->insertSchedule('Back Up Database', 'database-backup', '2026-08-10 01:00:00', 3, '01:00');

        $loud = $this->createMock(LoggerInterface::class);
        $loud->expects(self::once())->method('verbose')->with('Realigned 1 overdue schedule(s) so the restore does not set off the work they missed: Back Up Database.');
        self::assertSame(['Back Up Database'], $this->realigner($loud)->realignOverdue()->getValue());
    }

}
