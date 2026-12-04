<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R57MediaManagerRescanHolds;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** The hold tables are created once, and a second run keeps the rows they hold. */
final class R57MediaManagerRescanHoldsTest extends TestCase
{
    public function testCreatesTheHoldTablesAndKeepsTheirRowsOnASecondRun(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $step = new R57MediaManagerRescanHolds();
        $logger = self::createStub(LoggerInterface::class);

        self::assertSame(57, $step->targetVersion());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertTrue($main->exec("INSERT INTO runtime.mediamanager_rescan_holds (title_path, asks, held_since) VALUES ('/m/film', 'both', '2026-11-22 10:00:00')"));
        self::assertTrue($main->exec("INSERT INTO runtime.mediamanager_rescan_hold_runs (title_path, asks, job_id, job_created_at, held_at) VALUES ('/m/film', 'both', 7, '2026-11-22 09:59:59', '2026-11-22 10:02:20')"));
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());

        self::assertSame('7:2026-11-22 10:00:00', $main->querySingle('SELECT r.job_id || \':\' || h.held_since FROM runtime.mediamanager_rescan_holds h JOIN runtime.mediamanager_rescan_hold_runs r USING (title_path, asks)'));
        $main->close();
    }
}
