<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;
use App\Web\Models\MediaQueryState;

/**
 * Picks the `INDEXED BY` clause a media-table statement forces, or none, from its view, sort,
 * scope and compiled WHERE clause.
 */
final class MediaTableIndexHints
{
    /**
     * The index a count of the whole live library reads. It is narrow and returns files close
     * to id order, which keeps a hidden work folder's id exclusion probing in order. On a
     * large copy of 2026-11-14 it counts in 28 ms, 81 ms with a small library
     * hidden and 138 ms with its largest one hidden. Unhinted, SQLite reads the table,
     * at 77, 162 and 262 ms. The narrower `idx_media_files_sort_size` counts in 20 ms but
     * probes at random, 244 ms with the large library hidden.
     */
    public const string LIVE_COUNT_INDEX = 'idx_media_files_sort_created_at';

    /**
     * How the condition {@see MediaTableWhereBuilder::ruleSeeksCondition()} writes begins, which
     * keeps the files that one seek per rule of an "or" filter finds, see {@see orRuleSeeks()}.
     */
    /**
     * The rising numbers of files at which {@see narrowestIndexByCounting()} stops the counts of
     * each round, ending at the most a seek may read.
     */
    public const array SEEK_COUNT_CEILINGS = [1_000, 10_000, SettingsRegistry::FILTER_INDEX_SEEK_MAX_ROWS];

    public const string RULE_SEEKS_MARKER = 'mf.id IN (SELECT mf.id FROM media_files mf INDEXED BY ';

    /**
     * The libraries a filter's Library rules confine a load to, or an empty list when they
     * confine it to none.
     *
     * A filter confines a load when every rule is joined to the next by "and" and at least one
     * rule says Library is one or more libraries, so every file it matches lies in the libraries
     * all such rules name. Such a filter reads like the library picker's scope, and an index that
     * leads with the library seeks those libraries alone: on the 689,000-file copy of 2026-12-03,
     * the folder count of Library is Videos and audio not English took 486 ms walking every
     * library's folders and 39 ms seeking Videos. The compiled WHERE must still compare
     * `mf."library_id"`, so a forced index always has a term to seek.
     *
     * @return list<int>
     */
    public static function ruleLibraryIds(MediaQueryState $state, string $whereSql): array
    {
        if (!str_contains($whereSql, 'mf."library_id" = ') && !str_contains($whereSql, 'mf."library_id" IN (')) {
            return [];
        }

        $libraryIds = null;
        foreach (array_values($state->filterRules) as $position => $rule) {
            // A rule joined to the next one by "or" lets files of any library through.
            if ($position !== count($state->filterRules) - 1 && strtolower(Cast::toString($rule['connector'] ?? 'and')) === 'or') {
                return [];
            }
            if (($rule['source'] ?? null) !== 'file' || ($rule['field'] ?? null) !== 'library_id'
                || ($rule['operator'] ?? null) !== 'eq' || array_key_exists('compare_to', $rule)
                || ($rule['enabled'] ?? true) === false
            ) {
                continue;
            }
            $values = is_array($rule['values'] ?? null) ? $rule['values'] : [];
            $ids = array_values(array_unique(array_filter(
                array_map(static fn(mixed $value): int => Cast::toInt($value), $values),
                static fn(int $id): bool => $id > 0,
            )));
            $libraryIds = $libraryIds === null ? $ids : array_values(array_intersect($libraryIds, $ids));
        }

        return $libraryIds ?? [];
    }

    /**
     * Names the index a count of every live file reads, or null when the count has a scope,
     * a search, a filter or a join to narrow it. Hidden work folders leave it a whole-library
     * count, because they compile to an exclusion of their ids.
     */
    public static function liveCountIndex(MediaQueryState $state, string $whereSql, string $joinSql): ?string
    {
        if ($joinSql !== '') {
            return null;
        }
        $live = 'WHERE mf.deleted_at IS NULL';
        $scope = $state->activeLibraryIds === [] && $state->workFolderId === null
            ? MediaTableWhereBuilder::libraryScopeCondition($state)
            : null;
        $bare = $scope === null ? $live : $live . ' AND ' . $scope;

        return trim($whereSql) === $bare ? self::LIVE_COUNT_INDEX : null;
    }

