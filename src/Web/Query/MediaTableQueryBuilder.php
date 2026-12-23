<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Config\SettingsRegistry;
use App\Core\Database\BuiltQuery;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\MediaTable\Fields\CalculatedFieldCatalog;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\Web\Models\MediaQueryState;

/**
 * Builds the media table's row statements for a request: the page, the count, a folder's
 * slice, the id and path lists, the selection count, one row, and the template values. The
 * folder grouping statements are {@see FolderGroupQueryBuilder}'s.
 */
class MediaTableQueryBuilder
{
    /** The page's file ids, as {@see CalculatedFieldCatalog::pageJoins()} declares them. */
    private const string PAGE_IDS_SQL = 'SELECT id FROM ' . CalculatedFieldCatalog::PAGE_IDS;

    private readonly MediaTableWhereBuilder $whereBuilder;

    public function __construct(
        ?FilterConditionBuilder $filterConditionBuilder = null,
        private readonly int $flatFilterMinOffsetRows = SettingsRegistry::FLAT_INLINE_FILTER_MIN_OFFSET_ROWS,
    ) {
        $this->whereBuilder = new MediaTableWhereBuilder($filterConditionBuilder);
    }

    /** @param string[] $visibleColumnKeys */
    public function buildDataQuery(MediaQueryState $state, array $visibleColumnKeys = []): BuiltQuery
    {
        $alloc = new SqlPlaceholderAllocator();
        $selectColumnKeys = MediaTableOrdering::expandVisibleColumnKeysForSort($visibleColumnKeys, $state);
        $dependencies = MediaTableJoins::resolveDependencies($state, $selectColumnKeys, false);

        if ($state->sortedPageIds !== null) {
            $ids = $state->sortedPageIds === [] ? 'NULL' : implode(',', $state->sortedPageIds);
            $rollups = ['with' => [], 'joins' => []];
            if (!$this->calculatedFilterRequiresDerivedRollup($state)) {
                $rollups = CalculatedFieldCatalog::pageJoins(Cast::toStringList($dependencies['calc_derived']), 'SELECT id FROM media_files WHERE id IN (' . $ids . ')');
                $dependencies['calc_derived'] = [];
            }
            $where = $this->whereBuilder->buildWhere($state, $dependencies, $alloc);
            return new BuiltQuery(
                self::withSql($rollups)
                . $this->baseSelectSql($state, $selectColumnKeys, $dependencies, false, rollups: $rollups, byRowid: true)
                . $where->sql . ' AND mf.id IN (' . $ids . ')'
                . MediaTableOrdering::buildOrderBy($state),
                $where->bindings,
            );
        }

        // For paged views with stable/base-table sorts, preselect page IDs first,
        // then hydrate full rows. This avoids evaluating wide SELECT expressions
        // (notably multi-track group_concat subqueries) across the full filtered set.
        // buildWhere runs twice (subquery + outer); one shared allocator keeps every
        // placeholder name unique across both, so their bindings union cleanly.
        if ($state->perPage !== null && $this->canUseIdSubqueryPagination($state)) {
            // The ID subquery joins only the rollups FILTER rules name. A projected rollup is
            // read outside it, for the page's files alone, so a bounded page groups nothing
            // of the rest of the library. When a calculated filter is present, its global
            // rollup belongs here and the projected value reads the global one outside.
            // The sort key can never be calculated on this path. A visible column's other joins
            // stay outside too, because a title sort reads them for every file it orders.
            $idSubqueryDependencies = MediaTableJoins::resolveDependencies($state, MediaTableOrdering::expandVisibleColumnKeysForSort([], $state), false);
            $idSubqueryDependencies['calc_derived'] = CalculatedFieldCatalog::resolveRequirements(
                MediaTableJoins::extractCalculatedFieldKeys($state, [], true),
            )['derived'];
            $idSubquery = $this->buildPagedIdSubquery($state, $idSubqueryDependencies, $alloc);

            // The subquery has already enforced the complete Boolean filter. Recompiling
            // any subset outside it changes OR groups when a calculated rule is omitted.
            $outerDependencies = $dependencies;
            $projectedRollups = CalculatedFieldCatalog::resolveRequirements(
                MediaTableJoins::calculatedKeysFromColumnKeys($selectColumnKeys),
            )['derived'];
            $rollups = CalculatedFieldCatalog::pageJoins(
                $this->canUsePagedCalculatedProjection($state) ? $projectedRollups : [],
                $idSubquery->sql,
            );
            $outerDependencies['calc_derived'] = $rollups['joins'] === [] ? $projectedRollups : [];

            $where = $this->whereBuilder->buildWhere($state, $outerDependencies, $alloc, skipFilterRules: true);

            $sql = self::withSql($rollups)
                . $this->baseSelectSql($state, $selectColumnKeys, $outerDependencies, false, rollups: $rollups)
                . $where->sql
                . ' AND mf.id IN (' . ($rollups['with'] === [] ? $idSubquery->sql : self::PAGE_IDS_SQL) . ')'
                . MediaTableOrdering::buildOrderBy($state);

            return new BuiltQuery($sql, array_merge($idSubquery->bindings, $where->bindings));
        }

        $where = $this->whereBuilder->buildWhere($state, $dependencies, $alloc);
        $sql = $this->baseSelectSql($state, $selectColumnKeys, $dependencies, true, $where->sql)
            . $where->sql
            . MediaTableOrdering::buildOrderBy($state);

        if ($state->perPage !== null) {
            $sql .= ' LIMIT ' . $state->perPage . ' OFFSET ' . $state->offset();
        }

        return new BuiltQuery($sql, $where->bindings);
    }

    /**
     * One counting statement per index that seeks rules of the page's filter, as
     * {@see MediaTableWhereBuilder::ruleSeekCounts()} builds them, keyed by the index.
     *
     * @return array<string, BuiltQuery>
     */
    public function buildRuleSeekCounts(MediaQueryState $state): array
    {
        return array_map(
            static fn(SqlFragment $count): BuiltQuery => new BuiltQuery($count->sql, $count->bindings),
            $this->whereBuilder->ruleSeekCounts($state),
        );
    }

