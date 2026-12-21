<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;

/**
 * Re-runs `ANALYZE` so the query planner chooses plans from what the database holds now
 * rather than from what it held when the last migration ran, then makes the connections that
 * are already open reload it.
 *
 * It analyzes one table at a time, because `ANALYZE` holds the write lock for its whole
 * duration and a bare `ANALYZE` is one uninterruptible hold over the entire database. It
 * clears `PRAGMA analysis_limit` rather than trusting the connection default, and it does not
 * use `PRAGMA optimize`, which samples and skips tables the connection has not queried.
 *
 * `ANALYZE` does not move the schema cookie, so a connection that is already open keeps the
 * statistics it read at open time. Under FrankenPHP worker mode those workers never recycle,
 * so this moves each schema's cookie with a throwaway DDL pair in one transaction.
 *
 * It owns no cadence. The `maintenance` schedule triggers it as one step of the
 * Prune History and Logs task, and {@see \App\Tasks\System\DatabaseOptimizeSystemTask}
 * runs it last, because `VACUUM` does not touch `sqlite_stat1`.
 *
 * Measurements, the rejected alternatives and the reasoning are in docs/PLANNER_STATISTICS.md.
 */
class PlannerStatisticsRefresher
{
    /**
     * The throwaway table whose creation and removal moves a schema's cookie. It is named
     * for what it is, so a copy found in a database is self-explanatory rather than
     * alarming. That can only happen if a process died between the two statements, which
     * the transaction is there to prevent.
     */
    public const string BUMP_TABLE = '__planner_stats_bump';

    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;
    private readonly SqliteTransactionRunner $transactionRunner;

