<?php

declare(strict_types=1);

namespace App\Core\Database\Changes;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\GeneralSearchIndexSchema;
use App\Core\Database\Schema\TableChangeCounts;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;

/**
 * Reads the marks that say whether TEMP tables kept on this worker's connection still hold
 * what the database holds, for {@see \App\Web\Query\AdditionalFilesMaterializer} and
 * {@see \App\Web\Query\FilterSetMaterializer}.
 *
 * `PRAGMA data_version` moves on a commit from another connection, `total_changes()` on any
 * write from this one, TEMP inserts included, and a TEMP table count below the kept count
 * means the connection was reopened. A `DROP TABLE` moves neither number.
 *
 * It also reads the change count of each table `app_table_changes` watches, see
 * {@see TableChangeCounts}, and learns from SQLite which tables and columns a statement reads, so
 * {@see SharedCounts} keeps a value across a commit to a table the value never read.
 *
 * A TEMP table a materializer fills holds what its statements read at the counts it was filled
 * at, so the materializer tells the probe those counts with {@see keepTempSet()}, and a value or a
 * set that reads the TEMP table then depends on them, as if it had read those tables itself. A
 * TEMP table the probe was not told of, or one filled from reads no count covers, leaves every
 * value that reads it uncounted.
 */
class ConnectionChangeProbe
{
    /** SQLite's authorizer action for a column read. */
    private const int SQLITE_READ = 20;

    /** SQLite's authorizer actions for a delete, an insert and an update. */
    private const array SQLITE_WRITES = [9, 18, 23];

    /**
     * SQLite's authorizer actions that change the schema of a database that is not TEMP: creating
     * and dropping an index, a table, a trigger, a view, and a virtual table, and altering a table.
     */
    private const array SQLITE_SCHEMA_CHANGES = [1, 2, 7, 8, 10, 11, 16, 17, 26, 29, 30];

    /** What {@see learn()} keeps in place of a view's name for a change of the schema. */
    private const string SCHEMA_CHANGE = "\0schema change";

    /** The first word of a statement that writes no table, which {@see writtenBy()} need not prepare. */
    private const string WRITES_NOTHING = '/^\s*(SELECT|PRAGMA|EXPLAIN|BEGIN|COMMIT|END|ROLLBACK|SAVEPOINT|RELEASE)\b/i';

    /**
     * The TEMP table whose presence says that the connection is the one the change counts
     * {@see changeCounts()} remembers were read on, because a connection opened again has none.
     */
    public const string COUNTS_MARKER = 'tbr_change_counts_marker';

    /** How many statement texts {@see readsOf()} keeps what it learned of, before it starts again. */
    private const int TEXTS_KEPT = 2000;

    /**
     * What the name of a TEMP view over a set stored in runtime.db starts with: a filter set, a
     * set of Additional Files, and a rollup, whose view keeps the name its TEMP table had.
     */
    private const array KEPT_VIEW_PREFIXES = ['tbr_', 'calc_rollup_'];

    /**
     * Tables and table functions a value may read that hold none of the data it counts, among
     * them the store of {@see SharedCounts}, which a value reads when it reads a stored count.
     */
    private const array UNCOUNTED_NAMES = ['json_each', 'json_tree', 'app_table_changes', 'cache_shared_counts'];

    private readonly SqliteStatementRunner $sqliteStatementRunner;

    private readonly SqliteConnection $db;

    /**
     * What each statement text reads, by table and then column, or false for a text that writes
     * a table of the main or the runtime database or cannot be prepared. A table SQLite named
     * without its schema is keyed `.name`, and one with it `main.name` or `temp.name`.
     *
     * @var array<string, array<string, array<string, true>>|false>
     */
    private array $readsByText = [];

    /**
     * The tables of the main and the runtime database each statement text writes, keyed as
     * {@see $readsByText} keys a table, or false for a text whose writes SQLite cannot say: one
     * that changes the schema, holds several statements, or cannot be prepared.
     *
     * @var array<string, list<string>|false>
     */
    private array $writesByText = [];

    /**
     * The change counts each TEMP table a materializer keeps on this connection was filled at,
     * by its name, or null for one whose reads no count covers. See {@see keepTempSet()}.
     *
     * @var array<string, array<string, int>|null>
     */
    private array $tempSets = [];

    /**
     * The change counts {@see changeCounts()} read last, with the marks of both databases read
     * just before them, see {@see countMarks()}.
     *
     * @var array{marks: string, counts: array<string, array{count: int, columns: list<string>|null}>}|null
     */
    private ?array $lastCounts = null;

