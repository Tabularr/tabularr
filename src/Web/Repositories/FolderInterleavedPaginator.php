<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Core\Database\BuiltQuery;
use App\Core\Database\Changes\ConnectionChangeMarks;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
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
use App\MetadataProvider\Support\ShownTitleIdentity;
use App\Web\Models\MediaQueryState;
use App\Web\Models\MediaTableRow;
use App\Web\Query\FolderCountLock;
use App\Web\Query\FolderGroupQueryBuilder;
use App\Web\Query\FolderSetMaterializer;
use App\Web\Query\FolderSliceQuery;
use App\Web\Query\FolderStructureKeeper;
use App\Web\Query\KeptFolderViews;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Query\TransientCountMemo;

/**
 * The folder view's pagination over the interleaved folder and file sequence.
 *
 * The interleaved window math, which maps a page of the folder and file sequence onto a
 * folder plan plus per-directory file slices, lives here so it is testable on its own.
 * MediaTableRepository's fetchRows() keeps its signature and delegates here for the
 * `view === 'folder' && mode === 'virtual'` case.
 *
 * The pure position math is factored into {@see planGroupWindow()} so the
 * boundary behavior (a group straddling a page edge, empty folders, the
 * header-before-files ordering) is unit-testable without a database.
 */
class FolderInterleavedPaginator
{
    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        MainDatabase                          $mainDatabase,
        private readonly LoggerInterface         $logger,
        private readonly MediaTableQueryBuilder  $mediaTableQueryBuilder,
        private readonly FolderGroupQueryBuilder $folderGroupQueryBuilder,
        SqliteRunnerFactory                      $sqliteRunnerFactory,
        private readonly FolderGroupCountCacheRepository $folderGroupCountCacheRepository,
        private readonly ResultHandler           $resultHandler,
        private readonly MediaTableRowHydrator   $rowHydrator,
        private readonly TransientCountMemo $transientCountMemo,
        private readonly FolderSetMaterializer $folderSets,
        private readonly FolderStructureKeeper $structures,
        private readonly FolderCountLock $folderCountLock,
        private readonly KeptFolderViews $keptFolderViews,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * The folder view's pagination over the interleaved folder and file sequence.
     *
     * The folder data query orders rows by group_label, so the visible sequence is
     * deterministic and each distinct directory contributes one folder header followed by
     * its files. This method:
     *
     *   1. Reads the ordered group structure, being the group_label, the file count, and how
     *      many folders whose names differ only in capital letters the group holds.
     *   2. Computes total_rows as files plus folders, and reports total_files beside it,
     *      which is what the footer counts.
     *   3. Maps the requested window from offset to offset plus perPage of the interleaved
     *      sequence onto the contiguous slice of files to fetch and a folder plan
     *      describing where folder headers sit relative to those files.
     *
     * The service interleaves folder markers into the row list from the plan. Pagination is
     * in interleaved-row units, so the grid's index math, where a page starts at
     * (page - 1) * perPage and total_rows is exact, holds with no engine changes.
     *
     * @param string[] $visibleColumnKeys
     * @return Result<array{rows: list<MediaTableRow>, total_rows: int, total_files: int, folder_plan: list<array{kind: string, group_label?: string, file_count?: int, count?: int}>, counted: bool}>
     * @phpstan-impure
     */
    public function fetch(MediaQueryState $state, array $visibleColumnKeys): Result
    {
        $startedAt = $this->monotonicClock->now();
        $perPage = max(1, $state->perPage ?? 1);
        $offset = $state->offset();
        if ($state->folderSort !== '') {
            return $this->fetchByColumn($state, $visibleColumnKeys, $offset, $perPage);
        }

        // 0. Resolve the path scope's shape, which decides the directory band both group
        // queries seek. It runs before BOTH: the count is cached per scope, but the
        // structure query is not and re-runs on every page, so an unbanded scope paid the
        // whole-index scan again for each one.
        $this->resolvePathScopeShape($state);

        // 1. Fast aggregate totals (1 SQL row, no PHP array materialisation), see groupTotals().
        // A page that renders with no kept count lists its window before the view is counted,
        // and its structure reads how broad the filter is from the filter's keys instead. An
        // Also Show mode counts first, because its footer says how many files match beside the
        // count of the files it shows.
        $totalsResult = $this->groupTotals($state, $visibleColumnKeys, !$state->countsAfterPage || $state->filterMembership !== null);
        if ($totalsResult->isFailure()) {
            return $totalsResult;
        }
        ['files' => $totalFiles, 'folders' => $folderCount, 'ms' => $countMs, 'counted' => $counted, 'kept' => $countedFromKeptView] = $totalsResult->getValue();
        $totalRows = $totalFiles + $folderCount;
        $end = $counted ? min($offset + $perPage, $totalRows) : $offset + $perPage;
        $knownFiles = $counted ? $totalFiles : ($state->isPersistable() ? null : $this->filterBreadth($state));

        // 2. Stream the group-structure cursor; stop once the window is covered
        // Uses fetchUntil() (not fetchAll()) so SQLite is only stepped as far as the
        // window requires. On a library with tens of thousands of directories,
        // materializing every group row into PHP to read the first handful is not
        // streaming, and it measured 137 ms to read 16 rows. The file total decides
        // whether a filtered structure walks the grouping index or groups every match.
        $structureQuery = $this->folderGroupQueryBuilder->buildGroupStructureQuery($state, $visibleColumnKeys, $knownFiles);
        $structureT0 = $this->monotonicClock->now();

        $pos = 0;   // interleaved position of the current group's first header
        /** @var list<array{pos: int, label: string, count: int, spellings: int}> $groups The groups the window reaches. */
        $groups = [];
        // A view with no filter finds a block far down it by its place in the kept structure. While
        // that structure is not filled, as after a scan or any change of a file, filling it walks every
        // folder, so the block reads its folders from the view kept across writes when the count above
        // came from it, and the structure is filled once the answer is sent. Every other filtered view
        // keeps its structure too, so a later block reads its folders from it. A count made the usual
        // way, because the kept view could not be brought up to date, such as while another connection
        // held runtime.db, never reads the kept folders, which still hold the files as they were before
        // the writes it missed, and a move from one folder to another keeps the number of files.
        $structure = fn(?string $after): BuiltQuery => $this->folderGroupQueryBuilder->buildGroupStructureQuery($state, $visibleColumnKeys, $knownFiles, $after);
        $unfiltered = $state->isPersistable();
        $readsKeptView = $countedFromKeptView && !$state->naturalSort;
        $kept = $unfiltered ? $this->structures->window($state, $structure, $offset, $end, fill: !$readsKeptView) : null;
        if ($kept === null && $readsKeptView) {
            $keptWindow = $this->keptFolderViews->window($state->cacheKey(), $totalFiles, $offset, $end);
            if ($keptWindow !== null) {
                $kept = Result::successWithArray($keptWindow);
                if ($unfiltered) {
                    $state->afterAnswer = $this->structures->fillAfterAnswer($state, $structure, $offset, $end);
                }
            }
        }
        if ($kept === null && (!$unfiltered || $readsKeptView)) {
            $kept = $this->structures->window($state, $structure, $offset, $end);
        }
        if ($kept !== null && $kept->isFailure()) {
            return $kept;
        }

        $onGroupRow = function (array $groupRow) use (&$pos, &$groups, $offset, $end): bool {
            $cnt = RowCast::int($groupRow['cnt'] ?? null);
            $spellings = max(1, RowCast::int($groupRow['spellings'] ?? null));
            $groupEnd = $pos + $spellings + $cnt;
            if ($groupEnd > $offset) {
                $groups[] = ['pos' => $pos, 'label' => RowCast::string($groupRow['group_label'] ?? null), 'count' => $cnt, 'spellings' => $spellings];
            }
            $pos = $groupEnd;
            return $groupEnd < $end; // stop pulling rows once the window is fully covered
        };

        if ($kept !== null) {
            $groups = $kept->getValue();
            $groupsRead = count($groups);
        } else {
            $structureResult = $this->sqliteStatementRunner->fetchUntil(
                $structureQuery->sql,
                $structureQuery->bindings,
                'structure',
                $onGroupRow,
                LogCategory::forClass(self::class),
            );
            if ($structureResult->isFailure()) {
                return $structureResult;
            }
            $groupsRead = $structureResult->getValue();
        }
        if (!$counted) {
            ['counted' => $counted, 'rows' => $totalRows, 'files' => $totalFiles, 'folders' => $folderCount] = self::windowTotals($groups, $offset, $end);
        }

        /** @var list<array{kind: string, group_label?: string, file_count?: int, count?: int}> $plan */
        $plan = [];
        /** @var list<array{group_label: string, local_offset: int, count: int}> $groupSlices */
        $groupSlices = [];
        foreach ($groups as $group) {
            $folders = [['label' => $group['label'], 'count' => $group['count']]];
            if ($group['spellings'] > 1) {
                $foldersResult = $this->foldersOfGroup($state, $group['label'], $visibleColumnKeys);
                if ($foldersResult->isFailure()) {
                    return $foldersResult;
                }
                $folders = $foldersResult->getValue();
            }
            $folderPos = $group['pos'];
            foreach ($folders as $folder) {
                $step = self::planGroupWindow($folderPos, $folder['label'], $folder['count'], $offset, $end);
                array_push($plan, ...$step['plan']);
                array_push($groupSlices, ...$step['slices']);
                $folderPos = $step['nextPos'];
            }
        }
        $structureMs = ($this->monotonicClock->now() - $structureT0) * 1000;
        $this->logger->debug(sprintf(
            'Group structure cursor in %.2fms (rows_read=%d).',
            $structureMs,
            $groupsRead,
        ), LogCategory::forClass(self::class));

        // 3. Fetch the file rows for this window, one query per directory group.
        $sliceT0 = $this->monotonicClock->now();
        $rowsResult = $this->fetchSlices($state, $visibleColumnKeys, $groupSlices);
        if ($rowsResult->isFailure()) {
            return $rowsResult;
        }
        $rows = $rowsResult->getValue();
        $sliceMs = ($this->monotonicClock->now() - $sliceT0) * 1000;

        $durationMs = ($this->monotonicClock->now() - $startedAt) * 1000;
        $this->logger->debug(sprintf(
            'Folder interleaved page in %.2fms (count=%.2fms structure=%.2fms[read=%d] slice=%.2fms[groups=%s] folders=%s files=%s total_rows=%s page=%d per_page=%d offset=%d).',
            $durationMs,
            $countMs,
            $structureMs,
            $groupsRead,
            $sliceMs,
            CountFormatter::format(count($groupSlices)),
            CountFormatter::format($folderCount),
            CountFormatter::format($totalFiles),
            CountFormatter::format($totalRows),
            $state->page,
            $perPage,
            $offset,
        ), LogCategory::forClass(self::class));

        /** @var array{rows: list<MediaTableRow>, total_rows: int, total_files: int, folder_plan: list<array{kind: string, group_label?: string, file_count?: int, count?: int}>, counted: bool} $payload */
        $payload = ['rows' => $rows, 'total_rows' => $totalRows, 'total_files' => $totalFiles, 'folder_plan' => $plan, 'counted' => $counted];
        /** @var Result<array{rows: list<MediaTableRow>, total_rows: int, total_files: int, folder_plan: list<array{kind: string, group_label?: string, file_count?: int, count?: int}>, counted: bool}> $result */
        $result = Result::successWithArray($payload, 'Folder interleaved query complete.', LogLevel::Verbose)->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * The files and folders of a view with no folder sort, read from the count kept of it when
     * that is current, and otherwise counted and kept for every worker, as a page that counts the
     * view keeps it. {@see DefaultFolderViewCount} runs it as a task run ends, with `$keep` true,
     * so the view is also kept across the next run's writes, see {@see KeptFolderViews}. Nobody
     * opened the view then, so it is not written down as a page's read, see
     * {@see KeptFolderViews::totals()}.
     *
     * @return Result<array{files: int, folders: int, ms: float, counted: bool, kept: bool}>
     */
    public function countView(MediaQueryState $state, bool $keep = false): Result
    {
        $this->resolvePathScopeShape($state);

        return $this->groupTotals($state, [], true, $keep, false);
    }

    /**
     * The totals a page that listed its window before the view was counted reports, from the
     * groups its window reached. A first page whose folders ended before its window ended read
     * every folder of the view, so its totals are the view's and it counts as counted. Any other
     * page reports the rows its folders reach, at least its window, which the grid's scroll
     * reaches until the count the grid asks for next arrives, and the files of those folders.
     *
     * @param list<array{pos: int, label: string, count: int, spellings: int}> $groups
     * @return array{counted: bool, rows: int, files: int, folders: int}
     */
    private static function windowTotals(array $groups, int $offset, int $end): array
    {
        $reached = $offset;
        $files = 0;
        $folders = 0;
        foreach ($groups as $group) {
            $reached = max($reached, $group['pos'] + $group['spellings'] + $group['count']);
            $files += $group['count'];
            $folders += $group['spellings'];
        }
        $whole = $offset === 0 && $reached < $end;

        return ['counted' => $whole, 'rows' => $whole ? $reached : max($reached, $end), 'files' => $files, 'folders' => $folders];
    }

    /**
     * The files and folders the folder view lists, as one aggregate row.
     *
     * Read-through cache: this aggregate re-scans the full filtered index on every request
     * otherwise (see FolderGroupQueryBuilder::buildGroupCountQuery() docblock), which dominates
     * folder-view latency on large libraries. A persistable state reads the main-DB
     * cache_folder_counts table under its libraries' stamp, see FolderGroupCountCacheRepository.
     * Any other state reads this worker's TransientCountMemo, because the tables its filters read
     * move no stamp, and the memo keeps an entry while the change counts of what it read have not
     * moved, or, when no count covers one of those reads, until the database changes. A count kept
     * on change counts is also stored in cache_folder_counts under those counts, so the other
     * worker, which takes the next page while this one answers the folder values beside it, finds
     * it there rather than counting the view again.
     *
     * With `$countIfMissing` false a view no one kept a count of is not counted, and its totals
     * are zero with `counted` false, see {@see MediaQueryState::$countsAfterPage}.
     *
     * Before any of those, a view of every file a filter keeps, with no search, folder, or path,
     * reads the files and folders {@see KeptFolderViews} keeps of it across a scan's writes, which
     * count only the files that changed since. `$keep` builds the kept view when there is none,
     * and `$pageRead` false says the count is not a page's read, so the view's read is not written.
     *
     * @param string[] $visibleColumnKeys
     * @return Result<array{files: int, folders: int, ms: float, counted: bool, kept: bool}>
     */
    private function groupTotals(MediaQueryState $state, array $visibleColumnKeys, bool $countIfMissing = true, bool $keep = false, bool $pageRead = true): Result
    {
        $countT0 = $this->monotonicClock->now();
        // A filter's dates that name a time from now are part of the key, see MediaQueryState::keptKey().
        // A state the stamp keeps has no filter, so its key is its cacheKey(). A count kept on
        // change counts is stored in its row under the view's own key, one row for each view.
        $cacheKey = $state->keptKey(time());
        $rowKey = $state->cacheKey();
        if ($cacheKey === $rowKey && self::keepsAcrossWrites($state)) {
            $kept = $this->keptTotals($state, $rowKey, $keep, $pageRead);
            if ($kept !== null) {
                return $this->totalsRead($kept, $countT0, 'Group count read from the kept view in %.2fms (files=%s dirs=%s).', true);
            }
        }
        $persistable = $state->isPersistable();
        $marks = null;
        $stamp = null;
        $cached = null;
        if ($persistable) {
            $stampResult = $this->folderGroupCountCacheRepository->stamp($state->scopeLibraryIds());
            $stampResult->log($this->resultHandler, __METHOD__);
            $stamp = $stampResult->isSuccess() ? $stampResult->getValue() : null;
            if ($stamp !== null) {
                $cacheResult = $this->folderGroupCountCacheRepository->find($cacheKey, $stamp);
                $cacheResult->log($this->resultHandler, __METHOD__);
                $cached = $cacheResult->isSuccess() ? $cacheResult->getValue() : null;
            }
        } else {
            $marks = $this->transientCountMemo->readMarks();
            $cached = $this->transientCountMemo->find($cacheKey, $marks);
        }

        $countQuery = null;
        if ($cached === null && !$persistable) {
            // The files the memo last counted say how broad the filter is, which decides whether
            // the count walks the grouping index, even after a write dropped the count itself.
            $countQuery = $this->folderGroupQueryBuilder->buildGroupCountQuery($state, $visibleColumnKeys, $this->transientCountMemo->lastFiles($cacheKey));
            $cached = $this->sharedCount($cacheKey, $rowKey, $marks, $countQuery->sql);
        }

        if ($cached !== null) {
            return $this->totalsRead($cached, $countT0, 'Group count cache hit in %.2fms (files=%s dirs=%s).');
        }
        if (!$countIfMissing) {
            $this->logger->debug('No group count is kept, so the page lists its folders before the view is counted.', LogCategory::forClass(self::class));

            return Result::successWithArray(
                ['files' => 0, 'folders' => 0, 'ms' => ($this->monotonicClock->now() - $countT0) * 1000, 'counted' => false, 'kept' => false],
                'Folder totals not counted yet.',
                LogLevel::Debug,
            )->withCategory(LogCategory::forClass(self::class));
        }

        // The browser asks for a view's first two pages at once, and the other web worker may be
        // counting this view now. The lock lets one of them count, and the other reads the count
        // it stored as soon as the lock is free, see FolderCountLock.
        $countQuery ??= $this->folderGroupQueryBuilder->buildGroupCountQuery($state, $visibleColumnKeys, null);
        // A filter this worker never counted says how broad it is through a count of its keys,
        // which a count it did count reads from the files it found.
        if (!$persistable && $this->transientCountMemo->lastFiles($cacheKey) === null) {
            $keys = $this->filterBreadth($state);
            if ($keys !== null) {
                $countQuery = $this->folderGroupQueryBuilder->buildGroupCountQuery($state, $visibleColumnKeys, $keys);
            }
        }

        return $this->folderCountLock->run($rowKey, function () use ($cacheKey, $rowKey, $persistable, $stamp, $marks, $countQuery, $countT0): Result {
            $stored = null;
            if (!$persistable) {
                $stored = $this->sharedCount($cacheKey, $rowKey, $marks, $countQuery->sql);
            } elseif ($stamp !== null) {
                $found = $this->folderGroupCountCacheRepository->find($cacheKey, $stamp)->log($this->resultHandler, __METHOD__);
                $stored = $found->isSuccess() ? $found->getValue() : null;
            }
            if ($stored !== null) {
                return $this->totalsRead($stored, $countT0, 'Group count read in %.2fms after another request counted it (files=%s dirs=%s).');
            }

            return $this->countLive($cacheKey, $rowKey, $persistable, $stamp, $marks, $countQuery, $countT0);
        });
    }

    /**
     * Whether {@see KeptFolderViews} may keep the view: a Folder view of every file its filter
     * keeps, in the libraries it names, with no search, folder, path, task results, Also Show mode,
     * or list of removed files, each of which makes a view of its own that a person opens once.
     * A filter whose rules this request read into sets is kept too, because the kept view reads
     * those rules without their sets, see {@see keptTotals()}.
     */
    private static function keepsAcrossWrites(MediaQueryState $state): bool
    {
        return $state->view === 'folder' && $state->folderSort === '' && $state->q === '' && $state->path === ''
            && !$state->directChildrenOnly && $state->titleExtentPath === null && $state->taskResultJobId === null
            && $state->filterMembership === null && !$state->listsRemovedFiles();
    }

    /**
     * The totals {@see KeptFolderViews} keeps of the view, read while this worker holds the view's
     * count lock, or null when it keeps none.
     *
     * The view's files are read with each rule in its own form, never through a set
     * {@see \App\Web\Query\FilterSetMaterializer} keeps or a rollup
     * {@see \App\Web\Query\CalculatedRollupMaterializer} made, because those are TEMP tables of
     * this worker's connection, which the change journal does not see, so a view that read one was
     * counted in full for each batch of a scan. A set holds the same files its rule matches, so the
     * view's files and folders are the same either way, and the files that changed are few, so
     * testing each rule on them costs less than any set.
     *
     * @return array{total_files: int, total_dirs: int}|null
     */
    private function keptTotals(MediaQueryState $state, string $rowKey, bool $keep, bool $pageRead): ?array
    {
        $rules = $state->withoutTempTables();
        $kept = $this->folderCountLock->run($rowKey, fn(): ?array => $this->keptFolderViews->totals(
            $rowKey,
            fn(bool $changedOnly): BuiltQuery => $this->folderGroupQueryBuilder->buildMembershipQuery($rules, [], null, $changedOnly),
            $keep,
            $pageRead,
        ));

        return is_array($kept) ? ['total_files' => RowCast::int($kept['total_files'] ?? null), 'total_dirs' => RowCast::int($kept['total_dirs'] ?? null)] : null;
    }

    /**
     * How many media items or files the view's filter matches, read up to just past the number
     * at which a count walks the grouping index, or null when the filter has no such count or it
     * failed, see {@see FolderGroupQueryBuilder::buildFilterBreadthQuery()}.
     */
    private function filterBreadth(MediaQueryState $state): ?int
    {
        $query = $this->folderGroupQueryBuilder->buildFilterBreadthQuery($state);
        if ($query === null) {
            return null;
        }
        $startedAt = $this->monotonicClock->now();
        $result = $this->sqliteStatementRunner
            ->fetchScalarInt($query->sql, $query->bindings, 'filter breadth', LogCategory::forClass(self::class))
            ->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return null;
        }
        $this->logger->debug(sprintf(
            'Filter breadth read in %.2fms (keys=%s).',
            ($this->monotonicClock->now() - $startedAt) * 1000,
            CountFormatter::format($result->getValue()),
        ), LogCategory::forClass(self::class));

        return $result->getValue();
    }

