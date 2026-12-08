<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R106OrderFollowUps;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * The step creates the table of the series whose new episode order a media server did not show yet,
 * it starts empty, a second run keeps what it holds, and it keeps one row per series and connection.
 */
final class R106OrderFollowUpsTest extends TestCase
{
    public function testTheStepCreatesTheTableOnce(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $step = new R106OrderFollowUps();
        self::assertSame(106, $step->targetVersion());

        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
        self::assertSame(0, $main->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_order_follow_ups'), 'the table starts empty');
        $row = "INSERT INTO runtime.mediaserver_order_follow_ups (connection_id, media_title_id, server_id, guid, set_at, next_read_at, waiting_json) VALUES (2, 7, 'a', 'plex://show/1', '2026-12-08 15:00:00', '2026-12-08 15:01:00', '[]')";
        self::assertTrue($main->exec($row));
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        self::assertSame(1, $main->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_order_follow_ups'), 'a second run keeps the rows');
        $first = $main->querySingle('SELECT reads, outcome_rest, outcome_kind FROM runtime.mediaserver_order_follow_ups', true);
        self::assertIsArray($first);
        self::assertSame([0, '', ''], array_values($first), 'a row starts with no read and no outcome');
        self::assertFalse(@$main->exec($row), 'one row per series and connection');
        $main->close();
    }
}