    /** Whether {@see holdingMarks()} runs, so {@see changeCounts()} reads the marks once for its work. */
    private bool $holding = false;

    /**
     * The marks read first while {@see holdingMarks()} runs, with this connection's count of the
     * statements that may write as it stood after them, see {@see SqliteConnection::writesRun()}.
     *
     * @var array{marks: string, writes: int}|null
     */
    private ?array $heldMarks = null;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $this->db,
            $this->logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * The marks now, counting the TEMP tables whose name starts with `$tablePrefix`, or null when
     * the read failed. The data version is the sum of the main database's and, when it is
     * attached, runtime.db's, because `pragma_data_version()` reads only the main database, and a
     * value kept on these marks may read a runtime.db table that another process commits to. Each
     * version only grows on one connection, so the sum moves whenever either does.
     */
    public function read(string $tablePrefix): ?ConnectionChangeMarks
    {
        $category = LogCategory::forClass(self::class);
        $result = $this->sqliteStatementRunner
            ->fetchOne(
                'SELECT (SELECT data_version FROM pragma_data_version()) AS data_version, total_changes() AS total_changes,'
                . " (SELECT COUNT(*) FROM temp.sqlite_master WHERE type = 'table' AND name GLOB :pattern) AS kept_tables,"
                . " (SELECT COUNT(*) FROM pragma_database_list WHERE name = 'runtime') AS runtime",
                [':pattern' => [$tablePrefix . '*', SQLITE3_TEXT]],
                'kept temp tables',
                $category,
            )
            ->log($this->resultHandler, __METHOD__);
        $row = $result->isSuccess() ? $result->getValue() : null;
        if ($row === null) {
            return null;
        }
        $dataVersion = RowCast::int($row['data_version'] ?? null);
        if (RowCast::int($row['runtime'] ?? null) === 1) {
            // A PRAGMA statement takes no LIMIT, which a scalar read adds, so its one row is read whole.
            $runtime = $this->sqliteStatementRunner->fetchAll('PRAGMA "runtime".data_version', [], 'kept temp tables', $category)->log($this->resultHandler, __METHOD__);
            $value = $runtime->isSuccess() ? ($runtime->getValue()[0] ?? null) : null;
            if ($value === null) {
                return null;
            }
            $dataVersion += RowCast::int(array_values($value)[0] ?? null);
        }

        return new ConnectionChangeMarks(
            $dataVersion,
            RowCast::int($row['total_changes'] ?? null),
            RowCast::int($row['kept_tables'] ?? null),
        );
    }

    /**
     * Creates the empty TEMP table `$table` on this connection unless it is there, which
     * {@see read()} then counts, so a caller learns that the connection was opened again when the
     * table is gone. Creating a table moves neither mark. A name that is no plain identifier is
     * refused, and false says the table is not there.
     */
    public function keepMarker(string $table): bool
    {
        if (preg_match('/^[a-z_][a-z0-9_]*$/', $table) !== 1) {
            return false;
        }

        /* sql-identifier: the table name is checked to be a plain identifier above */
        return $this->sqliteStatementRunner
            ->execute('CREATE TEMP TABLE IF NOT EXISTS ' . $table . ' (marker INTEGER)', [], 'connection marker table', LogCategory::forClass(self::class))
            ->log($this->resultHandler, __METHOD__)
            ->isSuccess();
    }

    /** This connection's change count, or null when the read failed. */
    public function totalChanges(): ?int
    {
        $result = $this->sqliteStatementRunner
            ->fetchScalarInt('SELECT total_changes()', [], 'kept temp tables change count', LogCategory::forClass(self::class))
            ->log($this->resultHandler, __METHOD__);

        return $result->isSuccess() ? $result->getValue() : null;
    }

    /**
     * The change count of each table `app_table_changes` watches in the main database and in
     * runtime.db, keyed by schema and name such as `main.media_files`, with the columns an update
     * must set to move it, or null for every column. A database without the table adds nothing,
     * and a failed read is null.
     *
     * Reading the counts costs about a millisecond on a large database, and a page asks for them
     * once for each value it keeps, which with twenty library paths bound to a media manager was
     * twenty times. So the counts read last are given again while the marks read before them,
     * see {@see countMarks()}, have not moved, because nothing can move a count without moving
     * one of those marks. Counts read inside a transaction are never kept, because the
     * transaction may roll back the writes they count.
     *
     * @return array<string, array{count: int, columns: list<string>|null}>|null
     */
    public function changeCounts(): ?array
    {
        $marks = $this->inTransaction() ? null : $this->marksNow();
        if ($marks !== null && $this->lastCounts !== null && $this->lastCounts['marks'] === $marks) {
            return $this->lastCounts['counts'];
        }
        $counts = $this->readChangeCounts();
        $this->lastCounts = $marks !== null && $counts !== null ? ['marks' => $marks, 'counts' => $counts] : null;

        return $counts;
    }