    public static function buildIndexHint(MediaQueryState $state, string $whereSql = ''): string
    {
        // Every sort index is partial on live rows, and a run that lists its removed files
        // reads rows no such index holds.
        if ($state->listsRemovedFiles()) {
            return '';
        }

        // A filter that compiled to a media-item semi-join has already given the planner a
        // seekable term on media_files itself, through idx_media_files_media_item_id. See
        // TitleRelationFilterConditions::buildMediaItemSemiJoin(). INDEXED BY is a hard constraint,
        // so forcing the sort index here would take that seek away and reinstate the full
        // scan the semi-join exists to avoid: the person-filter data query measured 429ms
        // with the hint against 35ms without it on a large production copy.
        //
        // A membership test against a TEMP table {@see FilterSetMaterializer} filled for
        // this request is the same case, on `mf.id` as well as `mf.media_item_id`.
        //
        // This is the case the "INDEXED BY never hurts" note below did not cover. It was
        // written when every 1:N filter was a correlated EXISTS, which dominates the cost
        // either way; a filter that can seek changes that arithmetic.
        //
        // An Also Show mode membership seeks `mf.directory` and `mf.media_item_id` the same way,
        // until it is broad enough that walking the sort index wins. See
        // FilterMembership::seeksItsRows().
        if (self::seeksAFilteredSet($state, $whereSql)) {
            return '';
        }

        // An "or" filter's seeks find the page's files, which the statement reads by their ids
        // and sorts, as orRuleSeeks() explains. SQLite would walk a sort index and test each
        // file it passes against them instead, so no index of the statement's own may be read.
        if (str_contains($whereSql, self::RULE_SEEKS_MARKER)) {
            return ' NOT INDEXED';
        }

        // A result column orders by its run's recorded value, which no media_files index
        // holds. The statement seeks the run's files and sorts them, where a forced sort
        // index would walk the library from its front.
        if (MediaTableOrdering::isTaskResultSort($state->sort)) {
            return '';
        }

        // A flat load scoped to a library or a path seeks that scope, as scopeSeekIndex()
        // explains. The folder view keeps its sort indexes, which lead with the directory.
        $scopeIndex = self::scopeSeekIndex($state, $whereSql);
        if ($state->view === 'flat' && $scopeIndex !== null) {
            return ' INDEXED BY ' . $scopeIndex;
        }

        // A flat load of the whole library whose filter matches few files seeks them in the
        // filter's own index, as filterSeekIndex() explains.
        $filterIndex = self::filterSeekIndex($state, $whereSql);
        if ($filterIndex !== null) {
            return ' INDEXED BY ' . $filterIndex;
        }

        // SQLite's query planner ignores LIMIT when comparing sort-index vs filter-index costs.
        // Without a hint it chooses a filter index such as idx_media_files_library_live, reads
        // all matching rows, then sorts in a temp B-tree, taking 200 to 700 ms.
        // INDEXED BY forces the dedicated partial sort index, enabling early LIMIT termination
        // (benchmarked at ~0.1-0.5ms on a 387K-row production DB).
        //
        // Conditions that remain:
        //   - Flat or folder view, or directChildrenOnly tree-view: other cases are left without a hint.
        //   - No search query: those reduce the result set enough that the filter index wins legitimately.
        //   - No type filter: requires a media_items JOIN; the sort index alone cannot filter.
        //   - directChildrenOnly also requires a non-empty path, so the folder is known.
        //     Without one the group-label equality condition is a no-op and the sort index
        //     is harmful.
        //
        // Filter rules do not prevent the hint, because INDEXED BY does not hurt. A
        // file-level filter on file_extension or library_id benefits, at 0.4 ms against
        // 208 ms, and a multi-track EXISTS filter performs the same either way, because the
        // correlated EXISTS subquery dominates.
        //
        // A sort on a joined-table column, such as duration on mg.duration or title on
        // mt.title, cannot benefit from a media_files index and is left without a hint.
        $flatSortIndexMap = [
            'created_at'          => 'idx_media_files_sort_created_at',
            'filename'            => 'idx_media_files_sort_filename',
            'size'                => 'idx_media_files_sort_size',
            // file.* catalog sorts: these reference mf columns directly so the
            // existing partial indexes can satisfy ORDER BY without a temp B-tree.
            'file.file_path'      => 'idx_media_files_sort_file_path',
            'file.file_extension' => 'idx_media_files_sort_file_extension',
            'file.created_at'     => 'idx_media_files_sort_created_at',
            'file.file_mtime'     => 'idx_media_files_sort_file_mtime',
        ];

        // Folder-view indices: prefix with the `directory` generated column so files
        // group by directory before the user's sort column.  The index is matched
        // automatically by the planner; INDEXED BY is insurance.
        $folderSortIndexMap = [
            'created_at'          => 'idx_media_files_sort_group_created_at',
            'filename'            => 'idx_media_files_sort_group_filename',
            'size'                => 'idx_media_files_sort_group_size',
            'file.file_mtime'     => 'idx_media_files_sort_group_file_mtime',
            'file.file_extension' => 'idx_media_files_sort_group_file_extension',
            // file_path sort in folder view: the existing flat sort index on file_path
            // already satisfies ORDER BY file_path ASC (the directory prefix is implicit).
            'file.file_path'      => 'idx_media_files_sort_file_path',
            'file.created_at'     => 'idx_media_files_sort_group_created_at',
        ];

        // File Type reads the extension's index, as MediaTableOrdering::indexedSortKey() says.
        $sortKey = MediaTableOrdering::indexedSortKey($state->sort);

        $commonOk = $state->q === ''
            && $state->type === 'all'
            && $state->path === '';

        // A natural sort compares through a PHP collation that no index is built on, so a
        // forced sort index would be read whole and then sorted again. A tree-view folder
        // still seeks its directory, as the file_path note below explains.
        if (MediaTableOrdering::usesNaturalOrder($state)) {
            return $state->directChildrenOnly && $state->path !== '' && $state->q === '' && $state->type === 'all'
                ? ' INDEXED BY idx_media_files_sort_group_file_extension'
                : '';
        }

        if ($state->view === 'flat' && isset($flatSortIndexMap[$sortKey]) && $commonOk) {
            return ' INDEXED BY ' . $flatSortIndexMap[$sortKey];
        }

        // A key with no catalog meta sorts by file_path. A multi-track key also reports no
        // meta, but it orders by its tracks, which this index cannot serve.
        if ($state->view === 'flat' && $commonOk
            && MediaTableOrdering::resolveSortColumnMeta($state->sort) === null
            && !MediaTableOrdering::isMultiTrackSort($state->sort)
        ) {
            return ' INDEXED BY idx_media_files_sort_file_path';
        }

        if ($state->view === 'folder' && isset($folderSortIndexMap[$sortKey]) && $commonOk) {
            return ' INDEXED BY ' . $folderSortIndexMap[$sortKey];
        }

        // A tree-view direct-children fetch has a group-label equality on the dir
        // expression in its WHERE, so the folder sort indexes, which are
        // (dir_expr, sort_col, id) compounds, let SQLite seek to the folder boundary and
        // read files in sort order without a temp B-tree.
        //
        // 'file.file_path' is overridden to idx_media_files_sort_group_file_extension rather than reusing
        // $folderSortIndexMap's idx_media_files_sort_file_path. That index is keyed on
        // file_path alone, with no dir-expr prefix, so it satisfies a range condition on
        // file_path, which is the non-tree folder-view path, and cannot seek an equality on
        // the dir expression. Forcing it here makes SQLite scan the whole index rather than
        // seek, at about 200 ms against under 1 ms on 400K rows.
        // idx_media_files_sort_group_file_extension seeks the WHERE directly; the per-folder result set is small
        // (bounded by the tree's per-request cap), so the temp B-tree it needs for ORDER BY is cheap.
        $directChildrenSortIndexMap = [...$folderSortIndexMap, 'file.file_path' => 'idx_media_files_sort_group_file_extension'];

        if ($state->directChildrenOnly
            && $state->path !== ''
            && $state->q === ''
            && $state->type === 'all'
            && isset($directChildrenSortIndexMap[$sortKey])
        ) {
            return ' INDEXED BY ' . $directChildrenSortIndexMap[$sortKey];
        }

        return '';
    }