    /**
     * Counts the files and folders of a view whose count no one kept, and keeps the count.
     *
     * @return Result<array{files: int, folders: int, ms: float, counted: bool, kept: bool}>
     */
    private function countLive(string $cacheKey, string $rowKey, bool $persistable, ?int $stamp, ?ConnectionChangeMarks $marks, BuiltQuery $countQuery, float $countT0): Result
    {
        $countResult = $this->sqliteStatementRunner->fetchOne(
            $countQuery->sql,
            $countQuery->bindings,
            'group count',
            LogCategory::forClass(self::class),
        );
        $countMs = ($this->monotonicClock->now() - $countT0) * 1000;
        if ($countResult->isFailure()) {
            return $countResult;
        }
        $countRow = $countResult->getValue();
        if ($countRow === null) {
            return Result::databaseFailure('Group count query returned no row.')->withCategory(LogCategory::forClass(self::class));
        }
        $totalFiles = RowCast::int($countRow['total_files'] ?? 0);
        $folderCount = RowCast::int($countRow['total_dirs'] ?? 0);
        $this->logger->debug(sprintf(
            'Group count computed live in %.2fms (files=%s dirs=%s).',
            $countMs,
            CountFormatter::format($totalFiles),
            CountFormatter::format($folderCount),
        ), LogCategory::forClass(self::class));

        // Best-effort: a failed cache write degrades to "recompute every time,"
        // never the main request. An unknown stamp stores nothing, because the
        // count could not be told apart from one that raced a write.
        if (!$persistable) {
            $stamp = $this->transientCountMemo->storeUnlessChanged($cacheKey, $marks, $totalFiles, $folderCount, [$countQuery->sql]);
        }
        if ($stamp !== null) {
            $this->folderGroupCountCacheRepository
                ->store($rowKey, $stamp, $totalFiles, $folderCount)
                ->log($this->resultHandler, __METHOD__);
        }

        return Result::successWithArray(['files' => $totalFiles, 'folders' => $folderCount, 'ms' => $countMs, 'counted' => true, 'kept' => false], 'Folder totals read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The totals of a count kept earlier, logged with `$message`, with `kept` true when they are
     * the totals {@see KeptFolderViews} brought up to date for this request, whose folders the
     * page may then read in place of grouping the files again.
     *
     * @param array{total_files: int, total_dirs: int} $kept
     * @return Result<array{files: int, folders: int, ms: float, counted: bool, kept: bool}>
     */
    private function totalsRead(array $kept, float $countT0, string $message, bool $fromKeptView = false): Result
    {
        $countMs = ($this->monotonicClock->now() - $countT0) * 1000;
        $this->logger->debug(sprintf(
            $message,
            $countMs,
            CountFormatter::format($kept['total_files']),
            CountFormatter::format($kept['total_dirs']),
        ), LogCategory::forClass(self::class));

        return Result::successWithArray(['files' => $kept['total_files'], 'folders' => $kept['total_dirs'], 'ms' => $countMs, 'counted' => true, 'kept' => $fromKeptView], 'Folder totals read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The count of a filtered view that another worker stored in cache_folder_counts while nothing
     * it reads has changed since, which this worker's memo then keeps as well, or null.
     *
     * @return array{total_files: int, total_dirs: int}|null
     */
    private function sharedCount(string $cacheKey, string $rowKey, ?ConnectionChangeMarks $marks, string $countSql): ?array
    {
        $stamp = $this->transientCountMemo->sharedStamp($cacheKey, [$countSql]);
        if ($stamp === null) {
            return null;
        }
        $found = $this->folderGroupCountCacheRepository->find($rowKey, $stamp)->log($this->resultHandler, __METHOD__);
        $shared = $found->isSuccess() ? $found->getValue() : null;
        if ($shared !== null) {
            $this->transientCountMemo->storeUnlessChanged($cacheKey, $marks, $shared['total_files'], $shared['total_dirs'], [$countSql]);
        }

        return $shared;
    }

    /**
     * Every folder the folder view lists, in the order its pages list them, each with its file
     * count. A folder's row sits where the rows before it end, so the browser places every
     * folder of the view from this one answer of one row per folder, without the files.
     *
     * @param string[] $visibleColumnKeys
     * @return Result<list<array{label: string, count: int}>>
     */
    public function outline(MediaQueryState $state, array $visibleColumnKeys): Result
    {
        $startedAt = $this->monotonicClock->now();
        if ($state->folderSort !== '') {
            if (!$state->folderSetHeld) {
                $filled = $this->folderSets->fill($state);
                if ($filled->isFailure()) {
                    return $filled;
                }
            }
            $totals = $this->folderSets->totals();
            $groups = $this->folderSets->window(0, $totals['files'] + $totals['folders']);
            if ($groups->isFailure()) {
                return $groups;
            }
            $folders = array_map(static fn(array $group): array => ['label' => $group['label'], 'count' => $group['count']], $groups->getValue());

            return $this->outlineRead($folders, $startedAt);
        }

        $this->resolvePathScopeShape($state);
        $totalsResult = $this->groupTotals($state, $visibleColumnKeys);
        if ($totalsResult->isFailure()) {
            return $totalsResult;
        }
        $structureQuery = $this->folderGroupQueryBuilder->buildGroupStructureQuery($state, $visibleColumnKeys, $totalsResult->getValue()['files']);
        $files = $totalsResult->getValue()['files'];
        $kept = $this->structures->all($state, fn(?string $after): \App\Core\Database\BuiltQuery => $this->folderGroupQueryBuilder->buildGroupStructureQuery($state, $visibleColumnKeys, $files, $after));
        $structureResult = $kept === null
            ? $this->sqliteStatementRunner->fetchAll($structureQuery->sql, $structureQuery->bindings, 'outline structure', LogCategory::forClass(self::class))
            : $kept;
        if ($structureResult->isFailure()) {
            return $structureResult;
        }
        $folders = [];
        foreach ($structureResult->getValue() as $groupRow) {
            $label = RowCast::string($groupRow['group_label'] ?? $groupRow['label'] ?? null);
            if (max(1, RowCast::int($groupRow['spellings'] ?? null)) === 1) {
                $folders[] = ['label' => $label, 'count' => RowCast::int($groupRow['cnt'] ?? $groupRow['count'] ?? null)];
                continue;
            }
            $spellings = $this->foldersOfGroup($state, $label, $visibleColumnKeys);
            if ($spellings->isFailure()) {
                return $spellings;
            }
            array_push($folders, ...$spellings->getValue());
        }

        return $this->outlineRead($folders, $startedAt);
    }

    /**
     * @param list<array{label: string, count: int}> $folders
     * @return Result<list<array{label: string, count: int}>>
     */
    private function outlineRead(array $folders, float $startedAt): Result
    {
        $this->logger->debug(sprintf(
            'Folder outline in %.2fms (folders=%s).',
            ($this->monotonicClock->now() - $startedAt) * 1000,
            CountFormatter::format(count($folders)),
        ), LogCategory::forClass(self::class));

        return Result::successWithArray($folders, 'Folder outline read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** Whether this worker holds the folders in the request's order, see {@see FolderSetMaterializer::find()}. */
    public function holdsOrder(MediaQueryState $state): bool
    {
        return $this->folderSets->find($state);
    }

    /**
     * The same page with the folders in the order of a column, which {@see FolderSetMaterializer}
     * keeps with the position of each folder's header.
     *
     * @param string[] $visibleColumnKeys
     * @return Result<array{rows: list<MediaTableRow>, total_rows: int, total_files: int, folder_plan: list<array{kind: string, group_label?: string, file_count?: int, count?: int}>, counted: bool}>
     */
    private function fetchByColumn(MediaQueryState $state, array $visibleColumnKeys, int $offset, int $perPage): Result
    {
        if (!$state->folderSetHeld) {
            $filled = $this->folderSets->fill($state);
            if ($filled->isFailure()) {
                return $filled;
            }
        }
        $totals = $this->folderSets->totals();
        $totalRows = $totals['files'] + $totals['folders'];
        $end = min($offset + $perPage, $totalRows);
        $groups = $this->folderSets->window($offset, $end);
        if ($groups->isFailure()) {
            return $groups;
        }
        $plan = [];
        $slices = [];
        foreach ($groups->getValue() as $group) {
            $step = self::planGroupWindow($group['pos'], $group['label'], $group['count'], $offset, $end);
            array_push($plan, ...$step['plan']);
            array_push($slices, ...$step['slices']);
        }
        $rows = $this->fetchSlices($state, $visibleColumnKeys, $slices);
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(
            ['rows' => $rows->getValue(), 'total_rows' => $totalRows, 'total_files' => $totals['files'], 'folder_plan' => $plan, 'counted' => true],
            'Folder page by a column complete.',
            LogLevel::Verbose,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The file rows of a window, one query per folder. Each seeks its folder and uses a small local
     * OFFSET (0 to perPage) instead of a global file offset that could be hundreds of thousands of
     * entries deep, so SQLite skips only the local offset.
     *
     * @param string[] $visibleColumnKeys
     * @param list<array{group_label: string, local_offset: int, count: int}> $slices
     * @return Result<list<MediaTableRow>>
     */
    private function fetchSlices(MediaQueryState $state, array $visibleColumnKeys, array $slices): Result
    {
        $rows = [];
        if ($slices !== []) {
            // One statement for the whole page: the directories differ only in three
            // bound values, so the query is built (and prepared) once and re-bound per
            // directory. See FolderSliceQuery.
            $sliceTemplate = $this->inSavedYearOrder($this->mediaTableQueryBuilder->buildFolderSliceQuery($state, $visibleColumnKeys));
            foreach ($slices as $slice) {
                $sliceQuery = $sliceTemplate->forDirectory(
                    $slice['group_label'],
                    $slice['local_offset'],
                    $slice['count'],
                );
                $sliceResult = $this->sqliteStatementRunner->fetchAll($sliceQuery->sql, $sliceQuery->bindings, 'slice', LogCategory::forClass(self::class));
                if ($sliceResult->isFailure()) {
                    return $sliceResult;
                }
                array_push($rows, ...$this->rowHydrator->hydrateRows($sliceResult->getValue()));
            }
        }

        return Result::successWithArray($rows);
    }

    /**
     * The page's folder statement with the order Metadata Priority has now in place of every order it
     * could have, read here once for the page. The statement runs once for each folder, and it reads
     * the order from the settings each time otherwise. A page that shows neither the Year nor the
     * Release Date reads no order. When the order cannot be read, the statement stays as it was built
     * and shows the same years and dates, only slower.
     */
    private function inSavedYearOrder(FolderSliceQuery $slice): FolderSliceQuery
    {
        if (!ShownTitleIdentity::readsYearOrder($slice->sql)) {
            return $slice;
        }
        $order = $this->sqliteStatementRunner
            /* sql-identifier: ShownTitleIdentity::savedOrderSql(), whose text this code alone decides */
            ->fetchScalarInt(ShownTitleIdentity::savedOrderSql(), [], 'year order', LogCategory::forClass(self::class))
            ->log($this->resultHandler, __METHOD__);

        return $order->isSuccess() ? $slice->inYearOrder($order->getValue()) : $slice;
    }

    /**
     * The folders of a group whose names differ only in capital letters, with their file counts.
     *
     * @param string[] $visibleColumnKeys
     * @return Result<list<array{label: string, count: int}>>
     */
    private function foldersOfGroup(MediaQueryState $state, string $groupLabel, array $visibleColumnKeys): Result
    {
        $query = $this->folderGroupQueryBuilder->buildGroupSpellingsQuery($state, $groupLabel, $visibleColumnKeys);
        $result = $this->sqliteStatementRunner->fetchAll($query->sql, $query->bindings, 'group spellings', LogCategory::forClass(self::class));
        if ($result->isFailure()) {
            return $result;
        }

        return Result::successWithArray(array_map(
            static fn(array $row): array => ['label' => RowCast::string($row['group_label'] ?? null), 'count' => RowCast::int($row['cnt'] ?? null)],
            array_values($result->getValue()),
        ), 'Read the folders of one group.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Decides whether this request's path scope names a live file or a directory, recording
     * the answer on the state for
     * {@see \App\Web\Query\FolderGroupQueryBuilder::buildGroupDirectoryBand()}.
     *
     * Best-effort by design: no path scope, `directChildrenOnly` or a trailing slash means
     * there is nothing to resolve, and a failed resolution leaves the flag null so the
     * queries build no band and keep the plan they had. Never fails the page over a plan
     * hint. A path that is both a live file and a directory prefix is left null too, so its
     * subtree cannot be lost to an equality band.
     *
     * Every outcome logs, including the two that leave the flag null, because an unbanded
     * query scans and {@see \App\Core\Database\QueryPlanAuditor} reports that as a SCAN
     * advisory. The reason belongs in the same log as the advisory, or the scan reads as
     * the band having stopped working.
     */
    private function resolvePathScopeShape(MediaQueryState $state): void
    {
        $shapeQuery = $this->folderGroupQueryBuilder->buildPathScopeShapeQuery($state);
        if ($shapeQuery === null) {
            return;
        }

        $shapeT0 = $this->monotonicClock->now();
        $shapeResult = $this->sqliteStatementRunner->fetchOne(
            $shapeQuery->sql,
            $shapeQuery->bindings,
            'path scope shape',
            LogCategory::forClass(self::class),
        );
        $shapeResult->log($this->resultHandler, __METHOD__);
        if ($shapeResult->isFailure()) {
            $this->logger->debug(sprintf(
                'Path scope shape in %.2fms (unresolved: the shape query failed, so the queries build no band and scan).',
                ($this->monotonicClock->now() - $shapeT0) * 1000,
            ), LogCategory::forClass(self::class));
            return;
        }

        $row = $shapeResult->getValue();
        if ($row === null) {
            return;
        }

        $isFile = RowCast::int($row['is_file'] ?? 0) === 1;
        $hasDescendants = RowCast::int($row['has_descendants'] ?? 0) === 1;
        if ($isFile && $hasDescendants) {
            $this->logger->debug(sprintf(
                'Path scope shape in %.2fms (unresolved: the path is both a live file and a folder prefix, '
                . 'so an equality band would lose its subtree and the queries scan).',
                ($this->monotonicClock->now() - $shapeT0) * 1000,
            ), LogCategory::forClass(self::class));
            return;
        }

        $state->pathScopeIsFile = $isFile;
        $this->logger->debug(sprintf(
            'Path scope shape in %.2fms (file=%s).',
            ($this->monotonicClock->now() - $shapeT0) * 1000,
            $isFile ? 'yes' : 'no',
        ), LogCategory::forClass(self::class));
    }

    /**
     * Pure interleaved-window math for one directory group.
     *
     * Given the interleaved position of a group's header ($pos), the group's
     * label and file count ($cnt), and the requested window [$offset, $end),
     * returns the plan entries and per-group file slices this group contributes to the
     * visible window, and the interleaved position of the next group's header.
     *
     * A group contributes nothing until its interleaved span reaches $offset. Its
     * folder header sits at index $pos; its file i (0-based) sits at $pos+1+i.
     * `local_offset`/`count` are within the directory only, so the caller can seek
     * straight to the group boundary instead of scanning the full sorted result.
     *
     * @return array{
     *   plan: list<array{kind: string, group_label?: string, file_count?: int, count?: int}>,
     *   slices: list<array{group_label: string, local_offset: int, count: int}>,
     *   nextPos: int
     * }
     */
    public static function planGroupWindow(int $pos, string $groupLabel, int $cnt, int $offset, int $end): array
    {
        /** @var list<array{kind: string, group_label?: string, file_count?: int, count?: int}> $plan */
        $plan = [];
        /** @var list<array{group_label: string, local_offset: int, count: int}> $slices */
        $slices = [];

        $groupEnd = $pos + 1 + $cnt;   // exclusive interleaved end of this group

        if ($groupEnd > $offset) {
            // Folder header sits at interleaved index $pos.
            if ($pos >= $offset && $pos < $end) {
                $plan[] = ['kind' => 'folder', 'group_label' => $groupLabel, 'file_count' => $cnt];
            }

            // File i (0-based within this group) sits at interleaved index $pos + 1 + i.
            $iLo = max(0, $offset - $pos - 1);
            $iHi = min($cnt, $end - $pos - 1);
            if ($iHi > $iLo) {
                $plan[] = ['kind' => 'files', 'count' => $iHi - $iLo];
                // Record a per-group slice: local_offset is within this directory only,
                // so SQLite can seek directly to the group boundary instead of scanning
                // from the beginning of the full sorted result.
                $slices[] = ['group_label' => $groupLabel, 'local_offset' => $iLo, 'count' => $iHi - $iLo];
            }
        }

        return ['plan' => $plan, 'slices' => $slices, 'nextPos' => $groupEnd];
    }
}