    /**
     * Forgets the change counts {@see changeCounts()} read last, which the web kernel does at the
     * start of every request, before it opens a database that was replaced again, so no counts of
     * a database that is gone are given again even when the new one's marks happen to be equal.
     */
    public function forgetCounts(): void
    {
        $this->lastCounts = null;
    }

    /**
     * Runs `$work` with the marks of {@see countMarks()} read once and given again to every
     * {@see changeCounts()} it makes, until this connection runs a statement that may write, which
     * has the next one read them again. The web kernel runs a GET or a HEAD request through it,
     * because without it a page that keeps several counts reads the marks again for each, three
     * statements every time. A commit of another connection during the work is read by the next request,
     * as one that landed just after the marks were read would be, and a value counted meanwhile
     * is stored at the counts read before it, so it is stale and never wrong. The marks are
     * dropped when the work ends, because this object lives across the requests of a FrankenPHP
     * worker.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function holdingMarks(callable $work): mixed
    {
        if ($this->holding) {
            return $work();
        }
        $this->holding = true;
        try {
            return $work();
        } finally {
            $this->holding = false;
            $this->heldMarks = null;
        }
    }

    /**
     * The marks of {@see countMarks()}, or while {@see holdingMarks()} runs the ones it read first,
     * as long as this connection ran no statement that may write since.
     */
    private function marksNow(): ?string
    {
        if (!$this->holding) {
            return $this->countMarks();
        }
        if ($this->heldMarks !== null && $this->heldMarks['writes'] === $this->db->writesRun()) {
            return $this->heldMarks['marks'];
        }
        $marks = $this->countMarks();
        // The count is read after the marks, because reading them may create the TEMP marker table.
        $this->heldMarks = $marks === null ? null : ['marks' => $marks, 'writes' => $this->db->writesRun()];

        return $marks;
    }

    /**
     * What moves whenever a change count can move, as one text, or null when it could not be
     * read: the version of the data that another connection's commit moves and the version of
     * the schema that a change of tables or triggers moves, of the main database and of
     * runtime.db each, this connection's own count of the rows it wrote, and whether the TEMP
     * table {@see COUNTS_MARKER} is there, which a connection opened again has lost.
     *
     * `pragma_data_version()` reads only the main database, which is why runtime.db's versions
     * are read by statements of their own.
     */
    private function countMarks(): ?string
    {
        $category = LogCategory::forClass(self::class);
        $read = $this->sqliteStatementRunner
            ->fetchOne(
                'SELECT (SELECT data_version FROM pragma_data_version()) AS data_version, (SELECT schema_version FROM pragma_schema_version()) AS schema_version,'
                . " total_changes() AS total_changes, (SELECT COUNT(*) FROM temp.sqlite_master WHERE type = 'table' AND name = :marker) AS marker,"
                . " (SELECT COUNT(*) FROM pragma_database_list WHERE name = 'runtime') AS runtime",
                [':marker' => [self::COUNTS_MARKER, SQLITE3_TEXT]],
                'change count marks',
                $category,
            )
            ->log($this->resultHandler, __METHOD__);
        $row = $read->isSuccess() ? $read->getValue() : null;
        if ($row === null) {
            return null;
        }
        // A connection without the marker was opened again, or never read the counts, so the
        // counts it remembers belong to another connection.
        if (RowCast::int($row['marker'] ?? null) === 0) {
            $this->lastCounts = null;
            if (!$this->keepMarker(self::COUNTS_MARKER)) {
                return null;
            }
        }
        $marks = [RowCast::int($row['data_version'] ?? null), RowCast::int($row['schema_version'] ?? null), RowCast::int($row['total_changes'] ?? null)];
        if (RowCast::int($row['runtime'] ?? null) === 1) {
            // A PRAGMA statement takes no LIMIT, which a scalar read adds, so its one row is read whole.
            foreach (['PRAGMA "runtime".data_version', 'PRAGMA "runtime".schema_version'] as $sql) {
                $version = $this->sqliteStatementRunner->fetchAll($sql, [], 'change count marks', $category)->log($this->resultHandler, __METHOD__);
                $value = $version->isSuccess() ? ($version->getValue()[0] ?? null) : null;
                if ($value === null) {
                    return null;
                }
                $marks[] = RowCast::int(array_values($value)[0] ?? null);
            }
        }

        return implode(':', $marks);
    }

