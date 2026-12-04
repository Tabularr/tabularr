<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R63ScanJoins;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** The join table is created once, and a second run keeps the rows it holds. */
final class R63ScanJoinsTest extends TestCase
{
    public function testCreatesTheJoinTableAndKeepsItsRowsOnASecondRun(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $step = new R63ScanJoins();
        $logger = self::createStub(LoggerInterface::class);

        self::assertSame(63, $step->targetVersion());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertTrue($main->exec("INSERT INTO runtime.scan_joins (job_id, source, launches) VALUES (7, 'sonarr', 3)"));
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());

        self::assertSame('7:sonarr:3', $main->querySingle("SELECT job_id || ':' || source || ':' || launches FROM runtime.scan_joins"));
        $main->close();
    }
}
