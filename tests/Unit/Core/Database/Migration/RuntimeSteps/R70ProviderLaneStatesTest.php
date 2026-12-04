<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R70ProviderLaneStates;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** The step makes the empty lane state table, and a second run keeps what the first one's table holds. */
final class R70ProviderLaneStatesTest extends TestCase
{
    public function testTheStepCreatesTheTableOnceAndKeepsItsRows(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $step = new R70ProviderLaneStates();
        self::assertSame(70, $step->targetVersion());

        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
        self::assertSame(0, $main->querySingle('SELECT COUNT(*) FROM runtime.scan_provider_lane_states'));
        self::assertTrue($main->exec("INSERT INTO runtime.scan_provider_lane_states (run_key, lane, state_json, saved_at) VALUES ('run', 'tmdb', '{}', '2026-11-29 00:00:00')"));
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        self::assertSame(1, $main->querySingle('SELECT COUNT(*) FROM runtime.scan_provider_lane_states'));
        $main->close();
    }
}
