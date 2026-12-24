<?php

declare(strict_types=1);

namespace App\Core\Database\Schema;

use App\Core\Database\MainConnection;
use App\Core\Database\PlannerStatisticsRefresher;
use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Utils\RowCast;

/**
 * The idempotent `*IfMissing` and `*IfExists` DDL primitives for the library database,
 * shared by {@see CurrentSchema} and by every versioned migration step.
 *
 * Each is a structural operation that introspects through a `PRAGMA` and then `ALTER`s,
 * `CREATE`s or `DROP`s only when needed, with no knowledge of any table's shape. All are safe
 * to call on every boot.
 *
 * They operate on the one shared {@see MainConnection}, so they always target the
 * handle the migrator uses.
 *
 * Each statement SQLite refuses is kept until {@see takeFailures()}, and the migration runner
 * fails a step that leaves one, so no version is stamped over a change that did not happen.
 */
final class SchemaDdlOperations
{
    private readonly SqliteConnection $db;

    /** @var list<string> What SQLite refused since the last {@see takeFailures()}, one line each. */
    private array $failures = [];

    public function __construct(
        MainConnection      $mainDatabase,
        private readonly LoggerInterface $logger,
    ) {
        $this->db = $mainDatabase->getDb();
    }

    /** The same operations on another connection, which a draft of the schema uses. */
    public function on(MainConnection $database): self
    {
        return new self($database, $this->logger);
    }

    /**
     * Creates a covering index only on first creation, then runs ANALYZE on the table.
     *
     * `CREATE INDEX IF NOT EXISTS` alone is not enough here. A freshly added index has no
     * entry in sqlite_stat1, and without statistics the planner keeps whatever index it
     * already picked for a given WHERE shape rather than estimating covering against
     * non-covering I/O cost. On a large table the correlated EXISTS subqueries of
     * `buildMultiTrackRuleCondition` stayed on the old non-covering index at about 1650 ms
     * until ANALYZE ran, and then took about 250 ms. Running ANALYZE only on first creation
     * keeps every subsequent boot cheap, which is the contract the other helpers here
     * follow.
     */
    public function createCoveringIndexIfMissing(string $indexName, string $table, string $columns): void
    {
        if ($this->schemaObjectExists('index', $indexName)) {
            return;
        }
        $quotedIndex = SqlIdentifier::quote($indexName);
        $quotedTable = SqlIdentifier::quote($table);
        // $columns is a column list or an indexed expression, which is SQL the caller
        // writes out rather than a name this class can quote.
        if (!$this->run(
            "CREATE INDEX IF NOT EXISTS {$quotedIndex} ON {$quotedTable}({$columns})", /* sql-identifier: the caller's literal index expression */
            "create index {$indexName} on {$table}",
        )) {
            return;
        }
        $this->db->exec("ANALYZE {$quotedTable}");
        $this->logger->debug("[SchemaMigrator] Created covering index " . LogText::name($indexName) . " on " . $table . "(" . $columns . ") and analyzed the table.");
    }