    /**
     * The change counts as {@see changeCounts()} describes them, read from the database now.
     *
     * @return array<string, array{count: int, columns: list<string>|null}>|null
     */
    private function readChangeCounts(): ?array
    {
        $category = LogCategory::forClass(self::class);
        $tables = $this->sqliteStatementRunner
            ->fetchAll(
                "SELECT schema, name FROM pragma_table_list WHERE name IN ('app_table_changes', 'sqlite_sequence') AND schema IN ('main', 'runtime')",
                [],
                'table change count tables',
                $category,
            )
            ->log($this->resultHandler, __METHOD__);
        if ($tables->isFailure()) {
            return null;
        }
        $has = [];
        foreach ($tables->getValue() as $row) {
            $has[RowCast::string($row['schema'] ?? null)][RowCast::string($row['name'] ?? null)] = true;
        }
        $parts = [];
        foreach (['main', 'runtime'] as $schema) {
            if (!isset($has[$schema]['app_table_changes'])) {
                continue;
            }
            // A table whose inserts a trigger counts is written by upserts, and an upsert that
            // updates a row raises the sequence too, so its sequence is left out.
            $sequence = isset($has[$schema]['sqlite_sequence'])
                ? '(CASE WHEN c.name IN (SELECT tbl_name FROM "' . $schema . "\".sqlite_master WHERE type = 'trigger' AND name = 'app_table_changes_' || tbl_name || '_inserted') THEN 0"
                    . ' ELSE COALESCE((SELECT s.seq FROM "' . $schema . '".sqlite_sequence s WHERE s.name = c.name), 0) END)'
                : '0';
            $parts[] = "SELECT '" . $schema . ".' || c.name AS name, c.changes + " . $sequence . ' AS count, c.columns AS columns FROM "' . $schema . '".app_table_changes c'
                . ' WHERE ' . self::countedWritesOf($schema);
        }
        if ($parts === []) {
            return [];
        }
        /* sql-identifier: the schema names are the two literals of the loop above */
        $rows = $this->sqliteStatementRunner
            ->fetchAll(implode(' UNION ALL ', $parts), [], 'table change counts', $category)
            ->log($this->resultHandler, __METHOD__);
        if ($rows->isFailure()) {
            return null;
        }
        $counts = [];
        foreach ($rows->getValue() as $row) {
            $columns = $row['columns'] ?? null;
            $counts[RowCast::string($row['name'] ?? null)] = [
                'count' => RowCast::int($row['count'] ?? null),
                'columns' => is_string($columns) ? explode(',', $columns) : null,
            ];
        }

        return $counts;
    }

    /**
     * The change count of each table and column the statements read, read now, for a set or a
     * value filled after this call, or null when no count covers one of those reads or this
     * connection is inside a transaction, whose own writes may be rolled back. A caller keeps
     * what it fills while {@see unchanged()} says these counts have not moved, and reads the
     * counts before the fill, so a write that lands during the fill moves them.
     *
     * @param list<string> $texts
     * @return array<string, int>|null
     */
    public function watch(array $texts): ?array
    {
        return $this->watchedSince($this->countsBefore(), $texts);
    }

    /**
     * The change counts to read before a set or a value is filled, for {@see watchedSince()}
     * after it, or null inside a transaction, whose own writes may be rolled back, or when the
     * read failed.
     *
     * @return array<string, array{count: int, columns: list<string>|null}>|null
     */
    public function countsBefore(): ?array
    {
        return $this->inTransaction() ? null : $this->changeCounts();
    }

    /**
     * The change counts of `$reads`, read now, where a read of a TEMP table or view adds the counts
     * {@see keepTempSet()} was told it was filled at, or null when no count covers one of them, see
     * {@see watchedCounts()}.
     *
     * @param array<string, array<string, true>> $reads
     * @return array<string, int>|null
     */
    public function countsOfReads(array $reads): ?array
    {
        $counts = $this->countsBefore();

        return $counts === null ? null : self::watchedCounts($reads, $counts, $this->tempSets);
    }