    /** @param string[] $visibleColumnKeys */
    public function buildCountQuery(MediaQueryState $state, array $visibleColumnKeys = []): BuiltQuery
    {
        $alloc = new SqlPlaceholderAllocator();
        $dependencies = MediaTableJoins::resolveDependencies($state, $visibleColumnKeys, true);
        $joinSql = MediaTableJoins::buildJoinSql($dependencies);

        $where = $this->whereBuilder->buildWhere($state, $dependencies, $alloc, everyFile: true);

        // When counting files in a specific directory (directChildrenOnly), force
        // idx_media_files_sort_group_file_extension so the equality on the dir expression can seek
        // directly to the folder's B-tree entries instead of scanning the whole table.
        // Any other path or library scope seeks the index scopeSeekIndex() names, and a count
        // of the whole live library reads the narrowest index that holds it.
        $scopeIndex = MediaTableIndexHints::scopeSeekIndex($state, $where->sql)
            ?? MediaTableIndexHints::liveCountIndex($state, $where->sql, $joinSql);
        $indexedBy = match (true) {
            $state->listsRemovedFiles() => '',
            $state->directChildrenOnly && $state->path !== '' && $joinSql === '' => ' INDEXED BY idx_media_files_sort_group_file_extension',
            $scopeIndex !== null => ' INDEXED BY ' . $scopeIndex,
            default => '',
        };

        return new BuiltQuery(
            'SELECT COUNT(1)
                FROM media_files mf' . $indexedBy . '
                ' . $joinSql . $where->sql,
            $where->bindings,
        );
    }

    /**
     * Builds the reusable data query for a contiguous slice of files within a single
     * directory group. Instead of using a global file offset (which forces SQLite to scan
     * through the entire sorted index from the beginning), this adds a WHERE filter for
     * the specific directory and uses a small local OFFSET within that group only.
     *
     * SQLite performs a B-tree range-seek to the group boundary (O(log n)) and then
     * skips only the local-offset entries, so the cost is O(log n + local_offset) rather
     * than O(global_file_offset). That removes the 370 ms mid-table scan on a large
     * library.
     *
     * The directory, the limit and the offset are bound rather than baked in, so one page's
     * worth of directories shares a single statement. {@see FolderSliceQuery} says why that
     * matters beyond saving the rebuild.
     *
     * @param string[] $visibleColumnKeys
     */
    public function buildFolderSliceQuery(MediaQueryState $state, array $visibleColumnKeys): FolderSliceQuery
    {
        $alloc = new SqlPlaceholderAllocator();
        $selectColumnKeys = MediaTableOrdering::expandVisibleColumnKeysForSort($visibleColumnKeys, $state);
        $dependencies = MediaTableJoins::resolveDependencies($state, $selectColumnKeys, false);
        $projectedRollups = $this->canUseFolderSliceCalculatedProjection($state) ? Cast::toStringList($dependencies['calc_derived']) : [];
        $sortRollups = [];
        if ($projectedRollups !== []) {
            // The slice's files are known once it is ordered, and a rollup then reads what
            // those files hold. A sort by a rollup needs it for the whole directory first.
            $sortRollups = CalculatedFieldCatalog::resolveRequirements(
                MediaTableJoins::calculatedKeysFromColumnKeys(MediaTableOrdering::expandVisibleColumnKeysForSort([], $state)),
            )['derived'];
            $dependencies['calc_derived'] = [];
        }

        // Match the directory exactly. The match is case sensitive, because the column
        // compares BINARY, as the folder slice indexes key it.
        // The label is bound, not embedded in the SQL literal. An Also Show mode membership
        // seeks the same folder in its groups table.
        $directoryName = $alloc->next();
        $where = $this->whereBuilder->buildWhere($state, $dependencies, $alloc, sliceFolderParam: $directoryName);

        $limitName = $alloc->next();
        $offsetName = $alloc->next();

        // Every directory index is partial on live rows. A run that lists its removed files
        // therefore also bounds the slice to the folder's path range, which seeks
        // idx_media_files_path_range, the one path index that holds removed rows. Without it
        // each slice scanned every media_files row, 247 ms a folder on a large library.
        $removedRowsRange = $state->listsRemovedFiles()
            ? " AND mf.file_path >= {$directoryName} || '/' AND mf.file_path < {$directoryName} || '0'"
            : '';

        $inDirectory = " AND mf.directory = {$directoryName}" . $removedRowsRange;
        // SQLite reads a bare bound LIMIT while it plans, and prepares the whole statement again when
        // the next folder binds another number. It does not read a sum, so the page prepares once.
        $slice = $where->sql . $inDirectory . MediaTableOrdering::buildOrderBy($state, oneFolder: true)
            . ' LIMIT ' . $limitName . ' + 0 OFFSET ' . $offsetName;

        if ($projectedRollups !== [] && $sortRollups === []) {
            $sortKeys = MediaTableOrdering::expandVisibleColumnKeysForSort([], $state);
            $ids = $this->baseSelectSql($state, $sortKeys, MediaTableJoins::resolveDependencies($state, $sortKeys, false), true, $where->sql) . $slice;
            $rollups = CalculatedFieldCatalog::pageJoins($projectedRollups, 'SELECT id FROM (' . $ids . ')');
            $sql = self::withSql($rollups)
                . $this->baseSelectSql($state, $selectColumnKeys, $dependencies, false, rollups: $rollups)
                . ' WHERE mf.id IN (' . self::PAGE_IDS_SQL . ')'
                . MediaTableOrdering::buildOrderBy($state, oneFolder: true);
        } else {
            $rollups = CalculatedFieldCatalog::pageJoins(
                $projectedRollups,
                'SELECT mf.id AS id FROM media_files mf WHERE ' . ($state->listsRemovedFiles() ? '1 = 1' : 'mf.deleted_at IS NULL') . $inDirectory,
            );
            $sql = self::withSql($rollups)
                . $this->baseSelectSql($state, $selectColumnKeys, $dependencies, true, $where->sql, $rollups)
                . $slice;
        }

        return new FolderSliceQuery(
            $sql,
            $where->bindings,
            $directoryName,
            $limitName,
            $offsetName,
        );
    }

    /**
     * Builds a lightweight query returning only mf.id for every row matching the current
     * filters, with no pagination, no column data and no ORDER BY. The browser's select all
     * uses it, and passes `$everyFile`, because nothing narrows its statement further.
     */
    public function buildAllIdsQuery(MediaQueryState $state, bool $everyFile = false): BuiltQuery
    {
        $alloc = new SqlPlaceholderAllocator();

        // Reuse the count query's minimal dependencies, because only mf.id is projected
        // and no column key is needed. There is no ORDER BY, because the JS Set ignores
        // order and skipping it avoids a filesort on a large result set.
        $dependencies = MediaTableJoins::resolveDependencies($state, [], true);

        $where = $this->whereBuilder->buildWhere($state, $dependencies, $alloc, everyFile: $everyFile);

        return new BuiltQuery(
            'SELECT mf.id
                FROM media_files mf
                ' . MediaTableJoins::buildJoinSql($dependencies) . $where->sql,
            $where->bindings,
        );
    }

