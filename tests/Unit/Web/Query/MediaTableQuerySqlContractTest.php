<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\BuiltQuery;
use App\Core\Utils\Cast;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\Web\Models\MediaQueryState;
use App\Web\Query\FilterConditionBuilder;
use App\Web\Query\FlatSortPlanBuilder;
use App\Web\Query\FolderGroupQueryBuilder;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Query\TitleRelationFilterConditions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The /media table's SQL held as text: which index each shape forces, what it
 * orders by, how it casts a dynamic sort key, and that every placeholder it writes
 * is bound.
 *
 * ## Why the SQL string, and not only the rows
 *
 * The neighboring execution tests prove a query *runs* and *returns the right rows*.
 * That is a different question from the one this file asks. Every invariant below is a
 * performance decision. The plan the statement gets. And a query with the wrong plan
 * returns exactly the right rows, slowly. Three of the four have been production
 * incidents on this codebase (each is documented on the method it guards), and none of
 * them is observable from a result set:
 *
 *  - `INDEXED BY` is a hard constraint. Forcing a grouping index under a path scope
 *    forbids the path seek; forcing a sort index over a media-item semi-join forbids the
 *    seek the semi-join exists to provide. Dropping the hint from the folder COUNT gives
 *    the planner back a choice it gets wrong. All three are one missing substring.
 *  - The sort key decides the projection. `season_plus_episode` vs `volume_plus_entry`
 *    on one match arm is the difference between an INTEGER sort and a lexicographic one.
 *  - A dropped bind is silent until it is not. A placeholder written into the SQL with
 *    no entry in `bindings` fails at `prepare()`, on whichever request first reaches that
 *    branch. Which for a filter shape nothing routine exercises can be months later.
 *
 * So the assertions here are on `$query->sql` and `$query->bindings`. Where a hint is
 * asserted present, {@see FolderGroupIndexSelectionTest} separately proves SQLite can
 * honor it (a forced index the query cannot use fails the *prepare*); this file's job is
 * that the right hint is *chosen*, including the cases where the right choice is none.
 *
 * The rule and the measurements behind each choice live on
 * {@see \App\Web\Query\FolderGroupQueryBuilder::folderGroupIndexFor()} and
 * {@see \App\Web\Query\MediaTableIndexHints::buildIndexHint()}.
 */
final class MediaTableQuerySqlContractTest extends TestCase
{
    private MediaTableQueryBuilder $builder;
    private FolderGroupQueryBuilder $folderBuilder;

    protected function setUp(): void
    {
        $this->builder = new MediaTableQueryBuilder();
        $this->folderBuilder = new FolderGroupQueryBuilder();
    }

    /**
     * @param list<int> $libraryIds
     * @param array<int, array<string, mixed>> $filterRules
     */
    private function makeState(
        string $view = 'flat',
        string $sort = 'filename',
        string $path = '',
        bool $directChildrenOnly = false,
        string $q = '',
        string $type = 'all',
        array $libraryIds = [],
        array $filterRules = [],
        ?int $perPage = 200,
    ): MediaQueryState {
        $state = new MediaQueryState();
        $state->q = $q;
        $state->type = $type;
        $state->sort = $sort;
        $state->dir = 'asc';
        $state->page = 1;
        $state->perPage = $perPage;
        $state->view = $view;
        $state->path = $path;
        $state->activeLibraryIds = $libraryIds;
        $state->filterPresetId = null;
        $state->columnPresetId = null;
        $state->mode = 'paged';
        $state->filterRules = $filterRules;
        $state->directChildrenOnly = $directChildrenOnly;

        return $state;
    }

    // the folder COUNT's forced index

    /**
     * `buildCountQuery()` forces `idx_media_files_sort_group_file_extension` for a tree-view
     * direct-children count, the path range index for any other path scope, the library
     * index for a library scope, and the live count index for a count of the whole library.
     *
     * The group-dir equality is on `mf.directory`, and each of its three conditions
     * decides on its own, which is why they are asserted one at a time:
     *
     *  - no `directChildrenOnly`. The WHERE is a path *range*, which only
     *    `idx_media_files_path_range` seeks.
     *  - `path === ''`. The group-label condition is a no-op, so the count is a whole-library
     *    one.
     *  - a JOIN present. `INDEXED BY` would forbid the join's own seekable terms.
     *
     * {@see FlatScopeIndexSelectionTest} proves the scope hints plan as seeks.
     *
     * @param list<int> $libraryIds
     * @param array<int, array<string, mixed>> $filterRules
     */
    #[DataProvider('countQueryIndexProvider')]
    public function testTheCountQueryForcesTheIndexOfItsScope(
        bool $directChildrenOnly,
        string $path,
        array $libraryIds,
        array $filterRules,
        ?string $expectedIndex,
    ): void {
        $state = $this->makeState(
            view: 'folder',
            path: $path,
            directChildrenOnly: $directChildrenOnly,
            libraryIds: $libraryIds,
            filterRules: $filterRules,
        );

        $sql = $this->builder->buildCountQuery($state)->sql;

        if ($expectedIndex !== null) {
            self::assertStringContainsString('FROM media_files mf INDEXED BY ' . $expectedIndex, $sql);
            return;
        }

        self::assertStringNotContainsString(
            'INDEXED BY',
            $sql,
            'This shape must leave the planner alone, because a forced index would forbid its own seek.',
        );
    }