    /**
     * The change count of each table and column the statements read, as `$before` holds them,
     * for a set or a value filled after `$before` was read, or null when no count covers one of
     * those reads. A read of a TEMP table in `$own`, which the statements fill themselves, adds
     * nothing, because the statements that fill it are among `$texts`. A read of another TEMP
     * table adds the counts {@see keepTempSet()} was told it was filled at.
     *
     * The statements are prepared again under the authorizer, so a statement that reads a TEMP
     * table can be named only while that table is there.
     *
     * @param array<string, array{count: int, columns: list<string>|null}>|null $before
     * @param list<string> $texts
     * @param list<string> $own
     * @return array<string, int>|null
     */
    public function watchedSince(?array $before, array $texts, array $own = []): ?array
    {
        if ($before === null || $this->inTransaction()) {
            return null;
        }
        $reads = $this->readsOf($texts);
        if ($reads === null) {
            return null;
        }
        $sets = $this->tempSets;
        foreach ($own as $table) {
            $sets[$table] = [];
        }

        return self::watchedCounts($reads, $before, $sets);
    }

    /**
     * Records that the TEMP table `$table` was filled at the change counts `$watched`, or from
     * reads no count covers when it is null, so a value or a set that reads it depends on them.
     * A materializer calls it once the table is filled, and {@see forgetTempSet()} before it
     * fills the table again or drops it.
     *
     * @param array<string, int>|null $watched
     */
    public function keepTempSet(string $table, ?array $watched): void
    {
        $this->tempSets[$table] = $watched;
    }

    /** Forgets what {@see keepTempSet()} recorded of `$table`, before it is filled again or dropped. */
    public function forgetTempSet(string $table): void
    {
        unset($this->tempSets[$table]);
    }

    /**
     * Whether nothing a set or a value read has changed since it was filled at `$watched`. Null
     * says that no count covers what it read, and a failed read of the counts says nothing held.
     *
     * @param array<string, int>|null $watched
     */
    public function stillCounted(?array $watched): bool
    {
        if ($watched === null) {
            return false;
        }
        $counts = $this->changeCounts();

        return $counts !== null && self::unchanged($watched, $counts);
    }

    /**
     * The count of each table the reads touched, or null when a table has no count, an update
     * of a column read would move none, or nothing was read at all. A table SQLite named without
     * its schema is a TEMP table of `$tempSets` when that holds it, else the main database's when
     * that one has a count of it, else runtime.db's. A TEMP table adds the counts it was filled
     * at, and one `$tempSets` does not hold, or holds as null, is covered by no count. When two
     * reads name different counts of one table, one of them was read after a write, and nothing
     * filled from both can hold, so that is null as well.
     *
     * A generated column, such as the folder `directory` of `media_files`, is covered when every
     * column it is computed from is, see {@see TableChangeCounts::GENERATED}.
     *
     * @param array<string, array<string, true>> $reads
     * @param array<string, array{count: int, columns: list<string>|null}> $counts
     * @param array<string, array<string, int>|null> $tempSets
     * @return array<string, int>|null
     */
    public static function watchedCounts(array $reads, array $counts, array $tempSets = []): ?array
    {
        $watched = [];
        foreach ($reads as $table => $columns) {
            $temp = str_starts_with($table, 'temp.') ? substr($table, 5) : null;
            if (str_starts_with($table, '.') && array_key_exists(substr($table, 1), $tempSets)) {
                $temp = substr($table, 1);
            }
            if ($temp !== null) {
                $filledAt = $tempSets[$temp] ?? null;
                if ($filledAt === null || !self::addCounts($watched, $filledAt)) {
                    return null;
                }

                continue;
            }
            if (str_starts_with($table, '.')) {
                $name = substr($table, 1);
                $table = isset($counts['main.' . $name]) ? 'main.' . $name : 'runtime.' . $name;
            }
            $count = $counts[$table] ?? null;
            if ($count === null) {
                return null;
            }
            foreach (array_keys($columns) as $column) {
                if (!self::columnCounted($table, $column, $count['columns'])) {
                    return null;
                }
            }
            if (!self::addCounts($watched, [$table => $count['count']])) {
                return null;
            }
        }

        return $watched === [] ? null : $watched;
    }

