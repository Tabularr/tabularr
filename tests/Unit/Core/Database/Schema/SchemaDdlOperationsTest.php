<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Schema;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Drives every {@see SchemaDdlOperations} primitive against a real SQLite connection in a temporary database file.
 *
 * These helpers are pure box-decides code: each one asks the SQLite engine about the current
 * schema (via `PRAGMA`/`sqlite_master`) and then `ALTER`/`CREATE`/`DROP`s only when needed. Their
 * correctness lives entirely in how the real engine answers those introspection queries, so a
 * mock would only replay our own assumptions. Several docblocks assert engine behaviors
 * ("confirmed by direct testing") that were, until now, pinned by nothing:
 *
 *  - `PRAGMA table_info` cannot see GENERATED columns, so the generated-column guard must use
 *    `table_xinfo` or it re-adds the column (duplicate-column error) on every boot after the first;
 *  - `CREATE INDEX IF NOT EXISTS` only checks the index *name*, never diffs the definition, so
 *    {@see SchemaDdlOperations::recreateIndexIfDefinitionChanged} must DROP+CREATE to upgrade one.
 *
 * The whole class is exercised only transitively through migrations today; this pins each method.
 */
final class SchemaDdlOperationsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private SqliteConnection $db;

    private SchemaDdlOperations $helper;

    private string $databasePath;

    protected function setUp(): void
    {
        $this->databasePath = $this->createTemporaryFile('schema-ddl', 'schema.db');
        $this->db = new SqliteConnection($this->databasePath);
        $this->helper = $this->helperWith(self::createStub(LoggerInterface::class));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** Bound seed values preserve SQL punctuation and repeat without replacing existing rows. */
    public function testSeedRowBindsValuesAndPreservesAnExistingSeed(): void
    {
        $this->db->exec('CREATE TABLE seeds (name TEXT PRIMARY KEY, value TEXT)');
        $sql = 'INSERT OR IGNORE INTO seeds (name, value) VALUES (:name, :value)';
        $this->helper->seedRow($sql, [':name' => "seed's name", ':value' => "'); DROP TABLE seeds; --"], 'test');
        $this->helper->seedRow($sql, [':name' => "seed's name", ':value' => 'replacement'], 'test');

        self::assertSame("'); DROP TABLE seeds; --", $this->db->querySingle('SELECT value FROM seeds'));
    }

    /** Existing covering indexes keep their statistics on a repeated call. */
    public function testCoveringIndexAnalyzesOnlyItsFirstCreation(): void
    {
        $this->db->exec('CREATE TABLE covered (a INTEGER, b INTEGER)');
        $this->db->exec('INSERT INTO covered VALUES (1, 2), (3, 4)');
        $this->helper->createCoveringIndexIfMissing('idx_covered', 'covered', 'a, b');
        self::assertSame('2 1 1', $this->db->querySingle("SELECT stat FROM sqlite_stat1 WHERE idx = 'idx_covered'"));

        $this->db->exec('INSERT INTO covered VALUES (5, 6)');
        $this->helper->createCoveringIndexIfMissing('idx_covered', 'covered', 'b, a');
        self::assertSame('2 1 1', $this->db->querySingle("SELECT stat FROM sqlite_stat1 WHERE idx = 'idx_covered'"));
    }

    private function helperWith(LoggerInterface $logger): SchemaDdlOperations
    {
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);

        return new SchemaDdlOperations($mainDatabase, $logger);
    }

    /** @return list<string> */
    private function columnsOf(string $table): array
    {
        $names = [];
        $result = $this->db->query("PRAGMA table_info({$table})");
        self::assertNotFalse($result);
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $names[] = RowCast::string($row['name'] ?? '');
        }
        $result->finalize();

        return $names;
    }

    private function indexSql(string $indexName): ?string
    {
        $sql = $this->db->querySingle(
            "SELECT sql FROM sqlite_master WHERE type = 'index' AND name = '{$indexName}'",
        );

        return is_string($sql) ? $sql : null;
    }

    private function tableExists(string $table): bool
    {
        return (int) $this->db->querySingle(
            "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = '{$table}'",
        ) > 0;
    }

    // columnExists

    public function testColumnExistsTrueForPresentFalseForAbsentAndMissingTable(): void
    {
        $this->db->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, name TEXT)');

        self::assertTrue($this->helper->columnExists('t', 'name'));
        self::assertFalse($this->helper->columnExists('t', 'nope'));
        // PRAGMA table_info returns an empty set (not an error) for a missing table.
        self::assertFalse($this->helper->columnExists('no_such_table', 'name'));
    }

    public function testHasColumnMirrorsColumnPresence(): void
    {
        $this->db->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, name TEXT)');

        self::assertTrue($this->helper->columnExists('t', 'name'));
        self::assertFalse($this->helper->columnExists('t', 'missing'));
        self::assertFalse($this->helper->columnExists('ghost', 'name'));
    }

    // columnIsNullable

    // addColumnIfMissing

    public function testAddColumnIfMissingAddsThenIsIdempotent(): void
    {
        $this->db->exec('CREATE TABLE t (id INTEGER PRIMARY KEY)');

        $this->helper->addColumnIfMissing('t', 'extra', 'TEXT');
        self::assertContains('extra', $this->columnsOf('t'));

        // Second call must NOT attempt a duplicate ALTER (which would error). A logger that
        // forbids error() proves the guard short-circuited instead of re-adding.
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');
        $this->helperWith($logger)->addColumnIfMissing('t', 'extra', 'TEXT');

        self::assertSame(1, array_count_values($this->columnsOf('t'))['extra']);
    }

    /** The add answers whether the column is there afterwards, and a refused add is kept for the runner. */
    public function testAddColumnIfMissingAnswersWhetherTheColumnIsThere(): void
    {
        $this->db->exec('CREATE TABLE t (id INTEGER PRIMARY KEY)');
        $this->db->exec('CREATE VIEW v AS SELECT id FROM t');

        self::assertTrue($this->helper->addColumnIfMissing('t', 'extra', 'TEXT'));
        self::assertTrue($this->helper->addColumnIfMissing('t', 'extra', 'TEXT'), 'A column already there is there.');
        self::assertSame([], $this->helper->takeFailures());

        self::assertFalse($this->helper->addColumnIfMissing('v', 'extra', 'TEXT'), 'SQLite adds no column to a view.');
        $failures = $this->helper->takeFailures();
        self::assertCount(1, $failures);
        self::assertStringContainsString('v.extra', $failures[0]);
        self::assertSame([], $this->helper->takeFailures(), 'Taking the failures empties the record.');
    }

    /** Every statement a helper runs and SQLite refuses is recorded, so no helper's failure passes unseen. */
    public function testEachHelperRecordsAStatementSqliteRefuses(): void
    {
        $this->db->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, a TEXT)');
        $this->db->exec('CREATE VIEW v AS SELECT id, a FROM t');

        $this->helper->addGeneratedColumnIfMissing('v', 'g', 'INTEGER GENERATED ALWAYS AS (id + 1) VIRTUAL');
        $this->helper->createCoveringIndexIfMissing('idx_v', 'v', 'a');
        $this->helper->recreateIndexIfDefinitionChanged('idx_ghost', 'CREATE INDEX idx_ghost ON ghost(a)');
        $this->helper->renameColumnIfExists('v', 'a', 'b');
        $this->helper->renameTableIfExists('t', 'v');

        $failures = $this->helper->takeFailures();
        self::assertCount(5, $failures, implode("\n", $failures));
    }

    // addGeneratedColumnIfMissing (table_xinfo, not table_info)

    public function testAddGeneratedColumnIfMissingAddsAVirtualColumn(): void
    {
        $this->db->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, a INTEGER NOT NULL DEFAULT 0)');

        $this->helper->addGeneratedColumnIfMissing('t', 'a_plus_one', 'INTEGER GENERATED ALWAYS AS (a + 1) VIRTUAL');

        $this->db->exec('INSERT INTO t (a) VALUES (41)');
        self::assertSame(42, (int) $this->db->querySingle('SELECT a_plus_one FROM t'));
    }

    public function testAddGeneratedColumnIfMissingIsIdempotentAcrossBoots(): void
    {
        // The load-bearing contract: PRAGMA table_info() omits generated columns, so a guard
        // that used it would never see the column as present and would re-run ALTER ... ADD
        // COLUMN on the second boot, failing with "duplicate column name". table_xinfo() lists
        // it, so the second call must be a clean no-op. A logger forbidding error() catches the
        // regression where the guard is switched back to table_info().
        $this->db->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, a INTEGER NOT NULL DEFAULT 0)');
        $definition = 'INTEGER GENERATED ALWAYS AS (a + 1) VIRTUAL';

        $this->helper->addGeneratedColumnIfMissing('t', 'gen', $definition);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');
        $this->helperWith($logger)->addGeneratedColumnIfMissing('t', 'gen', $definition);

        // Still exactly one generated column, still usable.
        $this->db->exec('INSERT INTO t (a) VALUES (7)');
        self::assertSame(8, (int) $this->db->querySingle('SELECT gen FROM t'));
    }

    // createCoveringIndexIfMissing

    public function testCreateCoveringIndexIfMissingCreatesThenNoOps(): void
    {
        $this->db->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, a INTEGER, b INTEGER)');

        self::assertNull($this->indexSql('idx_cov'));
        $this->helper->createCoveringIndexIfMissing('idx_cov', 't', 'a, b');
        self::assertNotNull($this->indexSql('idx_cov'), 'index created on first call');

        // Idempotent: a second call sees it already present and returns without error.
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');
        $this->helperWith($logger)->createCoveringIndexIfMissing('idx_cov', 't', 'a, b');
        self::assertNotNull($this->indexSql('idx_cov'));
    }

    // recreateIndexIfDefinitionChanged

    public function testRecreateIndexReturnsTrueOnFirstCreation(): void
    {
        $this->db->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, a INTEGER)');

        $created = $this->helper->recreateIndexIfDefinitionChanged('idx_a', 'CREATE INDEX idx_a ON t (a)');

        self::assertTrue($created);
        self::assertSame('CREATE INDEX idx_a ON t (a)', $this->indexSql('idx_a'));
    }

    public function testRecreateIndexNoOpsWhenDefinitionIsIdentical(): void
    {
        $this->db->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, a INTEGER)');
        $sql = 'CREATE INDEX idx_a ON t (a)';
        $this->helper->recreateIndexIfDefinitionChanged('idx_a', $sql);

        // Same SQL under the same name. A cheap no-op that returns false (nothing recreated).
        self::assertFalse($this->helper->recreateIndexIfDefinitionChanged('idx_a', $sql));
    }

    public function testRecreateIndexUpgradesAChangedDefinition(): void
    {
        // The whole reason this method exists: CREATE INDEX IF NOT EXISTS matches only the name
        // and would leave the stale definition in place. Here the name is unchanged but the
        // columns differ, so the helper must DROP the old index and CREATE the new one.
        $this->db->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, a INTEGER, b INTEGER)');
        $this->helper->recreateIndexIfDefinitionChanged('idx_x', 'CREATE INDEX idx_x ON t (a)');

        $changed = $this->helper->recreateIndexIfDefinitionChanged('idx_x', 'CREATE INDEX idx_x ON t (b)');

        self::assertTrue($changed);
        self::assertSame('CREATE INDEX idx_x ON t (b)', $this->indexSql('idx_x'), 'definition was upgraded, not left stale');
    }

    // renameTableIfExists

    public function testRenameTableCarriesRowsWhenOldExistsAndNewDoesNot(): void
    {
        $this->db->exec('CREATE TABLE old_t (id INTEGER PRIMARY KEY, name TEXT)');
        $this->db->exec("INSERT INTO old_t (name) VALUES ('carried')");

        $this->helper->renameTableIfExists('old_t', 'new_t');

        self::assertFalse($this->tableExists('old_t'));
        self::assertTrue($this->tableExists('new_t'));
        self::assertSame('carried', $this->db->querySingle('SELECT name FROM new_t'));
    }

    public function testRenameTableNoOpsWhenOldMissing(): void
    {
        $this->db->exec('CREATE TABLE keep (id INTEGER PRIMARY KEY)');

        // The helper only logs debug when it actually issues the ALTER; a refused no-op must
        // never reach that line. Forbidding debug() kills a mutant that drops the source-exists
        // guard (data assertions alone can't tell a guarded skip from a failed ALTER).
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('debug');
        $this->helperWith($logger)->renameTableIfExists('does_not_exist', 'keep');

        self::assertTrue($this->tableExists('keep'));
    }

    public function testRenameTableRefusesToClobberAnExistingTarget(): void
    {
        $this->db->exec('CREATE TABLE src (id INTEGER PRIMARY KEY, tag TEXT)');
        $this->db->exec("INSERT INTO src (tag) VALUES ('from-src')");
        $this->db->exec('CREATE TABLE dst (id INTEGER PRIMARY KEY, tag TEXT)');
        $this->db->exec("INSERT INTO dst (tag) VALUES ('from-dst')");

        // Forbidding debug() proves the target-exists guard short-circuited *before* attempting
        // an ALTER that would fail (and corrupt nothing, so data assertions can't see it).
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('debug');
        $this->helperWith($logger)->renameTableIfExists('src', 'dst');

        // Both survive and dst keeps its own data. The rename was refused.
        self::assertTrue($this->tableExists('src'));
        self::assertSame('from-dst', $this->db->querySingle('SELECT tag FROM dst'));
    }

    // renameColumnIfExists

    public function testRenameColumnRenamesWhenOldExistsAndNewDoesNot(): void
    {
        $this->db->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, old_name TEXT)');

        $this->helper->renameColumnIfExists('t', 'old_name', 'new_name');

        $cols = $this->columnsOf('t');
        self::assertContains('new_name', $cols);
        self::assertNotContains('old_name', $cols);
    }

    public function testRenameColumnNoOpsWhenOldMissingOrNewPresent(): void
    {
        $this->db->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, a TEXT, b TEXT)');

        // Both branches are guarded no-ops that must never reach the debug/ALTER line; forbidding
        // debug() kills mutants that drop either half of `if (!$hasOld || $hasNew) return;`.
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('debug');
        $helper = $this->helperWith($logger);

        // old missing. Untouched
        $helper->renameColumnIfExists('t', 'ghost', 'z');
        self::assertNotContains('z', $this->columnsOf('t'));

        // new already present. Refuse (renaming a-to-b would collide)
        $helper->renameColumnIfExists('t', 'a', 'b');
        self::assertContains('a', $this->columnsOf('t'));
        self::assertContains('b', $this->columnsOf('t'));
    }

    // analyzeTablesWithoutStatistics

    public function testAnalyzesOnlyThePopulatedTablesThatLostTheirStatistics(): void
    {
        $this->db->exec('CREATE TABLE kept (id INTEGER PRIMARY KEY, name TEXT)');
        $this->db->exec('CREATE INDEX idx_kept_name ON kept (name)');
        $this->db->exec("INSERT INTO kept (name) VALUES ('a'), ('b')");
        $this->db->exec('ANALYZE');
        $kept = $this->db->querySingle("SELECT stat FROM sqlite_stat1 WHERE tbl = 'kept'");

        $this->db->exec('CREATE TABLE rebuilt (id INTEGER PRIMARY KEY, name TEXT)');
        $this->db->exec('CREATE INDEX idx_rebuilt_name ON rebuilt (name)');
        $this->db->exec("INSERT INTO rebuilt (name) VALUES ('a'), ('b'), ('c')");
        $this->db->exec('CREATE TABLE empty_table (id INTEGER PRIMARY KEY, name TEXT)');

        self::assertSame(['empty_table', 'rebuilt'], $this->helper->analyzeTablesWithoutStatistics());
        self::assertSame('3 1', $this->db->querySingle("SELECT stat FROM sqlite_stat1 WHERE idx = 'idx_rebuilt_name'"));
        self::assertSame($kept, $this->db->querySingle("SELECT stat FROM sqlite_stat1 WHERE tbl = 'kept'"), 'a table that kept its statistics is not analyzed again');
        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_stat1 WHERE tbl = 'empty_table'"), 'an empty table records nothing');
    }

    /**
     * A step that adds an index to a table that keeps its statistics leaves the index without
     * any. On a library migrated from schema 278 to 292 the planner then took a one-title
     * metadata merge from 0.3 s to 117 s until the weekly refresh.
     */
    public function testAnalyzesATableThatKeptItsStatisticsButGainedAnIndex(): void
    {
        $this->db->exec('CREATE TABLE kept (id INTEGER PRIMARY KEY, name TEXT, added TEXT)');
        $this->db->exec('CREATE INDEX idx_kept_name ON kept (name)');
        $this->db->exec("INSERT INTO kept (name, added) VALUES ('a', '2026-01-01'), ('b', '2026-01-02')");
        $this->db->exec('CREATE TABLE untouched (id INTEGER PRIMARY KEY, name TEXT)');
        $this->db->exec('CREATE INDEX idx_untouched_name ON untouched (name)');
        $this->db->exec("INSERT INTO untouched (name) VALUES ('a')");
        $this->db->exec('ANALYZE');
        $untouched = $this->db->querySingle("SELECT stat FROM sqlite_stat1 WHERE tbl = 'untouched'");

        $this->db->exec('CREATE INDEX idx_kept_added ON kept (added)');

        self::assertSame(['kept'], $this->helper->analyzeTablesWithoutStatistics());
        self::assertSame('2 1', $this->db->querySingle("SELECT stat FROM sqlite_stat1 WHERE idx = 'idx_kept_added'"));
        self::assertSame($untouched, $this->db->querySingle("SELECT stat FROM sqlite_stat1 WHERE tbl = 'untouched'"), 'a table whose indexes all have statistics is not analyzed again');
    }

    public function testLeavesADatabaseThatWasNeverAnalyzedAsItIs(): void
    {
        $this->db->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, name TEXT)');
        $this->db->exec('CREATE INDEX idx_t_name ON t (name)');
        $this->db->exec("INSERT INTO t (name) VALUES ('a')");

        self::assertSame([], $this->helper->analyzeTablesWithoutStatistics());
        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'sqlite_stat1'"));
    }

    // forgetEmptyStatistics

    /** An empty table's partial index records a zero count, which the planner reads as a free scan. */
    public function testForgetsTheZeroCountsAnEmptyTableRecordsAndKeepsTheRest(): void
    {
        $this->db->exec('CREATE TABLE filled (id INTEGER PRIMARY KEY, name TEXT, gone TEXT)');
        $this->db->exec('CREATE INDEX idx_filled_name ON filled (name) WHERE gone IS NULL');
        $this->db->exec("INSERT INTO filled (name) VALUES ('a'), ('b')");
        $this->db->exec('CREATE TABLE emptied (id INTEGER PRIMARY KEY, name TEXT, gone TEXT)');
        $this->db->exec('CREATE INDEX idx_emptied_name ON emptied (name) WHERE gone IS NULL');
        $this->db->exec('ANALYZE');
        self::assertSame('0 0', $this->db->querySingle("SELECT stat FROM sqlite_stat1 WHERE idx = 'idx_emptied_name'"), 'fixture precondition');

        self::assertSame(1, $this->helper->forgetEmptyStatistics());
        self::assertSame(
            'filled|2,filled|2 1',
            RowCast::string($this->db->querySingle("SELECT group_concat(s) FROM (SELECT tbl || '|' || stat AS s FROM sqlite_stat1 ORDER BY 1)")),
        );
    }

    public function testForgettingWithoutAStatisticsTableDoesNothing(): void
    {
        self::assertSame(0, $this->helper->forgetEmptyStatistics());
        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'sqlite_stat1'"));
    }

    /**
     * A web worker keeps its connection open through an upgrade, and it read the schema while the
     * walk ran, after the steps added their indexes and before the walk analyzed them. `ANALYZE`
     * moves no schema cookie, so that connection went on planning from no statistics for the new
     * indexes: on a 6.6 GB library upgraded from 0.1.0-beta, a file's detail panel read every
     * Plex episode by `idx_mediaserver_entries_added (service=?)` and took 7 to 25 seconds until
     * Tabularr restarted. The walk ends with {@see SchemaDdlOperations::forgetEmptyStatistics()},
     * which must leave every open connection planning from the statistics the walk wrote.
     */
    public function testAConnectionOpenDuringTheWalkPlansFromTheStatisticsTheWalkWrote(): void
    {
        $this->db->exec('CREATE TABLE served (id INTEGER PRIMARY KEY, entry INTEGER, connection INTEGER, service TEXT, added TEXT, echoes INTEGER NOT NULL DEFAULT 0, shown INTEGER, hidden TEXT)');
        $this->db->exec('CREATE INDEX idx_served_service ON served (service)');
        $this->db->exec('BEGIN');
        for ($row = 0; $row < 3000; $row++) {
            $this->db->exec(sprintf(
                "INSERT INTO served (entry, connection, service, added) VALUES (%d, %d, '%s', '2026-01-%02d')",
                intdiv($row, 3),
                $row % 3 + 1,
                ['plex', 'jellyfin', 'emby'][$row % 3],
                $row % 28 + 1,
            ));
        }
        $this->db->exec('COMMIT');
        $this->db->exec('ANALYZE');
        $worker = new SqliteConnection($this->databasePath);
        try {
            // The steps add an index of the entry and one that leads with the service, and the
            // worker reads the schema before the walk analyzes them.
            $this->db->exec('CREATE INDEX idx_served_entry ON served (entry, connection, shown, hidden)');
            $this->db->exec('CREATE INDEX idx_served_added ON served (service, added)');
            self::assertStringContainsString('idx_served_added (service=?)', $this->planOf($worker), 'fixture precondition: without statistics the worker reads a whole service');

            self::assertSame(['served'], $this->helper->analyzeTablesWithoutStatistics());
            $this->helper->forgetEmptyStatistics();

            self::assertStringContainsString('idx_served_entry (entry=?)', $this->planOf($this->db), 'the connection that ran the walk');
            self::assertStringContainsString('idx_served_entry (entry=?)', $this->planOf($worker), 'a connection that stayed open through the walk');
        } finally {
            $worker->close();
        }
    }

    /** The fresh build calls it inside its own transaction, which the reload must neither end nor fail. */
    public function testForgettingInsideATransactionLeavesTheTransactionOpen(): void
    {
        $this->db->exec('CREATE TABLE filled (id INTEGER PRIMARY KEY, name TEXT)');
        $this->db->exec('CREATE INDEX idx_filled_name ON filled (name)');
        $this->db->exec("INSERT INTO filled (name) VALUES ('a')");
        $this->db->exec('ANALYZE');
        self::assertTrue($this->db->exec('BEGIN IMMEDIATE'));

        $this->helper->forgetEmptyStatistics();

        self::assertTrue($this->db->inTransaction());
        self::assertTrue($this->db->exec('COMMIT'));
        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name LIKE '%stats_bump%'"));
    }

    /**
     * The plan of the read a media server's row of one entry makes, after a read that begins a
     * transaction, as a worker's next request does, because only that notices a moved cookie.
     */
    private function planOf(SqliteConnection $connection): string
    {
        $connection->querySingle('SELECT COUNT(*) FROM served WHERE id = 1');
        $result = $connection->query("EXPLAIN QUERY PLAN SELECT id FROM served WHERE entry = 7 AND service = 'plex' AND echoes = 0");
        self::assertNotFalse($result);
        $details = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $details[] = RowCast::string($row['detail'] ?? null);
        }

        return implode(' | ', $details);
    }
}
