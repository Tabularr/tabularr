<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Config\SettingsRegistry;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\MediaTable\Presets\AdditionalFiles;
use App\Tasks\Execution\History\JobFileState;
use App\Web\Models\MediaQueryState;

/**
 * Builds the WHERE clause of a media-table statement from its request: the search, the path
 * and library scopes, the media type, the task-result collection and the filter rules.
 */
final class MediaTableWhereBuilder
{
    /** The name {@see ruleSeekCounts()} binds the number of files a count stops at to. */
    public const string SEEK_COUNT_LIMIT = ':seek_count_limit';

    private readonly FilterConditionBuilder $filterConditionBuilder;

    public function __construct(?FilterConditionBuilder $filterConditionBuilder = null)
    {
        $this->filterConditionBuilder = $filterConditionBuilder ?? new FilterConditionBuilder();
    }

    /** @param array<string, mixed> $dependencies
     * @param bool $skipFilterRules ID-subquery outer query only: every rule was fully
     *        enforced by the inner id list.
     * @param string|null $sliceFolderParam Folder slice only: the placeholder of the one
     *        folder the statement reads, see {@see self::membershipCondition()}.
     * @param bool $everyFile Whether the statement reads every file its conditions leave, as a
     *        count does, rather than stopping at a page's last row.
     * @param bool $knownFiles Whether the statement reads only the files of a few named folders,
     *        as a folder slice does, so a rule tests each of them, see {@see BoundedPage}.
     */
    public function buildWhere(MediaQueryState $state, array $dependencies, SqlPlaceholderAllocator $alloc, bool $skipFilterRules = false, ?string $sliceFolderParam = null, bool $everyFile = false, bool $knownFiles = false): SqlFragment
    {
        // A run that lists its removed files reads them from its own list, so the live
        // condition gives way to the run's.
        /** @var list<SqlFragment> $conditions */
        $conditions = $state->listsRemovedFiles() ? [] : [SqlFragment::raw('mf.deleted_at IS NULL')];

        $search = null;
        if ($state->q !== '') {
            if (!$dependencies['needs_titles']) {
                return SqlFragment::raw(' WHERE 1 = 0');
            }

            $parsed = (new SearchQueryParser())->parse($state->q);
            $search = MediaTableSearchCondition::buildParsedSearchCondition(
                $parsed,
                $state->q,
                ['mf.filename'],
                'mf.filename',
                $alloc,
            );
            $conditions[] = $search;
            // The files the search may find, read from indexes, so the statement reads those files
            // rather than every file and tests each with the search above. A count reads every file
            // the search finds, so it always starts from them. A page stops at its last row, so it
            // starts from them only when the search finds few files: walking the table's order
            // finds a page of a word most names hold, such as x265, in 65 ms, where reading its
            // more than 500,000 files and ordering them took 1.1 s. A folder slice reads one folder's files
            // through the folder's index, which the set would only slow, because each slice builds
            // the set again.
            if ($sliceFolderParam === null && !$knownFiles && ($everyFile || $state->searchFindsFewFiles)) {
                array_push($conditions, ...MediaTableSearchCandidates::of($parsed, $state->q, $alloc));
            }
        }

        if ($state->path !== '') {
            // >= range on an indexed TEXT column lets SQLite use a binary-tree
            // SEEK (~0.1ms) instead of a full index SCAN (~80ms on a large library).
            // LIKE and GLOB cannot be converted to a seek by the planner.
            $rawPath = $state->path;

            if ($state->directChildrenOnly) {
                // Fast path: exact match on the directory column, covered by
                // idx_media_files_sort_group_file_extension. SQLite performs an O(log n + k) B-tree seek to the
                // folder boundary and reads only the k files in that folder, with no
                // instr() scan.
                $dirName = $alloc->next();
                $conditions[] = new SqlFragment("mf.directory = {$dirName}", [$dirName => [rtrim($rawPath, '/'), SQLITE3_TEXT]]);
            } elseif (str_ends_with($rawPath, '/')) {
                $conditions[] = $this->buildPathPrefixCondition($rawPath, 'descendants', $alloc);
            } else {
                $conditions[] = $this->buildPathPrefixCondition($rawPath, 'path_or_descendants', $alloc);
            }
        }

        if ($state->directories !== null) {
            // One bound list, however many folders an Expand All opened.
            $directoriesName = $alloc->next();
            $conditions[] = new SqlFragment(
                "mf.directory IN (SELECT value FROM json_each({$directoriesName}))",
                [$directoriesName => [Json::encodeValue($state->directories) ?? '[]', SQLITE3_TEXT]],
            );
        }

        if ($state->type !== 'all') {
            if ($state->type === 'movie') {
                $conditions[] = SqlFragment::raw("(mei_primary.media_entry_id IS NULL AND mi.id IS NOT NULL)");
            } elseif ($state->type === 'episode') {
                $conditions[] = SqlFragment::raw("mei_primary.media_entry_id IS NOT NULL");
            } elseif ($state->type === 'other') {
                $conditions[] = SqlFragment::raw("mi.id IS NULL");
            }
        }

        $libraryScope = self::libraryScopeCondition($state);
        if ($libraryScope !== null) {
            $conditions[] = SqlFragment::raw($libraryScope);
        }

        if ($state->taskResultJobId !== null) {
            $conditions[] = $state->listsRemovedFiles()
                ? $this->settledFilesCondition($state->taskResultJobId, $alloc, $sliceFolderParam !== null)
                : $this->taskResultCondition($state->taskResultJobId, $alloc, $sliceFolderParam !== null);
        }

        if ($state->titleExtentPath !== null) {
            $conditions[] = $this->titleExtentCondition($state->titleExtentPath, $alloc);
        }

        // Apply filter preset rules.
        $filterRules = $skipFilterRules ? [] : $state->filterRules;
        $wholeLibrary = $everyFile && $state->q === '' && $state->path === '' && $state->type === 'all' && $state->activeLibraryIds === []
            && $state->workFolderId === null && $state->taskResultJobId === null && $state->titleExtentPath === null
            && $state->filterMembership === null;
        // A folder slice reads the files of one folder, and the values of a page's folders the
        // files of those folders, which is a page of known files, so a rule tests each of them
        // rather than listing every file it matches. A page runs one slice for each folder it
        // shows, and the list was built again for each: 125 ms a folder for a title's kind on a
        // large library, against 0.2 ms for the folder's own rows.
        $page = $sliceFolderParam === null && !$knownFiles ? null : new BoundedPage();
        $filterConds = $this->filterConditionBuilder->buildFilterConditions($filterRules, $alloc, $state->materializedFilterSets, $state->taskResultColumns, $page, new FilterReach($wholeLibrary, $search));
        $conditions = array_merge($conditions, $filterConds);

        // A page whose rules are all joined by "or" keeps the files one seek per rule finds. A
        // count reads every file the filter matches, so it gains nothing from them.
        $ruleSeeks = $filterRules === [] || $everyFile ? null : $this->ruleSeeksCondition($state, $alloc);
        if ($ruleSeeks !== null) {
            $conditions[] = $ruleSeeks;
        }

        if ($state->filterMembership !== null && $state->membershipMatchState !== null) {
            $conditions[] = $this->membershipCondition($state->filterMembership, $state->membershipMatchState, $alloc, $sliceFolderParam);
        }

        $merged = SqlFragment::merge(' AND ', ...$conditions);
        return new SqlFragment(' WHERE ' . $merged->sql, $merged->bindings);
    }