    /**
     * Runs `ANALYZE` on each main table that has no `sqlite_stat1` row, or has an index with
     * none, and returns their names.
     *
     * A step that rebuilds or renames a table leaves it without statistics while the tables
     * around it keep theirs, and a step that adds an index to a table leaves the index without
     * statistics while its table keeps the rest. The planner weighs an index it knows nothing of
     * against indexes it has counted, and on a library migrated from schema 278 to 292 that took
     * a one-title metadata merge from 0.3 s to 117 s until the nightly refresh. Analyzing the 13
     * tables that had gained an index took 1.8 s there. A partial index that holds no row has its
     * zero count forgotten afterwards, so its table is analyzed again at the next walk, which is
     * the only time this runs. A database with no `sqlite_stat1` was never analyzed and is left
     * as it is, so every table there plans from the same defaults.
     *
     * @return list<string>
     */
    public function analyzeTablesWithoutStatistics(): array
    {
        if (!$this->schemaObjectExists('table', 'sqlite_stat1')) {
            return [];
        }

        $result = $this->db->query(
            "SELECT name FROM main.sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'
             AND (name NOT IN (SELECT tbl FROM main.sqlite_stat1)
                  OR name IN (SELECT tbl_name FROM main.sqlite_master WHERE type = 'index'
                              AND name NOT IN (SELECT idx FROM main.sqlite_stat1 WHERE idx IS NOT NULL)))
             ORDER BY name",
        );
        if ($result === false) {
            $this->logger->warning('Could not list the tables without statistics: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return [];
        }
        $tables = [];
        while ($row = $result->fetchArray(SQLITE3_NUM)) {
            $tables[] = RowCast::string($row[0] ?? null);
        }
        $result->finalize();

        $analyzed = [];
        foreach ($tables as $table) {
            if ($this->db->exec('ANALYZE main.' . SqlIdentifier::quote($table)) === false) {
                $this->logger->warning('Could not analyze ' . $table . ': ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
                continue;
            }
            $analyzed[] = $table;
        }

        return $analyzed;
    }

    /**
     * Deletes each `sqlite_stat1` row that records no rows, and returns how many it deleted.
     *
     * `ANALYZE` of an empty table writes a zero count for every partial index on it. The
     * planner then takes a scan of that index as free and keeps doing so after the table
     * fills, until the next `ANALYZE`. With no row the planner assumes a large index and seeks.
     *
     * Every open connection then plans from the statistics `sqlite_stat1` holds, because the
     * migrator calls this last, after the walk or the build has analyzed its tables. `ANALYZE`
     * moves no schema cookie, and a web worker that read the schema while the walk ran, after a
     * step added an index and before the walk analyzed it, otherwise keeps planning without that
     * index's statistics until it restarts: after an upgrade from 0.1.0-beta a file's detail
     * panel read every Plex episode and took 7 to 25 seconds. So a throwaway table is created and
     * dropped, which moves the cookie, and each other connection reloads the schema and its
     * statistics at its next read, as {@see \App\Core\Database\PlannerStatisticsRefresher} does
     * after a refresh. Moving the cookie does not reload the connection that moved it, so this
     * connection reloads `sqlite_stat1` itself, because it keeps the zero counts its own `ANALYZE`
     * loaded until it reloads, and it serves the rest of its process, a first scan included.
     */
    public function forgetEmptyStatistics(): int
    {
        if (!$this->schemaObjectExists('table', 'sqlite_stat1')) {
            return 0;
        }
        if ($this->db->exec('DELETE FROM main.sqlite_stat1 WHERE CAST(stat AS INTEGER) = 0') === false) {
            $this->logger->warning('Could not delete the zero-row planner statistics: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return 0;
        }
        $forgotten = $this->db->changes();
        $this->moveMainSchemaCookie();
        if ($this->db->exec('ANALYZE main.sqlite_schema') === false) {
            $this->logger->warning('Could not reload the planner statistics: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
        }

        return $forgotten;
    }

    /**
     * Creates and drops the throwaway table in the main database, which moves its schema cookie so
     * every other open connection reloads the schema with its statistics. Inside the caller's
     * transaction, as in the fresh build, the pair joins it and the cookie moves at its commit;
     * otherwise it runs in a transaction of its own, so a process that dies between the two
     * statements leaves no table behind.
     */
    private function moveMainSchemaCookie(): void
    {
        $table = 'main.' . SqlIdentifier::quote(PlannerStatisticsRefresher::BUMP_TABLE);
        $own = !$this->db->inTransaction();
        if ($own && $this->db->exec('BEGIN IMMEDIATE') === false) {
            $this->logger->warning('Could not begin moving the schema cookie, so open connections keep their planner statistics: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return;
        }
        /* sql-identifier: the table name is a class constant quoted through SqlIdentifier */
        $moved = $this->db->exec('CREATE TABLE IF NOT EXISTS ' . $table . ' (x)') !== false;
        if ($moved) {
            /* sql-identifier: the table name is a class constant quoted through SqlIdentifier */
            $moved = $this->db->exec('DROP TABLE IF EXISTS ' . $table) !== false;
        }
        if (!$moved) {
            $this->logger->warning('Could not move the schema cookie, so open connections keep their planner statistics: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
        }
        if ($own) {
            $this->db->exec($moved ? 'COMMIT' : 'ROLLBACK');
        }
    }

    /**
     * Adds a `GENERATED ALWAYS AS (...) VIRTUAL` or `STORED` column only if it is not
     * already present. It is idempotent and safe to call on every boot.
     *
     * It is not implemented through {@see addColumnIfMissing()}, whose existence check uses
     * `PRAGMA table_info()`, which omits generated columns. Reusing it would leave the guard
     * never detecting the column as present, and `ALTER TABLE ADD COLUMN` would fail with a
     * duplicate column name on every boot after the first. `PRAGMA table_xinfo()` lists
     * generated columns with `hidden=2`, so it is the correct existence check here.
     */
    public function addGeneratedColumnIfMissing(string $table, string $column, string $definition): void
    {
        $quotedTable = SqlIdentifier::quote($table);
        $result = $this->db->query("PRAGMA table_xinfo({$quotedTable})");
        if ($result === false) {
            return;
        }
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            if (($row['name'] ?? '') === $column) {
                $result->finalize();
                return; // already exists
            }
        }
        $result->finalize();

        $quotedColumn = SqlIdentifier::quote($column);
        if (!$this->run(
            /* sql-identifier: the caller's literal column definition */
            "ALTER TABLE {$quotedTable} ADD COLUMN {$quotedColumn} {$definition}",
            "add generated column {$table}.{$column}",
        )) {
            return;
        }
        $this->logger->debug("[SchemaMigrator] Added generated column {$table}.{$column} ({$definition})");
    }

    /**
     * Creates an index unless one already exists under that name with the same definition,
     * and drops and recreates it when the name exists but the SQL differs.
     *
     * It returns whether it created or recreated the index, so a caller can batch one
     * `ANALYZE` after a run that touched several indexes on one table. A freshly created
     * index has no `sqlite_stat1` entry, which alone makes the planner add a temp B-tree for
     * a GROUP BY or ORDER BY on a query that used the index before the drop and recreate.
     *
     * `CREATE INDEX IF NOT EXISTS` checks the index name and never diffs the definition, so
     * it does nothing when an index exists under the target name with different SQL and
     * leaves the old definition in place. An index whose definition moved from a raw
     * expression to a generated column keeps the expression form under a plain
     * `CREATE INDEX IF NOT EXISTS`.
     */
    public function recreateIndexIfDefinitionChanged(string $indexName, string $createSql): bool
    {
        $existingSql = $this->schemaObjectSql('index', $indexName);
        if ($existingSql === $createSql) {
            return false; // already correct, so a cheap no-op on every subsequent boot
        }
        if ($existingSql !== null) {
            if (!$this->run('DROP INDEX ' . SqlIdentifier::quote($indexName), "drop stale index {$indexName}")) {
                return false;
            }
            $this->logger->debug("[SchemaMigrator] Dropping stale index " . LogText::name($indexName) . " to recreate with updated definition.");
        }

        /* sql-identifier: the caller's literal CREATE INDEX statement, compared against sqlite_master above */
        return $this->run($createSql, "create index {$indexName}");
    }

    /**
     * Adds a column to an existing table only if it is not already present, and returns whether
     * the column is there afterwards. It is idempotent and safe to call on every boot.
     */
    public function addColumnIfMissing(string $table, string $column, string $definition): bool
    {
        if ($this->columnExists($table, $column)) {
            return true;
        }
        $added = $this->run(
            /* sql-identifier: the caller's literal column definition */
            'ALTER TABLE ' . SqlIdentifier::quote($table) . ' ADD COLUMN '
            . SqlIdentifier::quote($column) . ' ' . $definition,
            "add column {$table}.{$column}",
        );
        if (!$added) {
            return false;
        }
        $this->logger->debug("[SchemaMigrator] Added column {$table}.{$column} ({$definition})");

        return $this->columnExists($table, $column);
    }

    /**
     * Whether a column exists on a table, read through `PRAGMA table_info`, which is DDL
     * introspection rather than a parameterized data read.
     *
     * `PRAGMA table_info` returns an empty set for a missing table, so this is false for a
     * table that does not exist, which is the safe answer.
     */
    public function columnExists(string $table, string $column): bool
    {
        $result = $this->db->query('PRAGMA table_info(' . SqlIdentifier::quote($table) . ')');
        if ($result === false) {
            return false;
        }
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            if ($row['name'] === $column) {
                $result->finalize();
                return true;
            }
        }
        $result->finalize();
        return false;
    }

    /**
     * Renames a table if the old table exists and the new name does not. It is idempotent
     * and safe to call on every boot, and carries the existing rows over to the new name.
     */
    public function renameTableIfExists(string $oldTable, string $newTable): void
    {
        if (!$this->schemaObjectExists('table', $oldTable) || $this->schemaObjectExists('table', $newTable)) {
            return;
        }
        if (!$this->run(
            'ALTER TABLE ' . SqlIdentifier::quote($oldTable) . ' RENAME TO ' . SqlIdentifier::quote($newTable),
            "rename table {$oldTable} to {$newTable}",
        )) {
            return;
        }
        $this->logger->debug("[SchemaMigrator] Renamed table {$oldTable} to {$newTable}");
    }

    /**
     * Renames a column if the old column exists and the new name does not. It is idempotent
     * and safe to call on every boot.
     */
    public function renameColumnIfExists(string $table, string $oldColumn, string $newColumn): void
    {
        $result = $this->db->query('PRAGMA table_info(' . SqlIdentifier::quote($table) . ')');
        if ($result === false) {
            return;
        }
        $hasOld = false;
        $hasNew = false;
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            if ($row['name'] === $oldColumn) {
                $hasOld = true;
            }
            if ($row['name'] === $newColumn) {
                $hasNew = true;
            }
        }
        $result->finalize();
        if (!$hasOld || $hasNew) {
            return;
        }
        if (!$this->run(
            'ALTER TABLE ' . SqlIdentifier::quote($table) . ' RENAME COLUMN '
            . SqlIdentifier::quote($oldColumn) . ' TO ' . SqlIdentifier::quote($newColumn),
            "rename column {$table}.{$oldColumn} to {$newColumn}",
        )) {
            return;
        }
        $this->logger->debug("[SchemaMigrator] Renamed column {$table}.{$oldColumn} to {$newColumn}");
    }

    /**
     * What SQLite refused since the last call, one line each, and an empty record after it.
     *
     * @return list<string>
     */
    public function takeFailures(): array
    {
        $failures = $this->failures;
        $this->failures = [];

        return $failures;
    }

    /** Runs one DDL statement, and keeps SQLite's refusal of it for {@see takeFailures()}. */
    private function run(string $sql, string $what): bool
    {
        /* sql-identifier: every caller passes a statement it built from quoted names or its own literal */
        if ($this->db->exec($sql) !== false) {
            return true;
        }
        $failure = 'Could not ' . $what . ': ' . $this->db->lastErrorMsg();
        $this->failures[] = $failure;
        $this->logger->error($failure, LogCategory::forClass(self::class));

        return false;
    }

    /**
     * Whether `sqlite_master` holds an object of this type under this name.
     *
     * The name is a value, so it is bound rather than quoted into the statement. A `PRAGMA`
     * target cannot be bound, which is why the introspection above goes through
     * {@see SqlIdentifier::quote()} instead. Both are the same rule read from either side.
     */
    private function schemaObjectExists(string $type, string $name): bool
    {
        return $this->schemaObjectColumn('COUNT(*)', $type, $name) !== null;
    }

    /**
     * The `CREATE` statement `sqlite_master` holds for this object, or null when it holds
     * none. A NULL `sql`, which an auto-index has, reads as none.
     */
    private function schemaObjectSql(string $type, string $name): ?string
    {
        return $this->schemaObjectColumn('sql', $type, $name);
    }

    /**
     * One column of the `sqlite_master` row for a named object, with the name bound.
     *
     * `$column` is a literal at both call sites. It returns null when nothing matched, when
     * the column is NULL, and when the read failed, which is the same answer a caller acts
     * on: there is nothing here to work with.
     */
    private function schemaObjectColumn(string $column, string $type, string $name): ?string
    {
        $statement = $this->db->prepare(
            /* sql-identifier: $column is a literal at both call sites */
            'SELECT ' . $column . ' FROM sqlite_master WHERE type = :type AND name = :name',
        );
        if ($statement === false) {
            $this->logger->error(
                '[SchemaMigrator] Failed to prepare the sqlite_master probe for ' . $type . ' '
                . LogText::name($name) . ': ' . $this->db->lastErrorMsg(),
            );
            return null;
        }

        $statement->bindValue(':type', $type, SQLITE3_TEXT);
        $statement->bindValue(':name', $name, SQLITE3_TEXT);
        $result = $statement->execute();
        if ($result === false) {
            $statement->close();
            return null;
        }

        $row = $result->fetchArray(SQLITE3_NUM);
        $result->finalize();
        $statement->close();

        if (!is_array($row)) {
            return null;
        }

        $value = $row[0] ?? null;
        if ($column === 'COUNT(*)') {
            return RowCast::int($value) > 0 ? '1' : null;
        }

        return is_string($value) ? $value : null;
    }

    /**
     * Runs one statement with its values bound, for a seed whose row is data rather than DDL.
     *
     * The DDL above interpolates names because a `PRAGMA` or an `ALTER` cannot bind one. A
     * seeded row is the other case: every value it carries goes in through a placeholder,
     * and this is where {@see CurrentSchema} sends one so the logging lives beside the
     * logger rather than in a class that has none.
     *
     * @param array<string, string> $bindings placeholder name to text value
     */
    public function seedRow(string $sql, array $bindings, string $context): void
    {
        /* sql-identifier: the caller's literal statement, whose every value is bound below */
        $statement = $this->db->prepare($sql);
        if ($statement === false) {
            $this->logger->error(
                '[SchemaMigrator] Failed to prepare the ' . $context . ' seed: ' . $this->db->lastErrorMsg(),
            );
            return;
        }

        foreach ($bindings as $name => $value) {
            $statement->bindValue($name, $value, SQLITE3_TEXT);
        }

        if ($statement->execute() === false) {
            $this->logger->error(
                '[SchemaMigrator] Failed to run the ' . $context . ' seed: ' . $this->db->lastErrorMsg(),
            );
        }
        $statement->close();
    }
}
