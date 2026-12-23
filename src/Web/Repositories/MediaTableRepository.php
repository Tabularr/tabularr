<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Config\SettingsRegistry;
use App\Core\Database\BuiltQuery;
use App\Core\Database\Changes\ConnectionChangeMarks;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlBoundValues;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Libraries\FolderGroupCountCacheRepository;
use App\MediaTable\Fields\CalculatedFieldCatalog;
use App\MediaTable\Presets\AdditionalFiles;
use App\Web\Models\MediaQueryState;
use App\Web\Models\MediaTableRow;
use App\Web\Query\AdditionalFilesMaterializer;
use App\Web\Query\CalculatedRollupMaterializer;
use App\Web\Query\FilterSetMaterializer;
use App\Web\Query\FlatSortPlan;
use App\Web\Query\FlatSortPlanBuilder;
use App\Web\Query\FolderCountLock;
use App\Web\Query\KeptFlatOrders;
use App\Web\Query\MediaTableIndexHints;
use App\Web\Query\MediaTableJoins;
use App\Web\Query\MediaTableOrdering;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Query\MediaTableWhereBuilder;
use App\Web\Query\TransientCountMemo;

/**
 * Loads the media table for a request: a page of rows and its total, the matching ids and
 * paths, the ids between two rows, the selection count and one row by id.
 */
class MediaTableRepository
{
    /** The TEMP table {@see self::openRowList()} fills. */
    private const string ROW_LIST = 'tbr_row_list';

    /** The matching files a list sorts, and the values it sorts them by. */
    private const string ROW_LIST_MATCHES = 'tbr_row_list_matches';
    private const string ROW_LIST_KEYS = 'tbr_row_list_keys';

    /** The files whose sort values one statement reads, which takes about a second of the slowest sort. */
    private const int ROW_LIST_KEY_ROWS = 20_000;

    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        MainDatabase                 $mainDatabase,
        private readonly LoggerInterface                 $logger,
        private readonly MediaTableQueryBuilder          $mediaTableQueryBuilder,
        SqliteRunnerFactory             $sqliteRunnerFactory,
        private readonly MediaTableRowHydrator           $rowHydrator,
        private readonly FolderInterleavedPaginator      $folderInterleavedPaginator,
        private readonly CalculatedRollupMaterializer    $calculatedRollupMaterializer,
        private readonly FilterSetMaterializer           $filterSetMaterializer,
        private readonly AdditionalFilesMaterializer       $additionalFilesMaterializer,
        private readonly FolderGroupCountCacheRepository $countCache,
        private readonly ResultHandler  $resultHandler,
        private readonly TransientCountMemo $transientCountMemo,
        private readonly SearchFileEstimate $searchFileEstimate,
        private readonly int $rowListKeyRows = self::ROW_LIST_KEY_ROWS,
        private readonly ?KeptFlatOrders $keptFlatOrders = null,
        private readonly ?FolderCountLock $countLock = null,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * A page of rows and its total. `total_matches` and each folder's `match_count` are set
     * while Additional files shows more than the matches, and each row carries its match mark.
     *
     * @param string[] $visibleColumnKeys
     * @return Result<array{rows: list<MediaTableRow>, total_rows: int, total_files: int, total_matches: int|null, folder_plan?: list<array{kind: string, group_label?: string, file_count?: int, count?: int, match_count?: int}>, counted?: bool}>
     */
    public function fetchRows(MediaQueryState $state, array $visibleColumnKeys = []): Result
    {
        if ($state->folderSort !== '') {
            // Looked up before the request writes to TEMP, which a kept order is read against.
            $state->folderSetHeld = $this->folderInterleavedPaginator->holdsOrder($state);
        }

        // A block of a Flat view whose order is kept reads none of the TEMP sets below, because
        // the order holds the files the filter shows, so it is read before any is built. Also
        // Show mode marks each row against a set of its own, so its blocks take the full path.
        if (!$state->additionalFilesApplies()) {
            $kept = $this->keptFlatBlock($state, $visibleColumnKeys);
            if ($kept !== null) {
                return $kept->isFailure() ? $kept : Result::successWithArray(
                    $this->withFilterMatches($kept->getValue(), $state, $state),
                    'Table query complete.',
                    LogLevel::Verbose,
                )->withCategory(LogCategory::forClass(self::class));
            }
        }

        return $this->inMaterializedRequest($state, $visibleColumnKeys, function (MediaQueryState $tableState) use ($state, $visibleColumnKeys): Result {
            // A view whose own query cannot be kept may keep an order that reads the sets just read.
            $kept = $state->additionalFilesApplies() ? null : $this->keptFlatBlock($tableState, $visibleColumnKeys, true);
            $result = $kept ?? $this->fetchRowsInner($tableState, $visibleColumnKeys);
            if ($result->isFailure()) {
                return $result;
            }

            return Result::successWithArray(
                $this->withFilterMatches($result->getValue(), $state, $tableState),
                'Table query complete.',
                LogLevel::Verbose,
            )->withCategory(LogCategory::forClass(self::class));
        });
    }

    /**
     * Every folder the folder view lists, in its order, with its file count, see
     * {@see FolderInterleavedPaginator::outline()}.
     *
     * @param string[] $visibleColumnKeys
     * @return Result<list<array{label: string, count: int}>>
     */
    public function folderOutline(MediaQueryState $state, array $visibleColumnKeys = []): Result
    {
        if ($state->folderSort !== '') {
            // Looked up before the request writes to TEMP, which a kept order is read against.
            $state->folderSetHeld = $this->folderInterleavedPaginator->holdsOrder($state);
        }

        return $this->inMaterializedRequest($state, $visibleColumnKeys, fn(MediaQueryState $tableState): Result => $this->folderInterleavedPaginator->outline($tableState, $visibleColumnKeys));
    }

    /**
     * Runs `$read` with the request's filter sets read once, for a statement over its matches that
     * this class does not build. Also Show does not apply, so the matches are the filter's own.
     *
     * @template T
     * @param \Closure(MediaQueryState): Result<T> $read
     * @return Result<T>
     */
    public function inFilterRequest(MediaQueryState $state, \Closure $read): Result
    {
        $matching = clone $state;
        $matching->additionalFiles = AdditionalFiles::MatchingFiles;

        return $this->inMaterializedRequest($matching, [], $read);
    }

    /**
     * How many files the request's filters match in every library, for a table the Libraries menu
     * narrows to fewer libraries that shows none. Only the library scope widens, so the path, the
     * search, and the work folders stay as the table has them, and the count is the one a Flat view
     * of all libraries counts, kept for every worker as that one is, see {@see self::countRows()}.
     *
     * @return Result<int>
     */
    public function countInAllLibraries(MediaQueryState $state): Result
    {
        $wide = clone $state;
        $wide->activeLibraryIds = [];
        $wide->view = 'flat';
        $wide->postersView = false;
        $wide->showsTitles = false;
        $wide->folderSort = '';
        $wide->knownTotalRows = null;
        $wide->countsAfterPage = false;
        $wide->sortedPageIds = null;

        return $this->inFilterRequest($wide, fn(MediaQueryState $counting): Result => $this->countRows($counting));
    }

    /**
     * Runs `$read` with the request's filter sets and Also Show matches read once, for a statement
     * over the files Folder view lists that this class does not build.
     *
     * @template T
     * @param string[] $columnKeys
     * @param \Closure(MediaQueryState): Result<T> $read
     * @return Result<T>
     */
    public function inFolderRequest(MediaQueryState $state, array $columnKeys, \Closure $read): Result
    {
        return $this->inMaterializedRequest($state, $columnKeys, $read);
    }