    /**
     * The files that one seek per rule of a flat page's "or" filter finds, as
     * {@see MediaTableIndexHints::orRuleSeeks()} decides, or null when the page reads otherwise.
     *
     * Each seek reads the live files its rule matches through the index that leads on the rule's
     * column, and the page keeps the files any seek found. The whole filter is still tested on
     * each of them, so the page lists the files and the order it would list without the seeks,
     * and only the files it reads change. A rule that compiles to something its index cannot
     * seek, as a rule a filter set replaced, leaves the page as it was.
     */
    public function ruleSeeksCondition(MediaQueryState $state, SqlPlaceholderAllocator $alloc): ?SqlFragment
    {
        $seeks = MediaTableIndexHints::orRuleSeeks($state);
        if ($seeks === null) {
            return null;
        }

        $selects = [];
        foreach ($seeks as [$rule, $index]) {
            unset($rule['connector']);
            $compiled = $this->filterConditionBuilder->buildFilterConditions([$rule], $alloc, $state->materializedFilterSets, $state->taskResultColumns);
            $condition = SqlFragment::merge(' AND ', ...$compiled);
            if ($compiled === [] || !MediaTableIndexHints::seeksTheRule($index, $condition->sql)) {
                return null;
            }
            $selects[] = new SqlFragment(
                'SELECT mf.id FROM media_files mf INDEXED BY ' . $index . ' WHERE mf.deleted_at IS NULL AND ' . $condition->sql,
                $condition->bindings,
            );
        }
        // The first seek begins the list, so the condition begins with RULE_SEEKS_MARKER.
        $union = SqlFragment::merge(' UNION ALL ', ...$selects);

        return new SqlFragment('mf.id IN (' . $union->sql . ')', $union->bindings);
    }

