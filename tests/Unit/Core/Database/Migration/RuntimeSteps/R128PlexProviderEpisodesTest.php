<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSchemaMigrator;
use App\Core\Database\Migration\RuntimeSteps\R128PlexProviderEpisodes;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** The step adds every episode of a request to a request table made before it, keeps its rows with none, and runs twice. */
final class R128PlexProviderEpisodesTest extends TestCase
{
    public function testTheStepAddsTheColumnOnceAndKeepsTheRows(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($main->exec('CREATE TABLE runtime.mediaserver_provider_requests (id INTEGER PRIMARY KEY AUTOINCREMENT, asked_at INTEGER NOT NULL, server_id TEXT NOT NULL,
            server TEXT NOT NULL, kind TEXT NOT NULL, title_id INTEGER, season INTEGER, episode INTEGER, asked_name TEXT, outcome TEXT NOT NULL, items INTEGER NOT NULL DEFAULT 0,
            connection_key TEXT NOT NULL DEFAULT \'\', left_out_own_key INTEGER NOT NULL DEFAULT 0, asked_id TEXT)'));
        self::assertTrue($main->exec("INSERT INTO runtime.mediaserver_provider_requests (asked_at, server_id, server, kind, outcome) VALUES (1, 'a', 'Attic', 'item', 'answered')"));
        $step = new R128PlexProviderEpisodes();
        self::assertSame(128, $step->targetVersion());
        self::assertGreaterThanOrEqual(128, RuntimeSchemaMigrator::SCHEMA_VERSION, 'The migrator runs the step.');

        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        self::assertNull($main->querySingle('SELECT episodes_json FROM runtime.mediaserver_provider_requests'));
        self::assertSame(1, $main->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_provider_requests'));
        $main->close();
    }

    /** A runtime.db without the table gets the table with the column. */
    public function testTheStepMakesTheTableWhereItIsMissing(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));

        $applied = (new R128PlexProviderEpisodes())->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class));

        self::assertTrue($applied->isSuccess(), $applied->getMessage());
        self::assertTrue((new RuntimeDdlOperations())->columnExists($main, 'mediaserver_provider_requests', 'episodes_json'));
        $main->close();
    }
}
