<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R118SameShowChecks;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * The step creates the table of what a sync found of each new GUID a media server gave a series, it
 * starts empty, a second run keeps what it holds, and it keeps one row per item and connection.
 */
final class R118SameShowChecksTest extends TestCase
{
    public function testTheStepCreatesTheTableOnce(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $step = new R118SameShowChecks();
        self::assertSame(118, $step->targetVersion());

        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
        self::assertSame(0, $main->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_same_show_checks'), 'the table starts empty');
        $row = "INSERT INTO runtime.mediaserver_same_show_checks (connection_id, remote_id, guid, ids, answer, checked_at) VALUES (2, '900', 'plex://show/1', 'tmdb:4545', 'another', '2026-12-13 15:00:00')";
        self::assertTrue($main->exec($row));
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        self::assertSame(1, $main->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_same_show_checks'), 'a second run keeps the rows');
        self::assertFalse(@$main->exec($row), 'one row per item and connection');
        $main->close();
    }
}