    /** @return array<string, array{0: bool, 1: string, 2: list<int>, 3: array<int, array<string, mixed>>, 4: string|null}> */
    public static function countQueryIndexProvider(): array
    {
        $joiningRule = [['source' => 'general', 'field' => 'duration', 'operator' => 'gt', 'values' => ['10']]];

        return [
            'direct children of a known folder, no joins' => [true, '/media/tv/Show', [], [], 'idx_media_files_sort_group_file_extension'],
            'direct children inside a library' => [true, '/media/tv/Show', [3], [], 'idx_media_files_sort_group_file_extension'],
            'no directChildrenOnly, so a path range' => [false, '/media/tv/Show', [], [], 'idx_media_files_path_range'],
            'a path range inside a library' => [false, '/media/tv/Show', [3], [], 'idx_media_files_path_range'],
            'a library alone' => [false, '', [3], [], 'idx_media_files_library_live'],
            'a library with a join' => [false, '', [3], $joiningRule, 'idx_media_files_library_live'],
            'no scope, so a whole-library live count' => [false, '', [], [], 'idx_media_files_sort_created_at'],
            'directChildrenOnly with no path, so the equality is a no-op' => [true, '', [], [], 'idx_media_files_sort_created_at'],
            'no scope with a join, so the hint would forbid its seek' => [false, '', [], $joiningRule, null],
            'a join present, so the hint would forbid its seek' => [true, '/media/tv/Show', [], $joiningRule, null],
        ];
    }

    /**
     * A flat page scoped to a library or a path seeks the scope rather than walking the
     * sort index, and the folder view keeps its directory-led sort index.
     *
     * @param list<int> $libraryIds
     */
    #[DataProvider('scopedDataQueryIndexProvider')]
    public function testAScopedFlatPageForcesTheIndexOfItsScope(
        string $view,
        string $path,
        array $libraryIds,
        ?int $taskResultJobId,
        string $expectedIndex,
    ): void {
        $state = $this->makeState(view: $view, sort: 'filename', path: $path, libraryIds: $libraryIds);
        $state->taskResultJobId = $taskResultJobId;

        $sql = $this->builder->buildDataQuery($state, ['file.filename'])->sql;

        self::assertStringContainsString('FROM media_files mf INDEXED BY ' . $expectedIndex, $sql);
    }

    /** @return array<string, array{0: string, 1: string, 2: list<int>, 3: int|null, 4: string}> */
    public static function scopedDataQueryIndexProvider(): array
    {
        return [
            'flat library'                   => ['flat', '', [3], null, 'idx_media_files_library_live'],
            'flat path'                      => ['flat', '/media/tv/Show', [], null, 'idx_media_files_path_range'],
            'flat path inside a library'     => ['flat', '/media/tv/Show/', [3], null, 'idx_media_files_path_range'],
            'folder library keeps its sort'  => ['folder', '', [3], null, 'idx_media_files_sort_group_filename'],
            'task results seek their own ids' => ['flat', '', [3], 42, 'idx_media_files_sort_filename'],
        ];
    }

    /** A filter that seeks media_files itself keeps the scope hint off, as it keeps the sort hint off. */
    public function testAMediaItemSemiJoinDropsTheScopeHint(): void
    {
        $rules = [['source' => 'people', 'field' => 'person', 'operator' => 'eq', 'values' => ['Tom Cruise']]];
        $state = $this->makeState(view: 'flat', sort: 'filename', libraryIds: [3], filterRules: $rules);

        $count = $this->builder->buildCountQuery($state)->sql;
        $data = $this->builder->buildDataQuery($state, ['file.filename'])->sql;

        self::assertStringContainsString(TitleRelationFilterConditions::MEDIA_ITEM_SEMI_JOIN_MARKER, $data);
        self::assertStringNotContainsString('INDEXED BY', $count);
        self::assertStringNotContainsString('INDEXED BY', $data);
    }

    /**
     * The hint reaches the emitted statement attached to `media_files`, not merely
     * present somewhere in it.
     *
     * `buildCountQuery()` assembles the FROM clause by concatenation, so "the string
     * `INDEXED BY …` appears" is satisfied by a build that has moved it in front of
     * `SELECT` or behind the JOIN. Either of which is not a hint at all. Pinning the
     * whole clause is what distinguishes the hint being *chosen* from it being *placed*.
     */
    public function testTheCountQueryPlacesTheHintOnMediaFilesRatherThanAnywhereInTheString(): void
    {
        $state = $this->makeState(view: 'folder', path: '/media/tv/Show', directChildrenOnly: true);

        $sql = $this->builder->buildCountQuery($state)->sql;

        self::assertMatchesRegularExpression(
            '/SELECT COUNT\(1\)\s+FROM media_files mf INDEXED BY idx_media_files_sort_group_file_extension\s+WHERE/',
            $sql,
            'The clause order SELECT → FROM … INDEXED BY → WHERE is the statement; a reshuffle is not.',
        );
    }

    // the data query's forced sort index

    /**
     * {@see \App\Web\Query\MediaTableIndexHints::buildIndexHint()}: the flat and folder views each
     * force the sort index for their own sort key, and the tree view's direct-children
     * fetch overrides one entry of the folder map.
     *
     * The hint is what lets `LIMIT` terminate early. Without it SQLite ignores the LIMIT
     * when costing sort-index against filter-index, reads every matching row and sorts in
     * a temp B-tree (benchmarked 200–700 ms against ~0.1–0.5 ms). So a sort key silently
     * dropped from one of the maps is a page that gets slower and stays correct.
     */
    #[DataProvider('dataQueryIndexHintProvider')]
    public function testEachViewForcesItsOwnSortIndex(
        string $view,
        string $sort,
        bool $directChildrenOnly,
        string $expectedIndex,
    ): void {
        $state = $this->makeState(
            view: $view,
            sort: $sort,
            path: $directChildrenOnly ? '/media/tv/Show' : '',
            directChildrenOnly: $directChildrenOnly,
        );

        $sql = $this->builder->buildDataQuery($state, ['file.filename'])->sql;

        self::assertStringContainsString('FROM media_files mf INDEXED BY ' . $expectedIndex, $sql);
    }