    /**
     * {@see buildAllIdsQuery()} over the files `$candidates` names, which it reads first, so the
     * statement tests those files alone and stops at its LIMIT as soon as enough of them match.
     * `$candidates` yields each file once as `id`, and its placeholders take a prefix of their own.
     */
    public function buildAllIdsQueryOver(MediaQueryState $state, BuiltQuery $candidates): BuiltQuery
    {
        $all = $this->buildAllIdsQuery($state);
        $from = 'FROM media_files mf';
        $at = strpos($all->sql, $from);
        if ($at === false) {
            return $all;
        }

        // CROSS JOIN keeps the candidates as the outer loop, because SQLite never reorders it.
        return new BuiltQuery(
            substr($all->sql, 0, $at) . 'FROM (' . $candidates->sql . ') _candidate CROSS JOIN media_files mf ON mf.id = _candidate.id'
            . substr($all->sql, $at + strlen($from)),
            array_merge($candidates->bindings, $all->bindings),
        );
    }

    /**
     * {@see buildAllIdsQuery()} narrowed to one keyset page: the ids past `$seek`, in
     * `$orderBy`, at most `$limitPlaceholder` of them. A v1 search pages with it.
     *
     * The page runs inside the filter's own statement, so under the id order SQLite walks the
     * rowid and stops at the page's last match. A page of a match of hundreds of thousands of files then costs 2 ms,
     * where finding every match first cost 210 ms. Another order sorts the whole match. No
     * index is named, because a sort index walked for a rare match reads the whole library,
     * 5 to 8 s a page. `$seek` and `$orderBy` are code-built from a sort allowlist's
     * expressions on `mf`, and their values are bound by the caller.
     */
    public function buildMatchingIdsPageQuery(MediaQueryState $state, string $seek, string $orderBy, string $limitPlaceholder): BuiltQuery
    {
        $all = $this->buildAllIdsQuery($state);

        return new BuiltQuery(
            $all->sql . ' AND ' . $seek . ' ORDER BY ' . $orderBy . ' LIMIT ' . $limitPlaceholder,
            $all->bindings,
        );
    }

    /**
     * Returns the id and path of every file matching the current filters, up to `$limit`.
     *
     * It is `buildAllIdsQuery()` with the path projected, so a clipboard copy of "select all"
     * covers the rows select all checked.
     */
    public function buildMatchingPathsQuery(MediaQueryState $state, int $limit): BuiltQuery
    {
        $alloc = new SqlPlaceholderAllocator();
        $dependencies = MediaTableJoins::resolveDependencies($state, [], true);
        $where = $this->whereBuilder->buildWhere($state, $dependencies, $alloc);

        return new BuiltQuery(
            'SELECT mf.id, mf.file_path
                FROM media_files mf
                ' . MediaTableJoins::buildJoinSql($dependencies) . $where->sql
            . ' LIMIT ' . max(0, $limit),
            $where->bindings,
        );
    }

    /**
     * Every file id a Flat view shows, as `id`, in the view's order, with only the joins its
     * filter and its sort read, for the order {@see KeptFlatOrders} keeps, or null when the filter
     * or the sort reads a calculated field whose rollup the request did not materialize. No index is forced, because
     * the statement reads every file it shows and SQLite then picks the narrowest one. With `$changedOnly` the
     * files are those whose ids {@see KeptFolderViews::CHANGED_TABLE} holds, each sought by its id.
     */
    public function buildKeptOrderQuery(MediaQueryState $state, bool $changedOnly = false): ?BuiltQuery
    {
        $alloc = new SqlPlaceholderAllocator();
        // A sort by a column of the file's own row joins only what the filter reads, as a count
        // does, so the order reads each journaled table once and can be kept.
        $sortKeys = MediaTableOrdering::expandVisibleColumnKeysForSort([], $state);
        $ownRow = MediaTableOrdering::sortsByFileColumn($state);
        $dependencies = MediaTableJoins::resolveDependencies($state, $ownRow ? [] : $sortKeys, $ownRow);
        // A calculated field is read from its rollup, which only a request that built it holds.
        if (Cast::toStringList($dependencies['calc_derived']) !== [] && !$state->useMaterializedCalcRollups) {
            return null;
        }
        $where = $this->whereBuilder->buildWhere($state, $dependencies, $alloc, everyFile: true, knownFiles: $changedOnly);
        $changed = $changedOnly ? ' AND mf.id IN (SELECT id FROM temp.' . KeptFolderViews::CHANGED_TABLE . ')' : '';
        $joinSql = MediaTableJoins::buildJoinSql($dependencies);
        // A sort by a value the table works out orders by the value's column name, so the statement
        // makes that column as the table's own query does. Without it SQLite reads the double-quoted
        // name as a text, the same for every file, and the order falls to the file ids.
        $projected = MediaTableOrdering::sortsByProjectedValue($state)
            ? MediaColumnReferenceCatalog::sqlSelectExpressionsForKeys(MediaColumnReferenceCatalog::partitionMultiTrackKeys($sortKeys)['other'])
            : [];

        return new BuiltQuery(
            'SELECT mf.id AS id' . ($projected === [] ? '' : ', ' . implode(', ', $projected)) . ' FROM media_files mf '
            . ($ownRow ? FolderGroupQueryBuilder::joinsTheConditionsRead($joinSql, $where->sql) : $joinSql)
            . $where->sql . $changed
            . MediaTableOrdering::buildOrderBy($state),
            $where->bindings,
        );
    }

    /** Returns file ids in the same order as the flat table. */
    public function buildOrderedIdsQuery(MediaQueryState $state): BuiltQuery
    {
        $alloc = new SqlPlaceholderAllocator();
        $sortKeys = MediaTableOrdering::expandVisibleColumnKeysForSort([], $state);
        $dependencies = MediaTableJoins::resolveDependencies($state, $sortKeys, false);
        $where = $this->whereBuilder->buildWhere($state, $dependencies, $alloc);

        return new BuiltQuery(
            $this->baseSelectSql($state, $sortKeys, $dependencies, true, $where->sql)
            . $where->sql
            . MediaTableOrdering::buildOrderBy($state),
            $where->bindings,
        );
    }

    /**
     * Every file id the request matches, in the table's order, with only the columns the order
     * reads. It is {@see buildOrderedIdsQuery()} without the row's columns, which a sort of the
     * whole library would otherwise carry. It is for a sort by a `media_files` column, and
     * {@see buildRowListKeys()} serves the others.
     */
    public function buildRowListQuery(MediaQueryState $state): BuiltQuery
    {
        $alloc = new SqlPlaceholderAllocator();
        $dependencies = MediaTableJoins::resolveDependencies($state, [], false);
        $where = $this->whereBuilder->buildWhere($state, $dependencies, $alloc);

        return new BuiltQuery(
            'SELECT mf.id AS id, ' . MediaTableOrdering::resolveGroupLabelExpression($state) . ' AS group_label FROM media_files mf'
            . MediaTableIndexHints::buildIndexHint($state, $where->sql) . ' '
            . MediaTableJoins::buildJoinSql($dependencies) . $where->sql
            . MediaTableOrdering::buildOrderBy($state),
            $where->bindings,
        );
    }