    /**
     * The counts of several parts of one set joined, or null when a part is covered by no count,
     * when two parts read one table at different counts, which means one was filled after a write,
     * or when the parts read nothing at all. An empty part reads nothing and adds nothing.
     *
     * @param list<array<string, int>|null> $parts
     * @return array<string, int>|null
     */
    public static function joined(array $parts): ?array
    {
        $watched = [];
        foreach ($parts as $part) {
            if ($part === null || !self::addCounts($watched, $part)) {
                return null;
            }
        }

        return $watched === [] ? null : $watched;
    }

    /**
     * Adds `$more` to `$watched`, and says false when one table would have two different counts.
     *
     * @param array<string, int> $watched
     * @param array<string, int> $more
     */
    private static function addCounts(array &$watched, array $more): bool
    {
        foreach ($more as $table => $count) {
            if (isset($watched[$table]) && $watched[$table] !== $count) {
                return false;
            }
            $watched[$table] = $count;
        }

        return true;
    }

    /**
     * Whether an update of `$column` moves the count of `$table`, keyed `main.name`, which counts
     * an update of `$counted`, or of every column when that is null.
     *
     * @param list<string>|null $counted
     */
    private static function columnCounted(string $table, string $column, ?array $counted): bool
    {
        if ($counted === null || $column === '' || in_array($column, $counted, true) || in_array(strtolower($column), ['rowid', 'oid', '_rowid_'], true)) {
            return true;
        }
        $from = TableChangeCounts::GENERATED[substr($table, (int) strpos($table, '.') + 1)][$column] ?? null;

        return $from !== null && array_diff($from, $counted) === [];
    }

    /**
     * @param array<string, int> $watched
     * @param array<string, array{count: int, columns: list<string>|null}> $counts
     */
    public static function unchanged(array $watched, array $counts): bool
    {
        foreach ($watched as $table => $count) {
            if (($counts[$table]['count'] ?? null) !== $count) {
                return false;
            }
        }

        return true;
    }

    /**
     * The condition that keeps a row of `app_table_changes` only while every write to its table
     * moves its count: the table still has its update and its delete trigger, and its inserts
     * either have a trigger or raise an AUTOINCREMENT sequence. A step that rebuilds a table drops
     * its triggers with it, and a runtime.db whose step stopped partway has only some of them, and
     * a row left without its triggers would keep a count that no write moves. Each subquery is
     * read once for the statement, so the check costs one pass over the schema.
     */
    private static function countedWritesOf(string $schema): string
    {
        $trigger = static fn(string $suffix): string => 'c.name IN (SELECT tbl_name FROM "' . $schema . "\".sqlite_master WHERE type = 'trigger' AND name = 'app_table_changes_' || tbl_name || '_" . $suffix . "')";

        return $trigger('updated') . ' AND ' . $trigger('deleted')
            . ' AND (' . $trigger('inserted') . ' OR c.name IN (SELECT name FROM "' . $schema . "\".sqlite_master WHERE type = 'table' AND sql LIKE '%AUTOINCREMENT%'))";
    }

    /**
     * Whether this connection is inside a transaction, in which a value it reads may count a
     * write of its own that is rolled back afterwards.
     */
    public function inTransaction(): bool
    {
        return $this->db->inTransaction();
    }

    /**
     * Runs `$work` and returns what it returned with the text of each statement it ran on the
     * main connection, as {@see SqliteConnection::recordingStatements()} describes.
     *
     * @template T
     * @param callable(): T $work
     * @return array{0: T, 1: list<string>}
     */
    public function recording(callable $work): array
    {
        return $this->db->recordingStatements($work);
    }

    /**
     * Tells a recording that runs that these statements were read now, for a value answered
     * from what was kept.
     *
     * @param list<string> $texts
     */
    public function note(array $texts): void
    {
        $this->db->noteStatements($texts);
    }

    /**
     * The tables and columns these statements read, keyed as {@see $readsByText} says, or null
     * when one of them writes a table of the main or the runtime database or cannot be prepared,
     * because then no change count covers what they depend on. A TEMP table is keyed
     * `temp.name`, which only {@see keepTempSet()} can cover.
     *
     * SQLite says what a statement reads only while it prepares the statement with an authorizer
     * set, and a runner runs again a statement it prepared before, so each text not seen before is
     * prepared once more here, under the authorizer, and never run.
     *
     * @param list<string> $texts
     * @return array<string, array<string, true>>|null
     */
    public function readsOf(array $texts): ?array
    {
        $unseen = array_values(array_filter($texts, fn(string $text): bool => !array_key_exists($text, $this->readsByText)));
        if ($unseen !== []) {
            $this->learn($unseen);
        }
        $reads = [];
        foreach ($texts as $text) {
            $known = $this->readsByText[$text] ?? false;
            if ($known === false) {
                return null;
            }
            foreach ($known as $table => $columns) {
                $reads[$table] = ($reads[$table] ?? []) + $columns;
            }
        }

        return $reads;
    }