    /** @return array<string, array{0: string, 1: string, 2: bool, 3: string}> */
    public static function dataQueryIndexHintProvider(): array
    {
        return [
            // flat view. The seven keys the flat map declares
            'flat created_at'          => ['flat', 'created_at', false, 'idx_media_files_sort_created_at'],
            'flat filename'            => ['flat', 'filename', false, 'idx_media_files_sort_filename'],
            'flat size'                => ['flat', 'size', false, 'idx_media_files_sort_size'],
            'flat file.file_path'      => ['flat', 'file.file_path', false, 'idx_media_files_sort_file_path'],
            'flat file.file_extension' => ['flat', 'file.file_extension', false, 'idx_media_files_sort_file_extension'],
            'flat file.created_at'     => ['flat', 'file.created_at', false, 'idx_media_files_sort_created_at'],
            'flat file.file_mtime'     => ['flat', 'file.file_mtime', false, 'idx_media_files_sort_file_mtime'],

            // folder view. The same keys against the group-prefixed indexes
            'folder created_at'          => ['folder', 'created_at', false, 'idx_media_files_sort_group_created_at'],
            'folder filename'            => ['folder', 'filename', false, 'idx_media_files_sort_group_filename'],
            'folder size'                => ['folder', 'size', false, 'idx_media_files_sort_group_size'],
            'folder file.file_mtime'     => ['folder', 'file.file_mtime', false, 'idx_media_files_sort_group_file_mtime'],
            'folder file.file_extension' => ['folder', 'file.file_extension', false, 'idx_media_files_sort_group_file_extension'],
            'folder file.created_at'     => ['folder', 'file.created_at', false, 'idx_media_files_sort_group_created_at'],
            // file_path in folder view keeps the FLAT index: the directory prefix is
            // implicit in a path ordering, so the group-prefixed index buys nothing.
            'folder file.file_path'      => ['folder', 'file.file_path', false, 'idx_media_files_sort_file_path'],

            // tree view. The folder map, plus the one documented override
            'tree filename'       => ['tree', 'filename', true, 'idx_media_files_sort_group_filename'],
            'tree size'           => ['tree', 'size', true, 'idx_media_files_sort_group_size'],
            'tree created_at'     => ['tree', 'created_at', true, 'idx_media_files_sort_group_created_at'],
            // NOT idx_media_files_sort_file_path: that index is keyed on file_path
            // alone and cannot seek an equality on the dir expression, which is what the
            // tree's WHERE is. Forcing it made SQLite SCAN (~200 ms vs <1 ms on 400K rows).
            'tree file.file_path' => ['tree', 'file.file_path', true, 'idx_media_files_sort_group_file_extension'],
        ];
    }

