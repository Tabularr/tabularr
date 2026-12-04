<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R51RecentChangeCursors;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** The cursor table is created once, and a second run keeps the rows it holds. */
final class R51RecentChangeCursorsTest extends TestCase
{
    public function testCreatesTheCursorTableAndKeepsItsRowsOnASecondRun(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $step = new R51RecentChangeCursors();
        $logger = self::createStub(LoggerInterface::class);

        self::assertSame(51, $step->targetVersion());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertTrue($main->exec("INSERT INTO runtime.recent_change_cursors (connection_key, since, read_at) VALUES ('sonarr_main', 1795245518, '2026-11-21 07:18:38')"));
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());

        self::assertSame("sonarr_main:1795245518:[]:{}", $main->querySingle("SELECT connection_key || ':' || since || ':' || seen_json || ':' || state_json FROM runtime.recent_change_cursors"));
        $main->close();
    }
}