    /**
     * Runs `$read` with the request's rollups, filter sets, and Additional files matches each
     * read once, and hands it the state its statements run in.
     *
     * @template T
     * @param string[] $visibleColumnKeys
     * @param \Closure(MediaQueryState): Result<T> $read
     * @return Result<T>
     */
    private function inMaterializedRequest(MediaQueryState $state, array $visibleColumnKeys, \Closure $read): Result
    {
        // The kept Additional files match sets and filter sets are checked first, because the
        // TEMP writes below move the connection's change count the check reads.
        $this->additionalFilesMaterializer->openRequest();
        $this->filterSetMaterializer->openRequest();
        $materializedRollups = false;
        // Whether a page of the search starts from the files it may find, asked once a request.
        $state->searchFindsFewFiles = $this->searchFileEstimate->findsFewFiles($state);

        // `finally`, because the connection outlives the request: a TEMP table a thrown
        // query left behind would sit on this FrankenPHP worker until one of a later
        // request's tables happened to take its name.
        try {
            // Global calculated rollups (needed by filters, sorts, or unpaged output) can be
            // referenced by several queries below. Materialize each once into a TEMP table
            // for the duration of this fetch so every query joins the shared result. A
            // projection-only calculated field on a bounded page is intentionally a no-op
            // here; the query builder groups the page's own rows after selecting IDs.
            $materializedRollups = $this->calculatedRollupMaterializer->materializeForRequest($state, $visibleColumnKeys);
            // Then the filter sets, which may read a rollup this request just materialized.
            // A filter whose predicate lives on a child table is answered once here instead of
            // once per candidate file in each of this fetch's queries; the count query pays
            // that pass whatever happens, so sharing it is the whole gain. A set an earlier
            // request kept answers without that pass.
            $this->filterSetMaterializer->materializeForRequest($state);

            // An Also Show mode request reads its matches once, after the filter sets it may
            // read, or reuses the set an earlier request kept, and every statement below
            // tests membership in them instead of the filter.
            return $read($this->additionalFilesMaterializer->materializeForRequest($state) ?? $state);
        } finally {
            // The kept filter set tables stay on the connection, but a later request may drop
            // them, so the caller's state stops naming them.
            $state->materializedFilterSets = [];
            if ($materializedRollups) {
                $this->calculatedRollupMaterializer->cleanup();
            }
            $this->filterSetMaterializer->closeRequest();
            $this->additionalFilesMaterializer->closeRequest();
        }
    }

    /**
     * Lists every file the table matches, in the table's order, and answers how many. One
     * statement chooses the files, so they are the table's at one moment whatever changes while
     * the list is ordered and its rows are read. The list is a TEMP table on disk, and the
     * caller ends it with {@see self::closeRowList()}.
     *
     * @return Result<int>
     */
    public function openRowList(MediaQueryState $state): Result
    {
        $unpaged = clone $state;
        $unpaged->perPage = null;
        $unpaged->page = 1;

        return $this->inMaterializedRequest($unpaged, [], fn(MediaQueryState $tableState): Result => MediaTableOrdering::sortsByFileColumn($tableState)
            ? $this->listInOrder($tableState)
            : $this->listByKeys($tableState));
    }

    /**
     * Fills the list from one ordered statement, for a sort that reads `media_files` alone.
     *
     * @return Result<int>
     */
    private function listInOrder(MediaQueryState $state): Result
    {
        $query = $this->mediaTableQueryBuilder->buildRowListQuery($state);

        return $this->runListStatements([
            ...self::newListStatements(self::ROW_LIST),
            ['INSERT INTO ' . self::ROW_LIST . ' (id) SELECT id FROM (' . $query->sql . ')', $query->bindings],
        ]);
    }

    /**
     * Fills the list from the matching ids, the sort values of {@see self::$rowListKeyRows} files
     * at a time, and a sort of those values. A sort by an actor reads about 6 s of them on a
     * 138,000-file library, and no one statement holds a read of the library for that long. A
     * file whose sort value changes meanwhile sorts by the one read, and a file purged before
     * its value was read is listed last.
     *
     * @return Result<int>
     */
    private function listByKeys(MediaQueryState $state): Result
    {
        $matches = $this->mediaTableQueryBuilder->buildAllIdsQuery($state, true);
        $listed = $this->runListStatements([
            ...self::newListStatements(self::ROW_LIST_MATCHES),
            ['INSERT INTO ' . self::ROW_LIST_MATCHES . ' (id) ' . $matches->sql, $matches->bindings],
        ]);
        if ($listed->isFailure()) {
            return $listed;
        }
        $total = $listed->getValue();

        $keys = $this->mediaTableQueryBuilder->buildRowListKeys($state, 'SELECT id FROM temp.' . self::ROW_LIST_MATCHES . ' WHERE position > :after AND position <= :upto');
        $statements = [
            ['DROP TABLE IF EXISTS temp.' . self::ROW_LIST_KEYS, []],
            ['CREATE TEMP TABLE ' . self::ROW_LIST_KEYS . ' (' . implode(', ', ['id INTEGER NOT NULL', ...$keys->columns]) . ')', []],
        ];
        for ($after = 0; $after < $total; $after += $this->rowListKeyRows) {
            $statements[] = ['INSERT INTO ' . self::ROW_LIST_KEYS . ' ' . $keys->selectSql, [
                ':after' => [$after, SQLITE3_INTEGER],
                ':upto' => [$after + $this->rowListKeyRows, SQLITE3_INTEGER],
            ]];
        }
        $ordered = $this->runListStatements([
            ...$statements,
            ...self::newListStatements(self::ROW_LIST),
            ['INSERT INTO ' . self::ROW_LIST . ' (id) SELECT id FROM temp.' . self::ROW_LIST_KEYS . ' ORDER BY ' . $keys->orderBy, []],
        ]);
        if ($ordered->isFailure() || $ordered->getValue() === $total) {
            return $ordered;
        }

        $purged = $this->runListStatements([[
            'INSERT INTO ' . self::ROW_LIST . ' (id) SELECT id FROM temp.' . self::ROW_LIST_MATCHES
            . ' WHERE id NOT IN (SELECT id FROM temp.' . self::ROW_LIST_KEYS . ') ORDER BY position',
            [],
        ]]);

        return $purged->isFailure() ? $purged : Result::successWithInt($ordered->getValue() + $purged->getValue());
    }

    /** @return list<array{0: string, 1: array<string, array{0: mixed, 1: int}>}> */
    private static function newListStatements(string $table): array
    {
        return [
            ['DROP TABLE IF EXISTS temp.' . $table, []],
            ['CREATE TEMP TABLE ' . $table . ' (position INTEGER PRIMARY KEY, id INTEGER NOT NULL)', []],
        ];
    }

    /**
     * Runs the statements up to the first failure and answers the last one's rows.
     *
     * @param list<array{0: string, 1: array<string, array{0: mixed, 1: int}>}> $statements
     * @return Result<int>
     */
    private function runListStatements(array $statements): Result
    {
        $ran = Result::successWithInt(0);
        foreach ($statements as [$sql, $bindings]) {
            /* sql-identifier: the table names are constants and the list's SELECTs are the builder's bound statements */
            $ran = $this->sqliteStatementRunner->execute($sql, $bindings, 'row list', LogCategory::forClass(self::class));
            if ($ran->isFailure()) {
                return $ran;
            }
        }

        return $ran;
    }

    /**
     * The listed file ids after position `$after`, in the table's order.
     *
     * @return Result<list<int>>
     */
    public function rowListIds(int $after, int $limit): Result
    {
        $result = $this->sqliteStatementRunner->fetchColumnList(
            'SELECT id FROM temp.' . self::ROW_LIST . ' WHERE position > :after ORDER BY position LIMIT :limit',
            [':after' => [$after, SQLITE3_INTEGER], ':limit' => [$limit, SQLITE3_INTEGER]],
            'row list block',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }

        return Result::successWithArray(array_map(RowCast::int(...), array_values($result->getValue())));
    }