    /**
     * The sort values of listed files, and the order a list sorts them by. The files are those
     * `$idsSql` selects, and no filter or scope applies, so a file that stopped matching still
     * has its place. A list reads them some thousands of files at a time and sorts the stored
     * values, so no statement holds a read of the library for a sort of it.
     *
     * @param string $idsSql a SELECT of file ids with its placeholders bound by the caller
     */
    public function buildRowListKeys(MediaQueryState $state, string $idsSql): RowListKeys
    {
        $unfiltered = clone $state;
        $unfiltered->filterRules = [];
        $unfiltered->q = '';
        $unfiltered->type = 'all';
        $sortKeys = MediaTableOrdering::expandVisibleColumnKeysForSort([], $unfiltered);
        $joins = MediaTableJoins::buildJoinSql(MediaTableJoins::resolveDependencies($unfiltered, $sortKeys, false));
        $group = MediaTableOrdering::resolveGroupLabelExpression($unfiltered);
        $projected = MediaTableOrdering::sortsByProjectedValue($unfiltered);

        $columns = [];
        $values = ['mf.id AS id'];
        $order = [];
        foreach (MediaTableOrdering::listTerms($unfiltered) as $term) {
            if ($term['expression'] === 'mf.id') {
                $order[] = 'id ' . $term['direction'];
                continue;
            }
            $column = 'k' . count($columns);
            $columns[] = $column;
            $expression = $term['expression'] === 'group_label' && !$projected ? $group : $term['expression'];
            $values[] = $expression . ' AS ' . $column;
            $order[] = $column . $term['collation'] . ' ' . $term['direction'];
        }
        $listed = ' FROM media_files mf ' . $joins . ' WHERE mf.id IN (' . $idsSql . ')';
        if ($projected) {
            // The sort term names the projected value by its row key, which a SELECT can only
            // read from a subquery.
            $projection = MediaColumnReferenceCatalog::sqlSelectExpressionsForKeys($sortKeys);
            $listed = ' FROM (SELECT ' . implode(', ', ['mf.id AS id', $group . ' AS group_label', ...$projection]) . $listed . ') mf';
        }

        return new RowListKeys($columns, 'SELECT ' . implode(', ', $values) . $listed, implode(', ', $order));
    }

    /**
     * The rows of the files `$ids` names, in no order, removed files included. It carries no
     * filter or scope, because the ids were chosen by a statement that did, so a file that
     * changed or left the library since is still read.
     *
     * @param list<int> $ids
     * @param string[] $visibleColumnKeys
     */
    public function buildRowsByIdQuery(MediaQueryState $state, array $ids, array $visibleColumnKeys): BuiltQuery
    {
        $selectColumnKeys = MediaColumnReferenceCatalog::sanitizeColumnKeys($visibleColumnKeys);
        $dependencies = MediaTableJoins::resolveTreeDependencies($selectColumnKeys);
        $idsName = (new SqlPlaceholderAllocator())->next();
        $idList = "SELECT value AS id FROM json_each({$idsName})";
        $rollups = CalculatedFieldCatalog::pageJoins(Cast::toStringList($dependencies['calc_derived']), $idList);
        $dependencies['calc_derived'] = [];

        return new BuiltQuery(
            self::withSql($rollups)
            . $this->baseSelectSql($state, $selectColumnKeys, $dependencies, false, rollups: $rollups)
            . " WHERE mf.id IN ({$idList})",
            [$idsName => [Json::encodeValue($ids) ?? '[]', SQLITE3_TEXT]],
        );
    }

    /**
     * Builds a COUNT(DISTINCT mf.id) over the union of the explicitly selected file ids and
     * every file at any depth under the given folder paths, still scoped by the current
     * filters and library. The selection summary endpoint uses it, so the selection band, the
     * context menus and the task picker show one effective file count rather than
     * double-counting a file that is both selected individually and covered by a selected
     * ancestor folder.
     *
     * @param int[] $fileIds
     * @param string[] $folderPaths
     */
    public function buildSelectionCountQuery(MediaQueryState $state, array $fileIds, array $folderPaths): BuiltQuery
    {
        return $this->buildSelectionQuery($state, $fileIds, $folderPaths, 'COUNT(DISTINCT mf.id) AS cnt');
    }

    /**
     * Returns the ids included in the current filtered selection.
     *
     * @param int[] $fileIds
     * @param string[] $folderPaths
     */
    public function buildSelectionIdsQuery(MediaQueryState $state, array $fileIds, array $folderPaths): BuiltQuery
    {
        return $this->buildSelectionQuery($state, $fileIds, $folderPaths, 'DISTINCT mf.id AS id');
    }

    /**
     * The selection's file count and total size, in one pass over the ids
     * {@see buildSelectionIdsQuery()} matches, so a file selected on its own and under a
     * selected folder counts once.
     *
     * @param int[] $fileIds
     * @param string[] $folderPaths
     */
    public function buildSelectionTotalsQuery(MediaQueryState $state, array $fileIds, array $folderPaths): BuiltQuery
    {
        $ids = $this->buildSelectionIdsQuery($state, $fileIds, $folderPaths);

        return new BuiltQuery(
            'SELECT COUNT(*) AS files, COALESCE(SUM(f.file_size), 0) AS bytes
                FROM media_files f
               WHERE f.id IN (' . $ids->sql . ')',
            $ids->bindings,
        );
    }

    /**
     * The first `$limit` file ids of the selection in table order, by file path.
     *
     * @param int[] $fileIds
     * @param string[] $folderPaths
     */
    public function buildSelectionPageQuery(MediaQueryState $state, array $fileIds, array $folderPaths, int $limit): BuiltQuery
    {
        $ids = $this->buildSelectionIdsQuery($state, $fileIds, $folderPaths);

        return new BuiltQuery(
            'SELECT f.id FROM media_files f WHERE f.id IN (' . $ids->sql . ') ORDER BY f.file_path, f.id LIMIT ' . max(1, $limit),
            $ids->bindings,
        );
    }