    /**
     * The three conditions `$commonOk` holds, each defeating the hint on its own.
     *
     * These are not redundancy. A search query or a type filter reduces the result set
     * enough that the filter index legitimately wins, and a type filter additionally needs
     * a `media_items` JOIN the sort index cannot serve; a path scope puts a range on
     * `file_path` that the sort index would forbid seeking. Collapse the conjunction to a
     * disjunction. One mutation. And the hint is applied to all three of the shapes it
     * was written to stay out of.
     */
    #[DataProvider('commonOkDefeatProvider')]
    public function testASearchATypeFilterOrAPathScopeEachDropsTheSortIndexOnItsOwn(
        string $q,
        string $type,
        string $path,
    ): void {
        $state = $this->makeState(view: 'flat', sort: 'filename', path: $path, q: $q, type: $type);

        $sql = $this->builder->buildDataQuery($state, ['file.filename'])->sql;

        self::assertStringNotContainsString(
            'INDEXED BY idx_media_files_sort_filename',
            $sql,
            'The sort index must not be forced over a term the query can seek instead.',
        );
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function commonOkDefeatProvider(): array
    {
        return [
            'a search query'  => ['brooklyn', 'all', ''],
            'a type filter'   => ['', 'episode', ''],
            'a path scope'    => ['', 'all', '/media/tv/Show/'],
        ];
    }

    /**
     * The tree branch's own four conditions, each defeating it on its own.
     *
     * `directChildrenOnly` without a path is the live one: the group-label equality is a
     * no-op, so the folder sort index would be forced over a query with nothing to seek.
     * The other three mirror `$commonOk` and are here because the tree branch spells them
     * out again rather than reusing it. Two copies of a rule can disagree.
     */
    #[DataProvider('treeBranchDefeatProvider')]
    public function testEachTreeBranchConditionDropsTheHintOnItsOwn(
        bool $directChildrenOnly,
        string $path,
        string $q,
        string $type,
    ): void {
        $state = $this->makeState(
            view: 'tree',
            sort: 'filename',
            path: $path,
            directChildrenOnly: $directChildrenOnly,
            q: $q,
            type: $type,
        );

        $sql = $this->builder->buildDataQuery($state, ['file.filename'])->sql;

        self::assertStringNotContainsString('INDEXED BY', $sql);
    }

    /** @return array<string, array{0: bool, 1: string, 2: string, 3: string}> */
    public static function treeBranchDefeatProvider(): array
    {
        return [
            'not a direct-children fetch' => [false, '/media/tv/Show', '', 'all'],
            'no path — the equality is a no-op' => [true, '', '', 'all'],
            'a search query' => [true, '/media/tv/Show', 'brooklyn', 'all'],
            'a type filter'  => [true, '/media/tv/Show', '', 'episode'],
        ];
    }

    /**
     * A sort key on a joined table gets no hint, in any view.
     *
     * `duration` lives on `mediainfo_general_tracks` and `title` on `media_titles`; no index on
     * `media_files` can satisfy either ORDER BY, so forcing one would cost the planner its
     * own choice and buy nothing. This is the case the maps express by *omission*, which
     * is the easiest kind of rule to break by adding an entry.
     */
    #[DataProvider('unhintedSortProvider')]
    public function testASortOnAJoinedTableIsLeftToThePlanner(string $view, string $sort): void
    {
        $state = $this->makeState(view: $view, sort: $sort);

        $sql = $this->builder->buildDataQuery($state, ['file.filename'])->sql;

        self::assertStringNotContainsString('INDEXED BY', $sql);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function unhintedSortProvider(): array
    {
        return [
            'flat duration'   => ['flat', 'duration'],
            'flat title'      => ['flat', 'title'],
            'folder duration' => ['folder', 'duration'],
            'folder title'    => ['folder', 'title'],
        ];
    }

    // ORDER BY

    /**
     * Every sort key the ID-subquery pagination path accepts, and the expression it
     * orders by.
     *
     * The nine keys on {@see MediaTableQueryBuilder::canUseIdSubqueryPagination()}'s
     * allowlist are exactly the ones the *subquery* can resolve, so each has to name a
     * column reachable from inside it. A key whose arm is deleted falls to the default and
     * silently orders by `mf.file_path`. The same rows, a different page.
     *
     * `COLLATE NOCASE` is part of the expression, not decoration: the partial sort indexes
     * are declared with it, and an ORDER BY that omits it cannot use them.
     */
    #[DataProvider('idSubqueryOrderProvider')]
    public function testThePagedIdSubqueryOrdersByTheColumnItsSortKeyNames(
        string $sort,
        string $expectedExpression,
    ): void {
        $state = $this->makeState(view: 'flat', sort: $sort);

        $sql = $this->builder->buildDataQuery($state, ['file.filename'])->sql;

        self::assertStringContainsString(
            'ORDER BY ' . $expectedExpression . ' ASC, mf.id DESC LIMIT 200 OFFSET 0)',
            $sql,
            'The ID subquery must order by the expression its sort key names.',
        );
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function idSubqueryOrderProvider(): array
    {
        return [
            'filename'            => ['filename', 'mf.filename COLLATE NOCASE'],
            'size'                => ['size', 'mf.file_size'],
            'duration'            => ['duration', 'mg.duration'],
            'title'               => ['title', 'mt.title COLLATE NOCASE'],
            'created_at'          => ['created_at', 'mf.created_at'],
            'file.file_path'      => ['file.file_path', 'mf.file_path'],
            'file.file_extension' => ['file.file_extension', 'mf.file_extension COLLATE NOCASE'],
            'file.created_at'     => ['file.created_at', 'mf.created_at'],
            'file.file_mtime'     => ['file.file_mtime', 'mf.file_mtime'],
        ];
    }

    /**
     * The outer ORDER BY names the same expressions, and in folder view it is preceded by
     * the group ordering.
     *
     * Two ORDER BY builders carry the same nine-arm map. The subquery's and the outer
     * one's. So each needs its own assertion; a key dropped from one of them is invisible
     * to a test that only reads the other.
     */
    #[DataProvider('outerOrderProvider')]
    public function testTheOuterOrderByNamesTheSameExpressions(
        string $view,
        string $sort,
        string $expectedOrderBy,
    ): void {
        // perPage null: no ID subquery, so the ORDER BY in the statement is the outer one.
        $state = $this->makeState(view: $view, sort: $sort, perPage: null);

        $sql = $this->builder->buildDataQuery($state, ['file.filename'])->sql;

        self::assertStringContainsString('ORDER BY ' . $expectedOrderBy, $sql);
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function outerOrderProvider(): array
    {
        return [
            'flat filename'   => ['flat', 'filename', 'mf.filename COLLATE NOCASE ASC, mf.id DESC'],
            'flat size'       => ['flat', 'size', 'mf.file_size ASC, mf.id DESC'],
            'flat duration'   => ['flat', 'duration', 'mg.duration ASC, mf.id DESC'],
            'flat title'      => ['flat', 'title', 'mt.title COLLATE NOCASE ASC, mf.id DESC'],
            'flat created_at' => ['flat', 'created_at', 'mf.created_at ASC, mf.id DESC'],
            'flat file_path'  => ['flat', 'file.file_path', 'mf.file_path ASC, mf.id DESC'],
            'flat extension'  => ['flat', 'file.file_extension', 'mf.file_extension COLLATE NOCASE ASC, mf.id DESC'],
            'flat file_mtime' => ['flat', 'file.file_mtime', 'mf.file_mtime ASC, mf.id DESC'],
            // Folder view orders groups first, then the user's key inside each group.
            'folder filename' => ['folder', 'filename', 'group_label COLLATE NOCASE ASC, group_label ASC, mf.filename COLLATE NOCASE ASC, mf.id DESC'],
        ];
    }

    /**
     * The id tiebreak reverses with the direction, because the partial sort indexes are
     * declared `(col ASC, id DESC)`.
     *
     * A forward scan of such an index yields `(col ASC, id DESC)` and a backward scan
     * `(col DESC, id ASC)`. Pinning the tiebreak to one direction makes the descending
     * page load every row in the dominant group into a temp B-tree to re-sort by id. The
     * 3–5 second DESC regressions this tiebreak was added to end.
     */
    public function testTheIdTiebreakFollowsTheScanDirection(): void
    {
        $ascending = $this->makeState(view: 'flat', sort: 'filename', perPage: null);
        $descending = $this->makeState(view: 'flat', sort: 'filename', perPage: null);
        $descending->dir = 'desc';

        self::assertStringContainsString(
            'ORDER BY mf.filename COLLATE NOCASE ASC, mf.id DESC',
            $this->builder->buildDataQuery($ascending, ['file.filename'])->sql,
        );
        self::assertStringContainsString(
            'ORDER BY mf.filename COLLATE NOCASE DESC, mf.id ASC',
            $this->builder->buildDataQuery($descending, ['file.filename'])->sql,
        );
    }

    // the dynamic sort cast

    /**
     * A catalog column sorted through the dynamic path is cast by its display type,
     * and every type the catalog can declare has to land in the right one of the three
     * buckets. An empty value stays NULL, so it sorts after every value in both directions
     * rather than as 0 or as empty text.
     *
     * The row key holds whatever the SELECT expression produced. SQLite has no declared
     * type for it. So the ORDER BY is where numeric ordering is decided. A numeric type
     * that falls to the default is sorted lexicographically: 1002 before 201, S01E02
     * before S02E01, with nothing to see but a wrongly-ordered page.
     *
     * The provider is derived from the catalog rather than hand-listed, so a display type
     * added there without an arm here fails this test instead of shipping.
     */
    #[DataProvider('dynamicSortCastProvider')]
    public function testEachDisplayTypeIsSortedInItsOwnDomain(string $sortKey, string $expectedCast): void
    {
        $state = $this->makeState(view: 'flat', sort: $sortKey, perPage: null);

        $sql = $this->builder->buildDataQuery($state, [])->sql;

        self::assertStringContainsString('ORDER BY ' . $expectedCast, $sql);
    }

    /**
     * One column per display type the catalog declares, paired with the cast its values
     * need. Built from the catalog so the set cannot go stale.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function dynamicSortCastProvider(): array
    {
        $numericReal = ['bytes', 'seconds', 'fps', 'unix_timestamp', 'ratio', 'bitrate', 'decimal', 'volume_plus_entry'];
        $numericInt = ['boolean', 'integer'];

        $cases = [];
        $seen = [];

        foreach (MediaColumnReferenceCatalog::columns() as $column) {
            $sortKey = Cast::toString($column['sort_key'] ?? '');
            $rowKey = Cast::toString($column['row_key'] ?? '');
            $display = is_array($column['display'] ?? null) ? $column['display'] : [];
            $type = Cast::toString($display['type'] ?? 'text');

            // Only the dynamic path is under test: a sort key the static map in
            // buildOrderBy() answers never reaches buildDynamicSortExpression().
            if ($sortKey === '' || $rowKey === '' || isset($seen[$type])) {
                continue;
            }
            // Multi-track columns are excluded from the SELECT and deliberately
            // unsortable. ResolveSortColumnMeta() returns null for them, so they
            // never reach the cast at all (their value is a ' | '-joined multi).
            if (MediaColumnReferenceCatalog::partitionMultiTrackKeys([Cast::toString($column['key'] ?? '')])['other'] === []) {
                continue;
            }
            if (in_array($sortKey, [
                'filename', 'size', 'duration', 'title', 'created_at',
                'file.file_path', 'file.file_extension', 'file.file_type', 'file.created_at', 'file.file_mtime',
            ], true)) {
                continue;
            }

            $seen[$type] = true;

            $quoted = '"' . $rowKey . '"';
            $cast = match (true) {
                in_array($type, $numericReal, true) => "CAST(NULLIF({$quoted}, '') AS REAL)",
                in_array($type, $numericInt, true)  => "CAST(NULLIF({$quoted}, '') AS INTEGER)",
                default                             => "NULLIF(CAST({$quoted} AS TEXT), '') COLLATE NOCASE",
            };

            $cases[$type . ' (' . $sortKey . ')'] = [$sortKey, $cast];
        }

        return $cases;
    }

    /**
     * The packed volume/entry ordinal is a REAL sort, because an episode past 999 is a
     * fraction, named by the vocabulary the catalog actually uses.
     *
     * Spelled out beside the derived provider above because this arm is the one that was
     * wrong: the V21 volume/entry rename moved the display type to `volume_plus_entry`
     * while the match arm kept saying `season_plus_episode`, so the column fell to the
     * default and sorted `1002` before `201`. S01E02 before S02E01. For as long as the
     * rename had been in.
     */
    public function testThePackedVolumeAndEntryOrdinalSortsAsANumber(): void
    {
        $state = $this->makeState(view: 'flat', sort: 'entry.volume_plus_entry', perPage: null);

        $sql = $this->builder->buildDataQuery($state, [])->sql;

        self::assertStringContainsString(
            "ORDER BY CAST(NULLIF(\"col_entry_volume_plus_entry\", '') AS REAL) ASC NULLS LAST",
            $sql,
            'The packed ordinal is a number; sorting it as text reorders the seasons.',
        );
    }

    /** An unrecognized sort key falls back to the file path rather than emitting nothing. */
    public function testAnUnknownSortKeyFallsBackToTheFilePath(): void
    {
        $state = $this->makeState(view: 'flat', sort: 'no.such_column', perPage: null);

        $sql = $this->builder->buildDataQuery($state, [])->sql;

        self::assertStringContainsString('ORDER BY mf.file_path ASC', $sql);
    }

    // bound parameters

    /**
     * Every placeholder the SQL writes has a binding, and every binding names a
     * placeholder the SQL writes.
     *
     * Both directions matter and they fail differently. A placeholder with no binding is
     * an SQLite error at `prepare()`. The page 500s, but only on the request that first
     * reaches that branch. A binding with no placeholder is *silent*: the value is simply
     * not applied, and the statement runs with whatever the query means without it, which
     * for a filter is "no filter". The second is the shape that has bitten
     * {@see \App\MediaInfo\Database\MediaInfoRepository} before.
     *
     * Named build methods are exercised across a spread of shapes rather than one, because
     * the allocator threads through the private condition builders and a build that calls
     * `buildWhere()` twice (the ID-subquery path) unions two sets of bindings. The case
     * where a collision would drop one.
     *
     * @param array<int, array<string, mixed>> $filterRules
     */
    #[DataProvider('placeholderParityProvider')]
    public function testEveryPlaceholderIsBoundAndEveryBindingIsUsed(
        string $method,
        string $view,
        string $sort,
        string $path,
        bool $directChildrenOnly,
        array $filterRules,
        ?int $perPage,
    ): void {
        $state = $this->makeState(
            view: $view,
            sort: $sort,
            path: $path,
            directChildrenOnly: $directChildrenOnly,
            libraryIds: [3, 7],
            filterRules: $filterRules,
            perPage: $perPage,
        );

        $query = $this->buildBy($method, $state);

        preg_match_all('/:v\d+/', $query->sql, $matches);
        $inSql = array_values(array_unique($matches[0]));
        $bound = array_keys($query->bindings);

        sort($inSql);
        sort($bound);

        self::assertSame(
            $inSql,
            $bound,
            $method . ': the placeholders written into the SQL and the bindings supplied must be the same set.',
        );
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: bool,
     *                             5: array<int, array<string, mixed>>, 6: int|null}>
     */
    public static function placeholderParityProvider(): array
    {
        $textRule = [['source' => 'file', 'field' => 'filename', 'operator' => 'contains', 'values' => ["O'Brien 50%"]]];
        $numericRule = [['source' => 'file', 'field' => 'file_size', 'operator' => 'gt', 'values' => ['1gb']]];
        $joinRule = [['source' => 'general', 'field' => 'duration', 'operator' => 'lt', 'values' => ['30m']]];
        $peopleRule = [['source' => 'people', 'field' => 'actor', 'operator' => 'contains', 'values' => ['Falk']]];
        $multiTrack = [['source' => 'audio', 'field' => 'language_normalized', 'operator' => 'eq', 'values' => ['en']]];
        $mixed = [...$textRule, ...$numericRule, ...$joinRule];

        $shapes = [
            // method, view, sort, path, directChildren, rules, perPage
            'data flat paged'        => ['buildDataQuery', 'flat', 'filename', '', false, $mixed, 200],
            'data flat unpaged'      => ['buildDataQuery', 'flat', 'filename', '', false, $mixed, null],
            'data flat people'       => ['buildDataQuery', 'flat', 'filename', '', false, $peopleRule, 200],
            'data flat multi-track'  => ['buildDataQuery', 'flat', 'filename', '', false, $multiTrack, 200],
            'data folder scoped'     => ['buildDataQuery', 'folder', 'filename', '/media/tv/', false, $textRule, 200],
            'data tree children'     => ['buildDataQuery', 'tree', 'filename', '/media/tv/Show', true, $textRule, 200],
            'data dynamic sort'      => ['buildDataQuery', 'flat', 'entry.volume_plus_entry', '', false, $mixed, 200],
            'count scoped'           => ['buildCountQuery', 'folder', 'filename', '/media/tv/Show', true, $mixed, 200],
            'count people'           => ['buildCountQuery', 'flat', 'filename', '', false, $peopleRule, 200],
            'group structure'        => ['buildGroupStructureQuery', 'folder', 'filename', '/media/tv/', false, $mixed, 200],
            'group count'            => ['buildGroupCountQuery', 'folder', 'filename', '/media/tv/', false, $mixed, 200],
            'all ids'                => ['buildAllIdsQuery', 'flat', 'filename', '/media/tv/', false, $mixed, 200],
            'folder slice'           => ['buildFolderSliceQuery', 'folder', 'filename', '/media/tv/', false, $mixed, 200],
            'single row'             => ['buildSingleRowQuery', 'flat', 'filename', '', false, [], 200],
            'selection count'        => ['buildSelectionCountQuery', 'flat', 'filename', '', false, $textRule, 200],
            'path scope shape'       => ['buildPathScopeShapeQuery', 'folder', 'filename', '/media/tv/Show', false, [], 200],
            'subfolder structure'    => ['buildSubfolderStructureQuery', 'folder', 'filename', '/media/tv/', false, $textRule, 200],
        ];

        return $shapes;
    }

    /**
     * The build methods do not share one signature, so the parity provider names them and
     * this resolves each to a {@see BuiltQuery}. The three that take extra arguments are
     * given values that make them do their work rather than short-circuit. A shape query
     * with no path returns null, and a selection count with neither files nor folders is a
     * documented no-op.
     */
    private function buildBy(string $method, MediaQueryState $state): BuiltQuery
    {
        $columns = ['file.filename', 'entry.volume_plus_entry'];

        return match ($method) {
            'buildDataQuery' => $this->builder->buildDataQuery($state, $columns),
            'buildCountQuery' => $this->builder->buildCountQuery($state, $columns),
            'buildGroupStructureQuery' => $this->folderBuilder->buildGroupStructureQuery($state, $columns),
            'buildGroupCountQuery' => $this->folderBuilder->buildGroupCountQuery($state, $columns),
            'buildAllIdsQuery' => $this->builder->buildAllIdsQuery($state),
            'buildSingleRowQuery' => $this->builder->buildSingleRowQuery(42, $columns),
            'buildSelectionCountQuery' => $this->builder->buildSelectionCountQuery(
                $state,
                [11, 12],
                ['/media/tv/Show', "/media/tv/O'Brien"],
            ),
            'buildPathScopeShapeQuery' => $this->shapeQuery($state),
            'buildSubfolderStructureQuery' => $this->folderBuilder->buildSubfolderStructureQuery(
                '/media/tv/',
                [3, 7],
                $state->filterRules,
            ),
            'buildFolderSliceQuery' => $this->builder
                ->buildFolderSliceQuery($state, $columns)
                ->forDirectory('/media/tv/Show', 0, 50),
            default => self::fail('Unmapped build method ' . $method),
        };
    }

    private function shapeQuery(MediaQueryState $state): BuiltQuery
    {
        $shape = $this->folderBuilder->buildPathScopeShapeQuery($state);
        self::assertNotNull($shape, 'An unslashed path scope that is not direct-children must produce a shape query.');

        return $shape;
    }

    /**
     * The folder-slice template rebinds without rewriting: one statement, one prepare, one
     * statement-cache entry for a whole page of directories.
     *
     * The point of the template is that LIMIT and OFFSET are *bound*. They used to be
     * interpolated, so each of a page's ~17 directories produced a different 3 KB statement
     * that was prepared once and cached. Evicting genuinely hot statements out of a
     * 128-entry cache and getting nothing reusable back.
     */
    public function testEveryDirectoryOnAPageSharesOneSliceStatement(): void
    {
        $state = $this->makeState(view: 'folder', path: '/media/tv/');
        $template = $this->builder->buildFolderSliceQuery($state, ['file.filename']);

        $first = $template->forDirectory('/media/tv/Alpha', 0, 50);
        $second = $template->forDirectory('/media/tv/Beta', 50, 25);

        self::assertSame($first->sql, $second->sql, 'The SQL text must not vary per directory.');
        self::assertNotSame($first->bindings, $second->bindings, 'Only the bindings may vary.');
        self::assertStringNotContainsString(' LIMIT 50', $template->sql, 'LIMIT is bound, not written in.');
        self::assertStringNotContainsString(' OFFSET 50', $template->sql, 'OFFSET is bound, not written in.');
    }

    /**
     * A materialized filter set is a seekable term on `media_files` itself, so the sort
     * index must not be forced over it.
     *
     * `INDEXED BY` is a hard constraint, not a preference: leaving it in place here would
     * make the planner scan the whole sort index and test membership per row, which is
     * exactly the walk the set was read to avoid. The existing rule for the media-item
     * semi-join is the same rule, and it is stated twice in the builder. Once for the
     * flat sort index and once for the folder one. So both are checked.
     */
    public function testAMaterializedFilterSetDropsTheForcedSortIndex(): void
    {
        $rules = [[
            'source' => 'emby_entry', 'field' => 'has_intro_marker',
            'operator' => 'eq', 'values' => ['1'], 'connector' => 'and', 'enabled' => true,
        ]];
        $sources = (new FilterConditionBuilder())->collectFilterSetSources($rules);
        self::assertCount(1, $sources);

        $flat = $this->makeState(view: 'flat', sort: 'filename', filterRules: $rules);
        self::assertStringContainsString(
            'INDEXED BY idx_media_files_sort_filename',
            $this->builder->buildDataQuery($flat, ['file.filename'])->sql,
            'the correlated form still wants the sort index',
        );

        $flat->materializedFilterSets = [$sources[0]->fingerprint => 'tbr_filter_set_media_item_id_0'];
        $withSet = $this->builder->buildDataQuery($flat, ['file.filename'])->sql;
        self::assertStringContainsString('tbr_filter_set_media_item_id_0', $withSet);
        self::assertStringNotContainsString('INDEXED BY idx_media_files_sort_filename', $withSet);

        $folder = $this->makeState(view: 'folder', sort: 'filename', filterRules: $rules);
        $folder->materializedFilterSets = [$sources[0]->fingerprint => 'tbr_filter_set_media_item_id_0'];
        self::assertStringNotContainsString(
            'INDEXED BY idx_media_files_sort_group_file_extension',
            $this->folderBuilder->buildGroupCountQuery($folder, ['file.filename'])->sql,
        );
    }

    public function testTheFlatSortKeyWalkDeclinesSelectiveScopes(): void
    {
        $base = $this->makeState(sort: 'title.release_year');
        self::assertNotNull(FlatSortPlanBuilder::buildFlatSortPlan($base));

        $states = [
            $this->makeState(sort: 'title.release_year', path: '/media/tv/'),
            $this->makeState(sort: 'title.release_year', libraryIds: [3]),
            $this->makeState(sort: 'title.release_year', q: 'needle'),
            $this->makeState(sort: 'title.release_year', type: 'episode'),
            $this->makeState(sort: 'title.release_year', filterRules: [[
                'source' => 'file', 'field' => 'filename', 'operator' => 'contains', 'values' => ['needle'],
            ]]),
            $this->makeState(view: 'folder', sort: 'title.release_year'),
            $this->makeState(sort: 'title.release_year', perPage: null),
        ];
        $withSet = $this->makeState(sort: 'title.release_year');
        $withSet->materializedFilterSets = ['filter' => 'tbr_filter_set_media_item_id_0'];
        $states[] = $withSet;
        $workFolder = $this->makeState(sort: 'title.release_year');
        $workFolder->workFolderId = 7;
        $states[] = $workFolder;

        foreach ($states as $state) {
            self::assertNull(FlatSortPlanBuilder::buildFlatSortPlan($state));
        }

        // Hidden work folders are not a scope. The walk applies them to each page it reads.
        $hidden = $this->makeState(sort: 'title.release_year');
        $hidden->hiddenLibraryIds = [7];
        self::assertNotNull(FlatSortPlanBuilder::buildFlatSortPlan($hidden));
    }

    public function testAMultiTrackKeyOrdersByItsTracksWithoutTheFilePathIndex(): void
    {
        $state = $this->makeState(sort: 'video.format');
        $sql = $this->builder->buildDataQuery($state, ['file.filename'])->sql;

        self::assertNull(FlatSortPlanBuilder::buildFlatSortPlan($state));
        self::assertStringNotContainsString('INDEXED BY idx_media_files_sort_file_path', $sql);
        self::assertStringNotContainsString('ORDER BY mf.file_path', $sql);
        self::assertStringContainsString('FROM mediainfo_video_tracks sort_track', $sql);
    }

    // natural sorting

    /**
     * With natural sorting on, every text key compares through the natural collation in
     * both ORDER BY builders, and a numeric key keeps its own domain and its sort index.
     */
    #[DataProvider('naturalOrderProvider')]
    public function testNaturalSortingNamesItsCollationOnEveryTextKey(string $sort, string $expectedExpression): void
    {
        $paged = $this->makeState(sort: $sort);
        $paged->naturalSort = true;
        $unpaged = $this->makeState(sort: $sort, perPage: null);
        $unpaged->naturalSort = true;

        self::assertStringContainsString(
            'ORDER BY ' . $expectedExpression . ' ASC, mf.id DESC LIMIT 200 OFFSET 0)',
            $this->builder->buildDataQuery($paged, ['file.filename'])->sql,
        );
        self::assertStringContainsString(
            'ORDER BY ' . $expectedExpression . ' ASC, mf.id DESC',
            $this->builder->buildDataQuery($unpaged, ['file.filename'])->sql,
        );
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function naturalOrderProvider(): array
    {
        return [
            'filename'            => ['filename', 'mf.filename COLLATE NATSORT'],
            'title'               => ['title', 'mt.title COLLATE NATSORT'],
            'file.file_path'      => ['file.file_path', 'mf.file_path COLLATE NATSORT'],
            'file.file_extension' => ['file.file_extension', 'mf.file_extension COLLATE NATSORT'],
            'size'                => ['size', 'mf.file_size'],
            'file.file_mtime'     => ['file.file_mtime', 'mf.file_mtime'],
        ];
    }

    /**
     * No index is built on the natural collation, so a natural sort forces no sort index,
     * while a numeric key keeps its own. A path scope keeps its seek and a tree-view folder
     * seeks its directory.
     */
    public function testNaturalSortingDropsOnlyTheSortIndexesItCannotRead(): void
    {
        $hint = function (string $view, string $sort, string $path = '', bool $directChildrenOnly = false): string {
            $state = $this->makeState(view: $view, sort: $sort, path: $path, directChildrenOnly: $directChildrenOnly);
            $state->naturalSort = true;

            return $this->builder->buildDataQuery($state, ['file.filename'])->sql;
        };

        self::assertStringNotContainsString('INDEXED BY', $hint('flat', 'filename'));
        self::assertStringNotContainsString('INDEXED BY', $hint('flat', 'file.file_path'));
        self::assertStringNotContainsString('INDEXED BY', $hint('folder', 'size'));
        self::assertStringContainsString('INDEXED BY idx_media_files_sort_size', $hint('flat', 'size'));
        self::assertStringContainsString('INDEXED BY idx_media_files_path_range', $hint('flat', 'filename', '/media/tv/Show/'));
        self::assertStringContainsString('INDEXED BY idx_media_files_sort_group_file_extension', $hint('tree', 'filename', '/media/tv/Show', true));
    }

    /** Folder view orders its groups, and the rows that span them, by the same collation. */
    public function testNaturalSortingOrdersTheFolderGroupsByTheSameCollation(): void
    {
        $state = $this->makeState(view: 'folder', sort: 'size', perPage: null);
        self::assertStringEndsWith('ORDER BY group_label COLLATE NOCASE ASC', $this->folderBuilder->buildGroupStructureQuery($state)->sql);

        $state->naturalSort = true;
        self::assertStringEndsWith('ORDER BY group_label COLLATE NATSORT ASC', $this->folderBuilder->buildGroupStructureQuery($state)->sql);
        self::assertStringContainsString(
            'ORDER BY group_label COLLATE NATSORT ASC, group_label COLLATE NOCASE ASC, group_label ASC, mf.file_size ASC',
            $this->builder->buildDataQuery($state, ['file.filename'])->sql,
        );
    }

    /** The flat key walk reads in index order, so it declines a natural text key and keeps a numeric one. */
    public function testTheFlatSortKeyWalkDeclinesANaturalTextKey(): void
    {
        $text = $this->makeState(sort: 'title.studio');
        self::assertNotNull(FlatSortPlanBuilder::buildFlatSortPlan($text));
        $text->naturalSort = true;
        self::assertNull(FlatSortPlanBuilder::buildFlatSortPlan($text));

        $numeric = $this->makeState(sort: 'title.release_year');
        $numeric->naturalSort = true;
        self::assertNotNull(FlatSortPlanBuilder::buildFlatSortPlan($numeric));
    }
}
