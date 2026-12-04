<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V108ScheduleIntervalMode;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** Verifies migration preserves the user's cadence and enabled state. */
final class V108ScheduleIntervalModeTest extends TestCase
{
    public function testMigrationChangesOnlyEligibleModes(): void
    {
        $db = new SqliteConnection(':memory:');
        $db->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY, schedule_id INTEGER)');
        $db->exec("CREATE TABLE schedules (id INTEGER PRIMARY KEY, kind TEXT, system_key TEXT, interval_value INTEGER, anchor_time TEXT, enabled INTEGER, next_due_at TEXT)");
        $db->exec("INSERT INTO schedules VALUES
            (1, 'system', 'scan-and-update', 2, '03:00', 0, '2026-10-01 10:00:00'),
            (2, 'system', 'deep-scan-and-update', 14, '05:00', 1, '2026-10-02 12:00:00'),
            (3, 'system', 'library-scan', 1, '02:00', 1, '2026-10-01 09:00:00')");
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $logger = self::createStub(LoggerInterface::class);
        $step = new V108ScheduleIntervalMode();
        self::assertTrue($step->apply($db, new SchemaDdlOperations($main, $logger), $logger)->isSuccess());
        self::assertSame('automatic', $db->querySingle('SELECT interval_mode FROM schedules WHERE id = 1'));
        self::assertSame('automatic', $db->querySingle('SELECT interval_mode FROM schedules WHERE id = 2'));
        self::assertSame('fixed', $db->querySingle('SELECT interval_mode FROM schedules WHERE id = 3'));
        self::assertSame(2, $db->querySingle('SELECT interval_value FROM schedules WHERE id = 1'));
        self::assertSame(0, $db->querySingle('SELECT enabled FROM schedules WHERE id = 1'));
        self::assertSame('03:00', $db->querySingle('SELECT anchor_time FROM schedules WHERE id = 1'));
        self::assertSame('2026-10-01 10:00:00', $db->querySingle('SELECT next_due_at FROM schedules WHERE id = 1'));
        self::assertSame(1, $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'idx_jobs_schedule'"));
        $db->close();
    }
}