    /**
     * Builds the common filter and selection predicate for counts and ids.
     *
     * The selected files and folders are each bound as one JSON list that SQLite reads with
     * `json_each()`, so the statement's text and the depth of its expression stay the same
     * whatever the selection holds. A select all holds hundreds of thousands of ids, which
     * inlined made a statement of several megabytes and, with the copy, the sort, and the
     * de-duplication of the list before it, ran a page out of memory. Each selected folder was
     * a condition joined by "or", and past about 1,000 folders, as Delete reads for 20,000
     * files, SQLite refused the statement for its depth. A folder still seeks
     * `idx_media_files_path_range` for its files, as its own condition did.
     *
     * The selected files and the files of the selected folders form one list of candidates,
     * which leads the statement, so it seeks each by id. An Also Show membership compiled inline asks which
     * folders or titles hold a match, and it asks only about the candidates' own folders and
     * titles, because over the whole library it read every file the filter matches each time:
     * 1.8 to 2 seconds for one selected file on a library of more than 500,000 files.
     *
     * @param int[] $fileIds
     * @param string[] $folderPaths
     */
    private function buildSelectionQuery(MediaQueryState $state, array $fileIds, array $folderPaths, string $projection): BuiltQuery
    {
        $alloc = new SqlPlaceholderAllocator();
        $dependencies = MediaTableJoins::resolveDependencies($state, [], true);
        $joinSql = MediaTableJoins::buildJoinSql($dependencies);

        $candidates = $this->selectionCandidates($fileIds, $folderPaths, $alloc);
        if ($candidates === null) {
            return new BuiltQuery($projection === 'COUNT(DISTINCT mf.id) AS cnt' ? 'SELECT 0 AS cnt' : 'SELECT id FROM media_files WHERE 0');
        }

        $membership = $state->filterMembership;
        $match = $state->membershipMatchState;
        $whereState = $state;
        if ($membership !== null && $match !== null && $membership->groupsTable === null) {
            $whereState = clone $state;
            $whereState->filterMembership = null;
            $whereState->membershipMatchState = null;
        }
        $conditions = [$this->whereBuilder->buildWhere($whereState, $dependencies, $alloc)];
        if ($whereState !== $state && $membership !== null && $match !== null) {
            $conditions[] = SqlFragment::raw(' AND ');
            $conditions[] = $this->whereBuilder->membershipCondition($membership, $match, $alloc, scope: $candidates);
        }
        $where = SqlFragment::merge('', ...$conditions);

        // The candidates lead and each is sought by its id, because NOT INDEXED leaves SQLite no
        // index of media_files to walk instead, as it chose for the membership of Whole title.
        return new BuiltQuery(
            'SELECT ' . $projection . '
                FROM (' . $candidates->sql . ') candidate CROSS JOIN media_files mf NOT INDEXED ON mf.id = candidate.id
                ' . $joinSql
            . $where->sql,
            array_merge($candidates->bindings, $where->bindings),
        );
    }

    /**
     * The ids of the selected files and of every file under the selected folders, as one
     * subquery, or null when the selection names none. A folder holds the files under its path
     * and a file at its path, as MediaTableWhereBuilder::buildPathPrefixCondition() reads
     * 'path_or_descendants'.
     *
     * @param int[] $fileIds
     * @param string[] $folderPaths
     */
    private function selectionCandidates(array $fileIds, array $folderPaths, SqlPlaceholderAllocator $alloc): ?SqlFragment
    {
        /** @var list<SqlFragment> $parts */
        $parts = [];

        $idList = self::idListJson($fileIds);
        if ($idList !== null) {
            $idsName = $alloc->next();
            $parts[] = new SqlFragment('SELECT value AS id FROM json_each(' . $idsName . ')', [$idsName => [$idList, SQLITE3_TEXT]]);
        }

        $folders = [];
        foreach ($folderPaths as $folderPath) {
            $path = trim((string) $folderPath);
            if ($path !== '') {
                [$low, $high] = PathNormalizer::prefixRange($path);
                $folders[] = [$low, $high, $path];
            }
        }
        if ($folders !== []) {
            $foldersName = $alloc->next();
            $parts[] = new SqlFragment(
                'SELECT sel.id FROM json_each(' . $foldersName . ') folder CROSS JOIN media_files sel'
                . " WHERE sel.file_path >= json_extract(folder.value, '$[0]') AND sel.file_path < json_extract(folder.value, '$[1]')"
                . ' UNION ALL SELECT sel.id FROM json_each(' . $foldersName . ') folder CROSS JOIN media_files sel'
                . " WHERE sel.file_path = json_extract(folder.value, '$[2]')",
                [$foldersName => [Json::encodeValue($folders) ?? '[]', SQLITE3_TEXT]],
            );
        }

        return $parts === [] ? null : SqlFragment::merge(' UNION ALL ', ...$parts);
    }

    /**
     * The positive ids of a selection as a JSON list for `json_each()`, or null when it holds
     * none. It walks the list once and neither sorts it nor takes out its repeats, which `IN`
     * reads once, because a select all holds hundreds of thousands of ids.
     *
     * @param int[] $fileIds
     */
    private static function idListJson(array $fileIds): ?string
    {
        $parts = [];
        foreach ($fileIds as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $parts[] = $id;
            }
        }

