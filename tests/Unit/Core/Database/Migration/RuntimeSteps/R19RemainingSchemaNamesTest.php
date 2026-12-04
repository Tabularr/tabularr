<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R19RemainingSchemaNames;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\TestCase;

/** Renames the event kind and the connection health table, and keeps every row. */
final class R19RemainingSchemaNamesTest extends TestCase
{
    private const string LEDGER_COLUMNS = 'connection_config_key TEXT PRIMARY KEY, fingerprint TEXT NOT NULL,
        status TEXT NOT NULL, consecutive_failures INTEGER NOT NULL DEFAULT 0, last_checked_at TEXT NOT NULL,
        state_changed_at TEXT';

    public function testRenamesTheEventKindAndTheLedger(): void
    {
        $main = $this->runtimeAtEighteen();

        $this->applyTwice($main);

        self::assertSame('task.failed', $main->querySingle('SELECT kind FROM runtime.events'));
        self::assertSame(
            ['idx_events_kind', 'idx_events_match'],
            $this->indexes($main, 'events'),
        );
        self::assertStringContainsString('kind', RowCast::string($main->querySingle(
            "SELECT sql FROM runtime.sqlite_master WHERE name = 'idx_events_match'",
        )));
        self::assertSame('available', $main->querySingle(
            "SELECT status FROM runtime.connection_health_states WHERE connection_config_key = 'sonarr_main'",
        ));
        self::assertSame(0, (int) $main->querySingle("SELECT COUNT(*) FROM runtime.sqlite_master WHERE name = 'connection_health'"));
    }

    /**
     * R16's RuntimeSchema sweep creates the new ledger empty on a walk from the floor, so the
     * old rows move into it and the old table goes.
     */
    public function testMovesTheLedgerRowsWhenTheNewTableAlreadyExists(): void
    {
        $main = $this->runtimeAtEighteen();
        self::assertTrue($main->exec('CREATE TABLE runtime.connection_health_states (' . self::LEDGER_COLUMNS . ')'));

        $this->applyTwice($main);

        self::assertSame(1, (int) $main->querySingle('SELECT COUNT(*) FROM runtime.connection_health_states'));
        self::assertSame(0, (int) $main->querySingle("SELECT COUNT(*) FROM runtime.sqlite_master WHERE name = 'connection_health'"));
    }

    /**
     * `DROP INDEX` deletes the retired index's statistics and a table rename leaves its rows
     * under the old name, so the step writes both under the new names.
     */
    public function testCarriesTheStatisticsUnderTheNewNames(): void
    {
        $main = $this->runtimeAtEighteen();
        self::assertTrue($main->exec('ANALYZE runtime'));
        $before = $this->statistics($main);
        self::assertArrayHasKey('events/idx_events_type', $before);
        self::assertArrayHasKey('connection_health/sqlite_autoindex_connection_health_1', $before);

        $this->applyTwice($main);

        self::assertSame(
            [
                'connection_health_states/sqlite_autoindex_connection_health_states_1' => $before['connection_health/sqlite_autoindex_connection_health_1'],
                'events/idx_events_kind'  => $before['events/idx_events_type'],
                'events/idx_events_match' => $before['events/idx_events_match'],
            ],
            $this->statistics($main),
        );
    }

    /** The moved ledger leaves no statistics under the dropped table's name. */
    public function testMovingTheLedgerLeavesNoStatisticsUnderTheOldName(): void
    {
        $main = $this->runtimeAtEighteen();
        self::assertTrue($main->exec('ANALYZE runtime'));
        self::assertTrue($main->exec('CREATE TABLE runtime.connection_health_states (' . self::LEDGER_COLUMNS . ')'));

        $this->applyTwice($main);

        self::assertSame(['events/idx_events_kind', 'events/idx_events_match'], array_keys($this->statistics($main)));
    }

    private function runtimeAtEighteen(): SqliteConnection
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($main->exec(<<<'SQL'
            CREATE TABLE runtime.events (id INTEGER PRIMARY KEY AUTOINCREMENT, last_at TEXT NOT NULL,
                type TEXT NOT NULL, match_key TEXT NOT NULL);
            CREATE INDEX runtime.idx_events_type ON events(type, id);
            CREATE INDEX runtime.idx_events_match ON events(type, match_key, last_at);
            INSERT INTO runtime.events (last_at, type, match_key) VALUES ('2026-09-26 10:00:00', 'task.failed', 'k');
            SQL));
        self::assertTrue($main->exec('CREATE TABLE runtime.connection_health (' . self::LEDGER_COLUMNS . ')'));
        self::assertTrue($main->exec("INSERT INTO runtime.connection_health (connection_config_key, fingerprint, status, last_checked_at)
            VALUES ('sonarr_main', 'f', 'available', '2026-09-26 10:00:00')"));

        return $main;
    }

    private function applyTwice(SqliteConnection $main): void
    {
        $step = new R19RemainingSchemaNames();
        $logger = self::createStub(LoggerInterface::class);

        self::assertSame(19, $step->targetVersion());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess(), 'A second run is a no-op.');
    }

    /** @return array<string, string> `table/index` to its stat, in key order */
    private function statistics(SqliteConnection $main): array
    {
        $result = $main->query('SELECT tbl, idx, stat FROM runtime.sqlite_stat1');
        self::assertNotFalse($result);
        $rows = [];
        while ($row = $result->fetchArray(SQLITE3_NUM)) {
            $rows[RowCast::string($row[0]) . '/' . RowCast::string($row[1])] = RowCast::string($row[2]);
        }
        $result->finalize();
        ksort($rows);

        return $rows;
    }

    /** @return list<string> */
    private function indexes(SqliteConnection $main, string $table): array
    {
        $result = $main->query("SELECT name FROM runtime.sqlite_master WHERE type = 'index' AND tbl_name = '" . $table . "' ORDER BY name");
        self::assertNotFalse($result);
        $names = [];
        while ($row = $result->fetchArray(SQLITE3_NUM)) {
            $names[] = RowCast::string($row[0]);
        }
        $result->finalize();

        return $names;
    }
}