    /**
     * Names the index that seeks a load's path or library scope, or null when there is none to seek.
     *
     * A seek reads only the scope's rows and sorts them, at about 0.35 µs a row. Walking a
     * sort index reads from the front of the whole library until a page matches. On the
     * 138,000-file copy of 2026-09-22 a 291-file library cost about 57 ms walked and 0.26 ms
     * seeked, and a 10-file folder about 69 ms against 0.05 ms. The one loss is a library that
     * fills the front of the sort order: 63,400 music files read 0.12 ms walked, about 21 ms seeked.
     *
     * A path is narrower than a library, so it wins when both are set.
     * `idx_media_files_path_range` carries both halves of a path-or-descendants OR.
     * A direct-children path belongs to `idx_media_files_sort_group_file_extension`, and a task-results
     * load seeks its own id list, so neither is forced here. Neither is a filter that
     * seeks media_files itself, for the reason buildIndexHint() gives.
     */
    public static function scopeSeekIndex(MediaQueryState $state, string $whereSql): ?string
    {
        if (($state->directChildrenOnly && $state->path !== '')
            || $state->taskResultJobId !== null
            || self::seeksAFilteredSet($state, $whereSql)
        ) {
            return null;
        }

        if ($state->path !== '') {
            return 'idx_media_files_path_range';
        }

        return $state->scopeLibraryIds() !== [] ? 'idx_media_files_library_live' : null;
    }

