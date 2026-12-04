<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R94SharedTitleSets;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** The step creates the tables of the Posters view sets stored for every worker, empty, and a second run keeps their rows. */
final class R94SharedTitleSetsTest extends TestCase
{
    public function testTheStepCreatesTheTablesOnce(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $step = new R94SharedTitleSets();
        self::assertSame(94, $step->targetVersion());

        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
        self::assertSame(0, $main->querySingle('SELECT COUNT(*) FROM runtime.cache_title_sets'), 'the sets start empty');
        self::assertSame(0, $main->querySingle('SELECT COUNT(*) FROM runtime.cache_title_set_positions'), 'the positions start empty');
        self::assertTrue($main->exec("INSERT INTO runtime.cache_title_sets (set_key, titles, matches, untitled, albums_only, filled_at) VALUES ('k', 1, 2, 0, 0, 1000)"));
        self::assertTrue($main->exec('INSERT INTO runtime.cache_title_set_positions (set_id, position, title_id, matches) VALUES (1, 1, 7, 2)'));
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        self::assertSame(1, $main->querySingle('SELECT COUNT(*) FROM runtime.cache_title_set_positions'), 'a second run keeps the rows');
        $main->close();
    }
}