    /**
     * The rows of the listed files `$ids` names, in that order, whether or not a file still
     * matches or is still in the library. An id whose row was purged is left out.
     *
     * @param list<int> $ids
     * @param string[] $visibleColumnKeys
     * @return Result<list<MediaTableRow>>
     */
    public function fetchListedRows(MediaQueryState $state, array $ids, array $visibleColumnKeys): Result
    {
        $query = $this->mediaTableQueryBuilder->buildRowsByIdQuery($state, $ids, $visibleColumnKeys);
        $result = $this->sqliteStatementRunner->fetchAll($query->sql, $query->bindings, 'fetchListedRows', LogCategory::forClass(self::class));
        if ($result->isFailure()) {
            return $result;
        }
        $byId = [];
        foreach ($this->rowHydrator->hydrateRows($result->getValue()) as $row) {
            $byId[$row->id] = $row;
        }
        $rows = [];
        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $rows[] = $byId[$id];
            }
        }

        return Result::successWithArray($rows);
    }

    /** Drops the tables {@see self::openRowList()} filled. */
    public function closeRowList(): void
    {
        foreach ([self::ROW_LIST, self::ROW_LIST_MATCHES, self::ROW_LIST_KEYS] as $table) {
            /* sql-identifier: the table names are constants */
            $this->sqliteStatementRunner
                ->execute('DROP TABLE IF EXISTS temp.' . $table, [], 'row list cleanup', LogCategory::forClass(self::class))
                ->log($this->resultHandler, __METHOD__);
        }
    }

    /** @param string[] $visibleColumnKeys
     * @return Result<array{rows: list<MediaTableRow>, total_rows: int, total_files: int, folder_plan?: list<array{kind: string, group_label?: string, file_count?: int, count?: int}>, counted?: bool}>
     */
    private function fetchRowsInner(MediaQueryState $state, array $visibleColumnKeys): Result
    {
        if ($state->onlyFileIds !== null) {
            return $this->fetchRowsForIds($state, $state->onlyFileIds, $visibleColumnKeys);
        }

        // The folder view pages its interleaved sequence, so a folder header row is counted
        // in total_rows and emitted once at its canonical position. That keeps the grid's
        // index math exact. Every other view and mode uses the file-only path.
        if ($state->view === 'folder' && $state->mode === 'virtual') {
            return $this->folderInterleavedPaginator->fetch($state, $visibleColumnKeys);
        }

        $startedAt = $this->monotonicClock->now();

        // A block the grid fetches carries the total it already holds, and reporting it back
        // is exact: the count cannot change between two blocks of one scroll, and the grid
        // keeps the larger of its own total and the one it receives whatever arrives. Skipping it is the whole per-page cost under a wide filter
        // preset, where the count measured 2.8 to 5.2 s against 10 to 22 ms for the rows.
        // A first page never carries one, so a filter, library, path or search change is
        // still counted.
        //
        // What is left on such a page is the page query's own input rather than the count:
        // the filter-set pass, 57 to 624 ms for a set over the cap and 90 to 104 ms under
        // it, and the calculated rollup a calculated filter needs, about 1 s per page.
        // Caching either across requests is a separate decision with invalidation of its
        // own. The folder view is untouched: its count comes from cache_folder_counts, or
        // from TransientCountMemo for a filtered state, costs under 0.2 ms on a hit, and has
        // to be computed on a miss because the interleaved positions are derived from it.
        // The unscoped, unfiltered flat total comes from the same table, see countRows().
        $countStartedAt = $this->monotonicClock->now();
        $countIsClientKnown = $state->knownTotalRows !== null;
        if ($state->knownTotalRows !== null) {
            $totalRows = $state->knownTotalRows;
        } else {
            $countResult = $this->countRows($state, $visibleColumnKeys);
            if ($countResult->isFailure()) {
                return $countResult;
            }
            $totalRows = $countResult->getValue();
        }
        $countDurationMs = ($this->monotonicClock->now() - $countStartedAt) * 1000;
        // The total decides whether the page seeks an Also Show mode membership or walks
        // the sort index, see FilterMembership::seeksItsRows(), and whether it seeks its
        // filter's own index, see MediaTableIndexHints::filterSeekIndex().
        $state->filterMembership = $state->filterMembership?->withShownRows($totalRows);
        $state->countedRows = $totalRows;
        $narrowest = $this->findNarrowestRuleIndex($state);
        if ($narrowest->isFailure()) {
            return $narrowest;
        }

        $dataStartedAt = $this->monotonicClock->now();
        $state->sortedPageIds = $this->selectFlatSortedPageIds($state);
        try {
            $dataQuery = $this->mediaTableQueryBuilder->buildDataQuery($state, $visibleColumnKeys);

            $fetchResult = $this->sqliteStatementRunner->fetchAll(
                $dataQuery->sql,
                $dataQuery->bindings,
                'fetchRows',
                LogCategory::forClass(self::class),
            );
        } finally {
            if ($state->sortedPageIds !== null) {
                $this->dropFlatSortKeys();
                $state->sortedPageIds = null;
            }
        }

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $rows = $this->rowHydrator->hydrateRows($fetchResult->getValue());
        $dataDurationMs = ($this->monotonicClock->now() - $dataStartedAt) * 1000;

        $fetchedRows = count($rows);
        $totalPages = $state->perPage === null ? 1 : max((int) ceil($totalRows / max($state->perPage, 1)), 1);
        $durationMs = ($this->monotonicClock->now() - $startedAt) * 1000;

        $this->logger->debug(sprintf(
            'Table generated in %.2fms (fetched_rows=%d total_rows=%s count=%s page=%d total_pages=%s per_page=%s mode=%s view=%s column_preset=%s sort=%s dir=%s library=%s count_ms=%.2f data_ms=%.2f).',
            $durationMs,
            $fetchedRows,
            CountFormatter::format($totalRows),
            $countIsClientKnown ? 'client-known' : 'computed',
            $state->page,
            CountFormatter::format($totalPages),
            $state->perPage === null ? 'all' : (string) $state->perPage,
            $state->mode,
            $state->view,
            $state->columnPresetId ?? 'default',
            $state->sort,
            LogText::path($state->dir),
            $state->scopeLibraryIds() !== [] ? implode(',', $state->scopeLibraryIds()) : 'all',
            $countDurationMs,
            $dataDurationMs,
        ), LogCategory::forClass(self::class));
        $this->logger->debug('Rows=' . $fetchedRows . ' total=' . $totalRows . ' view=' . $state->view, LogCategory::forClass(self::class));

        /** @var array{rows: list<MediaTableRow>, total_rows: int, total_files: int} $payload */
        $payload = ['rows' => $rows, 'total_rows' => $totalRows, 'total_files' => $totalRows];
        /** @var Result<array{rows: list<MediaTableRow>, total_rows: int, total_files: int}> $result */
        $result = Result::successWithArray($payload, 'Table query complete.', LogLevel::Verbose)->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * Marks each row's filter match, and in an Also Show mode request adds the match total and
     * each folder header's number of matches. A row's mark is null when nothing narrows the
     * table, and a row of a Matching files load matches by construction.
     *
     * @param array{rows: list<MediaTableRow>, total_rows: int, total_files: int, folder_plan?: list<array{kind: string, group_label?: string, file_count?: int, count?: int}>} $payload
     * @return array{rows: list<MediaTableRow>, total_rows: int, total_files: int, total_matches: int|null, folder_plan?: list<array{kind: string, group_label?: string, file_count?: int, count?: int, match_count?: int}>}
     */
    private function withFilterMatches(array $payload, MediaQueryState $state, MediaQueryState $tableState): array
    {
        $match = $tableState->membershipMatchState;
        if (!$state->filterNarrows() || $match === null) {
            foreach ($payload['rows'] as $row) {
                $row->filterMatch = $state->filterNarrows() ? true : null;
            }
            return $payload + ['total_matches' => null];
        }

        // A failed mark leaves every row a match, so a failure never dims a row it cannot judge.
        $matched = $this->matchingIds($match, array_map(static fn(MediaTableRow $row): int => $row->id, $payload['rows']));
        foreach ($payload['rows'] as $row) {
            $row->filterMatch = $matched === null || isset($matched[$row->id]);
        }
        $payload['total_matches'] = $this->additionalFilesMaterializer->totalMatches();

        if (isset($payload['folder_plan'])) {
            $labels = [];
            foreach ($payload['folder_plan'] as $entry) {
                if ($entry['kind'] === 'folder') {
                    $labels[] = $entry['group_label'] ?? '';
                }
            }
            $counts = $this->additionalFilesMaterializer->matchCountsByDirectory($labels);
            foreach ($payload['folder_plan'] as $index => $entry) {
                if ($entry['kind'] === 'folder') {
                    $payload['folder_plan'][$index]['match_count'] = $counts[$entry['group_label'] ?? ''] ?? 0;
                }
            }
        }

        return $payload;
    }

    /**
     * The ids among `$ids` that `$match` matches, keyed by id. It runs the filter on these
     * files alone, so it costs a page rather than the library.
     *
     * @param list<int> $ids
     * @return array<int, true>|null Null when the statement failed.
     */
    private function matchingIds(MediaQueryState $match, array $ids): ?array
    {
        if ($ids === []) {
            return [];
        }

        $query = $this->mediaTableQueryBuilder->buildFilterMatchMarkQuery($match, $ids);
        $result = $this->sqliteStatementRunner
            ->fetchColumnList($query->sql, $query->bindings, 'filter match marks', LogCategory::forClass(self::class))
            ->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return null;
        }

        $matched = [];
        foreach ($result->getValue() as $id) {
            $matched[RowCast::int($id)] = true;
        }

        return $matched;
    }

    /**
     * Gives the state the index whose rules match the fewest files of a filter of several
     * rules, or null when the page has no such filter or none of its rules matches few enough
     * to seek, as {@see MediaTableIndexHints::filterSeekIndex()} explains.
     *
     * @return Result<null>
     */
    private function findNarrowestRuleIndex(MediaQueryState $state): Result
    {
        $counts = $this->mediaTableQueryBuilder->buildRuleSeekCounts($state);
        $failure = null;
        $state->narrowestRuleIndex = MediaTableIndexHints::narrowestIndexByCounting(
            array_keys($counts),
            function (string $index, int $limit) use ($counts, &$failure): ?int {
                $count = $counts[$index];
                $files = $this->sqliteStatementRunner->fetchScalarInt(
                    $count->sql,
                    [MediaTableWhereBuilder::SEEK_COUNT_LIMIT => [$limit, SQLITE3_INTEGER]] + $count->bindings,
                    'countRuleSeek',
                    LogCategory::forClass(self::class),
                );
                if ($files->isFailure()) {
                    $failure = $files;

                    return null;
                }

                return $files->getValue();
            },
        );

        return $failure ?? Result::success();
    }

    /**
     * The page of a Flat view read from the order {@see KeptFlatOrders} keeps of it, by position, or
     * null when the view keeps no order or a read failed, and then the page is read as before.
     *
     * A view keeps its order when each block of it sorts every file it shows: it has a filter, a
     * library scope, a natural sort, a sort no index of `media_files` holds, or a sort by a value
     * some file waits for, which puts that file last. A view sorted by an index of `media_files` with
     * nothing to filter reads its block from the index, which is as fast. A search, a
     * folder, task results, Also Show, a list of removed files, or a filter whose dates name a time
     * from now makes a view of its own, which keeps no order. The rows are read for the block's ids
     * with the request's filter, so a file that stopped matching since the order was read is left
     * out, and the total is the order's, or the one the grid already holds.
     *
     * The first block of a view builds no order: when none is kept, or a change reached it, the
     * block is read as before and the order is built once its answer is sent, through
     * {@see MediaQueryState::$afterAnswer}. Building the order costs more than reading the first
     * block, 0.71 s against 0.55 s for the series of a library of more than 500,000 files, and every later
     * block then reads the order in about 15 ms. A later block that finds no order builds it before
     * it answers, because reading a block deep in the view sorts every file before it and costs
     * more than the build.
     *
     * @param string[] $visibleColumnKeys
     * @return Result<array{rows: list<MediaTableRow>, total_rows: int, total_files: int}>|null
     */
    private function keptFlatBlock(MediaQueryState $state, array $visibleColumnKeys, bool $materialized = false): ?Result
    {
        if ($this->keptFlatOrders === null || !self::keepsFlatOrder($state)) {
            return null;
        }
        $startedAt = $this->monotonicClock->now();
        $plain = $this->keptOrderSource($state, $materialized);
        if ($plain === null) {
            return null;
        }
        $key = sha1(implode(' ', [$state->cacheKey(), $state->sort, $state->dir, $state->naturalSort ? 'natural' : 'binary']));
        $order = fn(bool $changedOnly): BuiltQuery => $this->mediaTableQueryBuilder->buildKeptOrderQuery($plain, $changedOnly) ?? new BuiltQuery('SELECT NULL AS id WHERE 0', []);
        $firstBlock = $state->offset() === 0;
        $block = $this->keptFlatOrders->block($key, $order, $state->offset(), $state->perPage ?? 0, !$firstBlock);
        if ($block === null) {
            if ($firstBlock) {
                $orders = $this->keptFlatOrders;
                $state->afterAnswer = static function () use ($orders, $key, $order): void {
                    $orders->keep($key, $order);
                };
            }

            return null;
        }
        // Every file of the order passes the filter, so its rows are read by id without testing the
        // rules again, which on a rule over another table costs 175 ms of a 176 ms block.
        $named = clone $state;
        $named->filterRules = [];
        $rows = $this->fetchRowsForIds($named, $block['ids'], $visibleColumnKeys);
        if ($rows->isFailure()) {
            return $rows;
        }
        $total = $state->knownTotalRows ?? $block['total_files'];
        $this->logger->debug(sprintf(
            NameMark::fromStars('Table generated from the kept *Flat* view order in %.2fms (fetched_rows=%d total_rows=%s page=%d sort=%s dir=%s).'),
            ($this->monotonicClock->now() - $startedAt) * 1000,
            count($rows->getValue()['rows']),
            CountFormatter::format($total),
            $state->page,
            $state->sort,
            LogText::path($state->dir),
        ), LogCategory::forClass(self::class));

        /** @var Result<array{rows: list<MediaTableRow>, total_rows: int, total_files: int}> */
        return Result::successWithArray(
            ['rows' => $rows->getValue()['rows'], 'total_rows' => $total, 'total_files' => $total],
            'Table query complete.',
            LogLevel::Verbose,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The state whose order {@see KeptFlatOrders} keeps, or null when none can be kept. Before the
     * request's sets are read it is the view's own query, which reads the database's tables, so the
     * change journal keeps the order across a scan's writes. When that query cannot be kept, because
     * it reads a calculated field or this worker found that the journal does not cover what it
     * reads, the order of a request whose sets are `$materialized` reads the filter sets and rollups
     * it read, which {@see SharedQuerySets} stores at change counts, and is kept while none of those
     * counts moved. It is a copy, because the request stops naming its sets when it ends, and the
     * order is built after that.
     */
    private function keptOrderSource(MediaQueryState $state, bool $materialized): ?MediaQueryState
    {
        $plain = $state->withoutTempTables();
        $plainOrder = $this->mediaTableQueryBuilder->buildKeptOrderQuery($plain);
        $keepsPlain = $plainOrder !== null && ($this->keptFlatOrders === null || !$this->keptFlatOrders->refuses($plainOrder));
        if (!$materialized) {
            return $keepsPlain ? $plain : null;
        }
        if ($keepsPlain || ($state->materializedFilterSets === [] && !$state->useMaterializedCalcRollups)) {
            return null;
        }

        return $this->mediaTableQueryBuilder->buildKeptOrderQuery($state) === null ? null : clone $state;
    }

    /** Whether a page of the Flat view `$state` is read from the order {@see KeptFlatOrders} keeps, see {@see keptFlatBlock()}. */
    private static function keepsFlatOrder(MediaQueryState $state): bool
    {
        if ($state->view !== 'flat' || $state->perPage === null || $state->q !== '' || $state->path !== '' || $state->directChildrenOnly
            || $state->taskResultJobId !== null || $state->filterMembership !== null || $state->onlyFileIds !== null
            || $state->titleExtentPath !== null || $state->listsRemovedFiles() || $state->keptKey(time()) !== $state->cacheKey()
        ) {
            return false;
        }

        // A sort whose value some file waits for puts that file last, which no index and no sort plan
        // holds, so its order is kept as a filter's is, rather than every file sorted for each block.
        return $state->filterRules !== [] || $state->scopeLibraryIds() !== [] || $state->naturalSort || $state->type !== 'all'
            || $state->waitingSortSql !== null || MediaTableIndexHints::buildIndexHint($state) === '';
    }

    /** @return list<int>|null */
    private function selectFlatSortedPageIds(MediaQueryState $state): ?array
    {
        $plan = FlatSortPlanBuilder::buildFlatSortPlan($state);
        if ($plan === null) {
            return null;
        }

        $statements = $plan->materialize ? [
            'DROP TABLE IF EXISTS temp.tbr_flat_sort_keys',
            'CREATE TEMP TABLE tbr_flat_sort_keys AS ' . $plan->sourceSql,
            'CREATE INDEX tbr_flat_sort_keys_by_value ON tbr_flat_sort_keys(k COLLATE NOCASE, source_id)',
            'CREATE INDEX tbr_flat_sort_keys_by_source ON tbr_flat_sort_keys(source_id)',
        ] : [];
        foreach ($statements as $sql) {
            /* sql-identifier: buildFlatSortPlan() emits only catalog expressions and fixed source joins. */
            $result = $this->sqliteStatementRunner->execute($sql, [], 'flat sort keys', LogCategory::forClass(self::class))
                ->log($this->resultHandler, __METHOD__);
            if ($result->isFailure()) {
                $this->dropFlatSortKeys();
                return null;
            }
        }

        // The key a file with no source row sorts by, which is a value only for a column that
        // reads nothing as one, such as a calculated count that reads it as 0.
        /* sql-identifier: buildFlatSortPlan() emits only catalog expressions and fixed source joins. */
        $noSource = $this->sqliteStatementRunner->fetchOne($plan->noSourceSql, [], 'flat sort key of no source', LogCategory::forClass(self::class))
            ->log($this->resultHandler, __METHOD__);
        if ($noSource->isFailure()) {
            $this->dropFlatSortKeys();
            return null;
        }
        $noSourceKey = ($noSource->getValue() ?? [])['k'] ?? null;
        $noSourceHasKey = $noSourceKey !== null;
        $keyBinding = $noSourceHasKey ? [':no_source_key' => [$noSourceKey, match (true) {
            is_int($noSourceKey) => SQLITE3_INTEGER,
            is_float($noSourceKey) => SQLITE3_FLOAT,
            default => SQLITE3_TEXT,
        }]] : [];

        $wanted = $state->offset() + $state->perPage;
        $libraryScope = MediaTableWhereBuilder::libraryScopeCondition($state);
        $scopeSql = $libraryScope !== null ? ' AND ' . $libraryScope : '';
        $deletedFiles = $this->deletedFilesForKeysFirst($plan, $scopeSql, $noSourceHasKey);
        if ($deletedFiles === false) {
            return null;
        }
        $seen = 0;
        $pageIds = [];
        foreach ($this->flatSortSegments($plan, $state->dir, $noSourceHasKey) as $segment) {
            $remaining = $wanted - $seen;
            if ($remaining <= 0) {
                break;
            }
            $bindings = [':limit' => [$remaining, SQLITE3_INTEGER]] + (in_array($segment, ['below', 'at', 'above'], true) ? $keyBinding : []);
            $ids = null;
            if ($segment === 'nonempty' && $deletedFiles !== null) {
                $ids = $this->flatSortSegmentIds(
                    $this->flatSortKeysFirstQuery($plan, $state->dir),
                    $bindings + [':candidates' => [$remaining + $deletedFiles, SQLITE3_INTEGER]],
                );
                // A key whose file is gone without a deleted row, which no count finds, can take
                // the room of a file, so a short answer is read again the whole way.
                if ($ids !== null && count($ids) < $remaining) {
                    $ids = null;
                    $this->logger->debug('flat sort page: the keys first left the page short, so it reads every file', LogCategory::forClass(self::class));
                }
            }
            $ids ??= $this->flatSortSegmentIds($this->flatSortSegmentQuery($plan, $state->dir, $segment, $scopeSql, $noSourceHasKey), $bindings);
            if ($ids === null) {
                $this->dropFlatSortKeys();
                return null;
            }
            foreach ($ids as $id) {
                $seen++;
                if ($seen > $state->offset()) {
                    $pageIds[] = $id;
                }
            }
        }

        return $pageIds;
    }

    /**
     * The number of deleted files, when a page sorts its keys before it reads their files, or
     * null when it reads the files with the keys, or false when the count failed.
     *
     * A file's own key, such as its overall bit rate, sorts first only on the whole table,
     * because there the deleted files are the only files the page leaves out, so the keys of the
     * page and of every deleted file are sure to hold the page. A library's page leaves out every
     * other library, which the files' own statement leaves out before it sorts.
     */
    private function deletedFilesForKeysFirst(FlatSortPlan $plan, string $scopeSql, bool $noSourceHasKey): int|false|null
    {
        if ($plan->grain !== 'file' || $plan->materialize || $scopeSql !== '' || $noSourceHasKey) {
            return null;
        }
        $deleted = $this->sqliteStatementRunner->fetchScalarInt(
            'SELECT COUNT(*) FROM media_files WHERE deleted_at IS NOT NULL',
            [],
            'flat sort deleted files',
            LogCategory::forClass(self::class),
        )->log($this->resultHandler, __METHOD__);

        return $deleted->isSuccess() ? $deleted->getValue() : false;
    }

    /**
     * The ids a segment's statement lists, in its order, or null when it failed.
     *
     * @param array<string, array{mixed, int}> $bindings
     * @return list<int>|null
     */
    private function flatSortSegmentIds(string $query, array $bindings): ?array
    {
        $ids = [];
        /* sql-identifier: flatSortSegmentQuery() and flatSortKeysFirstQuery() select from fixed grain joins. */
        $result = $this->sqliteStatementRunner->fetchUntil(
            $query,
            $bindings,
            'flat sort page',
            static function (array $row) use (&$ids): bool {
                $ids[] = RowCast::int($row['id'] ?? null);
                return true;
            },
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            $result->log($this->resultHandler, __METHOD__);
            return null;
        }

        return $ids;
    }

    /**
     * The valued files of a sort by a file's own key on the whole table, which sorts the keys
     * alone and reads the files of only the first `:candidates` of them. Reading a file for each
     * key of a large library before the sort took as long as the sort itself, and the first keys
     * hold the page once they leave room for every deleted file.
     */
    private function flatSortKeysFirstQuery(FlatSortPlan $plan, string $direction): string
    {
        $idDirection = $direction === 'asc' ? 'DESC' : 'ASC';
        $keyDirection = $direction === 'asc' ? 'ASC' : 'DESC';
        $order = sprintf(' ORDER BY k COLLATE NOCASE %s, id %s', $keyDirection, $idDirection);

        return 'SELECT candidate.id AS id, candidate.k AS k FROM (SELECT tk.source_id AS id, tk.k AS k FROM ('
            . $plan->sourceSql . ') tk WHERE tk.k IS NOT NULL' . $order . ' LIMIT :candidates) candidate'
            . ' CROSS JOIN media_files mf ON mf.id = candidate.id WHERE mf.deleted_at IS NULL'
            . $order . ' LIMIT :limit';
    }

    /**
     * The segments a page reads in order. When a file with no source row sorts by a value, the
     * values split at that key, so the values below it and above it still read in the order of
     * the keys' index, and only the files at that key are merged with the files of no source.
     *
     * @return list<string>
     */
    private function flatSortSegments(FlatSortPlan $plan, string $direction, bool $noSourceHasKey): array
    {
        $valued = !$noSourceHasKey ? ['nonempty'] : ($direction === 'asc' ? ['below', 'at', 'above'] : ['above', 'at', 'below']);

        return $direction === 'asc' && !$plan->emptyLast ? ['empty', ...$valued] : [...$valued, 'empty'];
    }

    /**
     * @param string $scopeSql The request's library scope as an `AND` term, or empty.
     * @param bool $noSourceHasKey Whether a file with no source row sorts by the key the plan's
     *     `noSourceSql` gives, bound as `:no_source_key`, among the values, rather than with the
     *     empty files.
     */
    private function flatSortSegmentQuery(FlatSortPlan $plan, string $direction, string $segment, string $scopeSql, bool $noSourceHasKey): string
    {
        $idDirection = $direction === 'asc' ? 'DESC' : 'ASC';
        $keyDirection = $direction === 'asc' ? 'ASC' : 'DESC';
        $keySource = $plan->materialize ? 'tbr_flat_sort_keys' : '(' . $plan->sourceSql . ')';
        $sourceKey = match ($plan->grain) {
            'title' => 'mi.media_title_id',
            'entry' => 'mei_primary.media_entry_id',
            'volume' => 'me.media_volume_id',
            'item' => 'mf.media_item_id',
            default => 'mf.id',
        };

        $fileJoins = match ($plan->grain) {
            'title' => 'LEFT JOIN media_items mi ON mi.id = mf.media_item_id',
            'entry' => 'LEFT JOIN media_entry_items mei_primary ON mei_primary.media_item_id = mf.media_item_id AND mei_primary.position = 1',
            'volume' => 'LEFT JOIN media_entry_items mei_primary ON mei_primary.media_item_id = mf.media_item_id AND mei_primary.position = 1 '
                . 'LEFT JOIN media_entries me ON me.id = mei_primary.media_entry_id',
            default => '',
        };

        if ($segment === 'empty') {
            // The Title column's empty files are a title with no name and a file on no title.
            if ($plan->grain === 'title' && !$plan->emptyLast) {
                return 'SELECT mf.id AS id FROM ' . $keySource . ' tk '
                    . 'CROSS JOIN media_items mi ON mi.media_title_id = tk.source_id '
                    . 'CROSS JOIN media_files mf ON mf.media_item_id = mi.id '
                    . 'WHERE tk.k IS NULL AND mf.deleted_at IS NULL' . $scopeSql . ' '
                    . 'UNION ALL SELECT mf.id AS id FROM media_files mf '
                    . 'WHERE mf.media_item_id IS NULL AND mf.deleted_at IS NULL' . $scopeSql . ' '
                    . 'ORDER BY id ' . $idDirection . ' LIMIT :limit';
            }
            return 'SELECT mf.id FROM media_files mf ' . $fileJoins
                . ' LEFT JOIN ' . $keySource . ' tk ON tk.source_id = ' . $sourceKey
                . ' WHERE mf.deleted_at IS NULL' . $scopeSql . ' AND tk.k IS NULL'
                . ($noSourceHasKey ? ' AND tk.source_id IS NOT NULL' : '')
                . ' ORDER BY mf.id ' . $idDirection . ' LIMIT :limit';
        }

        $joins = match ($plan->grain) {
            'title' => 'CROSS JOIN media_items mi ON mi.media_title_id = tk.source_id '
                . 'CROSS JOIN media_files mf ON mf.media_item_id = mi.id',
            'entry' => 'CROSS JOIN media_entry_items mei_primary ON mei_primary.media_entry_id = tk.source_id '
                . 'AND mei_primary.position = 1 CROSS JOIN media_files mf ON mf.media_item_id = mei_primary.media_item_id',
            'volume' => 'CROSS JOIN media_entries me ON me.media_volume_id = tk.source_id '
                . 'CROSS JOIN media_entry_items mei_primary ON mei_primary.media_entry_id = me.id '
                . 'AND mei_primary.position = 1 CROSS JOIN media_files mf ON mf.media_item_id = mei_primary.media_item_id',
            'item' => 'CROSS JOIN media_files mf ON mf.media_item_id = tk.source_id',
            default => 'CROSS JOIN media_files mf ON mf.id = tk.source_id',
        };
        $order = ' ORDER BY k COLLATE NOCASE ' . $keyDirection . ', ID ' . $idDirection . ' LIMIT :limit';
        $valued = 'SELECT mf.id AS id, tk.k AS k FROM ' . $keySource . ' tk ' . $joins
            . ' WHERE mf.deleted_at IS NULL' . $scopeSql . ' AND tk.k IS NOT NULL';
        if (!$noSourceHasKey) {
            return $valued . $order;
        }

        if ($segment !== 'at') {
            return $valued . ' AND tk.k COLLATE NOCASE ' . ($segment === 'below' ? '<' : '>') . ' :no_source_key' . $order;
        }

        // The files at that key share it, so they follow the tiebreak alone, and the merged
        // statement returns no key, because SQLite returns a bound number as text there.
        return 'SELECT id FROM (' . $valued . ' AND tk.k COLLATE NOCASE = :no_source_key'
            . ' UNION ALL SELECT mf.id AS id, NULL AS k FROM media_files mf ' . $fileJoins
            . ' LEFT JOIN ' . $keySource . ' tk ON tk.source_id = ' . $sourceKey
            . ' WHERE mf.deleted_at IS NULL' . $scopeSql . ' AND tk.source_id IS NULL'
            . ') ORDER BY id ' . $idDirection . ' LIMIT :limit';
    }

    private function dropFlatSortKeys(): void
    {
        $this->sqliteStatementRunner->execute(
            'DROP TABLE IF EXISTS temp.tbr_flat_sort_keys',
            [],
            'flat sort cleanup',
            LogCategory::forClass(self::class),
        )->log($this->resultHandler, __METHOD__);
    }

    /**
     * Counts the rows a file-only table load matches, which is the total its first page
     * reports.
     *
     * An unfiltered flat total reads files, paths, libraries and the identity chain alone, and
     * is served from the `cache_folder_counts` table the folder view's cache keeps, keyed by
     * {@see MediaQueryState::cacheKey()} and stamped with
     * {@see FolderGroupCountCacheRepository::stamp()}. Any write that can change the total
     * moves that stamp. A filter, a additional files, a search or a task result reads tables
     * that move no stamp, so its count goes to {@see TransientCountMemo}, which keeps an entry
     * while the change counts of what it read have not moved, or, when no count covers one of
     * those reads, until the database changes. A count kept on change counts is also stored in
     * `cache_folder_counts` under them, so another worker finds it there.
     *
     * A failed cache read or write degrades to the live count and never fails the load.
     *
     * @param string[] $visibleColumnKeys
     * @return Result<int>
     */
    public function countRows(MediaQueryState $state, array $visibleColumnKeys = []): Result
    {
        $cacheKey = $state->view === 'flat' && $state->isPersistable() ? $state->cacheKey() : null;
        $marks = null;
        // A filter's dates that name a time from now are part of the key, see MediaQueryState::keptKey().
        $keptKey = $state->keptKey(time());
        if (!$state->isPersistable()) {
            $marks = $this->transientCountMemo->readMarks();
            $cached = $this->transientCountMemo->find($keptKey, $marks, false);
            if ($cached !== null) {
                return Result::successWithInt($cached['total_files'], 'Count memo hit.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }
        }
        $stamp = null;
        if ($cacheKey !== null) {
            $stampResult = $this->countCache->stamp($state->scopeLibraryIds());
            $stampResult->log($this->resultHandler, __METHOD__);
            $stamp = $stampResult->isSuccess() ? $stampResult->getValue() : null;
        }
        if ($cacheKey !== null && $stamp !== null) {
            $cacheResult = $this->countCache->find($cacheKey, $stamp);
            $cacheResult->log($this->resultHandler, __METHOD__);
            $cached = $cacheResult->isSuccess() ? $cacheResult->getValue() : null;
            if ($cached !== null) {
                return Result::successWithInt($cached['total_files'], 'Count cache hit.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }
        }

        $countQuery = $this->mediaTableQueryBuilder->buildCountQuery($state, $visibleColumnKeys);
        if (!$state->isPersistable()) {
            $shared = $this->sharedCount($state, $keptKey, $marks, $countQuery->sql);
            if ($shared !== null) {
                return $shared;
            }
            // The browser asks for a view's first two blocks at once, and each web worker may
            // take one. A count kept on change counts holds for both, so one of them counts and
            // the other reads what it stored, see FolderCountLock.
            if ($this->countLock !== null && $this->transientCountMemo->sharedStamp($keptKey, [$countQuery->sql]) !== null) {
                $startedAt = $this->monotonicClock->now();

                return $this->countLock->run('flat count ' . $state->cacheKey(), function () use ($state, $keptKey, $marks, $countQuery, $startedAt): Result {
                    $stored = $this->sharedCount($state, $keptKey, $marks, $countQuery->sql);
                    if ($stored !== null) {
                        $this->logger->debug(sprintf('Flat count read in %.2fms after another request counted it.', ($this->monotonicClock->now() - $startedAt) * 1000), LogCategory::forClass(self::class));

                        return $stored;
                    }

                    return $this->countTransient($state, $keptKey, $marks, $countQuery);
                });
            }

            return $this->countTransient($state, $keptKey, $marks, $countQuery);
        }
        $countResult = $this->sqliteStatementRunner->fetchScalarInt(
            $countQuery->sql,
            $countQuery->bindings,
            'fetchRows count',
            LogCategory::forClass(self::class),
        );
        if ($countResult->isFailure() || $cacheKey === null || $stamp === null) {
            return $countResult;
        }

        $this->countCache
            ->store($cacheKey, $stamp, $countResult->getValue(), 0)
            ->log($this->resultHandler, __METHOD__);

        return $countResult;
    }

    /**
     * The count of a view `cache_folder_counts` refuses that another worker stored while nothing
     * it reads has changed since, which this worker's memo then keeps as well, or null.
     *
     * @return Result<int>|null
     */
    private function sharedCount(MediaQueryState $state, string $keptKey, ?ConnectionChangeMarks $marks, string $countSql): ?Result
    {
        $stamp = $this->transientCountMemo->sharedStamp($keptKey, [$countSql]);
        $found = $stamp === null ? null : $this->countCache->find($state->cacheKey(), $stamp)->log($this->resultHandler, __METHOD__);
        $shared = $found !== null && $found->isSuccess() ? $found->getValue() : null;
        if ($shared === null) {
            return null;
        }
        $this->transientCountMemo->storeUnlessChanged($keptKey, $marks, $shared['total_files'], null, [$countSql]);

        return Result::successWithInt($shared['total_files'], 'Count kept by another worker.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Counts a view `cache_folder_counts` refuses, keeps the count in this worker's memo, and
     * stores one kept on change counts in `cache_folder_counts` for the other worker.
     *
     * @return Result<int>
     */
    private function countTransient(MediaQueryState $state, string $keptKey, ?ConnectionChangeMarks $marks, BuiltQuery $countQuery): Result
    {
        $countResult = $this->sqliteStatementRunner->fetchScalarInt(
            $countQuery->sql,
            $countQuery->bindings,
            'fetchRows count',
            LogCategory::forClass(self::class),
        );
        if ($countResult->isSuccess()) {
            $kept = $this->transientCountMemo->storeUnlessChanged($keptKey, $marks, $countResult->getValue(), null, [$countQuery->sql]);
            if ($kept !== null) {
                $this->countCache->store($state->cacheKey(), $kept, $countResult->getValue(), 0)->log($this->resultHandler, __METHOD__);
            }
        }

        return $countResult;
    }

    /**
     * Fetches only the ids of the rows matching the current filter state. There is no
     * pagination, so it returns every matching id. The browser's select all uses it.
     *
     * @return Result<array<mixed>> Array with keys: ids (int[]), total (int)
     */
    public function fetchAllIds(MediaQueryState $state): Result
    {
        $startedAt = $this->monotonicClock->now();
        $idsQuery = $this->mediaTableQueryBuilder->buildAllIdsQuery(AdditionalFilesMaterializer::inlineState($state), true);

        $fetchResult = $this->sqliteStatementRunner->fetchColumnList(
            $idsQuery->sql,
            $idsQuery->bindings,
            'fetchAllIds',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $ids = $fetchResult->getValue();
        $durationMs = ($this->monotonicClock->now() - $startedAt) * 1000;

        $this->logger->debug(sprintf(
            'IDs query returned %s rows in %.2fms.',
            CountFormatter::format(count($ids)),
            $durationMs,
        ), LogCategory::forClass(self::class));

        return Result::successWithArray([
            'ids'   => $ids,
            'total' => count($ids),
        ], 'All IDs loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Returns the flat table's file ids between two rows, in table order, with their paths.
     *
     * `paths` lines up with `ids`. It is null when the range holds more than
     * {@see SettingsRegistry::SELECTION_PATHS_MAX} files, because nothing can carry that many
     * paths and holding them would cost the web tier hundreds of megabytes. The statement
     * stops at the second endpoint, so rows after the range are never read.
     *
     * @return Result<array{ids: list<int>, paths: list<string>|null}>
     */
    public function fetchIdsInRange(MediaQueryState $state, int $fromId, int $toId): Result
    {
        if ($fromId <= 0 || $toId <= 0 || $state->view !== 'flat') {
            return Result::invalidArgumentFailure('A flat view and two file IDs are required.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $ids = [];
        $paths = [];
        $firstEndpoint = null;
        $closed = false;
        $query = $this->mediaTableQueryBuilder->buildOrderedIdsQuery(AdditionalFilesMaterializer::inlineState($state));
        $result = $this->sqliteStatementRunner->fetchUntil(
            $query->sql,
            $query->bindings,
            'fetchIdsInRange',
            static function (array $row) use ($fromId, $toId, &$ids, &$paths, &$firstEndpoint, &$closed): bool {
                $id = RowCast::int($row['id'] ?? 0);
                $isEndpoint = $id === $fromId || $id === $toId;
                if ($firstEndpoint === null && !$isEndpoint) {
                    return true;
                }

                $ids[] = $id;
                if ($paths !== null) {
                    $paths[] = RowCast::string($row['file_path'] ?? '');
                    if (count($paths) > SettingsRegistry::SELECTION_PATHS_MAX) {
                        $paths = null;
                    }
                }

                if ($firstEndpoint === null) {
                    $firstEndpoint = $id;
                    $closed = $fromId === $toId;

                    return !$closed;
                }

                $closed = $isEndpoint && $id !== $firstEndpoint;

                return !$closed;
            },
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }

        if (!$closed) {
            return Result::invalidArgumentFailure('A range endpoint is outside the current table.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray([
            'ids'   => $ids,
            'paths' => $paths,
        ], 'Range IDs loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Returns the stored path of each live file among `$ids`, keyed by id.
     *
     * A soft-deleted row and an unknown id are absent from the answer, so a caller can tell
     * which of its ids no longer name a file. The caller bounds `$ids`.
     *
     * @param list<int> $ids
     * @return Result<array<int, string>>
     */
    public function fetchLivePathsByIds(array $ids): Result
    {
        $safeIds = array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
        if ($safeIds === []) {
            return Result::successWithArray([], 'No IDs supplied for path lookup.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $in = SqlBoundValues::of($safeIds, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT id, file_path FROM media_files WHERE deleted_at IS NULL AND id IN (' . $in->sql . ')',
            $in->bindings,
            'fetchLivePathsByIds',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        return Result::successWithArray(
            $this->pathsKeyedById($fetchResult->getValue()),
            'Live file paths resolved.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Returns the id and path of every file matching the table's filters, keyed by id.
     *
     * `over_limit` is true and `paths` empty when more than `$limit` files match, so the
     * caller refuses instead of acting on the first `$limit`.
     *
     * @return Result<array{paths: array<int, string>, over_limit: bool}>
     */
    public function fetchMatchingPaths(MediaQueryState $state, int $limit): Result
    {
        $query = $this->mediaTableQueryBuilder->buildMatchingPathsQuery(AdditionalFilesMaterializer::inlineState($state), $limit + 1);
        /* bulk-read-allow: the builder appends LIMIT $limit + 1 */
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            $query->sql,
            $query->bindings,
            'fetchMatchingPaths',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $rows = $fetchResult->getValue();
        if (count($rows) > $limit) {
            return Result::successWithArray(['paths' => [], 'over_limit' => true], 'More files match than a path list carries.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray(
            ['paths' => $this->pathsKeyedById($rows), 'over_limit' => false],
            'Matching file paths resolved.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, string>
     */
    private function pathsKeyedById(array $rows): array
    {
        $paths = [];
        foreach ($rows as $row) {
            $id = RowCast::int($row['id'] ?? 0);
            $path = RowCast::string($row['file_path'] ?? '');
            if ($id > 0 && $path !== '') {
                $paths[$id] = $path;
            }
        }

        return $paths;
    }

    /**
     * Count the distinct files covered by a selection (explicit file ids plus
     * every file under any of the given folder paths), scoped by the current
     * filters/library. Used by the selection-summary endpoint so the UI can
     * show one accurate effective file count instead of double-counting files
     * that are both individually selected and covered by a selected folder.
     *
     * @param int[] $fileIds
     * @param string[] $folderPaths
     * @return Result<int>
     */
    public function fetchSelectionCount(MediaQueryState $state, array $fileIds, array $folderPaths): Result
    {
        if ($fileIds === [] && $folderPaths === []) {
            return Result::successWithInt(0, 'Empty selection — count is 0.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $selectionQuery = $this->mediaTableQueryBuilder->buildSelectionCountQuery(AdditionalFilesMaterializer::inlineState($state), $fileIds, $folderPaths);
        $countResult = $this->sqliteStatementRunner->fetchScalarInt(
            $selectionQuery->sql,
            $selectionQuery->bindings,
            'fetchSelectionCount',
            LogCategory::forClass(self::class),
        );
        if ($countResult->isFailure()) {
            return $countResult;
        }

        return Result::successWithInt($countResult->getValue(), 'Selection count computed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The selection's files and their size, read under the same filters as
     * {@see fetchSelectionCount()}.
     *
     * @param int[] $fileIds
     * @param string[] $folderPaths
     * @return Result<MediaSelectionTotals>
     */
    public function fetchSelectionTotals(MediaQueryState $state, array $fileIds, array $folderPaths): Result
    {
        if ($fileIds === [] && $folderPaths === []) {
            return Result::successWithObject(new MediaSelectionTotals(0, 0));
        }

        $inlined = AdditionalFilesMaterializer::inlineState($state);
        $totalsQuery = $this->mediaTableQueryBuilder->buildSelectionTotalsQuery($inlined, $fileIds, $folderPaths);
        $totals = $this->sqliteStatementRunner->fetchOne($totalsQuery->sql, $totalsQuery->bindings, 'fetchSelectionTotals', LogCategory::forClass(self::class));
        if ($totals->isFailure()) {
            return $totals;
        }
        $row = $totals->getValue() ?? [];

        return Result::successWithObject(new MediaSelectionTotals(
            files: RowCast::int($row['files'] ?? 0),
            bytes: RowCast::int($row['bytes'] ?? 0),
        ));
    }

    /**
     * The rows of the files `$ids` names, in the table's order, with no count and no folder
     * rows. The folder view's order is by folder, as it lists them, then by the sort.
     *
     * @param list<int> $ids
     * @param string[] $visibleColumnKeys
     * @return Result<array{rows: list<MediaTableRow>, total_rows: int, total_files: int}>
     */
    private function fetchRowsForIds(MediaQueryState $state, array $ids, array $visibleColumnKeys): Result
    {
        // The data query reads its page of ids from sortedPageIds, in the table's order.
        $state->sortedPageIds = $ids;
        try {
            $dataQuery = $this->mediaTableQueryBuilder->buildDataQuery($state, $visibleColumnKeys);
            $fetchResult = $this->sqliteStatementRunner->fetchAll(
                $dataQuery->sql,
                $dataQuery->bindings,
                'fetchRowsForIds',
                LogCategory::forClass(self::class),
            );
        } finally {
            $state->sortedPageIds = null;
        }
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $rows = $this->rowHydrator->hydrateRows($fetchResult->getValue());

        return Result::successWithArray(
            ['rows' => $rows, 'total_rows' => count($rows), 'total_files' => count($rows)],
            'Rows of the named files read.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The first `$limit` file ids of a filtered selection, in table order by path.
     *
     * @param int[] $fileIds
     * @param string[] $folderPaths
     * @return Result<list<int>>
     */
    public function fetchSelectionPage(MediaQueryState $state, array $fileIds, array $folderPaths, int $limit): Result
    {
        if ($fileIds === [] && $folderPaths === []) {
            return Result::successWithArray([]);
        }

        $query = $this->mediaTableQueryBuilder->buildSelectionPageQuery(AdditionalFilesMaterializer::inlineState($state), $fileIds, $folderPaths, $limit);
        $rows = $this->sqliteStatementRunner->fetchAll($query->sql, $query->bindings, 'fetchSelectionPage', LogCategory::forClass(self::class));
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_values(array_map(
            static fn(array $row): int => RowCast::int($row['id'] ?? 0),
            $rows->getValue(),
        )));
    }

    /**
     * Streams the ids in a filtered selection without loading media rows.
     *
     * @param int[] $fileIds
     * @param string[] $folderPaths
     * @return Result<list<int>>
     */
    public function fetchSelectionIds(MediaQueryState $state, array $fileIds, array $folderPaths): Result
    {
        if ($fileIds === [] && $folderPaths === []) {
            return Result::successWithArray([]);
        }

        $query = $this->mediaTableQueryBuilder->buildSelectionIdsQuery(AdditionalFilesMaterializer::inlineState($state), $fileIds, $folderPaths);
        $ids = [];
        $read = $this->sqliteStatementRunner->fetchUntil(
            $query->sql,
            $query->bindings,
            'fetchSelectionIds',
            static function (array $row) use (&$ids): bool {
                $id = RowCast::int($row['id'] ?? 0);
                if ($id > 0) {
                    $ids[] = $id;
                }
                return true;
            },
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return Result::databaseFailure($read->getMessage())->withCause($read);
        }

        return Result::successWithArray($ids);
    }

    /**
     * Whether `$state`'s filter matches one file, or null when nothing narrows the table or the
     * filter reads a field calculated over a season or a title. A live row refresh marks its
     * row with it in every Additional files mode, so a row that stops matching is told apart, and
     * on null the browser keeps the row's mark. A failed statement answers true, as a page's
     * marks do.
     */
    public function fetchFilterMatch(MediaQueryState $state, int $mediaFileId): ?bool
    {
        if (!$state->filterNarrows() || self::filterReadsGroupedRollup($state)) {
            return null;
        }

        $matched = $this->matchingIds($state->filterMatchState(), [$mediaFileId]);

        return $matched === null || isset($matched[$mediaFileId]);
    }

    /**
     * Whether a filter rule reads a season or title field that groups the whole library. One
     * file's check compiles that rollup, 0.8 s for `calc_volume.avg_duration` on a large library,
     * and a task run refreshes one row per file.
     */
    private static function filterReadsGroupedRollup(MediaQueryState $state): bool
    {
        $groupedKeys = array_filter(
            MediaTableJoins::calculatedKeysFromFilterRules($state->filterRules),
            static fn(string $key): bool => str_starts_with($key, 'calc_title.') || str_starts_with($key, 'calc_volume.'),
        );

        return CalculatedFieldCatalog::resolveRequirements($groupedKeys)['derived'] !== [];
    }

    /**
     * Fetch a single media-file row in the same shape as fetchRows(), for the grid's live
     * row update, GET /ui/media/rows/{id}.
     *
     * @param string[] $visibleColumnKeys
     *
     * @return Result<MediaTableRow>
     */
    public function fetchRowByMediaFileId(
        int $mediaFileId,
        array $visibleColumnKeys = [],
        ?int $taskResultJobId = null,
        bool $listsRemovedFiles = false,
    ): Result {
        if ($mediaFileId < 1) {
            return Result::invalidArgumentFailure('media_file_id must be > 0.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $rowQuery = $this->mediaTableQueryBuilder->buildSingleRowQuery(
            $mediaFileId,
            $visibleColumnKeys,
            $taskResultJobId,
            $listsRemovedFiles,
        );

        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            $rowQuery->sql,
            $rowQuery->bindings,
            'fetchRowByMediaFileId',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $rows = $fetchResult->getValue();
        if ($rows === []) {
            return Result::fileNotFoundFailure('No media file with id=' . $mediaFileId . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $raw = $rows[0];

        $row = $this->rowHydrator->hydrateOne($raw);

        /** @var Result<MediaTableRow> $rowResult */
        $rowResult = Result::successWithObject($row, 'Single row fetched.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        return $rowResult;
    }
}
