<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R72PlexProviderLeftOut;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** The step adds the count to a request table made before it, keeps its rows at nothing left out, and runs twice. */
final class R72PlexProviderLeftOutTest extends TestCase
{
    public function testTheStepAddsTheCountOnceAndKeepsTheRows(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($main->exec('CREATE TABLE runtime.mediaserver_provider_requests (id INTEGER PRIMARY KEY AUTOINCREMENT, asked_at INTEGER NOT NULL, server_id TEXT NOT NULL,
            server TEXT NOT NULL, kind TEXT NOT NULL, title_id INTEGER, season INTEGER, episode INTEGER, asked_name TEXT, outcome TEXT NOT NULL, items INTEGER NOT NULL DEFAULT 0)'));
        self::assertTrue($main->exec("INSERT INTO runtime.mediaserver_provider_requests (asked_at, server_id, server, kind, outcome) VALUES (1, 'a', 'Attic', 'item', 'answered')"));
        $step = new R72PlexProviderLeftOut();
        self::assertSame(72, $step->targetVersion());

        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        self::assertSame(0, $main->querySingle('SELECT left_out_own_key FROM runtime.mediaserver_provider_requests'));
        self::assertSame(1, $main->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_provider_requests'));
        $main->close();
    }

    /** A runtime.db at version 68 without the table, as a copy of a large install was, gets the table with the count. */
    public function testTheStepMakesTheTableWhereItIsMissing(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));

        $applied = (new R72PlexProviderLeftOut())->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class));

        self::assertTrue($applied->isSuccess(), $applied->getMessage());
        self::assertTrue((new RuntimeDdlOperations())->columnExists($main, 'mediaserver_provider_requests', 'left_out_own_key'));
        $main->close();
    }
}
