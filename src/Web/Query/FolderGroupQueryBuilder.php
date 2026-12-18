<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Config\SettingsRegistry;
use App\Core\Database\BuiltQuery;
use App\Core\Database\NaturalCollation;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Utils\PathNormalizer;
use App\Web\Models\MediaQueryState;

/**
 * Builds the folder view's grouping statements: the ordered directory list, the file and
 * directory totals, a folder's subdirectories and the probe that says whether a path scope
 * names a file or a directory. Each one picks the grouping index its plan needs.
 */
final class FolderGroupQueryBuilder
{
    /** The index that seeks a file's extension without case, see {@see self::narrowExtensionSeek()}. */
    private const string EXTENSION_INDEX = 'idx_media_files_sort_file_extension';

    private readonly FilterConditionBuilder $filterConditionBuilder;
    private readonly MediaTableWhereBuilder $whereBuilder;

    public function __construct(?FilterConditionBuilder $filterConditionBuilder = null)
    {
        $this->filterConditionBuilder = $filterConditionBuilder ?? new FilterConditionBuilder();
        $this->whereBuilder = new MediaTableWhereBuilder($this->filterConditionBuilder);
    }

    /**
     * A file's directory, spelled with bare column names so SQLite matches it against
     * `idx_media_files_group_dir_sorted` and `idx_media_files_group_dir_by_library`.
     *
     * The planner compares an expression index's AST structurally, so an `mf.` prefix, the
     * generated `directory` column and a missing `COLLATE NOCASE` each stop the match and
     * turn a seek into a scan of the whole index. See
     * {@see self::buildGroupDirectoryBand()} for the measurements.
     */
    private const string GROUP_DIRECTORY_EXPRESSION
        = "COALESCE(substr(file_path, 1, length(file_path) - length(filename) - 1), '')";

    /** {@see GROUP_DIRECTORY_EXPRESSION} read from the row of `mf`, byte for byte, through no index. */
    private const string GROUP_DIRECTORY_EXPRESSION_OF_MF
        = "COALESCE(substr(mf.file_path, 1, length(mf.file_path) - length(mf.filename) - 1), '')";

    /**
     * The number of folders in a group, which differ only in capital letters.
     *
     * Under a forced grouping index the inner `COLLATE NOCASE` makes the value the index's own
     * expression, so SQLite reads it from the index entry rather than from the row, and the outer
     * term compares it byte for byte. Counting a 138,000-file library's folders measured about 41 ms,
     * against about 113 ms from the row and 27 ms for counting the groups alone.
     *
     * Any other plan computes the value from the row. SQLite 3.53 answers an empty string for
     * the collated expression where the plan reads an index on the generated `directory` column.
     */
    private static function spellingCount(string $indexedBy): string
    {
        $directory = str_contains($indexedBy, 'INDEXED BY idx_media_files_group_dir')
            ? '(' . self::GROUP_DIRECTORY_EXPRESSION . ' COLLATE NOCASE) COLLATE BINARY'
            : self::GROUP_DIRECTORY_EXPRESSION;

        return 'COUNT(DISTINCT ' . $directory . ') AS spellings';
    }