    /**
     * The tables of the main and the runtime database that these statements write, keyed as
     * {@see changeCounts()} keys a table, such as `main.metadataprovider_title_choices`, with the
     * tables their triggers write, or null when SQLite cannot say what one of them writes or the
     * change counts cannot be read. A statement that writes only TEMP tables writes none of them.
     *
     * {@see OwnWrites} asks it of the statements a request ran, so the shared counts that read none
     * of those tables are left to the process that wrote them. Each text is prepared once under
     * SQLite's authorizer, as {@see readsOf()} prepares it, and a read, which writes nothing, is not
     * prepared at all.
     *
     * @param list<string> $texts
     * @return list<string>|null
     */
    public function writtenBy(array $texts): ?array
    {
        $unseen = array_values(array_filter(
            $texts,
            fn(string $text): bool => !array_key_exists($text, $this->writesByText) && preg_match(self::WRITES_NOTHING, $text) !== 1,
        ));
        if ($unseen !== []) {
            $this->learn($unseen);
        }
        $written = [];
        foreach ($texts as $text) {
            if (preg_match(self::WRITES_NOTHING, $text) === 1) {
                continue;
            }
            $known = $this->writesByText[$text] ?? false;
            if ($known === false) {
                return null;
            }
            foreach ($known as $table) {
                $written[$table] = true;
            }
        }
        $counts = $written === [] ? [] : $this->changeCounts();
        if ($counts === null) {
            return null;
        }
        $tables = [];
        foreach (array_keys($written) as $table) {
            // A table SQLite named without its schema is the main database's when that one has a
            // count of it, else runtime.db's, as watchedCounts() reads a table without its schema.
            if (str_starts_with($table, '.')) {
                $name = substr($table, 1);
                $table = isset($counts['main.' . $name]) ? 'main.' . $name : 'runtime.' . $name;
            }
            $tables[$table] = true;
        }

        return array_keys($tables);
    }

    /** @param list<string> $texts */
    private function learn(array $texts): void
    {
        if (count($this->readsByText) + count($this->writesByText) + count($texts) > self::TEXTS_KEPT) {
            $this->readsByText = [];
            $this->writesByText = [];
        }
        // A write is kept as a read of the table named '', which no statement reads, and as a
        // table the text writes. A change of the schema is kept as a read of the table named ''
        // too, with SCHEMA_CHANGE in place of a view, which says that what the text writes is not
        // known.
        /** @var list<array{0: string|null, 1: string, 2: string, 3: string|null}> $reads */
        $reads = [];
        /** @var array<string, true> $writes */
        $writes = [];
        $this->db->setAuthorizer(static function (int $action, ?string $name, ?string $column, ?string $database, ?string $view) use (&$reads, &$writes): int {
            if ($action === self::SQLITE_READ && $name !== null) {
                $reads[] = [$database, $name, $column ?? '', $view];
            } elseif (in_array($action, self::SQLITE_WRITES, true) && $database !== 'temp') {
                $reads[] = [$database, '', '', null];
                if ($name !== null && !str_starts_with($name, 'sqlite_') && !in_array($name, self::UNCOUNTED_NAMES, true)) {
                    $writes[($database ?? '') . '.' . $name] = true;
                }
            } elseif (in_array($action, self::SQLITE_SCHEMA_CHANGES, true) && $database !== 'temp') {
                $reads[] = [$database, '', '', self::SCHEMA_CHANGE];
            }

            return 0;
        });
        try {
            foreach ($texts as $text) {
                $reads = [];
                $writes = [];
                // A prepare reads only the first of several statements, so a text that may hold
                // more, which only exec() runs, counts as one no count covers. A semicolon inside
                // a quoted text or name, such as a list of punctuation, ends no statement.
                $unquoted = (string) preg_replace('/\'(?:[^\']|\'\')*\'|"(?:[^"]|"")*"/', "''", $text);
                if (str_contains(rtrim(trim($unquoted), "; \t\r\n"), ';')) {
                    $this->readsByText[$text] = false;
                    $this->writesByText[$text] = false;

                    continue;
                }
                /* sql-identifier: a statement text the app itself ran a moment ago */
                $statement = $this->db->keepingLastError(fn(): mixed => $this->db->prepare($text));
                if ($statement === false) {
                    $this->readsByText[$text] = false;
                    $this->writesByText[$text] = false;

                    continue;
                }
                $statement->close();
                $this->readsByText[$text] = self::countedRowsOf(self::tablesOf($reads), $text);
                $this->writesByText[$text] = self::changesSchema($reads) ? false : array_map(strval(...), array_keys($writes));
            }
        } finally {
            $this->db->setAuthorizer(null);
        }
    }