    /**
     * One statement per index that seeks rules of a flat page's filter of several rules, each
     * counting the live files that index's rules match, for the page to read the index that
     * finds the fewest, as {@see MediaTableIndexHints::filterSeekIndex()} explains.
     *
     * A count stops at the number bound to {@see self::SEEK_COUNT_LIMIT}, which is one file past
     * {@see SettingsRegistry::FILTER_INDEX_SEEK_MAX_ROWS} unless the caller binds a smaller one,
     * as {@see MediaTableIndexHints::narrowestIndexByCounting()} does, so a count reads no more of
     * an index than a seek of it may. A filter of one rule needs none, because the page's count
     * is its rule's.
     *
     * @return array<string, SqlFragment>
     */
    public function ruleSeekCounts(MediaQueryState $state): array
    {
        if (count($state->filterRules) < 2) {
            return [];
        }

        $counts = [];
        foreach (MediaTableIndexHints::seekableRules($state) as $index => $rules) {
            $alloc = new SqlPlaceholderAllocator();
            $rules = array_map(static fn(array $rule): array => ['connector' => 'and'] + $rule, $rules);
            $compiled = $this->filterConditionBuilder->buildFilterConditions($rules, $alloc, $state->materializedFilterSets, $state->taskResultColumns);
            $condition = SqlFragment::merge(' AND ', ...$compiled);
            if ($compiled === [] || !MediaTableIndexHints::seeksTheRule($index, $condition->sql)) {
                continue;
            }
            $counts[$index] = new SqlFragment(
                'SELECT COUNT(*) FROM (SELECT 1 FROM media_files mf INDEXED BY ' . $index
                . ' WHERE mf.deleted_at IS NULL AND ' . $condition->sql
                . ' LIMIT ' . self::SEEK_COUNT_LIMIT . ')',
                [self::SEEK_COUNT_LIMIT => [SettingsRegistry::FILTER_INDEX_SEEK_MAX_ROWS + 1, SQLITE3_INTEGER]] + $condition->bindings,
            );
        }

        return $counts;
    }

    /**
     * Restricts `mf` to the job's result-bearing files: those the task matched and those
     * carrying recorded values, a group aggregate or per-file values. A row or folder slice
     * seeks each file through the partial job/media index rather than listing every input.
     */
    public function taskResultCondition(int $jobId, SqlPlaceholderAllocator $alloc, bool $seekFile = false): SqlFragment
    {
        $jobName = $alloc->next();
        $predicate = "job_id = {$jobName} AND media_file_id > 0
            AND (matched = 1 OR data_group_id IS NOT NULL OR data_json IS NOT NULL)";
        $sql = $seekFile
            ? "EXISTS (SELECT 1 FROM \"runtime\".\"job_files\" WHERE {$predicate} AND media_file_id = mf.id)"
            : "mf.id IN (SELECT media_file_id FROM \"runtime\".\"job_files\" WHERE {$predicate})";

        return new SqlFragment($sql, [$jobName => [$jobId, SQLITE3_INTEGER]]);
    }

    /**
     * Restricts `mf` to every file the job finished with no skip or failure, whether or not
     * it is still live, for a run whose results view lists its removed files. A row or folder
     * slice seeks each file through idx_job_listed_files_media.
     */
    public function settledFilesCondition(int $jobId, SqlPlaceholderAllocator $alloc, bool $seekFile = false): SqlFragment
    {
        $jobName = $alloc->next();
        $states = JobFileState::Changed->value . ', ' . JobFileState::Unchanged->value;
        $predicate = "job_id = {$jobName} AND media_file_id > 0 AND state IN ({$states})";
        $sql = $seekFile
            ? "EXISTS (SELECT 1 FROM \"runtime\".\"job_listed_files\" WHERE {$predicate} AND media_file_id = mf.id)"
            : "mf.id IN (SELECT media_file_id FROM \"runtime\".\"job_listed_files\" WHERE {$predicate})";

        return new SqlFragment($sql, [$jobName => [$jobId, SQLITE3_INTEGER]]);
    }

