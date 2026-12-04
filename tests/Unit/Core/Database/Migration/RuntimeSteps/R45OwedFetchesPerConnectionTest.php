<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R45OwedFetchesPerConnection;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\TestCase;

/** The step copies each owed title to every provider connection, and a second run changes nothing. */
final class R45OwedFetchesPerConnectionTest extends TestCase
{
    public function testEachOwedTitleIsOwedByEveryLiveProviderConnection(): void
    {
        $main = $this->runtimeAt44();
        self::assertTrue($main->exec("CREATE TABLE connections (id INTEGER PRIMARY KEY, type TEXT NOT NULL, deleted_at TEXT)"));
        self::assertTrue($main->exec("INSERT INTO connections (id, type, deleted_at) VALUES (1, 'sonarr', NULL), (3, 'themoviedb', NULL), (4, 'thetvdb', NULL), (5, 'themoviedb', '2026-11-01 00:00:00')"));
        $step = new R45OwedFetchesPerConnection();
        $logger = self::createStub(LoggerInterface::class);

        self::assertSame(45, $step->targetVersion());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());

        self::assertSame([[3, 7], [3, 9], [4, 7], [4, 9]], $this->owed($main));
        self::assertSame(0, (int) $main->querySingle("SELECT COUNT(*) FROM runtime.sqlite_master WHERE name = 'metadataprovider_owed_fetches_r45'"));
        $main->close();
    }

    public function testAMainDatabaseWithNoConnectionsTableKeysTheEmptyTable(): void
    {
        $main = $this->runtimeAt44();

        self::assertTrue((new R45OwedFetchesPerConnection())->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        self::assertTrue((new RuntimeDdlOperations())->columnExists($main, 'metadataprovider_owed_fetches', 'connection_id'));
        self::assertSame([], $this->owed($main));
        $main->close();
    }

    private function runtimeAt44(): SqliteConnection
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($main->exec('CREATE TABLE runtime.metadataprovider_owed_fetches (media_title_id INTEGER PRIMARY KEY, owed_at TEXT NOT NULL) WITHOUT ROWID'));
        self::assertTrue($main->exec("INSERT INTO runtime.metadataprovider_owed_fetches (media_title_id, owed_at) VALUES (7, '2026-11-13 12:00:00'), (9, '2026-11-13 12:00:01')"));

        return $main;
    }

    /** @return list<array{int, int}> */
    private function owed(SqliteConnection $main): array
    {
        $result = $main->query('SELECT connection_id, media_title_id FROM runtime.metadataprovider_owed_fetches ORDER BY connection_id, media_title_id');
        self::assertNotFalse($result);
        $rows = [];
        while ($row = $result->fetchArray(SQLITE3_NUM)) {
            $rows[] = [RowCast::int($row[0] ?? null), RowCast::int($row[1] ?? null)];
        }
        $result->finalize();

        return $rows;
    }
}