    /**
     * The reads of a statement, with a read of a column no count covers added for each table it reads
     * other rows of than the counted ones, see {@see TableChangeCounts::readsOnlyCountedRows()}.
     *
     * @param array<string, array<string, true>>|false $reads
     * @return array<string, array<string, true>>|false
     */
    private static function countedRowsOf(array|false $reads, string $text): array|false
    {
        if ($reads === false) {
            return false;
        }
        foreach (array_keys($reads) as $table) {
            if (!TableChangeCounts::readsOnlyCountedRows(substr($table, (int) strpos($table, '.') + 1), $text)) {
                $reads[$table]['(another row)'] = true;
            }
        }

        return $reads;
    }

    /**
     * Whether the authorizer saw a change of the schema of a database that is not TEMP.
     *
     * @param list<array{0: string|null, 1: string, 2: string, 3: string|null}> $reads
     */
    private static function changesSchema(array $reads): bool
    {
        foreach ($reads as [, , , $view]) {
            if ($view === self::SCHEMA_CHANGE) {
                return true;
            }
        }

        return false;
    }

    /**
     * The tables and columns of what the authorizer saw, without a view's own name, because
     * SQLite reports the reads of a view's tables as well, or false for a write.
     *
     * A read of a full-text search index, or of one of the tables SQLite keeps it in, is a read of
     * the columns of its content table that the index holds, because the index's own triggers
     * write it whenever those columns change, so the content table's count moves with it. The
     * Media page's search reads `fts5_search_title_names` to find a title by another name, so the
     * total of a search is kept until one of those names changes.
     *
     * @param list<array{0: string|null, 1: string, 2: string, 3: string|null}> $reads
     * @return array<string, array<string, true>>|false
     */
    private static function tablesOf(array $reads): array|false
    {
        $views = [];
        foreach ($reads as [, , , $view]) {
            if ($view !== null) {
                $views[$view] = true;
            }
        }
        $tables = [];
        foreach ($reads as [$schema, $name, $column, $view]) {
            // A shared set is read through a TEMP view of its own, which keepTempSet() names, so a
            // read through it is a read of the set, at the counts the set was built at.
            if ($view !== null && self::keptView($view)) {
                $tables['temp.' . $view] ??= [];

                continue;
            }
            if (isset($views[$name]) || str_starts_with($name, 'sqlite_') || str_starts_with($name, 'pragma_') || in_array($name, self::UNCOUNTED_NAMES, true)) {
                continue;
            }
            if ($name === '') {
                return false;
            }
            $indexed = self::indexedContent($name);
            if ($indexed !== null) {
                foreach ($indexed['columns'] as $content) {
                    $tables[($schema ?? '') . '.' . $indexed['table']][$content] = true;
                }

                continue;
            }
            $tables[($schema ?? '') . '.' . $name][$column] = true;
        }

        return $tables;
    }

    /**
     * Whether `$view` is the TEMP view of a set or a rollup stored for every worker, which the
     * Media table's materializers name with these prefixes, see
     * {@see \App\Web\Query\SharedQuerySets::view()}.
     */
    private static function keptView(string $view): bool
    {
        foreach (self::KEPT_VIEW_PREFIXES as $prefix) {
            if (str_starts_with($view, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The content table and the columns a full-text search index holds, when `$name` is such an
     * index or one of the shadow tables SQLite keeps it in, or null for any other table.
     *
     * @return array{table: string, columns: list<string>}|null
     */
    private static function indexedContent(string $name): ?array
    {
        $contentTables = GeneralSearchIndexSchema::contentTables();
        $index = preg_replace('/_(?:data|idx|docsize|config|content)$/', '', $name) ?? $name;
        foreach ([$name, $index] as $candidate) {
            if (isset($contentTables[$candidate])) {
                return ['table' => $contentTables[$candidate], 'columns' => GeneralSearchIndexSchema::indexedColumns()[$candidate] ?? []];
            }
        }

        return null;
    }
}