    /**
     * The Also Show mode membership on `mf`: a file in a folder holding a match for Whole
     * folder, and a file of a matched title or in the folder of an untitled match for Whole
     * title. The TEMP form reads {@see AdditionalFilesMaterializer}'s tables, and the inline
     * form compiles `$match`'s filter as a subquery that returns the same rows.
     *
     * `$sliceFolderParam` names the one folder a folder slice reads. The TEMP form's folder
     * tests then seek that folder in the groups table, because SQLite builds the list of an
     * `IN (SELECT ...)` each time the statement runs. A Whole folder slice measured about 2.1 ms
     * reading all 4,400 groups and 0.1 ms seeking its own, on the 138,000-file copy of
     * 2026-10-20, and a page runs one slice per folder it shows.
     *
     * `$scope` is a subquery of file ids, the files a statement reads, as a selection names
     * them. The inline form then asks only about those files' folders and titles, so it seeks
     * them rather than reading every file the filter matches.
     */
    public function membershipCondition(FilterMembership $membership, MediaQueryState $match, SqlPlaceholderAllocator $alloc, ?string $sliceFolderParam = null, ?SqlFragment $scope = null): SqlFragment
    {
        if ($membership->groupsTable !== null) {
            $groups = SqlIdentifier::quote('temp.' . $membership->groupsTable)->quoted;
            $inSlice = $sliceFolderParam === null ? '' : "directory = {$sliceFolderParam}";
            $folders = 'mf.directory IN (SELECT directory FROM ' . $groups . ($inSlice === '' ? '' : ' WHERE ' . $inSlice) . ')';
            if ($membership->mode !== AdditionalFiles::WholeTitle || $membership->itemsTable === null) {
                return SqlFragment::raw($folders);
            }

            $items = 'mf.media_item_id IN (SELECT id FROM ' . SqlIdentifier::quote('temp.' . $membership->itemsTable)->quoted . ')';
            return SqlFragment::raw($membership->hasUntitledMatches
                ? "({$items} OR mf.directory IN (SELECT directory FROM {$groups} WHERE media_title_id IS NULL" . ($inSlice === '' ? '' : ' AND ' . $inSlice) . '))'
                : $items);
        }

        $dependencies = MediaTableJoins::resolveDependencies($match, [], true);
        $joinSql = MediaTableJoins::buildJoinSql($dependencies);
        $matchWhere = $this->buildWhere($match, $dependencies, $alloc);
        $scopeBindings = $scope->bindings ?? [];
        // The scope's folders lead, so each is sought by its directory whatever else the filter
        // or the library holds.
        $folderFiles = $scope === null ? 'media_files mf '
            : '(SELECT DISTINCT scope_f.directory AS directory FROM media_files scope_f WHERE scope_f.id IN (' . $scope->sql . ')) scope_d'
                . ' CROSS JOIN media_files mf ON mf.directory = scope_d.directory ';
        if ($membership->mode !== AdditionalFiles::WholeTitle) {
            return new SqlFragment(
                'mf.directory IN (SELECT mf.directory FROM ' . $folderFiles . $joinSql . $matchWhere->sql . ')',
                array_merge($scopeBindings, $matchWhere->bindings),
            );
        }

        $untitledWhere = $this->buildWhere($match, $dependencies, $alloc);
        $inScopeTitles = $scope === null ? ''
            : ' AND mf.media_item_id IN (SELECT scope_i.id FROM media_items scope_i WHERE scope_i.media_title_id IN ('
                . 'SELECT scope_t.media_title_id FROM media_files scope_f CROSS JOIN media_items scope_t ON scope_t.id = scope_f.media_item_id'
                . ' WHERE scope_f.id IN (' . $scope->sql . ')))';

        return new SqlFragment(
            '(mf.media_item_id IN (SELECT mi_fc.id FROM media_items mi_fc WHERE mi_fc.media_title_id IN ('
            . 'SELECT mi_fm.media_title_id FROM media_files mf CROSS JOIN media_items mi_fm ON mi_fm.id = mf.media_item_id '
            . $joinSql . $matchWhere->sql . $inScopeTitles . '))'
            . ' OR mf.directory IN (SELECT mf.directory FROM ' . $folderFiles . $joinSql . $untitledWhere->sql
            // With a scope the folder is sought, and the unary plus keeps SQLite from seeking
            // every untitled file of the library by its missing item instead.
            . ' AND ' . ($scope === null ? '' : '+') . 'mf.media_item_id IS NULL))',
            array_merge($matchWhere->bindings, $scopeBindings, $untitledWhere->bindings),
        );
    }

