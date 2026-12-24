<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Core\Database\BuiltQuery;
use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\MainDatabase;
use App\Core\Database\NaturalCollation;
use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Libraries\FolderGroupCountCacheRepository;
use App\Web\Models\MediaQueryState;

/**
 * Keeps the titles a Posters view lists, in its order, in TEMP tables of this worker's connection,
 * so a block is a read of 200 positions rather than a count and a sort of the library.
 *
 * A set is the titles with a matching file and how many match. It is filled from one statement and
 * ordered by a second, so another sort orders it again without matching again. The values it is
 * ordered by are a third table, so the other direction reads none again.
 *
 * When {@see ConnectionChangeProbe} reports a database change, a set whose statements read only
 * tables and columns that `app_table_changes` counts, and TEMP sets kept on such counts, is kept
 * while none of those counts moved, so a scan's or a task's commit to any other table keeps it.
 * Any other set is dropped then, except for a block of a view already open, which goes on reading
 * its set for {@see SettingsRegistry::TITLE_SET_BLOCK_SECONDS}, and for a view with no filter and
 * no search, whose matches {@see FolderGroupCountCacheRepository::stamp()} names. A scan, a task,
 * and the background runner's heartbeat write all the time, and without those each block or each
 * visit would match the library again. See docs/VIRTUAL_SCROLL.md "The Posters view".
 *
 * Each part of a set records the counts it was filled at: `matched` for its matches, `valued` for
 * the values it is ordered by, and `watched` for the whole set, which joins those two with what its
 * order read. Values worked out in steps beforehand, see {@see TitleSortValues}, record the counts
 * their steps were read at, which the file that holds them keeps.
 *
 * @phpstan-type KeptTitleSet = array{slot: int, order: string, values: string, filled_at: float, titles: int, matches: int, untitled: int, albums_only: bool, stamp: int|null, matched: array<string, int>|null, valued: array<string, int>|null, watched: array<string, int>|null}
 * @phpstan-type TitleSet = array{table: string, titles: int, matches: int, untitled: int, albums_only: bool}
 */
class TitleSetMaterializer
{
    /** What the key of a Posters view's kept matches starts with, so it is never a Folder view's. */
    private const string KEPT_VIEW_PREFIX = 'titles ';

    /** Table-name prefix shared by every kept set's tables. */
    public const string TABLE_PREFIX = 'tbr_titles_';

    /** What the name of the runtime.db table of a column's stored sort values starts with. */
    public const string SHARED_VALUES_PREFIX = 'title_values_shared_';

    /** How many tables one set has. */
    private const int TABLES_OF_SET = 3;

    /** The table of how many files of each title count, which every set's values read. */
    private const string COUNTED_TABLE = self::TABLE_PREFIX . 'counted';

    private readonly SqliteStatementRunner $sqliteStatementRunner;

    /**
     * Kept sets by filter key, least recently used first. `slot` numbers the set's table names.
     *
     * @var array<string, KeptTitleSet>
     */
    private array $keptSets = [];

    private bool $countedKept = false;

    /**
     * The change counts the table of how many files of each title count was filled at, see
     * {@see COUNTED_TABLE}, or null when no count covers what it read.
     *
     * @var array<string, int>|null
     */
    private ?array $countedWatched = null;

    private ?int $dataVersion = null;

    private ?int $totalChanges = null;

