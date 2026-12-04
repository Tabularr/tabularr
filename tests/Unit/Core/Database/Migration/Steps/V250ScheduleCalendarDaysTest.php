<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V250ScheduleCalendarDays;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * The step moves the seeded schedules a person never changed to their new days and leaves every
 * other schedule as it runs today.
 */
final class V250ScheduleCalendarDaysTest extends TestCase
{
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        // The v247 shape of the table, without the two columns the step adds.
        $this->db->exec(
            "CREATE TABLE schedules (
                id INTEGER PRIMARY KEY AUTOINCREMENT, schedule_name TEXT NOT NULL, kind TEXT NOT NULL DEFAULT 'user',
                system_key TEXT UNIQUE, task_key TEXT NOT NULL, interval_value INTEGER NOT NULL DEFAULT 1,
                interval_unit TEXT NOT NULL DEFAULT 'days', anchor_time TEXT, enabled INTEGER NOT NULL DEFAULT 1,
                next_due_at TEXT NOT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                interval_mode TEXT NOT NULL DEFAULT 'fixed' CHECK (interval_mode IN ('fixed', 'automatic'))
            )",
        );
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTheSeededCadencesMoveToTheirNewDays(): void
    {
        $this->insert('database-optimize', 7, '07:00', 'fixed', 0);
        $this->insert('scan-and-update', 9, '03:00', 'automatic');
        $this->insert('deep-scan-and-update', 30, '05:00', 'fixed');
        $this->insert('database-backup', 3, '01:00', 'fixed');

        $this->apply();

        self::assertSame(
            [
                ['database-optimize', 'weeks', 1, '1', null, '00:30', 'fixed', '', 0],
                ['scan-and-update', 'weeks', 1, '1', null, '03:00', 'fixed', '', 1],
                ['deep-scan-and-update', 'months', 1, '1', null, '05:00', 'fixed', '', 1],
                ['database-backup', 'days', 3, null, '2026-01-01', '01:00', 'fixed', '', 1],
            ],
            $this->rows(),
            'The pause is kept, and each due time is left for the seeder to work out from now.',
        );
    }

    public function testAnOlderFixedScanCadenceMovesToo(): void
    {
        $this->insert('scan-and-update', 7, '03:00', 'fixed');
        $this->insert('deep-scan-and-update', 14, '05:00', 'automatic');

        $this->apply();

        self::assertSame('weeks', $this->db->querySingle("SELECT interval_unit FROM schedules WHERE system_key = 'scan-and-update'"));
        self::assertSame('months', $this->db->querySingle("SELECT interval_unit FROM schedules WHERE system_key = 'deep-scan-and-update'"));
    }

    public function testASchedulePersonChangedKeepsItsCadenceAndDueTime(): void
    {
        $this->insert('database-optimize', 7, '04:00', 'fixed');
        $this->insert('scan-and-update', 5, '03:00', 'fixed');
        $this->insert('deep-scan-and-update', 30, '06:00', 'automatic');
        $this->insert('database-backup', 1, '01:00', 'fixed');
        $this->db->exec("INSERT INTO schedules (schedule_name, kind, task_key, interval_value, interval_unit, anchor_time, next_due_at)
            VALUES ('Weekly Edit', 'user', 'edit-tracks', 7, 'days', '07:00', '2026-11-26 07:00:00')");

        $this->apply();

        foreach ($this->rows() as [$key, $unit, , $runDays, $startDate, , , $due]) {
            self::assertSame('days', $unit, $key);
            self::assertNull($runDays, $key);
            self::assertNull($startDate, $key . ': the seeder gives it the date of its next run.');
            self::assertSame('2026-11-26 07:00:00', $due, $key);
        }
    }

    public function testASecondRunChangesNothing(): void
    {
        $this->insert('database-optimize', 7, '07:00', 'fixed');
        $this->apply();
        $this->db->exec("UPDATE schedules SET next_due_at = '2026-11-30 00:30:00'");

        $this->apply();

        self::assertSame('2026-11-30 00:30:00', $this->db->querySingle('SELECT next_due_at FROM schedules'));
    }

    private function insert(string $key, int $value, string $time, string $mode, int $enabled = 1): void
    {
        $this->db->exec(sprintf(
            "INSERT INTO schedules (schedule_name, kind, system_key, task_key, interval_value, interval_unit, anchor_time, interval_mode, enabled, next_due_at)
             VALUES ('%s', 'system', '%s', 'task', %d, 'days', '%s', '%s', %d, '2026-11-26 07:00:00')",
            $key,
            $key,
            $value,
            $time,
            $mode,
            $enabled,
        ));
    }

    private function apply(): void
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        $applied = new V250ScheduleCalendarDays()->apply($this->db, new SchemaDdlOperations($main, $logger), $logger);
        self::assertTrue($applied->isSuccess(), $applied->getMessage());
    }

    /**
     * Each row's system key, with "user" for a user schedule, then its cadence columns.
     *
     * @return list<array{string, mixed, mixed, mixed, mixed, mixed, mixed, mixed, mixed}>
     */
    private function rows(): array
    {
        $rows = [];
        $result = $this->db->query("SELECT system_key, interval_unit, interval_value, run_days, start_date, anchor_time, interval_mode, next_due_at, enabled
            FROM schedules ORDER BY id");
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = [is_string($row[0] ?? null) ? $row[0] : 'user', $row[1] ?? null, $row[2] ?? null, $row[3] ?? null, $row[4] ?? null, $row[5] ?? null, $row[6] ?? null, $row[7] ?? null, $row[8] ?? null];
        }

        return $rows;
    }
}
