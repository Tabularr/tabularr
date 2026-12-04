<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R55ScanWatchIntakeReads;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** The read time table is created once, and a second run keeps the rows it holds. */
final class R55ScanWatchIntakeReadsTest extends TestCase
{
    public function testCreatesTheReadTimeTableAndKeepsItsRowsOnASecondRun(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $step = new R55ScanWatchIntakeReads();
        $logger = self::createStub(LoggerInterface::class);

        self::assertSame(55, $step->targetVersion());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertTrue($main->exec("INSERT INTO runtime.scan_watch_intake_reads (job_id, read_at) VALUES (7, '2026-11-22 10:00:00')"));
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());

        self::assertSame('7:2026-11-22 10:00:00', $main->querySingle("SELECT job_id || ':' || read_at FROM runtime.scan_watch_intake_reads"));
        $main->close();
    }
}
