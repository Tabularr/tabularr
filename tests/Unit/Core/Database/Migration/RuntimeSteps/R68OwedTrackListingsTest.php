<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R68OwedTrackListings;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** The step makes the empty table of owed listings, and a second run keeps what the first one's table holds. */
final class R68OwedTrackListingsTest extends TestCase
{
    public function testTheStepCreatesTheTableOnceAndKeepsItsRows(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $step = new R68OwedTrackListings();
        self::assertSame(68, $step->targetVersion());

        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
        self::assertSame(0, $main->querySingle('SELECT COUNT(*) FROM runtime.media_file_owed_track_listings'));
        self::assertTrue($main->exec("INSERT INTO runtime.media_file_owed_track_listings VALUES (7, '2026-11-29 10:00:00')"));
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        self::assertSame(1, $main->querySingle('SELECT COUNT(*) FROM runtime.media_file_owed_track_listings'));
        $main->close();
    }
}
