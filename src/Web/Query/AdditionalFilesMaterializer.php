<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Config\SettingsRegistry;
use App\Core\Database\BuiltQuery;
use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\MediaTable\Presets\AdditionalFiles;
use App\Web\Models\MediaQueryState;

/**
 * Materializes a filter's matches once for requests that show additional files.
 * Per-connection TEMP tables share membership across counts, pages and folder queries.
 *
 * When {@see ConnectionChangeProbe} reports a database change, a kept set whose statements read
 * only tables and columns that `app_table_changes` counts, or TEMP filter sets kept on such counts,
 * is kept while none of those counts moved, so a scan's or a task's commit to any other table keeps
 * it, and every other set is dropped. A connection that was opened again has lost its TEMP tables,
 * so every set is dropped then. See docs/FILTERS.md "Kept match sets".
 *
 * @phpstan-type KeptMatchSet = array{slot: int, groups: string, items: string|null, untitled: bool, groups_count: int, matches: int, watched: array<string, int>|null}
 */
class AdditionalFilesMaterializer
{
    /** Table-name prefix shared by every kept set's tables. */
    public const string TABLE_PREFIX = 'tbr_additional_files_';

    private readonly SqliteStatementRunner $sqliteStatementRunner;

    /**
     * Kept sets by key, least recently used first. `slot` numbers the set's table names, and
     * `watched` holds the change counts of what the set's statements read, read before the fill,
     * or null when no count covers one of those reads.
     *
     * @var array<string, KeptMatchSet>
     */
    private array $keptSets = [];

    /** The key of the set the open request reads, or null. */
    private ?string $requestKey = null;

    private bool $requestOpen = false;

    /** The data version {@see self::openRequest()} read, which every kept set was filled at or after. */
    private ?int $dataVersion = null;

