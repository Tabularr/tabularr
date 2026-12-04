<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R25Tasks;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** Adds the task catalog to the runtime database once and keeps its rows on a second run. */
final class R25TasksTest extends TestCase
{
    public function testCreatesTheTableOnceAndKeepsItsRows(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $step = new R25Tasks();
        $logger = self::createStub(LoggerInterface::class);

        self::assertSame(25, $step->targetVersion());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertTrue($main->exec("INSERT INTO runtime.tasks VALUES ('48523bc2', 'remux', 'Remux', 'convert')"));
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess(), 'A second run is a no-op.');

        foreach (['task_key', 'handle', 'label', 'category'] as $column) {
            self::assertTrue((new RuntimeDdlOperations())->columnExists($main, 'tasks', $column), $column);
        }
        self::assertSame('Remux', $main->querySingle("SELECT label FROM runtime.tasks WHERE task_key = '48523bc2'"));
        self::assertTrue($main->exec("INSERT OR IGNORE INTO runtime.tasks VALUES ('48523bc2', 'other', 'Other', 'convert')"));
        self::assertSame(1, $main->querySingle('SELECT COUNT(*) FROM runtime.tasks'), 'The key is the primary key.');
    }
}
