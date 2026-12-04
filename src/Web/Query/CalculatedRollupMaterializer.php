<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\MainDatabase;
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
 * Materializes the calculated-field global rollups a request references into
 * per-connection TEMP tables, before the request's queries run. A projection-only
 * field on a bounded physical-sort page groups the page's own rows and does not
 * reach this service.
 *
 * A derived rollup is a whole-library GROUP BY costing 0.7 to 2.5 s each on the live
 * library. One folder-view page load references it from the group-count query, the
 * group-structure query and one slice query per visible directory, so re-running the
 * identical rollup each time measured 7.7 s per cold page for one title-count filter.
 * Materialized once, at about 0.7 s with an index on the join key, the same page costs
 * one rollup, and each slice query drops from about 1.3 s to under a millisecond.
 *
 * The TEMP tables live on this worker's SQLite connection. A rollup whose statement reads only
 * tables and columns that `app_table_changes` counts is kept for later fetches and later requests
 * while none of those counts moved, see {@see ConnectionChangeProbe::watchedSince()}, so the
 * several fetches of one Folder view request, its next page, and a return to the same filter all
 * read the one rollup, and a commit to any other table, such as the background runner's, keeps
 * it. The probe is told the counts each kept rollup was filled at, so a filter set, a count, or a
 * Folder view order that reads the rollup is kept on them too. At most
 * {@see self::KEPT_ROLLUPS} rollups are kept, and the one used longest ago gives up its place. A
 * rollup no count covers is dropped in {@see self::cleanup()} when the fetch completes, so no
 * later request reads it.
 *
 * Failure is soft. When a DDL statement fails, the tables are dropped and the state flag stays
 * false, so every query falls back to the inline GROUP BY form, which is correct and slower.
 */
class CalculatedRollupMaterializer
{
    /** How many rollups a worker keeps between requests. Each is one row per group of the library. */
    private const int KEPT_ROLLUPS = 4;

    private readonly SqliteStatementRunner $sqliteStatementRunner;

    /**
     * The rollups on this connection, least recently used first, each with the change counts it
     * was filled at, or null when no count covers what it read.
     *
     * @var array<string, array<string, int>|null>
     */
    private array $kept = [];