        return $parts === [] ? null : '[' . implode(',', $parts) . ']';
    }

    /**
     * One row per folder and title holding a file `$match` matches, with the number of matches
     * in it. {@see AdditionalFilesMaterializer} reads it into its TEMP table in one pass, which
     * serves the membership, the folder totals and the match total.
     */
    public function buildFilterMatchSetQuery(MediaQueryState $match): BuiltQuery
    {
        $alloc = new SqlPlaceholderAllocator();
        $dependencies = MediaTableJoins::resolveDependencies($match, [], true);
        $where = $this->whereBuilder->buildWhere($match, $dependencies, $alloc, everyFile: true);
        $scopeIndex = MediaTableIndexHints::scopeSeekIndex($match, $where->sql);

        return new BuiltQuery(
            'SELECT mf.directory AS directory, mi_fs.media_title_id AS media_title_id, COUNT(1) AS match_count
                FROM media_files mf' . ($scopeIndex !== null ? ' INDEXED BY ' . $scopeIndex : '') . '
                LEFT JOIN media_items mi_fs ON mi_fs.id = mf.media_item_id
                ' . MediaTableJoins::buildJoinSql($dependencies) . $where->sql
            . ' GROUP BY mf.directory, mi_fs.media_title_id',
            $where->bindings,
        );
    }

    /**
     * The titles holding a file the request matches, with the number of matches in each, and one
     * row with a null id for the matching files of no title. {@see TitleSetMaterializer} reads it
     * into its TEMP table in one pass.
     */
    public function buildTitleMatchSetQuery(MediaQueryState $state): BuiltQuery
    {
        $alloc = new SqlPlaceholderAllocator();
        $dependencies = MediaTableJoins::resolveDependencies($state, [], true);
        $where = $this->whereBuilder->buildWhere($state, $dependencies, $alloc, everyFile: true);
        $scopeIndex = MediaTableIndexHints::scopeSeekIndex($state, $where->sql);

        return new BuiltQuery(
            'SELECT mi_ts.media_title_id AS id, COUNT(1) AS matches
                FROM media_files mf' . ($scopeIndex !== null ? ' INDEXED BY ' . $scopeIndex : '') . '
                LEFT JOIN media_items mi_ts ON mi_ts.id = mf.media_item_id
                ' . MediaTableJoins::buildJoinSql($dependencies) . $where->sql
            . ' GROUP BY mi_ts.media_title_id',
            $where->bindings,
        );
    }

    /**
     * Every file {@see buildTitleMatchSetQuery()} counts, one row each with its id as `file_id` and
     * its title's id as `directory`, or an empty text for a file of no title, so
     * {@see KeptFolderViews} keeps a Posters view's matches as it keeps a Folder view's folders,
     * each title a folder of its files.
     *
     * With `$changedOnly` the rows are those of the files whose ids {@see KeptFolderViews} put in
     * the TEMP table it names, sought by their ids, and each rule tests the row of each file, as
     * {@see FolderGroupQueryBuilder::buildMembershipQuery()} does.
     */
    public function buildTitleMembershipQuery(MediaQueryState $state, bool $changedOnly = false): BuiltQuery
    {
        $alloc = new SqlPlaceholderAllocator();
        $dependencies = MediaTableJoins::resolveDependencies($state, [], true);
        $where = $this->whereBuilder->buildWhere($state, $dependencies, $alloc, everyFile: !$changedOnly, knownFiles: $changedOnly);
        $scopeIndex = $changedOnly ? null : MediaTableIndexHints::scopeSeekIndex($state, $where->sql);
        $changed = $changedOnly ? ' AND mf.id IN (SELECT id FROM temp.' . KeptFolderViews::CHANGED_TABLE . ')' : '';

        return new BuiltQuery(
            "SELECT /* plan-audit-allow */ mf.id AS file_id, COALESCE(mi_ts.media_title_id, '') AS directory
                FROM media_files mf" . ($scopeIndex !== null ? ' INDEXED BY ' . $scopeIndex : '') . '
                LEFT JOIN media_items mi_ts ON mi_ts.id = mf.media_item_id
                ' . MediaTableJoins::buildJoinSql($dependencies) . $where->sql . $changed,
            $where->bindings,
        );
    }

    /**
     * The files Folder view lists under the request's filter, each with its folder `d`, its item,
     * extension, and size, and the projection of the columns whose value is read from one.
     *
     * @param list<string> $columnKeys
     * @param array{int, int}|null $range the file ids after the first and up to the second, or every one
     * @param non-empty-list<string>|null $folders the folders to read, or every one
     */
    public function buildFolderFilesQuery(MediaQueryState $state, array $columnKeys, ?array $range = null, ?array $folders = null): BuiltQuery
    {
        $alloc = new SqlPlaceholderAllocator();
        $projected = array_values(array_filter($columnKeys, FolderColumnValues::readsProjection(...)));
        $dependencies = MediaTableJoins::resolveDependencies($state, $projected, false);
        $where = $this->whereBuilder->buildWhere($state, $dependencies, $alloc, everyFile: $range === null && $folders === null, knownFiles: $folders !== null);
        $narrowed = $range === null ? '' : " AND mf.id > {$range[0]} AND mf.id <= {$range[1]}";
        $bindings = $where->bindings;
        if ($folders !== null) {
            $in = SqlFragment::placeholders($folders, $alloc, SQLITE3_TEXT);
            $narrowed .= ' AND mf.directory IN (' . $in->sql . ')';
            $bindings = array_merge($bindings, $in->bindings);
        }
        $scopeIndex = $narrowed === '' ? MediaTableIndexHints::scopeSeekIndex($state, $where->sql) : null;
        // The query reads the size only for a total size, because the change count of media_files
        // leaves the size out, so a set whose query names it is kept only on the older marks.
        $sized = array_filter($columnKeys, static fn(string $key): bool => TitleColumnValues::totalOf($key) === 'size') !== [];

        return new BuiltQuery(
            'SELECT mf.id AS id, mf.directory AS d, mf.media_item_id AS item, mf.file_extension AS file_extension' . ($sized ? ', mf.file_size AS size' : '')
            . implode('', array_map(static fn(string $key): string => ', ' . TitleColumnValues::fileSelectSql($key), $projected))
            . ' FROM media_files mf' . ($scopeIndex !== null ? ' INDEXED BY ' . $scopeIndex : '') . ' '
            . MediaTableJoins::buildJoinSql($dependencies) . $where->sql . $narrowed,
            $bindings,
        );
    }

    /**
     * The ids among `$ids` that `$match` matches, which marks a page's matches. The id list is
     * a page or one row, so the filter runs on that many files and not on the library.
     *
     * @param list<int> $ids
     */
    public function buildFilterMatchMarkQuery(MediaQueryState $match, array $ids): BuiltQuery
    {
        $alloc = new SqlPlaceholderAllocator();
        $dependencies = MediaTableJoins::resolveDependencies($match, [], true);
        $where = $this->whereBuilder->buildWhere($match, $dependencies, $alloc);
        // Ids are integers, inlined as the selection query inlines its own.
        $safeIds = array_values(array_unique(array_map('intval', $ids)));

        return new BuiltQuery(
            'SELECT mf.id
                FROM media_files mf
                ' . MediaTableJoins::buildJoinSql($dependencies) . $where->sql
            . ' AND mf.id IN (' . ($safeIds === [] ? 'NULL' : implode(',', $safeIds)) . ')',
            $where->bindings,
        );
    }

    /**
     * Build a single-row SELECT for a specific media_file_id. Used by the live
     * row-update endpoint that re-renders one <tr> when a Mercure file.updated
     * event arrives. Uses the same JOIN/SELECT shape as the tree file query so
     * the cell renderer sees identical column data.
     *
     * @param string[] $visibleColumnKeys
     */
    public function buildSingleRowQuery(
        int $mediaFileId,
        array $visibleColumnKeys = [],
        ?int $taskResultJobId = null,
        bool $listsRemovedFiles = false,
    ): BuiltQuery {
        $alloc = new SqlPlaceholderAllocator();
        $selectColumnKeys = MediaColumnReferenceCatalog::sanitizeColumnKeys($visibleColumnKeys);
        $dependencies = MediaTableJoins::resolveTreeDependencies($selectColumnKeys);
        // One row fetched by primary key is the most bounded page possible, and this query
        // carries no filter or sort that could need a global rollup.
        $idName = $alloc->next();
        $rollups = CalculatedFieldCatalog::pageJoins(Cast::toStringList($dependencies['calc_derived']), "SELECT id FROM media_files WHERE id = {$idName}");
        $dependencies['calc_derived'] = [];

        // Multi-track columns are excluded here too, onto the same batch-fetch path as
        // the main table query (see baseSelectSql()) so there's a single code path producing
        // col_{group}_{column} values, rather than two.
        $otherKeys = MediaColumnReferenceCatalog::partitionMultiTrackKeys($selectColumnKeys)['other'];
        $catalogSelectExpressions = MediaColumnReferenceCatalog::sqlSelectExpressionsForKeys($otherKeys);
        $catalogSelect = $catalogSelectExpressions === []
            ? ''
            : ",\n                    " . implode(",\n                    ", $catalogSelectExpressions);

        $mediaTypeSelect = $dependencies['needs_media_items']
            ? ",\n                    CASE WHEN mei_primary.media_entry_id IS NOT NULL THEN 'episode' WHEN mi.id IS NOT NULL THEN 'unknown' ELSE 'other' END AS media_type"
            : ",\n                    'other' AS media_type";

        $titleSelect = $dependencies['needs_titles']
            ? "COALESCE(mt.title, '')"
            : "''";

        $mediaTitleIdSelect = $dependencies['needs_media_items']
            ? 'COALESCE(mi.media_title_id, 0)'
            : 'COALESCE((SELECT mi2.media_title_id FROM media_items mi2 WHERE mi2.id = mf.media_item_id LIMIT 1), 0)';

        $bindings = [$idName => [$mediaFileId, SQLITE3_INTEGER]];
        // A run that lists its removed files refreshes a removed row too, so the run's list
        // stands in for the live condition.
        $listsRemovedFiles = $listsRemovedFiles && $taskResultJobId !== null;
        $taskResultCondition = $listsRemovedFiles ? '' : ' AND mf.deleted_at IS NULL';
        if ($taskResultJobId !== null) {
            $condition = $listsRemovedFiles
                ? $this->whereBuilder->settledFilesCondition($taskResultJobId, $alloc, true)
                : $this->whereBuilder->taskResultCondition($taskResultJobId, $alloc, true);
            $bindings = array_merge($bindings, $condition->bindings);
            $taskResultCondition .= ' AND ' . $condition->sql;
        }

        return new BuiltQuery(
            self::withSql($rollups) . "SELECT
                    mf.id,
                    mf.filename,
                    mf.file_path,
                    mf.file_extension,
                    mf.file_size,
                    mf.file_mtime,
                    mf.created_at,
                    mf.library_id,
                    {$mediaTitleIdSelect} AS media_title_id,
                    {$titleSelect} AS title,
                    mf.directory AS basepath,
                    '' AS group_label{$mediaTypeSelect}{$catalogSelect}
                FROM media_files mf
                " . MediaTableJoins::buildJoinSql($dependencies) . ' ' . implode(' ', $rollups['joins']) . "
                WHERE mf.id = {$idName}{$taskResultCondition}
                LIMIT 1",
            $bindings,
        );
    }

    /**
     * Builds the bounded catalog projection used by filename-template contexts.
     *
     * @param list<int> $mediaFileIds
     * @param string[] $columnKeys
     */
    public function buildTemplateFieldValuesQuery(array $mediaFileIds, array $columnKeys): BuiltQuery
    {
        $alloc = new SqlPlaceholderAllocator();
        $keys = MediaColumnReferenceCatalog::sanitizeColumnKeys($columnKeys);
        $dependencies = MediaTableJoins::resolveTreeDependencies($keys);
        $expressions = MediaColumnReferenceCatalog::sqlSelectExpressionsForKeys($keys);
        $idPlaceholders = [];
        $bindings = [];
        foreach (array_values(array_unique($mediaFileIds)) as $mediaFileId) {
            $name = $alloc->next();
            $idPlaceholders[] = $name;
            $bindings[$name] = [$mediaFileId, SQLITE3_INTEGER];
        }
        if ($idPlaceholders === []) {
            return new BuiltQuery('SELECT mf.id AS media_file_id FROM media_files mf WHERE 0 = 1');
        }

        $projection = $expressions === []
            ? ''
            : ",\n                    " . implode(",\n                    ", $expressions);
        $ids = implode(', ', $idPlaceholders);
        $rollups = CalculatedFieldCatalog::pageJoins(Cast::toStringList($dependencies['calc_derived']), 'SELECT id FROM media_files WHERE id IN (' . $ids . ')');
        $dependencies['calc_derived'] = [];

        return new BuiltQuery(
            self::withSql($rollups) . "SELECT mf.id AS media_file_id{$projection}
                FROM media_files mf"
            . MediaTableJoins::buildJoinSql($dependencies) . ' ' . implode(' ', $rollups['joins'])
            . "\n                WHERE mf.id IN (" . $ids . ')',
            $bindings,
        );
    }

    /**
     * The WITH clause of a page's rollups, or '' for a page with none.
     *
     * @param array{with: list<string>, joins: list<string>} $rollups
     */
    private static function withSql(array $rollups): string
    {
        return $rollups['with'] === [] ? '' : 'WITH ' . implode(', ', $rollups['with']) . ' ';
    }

    /**
     * @param string[] $visibleColumnKeys
     * @param array<string, mixed> $dependencies
     * @param array{with: list<string>, joins: list<string>} $rollups
     */
    private function baseSelectSql(MediaQueryState $state, array $visibleColumnKeys, array $dependencies, bool $applyIndexHint = true, string $whereSql = '', array $rollups = ['with' => [], 'joins' => []], bool $byRowid = false): string
    {
        $rootLabelSelect = MediaTableOrdering::resolveGroupLabelExpression($state);

        // Multi-track video, audio and text columns are excluded from the main SELECT. They used
        // to run as one correlated subquery per column per row here, which for a page with e.g.
        // 15 visible multi-track columns meant 15 separate re-scans of the same handful of track
        // rows per file. MediaRowEnricher::resolveMultiTrackColumns() batch-fetches them in
        // one query per group per page instead, after this query already returned its rows.
        $otherKeys = MediaColumnReferenceCatalog::partitionMultiTrackKeys($visibleColumnKeys)['other'];
        $catalogSelectExpressions = MediaColumnReferenceCatalog::sqlSelectExpressionsForKeys($otherKeys);
        $catalogSelect = $catalogSelectExpressions === []
            ? ''
            : ",\n                    " . implode(",\n                    ", $catalogSelectExpressions);

        $mediaTypeSelect = $dependencies['needs_media_items']
            ? ",\n                    CASE WHEN mei_primary.media_entry_id IS NOT NULL THEN 'episode' WHEN mi.id IS NOT NULL THEN 'unknown' ELSE 'other' END AS media_type"
            : '';

        $mediaTitleIdSelect = $dependencies['needs_media_items']
            ? 'COALESCE(mi.media_title_id, 0)'
            : 'COALESCE((SELECT mi2.media_title_id FROM media_items mi2 WHERE mi2.id = mf.media_item_id LIMIT 1), 0)';

        // A query for named ids reaches each file by its rowid, which NOT INDEXED leaves open, so
        // no sort index can tempt the planner into walking every file for the order of a page.
        $indexHint = $byRowid ? ' NOT INDEXED' : ($applyIndexHint ? MediaTableIndexHints::buildIndexHint($state, $whereSql) : '');

        return "SELECT
                    mf.id,
                    mf.filename,
                    mf.file_path,
                    mf.file_extension,
                    mf.file_size,
                    mf.file_mtime,
                    mf.created_at,
                    {$mediaTitleIdSelect} AS media_title_id,
                    COALESCE(NULLIF(mf.directory, ''), '-') AS basepath,
                    {$rootLabelSelect} AS group_label{$mediaTypeSelect}{$catalogSelect}
                FROM media_files mf{$indexHint}
                " . MediaTableJoins::buildJoinSql($dependencies) . ' ' . implode(' ', $rollups['joins']);
    }

    private function canUseIdSubqueryPagination(MediaQueryState $state): bool
    {
        return in_array(MediaTableOrdering::indexedSortKey($state->sort), [
            'created_at',
            'filename',
            'size',
            'duration',
            'title',
            'file.file_path',
            'file.file_extension',
            'file.created_at',
            'file.file_mtime',
        ], true);
    }

    /**
     * Projection-only derived values can aggregate against the preselected flat page
     * instead of materializing a whole-library rollup. Calculated filters still need the
     * global table. Folder slices have their own bounded projection path because they do
     * not use the flat view's ID subquery.
     */
    private function canUsePagedCalculatedProjection(MediaQueryState $state): bool
    {
        if ($state->view !== 'flat'
            || $state->perPage === null
            || !$this->canUseIdSubqueryPagination($state)
        ) {
            return false;
        }

        if ($this->calculatedFilterRequiresDerivedRollup($state)) {
            return false;
        }

        return true;
    }

    /**
     * Folder pagination selects a small local window from each visible directory, so a slice
     * rolls up what those few files hold instead of grouping the whole library before any
     * slice can run.
     *
     * The sort key is not consulted. {@see canUseIdSubqueryPagination()} names the sorts the
     * flat view can order without a projected value. A slice is bounded to one directory by
     * `mf.directory = ?` however it is ordered, and {@see buildFolderSliceQuery()} orders it
     * before it rolls anything up, or rolls up the directory when the sort reads a rollup.
     * Consulting the sort costs a library-wide rollup in every one of a page's 17 slices,
     * about 0.16 to 0.46 s each on a library of 137,000 files.
     *
     * A calculated filter is a genuine exception. It is evaluated over rows the page has
     * not selected, so it keeps the global rollup.
     */
    private function canUseFolderSliceCalculatedProjection(MediaQueryState $state): bool
    {
        if ($state->view !== 'folder' || $state->perPage === null) {
            return false;
        }

        if ($this->calculatedFilterRequiresDerivedRollup($state)) {
            return false;
        }

        return true;
    }

    /** A calculated filter backed by a grouped relation still needs its global rollup. */
    private function calculatedFilterRequiresDerivedRollup(MediaQueryState $state): bool
    {
        return CalculatedFieldCatalog::resolveRequirements(
            MediaTableJoins::extractCalculatedFieldKeys($state, [], true),
        )['derived'] !== [];
    }

    /** @param array<string, mixed> $dependencies */
    private function buildPagedIdSubquery(MediaQueryState $state, array $dependencies, SqlPlaceholderAllocator $alloc): SqlFragment
    {
        $filter = $this->inlineDeepPageFilter($state, $alloc);
        if ($filter === null) {
            $where = $this->whereBuilder->buildWhere($state, $dependencies, $alloc);
        } else {
            $scope = clone $state;
            $scope->filterRules = [];
            $dependencies = MediaTableJoins::resolveDependencies($scope, [], true);
            $where = $this->whereBuilder->buildWhere($scope, $dependencies, $alloc);
            $where = new SqlFragment($where->sql . ' AND ' . $filter->sql, array_merge($where->bindings, $filter->bindings));
        }

        return new SqlFragment(
            'SELECT mf.id
                FROM media_files mf' . MediaTableIndexHints::buildIndexHint($state, $where->sql)
            . MediaTableJoins::buildJoinSql($dependencies)
            . $where->sql
            . MediaTableOrdering::buildOrderByForIdSubquery($state)
            . ' LIMIT ' . $state->perPage . ' OFFSET ' . $state->offset(),
            $where->bindings,
        );
    }

    /** Reads a broad general-track rule once on the latter half of a deep filename page. */
    private function inlineDeepPageFilter(MediaQueryState $state, SqlPlaceholderAllocator $alloc): ?SqlFragment
    {
        if ($state->view !== 'flat' || $state->sort !== 'filename' || $state->naturalSort
            || $state->q !== '' || $state->path !== '' || $state->type !== 'all'
            || $state->directChildrenOnly || $state->titleExtentPath !== null
            || $state->scopeLibraryIds() !== [] || $state->taskResultJobId !== null
            || $state->filterMembership !== null || $state->materializedFilterSets !== []
            || count($state->filterRules) !== 1 || $state->knownTotalRows === null
            || $state->offset() < $this->flatFilterMinOffsetRows
            || $state->offset() + ($state->perPage ?? 0) <= intdiv($state->knownTotalRows, 2)
        ) {
            return null;
        }
        $rule = array_values($state->filterRules)[0];
        if (($rule['source'] ?? '') !== 'general') {
            return null;
        }
        $source = FilterSetSourceBuilder::filterSetSourceForRule('flat-page', $rule, $state->useMaterializedCalcRollups, $alloc, leaveOutWaiting: true);
        if ($source === null || $source->negated || $source->keyColumn !== 'id') {
            return null;
        }

        return new SqlFragment('mf.id IN (' . $source->keySelectSql . ')', $source->bindings);
    }

    /**
     * Every global derived-rollup key this request references across all of its queries,
     * meaning the filter rules, the projected columns and the sort key. It is the set
     * {@see \App\Web\Query\CalculatedRollupMaterializer} materializes into TEMP tables
     * before the request's count/structure/slice/data queries run, so it must be a
     * superset of what any individual query resolves for itself. Bounded, projection-only
     * pages return an empty set because they group the page's own rows instead.
     *
     * @param string[] $visibleColumnKeys
     * @return list<string>
     */
    public function requiredCalculatedRollups(MediaQueryState $state, array $visibleColumnKeys): array
    {
        if ($this->canUsePagedCalculatedProjection($state)
            || $this->canUseFolderSliceCalculatedProjection($state)
        ) {
            return [];
        }

        // A page whose ids are known before its columns are read groups its own rows. A sort
        // by a rollup reads the whole library's to choose that page.
        $sortKeys = MediaTableOrdering::expandVisibleColumnKeysForSort([], $state);
        if (!$this->calculatedFilterRequiresDerivedRollup($state)
            && ($state->onlyFileIds !== null
                || (CalculatedFieldCatalog::resolveRequirements($sortKeys)['derived'] === [] && FlatSortPlanBuilder::buildFlatSortPlan($state) !== null))
        ) {
            return [];
        }

        $selectColumnKeys = MediaTableOrdering::expandVisibleColumnKeysForSort($visibleColumnKeys, $state);
        $calcKeys = MediaTableJoins::extractCalculatedFieldKeys($state, $selectColumnKeys, false);

        return CalculatedFieldCatalog::resolveRequirements($calcKeys)['derived'];
    }
}