    /**
     * Builds the ordered group structure for folder view: one row per directory whatever its
     * capital letters, carried as group_label, with its file count and the number of folders it
     * holds as spellings, ordered as the data query orders groups, by group_label COLLATE NOCASE
     * ASC. It respects the same filters as the data and count queries, so folder counts match
     * the file query.
     *
     * Two folders whose names differ only in capital letters are two folders, and a path is
     * stored byte for byte. The grouping index folds ASCII letters, so one row holds both, and
     * {@see buildGroupSpellingsQuery()} reads the folders of a row with more than one. Grouping
     * byte for byte here would sort every file before the first group, 1,600 ms against 0.3 ms.
     *
     * Used by the interleaved-window pagination path so the repository can
     * compute, without a cache, the exact total visible row count
     * (files + folders) and which folder headers / file slices fall inside a
     * given page of the grid's rows.
     *
     * This is a documented exception to always using the `directory` column. A/B testing
     * confirms that SQLite does not extend its optimization for a GROUP BY output that
     * already satisfies a separate ORDER BY on the same value through a generated column,
     * though it does for the same query against a raw-expression index. It adds a temp
     * B-tree sort over every distinct directory, which is about 56K groups on the reference
     * library and takes the query from about 120 ms to about 570 ms. No reformulation of the
     * query text avoids it: a subquery wrap, a positional ORDER BY and an explicit COLLATE
     * each still add the temp B-tree, and sorting the group rows in PHP is far slower than
     * SQLite's own sort. This one query therefore keeps the raw expression form and a
     * dedicated index, `idx_media_files_group_dir_sorted`, built in
     * CurrentSchema::createMediaFilesIndexes(), that matches it. Every other call site in
     * this class goes through the canonical `directory` column.
     *
     * It does not carry `/* plan-audit-allow *\/`, unlike {@see buildGroupCountQuery()}. The
     * exemption is not transferable, because the count query visits every group by
     * definition while this one usually stops after the window's handful. On a deep page it
     * does drain all of them, and that is a plan worth hearing about. The asymmetry is
     * guarded by
     * {@see \Tests\Unit\Web\Query\FolderGroupPlanAuditTest::testTheGroupStructureQueryStillRaisesTheScanAdvisory}.
     *
     * On a large copy, in the logged state of folder view with no
     * path scope and no library filter, the forced index is what makes the query cheap, and
     * the `SCAN` in its plan is a streamed read rather than a wasted one.
     *
     * | INDEXED BY                        | first 18 groups | drain all groups |
     * |-----------------------------------|-----------------|------------------|
     * | `..._group_dir_sorted` (as built) | 2.37 ms         | 1468 ms          |
     * | none, planner free                | 714 ms          | 884 ms           |
     * | `..._group_dir_by_library`        | 1843 ms         | 792 ms           |
     *
     * The paginator fetches the first case, so the hint is worth about 300 times on the page
     * that is served. The unhinted plan wins only when every group is drained, which is the
     * deep-page cost the advisory exists to report. A path scope keeps the same hint and
     * seeks inside it, because {@see buildGroupDirectoryBand()} restates the scope as a
     * range on the index's own expression.
     *
     * `$knownFiles` is the number of files the query groups, once the group count knows it.
     * Past {@see SettingsRegistry::ADDITIONAL_FILES_SEEK_MAX_ROWS} the query walks the
     * grouping index whatever the filter seeks, as {@see folderGroupIndexFor()} explains.
     *
     * `$after` starts the groups after the folder of that label, compared without capital
     * letters as the groups are ordered, so a caller that read the groups up to it reads on from
     * there, and the bound seeks the grouping index rather than walking it again from its first
     * folder. It holds only for the order without Natural sorting, which orders the groups by
     * another rule.
     *
     * @param string[] $visibleColumnKeys
     */
    public function buildGroupStructureQuery(MediaQueryState $state, array $visibleColumnKeys = [], ?int $knownFiles = null, ?string $after = null): BuiltQuery
    {
        $alloc = new SqlPlaceholderAllocator();

        // Filter joins only, through forCount = true. The group_label expression reads
        // mf.file_path and mf.filename, so it needs no SELECT-column or sort join, only
        // whatever the active filters require.
        $dependencies = MediaTableJoins::resolveDependencies($state, $visibleColumnKeys, true);
        $groupExpr = $state->view === 'folder'
            ? "COALESCE(substr(mf.file_path, 1, length(mf.file_path) - length(mf.filename) - 1), '')"
            : "''";

        $where = $this->whereBuilder->buildWhere($state, $dependencies, $alloc);
        $joinSql = self::joinsTheConditionsRead(MediaTableJoins::buildJoinSql($dependencies), $where->sql);
        $band = $this->buildGroupDirectoryBand($state, $alloc);
        $scoped = $this->withDirectoryBand($where, $band);
        if ($after !== null) {
            $afterName = $alloc->next();
            $scoped = $this->withDirectoryBand($scoped, new SqlFragment(self::GROUP_DIRECTORY_EXPRESSION . " COLLATE NOCASE > {$afterName}", [$afterName => [$after, SQLITE3_TEXT]]));
        }
        $walks = $knownFiles !== null && $knownFiles > SettingsRegistry::ADDITIONAL_FILES_SEEK_MAX_ROWS;
        $indexedBy = $this->folderGroupIndexFor($state, $joinSql, $where->sql, false, $band !== null, $walks);
        $extension = $this->narrowExtensionSeek($state, $where, $knownFiles);
        if ($extension !== null) {
            $scoped = new SqlFragment($scoped->sql . ' AND ' . $extension->sql, array_merge($scoped->bindings, $extension->bindings));
            $indexedBy = ' INDEXED BY ' . self::EXTENSION_INDEX;
        }
        $dirExprForIndex = self::GROUP_DIRECTORY_EXPRESSION;
        // Natural sorting orders the groups as the folder slices order their files. It sorts
        // every group before the first is read, so the index no longer streams them.
        $groupCollation = $state->naturalSort ? NaturalCollation::NAME : 'NOCASE';

        return new BuiltQuery(
            'SELECT /* bulk-read-allow: one row per folder, three small columns, which the outline draws whole */ ' . $groupExpr . ' AS group_label, COUNT(1) AS cnt, ' . self::spellingCount($indexedBy) . "
                FROM media_files mf{$indexedBy}
                {$joinSql}"
            . $scoped->sql
            . " GROUP BY {$dirExprForIndex} COLLATE NOCASE ORDER BY group_label COLLATE {$groupCollation} ASC",
            $scoped->bindings,
        );
    }

    /**
     * The folders one row of {@see buildGroupStructureQuery()} holds: one row for each spelling
     * of `$groupLabel` by its capital letters, with its file count, ordered byte for byte. It is
     * asked only for a row that holds more than one, and seeks them in the grouping index.
     *
     * @param string[] $visibleColumnKeys
     */
    public function buildGroupSpellingsQuery(MediaQueryState $state, string $groupLabel, array $visibleColumnKeys = []): BuiltQuery
    {
        $alloc = new SqlPlaceholderAllocator();
        $dependencies = MediaTableJoins::resolveDependencies($state, $visibleColumnKeys, true);
        $where = $this->whereBuilder->buildWhere($state, $dependencies, $alloc);
        $labelName = $alloc->next();

        return new BuiltQuery(
            'SELECT /* bulk-read-allow: one row per spelling of one folder name by its capital letters */ ' . self::GROUP_DIRECTORY_EXPRESSION . ' AS group_label, COUNT(1) AS cnt
                FROM media_files mf '
            . MediaTableJoins::buildJoinSql($dependencies)
            . $where->sql
            . ' AND ' . self::GROUP_DIRECTORY_EXPRESSION . " COLLATE NOCASE = {$labelName}"
            . ' GROUP BY group_label ORDER BY group_label ASC',
            array_merge($where->bindings, [$labelName => [$groupLabel, SQLITE3_TEXT]]),
        );
    }

