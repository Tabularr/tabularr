<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R58TriggerRefusalRuns;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** The refusal table gains its counted run, keeps its rows, and a second run changes nothing. */
final class R58TriggerRefusalRunsTest extends TestCase
{
    private const string OLD_TABLE = 'CREATE TABLE "runtime"."%s" (trigger_id INTEGER PRIMARY KEY, refused_at TEXT NOT NULL, reason TEXT NOT NULL)';

    private SqliteConnection $main;

    protected function setUp(): void
    {
        $this->main = new SqliteConnection(':memory:');
        self::assertTrue($this->main->exec("ATTACH DATABASE ':memory:' AS runtime"));
    }

    protected function tearDown(): void
    {
        $this->main->close();
    }

    private function apply(): void
    {
        self::assertTrue((new R58TriggerRefusalRuns())->apply($this->main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
    }

    private function rows(): mixed
    {
        return $this->main->querySingle("SELECT group_concat(trigger_id || ':' || refused_at || ':' || reason || ':' || counted, '|') FROM runtime.trigger_refusals");
    }

    public function testTheRefusalsAreKeptAndCountNothingYet(): void
    {
        self::assertSame(58, (new R58TriggerRefusalRuns())->targetVersion());
        $this->main->exec(sprintf(self::OLD_TABLE, 'trigger_refusals'));
        $this->main->exec("INSERT INTO runtime.trigger_refusals VALUES (5, '2026-11-20 17:20:02', 'No token.')");

        $this->apply();
        $this->apply();

        self::assertSame('5:2026-11-20 17:20:02:No token.:0', $this->rows());
        self::assertSame(1, $this->main->querySingle("SELECT COUNT(*) FROM runtime.sqlite_master WHERE type = 'table'"));
        // A trigger that only accepted calls has a row with no refusal in it.
        self::assertTrue($this->main->exec("INSERT INTO runtime.trigger_refusals (trigger_id, accepted_address) VALUES (6, '203.0.113.9')"));
    }

    /** A step that stopped after it set the old table aside carries its rows over on the next boot. */
    public function testAStepThatStoppedPartwayIsFinished(): void
    {
        $this->main->exec(sprintf(self::OLD_TABLE, 'trigger_refusals_r57'));
        $this->main->exec("INSERT INTO runtime.trigger_refusals_r57 VALUES (5, '2026-11-20 17:20:02', 'No token.')");

        $this->apply();

        self::assertSame('5:2026-11-20 17:20:02:No token.:0', $this->rows());
        self::assertSame(1, $this->main->querySingle("SELECT COUNT(*) FROM runtime.sqlite_master WHERE type = 'table'"));
    }

    public function testADatabaseWithoutTheTableGetsIt(): void
    {
        $this->apply();

        self::assertSame(0, $this->main->querySingle('SELECT COUNT(*) FROM runtime.trigger_refusals'));
    }
}