    /** @var list<string> Derived keys the open fetch reads, which cleanup() releases. */
    private array $materializedKeys = [];

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        MainDatabase                         $mainDatabase,
        SqliteRunnerFactory                     $sqliteRunnerFactory,
        private readonly LoggerInterface        $logger,
        private readonly ResultHandler          $resultHandler,
        private readonly MediaTableQueryBuilder $mediaTableQueryBuilder,
        private readonly ConnectionChangeProbe  $connectionChangeProbe,
    ) {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $this->logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * Creates the TEMP global-rollup tables this request needs, or reuses those an earlier fetch
     * kept, and flips {@see MediaQueryState::$useMaterializedCalcRollups} so every query the
     * builder emits for this state joins them. It returns true when at least one rollup is
     * there, and the caller then invokes {@see self::cleanup()} once the request's fetching is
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
        $present = $this->presentTables();
        $reused = 0;
        foreach ($derivedKeys as $derivedKey) {
            $statements = CalculatedFieldCatalog::materializationStatements($derivedKey);
            if ($statements === null) {
                continue;
            }
            $watched = $this->kept[$derivedKey] ?? null;
            if ($watched !== null && isset($present[CalculatedFieldCatalog::materializedTableName($derivedKey)]) && $this->connectionChangeProbe->stillCounted($watched)) {
                unset($this->kept[$derivedKey]);
                $this->kept[$derivedKey] = $watched;
                $this->materializedKeys[] = $derivedKey;
                $reused++;
                continue;
            }
            $this->forget($derivedKey);

            $before = $this->connectionChangeProbe->countsBefore();
            foreach ([$statements['drop'], $statements['create'], $statements['index']] as $sql) {
                /* sql-identifier: CalculatedFieldCatalog::materializationStatements() returns its own literal DDL */
                $result = $this->sqliteStatementRunner
                    ->execute($sql, [], $derivedKey, LogCategory::forClass(self::class))
                    ->log($this->resultHandler, __METHOD__);
                if ($result->isFailure()) {
                    // Soft failure: revert to the inline form. The queries stay correct;
                    // only the sharing is lost.
                    $this->forget($derivedKey);
                    $this->cleanup();
                    return false;
                }
            }
            $watched = $this->connectionChangeProbe->watchedSince($before, [$statements['select']]);
            $this->connectionChangeProbe->keepTempSet(CalculatedFieldCatalog::materializedTableName($derivedKey), $watched);
            $this->kept[$derivedKey] = $watched;
            $this->materializedKeys[] = $derivedKey;
        }
        $this->keepFew();

        if ($this->materializedKeys === []) {
            return false;
        }

        $state->useMaterializedCalcRollups = true;
        $this->logger->debug(sprintf(
            'Materialized %s rollup(s) (%s), %s of them kept from earlier, in %.1fms.',
            CountFormatter::format(count($this->materializedKeys)),
            implode(', ', $this->materializedKeys),
            CountFormatter::format($reused),
            ($this->monotonicClock->now() - $startedAt) * 1000,
        ), LogCategory::forClass(self::class));

        return true;
    }

    /**
     * Ends the fetch: drops each rollup it read that no count covers, and keeps the others for
     * later fetches. Idempotent; a failed drop is logged and skipped, and a later materialization
     * drops-if-exists anyway, so a leftover can never serve stale data.
     */
    public function cleanup(): void
    {
        foreach ($this->materializedKeys as $derivedKey) {
            if (($this->kept[$derivedKey] ?? null) === null) {
                $this->forget($derivedKey);
            }
        }

        $this->materializedKeys = [];
    }

    /** Drops the rollups used longest ago past {@see self::KEPT_ROLLUPS}, never one the open fetch reads. */
    private function keepFew(): void
    {
        foreach (array_keys($this->kept) as $derivedKey) {
            if (count($this->kept) <= self::KEPT_ROLLUPS) {
                return;
            }
            if (!in_array($derivedKey, $this->materializedKeys, true)) {
                $this->forget($derivedKey);
            }
        }
    }

    /** Drops a rollup's table and forgets it. */
    private function forget(string $derivedKey): void
    {
        unset($this->kept[$derivedKey]);
        $statements = CalculatedFieldCatalog::materializationStatements($derivedKey);
        if ($statements === null) {
            return;
        }
        $this->connectionChangeProbe->forgetTempSet(CalculatedFieldCatalog::materializedTableName($derivedKey));
        /* sql-identifier: CalculatedFieldCatalog::materializationStatements() returns its own literal DDL */
        $this->sqliteStatementRunner
            ->execute($statements['drop'], [], 'cleanup ' . $derivedKey, LogCategory::forClass(self::class))
            ->log($this->resultHandler, __METHOD__);
    }

    /**
     * The rollup tables on this connection by name. A connection that was opened again has lost
     * them, and a kept rollup that is gone is filled again. A failed read names none.
     *
     * @return array<string, true>
     */
    private function presentTables(): array
    {
        if ($this->kept === []) {
            return [];
        }
        $rows = $this->sqliteStatementRunner
            ->fetchAll(
                "SELECT name FROM temp.sqlite_master WHERE type = 'table' AND name GLOB :pattern",
                [':pattern' => [CalculatedFieldCatalog::materializedTableName('') . '*', SQLITE3_TEXT]],
                'kept rollups',
                LogCategory::forClass(self::class),
            )
            ->log($this->resultHandler, __METHOD__);
        $present = [];
        foreach ($rows->isSuccess() ? $rows->getValue() : [] as $row) {
            $present[RowCast::string($row['name'] ?? null)] = true;
        }

        return $present;
    }
}
