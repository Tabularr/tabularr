<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Config\SettingsRegistry;
use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Web\Models\MediaQueryState;

/**
 * Reads each filter rule's matching file, item or title keys once, which the request's queries
 * then test membership against, and keeps them for every web worker's later requests.
 *
 * A filter whose predicate lives on a child table has two plans. The correlated EXISTS
 * asks the child table once per candidate file: a page of a filter most files match
 * costs a hundred probes, and a page of a filter few files match costs one probe per
 * live file, which is the child table read end to end in random order. The key set asks
 * the child table once, sequentially, whatever the selectivity.
 *
 * A negated rule is the exception. Most files match it, so a page never needs its set, and the
 * keys are the files it leaves out, which only a count reads.
 *
 * A rule whose own condition is a list of every file it matches, as a count of a file's audio
 * languages is, has a cap of its own and a much higher one. SQLite builds that list again for
 * each statement that reads it, so the set costs no more than one statement's list, and a page
 * whose count and folders read it builds the list once rather than once for each.
 *
 * Neither wins outright, and the operator does not say which applies: `is_not_null` is
 * the whole library on `audio.language` and twenty-nine files on
 * `video.compression_mode`. The set size does say, and reading it is the set, so the
 * decision costs nothing when it comes out narrow: the INSERT carries
 * `LIMIT` one past the cap for its key grain, and a table that came back over the cap is
 * dropped and its rule left in the correlated form. A broad rule therefore pays a
 * bounded prefix of one child scan, once.
 *
 * The count query is why this is worth doing even for a rule the page query answers in
 * microseconds. Every media-table request reports `total_rows`, and a count cannot stop
 * at the first hundred matches, so the library-proportional pass happens either way.
 * Sharing one pass across the count, the page, and a folder view's structure and group
 * counts is the whole gain.
 *
 * The key caps are constructor parameters with defaults so a test can drive the decision
 * from either side without a library-sized fixture. PHP-DI leaves defaulted scalars
 * alone, so production always reads the registry.
 *
 * A set is read into a TEMP table of this worker's connection and, when every table and column
 * its statement reads is counted by `app_table_changes`, stored in runtime.db for every worker,
 * see {@see SharedQuerySets}, so a set one worker built is the other's too. A later request whose
 * rule compiles to the same key statement and bindings reads the stored set through the TEMP view
 * `tbr_filter_set_<key column>_s<id>` while none of those counts moved, so a scan's or a task's
 * commit to any other table keeps it. A rule that came back over the cap is stored as well, so no
 * worker reads again what it would discard. When two workers need one set at once, one builds it
 * and the other waits for it, or reads its rule in the correlated form once the wait passes the
 * lock's limit. At most {@see SettingsRegistry::FILTER_SET_KEPT_SETS} sets and
 * {@see SettingsRegistry::FILTER_SET_KEPT_OVER_CAP_RULES} rules over their cap are kept, and the
 * ones read longest ago make room. A set whose statement reads what no count covers is a TEMP
 * table for its request alone, because no other worker could tell whether it still holds.
 *
 * A rule whose statement reads only tables of one row per file or per track, see
 * {@see self::FILE_GRAIN_TABLES}, and whose keys are files or items, loses at most one key for
 * each row a write changes, so its fill reads up to twice its cap, and its verdict over the cap is
 * kept while the changes counted since the fill stay under the keys it read past the cap. A writer
 * such as Read Detailed MediaInfo then moves the counts without the rule being read again for each
 * request. Each set's view is recorded with {@see ConnectionChangeProbe::keepTempSet()}, so a count
 * or a set that reads it is kept on the same counts.
 *
 * Failure is soft: a statement that fails leaves every rule of the request in the correlated
 * form, which is correct and merely slower.
 */
class FilterSetMaterializer
{
    /** Table-name prefix of every set. */
    public const string TABLE_PREFIX = 'tbr_filter_set_';

    /**
     * Opening text of a membership test on `mf.id`, which the index hint looks for in a
     * compiled WHERE. A test for the files outside a set is no seek and does not hold it.
     */
    public const string FILE_MEMBERSHIP_MARKER = 'mf.id IN (SELECT id FROM ' . self::TABLE_PREFIX;