    /**
     * Names the index that seeks a flat page's filter, or null when the page walks its sort's
     * index as before.
     *
     * A walk reads the sort's index from the front and tests the filter on each file it passes,
     * so a page of a filter that matches few files reads most of the library, and more when
     * those files sort to the far end, as images and subtitles do in a sort by size. A seek
     * reads only the files the filter matches and sorts them. The page's count says how many
     * that is, so a page whose count is at most {@see SettingsRegistry::FILTER_INDEX_SEEK_MAX_ROWS}
     * seeks, and a larger or uncounted one walks, because a page of many matches lies near the
     * front of any order.
     *
     * Only a rule whose compiled condition an index of `media_files` seeks counts: File Type
     * "is", which compares the extension, and Modified or Date Added compared with a value.
     * Every rule must be joined by "and", because SQLite reads a forced index whole when rules
     * are joined by "or", even when each of them names that index's column, so
     * {@see orRuleSeeks()} seeks a filter joined by "or" one rule at a time. The other rules are
     * tested on the files the index finds.
     *
     * A filter of one rule matches what its rule matches, so the page's count bounds the seek.
     * A filter of several rules can match few files while one of its rules matches most of the
     * library, and a seek of that rule reads all of them: on a library of 138,000 files,
     * Modified on or after a day in 2007 and Date Added after a day last week matched about 120
     * files, and its page took about 1 to 3 ms walked and about 50 ms sought in Modified's index.
     * Such a filter reads the index {@see MediaQueryState::$narrowestRuleIndex} names, which
     * is the one whose rules match the fewest files, and walks when no rule matches few enough.
     *
     * The compiled WHERE must still name the index's column, so a rule that a filter set replaced
     * never forces an index its statement cannot seek. A page scoped to a library, a folder, or a work folder,
     * a search, and the folder view keep the index they read, because each already reads no
     * more than its scope.
     */
    public static function filterSeekIndex(MediaQueryState $state, string $whereSql): ?string
    {
        $seekable = self::seekableRules($state);
        if ($seekable === []) {
            return null;
        }
        $index = count($state->filterRules) === 1 ? array_key_first($seekable) : $state->narrowestRuleIndex;

        return $index !== null && isset($seekable[$index]) && str_contains($whereSql, self::SEEKING_COLUMNS[$index]) ? $index : null;
    }

