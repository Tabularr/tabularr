<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R93ScanOwedHandovers;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** The step creates the table of the hand-overs a scan owes, empty, and a second run keeps its rows. */
final class R93ScanOwedHandoversTest extends TestCase
{
    public function testTheStepCreatesTheTableOnce(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $step = new R93ScanOwedHandovers();
        self::assertSame(93, $step->targetVersion());

        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
        self::assertSame(0, $main->querySingle('SELECT COUNT(*) FROM runtime.scan_owed_handovers'), 'the table starts empty');
        self::assertTrue($main->exec("INSERT INTO runtime.scan_owed_handovers (from_item_id, to_item_id, scan_started_at, files) VALUES (1, 2, '2026-12-04 10:00:00', 3)"));
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        self::assertSame(1, $main->querySingle('SELECT COUNT(*) FROM runtime.scan_owed_handovers'), 'a second run keeps the rows');
        $main->close();
    }
}