    /**
     * The files of every title with a file under `$path`, and the untitled files under it.
     * A tree expansion in Whole title finds its matches here, so a match in a sibling folder of
     * the same title still counts.
     */
    private function titleExtentCondition(string $path, SqlPlaceholderAllocator $alloc): SqlFragment
    {
        $titledUnder = $this->buildPathPrefixCondition($path, 'descendants', $alloc);
        $untitledUnder = $this->buildPathPrefixCondition($path, 'descendants', $alloc);

        return new SqlFragment(
            '(mf.media_item_id IN (SELECT mi_te.id FROM media_items mi_te WHERE mi_te.media_title_id IN ('
            . 'SELECT mi_tp.media_title_id FROM media_files mf CROSS JOIN media_items mi_tp ON mi_tp.id = mf.media_item_id'
            . ' WHERE mf.deleted_at IS NULL AND ' . $titledUnder->sql . '))'
            . ' OR (mf.media_item_id IS NULL AND ' . $untitledUnder->sql . '))',
            array_merge($titledUnder->bindings, $untitledUnder->bindings),
        );
    }

    /**
     * The library scope of a request on `mf`, or null when it has none. A work folder scope
     * shows that work folder, a library scope shows its libraries, and otherwise the hidden
     * work folders' files are left out while a file outside every library stays visible.
     *
     * The hidden files are tested by `mf.id`, which every index carries, so a plan that reads
     * an index alone still does. A test on `mf.library_id` reads each row instead: a filtered
     * page measured about 190 ms against about 14 ms on the 138,000-file copy of 2026-09-30. The ids are
     * integers from the state, inlined as the task-results clause inlines its own.
     */
    public static function libraryScopeCondition(MediaQueryState $state): ?string
    {
        if ($state->workFolderId !== null) {
            return 'mf.library_id = ' . $state->workFolderId;
        }
        if ($state->activeLibraryIds !== []) {
            return 'mf.library_id IN (' . implode(',', array_map('intval', $state->activeLibraryIds)) . ')';
        }
        if ($state->hiddenLibraryIds !== []) {
            return 'mf.id NOT IN (SELECT hidden.id FROM media_files hidden INDEXED BY idx_media_files_library_live'
                . ' WHERE hidden.library_id IN (' . implode(',', $state->hiddenLibraryIds) . ') AND hidden.deleted_at IS NULL)';
        }

        return null;
    }

    /**
     * Builds a path-prefix WHERE condition on a seekable >= range rather than on LIKE or
     * GLOB, each of which forces a full index scan in SQLite.
     *
     * SQLite converts `>= 'prefix'` on an indexed TEXT column to a binary-tree
     * SEEK (sub-millisecond), whereas `LIKE 'prefix%'` and `GLOB 'prefix*'`
     * always SCAN every row in the chosen index (~80ms on a large library).
     *
     * The bounds are {@see PathNormalizer::prefixRange()}'s, so a name that starts with the
     * byte 0xFF is inside, as a Linux file name can.
     *
     * Modes:
     *  - 'descendants'         All files/folders anywhere under the path
     *  - 'path_or_descendants' Same plus an exact match on the path itself (no-trailing-slash input)
     *
     * Note: the former 'direct_children' and 'child_folders' modes have been removed.
     * Direct-children filtering now uses a `directory` equality condition in buildWhere
     * (idx_media_files_sort_group_file_extension index). Subfolder listing uses
     * buildSubfolderStructureQuery instead.
     *
     * The path prefix and (for path_or_descendants) the exact path are bound, not
     * interpolated.
     */
    public function buildPathPrefixCondition(string $rawPath, string $mode, SqlPlaceholderAllocator $alloc): SqlFragment
    {
        [$low, $high] = PathNormalizer::prefixRange($rawPath);
        $lowName = $alloc->next();
        $highName = $alloc->next();
        $bindings = [$lowName => [$low, SQLITE3_TEXT], $highName => [$high, SQLITE3_TEXT]];
        $rangeExpr = "mf.file_path >= {$lowName} AND mf.file_path < {$highName}";

        if ($mode === 'descendants') {
            return new SqlFragment("({$rangeExpr})", $bindings);
        }

        if ($mode === 'path_or_descendants') {
            $pathName = $alloc->next();
            $bindings[$pathName] = [$rawPath, SQLITE3_TEXT];
            return new SqlFragment("(({$rangeExpr}) OR mf.file_path = {$pathName})", $bindings);
        }

        // An internal API guard. An unknown mode is a programming error.
        // @phpstan-ignore-next-line throw.outsideBootstrap
        throw new \InvalidArgumentException("Unknown path prefix mode: {$mode}");
    }
}