    /** This connection's change count when {@see self::closeRequest()} last released the kept sets. */
    private ?int $totalChanges = null;

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
        private readonly MediaTableQueryBuilder $mediaTableQueryBuilder,
        private readonly ConnectionChangeProbe $connectionChangeProbe,
    ) {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $this->logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * Starts a request, and drops each kept set that no longer holds when the database changed
     * since {@see self::closeRequest()} released them. A fetch calls it before its own TEMP writes,
     * because they move this connection's change count too.
     */
    public function openRequest(): void
    {
        $this->requestOpen = true;
        $this->requestKey = null;

        $marks = $this->connectionChangeProbe->read(self::TABLE_PREFIX);
        if ($marks === null) {
            $this->dataVersion = null;
            $this->dropKeptSets();
            return;
        }

        if ($marks->changedSince($this->dataVersion, $this->totalChanges, $this->keptTableCount())) {
            $this->keepWhatHolds($marks->tables);
        }
        $this->dataVersion = $marks->dataVersion;
    }

    /**
     * Keeps each set whose change counts have not moved, and drops the rest. A connection that was
     * opened again, or a TEMP table no set records, which a failed drop leaves and which would fail
     * the count every time, drops every set.
     */
    private function keepWhatHolds(int $tables): void
    {
        $sets = count($this->keptSets);
        if ($this->dataVersion === null || $tables !== $this->keptTableCount()) {
            if ($sets > 0 || $tables > 0) {
                $this->dropKeptSets();
            }
        } else {
            foreach ($this->keptSets as $key => $set) {
                if (!$this->connectionChangeProbe->stillCounted($set['watched'])) {
                    $this->dropTables($set['slot']);
                    unset($this->keptSets[$key]);
                }
            }
        }
        $dropped = $sets - count($this->keptSets);
        if ($dropped > 0) {
            $this->logger->debug(sprintf(
                'Additional files dropped %s of %s kept match sets, because the database changed.',
                CountFormatter::format($dropped),
                CountFormatter::format($sets),
            ), LogCategory::forClass(self::class));
        }
    }

    /**
     * The copy of `$state` the request's statements run in, which tests membership in a kept
     * set or in one this call filled, or null when Additional files does not apply. The caller
     * calls {@see self::closeRequest()} once its fetching is done.
     */
    public function materializeForRequest(MediaQueryState $state): ?MediaQueryState
    {
        if (!$state->additionalFilesApplies()) {
            return null;
        }
        if (!$this->requestOpen) {
            $this->openRequest();
        }

        $startedAt = $this->monotonicClock->now();
        $match = $state->filterMatchState();
        $matchSet = $this->mediaTableQueryBuilder->buildFilterMatchSetQuery($match);
        $key = self::setKey($state->additionalFiles, $match, $matchSet);

        $set = $this->keptSets[$key] ?? null;
        $reused = $set !== null;
        if ($set !== null) {
            unset($this->keptSets[$key]);
        } else {
            $set = $this->fill($state->additionalFiles, $matchSet, $this->freeSlot());
            if ($set === null) {
                $this->logger->debug('Additional files tables failed, so the request tests the inline membership.', LogCategory::forClass(self::class));
                return self::inlineState($state);
            }
        }
        $this->keptSets[$key] = $set;
        $this->requestKey = $key;

        $this->logger->debug(sprintf(
            'Additional files %s: %s %s folder and title groups in %.1fms.',
            $state->additionalFiles->value,
            $reused ? 'reused the kept' : 'filled',
            CountFormatter::format($set['groups_count']),
            ($this->monotonicClock->now() - $startedAt) * 1000,
        ), LogCategory::forClass(self::class));

        return $state->withFilterMembership(new FilterMembership($state->additionalFiles, $set['groups'], $set['items'], $set['untitled']), $match);
    }

    /**
     * The state a statement that runs without these tables uses: `$state` itself when Filter
     * context does not apply, and otherwise a copy that compiles the membership inline. Select
     * all, the copied paths, the selection count and a Shift range use it.
     */
    public static function inlineState(MediaQueryState $state): MediaQueryState
    {
        if (!$state->additionalFilesApplies()) {
            return $state;
        }

        return $state->withFilterMembership(new FilterMembership($state->additionalFiles), $state->filterMatchState());
    }

    /** The number of matches in the open request's set, or null when it reads none. */
    public function totalMatches(): ?int
    {
        return $this->requestKey === null ? null : ($this->keptSets[$this->requestKey]['matches'] ?? null);
    }

    /**
     * The number of matches in each of `$directories`, keyed by the directory as given. A
     * folder with none is absent.
     *
     * @param list<string> $directories
     * @return array<string, int>
     */
    public function matchCountsByDirectory(array $directories): array
    {
        $groups = $this->requestKey === null ? null : ($this->keptSets[$this->requestKey]['groups'] ?? null);
        if ($directories === [] || $groups === null) {
            return [];
        }

        $in = SqlFragment::placeholders(array_values(array_unique($directories)), new SqlPlaceholderAllocator(), SQLITE3_TEXT);
        $result = $this->sqliteStatementRunner
            ->fetchAll(
                'SELECT directory, SUM(match_count) AS match_count FROM ' . SqlIdentifier::quote('temp.' . $groups)
                . ' WHERE directory IN (' . $in->sql . ') GROUP BY directory',
                $in->bindings,
                'additional files folder totals',
                LogCategory::forClass(self::class),
            )
            ->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return [];
        }

        $counts = [];
        foreach ($result->getValue() as $row) {
            $counts[RowCast::string($row['directory'] ?? '')] = RowCast::int($row['match_count'] ?? 0);
        }

        return $counts;
    }

    /**
     * Ends the request and keeps its sets for the next one. It records this connection's
     * change count after the request's own TEMP writes, so only a later write drops them.
     * It does nothing without an open request.
     */
    public function closeRequest(): void
    {
        if (!$this->requestOpen) {
            return;
        }
        $this->requestOpen = false;
        $this->requestKey = null;
        if ($this->keptSets === []) {
            return;
        }

        $totalChanges = $this->connectionChangeProbe->totalChanges();
        if ($this->dataVersion === null || $totalChanges === null) {
            $this->dropKeptSets();
            return;
        }
        $this->totalChanges = $totalChanges;
    }

    /** Drops the tables of every slot, so the next request fills its set again. */
    public function dropKeptSets(): void
    {
        for ($slot = 1; $slot <= SettingsRegistry::ADDITIONAL_FILES_KEPT_MATCH_SETS; $slot++) {
            $this->dropTables($slot);
        }

        $this->keptSets = [];
        $this->requestKey = null;
    }

    /**
     * Fills the tables of `$slot` for `$mode` from `$matchSet`, or returns null when a
     * statement failed, after dropping what it created.
     *
     * @return KeptMatchSet|null
     */
    private function fill(AdditionalFiles $mode, BuiltQuery $matchSet, int $slot): ?array
    {
        [$groupsName, $itemsName] = self::tableNames($slot);
        $this->forgetTables($slot);
        $before = $this->connectionChangeProbe->countsBefore();
        $groups = SqlIdentifier::quote($groupsName)->quoted;
        $statements = [
            ['DROP TABLE IF EXISTS ' . SqlIdentifier::quote('temp.' . $groupsName)->quoted, []],
            ['DROP TABLE IF EXISTS ' . SqlIdentifier::quote('temp.' . $itemsName)->quoted, []],
            ['CREATE TEMP TABLE ' . $groups . ' (directory TEXT NOT NULL, media_title_id INTEGER, match_count INTEGER NOT NULL)', []],
            ['INSERT INTO ' . $groups . ' (directory, media_title_id, match_count) ' . $matchSet->sql, $matchSet->bindings],
            ['CREATE INDEX ' . SqlIdentifier::quote('idx_' . $groupsName)->quoted . ' ON ' . $groups . ' (directory, media_title_id)', []],
        ];
        $reads = [$matchSet->sql];
        if ($mode === AdditionalFiles::WholeTitle) {
            $items = SqlIdentifier::quote($itemsName)->quoted;
            $itemsSql = 'SELECT mi.id FROM'
                . ' (SELECT DISTINCT media_title_id FROM ' . $groups . ' WHERE media_title_id IS NOT NULL) matched'
                . ' CROSS JOIN media_items mi ON mi.media_title_id = matched.media_title_id';
            $statements[] = ['CREATE TEMP TABLE ' . $items . ' (id INTEGER PRIMARY KEY)', []];
            $statements[] = ['INSERT INTO ' . $items . ' (id) ' . $itemsSql, []];
            $reads[] = $itemsSql;
        }
        if (!$this->run($statements)) {
            $this->dropTables($slot);
            return null;
        }
        // The match set is read again under the authorizer only, never run, so its bindings do not matter.
        $watched = $this->connectionChangeProbe->watchedSince($before, $reads, [$groupsName]);
        $this->connectionChangeProbe->keepTempSet($groupsName, $watched);
        if ($mode === AdditionalFiles::WholeTitle) {
            $this->connectionChangeProbe->keepTempSet($itemsName, $watched);
        }

        $totals = $this->sqliteStatementRunner
            ->fetchOne(
                'SELECT COUNT(*) AS groups_count, COALESCE(SUM(match_count), 0) AS matches, COUNT(*) - COUNT(media_title_id) AS untitled FROM '
                . SqlIdentifier::quote($groupsName),
                [],
                'additional files totals',
                LogCategory::forClass(self::class),
            )
            ->log($this->resultHandler, __METHOD__);
        $row = $totals->isSuccess() ? $totals->getValue() : null;
        if ($row === null) {
            $this->dropTables($slot);
            return null;
        }

        return [
            'slot'         => $slot,
            'groups'       => $groupsName,
            'items'        => $mode === AdditionalFiles::WholeTitle ? $itemsName : null,
            'untitled'     => RowCast::int($row['untitled'] ?? null) > 0,
            'groups_count' => RowCast::int($row['groups_count'] ?? null),
            'matches'      => RowCast::int($row['matches'] ?? null),
            'watched'      => $watched,
        ];
    }

    /** @param list<array{0: string, 1: array<string, array{0: mixed, 1: int}>}> $statements */
    private function run(array $statements): bool
    {
        foreach ($statements as [$sql, $bindings]) {
            /* sql-identifier: the table names are constants quoted through SqlIdentifier and the match set is a bound statement */
            $result = $this->sqliteStatementRunner
                ->execute($sql, $bindings, 'additional files', LogCategory::forClass(self::class))
                ->log($this->resultHandler, __METHOD__);
            if ($result->isFailure()) {
                return false;
            }
        }

        return true;
    }

    /**
     * The lowest slot no kept set holds. With every slot taken, the least recently used set is
     * dropped and its slot is reused, so the table names stay a bounded set.
     */
    private function freeSlot(): int
    {
        $taken = array_column($this->keptSets, 'slot');
        for ($slot = 1; $slot <= SettingsRegistry::ADDITIONAL_FILES_KEPT_MATCH_SETS; $slot++) {
            if (!in_array($slot, $taken, true)) {
                return $slot;
            }
        }

        $oldest = (string) array_key_first($this->keptSets);
        $slot = $this->keptSets[$oldest]['slot'];
        $this->dropTables($slot);
        unset($this->keptSets[$oldest]);

        return $slot;
    }

    private function dropTables(int $slot): void
    {
        $this->forgetTables($slot);
        foreach (self::tableNames($slot) as $name) {
            $this->sqliteStatementRunner
                ->execute('DROP TABLE IF EXISTS ' . SqlIdentifier::quote('temp.' . $name), [], 'drop ' . $name, LogCategory::forClass(self::class))
                ->log($this->resultHandler, __METHOD__);
        }
    }

    /** Tells the probe that the tables of `$slot` hold no kept set, before they are filled again or dropped. */
    private function forgetTables(int $slot): void
    {
        foreach (self::tableNames($slot) as $name) {
            $this->connectionChangeProbe->forgetTempSet($name);
        }
    }

    /** The number of tables the kept sets hold, which the TEMP schema must still list. */
    private function keptTableCount(): int
    {
        $count = 0;
        foreach ($this->keptSets as $set) {
            $count += $set['items'] === null ? 1 : 2;
        }

        return $count;
    }

    /** @return array{0: string, 1: string} The groups and items table names of `$slot`. */
    private static function tableNames(int $slot): array
    {
        return [self::TABLE_PREFIX . 'groups_' . $slot, self::TABLE_PREFIX . 'items_' . $slot];
    }

    /**
     * The key a kept set answers. The statement carries what the rules compile to now, such as
     * a relative date, and the match state names the rules a TEMP filter set it reads holds.
     */
    private static function setKey(AdditionalFiles $mode, MediaQueryState $match, BuiltQuery $matchSet): string
    {
        $values = [$mode->value, $match->cacheKey(), $matchSet->sql, $matchSet->bindings];

        return hash('sha256', Json::encodeValue($values) ?? serialize($values));
    }
}