    /**
     * The directory band that lets a folder-grouping query seek its path scope, or null
     * when there is no scope to band or its shape is unresolved.
     *
     * The scope predicate {@see MediaTableWhereBuilder::buildPathPrefixCondition()} emits is a range on
     * `file_path`, and both grouping indexes are keyed on the directory expression, so
     * nothing in it is seekable there: a scope of any size scans every entry of a
     * library-sized index to find its first page, and pays it again on every page and on
     * every count miss. Restating the same scope as a range on the index's own expression
     * turns the scan into a seek. Measured on a large copy, warm, best of three,
     * first 18 groups then the count:
     *
     * | scope                      | files   | without the band | with it        |
     * |----------------------------|---------|------------------|----------------|
     * | `Series/COMEDY-SD/`        | 1,434   | 0.93 / 0.75 ms   | 0.22 / 0.20 ms |
     * | `Music/Various Artists/`   | 40,000  | 46 / 169 ms      | 0.23 / 7.4 ms  |
     * | `Videos/`                  | 36,000  | 147 / 160 ms     | 0.02 / 10.7 ms |
     * | `Series/`                  | 333,000 | 55 / 179 ms      | 0.06 / 122 ms  |
     *
     * The band never decides which rows the query returns. The `file_path` range stays and
     * is exact; the band is a wider superset of it that the index can seek, so every
     * spelling below returns identical rows and differs only in plan.
     *
     * The lower bound is the scope path *without* its trailing slash. A stored directory
     * carries none, so `/a/b` sorts before `/a/b/` and a slashed lower bound excludes the
     * folder's own files: an 11-file album measured (0 files, 0 dirs) with it and (11, 1)
     * without. The unslashed bound admits siblings such as `/a/b-old` and `/a/bc`, and the
     * `file_path` range excludes them again.
     *
     * A scope path with no trailing slash compiles to `((range) OR file_path = ?)`, and the
     * OR branch exists for a scope that names a file rather than a directory, whose
     * directory is the parent and lies outside the band. Distributing the band into the OR
     * measured 343 ms, because SQLite does not build a multi-index OR over an expression
     * index. So the shape is resolved before the query is built, by
     * {@see self::buildPathScopeShapeQuery()}: a file gets an equality band on its parent,
     * a directory gets the range band, and anything else gets no band at all.
     */
    private function buildGroupDirectoryBand(MediaQueryState $state, SqlPlaceholderAllocator $alloc): ?SqlFragment
    {
        if ($state->path === '' || $state->directChildrenOnly) {
            return null;
        }

        $expr = self::GROUP_DIRECTORY_EXPRESSION;

        // A trailing slash compiles to `descendants`, which has no OR branch, so the scope
        // is a directory whatever the shape query would have said.
        $isFile = str_ends_with($state->path, '/') ? false : $state->pathScopeIsFile;
        if ($isFile === null) {
            return null;
        }

        if ($isFile) {
            $parentName = $alloc->next();
            return new SqlFragment(
                "{$expr} COLLATE NOCASE = {$parentName}",
                [$parentName => [self::parentDirectoryOf($state->path), SQLITE3_TEXT]],
            );
        }

        $lowName = $alloc->next();
        $highName = $alloc->next();

        // The same upper bound buildPathPrefixCondition() builds.
        return new SqlFragment(
            "{$expr} COLLATE NOCASE >= {$lowName} AND {$expr} COLLATE NOCASE < {$highName}",
            [
                $lowName => [rtrim($state->path, '/'), SQLITE3_TEXT],
                $highName => [PathNormalizer::prefixRange($state->path)[1], SQLITE3_TEXT],
            ],
        );
    }

    /**
     * The directory a file path sits in, matching what
     * {@see self::GROUP_DIRECTORY_EXPRESSION} computes for the same row: everything before
     * the last separator, and the empty string for a path with none.
     */
    private static function parentDirectoryOf(string $filePath): string
    {
        $cut = strrpos($filePath, '/');
        return $cut === false ? '' : substr($filePath, 0, $cut);
    }

    /**
     * The joins of a grouping query, or none when every join is one of the item, its first
     * episode, and its title and no condition reads them.
     *
     * A grouping query reads only the file's path, so the joins are there for the conditions.
     * A rule on a title compiles to a list of the matching titles' items, which reads none of
     * them, and each join then costs a lookup for every file the query reads: about 450 ms of a
     * walked count on a large library. These three joins are LEFT JOINs on a unique key, so leaving
     * them out changes no count. Any other join is kept with them, because its ON clause can read
     * them. A kept Flat view order sorted by the file's own row reads its joins the same way, see
     * {@see MediaTableQueryBuilder::buildKeptOrderQuery()}.
     */
    public static function joinsTheConditionsRead(string $joinSql, string $whereSql): string
    {
        $joins = preg_split('/\s*(?=LEFT JOIN )/', trim($joinSql), -1, PREG_SPLIT_NO_EMPTY);
        if ($joins === false || $joins === []) {
            return $joinSql;
        }
        foreach ($joins as $join) {
            if (preg_match('/^LEFT JOIN (?:media_items mi|media_entry_items mei_primary|media_titles mt) ON /', $join) !== 1) {
                return $joinSql;
            }
        }

        return preg_match('/\b(?:mi|mei_primary|mt)\./', $whereSql) === 1 ? $joinSql : '';
    }

    /**
     * ANDs the band onto a WHERE at the top level, which is the only place it seeks. The
     * fragment already opens with ` WHERE `, so the band is appended rather than merged.
     */
    private function withDirectoryBand(SqlFragment $where, ?SqlFragment $band): SqlFragment
    {
        if ($band === null) {
            return $where;
        }

        return new SqlFragment(
            $where->sql . ' AND ' . $band->sql,
            array_merge($where->bindings, $band->bindings),
        );
    }