    /**
     * The rules of a flat page's filter that an index seeks, under the index that seeks them,
     * or an empty list when the page may not seek its filter or joins a rule by "or". Two rules
     * on one column, as Modified after one day and before another, seek one range together.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public static function seekableRules(MediaQueryState $state): array
    {
        if (!self::pageMaySeekItsFilter($state)) {
            return [];
        }

        $seekable = [];
        foreach ($state->filterRules as $position => $rule) {
            // A rule joined to the next one by "or" leaves an index that SQLite reads whole.
            if ($position !== array_key_last($state->filterRules) && strtolower(Cast::toString($rule['connector'] ?? 'and')) === 'or') {
                return [];
            }
            $index = self::ruleSeekIndex($rule);
            if ($index !== null) {
                $seekable[$index][] = $rule;
            }
        }

        return $seekable;
    }

    /**
     * The index whose rules match the fewest files, the first of them in the order given when
     * two match as few, or null when every one matches more than
     * {@see SettingsRegistry::FILTER_INDEX_SEEK_MAX_ROWS} or a count failed.
     *
     * A count of a rule that matches most of the library reads as many index entries as it is
     * allowed, so the counts go in rounds whose ceilings rise from
     * {@see self::SEEK_COUNT_CEILINGS}, and each count stops one file past the fewest found so
     * far in its round. A filter with one narrow rule is decided in the first round, in which no
     * count reads past 1,001 entries, where every count used to read up to 100,001: on a large
     * library, Modified on or after a day in 2007 and Date Added after a day last week counts in
     * about a fifteenth of the time. Only a filter whose rules all match many files reaches the last
     * round, after reading about a tenth more than one round at the top ceiling would.
     *
     * @param list<string> $indexes
     * @param \Closure(string, int): ?int $countUpTo How many files an index's rules match, counted
     *        to at most the number given, or null when the count failed.
     */
    public static function narrowestIndexByCounting(array $indexes, \Closure $countUpTo): ?string
    {
        foreach (self::SEEK_COUNT_CEILINGS as $ceiling) {
            $narrowest = null;
            $fewest = $ceiling + 1;
            foreach ($indexes as $index) {
                $files = $countUpTo($index, $fewest);
                if ($files === null) {
                    return null;
                }
                if ($files < $fewest) {
                    $fewest = $files;
                    $narrowest = $index;
                }
            }
            if ($narrowest !== null) {
                return $narrowest;
            }
        }

        return null;
    }

    /**
     * The rules of a flat page's filter, each with the index that seeks it, when every rule is
     * joined to the next by "or" and an index seeks each of them, or null when the page reads
     * as {@see filterSeekIndex()} decides.
     *
     * SQLite reads a forced index whole when rules are joined by "or", so such a page walks its
     * sort's index and tests every file it passes, which for MP4 Video or SRT Subtitle sorted by
     * size read most of the library. The page statement instead keeps the files that one seek
     * per rule finds, see {@see MediaTableWhereBuilder::ruleSeeksCondition()}, and sorts them.
     * Every file a rule matches is a file the whole filter matches, so a page whose count is at
     * most {@see SettingsRegistry::FILTER_INDEX_SEEK_MAX_ROWS} has no rule that matches more.
     * A filter that joins some rules by "and" keeps the walk, because the count of its whole
     * filter does not bound what a seek of one of those rules reads.
     *
     * @return list<array{array<string, mixed>, string}>|null
     */
    public static function orRuleSeeks(MediaQueryState $state): ?array
    {
        if (count($state->filterRules) < 2 || !self::pageMaySeekItsFilter($state)) {
            return null;
        }

        $seeks = [];
        foreach (array_values($state->filterRules) as $position => $rule) {
            $last = $position === count($state->filterRules) - 1;
            if (!$last && strtolower(Cast::toString($rule['connector'] ?? 'and')) !== 'or') {
                return null;
            }
            $index = self::ruleSeekIndex($rule);
            if ($index === null) {
                return null;
            }
            $seeks[] = [$rule, $index];
        }

        return $seeks;
    }