    public function __construct(
        MainDatabase                  $mainDatabase,
        SqliteRunnerFactory              $sqliteRunnerFactory,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler   $resultHandler,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $this->db,
            $this->logger,
            SqliteRetryPolicy::defaultWrite(),
        );
        $this->transactionRunner = $sqliteRunnerFactory->createTransactionRunner(
            $this->db,
            $this->logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * Rebuild `sqlite_stat1` table by table across every attached schema, then move each
     * schema's cookie so open connections reload it.
     *
     * @return Result<int> number of `sqlite_stat1` rows the refresh left behind
     */
    public function run(): Result
    {
        // Zero means no cap. It is set explicitly rather than trusting the connection's
        // default, because V61 was entirely about an inherited bound nobody expected to be
        // there.
        if ($this->db->exec('PRAGMA analysis_limit = 0;') === false) {
            return Result::databaseFailure(
                'Could not clear analysis_limit: ' . $this->db->lastErrorMsg(),
            )->withCategory(LogCategory::forClass(self::class));
        }

        $schemasResult = $this->schemas();
        if ($schemasResult->isFailure()) {
            return $schemasResult;
        }
        $schemas = $schemasResult->getValue();

        $startedAt = hrtime(true);
        $analyzed = 0;
        $longestMs = 0;
        $longestName = '';

        foreach ($schemas as $schema) {
            $tablesResult = $this->tablesOf($schema);
            if ($tablesResult->isFailure()) {
                return $tablesResult;
            }

            foreach ($tablesResult->getValue() as $table) {
                $tableStartedAt = hrtime(true);
                $analyzeResult = $this->sqliteStatementRunner->execute(
                    'ANALYZE ' . SqlIdentifier::quote($schema) . '.' . SqlIdentifier::quote($table),
                    [],
                    'analyzeTable',
                    LogCategory::forClass(self::class),
                );
                if ($analyzeResult->isFailure()) {
                    return $analyzeResult;
                }

                $tableMs = (int) round((hrtime(true) - $tableStartedAt) / 1_000_000);
                if ($tableMs > $longestMs) {
                    $longestMs = $tableMs;
                    $longestName = $schema . '.' . $table;
                }
                $analyzed++;
            }
        }

        $elapsedMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);

        foreach ($schemas as $schema) {
            $forgetResult = $this->forgetEmptyStatistics($schema);
            if ($forgetResult->isFailure()) {
                return $forgetResult;
            }
            $bumpResult = $this->bumpSchemaCookie($schema);
            if ($bumpResult->isFailure()) {
                return $bumpResult;
            }
        }

        // A row count is the one cheap check that the statistics landed. ANALYZE reports
        // success on a connection that wrote nothing, which is how V60 came to report 151
        // rows of wrong numbers.
        $rows = $this->countStatRows($schemas);

        $this->logger->debug(sprintf(
            'Refreshed query-planner statistics: %s from %s in %d ms'
            . ' (longest single lock hold %d ms on %s); bumped the schema cookie of %s.',
            CountFormatter::withNoun($rows, 'index row', 'index rows'),
            CountFormatter::withNoun($analyzed, 'table', 'tables'),
            $elapsedMs,
            $longestMs,
            $longestName === '' ? 'none' : LogText::name($longestName),
            CountFormatter::withNoun(count($schemas), 'schema', 'schemas'),
        ), LogCategory::forClass(self::class));

        // This reads under the step's own label in the task monitor, which already says
        // "Query planner statistics", so it does not repeat the label.
        return Result::successWithInt(
            $rows,
            sprintf('Recorded %s from %s in %d ms.', CountFormatter::withNoun($rows, 'index row', 'index rows'), CountFormatter::withNoun($analyzed, 'table', 'tables'), $elapsedMs),
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Analyze each `main` table that has outgrown its statistics, then move the cookie when
     * one was analyzed.
     *
     * A table has outgrown them when it holds at least `$minimumRows` rows and either has no
     * `sqlite_stat1` row or holds `$growthFactor` times the rows its row records. `MAX(rowid)`
     * bounds the row count from above, so a table that cannot have grown that far costs one
     * seek, and every count stops at the threshold it tests. A virtual table records nothing
     * and is skipped. A table also qualifies when one of its indexes records every row under
     * one value while it now holds two, see {@see tablesWithCollapsedIndexes()}.
     *
     * @return Result<list<string>> the tables analyzed
     */
    public function refreshOutgrown(int $minimumRows, int $growthFactor): Result
    {
        $startedAt = hrtime(true);
        $recordedResult = $this->recordedRowCounts();
        if ($recordedResult->isFailure()) {
            return $recordedResult;
        }
        $recorded = $recordedResult->getValue();

        $tablesResult = $this->sqliteStatementRunner->fetchAll(
            "SELECT name, COALESCE(sql, '') AS sql FROM main.sqlite_master"
            . " WHERE type = :type AND name NOT LIKE 'sqlite_%' ORDER BY name",
            [':type' => ['table', SQLITE3_TEXT]],
            'refreshOutgrown.tables',
            LogCategory::forClass(self::class),
        );
        if ($tablesResult->isFailure()) {
            return $tablesResult;
        }

        $outgrown = [];
        foreach ($tablesResult->getValue() as $row) {
            $table = Cast::toString($row['name'] ?? '');
            $definition = strtoupper(Cast::toString($row['sql'] ?? ''));
            if ($table === '' || str_starts_with($definition, 'CREATE VIRTUAL TABLE')) {
                continue;
            }

            $threshold = isset($recorded[$table]) ? max($minimumRows, $recorded[$table] * $growthFactor) : $minimumRows;
            $reachedResult = $this->reachesRowCount($table, $threshold, !str_contains($definition, 'WITHOUT ROWID'));
            if ($reachedResult->isFailure()) {
                return $reachedResult;
            }
            if ($reachedResult->getValue()) {
                $outgrown[] = $table;
            }
        }

        $collapsedResult = $this->tablesWithCollapsedIndexes($minimumRows);
        if ($collapsedResult->isFailure()) {
            return $collapsedResult;
        }
        $outgrown = array_values(array_unique([...$outgrown, ...$collapsedResult->getValue()]));
        sort($outgrown);

        if ($outgrown === []) {
            return Result::successWithArray([], 'No table has outgrown its planner statistics.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        if ($this->db->exec('PRAGMA analysis_limit = 0;') === false) {
            return Result::databaseFailure('Could not clear analysis_limit: ' . $this->db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }
        foreach ($outgrown as $table) {
            $analyzeResult = $this->sqliteStatementRunner->execute(
                'ANALYZE main.' . SqlIdentifier::quote($table),
                [],
                'refreshOutgrown.analyze',
                LogCategory::forClass(self::class),
            );
            if ($analyzeResult->isFailure()) {
                return $analyzeResult;
            }
        }
        $forgetResult = $this->forgetEmptyStatistics('main');
        if ($forgetResult->isFailure()) {
            return $forgetResult;
        }
        $bumpResult = $this->bumpSchemaCookie('main');
        if ($bumpResult->isFailure()) {
            return $bumpResult;
        }

        return Result::successWithArray($outgrown, sprintf(
            'Refreshed planner statistics for %s, which had outgrown them, in %d ms.',
            implode(', ', $outgrown),
            (int) round((hrtime(true) - $startedAt) / 1_000_000),
        ), LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The `main` tables with an index whose statistics record every row under one value while
     * the index now holds two.
     *
     * Such statistics were taken while the column was empty, and a later write filled it
     * without adding rows, so the growth rule never sees it. The merge fills `media_titles`'
     * MusicBrainz ids that way, and the planner then read the whole table once per title
     * where it would seek the index. A partial or expression index is passed by, because its
     * rows are not the column's. Each check stops at the index's second value.
     *
     * @return Result<list<string>>
     */
    private function tablesWithCollapsedIndexes(int $minimumRows): Result
    {
        $presentResult = $this->sqliteStatementRunner->fetchScalarInt(
            'SELECT count(*) FROM main.sqlite_master WHERE type = :type AND name = :name',
            [':type' => ['table', SQLITE3_TEXT], ':name' => ['sqlite_stat1', SQLITE3_TEXT]],
            'collapsedIndexes.present',
            LogCategory::forClass(self::class),
        );
        if ($presentResult->isFailure() || $presentResult->getValue() === 0) {
            return $presentResult->isFailure() ? $presentResult : Result::successWithArray([]);
        }

        $statsResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT s.tbl, s.idx, s.stat FROM main.sqlite_stat1 s
               JOIN main.sqlite_master m ON m.type = :type AND m.name = s.idx AND m.tbl_name = s.tbl
              WHERE s.idx IS NOT NULL ORDER BY s.tbl, s.idx',
            [':type' => ['index', SQLITE3_TEXT]],
            'collapsedIndexes.stats',
            LogCategory::forClass(self::class),
        );
        if ($statsResult->isFailure()) {
            return $statsResult;
        }

        $tables = [];
        foreach ($statsResult->getValue() as $row) {
            $table = Cast::toString($row['tbl'] ?? '');
            $index = Cast::toString($row['idx'] ?? '');
            $numbers = explode(' ', Cast::toString($row['stat'] ?? ''));
            $rows = (int) ($numbers[0] ?? 0);
            if (isset($tables[$table]) || $rows < $minimumRows || (int) ($numbers[1] ?? 0) < $rows) {
                continue;
            }
            $columnResult = $this->sqliteStatementRunner->fetchAll(
                "SELECT x.name, l.partial FROM pragma_index_xinfo(:idx, 'main') x
                   JOIN pragma_index_list(:tbl, 'main') l ON l.name = :idx
                  WHERE x.key = 1 ORDER BY x.seqno LIMIT 1",
                [':idx' => [$index, SQLITE3_TEXT], ':tbl' => [$table, SQLITE3_TEXT]],
                'collapsedIndexes.column',
                LogCategory::forClass(self::class),
            );
            if ($columnResult->isFailure()) {
                return $columnResult;
            }
            $column = Cast::toString($columnResult->getValue()[0]['name'] ?? '');
            if ($column === '' || Cast::toInt($columnResult->getValue()[0]['partial'] ?? 1) !== 0) {
                continue;
            }
            $valuesResult = $this->sqliteStatementRunner->fetchScalarInt(
                'SELECT count(*) FROM (SELECT DISTINCT ' . SqlIdentifier::quote($column) . ' FROM main.' . SqlIdentifier::quote($table)
                . ' INDEXED BY ' . SqlIdentifier::quote($index) . ' LIMIT 2)',
                [],
                'collapsedIndexes.values',
                LogCategory::forClass(self::class),
            );
            if ($valuesResult->isFailure()) {
                return $valuesResult;
            }
            if ($valuesResult->getValue() > 1) {
                $tables[$table] = true;
            }
        }

        return Result::successWithArray(array_keys($tables));
    }

    /**
     * Deletes the `sqlite_stat1` rows of `$schema` that record no rows. `ANALYZE` of an empty
     * table writes a zero count for each partial index on it, and the planner then takes a
     * scan of that index as free after the table fills. With no row it assumes a large index.
     * This connection then reloads the statistics, because it keeps the zero counts it loaded.
     *
     * @return Result<int> the rows deleted
     */
    private function forgetEmptyStatistics(string $schema): Result
    {
        $presentResult = $this->sqliteStatementRunner->fetchScalarInt(
            'SELECT count(*) FROM ' . SqlIdentifier::quote($schema) . '.sqlite_master WHERE type = :type AND name = :name',
            [':type' => ['table', SQLITE3_TEXT], ':name' => ['sqlite_stat1', SQLITE3_TEXT]],
            'forgetEmptyStatistics.present',
            LogCategory::forClass(self::class),
        );
        if ($presentResult->isFailure()) {
            return $presentResult;
        }
        if ($presentResult->getValue() === 0) {
            return Result::successWithInt(0, '', LogLevel::Debug);
        }

        $deleteResult = $this->sqliteStatementRunner->execute(
            'DELETE FROM ' . SqlIdentifier::quote($schema) . '.sqlite_stat1 WHERE CAST(stat AS INTEGER) = 0',
            [],
            'forgetEmptyStatistics.delete',
            LogCategory::forClass(self::class),
        );
        if ($deleteResult->isFailure()) {
            return $deleteResult;
        }
        $forgotten = $this->db->changes();

        $reloadResult = $this->sqliteStatementRunner->execute(
            'ANALYZE ' . SqlIdentifier::quote($schema) . '.sqlite_schema',
            [],
            'forgetEmptyStatistics.reload',
            LogCategory::forClass(self::class),
        );
        if ($reloadResult->isFailure()) {
            return $reloadResult;
        }

        return Result::successWithInt($forgotten, '', LogLevel::Debug);
    }

    /**
     * The row count `sqlite_stat1` records for each `main` table, which is the leading number
     * of any of its rows. A table with no row is absent, as every table is before the first
     * `ANALYZE` and an empty table is after it.
     *
     * @return Result<array<string, int>>
     */
    private function recordedRowCounts(): Result
    {
        $presentResult = $this->sqliteStatementRunner->fetchScalarInt(
            'SELECT count(*) FROM main.sqlite_master WHERE type = :type AND name = :name',
            [':type' => ['table', SQLITE3_TEXT], ':name' => ['sqlite_stat1', SQLITE3_TEXT]],
            'recordedRowCounts.present',
            LogCategory::forClass(self::class),
        );
        if ($presentResult->isFailure()) {
            return $presentResult;
        }
        if ($presentResult->getValue() < 1) {
            return Result::successWithArray([], 'No statistics are recorded.', LogLevel::Debug);
        }

        $rowsResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT tbl, MAX(CAST(stat AS INTEGER)) AS row_count FROM main.sqlite_stat1 GROUP BY tbl',
            [],
            'recordedRowCounts.rows',
            LogCategory::forClass(self::class),
        );
        if ($rowsResult->isFailure()) {
            return $rowsResult;
        }

        $counts = [];
        foreach ($rowsResult->getValue() as $row) {
            if (($row['row_count'] ?? null) !== null) {
                $counts[Cast::toString($row['tbl'] ?? '')] = Cast::toInt($row['row_count']);
            }
        }

        return Result::successWithArray($counts, 'Read ' . CountFormatter::withNoun(count($counts), 'recorded row count', 'recorded row counts') . '.', LogLevel::Debug);
    }

    /**
     * Whether a `main` table holds at least `$threshold` rows. A rowid table whose largest
     * rowid is below the threshold cannot, which answers without counting.
     *
     * @return Result<bool>
     */
    private function reachesRowCount(string $table, int $threshold, bool $hasRowid): Result
    {
        if ($hasRowid) {
            $maxResult = $this->sqliteStatementRunner->fetchScalarInt(
                'SELECT COALESCE(MAX(rowid), 0) FROM main.' . SqlIdentifier::quote($table),
                [],
                'reachesRowCount.maxRowid',
                LogCategory::forClass(self::class),
            );
            if ($maxResult->isFailure()) {
                return $maxResult;
            }
            if ($maxResult->getValue() < $threshold) {
                return Result::successWithBool(false, '', LogLevel::Debug);
            }
        }

        $countResult = $this->sqliteStatementRunner->fetchScalarInt(
            'SELECT count(*) FROM (SELECT 1 FROM main.' . SqlIdentifier::quote($table) . ' LIMIT :threshold)',
            [':threshold' => [$threshold, SQLITE3_INTEGER]],
            'reachesRowCount.count',
            LogCategory::forClass(self::class),
        );
        if ($countResult->isFailure()) {
            return $countResult;
        }

        return Result::successWithBool($countResult->getValue() >= $threshold, '', LogLevel::Debug);
    }

    /**
     * Every attached schema worth analyzing: `main`, plus `runtime` when it is attached.
     *
     * `temp` is skipped. It holds only this connection's own temporary objects, no other
     * connection can see it, and it disappears when the connection closes.
     *
     * @return Result<list<string>>
     */
    private function schemas(): Result
    {
        $listResult = $this->sqliteStatementRunner->fetchAll(
            'PRAGMA database_list',
            [],
            'schemas',
            LogCategory::forClass(self::class),
        );
        if ($listResult->isFailure()) {
            return $listResult;
        }

        $schemas = [];
        foreach ($listResult->getValue() as $row) {
            $name = Cast::toString($row['name'] ?? '');
            if ($name !== '' && $name !== 'temp') {
                $schemas[] = $name;
            }
        }

        return Result::successWithArray($schemas, 'Found ' . CountFormatter::withNoun(count($schemas), 'schema', 'schemas') . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The analyzable tables of one schema, which is everything but SQLite's own `sqlite_*`
     * objects. `ANALYZE` neither needs nor accepts those.
     *
     * @return Result<list<string>>
     */
    private function tablesOf(string $schema): Result
    {
        $tablesResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT name FROM ' . SqlIdentifier::quote($schema) . '.sqlite_master'
            . " WHERE type = :type AND name NOT LIKE 'sqlite_%' ORDER BY name",
            [':type' => ['table', SQLITE3_TEXT]],
            'tablesOf',
            LogCategory::forClass(self::class),
        );
        if ($tablesResult->isFailure()) {
            return $tablesResult;
        }

        $tables = [];
        foreach ($tablesResult->getValue() as $row) {
            $name = Cast::toString($row['name'] ?? '');
            if ($name !== '') {
                $tables[] = $name;
            }
        }

        return Result::successWithArray($tables, 'Found ' . CountFormatter::withNoun(count($tables), 'table', 'tables') . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Move one schema's cookie, so every connection already holding that schema reloads it
     * along with the statistics just written.
     *
     * Both statements run in one transaction. A process that died between them would
     * otherwise leave the table behind, and the next run's `CREATE` would fail on it. A
     * rollback undoes the cookie change too, which is the correct outcome, because nothing
     * was refreshed for anyone to notice.
     *
     * @return Result<int>
     */
    private function bumpSchemaCookie(string $schema): Result
    {
        $table = SqlIdentifier::quote($schema) . '.' . SqlIdentifier::quote(self::BUMP_TABLE);
        $run = $schema === RuntimeDatabase::SCHEMA_ALIAS
            ? fn(callable $operation, string $context): mixed
                => $this->transactionRunner->runImmediateOn(RuntimeDatabase::SCHEMA_ALIAS, 'job_logs', $operation, $context)
            : $this->transactionRunner->runImmediate(...);

        /** @var bool $committed */
        $committed = $run(
            function () use ($table): bool {
                /* sql-identifier: the schema and the table are quoted through SqlIdentifier above */
                if ($this->db->exec('CREATE TABLE ' . $table . ' (x)') === false) {
                    $this->logger->error(
                        'Could not create the cookie-bump table: ' . $this->db->lastErrorMsg(),
                        LogCategory::forClass(self::class),
                    );

                    return false;
                }
                /* sql-identifier: the schema and the table are quoted through SqlIdentifier above */
                if ($this->db->exec('DROP TABLE ' . $table) === false) {
                    $this->logger->error(
                        'Could not drop the cookie-bump table: ' . $this->db->lastErrorMsg(),
                        LogCategory::forClass(self::class),
                    );

                    return false;
                }

                return true;
            },
            'PlannerStatisticsRefresher::bumpSchemaCookie(' . $schema . ')',
        ) === true;

        if (!$committed) {
            return Result::databaseFailure(sprintf(
                'Statistics for "%s" were written but its schema cookie could not be moved,'
                . ' so connections already open will keep planning from the old numbers.',
                $schema,
            ))->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt(1, 'Bumped the cookie of "' . $schema . '".', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Total `sqlite_stat1` rows over the schemas that were analyzed.
     *
     * A schema whose `sqlite_stat1` does not exist contributes nothing rather than failing
     * the refresh. ANALYZE creates the table only where there was something to record, and
     * an empty schema is not an error.
     *
     * @param list<string> $schemas
     */
    private function countStatRows(array $schemas): int
    {
        $total = 0;

        foreach ($schemas as $schema) {
            $presentResult = $this->sqliteStatementRunner->fetchScalarInt(
                'SELECT count(*) FROM ' . SqlIdentifier::quote($schema) . '.sqlite_master'
                . ' WHERE type = :type AND name = :name',
                [':type' => ['table', SQLITE3_TEXT], ':name' => ['sqlite_stat1', SQLITE3_TEXT]],
                'countStatRows.present',
                LogCategory::forClass(self::class),
            );
            if ($presentResult->isFailure() || $presentResult->getValue() < 1) {
                continue;
            }

            $countedResult = $this->sqliteStatementRunner->fetchScalarInt(
                'SELECT count(*) FROM ' . SqlIdentifier::quote($schema) . '.sqlite_stat1',
                [],
                'countStatRows.rows',
                LogCategory::forClass(self::class),
            );
            if ($countedResult->isFailure()) {
                $this->resultHandler->log($countedResult, __METHOD__);

                continue;
            }

            $total += $countedResult->getValue();
        }

        return $total;
    }
}
