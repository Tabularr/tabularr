<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Config\SettingsRegistry;
use App\Core\Database\Changes\ConnectionChangeMarks;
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
 * Reads each filter rule's matching file, item or title keys into a TEMP table on this
 * worker's connection, which the request's queries then test membership against, and keeps
 * the table for the requests that follow.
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
 * A kept set lives in the slot table `tbr_filter_set_<key column>_<slot>` and answers a later
 * request whose rule compiles to the same key statement and bindings. A rule that came back
 * over the cap is remembered, so a later request skips the read it would discard.
 *
 * A rule whose statement reads only tables of one row per file or per track, see
 * {@see self::FILE_GRAIN_TABLES}, and whose keys are files or items, loses at most one key for
 * each row a write changes, so its fill reads up to twice its cap, and its verdict over the cap is
 * kept while the changes counted since the fill stay under the keys it read past the cap. A writer
 * such as Read Detailed MediaInfo then moves the counts without the rule being read again for each
 * request. Any other remembered rule is kept only while its counts have not moved. When
 * {@see ConnectionChangeProbe} says the database changed since {@see self::closeRequest()}
 * released them, a set or a remembered rule whose statement reads only tables and columns that
 * `app_table_changes` counts is kept while none of those counts moved, so a scan's or a task's
 * commit to any other table keeps it, and every other one is dropped. A connection that was
 * opened again has lost its TEMP tables, so every set is dropped then. Each kept set's table is
 * recorded with {@see ConnectionChangeProbe::keepTempSet()}, so a count or a set that reads it is
 * kept on the same counts.
 *
 * Failure is soft: a statement that fails drops every kept set and leaves every rule
 * in the correlated form, which is correct and merely slower.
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
     * Kept sets by key, least recently used first. `slot` numbers the set's table name, and
     * `watched` holds the change counts of what the set's statement read, read before the fill,
     * or null when no count covers one of those reads.
     *
     * @var array<string, array{slot: int, table: string, watched: array<string, int>|null}>
     */
    private array $keptSets = [];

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

    /**
     * Keys of the rules that came back over their cap, least recently asked first, each with the
     * change counts of what its statement read, as a kept set has them, and how many keys past
     * the cap the fill read when every row a write changes can drop at most one key, or 0.
     *
     * @var array<string, array{watched: array<string, int>|null, margin: int}>
     */
    private array $overCapKeys = [];

    /** @var array<string, true> Keys of the kept sets the open request reads, which no fill may evict. */
    private array $requestKeys = [];

    private bool $requestOpen = false;

    /** The data version {@see self::openRequest()} read, which every kept set was filled at or after. */
    private ?int $dataVersion = null;

    /** This connection's change count when {@see self::closeRequest()} last released the kept sets. */
    private ?int $totalChanges = null;

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        MainDatabase                      $mainDatabase,
        SqliteRunnerFactory                  $sqliteRunnerFactory,
        private readonly LoggerInterface     $logger,
        private readonly ResultHandler       $resultHandler,
        private readonly FilterConditionBuilder $filterConditionBuilder,
        private readonly ConnectionChangeProbe $connectionChangeProbe,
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

    /**
     * Starts a request, and drops every kept set and remembered rule when the database changed
     * since {@see self::closeRequest()} released them. A fetch calls it before its own TEMP
     * writes, because they move this connection's change count too.
     */
    public function openRequest(): void
    {
        $this->requestOpen = true;
        $this->requestKeys = [];

        $marks = $this->connectionChangeProbe->read(self::TABLE_PREFIX);
        if ($marks === null) {
            $this->dataVersion = null;
            $this->dropKeptSets();
            return;
        }

        if ($marks->changedSince($this->dataVersion, $this->totalChanges, count($this->keptSets))) {
            $this->keepWhatHolds($marks);
        }
        $this->dataVersion = $marks->dataVersion;
    }

    /**
     * Keeps each set and each rule over its cap whose change counts have not moved, and drops
     * the rest. A connection that was opened again, or a TEMP table no set records, which a
     * failed drop leaves and which would fail the count every time, drops every set.
     */
    private function keepWhatHolds(ConnectionChangeMarks $marks): void
    {
        $sets = count($this->keptSets);
        $rules = count($this->overCapKeys);
        $now = $this->dataVersion === null || $marks->tables !== $sets ? null : $this->connectionChangeProbe->changeCounts();
        if ($now === null) {
            if ($sets > 0 || $marks->tables > 0) {
                $this->dropKeptSets();
            }
            $this->overCapKeys = [];
        } else {
            foreach ($this->keptSets as $key => $set) {
                if ($set['watched'] === null || !ConnectionChangeProbe::unchanged($set['watched'], $now)) {
                    $this->dropTable($set['table']);
                    unset($this->keptSets[$key]);
                }
            }
            foreach ($this->overCapKeys as $key => $rule) {
                if (!self::stillOverCap($rule, $now)) {
                    unset($this->overCapKeys[$key]);
                }
            }
        }
        $dropped = $sets - count($this->keptSets);
        $forgotten = $rules - count($this->overCapKeys);
        if ($dropped + $forgotten > 0) {
            $this->logger->debug(sprintf(
                'Filter sets dropped %s of %s kept sets and %s of %s rules over their key cap, because the database changed.',
                CountFormatter::format($dropped),
                CountFormatter::format($sets),
                CountFormatter::format($forgotten),
                CountFormatter::format($rules),
            ), LogCategory::forClass(self::class));
        }
    }

    /**
     * Whether a rule remembered over its cap still is: none of the counts it was read at moved,
     * or fewer rows changed since than the keys it read past its cap, because each changed row
     * drops at most one of its keys.
     *
     * @param array{watched: array<string, int>|null, margin: int} $rule
     * @param array<string, array{count: int, columns: list<string>|null}> $now
     */
    private static function stillOverCap(array $rule, array $now): bool
    {
        if ($rule['watched'] === null) {
            return false;
        }
        if (ConnectionChangeProbe::unchanged($rule['watched'], $now)) {
            return true;
        }
        if ($rule['margin'] <= 0) {
            return false;
        }
        $changed = 0;
        foreach ($rule['watched'] as $table => $count) {
            $moved = ($now[$table]['count'] ?? null);
            if ($moved === null || $moved < $count) {
                return false;
            }
            $changed += $moved - $count;
        }

        return $changed < $rule['margin'];
    }

    /**
     * Records on `$state` a TEMP table for every filter rule narrow enough to be worth one,
     * kept from an earlier request or filled now, so each query the builder emits for this
     * request tests membership instead of re-running the rule's correlated subquery.
     *
     * Returns true when `$state` names at least one table. The caller calls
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
        /** @var array<string, string> $sets */
        $sets = [];
        $counts = ['reused' => 0, 'filled' => 0, 'over' => 0, 'known' => 0, 'unslotted' => 0];

        foreach ($sources as $source) {
            $key = self::setKey($source);
            if (array_key_exists($key, $this->overCapKeys)) {
                $rule = $this->overCapKeys[$key];
                unset($this->overCapKeys[$key]);
                $this->overCapKeys[$key] = $rule;
                $counts['known']++;
                continue;
            }

            $set = $this->keptSets[$key] ?? null;
            // Most files match a negated rule, so a page stops early on its own, and only a
            // count earns the read.
            if ($set === null && $source->negated && $state->knownTotalRows !== null) {
                continue;
            }
            if ($set !== null) {
                unset($this->keptSets[$key]);
                $counts['reused']++;
            } else {
                $slot = $this->freeSlot();
                if ($slot === null) {
                    $counts['unslotted']++;
                    continue;
                }
                $set = $this->fill($source, $slot);
                if ($set === null) {
                    $this->dropKeptSets();
                    $this->logger->debug('Filter sets failed, so every rule runs its correlated form.', LogCategory::forClass(self::class));
                    return false;
                }
                if (!isset($set['table'])) {
                    $this->rememberOverCap($key, $set['watched'], $set['margin']);
                    $counts['over']++;
                    continue;
                }
                $counts['filled']++;
            }

            $this->keptSets[$key] = $set;
            $this->requestKeys[$key] = true;
            $sets[$source->fingerprint] = $set['table'];
        }

        $this->logDecision($startedAt, $counts);
        if ($sets === []) {
            return false;
        }
        $state->materializedFilterSets = $sets;

        return true;
    }

    /**
     * Ends the request and keeps its sets and remembered rules for the next one. It records
     * this connection's change count after the request's own TEMP writes, so only a later
     * write drops them. It does nothing without an open request.
     */
    public function closeRequest(): void
    {
        if (!$this->requestOpen) {
            return;
        }
        $this->requestOpen = false;
        $this->requestKeys = [];
        if ($this->keptSets === [] && $this->overCapKeys === []) {
            return;
        }

        $totalChanges = $this->connectionChangeProbe->totalChanges();
        if ($this->dataVersion === null || $totalChanges === null) {
            $this->dropKeptSets();
            return;
        }
        $this->totalChanges = $totalChanges;
    }

    /** Drops every filter set table on the connection and forgets every remembered rule. */
    public function dropKeptSets(): void
    {
        $result = $this->sqliteStatementRunner
            ->fetchAll(
                "SELECT name FROM temp.sqlite_master WHERE type = 'table' AND name GLOB :pattern",
                [':pattern' => [self::TABLE_PREFIX . '*', SQLITE3_TEXT]],
                'filter set tables',
                LogCategory::forClass(self::class),
            )
            ->log($this->resultHandler, __METHOD__);
        $names = array_column($this->keptSets, 'table');
        if ($result->isSuccess()) {
            foreach ($result->getValue() as $row) {
                $names[] = RowCast::string($row['name'] ?? '');
            }
        }
        foreach (array_unique($names) as $name) {
            $this->dropTable($name);
        }

        $this->keptSets = [];
        $this->overCapKeys = [];
        $this->requestKeys = [];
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

    /** The TEMP table name of a set keyed on `$keyColumn` in `$slot`. */
    private static function tableName(string $keyColumn, int $slot): string
    {
        return self::TABLE_PREFIX . $keyColumn . '_' . $slot;
    }

    /**
     * The key a kept set answers. The statement carries what the rule compiles to now, such as
     * a relative date or a rollup table, and the key column names the grain it reads. A negated
     * rule keeps its own set, because its cap is its own.
     */
    private static function setKey(FilterSetSource $source): string
    {
        $values = [$source->keyColumn, $source->keySelectSql, $source->bindings, $source->negated];

        return hash('sha256', Json::encodeValue($values) ?? serialize($values));
    }

    /**
     * Fills `$slot` with the keys of `$source`. Returns the set with the change counts of what
     * it read, read before the fill, the counts and the keys read past the cap that a write may
     * take away when the keys came back over the cap and the table was dropped, or null when a
     * statement failed.
     *
     * @return array{slot: int, table: string, watched: array<string, int>|null}|array{watched: array<string, int>|null, margin: int}|null
     */
    private function fill(FilterSetSource $source, int $slot): ?array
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
        $name = self::tableName($source->keyColumn, $slot);
        $fileGrain = $watched !== null && $this->readsFileGrainOnly($source, $texts);
        $keys = $this->fillTable($name, $source, $cap, $fileGrain ? 2 * $cap : $cap);
        if ($keys === null) {
            return null;
        }
        if ($keys > $cap) {
            $this->dropTable($name);
            return ['watched' => $watched, 'margin' => $fileGrain ? $keys - $cap : 0];
        }

        if ($source->keyColumn === 'media_title_id' && $keys <= $this->maxKeys) {
            $name = $this->expandTitleSet($name, $slot);
            if ($name === null) {
                return null;
            }
        }
        $this->connectionChangeProbe->keepTempSet($name, $watched);

        return ['slot' => $slot, 'table' => $name, 'watched' => $watched];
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
    private function expandTitleSet(string $titleTable, int $slot): ?string
    {
        $itemTable = self::tableName('media_item_id', $slot);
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
                return null;
            }
        }

        $this->dropTable($titleTable);

        return $itemTable;
    }

    /**
     * The lowest slot no kept set holds. With every slot taken, the least recently used set
     * the open request does not read gives up its slot, and with none of those the rule gets
     * no slot and runs its correlated form.
     */
    private function freeSlot(): ?int
    {
        $taken = array_column($this->keptSets, 'slot');
        for ($slot = 0; $slot < SettingsRegistry::FILTER_SET_KEPT_SETS; $slot++) {
            if (!in_array($slot, $taken, true)) {
                return $slot;
            }
        }

        foreach ($this->keptSets as $key => $set) {
            if (!isset($this->requestKeys[$key])) {
                $this->dropTable($set['table']);
                unset($this->keptSets[$key]);
                return $set['slot'];
            }
        }

        return null;
    }

    /**
     * Remembers `$key` as over its cap with the change counts of what it read and the keys a
     * write may take away before it could be under the cap, forgetting the least recently asked
     * rule past the limit.
     *
     * @param array<string, int>|null $watched
     */
    private function rememberOverCap(string $key, ?array $watched, int $margin): void
    {
        $this->overCapKeys[$key] = ['watched' => $watched, 'margin' => $margin];
        if (count($this->overCapKeys) > SettingsRegistry::FILTER_SET_KEPT_OVER_CAP_RULES) {
            unset($this->overCapKeys[(string) array_key_first($this->overCapKeys)]);
        }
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

    /** @param array{reused: int, filled: int, over: int, known: int, unslotted: int} $counts */
    private function logDecision(float $startedAt, array $counts): void
    {
        $this->logger->debug(sprintf(
            'Filter sets: %d reused, %d filled, %d over their key cap, %d known to be over it, %d without a free slot (default cap %d, title %d, negated %d), in %.1fms.',
            $counts['reused'],
            $counts['filled'],
            $counts['over'],
            $counts['known'],
            $counts['unslotted'],
            $this->maxKeys,
            $this->maxTitleKeys,
            $this->maxNegatedKeys,
            ($this->monotonicClock->now() - $startedAt) * 1000,
        ), LogCategory::forClass(self::class));
    }
}