    private readonly SqliteStatementRunner $sqliteStatementRunner;

    /**
     * The tables of one row per file or per track, by name. A write of one row of them changes
     * whether one file matches a rule, so a rule that reads only these loses at most one key a row.
     */
    private const array FILE_GRAIN_TABLES = [
        'media_files' => true,
        'mediainfo_general_tracks' => true,
        'mediainfo_video_tracks' => true,
        'mediainfo_audio_tracks' => true,
        'mediainfo_text_tracks' => true,
        'mediainfo_music_tags' => true,
    ];

    /** @var list<string> The TEMP tables of the open request's sets that are not stored, which closeRequest() drops. */
    private array $requestTables = [];

    /** @var list<string> The views of stored sets the open request reads. */
    private array $requestViews = [];

    private bool $requestOpen = false;

    /** Numbers the TEMP tables this worker fills. */
    private int $fills = 0;

    /** How many rules of a request each answer had before the request read any. */
    private const array NO_TALLY = ['reused' => 0, 'filled' => 0, 'over' => 0, 'known' => 0, 'waited' => 0, 'without' => 0, 'dropped' => 0];

    /**
     * How many rules of the request being read were reused, filled, over their cap, known to be
     * over it, found after waiting for another worker, read without a set, and dropped, which
     * {@see logDecision()} logs.
     *
     * @var array{reused: int, filled: int, over: int, known: int, waited: int, without: int, dropped: int}
     */
    private array $tally = self::NO_TALLY;

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        MainDatabase                      $mainDatabase,
        SqliteRunnerFactory                  $sqliteRunnerFactory,
        private readonly LoggerInterface     $logger,
        private readonly ResultHandler       $resultHandler,
        private readonly FilterConditionBuilder $filterConditionBuilder,
        private readonly ConnectionChangeProbe $connectionChangeProbe,
        private readonly SharedQuerySets $sharedQuerySets,
        private readonly int $maxKeys = SettingsRegistry::FILTER_SET_MAX_KEYS,
        private readonly int $maxTitleKeys = SettingsRegistry::TITLE_FILTER_SET_MAX_KEYS,
        private readonly int $maxNegatedKeys = SettingsRegistry::NEGATED_FILTER_SET_MAX_KEYS,
        private readonly int $maxListKeys = SettingsRegistry::LIST_FILTER_SET_MAX_KEYS,
    ) {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $this->logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /** Starts a request. A fetch calls it before its other work. */
    public function openRequest(): void
    {
        $this->requestOpen = true;
        $this->requestViews = [];
    }

    /**
     * Whether a rule remembered over its cap still is: none of the counts it was read at moved,
     * or fewer rows changed since than the keys it read past its cap, because each changed row
     * drops at most one of its keys.
     *
     * @param array<string, int> $watched
     * @param array<string, array{count: int, columns: list<string>|null}>|null $now
     */
    private static function stillOverCap(array $watched, int $margin, ?array $now): bool
    {
        if ($now === null) {
            return false;
        }
        if (ConnectionChangeProbe::unchanged($watched, $now)) {
            return true;
        }
        if ($margin <= 0) {
            return false;
        }
        $changed = 0;
        foreach ($watched as $table => $count) {
            $moved = ($now[$table]['count'] ?? null);
            if ($moved === null || $moved < $count) {
                return false;
            }
            $changed += $moved - $count;
        }

        return $changed < $margin;
    }

    /**
     * Records on `$state` a set for every filter rule narrow enough to be worth one, stored by
     * an earlier request of any worker or filled now, so each query the builder emits for this
     * request tests membership instead of re-running the rule's correlated subquery.
     *
     * Returns true when `$state` names at least one set. The caller calls
     * {@see self::closeRequest()} once the request's fetching is done.
     */
    public function materializeForRequest(MediaQueryState $state): bool
    {
        $sources = $this->filterConditionBuilder->collectFilterSetSources($state->filterRules, $state->useMaterializedCalcRollups);
        if ($sources === []) {
            return false;
        }
        if (!$this->requestOpen) {
            $this->openRequest();
        }

        $startedAt = $this->monotonicClock->now();
        $now = null;
        /** @var array<string, string> $sets */
        $sets = [];
        $this->tally = self::NO_TALLY;

        foreach ($sources as $source) {
            $key = self::setKey($source);
            // Each set is looked up just before it is read, because storing the set of an earlier
            // rule removes the sets past the cap, which can be this one.
            $stored = $this->sharedQuerySets->find(SharedQuerySets::FILTER, [$key])[$key] ?? null;
            $overCap = $this->sharedQuerySets->find(SharedQuerySets::OVER_CAP, [$key])[$key] ?? null;
            if ($stored !== null || $overCap !== null) {
                $now ??= $this->connectionChangeProbe->changeCounts();
            }
            $outcome = $this->held($key, $stored, $overCap, $now);
            if ($outcome === null) {
                // Most files match a negated rule, so a page stops early on its own, and only a
                // count earns the read.
                if ($source->negated && $state->knownTotalRows !== null) {
                    continue;
                }
                $outcome = $this->sharedQuerySets->alone(
                    SharedQuerySets::FILTER,
                    $key,
                    function () use ($source, $key): string|false|null {
                        $again = $this->held($key, $this->sharedQuerySets->find(SharedQuerySets::FILTER, [$key])[$key] ?? null, $this->sharedQuerySets->find(SharedQuerySets::OVER_CAP, [$key])[$key] ?? null, $this->connectionChangeProbe->changeCounts());
                        if ($again !== null) {
                            $this->tally['waited']++;

                            return $again;
                        }

                        return $this->build($source, $key);
                    },
                    function (): false {
                        $this->tally['without']++;

                        return false;
                    },
                );
            }
            if ($outcome === null) {
                $this->logDecision($startedAt);
                $this->logger->debug('Filter sets failed, so every rule runs its correlated form.', LogCategory::forClass(self::class));
                $this->closeRequest();
                $this->requestOpen = true;

                return false;
            }
            if ($outcome !== false) {
                $sets[$source->fingerprint] = $outcome;
            }
        }

        $this->logDecision($startedAt);
        if ($sets === []) {
            return false;
        }
        $state->materializedFilterSets = $sets;

        return true;
    }

    /**
     * The view of the stored set of `$key` when it still holds, false when its rule is stored as
     * over its cap and still is, or null when neither holds, and the rule must be read.
     *
     * @param array{id: int, watched: array<string, int>, meta: array<string, mixed>, read_at: int}|null $set
     * @param array{id: int, watched: array<string, int>, meta: array<string, mixed>, read_at: int}|null $over
     * @param array<string, array{count: int, columns: list<string>|null}>|null $now
     */
    private function held(string $key, ?array $set, ?array $over, ?array $now): string|false|null
    {
        if ($over !== null) {
            if (self::stillOverCap($over['watched'], RowCast::int($over['meta']['margin'] ?? null), $now)) {
                $this->sharedQuerySets->touch($over['id']);
                $this->tally['known']++;

                return false;
            }
            $this->tally['dropped']++;
        }
        if ($set === null) {
            return null;
        }
        if (!SharedQuerySets::holds($set['watched'], $now)) {
            $this->tally['dropped']++;

            return null;
        }
        $view = $this->viewOf($set['id'], RowCast::string($set['meta']['column'] ?? null), $set['watched']);
        if ($view === null) {
            return null;
        }
        $this->sharedQuerySets->touch($set['id']);
        $this->tally['reused']++;

        return $view;
    }

    /**
     * Reads the rule of `$source` and stores what it read for every worker: its set, or that it
     * came back over its cap. Returns the name the request reads the set by, false when the rule
     * stays in its correlated form, or null when a statement failed.
     *
     */
    private function build(FilterSetSource $source, string $key): string|false|null
    {
        $set = $this->fill($source);
        if ($set === null) {
            return null;
        }
        if (!isset($set['table'])) {
            $this->tally['over']++;
            if ($set['watched'] !== null) {
                $this->sharedQuerySets->store(SharedQuerySets::OVER_CAP, $key, $set['watched'], ['margin' => $set['margin']], null, SettingsRegistry::FILTER_SET_KEPT_OVER_CAP_RULES);
            }

            return false;
        }
        $this->tally['filled']++;
        $table = $set['table'];
        if ($set['watched'] === null) {
            // No count covers what the set read, so no other worker could tell whether it still
            // holds, and it serves this request alone.
            $this->requestTables[] = $table;

            return $table;
        }
        $watched = $set['watched'];
        $id = $this->sharedQuerySets->store(
            SharedQuerySets::FILTER,
            $key,
            $watched,
            ['column' => self::keyColumnOf($table), 'keys' => $set['keys']],
            fn(int $id): bool => $this->sqliteStatementRunner->execute(
                /* sql-identifier: the TEMP table's name is this class's prefix and a number */
                'INSERT INTO "runtime"."cache_query_set_keys" (set_id, id) SELECT :id, id FROM temp.' . SqlIdentifier::quote($table)->quoted,
                [':id' => [$id, SQLITE3_INTEGER]],
                'store filter set',
                LogCategory::forClass(self::class),
            )->log($this->resultHandler, __METHOD__)->isSuccess(),
            SettingsRegistry::FILTER_SET_KEPT_SETS,
        );
        $view = $id === null ? null : $this->viewOf($id, self::keyColumnOf($table), $watched);
        if ($view === null) {
            // The set could not be stored, so this request reads its TEMP table.
            $this->connectionChangeProbe->keepTempSet($table, $watched);
            $this->requestTables[] = $table;

            return $table;
        }
        $this->dropTable($table);

        return $view;
    }

    /**
     * The TEMP view a request reads the stored set `$id` by, made now when this connection has
     * none, and recorded with the counts it was built at, or null when it could not be made.
     *
     * @param array<string, int> $watched
     */
    private function viewOf(int $id, string $keyColumn, array $watched): ?string
    {
        if (!in_array($keyColumn, ['id', 'media_item_id', 'media_title_id'], true)) {
            return null;
        }
        $view = self::TABLE_PREFIX . $keyColumn . '_s' . $id;
        if (!$this->sharedQuerySets->view($view, 'SELECT id FROM "runtime"."cache_query_set_keys" WHERE set_id = ' . $id, $this->requestViews)) {
            return null;
        }
        $this->requestViews[] = $view;
        $this->connectionChangeProbe->keepTempSet($view, $watched);

        return $view;
    }

    /**
     * Ends the request, and drops the TEMP tables of its sets that are not stored. It does
     * nothing without an open request.
     */
    public function closeRequest(): void
    {
        if (!$this->requestOpen) {
            return;
        }
        $this->requestOpen = false;
        $this->requestViews = [];
        foreach ($this->requestTables as $table) {
            $this->dropTable($table);
        }
        $this->requestTables = [];
    }

    /**
     * Drops every filter set TEMP table and view on this connection, so none is left on it. The
     * sets stored in runtime.db stay, and the next request reads them through a new view.
     */
    public function dropKeptSets(): void
    {
        $result = $this->sqliteStatementRunner
            ->fetchAll(
                "SELECT name, type FROM temp.sqlite_master WHERE type IN ('table', 'view') AND name GLOB :pattern",
                [':pattern' => [self::TABLE_PREFIX . '*', SQLITE3_TEXT]],
                'filter set tables',
                LogCategory::forClass(self::class),
            )
            ->log($this->resultHandler, __METHOD__);
        foreach ($result->isSuccess() ? $result->getValue() : [] as $row) {
            $name = RowCast::string($row['name'] ?? '');
            $this->connectionChangeProbe->forgetTempSet($name);
            if (RowCast::string($row['type'] ?? '') === 'view') {
                $this->sharedQuerySets->dropView($name);
            } else {
                $this->dropTable($name);
            }
        }
        $this->requestTables = [];
        $this->requestViews = [];
    }

    /**
     * The `media_files` column a materialized set is keyed on, read back out of the table
     * name so a compiled WHERE clause needs nothing but the name to test membership.
     */
    public static function keyColumnOf(string $table): string
    {
        $body = substr($table, strlen(self::TABLE_PREFIX));
        $lastUnderscore = strrpos($body, '_');

        return $lastUnderscore === false ? $body : substr($body, 0, $lastUnderscore);
    }

    /** The TEMP table name of a set keyed on `$keyColumn` that this worker fills now. */
    private function tableName(string $keyColumn): string
    {
        return self::TABLE_PREFIX . $keyColumn . '_t' . (++$this->fills);
    }

    /**
     * The key a kept set answers. The statement carries what the rule compiles to now, such as
     * a relative date or a rollup, and the key column names the grain it reads. A negated
     * rule keeps its own set, because its cap is its own.
     */
    private static function setKey(FilterSetSource $source): string
    {
        $values = [$source->keyColumn, $source->keySelectSql, $source->bindings, $source->negated];

        return hash('sha256', Json::encodeValue($values) ?? serialize($values));
    }

    /**
     * Fills a TEMP table with the keys of `$source`. Returns the table with the change counts of
     * what it read, read before the fill, and how many keys it holds, the counts and the keys read
     * past the cap that a write may take away when the keys came back over the cap and the table
     * was dropped, or null when a statement failed.
     *
     * @return array{table: string, watched: array<string, int>|null, keys: int}|array{watched: array<string, int>|null, margin: int}|null
     */
    private function fill(FilterSetSource $source): ?array
    {
        $texts = [$source->keySelectSql];
        if ($source->keyColumn === 'media_title_id') {
            // A title set within the file cap becomes the items of its titles, see expandTitleSet().
            $texts[] = 'SELECT id FROM media_items WHERE media_title_id = :title';
        }
        $watched = $this->connectionChangeProbe->watch($texts);
        $cap = match (true) {
            $source->keyColumn === 'media_title_id' => $this->maxTitleKeys,
            $source->listsEveryMatch => max($this->maxListKeys, $source->negated ? $this->maxNegatedKeys : $this->maxKeys),
            $source->negated => $this->maxNegatedKeys,
            default => $this->maxKeys,
        };
        $name = $this->tableName($source->keyColumn);
        $fileGrain = $watched !== null && $this->readsFileGrainOnly($source, $texts);
        $keys = $this->fillTable($name, $source, $cap, $fileGrain ? 2 * $cap : $cap);
        if ($keys === null) {
            $this->dropTable($name);
            return null;
        }
        if ($keys > $cap) {
            $this->dropTable($name);
            return ['watched' => $watched, 'margin' => $fileGrain ? $keys - $cap : 0];
        }

        if ($source->keyColumn === 'media_title_id' && $keys <= $this->maxKeys) {
            $expanded = $this->expandTitleSet($name);
            if ($expanded === null) {
                return null;
            }
            $name = $expanded;
        }

        return ['table' => $name, 'watched' => $watched, 'keys' => $keys];
    }

    /**
     * Whether a rule's keys are files or items and its statements read only tables of one row per
     * file or per track, so a write of one row drops at most one of its keys.
     *
     * @param list<string> $texts
     */
    private function readsFileGrainOnly(FilterSetSource $source, array $texts): bool
    {
        if (!in_array($source->keyColumn, ['id', 'media_item_id'], true)) {
            return false;
        }
        $reads = $this->connectionChangeProbe->readsOf($texts);
        if ($reads === null || $reads === []) {
            return false;
        }
        foreach (array_keys($reads) as $table) {
            [$schema, $name] = explode('.', $table, 2);
            if (!in_array($schema, ['', 'main'], true) || !isset(self::FILE_GRAIN_TABLES[$name])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Create the table and read one child scan's worth of keys into it, up to one past `$read`,
     * so the caller can tell "the whole set" from "more than we want" and, when `$read` is past
     * the cap, how far past it the set reaches. Returns the row count, or null when a statement
     * failed.
     */
    private function fillTable(string $name, FilterSetSource $source, int $cap, int $read): ?int
    {
        $this->connectionChangeProbe->forgetTempSet($name);
        $statements = [
            ['DROP TABLE IF EXISTS temp."' . $name . '"', []],
            ['CREATE TEMP TABLE "' . $name . '" (id INTEGER)', []],
            // The cap is an int constant, never user input, so it is inlined the way every
            // other LIMIT in this namespace is.
            ['INSERT INTO "' . $name . '" (id) ' . $source->keySelectSql . ' LIMIT ' . ($read + 1),
                $source->bindings],
        ];

        foreach ($statements as [$sql, $bindings]) {
            /* sql-identifier: the table name is quoted through SqlIdentifier above and the source is a bound fragment */
            $result = $this->sqliteStatementRunner
                ->execute($sql, $bindings, 'filter set ' . $name, LogCategory::forClass(self::class))
                ->log($this->resultHandler, __METHOD__);
            if ($result->isFailure()) {
                return null;
            }
        }

        $countResult = $this->sqliteStatementRunner
            ->fetchScalarInt(
                'SELECT COUNT(*) FROM ' . SqlIdentifier::quote($name),
                [],
                'filter set size ' . $name,
                LogCategory::forClass(self::class),
            )
            ->log($this->resultHandler, __METHOD__);
        if ($countResult->isFailure()) {
            return null;
        }
        $keys = $countResult->getValue();
        if ($keys > $cap) {
            return $keys;
        }

        $indexResult = $this->sqliteStatementRunner
            ->execute(
                'CREATE INDEX ' . SqlIdentifier::quote('idx_' . $name)
                . ' ON ' . SqlIdentifier::quote($name) . '(id)',
                [],
                'filter set index ' . $name,
                LogCategory::forClass(self::class),
            )
            ->log($this->resultHandler, __METHOD__);

        return $indexResult->isFailure() ? null : $keys;
    }

    /**
     * Replaces a title set within the file key cap by the media item ids of its titles, and
     * returns the new table's name, or null when a statement failed. SQLite reads a join of
     * `media_items` to a TEMP table, which has no statistics, from the `media_items` side,
     * all 134,000 items of the reference library per query. Reading the set first loses only
     * past about 8,000 titles.
     */
    private function expandTitleSet(string $titleTable): ?string
    {
        $itemTable = $this->tableName('media_item_id');
        $this->connectionChangeProbe->forgetTempSet($itemTable);
        $statements = [
            'DROP TABLE IF EXISTS temp.' . SqlIdentifier::quote($itemTable),
            'CREATE TEMP TABLE ' . SqlIdentifier::quote($itemTable) . ' (id INTEGER)',
            'INSERT INTO ' . SqlIdentifier::quote($itemTable) . ' (id)'
            . ' SELECT _set_item.id FROM ' . SqlIdentifier::quote($titleTable) . ' _set_title'
            . ' CROSS JOIN media_items _set_item ON _set_item.media_title_id = _set_title.id',
            'CREATE INDEX ' . SqlIdentifier::quote('idx_' . $itemTable) . ' ON ' . SqlIdentifier::quote($itemTable) . '(id)',
        ];
        foreach ($statements as $sql) {
            /* sql-identifier: both table names are quoted through SqlIdentifier */
            $result = $this->sqliteStatementRunner
                ->execute($sql, [], 'filter set ' . $itemTable, LogCategory::forClass(self::class))
                ->log($this->resultHandler, __METHOD__);
            if ($result->isFailure()) {
                $this->dropTable($titleTable);
                $this->dropTable($itemTable);

                return null;
            }
        }

        $this->dropTable($titleTable);

        return $itemTable;
    }

    private function dropTable(string $name): void
    {
        $this->connectionChangeProbe->forgetTempSet($name);
        $this->sqliteStatementRunner
            ->execute(
                'DROP TABLE IF EXISTS ' . SqlIdentifier::quote('temp.' . $name),
                [],
                'drop filter set ' . $name,
                LogCategory::forClass(self::class),
            )
            ->log($this->resultHandler, __METHOD__);
    }

    private function logDecision(float $startedAt): void
    {
        $counts = $this->tally;
        if ($counts['dropped'] > 0) {
            $this->logger->debug(sprintf(
                'Filter sets dropped %s stored sets and rules over their key cap, because the database changed since they were read.',
                CountFormatter::format($counts['dropped']),
            ), LogCategory::forClass(self::class));
        }
        $this->logger->debug(sprintf(
            'Filter sets: %d reused, %d filled, %d over their key cap, %d known to be over it, %d read without a set while another worker built it, %d found after waiting for another worker (default cap %d, title %d, negated %d), in %.1fms.',
            $counts['reused'],
            $counts['filled'],
            $counts['over'],
            $counts['known'],
            $counts['without'],
            $counts['waited'],
            $this->maxKeys,
            $this->maxTitleKeys,
            $this->maxNegatedKeys,
            ($this->monotonicClock->now() - $startedAt) * 1000,
        ), LogCategory::forClass(self::class));
    }
}