    /**
     * Whether a compiled rule names the column its index leads on, so the index can seek it. A
     * rule that a filter set replaced names the set instead.
     */
    public static function seeksTheRule(string $index, string $ruleSql): bool
    {
        return isset(self::SEEKING_COLUMNS[$index]) && str_contains($ruleSql, self::SEEKING_COLUMNS[$index]);
    }

    /**
     * Whether a flat page reads few enough files, with nothing narrower to read, that its filter
     * may seek its own index: its count is at most {@see SettingsRegistry::FILTER_INDEX_SEEK_MAX_ROWS},
     * and it has no search, scope, folder, work folder, task results, title extent, or saved
     * membership, each of which already reads no more than its own files.
     */
    private static function pageMaySeekItsFilter(MediaQueryState $state): bool
    {
        return $state->view === 'flat'
            && $state->countedRows !== null
            && $state->countedRows <= SettingsRegistry::FILTER_INDEX_SEEK_MAX_ROWS
            && $state->q === ''
            && $state->type === 'all'
            && $state->path === ''
            && !$state->directChildrenOnly
            && $state->scopeLibraryIds() === []
            && $state->workFolderId === null
            && $state->taskResultJobId === null
            && $state->titleExtentPath === null
            && $state->filterMembership === null;
    }

    /**
     * The column each index a filter seeks leads on, as the compiled WHERE names it.
     * {@see FilterConditionBuilder} writes File Type "is" as the extension without case.
     */
    private const array SEEKING_COLUMNS = [
        'idx_media_files_sort_file_extension' => 'mf.file_extension COLLATE NOCASE IN (',
        'idx_media_files_sort_file_mtime'     => 'mf."file_mtime"',
        'idx_media_files_sort_created_at'     => 'mf."created_at"',
    ];

    /** The operators of a date rule that compile to a range or a list of the column's values. */
    private const array DATE_COMPARISONS = ['eq', 'gt', 'gte', 'lt', 'lte'];

    /**
     * The index that seeks one rule's condition, or null when none does.
     *
     * @param array<string, mixed> $rule
     */
    private static function ruleSeekIndex(array $rule): ?string
    {
        // A rule compared with another column, not with a value, gives no value to seek.
        if (($rule['source'] ?? null) !== 'file' || array_key_exists('compare_to', $rule)) {
            return null;
        }
        $operator = $rule['operator'] ?? null;

        return match ($rule['field'] ?? null) {
            'file_type'  => $operator === 'eq' ? 'idx_media_files_sort_file_extension' : null,
            'file_mtime' => in_array($operator, self::DATE_COMPARISONS, true) ? 'idx_media_files_sort_file_mtime' : null,
            'created_at' => in_array($operator, self::DATE_COMPARISONS, true) ? 'idx_media_files_sort_created_at' : null,
            default      => null,
        };
    }

    /**
     * Whether the statement seeks a filtered set rather than walking an index. A Filter
     * context state carries no filter rule, because they move to its match state, so its
     * only semi-join is the membership, and the membership's size decides.
     */
    private static function seeksAFilteredSet(MediaQueryState $state, string $whereSql): bool
    {
        if ($state->filterMembership !== null) {
            return $state->filterMembership->seeksItsRows();
        }

        return str_contains($whereSql, TitleRelationFilterConditions::MEDIA_ITEM_SEMI_JOIN_MARKER)
            || str_contains($whereSql, FilterSetMaterializer::FILE_MEMBERSHIP_MARKER);
    }
}
