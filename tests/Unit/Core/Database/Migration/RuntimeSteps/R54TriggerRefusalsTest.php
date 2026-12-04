<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R54TriggerRefusals;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** The refusal table is created once, and a second run keeps the rows it holds. */
final class R54TriggerRefusalsTest extends TestCase
{
    public function testCreatesTheRefusalTableAndKeepsItsRowsOnASecondRun(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $step = new R54TriggerRefusals();
        $logger = self::createStub(LoggerInterface::class);

        self::assertSame(54, $step->targetVersion());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertTrue($main->exec("INSERT INTO runtime.trigger_refusals (trigger_id, refused_at, reason) VALUES (5, '2026-11-20 17:20:02', 'No token.')"));
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());

        self::assertSame('5:2026-11-20 17:20:02:No token.', $main->querySingle("SELECT trigger_id || ':' || refused_at || ':' || reason FROM runtime.trigger_refusals"));
        $main->close();
    }
}
