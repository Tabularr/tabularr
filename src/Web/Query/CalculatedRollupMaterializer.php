<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\MediaTable\Fields\CalculatedFieldCatalog;
use App\Web\Models\MediaQueryState;

/**
 * Materializes the calculated-field global rollups a request references before the request's
 * queries run, and keeps them for every web worker's later requests. A projection-only field on a
 * bounded physical-sort page groups the page's own rows and does not reach this service.
 *
 * A derived rollup is a whole-library GROUP BY costing 0.7 to 2.5 s each on the live
 * library. One folder-view page load references it from the group-count query, the
 * group-structure query and one slice query per visible directory, so re-running the
 * identical rollup each time measured 7.7 s per cold page for one title-count filter.
 * Materialized once, at about 0.7 s with an index on the join key, the same page costs
 * one rollup, and each slice query drops from about 1.3 s to under a millisecond.
 *
 * A rollup is read into a TEMP table of this worker's connection and, when every table and column
 * it reads is counted by `app_table_changes`, copied to a table of its own in runtime.db, see
 * {@see SharedQuerySets}, because each rollup has its own columns. Each worker reads the stored
 * rollup through a TEMP view named as the query builder names a rollup, see
 * {@see CalculatedFieldCatalog::materializedTableName()}, while none of those counts moved, so the
 * several fetches of one Folder view request, its next page, and a return to the same filter on
 * either worker all read the one rollup, and a commit to any other table, such as the background
 * runner's, keeps it. When two workers need one rollup at once, one builds it and the other waits
 * for it, or reads the inline form once the wait passes the lock's limit. The probe is told the
 * counts each rollup was built at, so a filter set, a count, or a Folder view order that reads the
 * rollup is kept on them too. At most {@see self::KEPT_ROLLUPS} rollups are kept, and the one read
 * longest ago makes room. A rollup no count covers is a TEMP table of the request alone, dropped in
 * {@see self::cleanup()} when the fetch completes, so no later request reads it.
 *
 * Failure is soft. When a statement fails, the request's tables are dropped and the state flag
 * stays false, so every query falls back to the inline GROUP BY form, which is correct and slower.
 */
class CalculatedRollupMaterializer
{
    /** How many rollups are kept between requests. Each is one row per group of the library. */
    private const int KEPT_ROLLUPS = 4;

    /** What the name of a rollup's table in runtime.db starts with. */
    public const string SHARED_PREFIX = 'calc_rollup_shared_';

    private readonly SqliteStatementRunner $sqliteStatementRunner;

    /** @var list<string> Derived keys whose TEMP table the open fetch filled for itself, which cleanup() drops. */
    private array $requestTables = [];