    /**
     * Picks the `INDEXED BY` clause for a folder-grouping query, returning the empty
     * string when the planner should choose for itself.
     *
     * The table below holds structure-query numbers, for the first 18 groups on a large
     * reference copy where library 10 is a small one. The count query drains the whole
     * scope and wants a different library-filter branch. See `$forCount`.
     *
     * | library filter | forced index                              | measured |
     * |----------------|-------------------------------------------|----------|
     * | exactly one    | `idx_media_files_group_dir_by_library`     | 0.04ms   |
     * | exactly one    | `idx_media_files_group_dir_sorted` (old)   | 60.5ms   |
     * | two or more    | `..._by_library`                           | 66ms     |
     * | two or more    | `..._sorted`                               | 50ms     |
     * | none           | `..._by_library`                           | 512ms    |
     * | none           | `..._sorted`                               | 0.03ms   |
     *
     * The structure query therefore forces the library-scoped index only for a single
     * library. Beyond one, the grouping order stops matching the index order and SQLite
     * falls back to a temp B-tree, and with no library filter the query wants the global
     * ordering the other index provides, where forcing the scoped one costs 512 ms against
     * 0.03 ms. `INDEXED BY` is a hard constraint, so each branch names an index the query
     * can use. The single-library branch always has `library_id IN (...)` with one element,
     * which is an equality seek on the leading column.
     *
     * The count query has no ordering requirement. Forcing the global `_sorted`
     * index over a 2+-library scope scans every leaf of a library-sized expression
     * index to count a much smaller set (measured 140 ms warm / multi-second
     * cold). Forcing `idx_media_files_group_dir_by_library` instead seeks one
     * contiguous range per selected library (42 ms warm for a 75K-file two-library
     * scope. `$forCount` therefore widens the library-scoped branch from one library to
     * any non-empty `activeLibraryIds`, and still only when there are no joins. Two or more
     * libraries with joins stay planner-free, matching the structure query.
     *
     * The structure query walks the grouping index through a join. The filter joins are
     * LEFT JOINs, so the planner cannot start from a child table's index, and without a
     * seekable term on `media_files` it reads every live file and groups the matches in a
     * temp B-tree before returning the first group. Walked, the query stops at the page's last group, and a
     * page at the end reads what the planner reads. Measured on a large copy of
     * 2026-10-20 in Matching files, the first 31 groups and then every group, in ms:
     *
     * | filter                                | files   | planner-free | walked    |
     * |---------------------------------------|---------|--------------|-----------|
     * | duration under 120 s                  | 21,000  | 424 / 431    | 1.4 / 448 |
     * | general format JPEG                   | 20,000  | 517 / 541    | 0.8 / 627 |
     * | duration under 200 s                  | 107,000 | 614 / 643    | 0.8 / 628 |
     * | duration under 120 s, libraries 2 + 6 | 288     | 195 / 195    | 151 / 226 |
     *
     * The count query drains every group, so it leaves the planner alone through a join,
     * unless `$hasDirectoryBand` says the query carries a seekable range on the grouping
     * expression. A band plus a join left planner-free measured 318 to 414 ms on the live
     * copy against 0.03 ms with the hint, because the planner prefers the join's own index
     * and re-derives the grouping order in a temp B-tree.
     *
     * A materialized filter set, a media-item semi-join or an Also Show mode membership is
     * a seekable term, and the planner keeps those, because a narrow set seeks its rows and
     * groups them in a few milliseconds where a walk reads the index until it finds them.
     * In Whole folder, files over 4 GB showed 6,325 files in 9 ms planner-free and needed
     * 106 ms walked for the first page. `$walks` says the structure query groups more
     * files than {@see SettingsRegistry::ADDITIONAL_FILES_SEEK_MAX_ROWS}, and such a set is
     * dense enough that the walk wins there too. Measured for files under five minutes,
     * 252,000 of them, in ms:
     *
     * | mode           | planner-free | walked     |
     * |----------------|--------------|------------|
     * | Whole folder   | 312 / 372    | 11 / 226   |
     * | Whole title    | 314 / 374    | 0.1 / 218  |
     */
    private function folderGroupIndexFor(
        MediaQueryState $state,
        string $joinSql,
        string $whereSql = '',
        bool $forCount = false,
        bool $hasDirectoryBand = false,
        bool $walks = false,
        bool $fewFiles = false,
    ): string {
        // A task's results are its job's files, which the membership seeks by id. With no
        // statistics in either database SQLite walks the grouping index instead and probes
        // each live file against the job's list. NOT INDEXED leaves only the id seek.
        if ((!$walks && $state->taskResultJobId !== null) || $state->listsRemovedFiles()) {
            return ' NOT INDEXED';
        }

        // Same override as buildIndexHint(): a media-item semi-join, a filter set this
        // request materialized, or an Also Show mode membership gives the planner a seekable
        // term on media_files, and INDEXED BY would forbid it. With a filter that narrow the group set is tiny, so
        // the temp B-tree this gives up is cheap.
        if (!$walks
            && (str_contains($whereSql, TitleRelationFilterConditions::MEDIA_ITEM_SEMI_JOIN_MARKER)
                || str_contains($whereSql, FilterSetMaterializer::FILE_MEMBERSHIP_MARKER)
                || $state->taskResultJobId !== null
                || $state->filterMembership !== null)
        ) {
            return '';
        }

        // A filter whose Library rules confine the view counts as its scope when the library
        // picker names none, see MediaTableIndexHints::ruleLibraryIds(). Rules that name two or
        // more libraries seek them only when they hold few files, see buildFilterBreadthQuery(),
        // and otherwise walk the global index, as the view did before rules narrowed it.
        $libraryIds = $state->scopeLibraryIds();
        if ($libraryIds === []) {
            $libraryIds = MediaTableIndexHints::ruleLibraryIds($state, $whereSql);
            if (count($libraryIds) > 1 && !$fewFiles) {
                $libraryIds = [];
            }
        }
        $libraryCount = count($libraryIds);
        // One library forces the scoped index even through a JOIN, for both the structure
        // and the count query. A count over two or more libraries with no joins uses the
        // same index, because the count has no ordering requirement and seeking one range
        // per library beats scanning the global expression index. A count with joins stays
        // planner-free unless it is banded.
        if ($libraryCount === 1 || ($forCount && $libraryCount >= 1 && $joinSql === '')) {
            return ' INDEXED BY idx_media_files_group_dir_by_library';
        }

        return (!$forCount || $joinSql === '' || $hasDirectoryBand) ? ' INDEXED BY idx_media_files_group_dir_sorted' : '';
    }

    /**
     * Asks whether this path scope names a live file or a directory, so
     * {@see self::buildGroupDirectoryBand()} knows which band to build. One row back,
     * carrying `is_file` and `has_descendants`.
     *
     * It returns null when there is nothing to resolve: with no path scope there is no band
     * to build, under `directChildrenOnly` the equality on `mf.directory` already seeks
     * idx_media_files_sort_group_file_extension, and a trailing slash compiles to
     * `descendants`, whose scope is a directory by construction.
     *
     * Both halves are point seeks on `idx_media_files_path_range`, an equality and a prefix
     * range, so the whole statement costs a fraction of a millisecond whatever the scope
     * holds. `has_descendants` is what keeps the answer exact: a path that is both a live
     * file and a directory prefix would lose its subtree to an equality band, so that shape
     * reports as neither and takes no band at all.
     *
     * The scope path is bound and never interpolated, and the prefix bounds are the ones
     * {@see MediaTableWhereBuilder::buildPathPrefixCondition()} builds, so what is resolved is what is scoped.
     *
     * It carries `/* plan-audit-allow *\/`. {@see \App\Core\Database\QueryPlanAuditor}
     * reports a partial seek that leaves a key column unconstrained, which a prefix range on
     * a single-column index is by definition, and that seek is the point of this
     * statement.
     */
    public function buildPathScopeShapeQuery(MediaQueryState $state): ?BuiltQuery
    {
        if ($state->path === '' || $state->directChildrenOnly || str_ends_with($state->path, '/')) {
            return null;
        }

        $alloc = new SqlPlaceholderAllocator();
        $pathName = $alloc->next();
        $lowName = $alloc->next();
        $highName = $alloc->next();
        [$low, $high] = PathNormalizer::prefixRange($state->path);

        return new BuiltQuery(
            "SELECT /* plan-audit-allow */
                    EXISTS(SELECT 1 FROM media_files INDEXED BY idx_media_files_path_range
                           WHERE file_path = {$pathName} AND deleted_at IS NULL) AS is_file,
                    EXISTS(SELECT 1 FROM media_files INDEXED BY idx_media_files_path_range
                           WHERE file_path >= {$lowName} AND file_path < {$highName}
                             AND deleted_at IS NULL) AS has_descendants",
            [
                $pathName => [$state->path, SQLITE3_TEXT],
                $lowName => [$low, SQLITE3_TEXT],
                $highName => [$high, SQLITE3_TEXT],
            ],
        );
    }

