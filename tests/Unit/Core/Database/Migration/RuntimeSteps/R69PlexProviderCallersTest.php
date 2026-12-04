<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R69PlexProviderCallers;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * The step adds the caller column to a request table made at step 67, where every kept row becomes
 * another caller's, and makes the table with the column where a runtime.db at 68 has none.
 */
final class R69PlexProviderCallersTest extends TestCase
{
    public function testAKeptRequestBecomesAnotherCallersAndASecondRunChangesNothing(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($main->exec('CREATE TABLE runtime.mediaserver_provider_requests (id INTEGER PRIMARY KEY AUTOINCREMENT, asked_at INTEGER NOT NULL, server_id TEXT NOT NULL, server TEXT NOT NULL, kind TEXT NOT NULL, title_id INTEGER, season INTEGER, episode INTEGER, asked_name TEXT, outcome TEXT NOT NULL, items INTEGER NOT NULL DEFAULT 0)'));
        self::assertTrue($main->exec("INSERT INTO runtime.mediaserver_provider_requests (asked_at, server_id, server, kind, outcome) VALUES (1, 'a', 'Attic', 'item', 'answered')"));
        $step = new R69PlexProviderCallers();
        self::assertSame(69, $step->targetVersion());

        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        self::assertSame('', $main->querySingle('SELECT connection_key FROM runtime.mediaserver_provider_requests'));
        self::assertSame(1, $main->querySingle("SELECT COUNT(*) FROM runtime.sqlite_master WHERE name = 'idx_mediaserver_provider_requests_connection'"));
        $main->close();
    }

    public function testARuntimeDatabaseWithoutTheTableGetsItWithTheColumn(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));

        self::assertTrue((new R69PlexProviderCallers())->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        self::assertTrue($main->exec("INSERT INTO runtime.mediaserver_provider_requests (asked_at, server_id, server, kind, outcome, connection_key) VALUES (1, 'a', 'Attic', 'item', 'answered', 'lab-plex')"));
        $main->close();
    }
}