    /** The characters a name's sorting drops at its start, as an SQL text. */
    private const string LEADING_PUNCTUATION = '\' !"#$%&\'\'()*+,-./:;<=>?@[\]^_`{|}~¡¿«»‹›“”„‘’‚…–—·•★☆\'';

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
        private readonly MediaTableQueryBuilder $mediaTableQueryBuilder,
        private readonly ConnectionChangeProbe $connectionChangeProbe,
        private readonly FolderGroupCountCacheRepository $fileStamps,
        private readonly TitleSortValues $sortValues,
        private readonly SharedTitleSets $sharedSets,
        private readonly KeptFolderViews $keptViews,
        private readonly FolderCountLock $folderCountLock,
        private readonly SharedQuerySets $sharedQuerySets,
    ) {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $this->logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * The kept set of the request, or null when it has to be filled. It is read before anything
     * else of the request writes to TEMP, because those writes move the connection's change count.
     *
     * @return TitleSet|null
     */
    public function find(MediaQueryState $state): ?array
    {
        $marks = $this->connectionChangeProbe->read(self::TABLE_PREFIX);
        $kept = count($this->keptSets) * self::TABLES_OF_SET + ($this->countedKept ? 1 : 0);
        if ($marks === null || $marks->tables < $kept) {
            // The connection was reopened, so its TEMP tables are gone.
            $this->keptSets = [];
            $this->countedKept = false;

            return $this->shared($state);
        }
        $key = self::filterKey($state);
        $set = $this->keptSets[$key] ?? null;
        $ordered = $set !== null && $set['order'] === self::orderKey($state);
        if ($marks->changedSince($this->dataVersion, $this->totalChanges, $kept)) {
            $this->keepWhatHolds($key, $this->stillHolds($set, $ordered, $state));
            $set = $this->keptSets[$key] ?? null;
        }

        return $set !== null && $ordered ? self::described($set) : $this->shared($state);
    }

    /**
     * The set another worker stored for the request, see {@see SharedTitleSets}, or null when none
     * is stored or the one stored no longer holds. It holds by the rules a worker's own set holds
     * by: while no table its build read has changed, for a block of an open view for
     * {@see SettingsRegistry::TITLE_SET_BLOCK_SECONDS} after it was built, and for a view with no
     * filter and no search for {@see SettingsRegistry::TITLE_SET_STAMP_SECONDS} while no file
     * changed.
     *
     * @return TitleSet|null
     */
    private function shared(MediaQueryState $state): ?array
    {
        $stored = $this->sharedSets->find(self::sharedKey($state));
        if ($stored === null) {
            return null;
        }
        $age = $this->sharedSets->now() - $stored['filled_at'];
        $holds = self::holds($stored['watched'], $this->connectionChangeProbe->changeCounts())
            || ($state->knownTotalRows !== null && $age < SettingsRegistry::TITLE_SET_BLOCK_SECONDS)
            || ($age < SettingsRegistry::TITLE_SET_STAMP_SECONDS && $stored['stamp'] !== null && $stored['stamp'] === $this->stampOf($state));
        if (!$holds) {
            return null;
        }

        return [
            'table' => SharedTitleSets::table($stored['id']),
            'titles' => $stored['titles'],
            'matches' => $stored['matches'],
            'untitled' => $stored['untitled'],
            'albums_only' => $stored['albums_only'],
        ];
    }

    /**
     * Keeps each set whose change counts have not moved, and the request's own set, `$key`, when
     * `$requestedHolds` says it may still be read, and drops the rest, with the table of how many
     * files of each title count when its counts moved.
     */
    private function keepWhatHolds(string $key, bool $requestedHolds): void
    {
        $sets = count($this->keptSets);
        $counts = $this->connectionChangeProbe->countsBefore();
        foreach ($this->keptSets as $setKey => $set) {
            if (!self::holds($set['watched'], $counts) && !($setKey === $key && $requestedHolds)) {
                $this->dropSlot($set['slot']);
                unset($this->keptSets[$setKey]);
            }
        }
        if ($this->countedKept && !self::holds($this->countedWatched, $counts)) {
            $this->dropCounted();
        }
        $dropped = $sets - count($this->keptSets);
        if ($dropped > 0) {
            $this->logger->debug(sprintf(
                'Posters view dropped %s of %s kept sets, because the database changed.',
                CountFormatter::format($dropped),
                CountFormatter::format($sets),
            ), LogCategory::forClass(self::class));
        }
    }

    /**
     * Whether a part filled at the change counts `$watched` still holds at `$counts`.
     *
     * @param array<string, int>|null $watched
     * @param array<string, array{count: int, columns: list<string>|null}>|null $counts
     */
    private static function holds(?array $watched, ?array $counts): bool
    {
        return $watched !== null && $counts !== null && ConnectionChangeProbe::unchanged($watched, $counts);
    }

    /**
     * Whether a set may be read although the database changed.
     *
     * @param KeptTitleSet|null $set
     */
    private function stillHolds(?array $set, bool $ordered, MediaQueryState $state): bool
    {
        if ($set === null) {
            return false;
        }
        $age = $this->monotonicClock->now() - $set['filled_at'];
        if ($ordered && $state->knownTotalRows !== null && $age < SettingsRegistry::TITLE_SET_BLOCK_SECONDS) {
            return true;
        }

        return $age < SettingsRegistry::TITLE_SET_STAMP_SECONDS && $set['stamp'] !== null && $set['stamp'] === $this->stampOf($state);
    }

    /**
     * Fills or reorders the request's set and keeps it. The caller runs it where the request's
     * filter sets are materialized, and calls {@see keep()} once the request's TEMP writes are done.
     *
     * The page and the grid's first block often land on two workers at once, and both find no set,
     * so one builds the set under its filter's lock while the other waits, and then reads the set the
     * first one stored. A request that waits past {@see FolderCountLock::WAIT_SECONDS} builds the set
     * itself, because the Posters view has no other way to list its titles.
     *
     * @return Result<TitleSet>
     */
    public function fill(MediaQueryState $state): Result
    {
        return $this->sharedQuerySets->alone(
            SharedQuerySets::TITLE_MATCHES,
            self::filterKey($state),
            function () use ($state): Result {
                $stored = $this->shared($state);
                if ($stored === null) {
                    return $this->build($state);
                }
                $this->logger->debug(sprintf('Posters view set of %s titles read after waiting for another worker.', CountFormatter::format($stored['titles'])), LogCategory::forClass(self::class));

                return Result::successWithArray($stored, 'Posters view set read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            },
            fn(): Result => $this->build($state),
        );
    }

    /**
     * Fills or reorders the request's set, keeps it, and stores it for every worker.
     *
     * @return Result<TitleSet>
     */
    private function build(MediaQueryState $state): Result
    {
        $startedAt = $this->monotonicClock->now();
        $key = self::filterKey($state);
        $set = $this->keptSets[$key] ?? null;
        if ($set === null) {
            $matched = $this->fillMatches($state);
            if ($matched->isFailure()) {
                return $matched;
            }
            $set = $matched->getValue();
        }
        unset($this->keptSets[$key]);
        $before = $this->connectionChangeProbe->countsBefore();
        $valued = $this->fillValues(self::sortColumn($state), $set);
        if ($valued->isFailure()) {
            $this->dropSlot($set['slot']);

            return $this->failed('sorted', $valued);
        }
        [$set['values'], $set['valued']] = $valued->getValue();

        $order = self::quoted('order', $set['slot']);
        $orderedSql = self::orderedSql($state, self::quoted('matches', $set['slot']), self::quoted('values', $set['slot']));
        $this->connectionChangeProbe->forgetTempSet(self::tableName('order', $set['slot']));
        $ordered = $this->run([
            ['DROP TABLE IF EXISTS ' . self::quotedTemp('order', $set['slot']), []],
            ['CREATE TEMP TABLE ' . $order . ' (position INTEGER PRIMARY KEY, id INTEGER NOT NULL, matches INTEGER NOT NULL)', []],
            ['INSERT INTO ' . $order . ' (id, matches) ' . $orderedSql, []],
        ]);
        if ($ordered->isFailure()) {
            $this->dropSlot($set['slot']);

            return $this->failed('sorted', $ordered);
        }
        $orderRead = $this->connectionChangeProbe->watchedSince($before, [$orderedSql], [self::tableName('matches', $set['slot']), self::tableName('values', $set['slot'])]);
        $set['watched'] = ConnectionChangeProbe::joined([$set['matched'], $set['valued'], $orderRead]);
        $this->connectionChangeProbe->keepTempSet(self::tableName('order', $set['slot']), $set['watched']);
        $set['order'] = self::orderKey($state);
        $this->keptSets[$key] = $set;
        $this->sharedSets->store(self::sharedKey($state), $set, self::tableName('order', $set['slot']), $this->sharedSets->now())->log($this->resultHandler, __METHOD__);
        $this->logger->debug(sprintf(
            'Posters view set of %s titles in %.1fms.',
            CountFormatter::format($set['titles']),
            ($this->monotonicClock->now() - $startedAt) * 1000,
        ), LogCategory::forClass(self::class));

        return Result::successWithArray(self::described($set), 'Posters view set filled.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** Records the connection's marks after the request's own TEMP writes, so only a later change drops the sets. */
    public function keep(): void
    {
        $marks = $this->connectionChangeProbe->read(self::TABLE_PREFIX);
        $this->dataVersion = $marks?->dataVersion;
        $this->totalChanges = $marks?->totalChanges;
    }

    /** Drops every set's tables, so the next request fills its set again. */
    public function dropKeptSets(): void
    {
        foreach ($this->keptSets as $set) {
            $this->dropSlot($set['slot']);
        }
        $this->keptSets = [];
        $this->dropCounted();
    }

    /** Drops the table of how many files of each title count, which the next sort that reads it fills again. */
    private function dropCounted(): void
    {
        $this->connectionChangeProbe->forgetTempSet(self::COUNTED_TABLE);
        $this->run([['DROP TABLE IF EXISTS ' . self::quotedCounted('temp.'), []]])->log($this->resultHandler, __METHOD__);
        $this->countedKept = false;
        $this->countedWatched = null;
    }

    /**
     * Writes the values the set is ordered by into its table, and answers the column they are of
     * with the change counts they were filled at. Values the order reads from their own tables
     * are no table of the set, so they add no counts here, and the order counts what it reads.
     *
     * @param KeptTitleSet $set
     * @return Result<array{0: string, 1: array<string, int>|null}>
     */
    private function fillValues(string $columnKey, array $set): Result
    {
        if ($set['values'] === $columnKey) {
            return Result::successWithArray([$set['values'], $set['valued']], '', LogLevel::Debug);
        }
        if (TitleColumnValues::rowsSql($columnKey) !== null || $columnKey === TitleColumnValues::TITLE_COLUMN) {
            return Result::successWithArray([$set['values'], []], '', LogLevel::Debug);
        }
        $valuesTable = self::tableName('values', $set['slot']);
        $this->connectionChangeProbe->forgetTempSet($valuesTable);
        $values = self::quoted('values', $set['slot']);
        $made = [
            ['DROP TABLE IF EXISTS ' . self::quotedTemp('values', $set['slot']), []],
            ['CREATE TEMP TABLE ' . $values . ' (id INTEGER PRIMARY KEY, v)', []],
        ];
        if (TitleColumnValues::isSlow($columnKey)) {
            $filled = $this->fillPreparedValues($columnKey, $values, $made);
            if ($filled->isFailure()) {
                return $filled;
            }
            $valued = $filled->getValue() === [] ? null : $filled->getValue();
            $this->connectionChangeProbe->keepTempSet($valuesTable, $valued);

            return Result::successWithArray([$columnKey, $valued], '', LogLevel::Debug);
        }
        $sql = TitleColumnValues::sql($columnKey, self::quotedCounted());
        if ($sql === null) {
            return Result::invalidArgumentFailure('Titles cannot be sorted by ' . $columnKey . '.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $sharedKey = $columnKey . ' ' . hash('sha256', $sql);
        $stored = $this->storedValues($sharedKey, $values, $made);
        if ($stored !== null) {
            $this->connectionChangeProbe->keepTempSet($valuesTable, $stored);

            return Result::successWithArray([$columnKey, $stored], '', LogLevel::Debug);
        }
        $before = $this->connectionChangeProbe->countsBefore();
        if (!$this->countedKept) {
            $this->connectionChangeProbe->forgetTempSet(self::COUNTED_TABLE);
            array_unshift(
                $made,
                ['DROP TABLE IF EXISTS ' . self::quotedCounted('temp.'), []],
                ['CREATE TEMP TABLE ' . self::quotedCounted() . ' (t INTEGER PRIMARY KEY, n INTEGER NOT NULL)', []],
                ['INSERT INTO ' . self::quotedCounted() . ' (t, n) ' . TitleColumnValues::countedFilesSql(), []],
            );
        }
        $filled = $this->run([...$made, ['INSERT INTO ' . $values . ' (id, v) ' . $sql, []]]);
        if ($filled->isFailure()) {
            return $filled;
        }
        if (!$this->countedKept) {
            $this->countedWatched = $this->connectionChangeProbe->watchedSince($before, [TitleColumnValues::countedFilesSql()]);
            $this->connectionChangeProbe->keepTempSet(self::COUNTED_TABLE, $this->countedWatched);
        }
        $this->countedKept = true;
        $valued = $this->connectionChangeProbe->watchedSince($before, [$sql]);
        $this->connectionChangeProbe->keepTempSet($valuesTable, $valued);
        if ($valued !== null && $valued !== []) {
            $this->storeValues($sharedKey, $valued, $values);
        }

        return Result::successWithArray([$columnKey, $valued], '', LogLevel::Debug);
    }

    /**
     * Makes the TEMP table of values `$values` with `$made` and fills it from the values another
     * worker stored under `$sharedKey`, when they still hold, and answers the change counts they were
     * read at, or null when none are stored or the copy failed, and then the caller reads them.
     *
     * @param list<array{0: string, 1: array<string, array{0: mixed, 1: int}>}> $made
     * @return array<string, int>|null
     */
    private function storedValues(string $sharedKey, string $values, array $made): ?array
    {
        $stored = $this->sharedQuerySets->find(SharedQuerySets::TITLE_VALUES, [$sharedKey])[$sharedKey] ?? null;
        $table = $stored === null ? null : ($stored['meta']['table'] ?? null);
        if ($stored === null || !is_string($table) || !str_starts_with($table, self::SHARED_VALUES_PREFIX)
            || !SharedQuerySets::holds($stored['watched'], $this->connectionChangeProbe->changeCounts())) {
            return null;
        }
        $copied = $this->run([...$made, ['INSERT INTO ' . $values . ' (id, v) SELECT id, v FROM "runtime".' . SqlIdentifier::quote($table)->quoted, []]]);
        if ($copied->isFailure()) {
            return null;
        }
        $this->sharedQuerySets->touch($stored['id']);

        return $stored['watched'];
    }

    /**
     * Stores the values of the TEMP table `$values`, read at the change counts `$valued`, under
     * `$sharedKey` in a table of their own, so the other worker orders by them without reading
     * them again. A failed store leaves them to this worker.
     *
     * @param array<string, int> $valued
     */
    private function storeValues(string $sharedKey, array $valued, string $values): void
    {
        $this->sharedQuerySets->store(SharedQuerySets::TITLE_VALUES, $sharedKey, $valued, ['table' => ''], function (int $id) use ($values): bool {
            $table = SqlIdentifier::quote(self::SHARED_VALUES_PREFIX . $id)->quoted;

            return $this->run([
                ['CREATE TABLE "runtime".' . $table . ' (id INTEGER PRIMARY KEY, v)', []],
                ['INSERT INTO "runtime".' . $table . ' (id, v) SELECT id, v FROM ' . $values, []],
                ['UPDATE "runtime"."cache_query_sets" SET meta_json = json_object(\'table\', \'' . self::SHARED_VALUES_PREFIX . $id . '\') WHERE id = ' . $id, []],
            ])->isSuccess();
        }, SettingsRegistry::TITLE_VALUES_SHARED);
    }

    /**
     * Writes the values a request prepared, and answers the change counts they were read at, or
     * an empty list when no count covers what they read. A block of a view whose file is gone
     * prepares them itself, where no other request is reading some.
     *
     * @param list<array{0: string, 1: array<string, array{0: mixed, 1: int}>}> $made
     * @return Result<array<string, int>>
     */
    private function fillPreparedValues(string $columnKey, string $values, array $made): Result
    {
        if ($this->sortValues->hasToBePrepared($columnKey, true)) {
            $prepared = $this->sortValues->prepare($columnKey, bin2hex(random_bytes(8)));
            if ($prepared->isFailure()) {
                return $prepared;
            }
            if ($prepared->getValue() !== 'ready') {
                return Result::runtimeFailure('Another sort is being worked out.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
            }
        }
        $ready = $this->run($made);

        return $ready->isFailure() ? $ready : $this->sortValues->copyTo($values, $columnKey)->log($this->resultHandler, __METHOD__);
    }

    /** @return Result<KeptTitleSet> */
    private function fillMatches(MediaQueryState $state): Result
    {
        // Read before the matches are, so a file that arrives meanwhile moves it.
        $stamp = $this->stampOf($state);
        $slot = $this->freeSlot();
        $table = self::quoted('matches', $slot);
        $query = $this->mediaTableQueryBuilder->buildTitleMatchSetQuery($state);
        $this->forgetSlot($slot);
        $before = $this->connectionChangeProbe->countsBefore();
        $filled = $this->run([
            ...self::dropStatements($slot),
            ['CREATE TEMP TABLE ' . $table . ' (id INTEGER, matches INTEGER NOT NULL)', []],
        ]);
        $key = self::filterKey($state);
        $stored = $filled->isSuccess() ? $this->storedMatches($key, $table) : null;
        if ($filled->isSuccess() && $stored === null && !$this->filledFromKeptView($state, $table)) {
            $filled = $this->run([['INSERT INTO ' . $table . ' (id, matches) ' . $query->sql, $query->bindings]]);
        }
        if ($filled->isSuccess()) {
            $filled = $this->run([['CREATE TEMP TABLE ' . self::quoted('values', $slot) . ' (id INTEGER PRIMARY KEY, v)', []]]);
        }
        if ($filled->isFailure()) {
            $this->dropSlot($slot);

            return $this->failed('read', $filled);
        }
        $totalsSql = 'SELECT COUNT(m.id) AS titles, COALESCE(SUM(CASE WHEN m.id IS NOT NULL THEN m.matches END), 0) AS matches,'
            . ' COALESCE(SUM(CASE WHEN m.id IS NULL THEN m.matches END), 0) AS untitled,'
            . ' COALESCE(SUM(mt.kind = :album), 0) AS albums FROM ' . $table . ' m LEFT JOIN media_titles mt ON mt.id = m.id';
        $totals = $this->sqliteStatementRunner->fetchOne(
            /* sql-identifier: a quoted constant */
            $totalsSql,
            [':album' => [MediaKind::Music->titleKind(), SQLITE3_TEXT]],
            'titles totals',
            LogCategory::forClass(self::class),
        );
        $row = $totals->isSuccess() ? $totals->getValue() : null;
        if ($row === null) {
            $this->dropSlot($slot);

            return $this->failed('counted', $totals);
        }
        $titles = RowCast::int($row['titles'] ?? null);
        $matched = $stored ?? $this->connectionChangeProbe->watchedSince($before, [$query->sql, $totalsSql], [self::tableName('matches', $slot)]);
        $this->connectionChangeProbe->keepTempSet(self::tableName('matches', $slot), $matched);
        if ($stored === null && $matched !== null) {
            $this->storeMatches($key, $matched, $table);
        }

        return Result::successWithArray([
            'slot' => $slot,
            'order' => '',
            'values' => '',
            'filled_at' => $this->monotonicClock->now(),
            'titles' => $titles,
            'matches' => RowCast::int($row['matches'] ?? null),
            'untitled' => RowCast::int($row['untitled'] ?? null),
            'albums_only' => $titles > 0 && RowCast::int($row['albums'] ?? null) === $titles,
            'stamp' => $stamp,
            'matched' => $matched,
            'valued' => [],
            'watched' => null,
        ], 'Posters view matches read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Fills the set's matches, `$table`, from the matches another worker stored under `$key`, when
     * they still hold, and answers the change counts they were read at, or null when none are stored
     * or the copy failed, and then the caller matches the files itself.
     *
     * @return array<string, int>|null
     */
    private function storedMatches(string $key, string $table): ?array
    {
        $stored = $this->sharedQuerySets->find(SharedQuerySets::TITLE_MATCHES, [$key])[$key] ?? null;
        if ($stored === null || !SharedQuerySets::holds($stored['watched'], $this->connectionChangeProbe->changeCounts())) {
            return null;
        }
        $copied = $this->run([[
            'INSERT INTO ' . $table . ' (id, matches) SELECT media_title_id, match_count FROM "runtime"."cache_query_set_groups" WHERE set_id = :set',
            [':set' => [$stored['id'], SQLITE3_INTEGER]],
        ]]);
        if ($copied->isFailure()) {
            return null;
        }
        $this->sharedQuerySets->touch($stored['id']);

        return $stored['watched'];
    }

    /**
     * Stores the matches of the TEMP table `$table`, read at the change counts `$matched`, under
     * `$key`, so the other worker orders them in another sort without matching the library again.
     * A title is a group with no folder, and the files of no title are the group of no title. A
     * failed store leaves them to this worker.
     *
     * @param array<string, int> $matched
     */
    private function storeMatches(string $key, array $matched, string $table): void
    {
        $this->sharedQuerySets->store(SharedQuerySets::TITLE_MATCHES, $key, $matched, [], fn(int $id): bool => $this->run([[
            'INSERT INTO "runtime"."cache_query_set_groups" (set_id, directory, media_title_id, match_count) SELECT :set, \'\', id, matches FROM ' . $table,
            [':set' => [$id, SQLITE3_INTEGER]],
        ]])->isSuccess(), SettingsRegistry::TITLE_SETS_SHARED);
    }

    /**
     * Fills the set's matches, `$table`, from the view {@see KeptFolderViews} keeps of the request's
     * filter, each title a folder of its files, and says whether it did. The kept view is first
     * brought up to date from the journal of changed files, which reads only the files that
     * changed since, so after a scan's commit a set is ordered and stored again without matching
     * every file of the library, which took 1.1 to 1.2 s with the disk cache dropped on a library
     * of more than 500,000 files. A view is kept as the Folder views are: built as a task run starts when
     * a page read it in the last day, or while a run runs, and read by every later page, so a
     * view a run never built is matched the usual way. The view's lock is held throughout, so one
     * worker brings it up to date at a time.
     */
    private function filledFromKeptView(MediaQueryState $state, string $table): bool
    {
        if (!self::keptAcrossWrites($state)) {
            return false;
        }
        $key = self::KEPT_VIEW_PREFIX . $state->cacheKey();

        return $this->folderCountLock->run($key, function () use ($state, $key, $table): bool {
            $startedAt = $this->monotonicClock->now();
            $totals = $this->keptViews->totals($key, fn(bool $changedOnly): BuiltQuery => $this->mediaTableQueryBuilder->buildTitleMembershipQuery($state, $changedOnly));
            $copied = $totals !== null && $this->keptViews->copyFolders($key, $totals['total_files'], $table, 'id', 'matches');
            if ($copied) {
                $this->logger->debug(sprintf(
                    'Posters view matches read from the kept view in %.1fms (files=%s).',
                    ($this->monotonicClock->now() - $startedAt) * 1000,
                    CountFormatter::format($totals['total_files']),
                ), LogCategory::forClass(self::class));
            }

            return $copied;
        });
    }

    /**
     * Whether {@see KeptFolderViews} may keep the request's matches: a filter with no date that
     * names a time from now, and no search, folder, path, task results, Also Show mode, filter set
     * kept in TEMP, or list of removed files, each of which makes a view of its own that a person
     * opens once, as a Folder view is kept.
     */
    private static function keptAcrossWrites(MediaQueryState $state): bool
    {
        return $state->q === '' && $state->path === '' && !$state->directChildrenOnly && $state->titleExtentPath === null
            && $state->taskResultJobId === null && $state->filterMembership === null && $state->materializedFilterSets === []
            && !$state->listsRemovedFiles() && self::filterKey($state) === $state->cacheKey();
    }

    /**
     * The SELECT that puts a set's titles in the view's order, by name and then by id where the
     * value is the same. A name sorts as Sonarr and Plex sort it, without the punctuation it starts
     * with and then without The, A, or An. One of punctuation alone sorts as it is.
     */
    private static function orderedSql(MediaQueryState $state, string $matchesTable, string $valuesTable): string
    {
        $text = ' COLLATE ' . ($state->naturalSort ? NaturalCollation::NAME : 'NOCASE');
        $name = self::nameSql() . $text;
        $direction = $state->postersDirection === 'desc' ? 'DESC' : 'ASC';
        $column = self::sortColumn($state);
        $selected = 'SELECT m.id, m.matches FROM ' . $matchesTable . ' m CROSS JOIN media_titles mt ON mt.id = m.id';
        if ($column === TitleColumnValues::TITLE_COLUMN) {
            return $selected . ' ORDER BY ' . $name . ' ' . $direction . ', ' . $name . ' ASC, mt.id ASC';
        }
        $rows = TitleColumnValues::rowsSql($column);

        return $selected . ' LEFT JOIN ' . ($rows === null ? $valuesTable : '(' . $rows . ')') . ' x ON x.id = mt.id'
            . ' ORDER BY x.v' . (TitleColumnValues::isNumber($column) ? '' : $text) . ' ' . $direction . ' NULLS LAST, ' . $name . ' ASC, mt.id ASC';
    }

    /**
     * The text a title's name sorts by. A title no source named sorts by its folder's own name,
     * which is what its card shows. Most names need no character looked at past their first, and
     * the cases for them keep the sort of 14,000 titles as fast as one by the whole name.
     */
    private static function nameSql(): string
    {
        $bare = static fn(string $name): string => "COALESCE(NULLIF(ltrim({$name}, " . self::LEADING_PUNCTUATION . "), ''), {$name})";
        $sorted = static function (string $name) use ($bare): string {
            $text = $bare($name);

            return "CASE WHEN {$text} LIKE 'the %' THEN " . $bare("substr({$text}, 5)")
                . " WHEN {$text} LIKE 'an %' THEN " . $bare("substr({$text}, 4)")
                . " WHEN {$text} LIKE 'a %' THEN " . $bare("substr({$text}, 3)") . " ELSE {$text} END";
        };

        return "CASE WHEN mt.title GLOB '[0-9B-SU-Zb-su-z]*' THEN mt.title"
            . " WHEN mt.title GLOB '[Tt][Hh][Ee] [0-9A-Za-z]*' THEN substr(mt.title, 5)"
            . " WHEN mt.title GLOB '[Aa] [0-9A-Za-z]*' THEN substr(mt.title, 3)"
            . " WHEN mt.title GLOB '[Aa][Nn] [0-9A-Za-z]*' THEN substr(mt.title, 4)"
            . " WHEN mt.title GLOB '[ATat][0-9A-Za-z]*' AND mt.title NOT LIKE 'the %' AND mt.title NOT LIKE 'an %' THEN mt.title"
            . " WHEN mt.title <> '' THEN " . $sorted('mt.title')
            . ' ELSE ' . $sorted("replace(mt.title_path, rtrim(mt.title_path, replace(mt.title_path, '/', '')), '')") . ' END';
    }

    /**
     * @param KeptTitleSet $set
     * @return TitleSet
     */
    private static function described(array $set): array
    {
        return [
            'table' => self::quotedTemp('order', $set['slot']),
            'titles' => $set['titles'],
            'matches' => $set['matches'],
            'untitled' => $set['untitled'],
            'albums_only' => $set['albums_only'],
        ];
    }

    /** What the files of a view with no filter and no search stand at, or null for any other view. */
    private function stampOf(MediaQueryState $state): ?int
    {
        if (!$state->isPersistable()) {
            return null;
        }
        $stamp = $this->fileStamps->stamp($state->scopeLibraryIds())->log($this->resultHandler, __METHOD__);

        return $stamp->isSuccess() ? $stamp->getValue() : null;
    }

    /**
     * What a set's matches depend on, with the times the filter's dates name now when one names a
     * time from now, see {@see MediaQueryState::keptKey()}.
     */
    private static function filterKey(MediaQueryState $state): string
    {
        return $state->keptKey(time());
    }

    /** The column the titles are in the order of, which is the title where a request names none. */
    private static function sortColumn(MediaQueryState $state): string
    {
        return $state->postersSort === '' ? TitleColumnValues::TITLE_COLUMN : $state->postersSort;
    }

    /** What names a set in runtime.db: its matches and its order. */
    private static function sharedKey(MediaQueryState $state): string
    {
        return self::filterKey($state) . ' | ' . self::orderKey($state);
    }

    private static function orderKey(MediaQueryState $state): string
    {
        return self::sortColumn($state) . ' ' . $state->postersDirection . ($state->naturalSort ? ' natural' : '');
    }

    /**
     * @param Result<mixed> $cause
     * @return Result<never>
     */
    private function failed(string $what, Result $cause): Result
    {
        return Result::databaseFailure('The titles of the view could not be ' . $what . '. ' . $cause->getMessage())->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Runs the statements up to the first failure.
     *
     * @param list<array{0: string, 1: array<string, array{0: mixed, 1: int}>}> $statements
     * @return Result<int>
     */
    private function run(array $statements): Result
    {
        $ran = Result::successWithInt(0);
        foreach ($statements as [$sql, $bindings]) {
            /* sql-identifier: the table names are constants quoted through SqlIdentifier and the match set is a bound statement */
            $ran = $this->sqliteStatementRunner
                ->execute($sql, $bindings, 'posters view', LogCategory::forClass(self::class))
                ->log($this->resultHandler, __METHOD__);
            if ($ran->isFailure()) {
                return $ran;
            }
        }

        return $ran;
    }

    /** The lowest slot no kept set holds, or the slot of the set used longest ago, which it drops. */
    private function freeSlot(): int
    {
        $taken = array_column($this->keptSets, 'slot');
        for ($slot = 1; $slot <= SettingsRegistry::TITLE_SETS_KEPT; $slot++) {
            if (!in_array($slot, $taken, true)) {
                return $slot;
            }
        }
        $oldest = (string) array_key_first($this->keptSets);
        $slot = $this->keptSets[$oldest]['slot'];
        unset($this->keptSets[$oldest]);

        return $slot;
    }

    private function dropSlot(int $slot): void
    {
        $this->forgetSlot($slot);
        $this->run(self::dropStatements($slot))->log($this->resultHandler, __METHOD__);
    }

    /** Tells the probe that the tables of `$slot` hold no kept set, before they are filled again or dropped. */
    private function forgetSlot(int $slot): void
    {
        foreach (['matches', 'order', 'values'] as $part) {
            $this->connectionChangeProbe->forgetTempSet(self::tableName($part, $slot));
        }
    }

    /** @param 'matches'|'order'|'values' $part */
    private static function tableName(string $part, int $slot): string
    {
        return self::TABLE_PREFIX . $part . '_' . $slot;
    }

    /** @return list<array{0: string, 1: array<string, array{0: mixed, 1: int}>}> */
    private static function dropStatements(int $slot): array
    {
        return [
            ['DROP TABLE IF EXISTS ' . self::quotedTemp('matches', $slot), []],
            ['DROP TABLE IF EXISTS ' . self::quotedTemp('order', $slot), []],
            ['DROP TABLE IF EXISTS ' . self::quotedTemp('values', $slot), []],
        ];
    }

    private static function quotedCounted(string $schema = ''): string
    {
        return SqlIdentifier::quote($schema . self::COUNTED_TABLE)->quoted;
    }

    /** @param 'matches'|'order'|'values' $part */
    private static function quoted(string $part, int $slot): string
    {
        return SqlIdentifier::quote(self::TABLE_PREFIX . $part . '_' . $slot)->quoted;
    }

    /** @param 'matches'|'order'|'values' $part */
    private static function quotedTemp(string $part, int $slot): string
    {
        return SqlIdentifier::quote('temp.' . self::TABLE_PREFIX . $part . '_' . $slot)->quoted;
    }
}