    /** @var list<string> Derived keys the open fetch reads. */
    private array $materializedKeys = [];

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        MainDatabase                         $mainDatabase,
        SqliteRunnerFactory                     $sqliteRunnerFactory,
        private readonly LoggerInterface        $logger,
        private readonly ResultHandler          $resultHandler,
        private readonly MediaTableQueryBuilder $mediaTableQueryBuilder,
        private readonly ConnectionChangeProbe  $connectionChangeProbe,
        private readonly SharedQuerySets        $sharedQuerySets,
    ) {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $this->logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * Makes the global rollups this request needs readable, stored by an earlier request of any
     * worker or built now, and flips {@see MediaQueryState::$useMaterializedCalcRollups} so every
     * query the builder emits for this state joins them. It returns true when at least one rollup
     * is there, and the caller then invokes {@see self::cleanup()} once the request's fetching is
     * done. It returns false for a bounded projection-only field.
     *
     * @param string[] $visibleColumnKeys
     */
    public function materializeForRequest(MediaQueryState $state, array $visibleColumnKeys): bool
    {
        $derivedKeys = $this->mediaTableQueryBuilder->requiredCalculatedRollups($state, $visibleColumnKeys);
        if ($derivedKeys === []) {
            return false;
        }

        $startedAt = $this->monotonicClock->now();
        $keys = [];
        foreach ($derivedKeys as $derivedKey) {
            $statements = CalculatedFieldCatalog::materializationStatements($derivedKey);
            if ($statements !== null) {
                $keys[$derivedKey] = $derivedKey . ' ' . hash('sha256', $statements['select']);
            }
        }
        $now = null;
        $reused = 0;
        $waited = 0;
        foreach ($keys as $derivedKey => $key) {
            // Each rollup is looked up just before it is read, because storing an earlier one
            // removes the builds past the cap, which can be this one.
            $stored = $this->sharedQuerySets->find(SharedQuerySets::ROLLUP, [$key])[$key] ?? null;
            if ($stored !== null) {
                $now ??= $this->connectionChangeProbe->changeCounts();
            }
            if ($this->read($derivedKey, $stored, $now)) {
                $reused++;
                continue;
            }
            $done = $this->sharedQuerySets->alone(
                SharedQuerySets::ROLLUP,
                $key,
                function () use ($derivedKey, $key, &$waited): ?bool {
                    if ($this->read($derivedKey, $this->sharedQuerySets->find(SharedQuerySets::ROLLUP, [$key])[$key] ?? null, $this->connectionChangeProbe->changeCounts())) {
                        $waited++;

                        return true;
                    }

                    return $this->build($derivedKey, $key);
                },
                static fn(): bool => false,
            );
            if ($done === null) {
                // Soft failure: revert to the inline form. The queries stay correct; only the
                // sharing is lost.
                $this->cleanup();

                return false;
            }
        }

        if ($this->materializedKeys === []) {
            return false;
        }

        $state->useMaterializedCalcRollups = true;
        $this->logger->debug(self::materializedLine($this->materializedKeys, $reused + $waited, $waited, ($this->monotonicClock->now() - $startedAt) * 1000), LogCategory::forClass(self::class));

        return true;
    }

    /**
     * Ends the fetch: drops each rollup it filled for itself, which no count covers. The views of
     * stored rollups stay for later fetches. Idempotent; a failed drop is logged and skipped.
     */
    public function cleanup(): void
    {
        foreach ($this->requestTables as $derivedKey) {
            $this->dropTemp($derivedKey);
        }
        $this->requestTables = [];
        $this->materializedKeys = [];
    }

    /**
     * Points this connection's view of `$derivedKey` at the stored rollup when it still holds, and
     * says whether it did.
     *
     * @param array{id: int, watched: array<string, int>, meta: array<string, mixed>, read_at: int}|null $stored
     * @param array<string, array{count: int, columns: list<string>|null}>|null $now
     */
    private function read(string $derivedKey, ?array $stored, ?array $now): bool
    {
        $table = $stored === null ? null : ($stored['meta']['table'] ?? null);
        if ($stored === null || !is_string($table) || !str_starts_with($table, self::SHARED_PREFIX) || !SharedQuerySets::holds($stored['watched'], $now)) {
            return false;
        }
        $name = CalculatedFieldCatalog::materializedTableName($derivedKey);
        // A connection opened again has lost its views, and a view may read an older build, so
        // what this connection holds under the name is read rather than remembered.
        $held = $this->heldUnder($name);
        if ($held === null || $held['type'] !== 'view' || !str_contains($held['sql'], '"' . $table . '"')) {
            $this->dropTemp($derivedKey);
            if (!$this->sharedQuerySets->view($name, 'SELECT * FROM "runtime".' . SqlIdentifier::quote($table)->quoted, [], false)) {
                return false;
            }
        }
        $this->sharedQuerySets->touch($stored['id']);
        $this->connectionChangeProbe->keepTempSet($name, $stored['watched']);
        $this->materializedKeys[] = $derivedKey;

        return true;
    }

    /**
     * Builds the rollup of `$derivedKey` in a TEMP table, and stores it for every worker when a
     * count covers what it read, or keeps the TEMP table for this request alone. Returns true when
     * the request reads it, or null when a statement failed.
     */
    private function build(string $derivedKey, string $key): ?bool
    {
        $statements = CalculatedFieldCatalog::materializationStatements($derivedKey);
        if ($statements === null) {
            return false;
        }
        $name = CalculatedFieldCatalog::materializedTableName($derivedKey);
        $this->dropTemp($derivedKey);
        $before = $this->connectionChangeProbe->countsBefore();
        // The TEMP table is indexed only when this request reads it, because a stored rollup is read
        // through runtime.db's table, whose key is its index.
        if (!$this->ranAll($derivedKey, [$statements['drop'], $statements['create']])) {
            return null;
        }
        $watched = $this->connectionChangeProbe->watchedSince($before, [$statements['select']]);
        $this->materializedKeys[] = $derivedKey;
        if ($watched === null) {
            if (!$this->ranAll($derivedKey, [$statements['index']])) {
                return null;
            }
            $this->requestTables[] = $derivedKey;
            $this->connectionChangeProbe->keepTempSet($name, null);

            return true;
        }
        $id = $this->sharedQuerySets->store(
            SharedQuerySets::ROLLUP,
            $key,
            $watched,
            ['table' => ''],
            fn(int $id): bool => $this->copied($derivedKey, $name, $id),
            self::KEPT_ROLLUPS,
        );
        if ($id === null) {
            // The rollup could not be stored, so this request reads its TEMP table.
            if (!$this->ranAll($derivedKey, [$statements['index']])) {
                return null;
            }
            $this->requestTables[] = $derivedKey;
            $this->connectionChangeProbe->keepTempSet($name, $watched);

            return true;
        }
        // The request reads the stored rollup through the view, under the TEMP table's name.
        array_pop($this->materializedKeys);
        $this->dropTemp($derivedKey);
        $stored = $this->sharedQuerySets->find(SharedQuerySets::ROLLUP, [$key])[$key] ?? null;

        return $this->read($derivedKey, $stored, $this->connectionChangeProbe->changeCounts()) ? true : null;
    }

    /**
     * Runs `$statements` of `$derivedKey` up to the first failure, and drops this connection's
     * table of it when one fails. Says whether all of them ran.
     *
     * @param list<string> $statements
     */
    private function ranAll(string $derivedKey, array $statements): bool
    {
        foreach ($statements as $sql) {
            /* sql-identifier: CalculatedFieldCatalog::materializationStatements() returns its own literal DDL */
            $result = $this->sqliteStatementRunner
                ->execute($sql, [], $derivedKey, LogCategory::forClass(self::class))
                ->log($this->resultHandler, __METHOD__);
            if ($result->isFailure()) {
                $this->dropTemp($derivedKey);

                return false;
            }
        }

        return true;
    }

    /**
     * Copies the TEMP rollup `$name` of `$derivedKey` into the runtime.db table of the stored rollup
     * `$id`, inside the write {@see SharedQuerySets::store()} opens, and says whether it did.
     *
     * The table is keyed on the rollup's join columns, without a rowid, so its rows are written
     * once, in the B-tree the joins seek, rather than as a table and an index of it, which on a large
     * library takes about 40 percent off the copy and its commit. A rollup groups by exactly its join columns, so each key is one row. A TEMP table
     * that holds its rows in the order of its GROUP BY, which is the key's, adds each one to the end
     * of the B-tree, and a rollup that reads its rows in another order, such as one that takes every
     * file's count from a window over its identity, is sorted into it. A group of no key is left out, because a join on it matches no file.
     */
    private function copied(string $derivedKey, string $name, int $id): bool
    {
        $category = LogCategory::forClass(self::class);
        $read = $this->sqliteStatementRunner->fetchAll(
            "SELECT name, type FROM pragma_table_info(:name, 'temp') ORDER BY cid",
            [':name' => [$name, SQLITE3_TEXT]],
            'rollup columns',
            $category,
        )->log($this->resultHandler, __METHOD__);
        $keys = CalculatedFieldCatalog::rollupKeyColumns($derivedKey);
        if ($read->isFailure() || $read->getValue() === [] || $keys === '') {
            return false;
        }
        $columns = [];
        foreach ($read->getValue() as $column) {
            $type = RowCast::string($column['type'] ?? null);
            $columns[] = SqlIdentifier::quote(RowCast::string($column['name'] ?? null))->quoted . (preg_match('/^[A-Za-z]+$/', $type) === 1 ? ' ' . $type : '');
        }
        $table = self::sharedTable($derivedKey, $id);
        $quoted = '"runtime".' . SqlIdentifier::quote($table)->quoted;
        $keyed = implode(' AND ', array_map(static fn(string $column): string => $column . ' IS NOT NULL', explode(', ', $keys)));
        foreach ([
            'CREATE TABLE ' . $quoted . ' (' . implode(', ', $columns) . ', PRIMARY KEY (' . $keys . ')) WITHOUT ROWID',
            'INSERT INTO ' . $quoted . ' SELECT * FROM temp.' . SqlIdentifier::quote($name)->quoted . ' WHERE ' . $keyed,
            'UPDATE "runtime"."cache_query_sets" SET meta_json = json_object(\'table\', ' . "'" . $table . "'" . ') WHERE id = ' . $id,
        ] as $sql) {
            /* sql-identifier: the table and column names are this class's prefix, a catalog key, an integer, and the TEMP table's own columns, quoted through SqlIdentifier */
            if ($this->sqliteStatementRunner->execute($sql, [], 'store rollup ' . $derivedKey, $category)->log($this->resultHandler, __METHOD__)->isFailure()) {
                return false;
            }
        }

        return true;
    }

    /** The name of the runtime.db table of the stored rollup `$id` of `$derivedKey`. */
    private static function sharedTable(string $derivedKey, int $id): string
    {
        return self::SHARED_PREFIX . $derivedKey . '_' . $id;
    }

    /** Drops this connection's TEMP table or view of `$derivedKey`, and forgets it. */
    private function dropTemp(string $derivedKey): void
    {
        $name = CalculatedFieldCatalog::materializedTableName($derivedKey);
        $this->connectionChangeProbe->forgetTempSet($name);
        $held = $this->heldUnder($name);
        if ($held === null) {
            return;
        }
        /* sql-identifier: the name is a catalog key under this class's prefix, quoted through SqlIdentifier */
        $this->sqliteStatementRunner
            ->execute('DROP ' . ($held['type'] === 'view' ? 'VIEW' : 'TABLE') . ' IF EXISTS ' . SqlIdentifier::quote('temp.' . $name)->quoted, [], 'cleanup ' . $derivedKey, LogCategory::forClass(self::class))
            ->log($this->resultHandler, __METHOD__);
    }

    /**
     * What this connection holds under `$name`, a TEMP table or a view with its SQL, or null.
     *
     * @return array{type: string, sql: string}|null
     */
    private function heldUnder(string $name): ?array
    {
        $row = $this->sqliteStatementRunner->fetchOne(
            "SELECT type, sql FROM temp.sqlite_master WHERE name = :name AND type IN ('table', 'view')",
            [':name' => [$name, SQLITE3_TEXT]],
            'rollup held on this connection',
            LogCategory::forClass(self::class),
        )->log($this->resultHandler, __METHOD__);
        $value = $row->isSuccess() ? $row->getValue() : null;

        return $value === null ? null : ['type' => RowCast::string($value['type'] ?? null), 'sql' => RowCast::string($value['sql'] ?? null)];
    }

    /**
     * The line of the rollups materialized, how many were found stored, and how many after a wait.
     *
     * @param list<string> $keys
     */
    private static function materializedLine(array $keys, int $stored, int $waited, float $milliseconds): string
    {
        return sprintf(
            'Materialized %s (%s), %s of them found stored, %s after waiting for another worker, in %.1fms.',
            CountFormatter::withNoun(count($keys), 'rollup', 'rollups'),
            implode(', ', $keys),
            CountFormatter::format($stored),
            CountFormatter::format($waited),
            $milliseconds,
        );
    }
}
