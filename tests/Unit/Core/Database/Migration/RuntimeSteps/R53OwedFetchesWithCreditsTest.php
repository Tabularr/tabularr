<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R53OwedFetchesWithCredits;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * An owed fetch gains its credits flag, and every row already owed starts without it.
 */
final class R53OwedFetchesWithCreditsTest extends TestCase
{
    public function testKeepsTheOwedRowsAndAsksNoCreditsOfThem(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($main->exec('CREATE TABLE runtime.metadataprovider_owed_fetches (
            connection_id INTEGER NOT NULL, media_title_id INTEGER NOT NULL, owed_at TEXT NOT NULL,
            failures INTEGER NOT NULL DEFAULT 0, next_try_at TEXT,
            PRIMARY KEY (connection_id, media_title_id)) WITHOUT ROWID'));
        self::assertTrue($main->exec("INSERT INTO runtime.metadataprovider_owed_fetches (connection_id, media_title_id, owed_at, failures) VALUES (3, 9, '2026-11-15 00:00:00', 2)"));
        $step = new R53OwedFetchesWithCredits();
        $logger = self::createStub(LoggerInterface::class);

        self::assertSame(53, $step->targetVersion());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess(), 'A second run changes nothing.');

        self::assertSame('3:9:2:0', $main->querySingle("SELECT connection_id || ':' || media_title_id || ':' || failures || ':' || credits FROM runtime.metadataprovider_owed_fetches"));
        $main->close();
    }

    public function testLeavesARuntimeWithoutTheTableAlone(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));

        self::assertTrue((new R53OwedFetchesWithCredits())->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        self::assertSame(0, (int) $main->querySingle("SELECT COUNT(*) FROM runtime.sqlite_master WHERE name = 'metadataprovider_owed_fetches'"));
        $main->close();
    }
}