    /**
     * Returns a single aggregate row: total file count and total distinct
     * directory count, respecting the same filters as the data/count queries.
     * Used by fetchFolderInterleavedRows() to compute total_rows without
     * materialising all 55K+ group rows in PHP.
     *
     * Shares buildGroupStructureQuery()'s documented exception to "always use the
     * `directory` column" (see its docblock): the inner GROUP BY uses the raw
     * directory expression so it can stream a grouping index, and the outer aggregate adds up
     * each group's folders, which differ only in capital letters, instead of one
     * COUNT(DISTINCT) over them all.
     * The previous COUNT(1) + COUNT(DISTINCT mf.directory) form built a 366K-entry
     * temp B-tree per call and scanned a page-scattered directory index. Benchmarked on a
     * 366K-file / 53.8K-dir production
     * copy, where both forms return identical results, it went from 236 ms to 60 ms warm,
     * and cold, with the OS file cache purged, from 2570 ms to 553 ms as it stands and from
     * 460 ms to 60 ms after a VACUUM.
     *
     * The index choice is not the structure query's. The count drains the whole scope, so a
     * filter over two or more libraries forces `idx_media_files_group_dir_by_library`, which
     * seeks each library's range, rather than the global `_sorted` index the structure query
     * wants for streamed group order. Measured on the reference library for two libraries, which
     * hold 75K files across 4K directories, a forced `_sorted` took 140 ms warm against 42 ms
     * for by_library. See `$forCount` on {@see folderGroupIndexFor()}.
     *
     * A path scope adds the directory band {@see buildGroupDirectoryBand()} builds, which
     * is what makes a count miss cost the scope's entries rather than the whole index:
     * `Videos/` measured 160 ms without it and 10.7 ms with it.
     *
     * It carries `/* plan-audit-allow *\/`, because visiting every distinct directory in
     * scope is this query's purpose. Grouped counting visits every matching directory, so
     * {@see \App\Core\Database\QueryPlanAuditor}'s SCAN advisory cannot be actioned.
     * {@see \App\Library\Libraries\FolderGroupCountCacheRepository}
     * amortizes the cost, which is why the sole caller consults the cache first.
     *
     * `$expectedFiles` is the number of files the same count found the last time it ran, which
     * still says how broad the filter is after a write made that total stale. Past
     * {@see SettingsRegistry::ADDITIONAL_FILES_SEEK_MAX_ROWS} the count walks the grouping index
     * as the structure query does, because a filter that seeks that many files groups them all
     * in a temp B-tree first: a series rule, 336,000 files of the live copy, counted in 1,345 ms
     * that way and in 405 ms walked.
     *
     * @param string[] $visibleColumnKeys
     */
    public function buildGroupCountQuery(MediaQueryState $state, array $visibleColumnKeys = [], ?int $expectedFiles = null): BuiltQuery
    {
        ['from' => $from, 'where' => $scoped, 'indexedBy' => $indexedBy] = $this->countSource($state, $visibleColumnKeys, $expectedFiles);
        $dirExprForIndex = self::GROUP_DIRECTORY_EXPRESSION;

        // COALESCE on SUM: an empty result set yields SUM(cnt) = NULL, not 0.
        return new BuiltQuery(
            "SELECT /* plan-audit-allow */ COALESCE(SUM(cnt), 0) AS total_files,
                       COALESCE(SUM(spellings), 0) AS total_dirs
                FROM (SELECT COUNT(1) AS cnt, " . self::spellingCount($indexedBy) . "
                      FROM {$from}"
            . $scoped->sql
            . " GROUP BY {$dirExprForIndex} COLLATE NOCASE)",
            $scoped->bindings,
        );
    }

    /**
     * Every file {@see buildGroupCountQuery()} counts, one row each with its id as `file_id` and its
     * folder, spelled byte for byte, as `directory`, read with the count's own joins, filter, and
     * plan, so the files and folders of the rows are the count's. A count kept across a scan's
     * writes is built from it, see {@see KeptFolderViews}.
     *
     * With `$changedOnly` the rows are those of the files whose ids {@see KeptFolderViews} put in
     * the TEMP table it names, and the planner seeks each one by its id, so the query reads only
     * the files that changed. Each rule then tests the row of each file, as a folder slice's rules
     * do, rather than listing every item it matches: a title's kind listed 734,000 items of a
     * series in about 220 ms for each page during a scan.
     *
     * @param string[] $visibleColumnKeys
     */
    public function buildMembershipQuery(MediaQueryState $state, array $visibleColumnKeys = [], ?int $expectedFiles = null, bool $changedOnly = false): BuiltQuery
    {
        ['from' => $from, 'where' => $scoped, 'indexedBy' => $indexedBy] = $this->countSource($state, $visibleColumnKeys, $expectedFiles, $changedOnly);
        if ($changedOnly) {
            $from = $indexedBy === '' ? $from : str_replace('media_files mf' . $indexedBy, 'media_files mf', $from);
            $scoped = new SqlFragment($scoped->sql . ' AND mf.id IN (SELECT id FROM temp.' . KeptFolderViews::CHANGED_TABLE . ')', $scoped->bindings);
        }

        return new BuiltQuery(
            sprintf('SELECT /* plan-audit-allow */ mf.id AS file_id, %s AS directory FROM %s', self::GROUP_DIRECTORY_EXPRESSION_OF_MF, $from)
            . $scoped->sql,
            $scoped->bindings,
        );
    }

    /**
     * The FROM, the joins, and the WHERE of the group count and of the files it counts, with the
     * index the count reads. `$knownFiles` builds the rules for a few files named by id, see
     * {@see MediaTableWhereBuilder::buildWhere()}.
     *
     * @param string[] $visibleColumnKeys
     * @return array{from: string, where: SqlFragment, indexedBy: string}
     */
    private function countSource(MediaQueryState $state, array $visibleColumnKeys, ?int $expectedFiles, bool $knownFiles = false): array
    {
        $alloc = new SqlPlaceholderAllocator();
        $filter = $this->inlineGeneralCountFilter($state, $alloc);
        $scope = $state;
        if ($filter !== null) {
            $scope = clone $state;
            $scope->filterRules = [];
        }
        $dependencies = MediaTableJoins::resolveDependencies($scope, $visibleColumnKeys, true);

        // The same precedence as buildGroupStructureQuery, with two count-only
        // differences.
        //
        // First, directChildrenOnly puts an equality on mf.directory in the WHERE, which
        // buildWhere() emits, and only idx_media_files_sort_group_file_extension turns that
        // into a B-tree seek. Forcing a sorted expression index there trades a 0.1 ms seek for a full
        // index scan. That case outranks everything else and is decided here rather than
        // inside folderGroupIndexFor().
        //
        // Second, `$forCount = true` makes a filter over two or more libraries seek the
        // library-scoped index rather than scanning the global sorted one. The structure
        // query keeps its single-library rule.
        $where = $this->whereBuilder->buildWhere($scope, $dependencies, $alloc, everyFile: true, knownFiles: $knownFiles);
        if ($filter !== null) {
            $where = new SqlFragment($where->sql . ' AND ' . $filter->sql, array_merge($where->bindings, $filter->bindings));
        }
        $joinSql = self::joinsTheConditionsRead(MediaTableJoins::buildJoinSql($dependencies), $where->sql);
        $band = $this->buildGroupDirectoryBand($state, $alloc);
        $scoped = $this->withDirectoryBand($where, $band);
        // A task's results and an Also Show membership keep the plans measured for them.
        $walks = $expectedFiles !== null && $expectedFiles > SettingsRegistry::ADDITIONAL_FILES_SEEK_MAX_ROWS
            && $state->taskResultJobId === null && $state->filterMembership === null;
        $indexedBy = '';
        if ($filter === null) {
            $indexedBy = ($state->directChildrenOnly && $state->path !== '' && $joinSql === '' && !$state->listsRemovedFiles())
                ? ' INDEXED BY idx_media_files_sort_group_file_extension'
                : $this->folderGroupIndexFor(
                    $state,
                    $joinSql,
                    $where->sql,
                    true,
                    $band !== null,
                    $walks,
                    $expectedFiles !== null && $expectedFiles <= SettingsRegistry::ADDITIONAL_FILES_SEEK_MAX_ROWS,
                );
        }
        $extension = $this->narrowExtensionSeek($state, $where, $expectedFiles);
        if ($extension !== null) {
            $scoped = new SqlFragment($scoped->sql . ' AND ' . $extension->sql, array_merge($scoped->bindings, $extension->bindings));
            $indexedBy = ' INDEXED BY ' . self::EXTENSION_INDEX;
        }

        return ['from' => "media_files mf{$indexedBy}
                      {$joinSql}", 'where' => $scoped, 'indexedBy' => $indexedBy];
    }

    /**
     * Counts the media items or files a filter of one rule matches, up to one past
     * {@see SettingsRegistry::ADDITIONAL_FILES_SEEK_MAX_ROWS}, or null when the filter has no such
     * count. A count of a view no one counted yet passes it to {@see buildGroupCountQuery()} as
     * the files it expects, which a count of the view counted before reads from the files it found.
     *
     * The keys are read the way the rule's filter set reads them, so the count reads no file row:
     * about 10 ms for a rule that matches more than the limit, on a copy of 138,000 files. A
     * media item holds about one file, so its items say how broad the filter is.
     * The count then walks the grouping index rather than seeking every file it matches, and
     * Series, which matches 67,000 files there, counted in about 70 ms rather than 150 ms. A filter
     * that names titles, leaves files out, or matches few enough keys for a filter set has no
     * such count, and neither has a view that a scope, a search, or a folder narrows.
     *
     * A Library rule that names two or more libraries counts their files in the library index,
     * which decides whether the count seeks the libraries, see folderGroupIndexFor(). A rule that
     * names one library has no such count, because one library is always sought.
     */
    public function buildFilterBreadthQuery(MediaQueryState $state): ?BuiltQuery
    {
        if (!self::isOneRuleOverTheLibrary($state) || $state->materializedFilterSets !== []) {
            return null;
        }
        $alloc = new SqlPlaceholderAllocator();
        $where = $this->whereBuilder->buildWhere($state, MediaTableJoins::resolveDependencies($state, [], true), $alloc, everyFile: true);
        $libraryIds = MediaTableIndexHints::ruleLibraryIds($state, $where->sql);
        if (count($libraryIds) > 1) {
            $libraries = [];
            foreach ($libraryIds as $libraryId) {
                $libraries[$alloc->next()] = [$libraryId, SQLITE3_INTEGER];
            }

            return new BuiltQuery(
                'SELECT COUNT(1) FROM (SELECT 1 FROM media_files mf INDEXED BY idx_media_files_group_dir_by_library'
                . ' WHERE mf.deleted_at IS NULL AND mf.library_id IN (' . implode(', ', array_keys($libraries)) . ')'
                . ' LIMIT ' . (SettingsRegistry::ADDITIONAL_FILES_SEEK_MAX_ROWS + 1) . ')',
                $libraries,
            );
        }
        $extension = self::extensionTerm($state, $where);
        if ($extension !== null) {
            return new BuiltQuery(
                'SELECT COUNT(1) FROM (SELECT 1 FROM media_files mf INDEXED BY ' . self::EXTENSION_INDEX
                . ' WHERE mf.deleted_at IS NULL AND ' . $extension->sql
                . ' LIMIT ' . (SettingsRegistry::ADDITIONAL_FILES_SEEK_MAX_ROWS + 1) . ')',
                $extension->bindings,
            );
        }
        $source = FilterSetSourceBuilder::filterSetSourceForRule('folder-breadth', array_values($state->filterRules)[0], $state->useMaterializedCalcRollups, new SqlPlaceholderAllocator());
        if ($source === null || $source->negated || !in_array($source->keyColumn, ['id', 'media_item_id'], true)) {
            return null;
        }

        return new BuiltQuery(
            'SELECT COUNT(1) FROM (' . $source->keySelectSql . ' LIMIT ' . (SettingsRegistry::ADDITIONAL_FILES_SEEK_MAX_ROWS + 1) . ')',
            $source->bindings,
        );
    }

    /**
     * Whether a folder view's filter is one rule over every library, which no scope, search,
     * folder, task, or membership narrows, so the rule alone says how many files it reads.
     */
    private static function isOneRuleOverTheLibrary(MediaQueryState $state): bool
    {
        return $state->view === 'folder' && $state->q === '' && $state->path === '' && $state->type === 'all'
            && $state->scopeLibraryIds() === [] && $state->taskResultJobId === null && $state->titleExtentPath === null
            && $state->filterMembership === null && !$state->listsRemovedFiles()
            && count($state->filterRules) === 1;
    }

    /**
     * The term that seeks {@see self::EXTENSION_INDEX} for a narrow File Extension or File Type
     * rule, or null when the view's filter is not such a rule or matches more files than
     * {@see SettingsRegistry::ADDITIONAL_FILES_SEEK_MAX_ROWS}, or when how many it matches is unknown.
     *
     * Walking the grouping index tests the rule on every file of the library, and seeking the
     * extension reads only the files the rule keeps and groups them in a temporary B-tree. On the
     * copy of 215,000 files, File Extension is srt, 180 files, counted its folders in about 120 ms
     * walked and 2 ms sought, and the walk took about 0.4 to 1.2 s on a live server. A rule that
     * keeps most of the library, as mkv or nfo there, keeps the walk, because it finds every page's
     * folders early in the grouping order.
     *
     * @param int|null $files How many files the rule keeps, from the count of the view or of its
     *        rule's files in the extension index, see {@see self::buildFilterBreadthQuery()}.
     */
    private function narrowExtensionSeek(MediaQueryState $state, SqlFragment $where, ?int $files): ?SqlFragment
    {
        if ($files === null || $files > SettingsRegistry::ADDITIONAL_FILES_SEEK_MAX_ROWS || !self::isOneRuleOverTheLibrary($state)) {
            return null;
        }

        return self::extensionTerm($state, $where);
    }

    /**
     * A case-blind comparison of `mf.file_extension` with the values the compiled WHERE compares
     * it with, which the extension index can seek, or null when the view's one rule is not File
     * Extension or File Type "is", or the WHERE compares no extension.
     *
     * File Type "is" compiles to the case-blind comparison itself. File Extension "is" compiles to
     * an exact one, which the index, built without case, cannot seek, so the term restates it
     * without case on the same placeholders. A file that equals a value exactly equals it without
     * case, so the term keeps every file the rule keeps and the rule still decides. The rule is read
     * before the WHERE, because "is not" compiles to the same comparison inside a `NOT`, whose term
     * would keep only the files the rule leaves out.
     */
    private static function extensionTerm(MediaQueryState $state, SqlFragment $where): ?SqlFragment
    {
        $rules = array_values($state->filterRules);
        $rule = count($rules) === 1 ? $rules[0] : null;
        if (!is_array($rule) || ($rule['source'] ?? null) !== 'file' || !in_array($rule['field'] ?? null, ['file_extension', 'file_type'], true)
            || ($rule['operator'] ?? null) !== 'eq' || array_key_exists('compare_to', $rule) || ($rule['enabled'] ?? true) === false
        ) {
            return null;
        }
        $names = null;
        if (preg_match_all('/mf\.file_extension COLLATE NOCASE IN \(((?::\w+(?:, )?)+)\)/', $where->sql, $matches) === 1) {
            $names = $matches[1][0];
        } elseif (preg_match_all('/mf\."file_extension" (?:= (:\w+)|IN \(((?::\w+(?:, )?)+)\))/', $where->sql, $matches) === 1) {
            $names = $matches[1][0] !== '' ? $matches[1][0] : $matches[2][0];
        }
        if ($names === null) {
            return null;
        }
        $placeholders = explode(', ', $names);

        return new SqlFragment(
            'mf.file_extension COLLATE NOCASE IN (' . implode(', ', $placeholders) . ')',
            array_intersect_key($where->bindings, array_flip($placeholders)),
        );
    }

    /** Reads one positive general-track rule before grouping its matching files. */
    private function inlineGeneralCountFilter(MediaQueryState $state, SqlPlaceholderAllocator $alloc): ?SqlFragment
    {
        if ($state->view !== 'folder' || $state->q !== '' || $state->path !== '' || $state->type !== 'all'
            || $state->directChildrenOnly || $state->titleExtentPath !== null
            || $state->scopeLibraryIds() !== [] || $state->taskResultJobId !== null
            || $state->filterMembership !== null || $state->materializedFilterSets !== []
            || count($state->filterRules) !== 1
        ) {
            return null;
        }
        $rule = array_values($state->filterRules)[0];
        if (($rule['source'] ?? '') !== 'general') {
            return null;
        }
        $source = FilterSetSourceBuilder::filterSetSourceForRule('folder-count', $rule, $state->useMaterializedCalcRollups, $alloc, leaveOutWaiting: true);
        return $source === null || $source->negated || $source->keyColumn !== 'id'
            ? null
            : new SqlFragment('mf.id IN (' . $source->keySelectSql . ')', $source->bindings);
    }

    /**
     * Builds a GROUP BY query returning one row per distinct subdirectory under $parentPath.
     *
     * Uses the idx_media_files_sort_group_file_extension index, which leads on the
     * `directory` generated column, for an O(log n + k) range seek, instead of the O(n)
     * instr() scan. On the 138,000-file copy of 2026-11-14 the Music root's 4,600 folders
     * read in about 26 ms, against about 19 ms on the narrower directory-only index it replaces. The result
     * set includes ALL descendant directories at every depth; callers are responsible for
     * filtering to immediate children in PHP:
     *
     *   keep row if strpos(rtrim(substr($row['group_label'], strlen($prefix)), '/'), '/') === false
     *
     * Each result row has: group_label (full directory path including trailing '/'), cnt (file count).
     *
     * @param int[]|null $libraryIds Optional library filter.
     * @param array<int, array<string, mixed>> $filterRules Filter preset rules to apply.
     * @param MediaQueryState|null $contextState An Also Show mode state whose membership the
     *        files must hold, which a caller passes in place of the rules its match state carries.
     */
    public function buildSubfolderStructureQuery(string $parentPath, ?array $libraryIds, array $filterRules, ?MediaQueryState $contextState = null): BuiltQuery
    {
        $alloc = new SqlPlaceholderAllocator();
        $prefix = rtrim($parentPath, '/') . '/';

        // Derive JOIN dependencies from filter rules alone. There is no column projection or sort
        // joins needed, and no request-level reason to join anything (this query carries
        // neither a search term nor a media-type scope). A preset filtering on a
        // calculated field reaches this folder-structure query too, and its expression
        // references joins no group name implies, so the calc keys are resolved through
        // the same owner as everywhere else or the emitted SQL names an absent alias.
        $dependencies = MediaTableJoins::composeDependencies(
            [],
            MediaTableJoins::extractFilterRuleGroups($filterRules),
            MediaTableJoins::calculatedKeysFromFilterRules($filterRules),
            false,
            readsTitleDetails: MediaTableJoins::readsTitleDetails([], $filterRules),
        );

        $joinSql = MediaTableJoins::buildJoinSql($dependencies);
        $indexedBy = ($joinSql === '') ? ' INDEXED BY idx_media_files_sort_group_file_extension' : '';

        /** @var list<SqlFragment> $conditions */
        $conditions = [SqlFragment::raw('mf.deleted_at IS NULL')];
        // A range seek on the directory column. The strict '>' excludes a file at the
        // parent directory level itself. The comparison is BINARY, so it is case sensitive.
        // The `COLLATE NOCASE` in the column's generating expression does not reach the
        // column, which SQLite declares with the default collation, and the index keys it
        // BINARY too. A `COLLATE NOCASE` here, or the raw expression in place of the column,
        // stops the index match and turns this seek into a full SCAN.
        $lowName = $alloc->next();
        $highName = $alloc->next();
        $conditions[] = new SqlFragment(
            "mf.directory > {$lowName} AND mf.directory < {$highName}",
            [$lowName => [$prefix, SQLITE3_TEXT], $highName => [PathNormalizer::prefixRange($prefix)[1], SQLITE3_TEXT]],
        );

        if ($libraryIds !== null && $libraryIds !== []) {
            // Library ids are integers, so the list is inlined and no user string reaches
            // the SQL.
            $conditions[] = SqlFragment::raw('mf.library_id IN (' . implode(',', array_map('intval', $libraryIds)) . ')');
        }

        $filterConds = $this->filterConditionBuilder->buildFilterConditions($filterRules, $alloc);
        $conditions = array_merge($conditions, $filterConds);
        if ($contextState?->filterMembership !== null && $contextState->membershipMatchState !== null) {
            $conditions[] = $this->whereBuilder->membershipCondition($contextState->filterMembership, $contextState->membershipMatchState, $alloc);
        }

        $whereMerged = SqlFragment::merge(' AND ', ...$conditions);

        return new BuiltQuery(
            "SELECT mf.directory AS group_label, COUNT(1) AS cnt
                FROM media_files mf{$indexedBy}
                {$joinSql}"
            . ' WHERE ' . $whereMerged->sql
            . ' GROUP BY mf.directory ORDER BY group_label COLLATE NOCASE ASC',
            $whereMerged->bindings,
        );
    }

    /**
     * Asks whether the tree holds a folder at this path, one row back carrying
     * `is_indexed_folder`. A folder is indexed when a live file sits in it or anywhere below.
     *
     * It reads the rows and the index {@see self::buildSubfolderStructureQuery()} draws tree
     * folders from, so a folder the tree draws is a folder this finds. A file a scan retired
     * as missing carries `deleted_at`, and the tree draws no folder for it either. Both halves
     * are point seeks on `idx_media_files_sort_group_file_extension`, an equality on the
     * folder and a range on the folder plus the separator, so a sibling sharing the name's
     * start never matches.
     *
     * It takes no library filter. Whether a path is a folder does not depend on its library,
     * and a library condition the index does not hold turns the range into a walk over every
     * live row below the folder, 300 ms for the whole reference library when nothing matches.
     *
     * It carries `/* plan-audit-allow *\/` for the prefix range, as
     * {@see self::buildPathScopeShapeQuery()} does.
     */
    public function buildIndexedFolderQuery(string $folderPath): BuiltQuery
    {
        $alloc = new SqlPlaceholderAllocator();
        $pathName = $alloc->next();
        $lowName = $alloc->next();
        $highName = $alloc->next();
        [$low, $high] = PathNormalizer::prefixRange($folderPath);

        return new BuiltQuery(
            "SELECT /* plan-audit-allow */
                    EXISTS(SELECT 1 FROM media_files INDEXED BY idx_media_files_sort_group_file_extension
                           WHERE directory = {$pathName} AND deleted_at IS NULL)
                    OR EXISTS(SELECT 1 FROM media_files INDEXED BY idx_media_files_sort_group_file_extension
                           WHERE directory >= {$lowName} AND directory < {$highName}
                             AND deleted_at IS NULL) AS is_indexed_folder",
            [
                $pathName => [rtrim($folderPath, '/'), SQLITE3_TEXT],
                $lowName => [$low, SQLITE3_TEXT],
                $highName => [$high, SQLITE3_TEXT],
            ],
        );
    }
}
