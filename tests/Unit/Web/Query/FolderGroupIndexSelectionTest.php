<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Config\SettingsRegistry;
use App\Core\Database\BuiltQuery;
use App\Core\Database\SqliteConnection;
use App\Core\Utils\RowCast;
use App\MediaTable\Presets\AdditionalFiles;
use App\Web\Models\MediaQueryState;
use App\Web\Query\FilterConditionBuilder;
use App\Web\Query\FilterMembership;
use App\Web\Query\FolderGroupQueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which index the folder-grouping queries force, and. More importantly. That the
 * forced index is one SQLite can actually honor.
 *
 * `INDEXED BY` is a hard constraint: name an index the query cannot use and SQLite
 * fails the *prepare* with "no query solution", turning a performance hint into a
 * broken page. So every case here executes the generated SQL against a real table
 * carrying the real index definitions, and reads back the query plan, rather than
 * only asserting on the SQL string.
 *
 * The selection rule and the measurements behind it are documented on
 * {@see \App\Web\Query\FolderGroupQueryBuilder::folderGroupIndexFor()}.
 */
final class FolderGroupIndexSelectionTest extends TestCase
{
    private const string BY_LIBRARY = 'idx_media_files_group_dir_by_library';
    private const string GLOBAL_SORTED = 'idx_media_files_group_dir_sorted';
    private const string PATH_RANGE = 'idx_media_files_path_range';
    private const string EXTENSION = 'idx_media_files_sort_file_extension';

    /** A plan that holds every group before the first. One group's folder names may use a temp B-tree. */
    private const string SORTS = '/TEMP B-TREE FOR (?:GROUP|ORDER) BY/';

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec(
            'CREATE TABLE media_files (
                id INTEGER PRIMARY KEY,
                library_id INTEGER,
                file_path TEXT,
                filename TEXT,
                directory TEXT,
                created_at TEXT,
                file_mtime INTEGER,
                file_size INTEGER,
                file_extension TEXT,
                media_item_id INTEGER,
                deleted_at TEXT
            )',
        );
        // The real definitions, copied from CurrentSchema. A divergence here would make
        // this suite pass against indexes production does not have.
        $this->db->exec(
            "CREATE INDEX idx_media_files_group_dir_sorted ON media_files(COALESCE(substr(file_path, 1, length(file_path) - length(filename) - 1), '') COLLATE NOCASE) WHERE deleted_at IS NULL",
        );
        $this->db->exec(
            "CREATE INDEX idx_media_files_group_dir_by_library ON media_files(library_id, COALESCE(substr(file_path, 1, length(file_path) - length(filename) - 1), '') COLLATE NOCASE) WHERE deleted_at IS NULL",
        );
        $this->db->exec('CREATE INDEX idx_media_files_sort_group_file_extension ON media_files(directory, file_extension COLLATE NOCASE, id DESC) WHERE deleted_at IS NULL');
        // Unconditional (not partial) in CurrentSchema, which is why it can be forced under
        // every path-scope shape buildWhere() emits.
        $this->db->exec('CREATE INDEX idx_media_files_path_range ON media_files(file_path)');

        $this->db->exec(
            "INSERT INTO media_files (id, library_id, file_path, filename, directory, deleted_at) VALUES
                (1, 10, '/media/tv/Show/s01e01.mkv', 's01e01.mkv', '/media/tv/Show', NULL),
                (2, 10, '/media/tv/Show/s01e02.mkv', 's01e02.mkv', '/media/tv/Show', NULL),
                (3, 11, '/media/film/Movie/movie.mkv', 'movie.mkv', '/media/film/Movie', NULL)",
        );

        // A third library holds the path-scope fixtures, so the library-scoped cases above
        // keep their exact row counts. Each row stands for one way the directory band could
        // be wrong: a sibling sharing the prefix, a case-different directory, a file sitting
        // directly in the scope, a path that is both a file and a directory, and a
        // soft-deleted file that must not read as a live one.
        //
        // The band collates NOCASE and the `file_path` range does not, so the siblings
        // straddle the range on both sides. `Show-old` sorts below `/media/lib/Show/`
        // because `-` precedes `/`, and `Showcase` and `Showtime` sort above it. The case
        // variants straddle it too: `SHOW` falls below `Show` and `show` above it. Every one
        // of the five is inside the NOCASE band and outside the range, so each is a row only
        // the `file_path` range can remove.
        $this->db->exec(
            "INSERT INTO media_files (id, library_id, file_path, filename, directory, deleted_at) VALUES
                (11, 12, '/media/lib/Show/a.mkv', 'a.mkv', '/media/lib/Show', NULL),
                (12, 12, '/media/lib/Show/b.mkv', 'b.mkv', '/media/lib/Show', NULL),
                (13, 12, '/media/lib/Show/Season 01/c.mkv', 'c.mkv', '/media/lib/Show/Season 01', NULL),
                (14, 12, '/media/lib/Show-old/d.mkv', 'd.mkv', '/media/lib/Show-old', NULL),
                (15, 12, '/media/lib/Showtime/e.mkv', 'e.mkv', '/media/lib/Showtime', NULL),
                (16, 12, '/media/lib/SHOW/f.mkv', 'f.mkv', '/media/lib/SHOW', NULL),
                (17, 12, '/media/lib/Movie.mkv', 'Movie.mkv', '/media/lib', NULL),
                (18, 12, '/media/lib/Both', 'Both', '/media/lib', NULL),
                (19, 12, '/media/lib/Both/g.mkv', 'g.mkv', '/media/lib/Both', NULL),
                (20, 12, '/media/lib/Deleted.mkv', 'Deleted.mkv', '/media/lib', '2026-01-01 00:00:00'),
                (21, 12, '/media/lib/Showcase/h.mkv', 'h.mkv', '/media/lib/Showcase', NULL),
                (22, 12, '/media/lib/show/i.mkv', 'i.mkv', '/media/lib/show', NULL)",
        );

        // A large library's row and index cardinalities, so the planner decides as it does on a copy of a large
        // library. A plan test at a three-row table's statistics is how the last
        // regression here hid: SQLite will seek anything when the table is small enough.
        $this->db->exec('ANALYZE');
        $this->db->exec('DELETE FROM sqlite_stat1');
        $this->db->exec(
            "INSERT INTO sqlite_stat1 (tbl, idx, stat) VALUES
                ('media_files', 'idx_media_files_group_dir_sorted', '685534 9'),
                ('media_files', 'idx_media_files_group_dir_by_library', '685534 68554 9'),
                ('media_files', 'idx_media_files_sort_group_file_extension', '685534 9 8 1'),
                ('media_files', 'idx_media_files_path_range', '685534 1')",
        );
        $this->db->exec('ANALYZE sqlite_master');
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * @param list<int> $libraryIds
     */
    private function makeState(array $libraryIds, bool $directChildrenOnly = false, string $path = ''): MediaQueryState
    {
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->sort = 'filename';
        $state->dir = 'asc';
        $state->page = 1;
        $state->perPage = 200;
        $state->view = 'folder';
        $state->path = $path;
        $state->activeLibraryIds = $libraryIds;
        $state->filterPresetId = null;
        $state->columnPresetId = null;
        $state->mode = 'virtual';
        $state->filterRules = [];
        $state->directChildrenOnly = $directChildrenOnly;

        return $state;
    }

    /** @return list<string> */
    private function planFor(string $sql): array
    {
        $result = $this->db->query('EXPLAIN QUERY PLAN ' . $sql);
        self::assertNotFalse($result, 'The generated SQL must prepare — INDEXED BY names a usable index.');

        $lines = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $lines[] = RowCast::string($row['detail'] ?? null);
        }

        return $lines;
    }

    // structure query

    public function testASingleLibraryFolderViewSeeksTheLibraryScopedIndex(): void
    {
        $query = (new FolderGroupQueryBuilder())->buildGroupStructureQuery($this->makeState([10]));

        self::assertStringContainsString('INDEXED BY ' . self::BY_LIBRARY, $query->sql);
        self::assertStringContainsString(
            'SEARCH mf USING INDEX ' . self::BY_LIBRARY,
            implode(' | ', $this->planFor($query->sql)),
            'A single-library folder view must SEEK, not SCAN.',
        );
    }

    /**
     * The point of the whole index: a seek streams the GROUP BY straight out of index
     * order, so the paginator's early termination works. A temp B-tree for the groups has to
     * materialize every group before yielding the first one.
     */
    public function testTheSingleLibraryPlanHasNoTempBTree(): void
    {
        $query = (new FolderGroupQueryBuilder())->buildGroupStructureQuery($this->makeState([10]));

        self::assertDoesNotMatchRegularExpression(self::SORTS, implode(' | ', $this->planFor($query->sql)));
    }

    public function testAWorkFolderFolderViewSeeksTheLibraryScopedIndex(): void
    {
        $state = $this->makeState([]);
        $state->workFolderId = 10;
        $query = (new FolderGroupQueryBuilder())->buildGroupStructureQuery($state);

        self::assertStringContainsString('INDEXED BY ' . self::BY_LIBRARY, $query->sql);
        self::assertStringContainsString('SEARCH mf USING INDEX ' . self::BY_LIBRARY, implode(' | ', $this->planFor($query->sql)));
    }

    /**
     * Across two libraries the grouping order no longer matches the index order, so
     * the scoped index would force a temp B-tree. Measurably worse than the global one.
     */
    public function testTwoLibrariesKeepTheGlobalSortedIndex(): void
    {
        $query = (new FolderGroupQueryBuilder())->buildGroupStructureQuery($this->makeState([10, 11]));

        self::assertStringContainsString('INDEXED BY ' . self::GLOBAL_SORTED, $query->sql);
        self::assertNotSame([], $this->planFor($query->sql));
    }

    /**
     * With no library filter the query wants precisely the global path ordering, and
     * forcing the scoped index measured 512ms against 0.03ms.
     */
    public function testNoLibraryFilterKeepsTheGlobalSortedIndex(): void
    {
        $query = (new FolderGroupQueryBuilder())->buildGroupStructureQuery($this->makeState([]));

        self::assertStringContainsString('INDEXED BY ' . self::GLOBAL_SORTED, $query->sql);
        self::assertStringNotContainsString(self::BY_LIBRARY, $query->sql);
    }

    // count query

    public function testTheCountQueryFollowsTheSameSingleLibraryRule(): void
    {
        $query = (new FolderGroupQueryBuilder())->buildGroupCountQuery($this->makeState([10]));

        self::assertStringContainsString('INDEXED BY ' . self::BY_LIBRARY, $query->sql);
        self::assertStringContainsString(
            'SEARCH mf USING INDEX ' . self::BY_LIBRARY,
            implode(' | ', $this->planFor($query->sql)),
        );
    }

    /**
     * directChildrenOnly puts an equality on mf.directory in the WHERE, which only
     * idx_media_files_sort_group_file_extension turns into a seek. That case outranks the library rule.
     */
    public function testDirectChildrenOnlyStillWinsOverTheLibraryScopedIndex(): void
    {
        $query = (new FolderGroupQueryBuilder())
            ->buildGroupCountQuery($this->makeState([10], true, '/media/tv/Show'));

        self::assertStringContainsString('INDEXED BY idx_media_files_sort_group_file_extension', $query->sql);
        self::assertStringNotContainsString(self::BY_LIBRARY, $query->sql);
    }

    /**
     * The count query drains the whole scope, so a 2+-library filter must SEEK
     * each library's range on the scoped index. Not SCAN the global `_sorted`
     * index the structure query keeps for streamed group order.
     */
    public function testTwoLibrariesCountSeeksTheLibraryScopedIndex(): void
    {
        $query = (new FolderGroupQueryBuilder())->buildGroupCountQuery($this->makeState([10, 11]));

        self::assertStringContainsString('INDEXED BY ' . self::BY_LIBRARY, $query->sql);
        self::assertStringContainsString(
            'SEARCH mf USING INDEX ' . self::BY_LIBRARY . ' (library_id=?)',
            implode(' | ', $this->planFor($query->sql)),
            'A two-library count query must SEEK each library range, not SCAN the global index.',
        );
    }

    // a filter's Library rule

    /**
     * A filter whose Library rule confines the view seeks the library as the library picker
     * does. Walking every library's folders to test each file's library cost about 100 ms on a
     * copy of 138,000 files, where the seek took about 8 ms.
     */
    public function testALibraryRuleCountSeeksTheLibraryScopedIndexAndCountsTheSame(): void
    {
        $query = (new FolderGroupQueryBuilder())->buildGroupCountQuery($this->libraryRuleState([['10']]));
        $unforced = str_replace(' INDEXED BY ' . self::BY_LIBRARY, '', $this->inline($query));

        self::assertStringContainsString('INDEXED BY ' . self::BY_LIBRARY, $query->sql);
        self::assertStringContainsString('SEARCH mf USING INDEX ' . self::BY_LIBRARY . ' (library_id=?)', implode(' | ', $this->planForQuery($query)));
        self::assertSame(['total_files' => 2, 'total_dirs' => 1], $this->countRowFor($this->inline($query)));
        self::assertSame($this->countRowFor($unforced), $this->countRowFor($this->inline($query)));
    }

    public function testALibraryRuleStructureSeeksTheLibraryScopedIndexAndListsTheSameFolders(): void
    {
        $query = (new FolderGroupQueryBuilder())->buildGroupStructureQuery($this->libraryRuleState([['11']]));

        self::assertStringContainsString('INDEXED BY ' . self::BY_LIBRARY, $query->sql);
        self::assertStringContainsString('SEARCH mf USING INDEX ' . self::BY_LIBRARY, implode(' | ', $this->planForQuery($query)));
        self::assertSame([['/media/film/Movie', 1]], $this->rowsForQuery($query));
    }

    /** Two Library rules joined by "and" confine the view to the libraries both name. */
    public function testTwoLibraryRulesCountSeeksTheLibrariesBothName(): void
    {
        $query = (new FolderGroupQueryBuilder())->buildGroupCountQuery($this->libraryRuleState([['10', '11'], ['11']]));

        self::assertStringContainsString('INDEXED BY ' . self::BY_LIBRARY, $query->sql);
        self::assertSame(['total_files' => 1, 'total_dirs' => 1], $this->countRowFor($this->inline($query)));
    }

    /**
     * A rule that names two or more libraries counts their folders from the library index only
     * when the libraries hold few files, because each library's folders then need sorting
     * together. On a copy of a large library two small libraries counted in about 40 ms
     * sought and 210 ms walked, and two large ones in about 290 ms sought and 240 ms
     * walked. With no breadth known the count walks, as it did before rules narrowed it.
     */
    public function testATwoLibraryRuleCountSeeksTheLibrariesOnlyWhenTheyHoldFewFiles(): void
    {
        $state = $this->libraryRuleState([['10', '11']]);
        $builder = new FolderGroupQueryBuilder();
        $sought = $builder->buildGroupCountQuery($state, [], 3);

        self::assertStringContainsString('INDEXED BY ' . self::BY_LIBRARY, $sought->sql);
        foreach ([null, SettingsRegistry::ADDITIONAL_FILES_SEEK_MAX_ROWS + 1] as $files) {
            $walked = $builder->buildGroupCountQuery($state, [], $files);
            self::assertStringContainsString('INDEXED BY ' . self::GLOBAL_SORTED, $walked->sql);
            self::assertSame($this->countRowFor($this->inline($walked)), $this->countRowFor($this->inline($sought)));
        }
    }

    /** How many files a rule's libraries hold comes from the library index, up to the seek limit. */
    public function testTheBreadthOfATwoLibraryRuleCountsItsFilesInTheLibraryIndex(): void
    {
        $query = (new FolderGroupQueryBuilder())->buildFilterBreadthQuery($this->libraryRuleState([['10', '11']]));

        self::assertNotNull($query);
        self::assertStringContainsString('INDEXED BY ' . self::BY_LIBRARY, $query->sql);
        self::assertStringContainsString('LIMIT ' . (SettingsRegistry::ADDITIONAL_FILES_SEEK_MAX_ROWS + 1), $query->sql);
        self::assertSame(
            RowCast::int($this->db->querySingle('SELECT COUNT(*) FROM media_files WHERE deleted_at IS NULL AND library_id IN (10, 11)')),
            RowCast::int($this->db->querySingle($this->inline($query))),
        );
    }

    /** A rule that names one library always seeks it, so how broad it is needs no reading. */
    public function testAOneLibraryRuleHasNoBreadthToRead(): void
    {
        self::assertNull((new FolderGroupQueryBuilder())->buildFilterBreadthQuery($this->libraryRuleState([['10']])));
    }

    /**
     * A rule joined by "or" lets the files of every library through, and Library is not
     * names the libraries a file is outside, so neither confines the view.
     *
     * @param list<array<string, mixed>> $rules
     */
    #[DataProvider('libraryRulesThatConfineNothing')]
    public function testALibraryRuleThatConfinesNothingKeepsTheGlobalIndex(array $rules): void
    {
        $state = $this->makeState([]);
        $state->filterRules = $rules;
        $query = (new FolderGroupQueryBuilder())->buildGroupCountQuery($state);

        self::assertStringContainsString('INDEXED BY ' . self::GLOBAL_SORTED, $query->sql);
        self::assertStringNotContainsString(self::BY_LIBRARY, $query->sql);
    }

    /** @return iterable<string, array{list<array<string, mixed>>}> */
    public static function libraryRulesThatConfineNothing(): iterable
    {
        $rule = static fn(string $operator, string $library, string $connector = 'and'): array
            => ['source' => 'file', 'field' => 'library_id', 'operator' => $operator, 'values' => [$library], 'connector' => $connector];

        yield 'joined by or' => [[$rule('eq', '10', 'or'), $rule('eq', '11')]];
        yield 'an or further down' => [[
            $rule('eq', '10'),
            ['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mkv'], 'connector' => 'or'],
            ['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['srt'], 'connector' => 'and'],
        ]];
        yield 'is not' => [[$rule('neq', '10')]];
        yield 'does not contain' => [[$rule('not_contains', '10')]];
        yield 'turned off' => [[['enabled' => false] + $rule('eq', '10')]];
    }

    /**
     * Two libraries that a rule names list their folders from the global index, as two libraries
     * picked in the library picker do, because the folder list streams in folder order there and
     * a seek of each library would sort every folder first.
     */
    public function testATwoLibraryRuleStructureKeepsTheGlobalIndexAsThePickerDoes(): void
    {
        $builder = new FolderGroupQueryBuilder();
        $ruled = $builder->buildGroupStructureQuery($this->libraryRuleState([['10', '11']]));
        $picked = $builder->buildGroupStructureQuery($this->makeState([10, 11]));

        self::assertStringContainsString('INDEXED BY ' . self::GLOBAL_SORTED, $ruled->sql);
        self::assertStringContainsString('INDEXED BY ' . self::GLOBAL_SORTED, $picked->sql);
        self::assertSame($this->rowsForQuery($picked), $this->rowsForQuery($ruled));
    }

    /**
     * A folder-view state with one Library is rule for each list of libraries, joined by "and".
     *
     * @param list<list<string>> $libraries
     */
    private function libraryRuleState(array $libraries): MediaQueryState
    {
        $state = $this->makeState([]);
        $state->filterRules = array_map(
            static fn(array $values): array => ['source' => 'file', 'field' => 'library_id', 'operator' => 'eq', 'values' => $values, 'connector' => 'and'],
            $libraries,
        );

        return $state;
    }

    // results, not just plans

    /**
     * An index hint must not change the answer. Same state, both index choices,
     * identical group rows.
     */
    public function testTheScopedIndexReturnsExactlyWhatTheGlobalIndexWould(): void
    {
        $scoped = (new FolderGroupQueryBuilder())->buildGroupStructureQuery($this->makeState([10]));
        $unforced = str_replace(' INDEXED BY ' . self::BY_LIBRARY, '', $scoped->sql);

        self::assertSame($this->rowsFor($unforced), $this->rowsFor($scoped->sql));
        self::assertSame([['/media/tv/Show', 2]], $this->rowsFor($scoped->sql));
    }

    /**
     * Same guarantee for the count query: a two-library INDEXED BY hint must not
     * change `(total_files, total_dirs)` versus the hint stripped.
     */
    public function testTwoLibraryCountReturnsTheSameTotalsWithOrWithoutTheHint(): void
    {
        $hinted = (new FolderGroupQueryBuilder())->buildGroupCountQuery($this->makeState([10, 11]));
        $unforced = str_replace(' INDEXED BY ' . self::BY_LIBRARY, '', $hinted->sql);

        self::assertSame($this->countRowFor($unforced), $this->countRowFor($hinted->sql));
        self::assertSame(['total_files' => 3, 'total_dirs' => 2], $this->countRowFor($hinted->sql));
    }

    // the directory band that makes a path scope seekable

    /**
     * The regression this band exists for: the scope predicate is a range on `file_path`,
     * the grouping indexes are keyed on the directory expression, so a path scope of any
     * size scanned every entry of a 138,600-entry index to find its first page. Measured
     * 412 ms to 0.08 ms on a copy of a large library for a scope of tens of thousands of files.
     */
    public function testADirectoryPathScopeSeeksTheGroupingIndex(): void
    {
        $query = (new FolderGroupQueryBuilder())->buildGroupStructureQuery($this->directoryScope());

        self::assertStringContainsString('INDEXED BY ' . self::GLOBAL_SORTED, $query->sql);
        self::assertStringContainsString(
            'SEARCH mf USING INDEX ' . self::GLOBAL_SORTED . ' (<expr>>? AND <expr><?)',
            implode(' | ', $this->planForQuery($query)),
            'A path scope must SEEK the grouping index, not SCAN it.',
        );
    }

    public function testTheCountQueryAlsoSeeksItsPathScope(): void
    {
        $query = (new FolderGroupQueryBuilder())->buildGroupCountQuery($this->directoryScope());

        self::assertStringContainsString(
            'SEARCH mf USING INDEX ' . self::GLOBAL_SORTED . ' (<expr>>? AND <expr><?)',
            implode(' | ', $this->planForQuery($query)),
        );
    }

    /**
     * One library keeps the library-scoped index, and the band becomes the second key
     * column of the same seek rather than costing it.
     */
    public function testASingleLibraryPathScopeSeeksBothKeyColumns(): void
    {
        $state = $this->directoryScope();
        $state->activeLibraryIds = [12];

        $query = (new FolderGroupQueryBuilder())->buildGroupStructureQuery($state);

        self::assertStringContainsString(
            'SEARCH mf USING INDEX ' . self::BY_LIBRARY . ' (library_id=? AND <expr>>? AND <expr><?)',
            implode(' | ', $this->planForQuery($query)),
        );
    }

    /**
     * A scope path that names a live file has its directory in the *parent*, outside the
     * range band, so that shape gets an equality band instead. Distributing the range band
     * into the `OR mf.file_path = ?` branch is the alternative, and it measured 343 ms
     * because SQLite builds no multi-index OR over an expression index.
     */
    public function testAFileScopeSeeksAnEqualityOnItsParentDirectory(): void
    {
        $query = (new FolderGroupQueryBuilder())->buildGroupStructureQuery($this->fileScope());

        self::assertStringContainsString(
            'SEARCH mf USING INDEX ' . self::GLOBAL_SORTED . ' (<expr>=?)',
            implode(' | ', $this->planForQuery($query)),
        );
        self::assertSame([['/media/lib', 1]], $this->rowsForQuery($query));
    }

    /**
     * The band is a plan hint and never a filter: with the shape unresolved the queries
     * must build none and keep the plan they had, because a wrong band would drop rows.
     */
    public function testAnUnresolvedPathScopeBuildsNoBand(): void
    {
        $state = $this->directoryScope();
        $state->pathScopeIsFile = null;

        $sql = (new FolderGroupQueryBuilder())->buildGroupStructureQuery($state)->sql;

        self::assertStringNotContainsString('COLLATE NOCASE >=', $sql);
        self::assertStringContainsString('SCAN mf USING INDEX ' . self::GLOBAL_SORTED, implode(' | ', $this->planFor($sql)));
    }

    /**
     * A trailing slash compiles to `descendants`, which carries no `OR mf.file_path = ?`
     * branch, so the scope is a directory whatever the shape query would have said and the
     * band is built without one.
     */
    public function testASlashedPathScopeNeedsNoResolutionToBand(): void
    {
        $state = $this->makeState([], false, '/media/lib/Show/');
        $state->pathScopeIsFile = null;

        $query = (new FolderGroupQueryBuilder())->buildGroupStructureQuery($state);

        self::assertStringContainsString(
            'SEARCH mf USING INDEX ' . self::GLOBAL_SORTED . ' (<expr>>? AND <expr><?)',
            implode(' | ', $this->planForQuery($query)),
        );
    }

    /**
     * `directChildrenOnly` puts an equality on `mf.directory` in the WHERE, which seeks
     * idx_media_files_sort_group_file_extension. A band on a different expression would forbid that index,
     * so that shape keeps building none.
     */
    public function testDirectChildrenOnlyBuildsNoBand(): void
    {
        $state = $this->makeState([], true, '/media/lib/Show');
        $state->pathScopeIsFile = false;

        $sql = (new FolderGroupQueryBuilder())->buildGroupCountQuery($state)->sql;

        self::assertStringContainsString('INDEXED BY idx_media_files_sort_group_file_extension', $sql);
        self::assertStringNotContainsString('COLLATE NOCASE >=', $sql);
    }

    // the band's text

    /**
     * SQLite matches an expression index structurally, so the band's expression has to be
     * the index's own, character for character. The `mf.` prefix, the generated `directory`
     * column and a dropped `COLLATE NOCASE` each measured as a full scan, and each is a
     * change no test on results would catch.
     */
    public function testTheBandIsSpelledExactlyLikeTheIndexExpression(): void
    {
        $indexed = $this->indexedExpressionOf(self::GLOBAL_SORTED);
        $sql = (new FolderGroupQueryBuilder())->buildGroupStructureQuery($this->directoryScope())->sql;

        self::assertStringContainsString($indexed . ' >= ', $sql);
        self::assertStringContainsString($indexed . ' < ', $sql);
        self::assertStringNotContainsString('mf.' . $indexed, $sql);
    }

    /**
     * The band is ANDed at the top level of the WHERE and never distributed into the path
     * OR, which is the shape that measured 343 ms. Proven by reconstructing the unbanded
     * query: removing the one appended term must leave the rest byte-identical.
     */
    public function testTheBandIsAppendedAtTheTopLevelOfTheWhere(): void
    {
        $builder = new FolderGroupQueryBuilder();
        $banded = $builder->buildGroupStructureQuery($this->directoryScope())->sql;

        $unresolved = $this->directoryScope();
        $unresolved->pathScopeIsFile = null;

        self::assertSame(
            $builder->buildGroupStructureQuery($unresolved)->sql,
            preg_replace('/ AND COALESCE\(.*?\) COLLATE NOCASE < :\w+/s', '', $banded, 1),
            'The band must be one term appended to the WHERE, changing nothing else.',
        );
    }

    /**
     * The lower bound is the scope path *without* its trailing slash. A stored directory
     * carries none, so `/a/b` sorts before `/a/b/` and a slashed lower bound drops the
     * folder's own files: an 11-file album measured (0, 0) with it and (11, 1) without.
     */
    public function testTheLowerBoundIsTheUnslashedPath(): void
    {
        $query = (new FolderGroupQueryBuilder())->buildGroupStructureQuery($this->directoryScope());
        $bounds = array_map(static fn(array $binding): mixed => $binding[0], $query->bindings);

        self::assertContains('/media/lib/Show', $bounds, 'The lower bound keeps no trailing slash.');
        self::assertContains('/media/lib/Show/', $bounds, 'The upper bound is the slashed prefix.');
    }

    // results, executed

    /**
     * The band never decides which rows come back: the `file_path` range stays and is
     * exact, and the band is a wider superset the index can seek. Every scope shape, with
     * the band and without it, must return the same groups.
     *
     * @param list<array{string, int}> $expected
     */
    #[DataProvider('bandEquivalenceProvider')]
    public function testTheBandReturnsExactlyWhatTheUnbandedQueryWould(string $path, ?bool $isFile, array $expected): void
    {
        $builder = new FolderGroupQueryBuilder();
        $state = $this->makeState([], false, $path);
        $state->pathScopeIsFile = $isFile;

        $unresolved = $this->makeState([], false, $path);
        $unresolved->pathScopeIsFile = null;

        $banded = $builder->buildGroupStructureQuery($state);
        $unbanded = $builder->buildGroupStructureQuery($unresolved);

        self::assertSame($this->rowsForQuery($unbanded), $this->rowsForQuery($banded));
        self::assertSame($expected, $this->rowsForQuery($banded));
    }

    /**
     * The fixtures each stand for one way the band could be wrong, and the `/media/lib/Show`
     * scope names what the `file_path` range is the only thing removing. A sibling sharing
     * the prefix (`Show-old`, `Showcase`, `Showtime`) enters the seek range and must be
     * excluded by the `file_path` range that stays. A case-different directory (`SHOW`,
     * `show`) matches the band, because the index collates NOCASE, and must be excluded the
     * same way. The two case variants and `Show-old` sort on the opposite side of the range
     * from `Showcase` and `Showtime`, so both bounds are pinned. A file sitting directly in
     * the scope directory, beside the nested season, is the one the slashed lower bound used
     * to drop, and it must be included.
     *
     * Removing the `file_path` range from `buildWhere()` and leaving only the band fails the
     * `/media/lib/Show` cases on exactly those five sibling groups.
     *
     * @return array<string, array{0: string, 1: bool|null, 2: list<array{string, int}>}>
     */
    public static function bandEquivalenceProvider(): array
    {
        $subtree = [['/media/lib/Show', 2], ['/media/lib/Show/Season 01', 1]];

        return [
            'directory, unslashed' => ['/media/lib/Show', false, $subtree],
            'directory, slashed'   => ['/media/lib/Show/', false, $subtree],
            'nested directory'     => ['/media/lib/Show/Season 01', false, [['/media/lib/Show/Season 01', 1]]],
            'the file itself'      => ['/media/lib/Movie.mkv', true, [['/media/lib', 1]]],
            'a path with no rows'  => ['/media/lib/Absent', false, []],
        ];
    }

    // the shape query that decides the band

    /**
     * Nothing to resolve: with no path scope there is no band, `directChildrenOnly` seeks
     * its own index, and a trailing slash is a directory by construction.
     */
    public function testTheShapeQueryIsSkippedWhenThereIsNothingToResolve(): void
    {
        $builder = new FolderGroupQueryBuilder();

        self::assertNull($builder->buildPathScopeShapeQuery($this->makeState([])));
        self::assertNull($builder->buildPathScopeShapeQuery($this->makeState([], true, '/media/lib/Show')));
        self::assertNull($builder->buildPathScopeShapeQuery($this->makeState([], false, '/media/lib/Show/')));
    }

    /**
     * Both halves are point seeks on the path range, so the resolution costs a fraction of
     * a millisecond whatever the scope holds, and the path is bound rather than inlined.
     */
    public function testTheShapeQuerySeeksAndBindsThePath(): void
    {
        $query = (new FolderGroupQueryBuilder())->buildPathScopeShapeQuery($this->makeState([], false, '/media/lib/Show'));

        self::assertNotNull($query);
        self::assertStringNotContainsString('/media/lib/Show', $query->sql, 'The path must be bound, never inlined.');

        $plan = implode(' | ', $this->planForQuery($query));
        self::assertStringContainsString('SEARCH media_files USING INDEX ' . self::PATH_RANGE . ' (file_path=?)', $plan);
        self::assertStringContainsString(
            'SEARCH media_files USING INDEX ' . self::PATH_RANGE . ' (file_path>? AND file_path<?)',
            $plan,
        );
    }

    /**
     * The whole decision rests on this, so it is proven by execution: a directory answers
     * (0, 1), a file answers (1, 0), and a path that is both answers (1, 1), which is the
     * shape the paginator refuses to band because an equality would lose the subtree.
     */
    #[DataProvider('shapeAnswerProvider')]
    public function testTheShapeQueryAnswersEachPathShape(string $path, int $isFile, int $hasDescendants): void
    {
        $query = (new FolderGroupQueryBuilder())->buildPathScopeShapeQuery($this->makeState([], false, $path));
        self::assertNotNull($query);

        $rows = $this->rawRowsFor($query);
        self::assertSame($isFile, RowCast::int($rows[0]['is_file'] ?? null), $path);
        self::assertSame($hasDescendants, RowCast::int($rows[0]['has_descendants'] ?? null), $path);
    }

    /** @return array<string, array{0: string, 1: int, 2: int}> */
    public static function shapeAnswerProvider(): array
    {
        return [
            'a directory'          => ['/media/lib/Show', 0, 1],
            'a file'               => ['/media/lib/Movie.mkv', 1, 0],
            'both at once'         => ['/media/lib/Both', 1, 1],
            'neither'              => ['/media/lib/Absent', 0, 0],
        ];
    }

    /**
     * A soft-deleted file is not a live file, and the group queries carry the same
     * `deleted_at IS NULL`, so the resolution has to agree with them or it would band a
     * scope on a directory holding nothing.
     */
    public function testASoftDeletedFileDoesNotMakeAPathAFile(): void
    {
        $query = (new FolderGroupQueryBuilder())
            ->buildPathScopeShapeQuery($this->makeState([], false, '/media/lib/Deleted.mkv'));
        self::assertNotNull($query);

        self::assertSame(0, RowCast::int($this->rawRowsFor($query)[0]['is_file'] ?? null));
    }

    /**
     * The folder lookup seeks the index the tree draws folders from, once for the folder and
     * once for the range below it, and binds the path.
     */
    public function testTheIndexedFolderQuerySeeksTheTreeIndex(): void
    {
        $query = (new FolderGroupQueryBuilder())->buildIndexedFolderQuery('/media/lib/Show');

        self::assertStringNotContainsString('/media/lib/Show', $query->sql, 'The path must be bound, never inlined.');
        $plan = implode(' | ', $this->planForQuery($query));
        self::assertStringContainsString('SEARCH media_files USING INDEX idx_media_files_sort_group_file_extension (directory=?)', $plan);
        self::assertStringContainsString('SEARCH media_files USING INDEX idx_media_files_sort_group_file_extension (directory>? AND directory<?)', $plan);
    }

    /**
     * A folder is indexed when a live file sits in it or below it. A sibling sharing the
     * name's start, a folder holding only a retired file and a missing file are not. A
     * Windows library stores its paths with a drive letter and forward slashes.
     */
    #[DataProvider('indexedFolderProvider')]
    public function testTheIndexedFolderQueryAnswersEachFolder(string $path, int $expected): void
    {
        $this->db->exec("INSERT INTO media_files (id, library_id, file_path, filename, directory, deleted_at) VALUES
            (30, 13, '/media/gone/Retired/x.mkv', 'x.mkv', '/media/gone/Retired', '2026-01-01 00:00:00'),
            (31, 14, 'C:/TV/Show.Name (2026)/Season 01/e.mkv', 'e.mkv', 'C:/TV/Show.Name (2026)/Season 01', NULL)");
        $query = (new FolderGroupQueryBuilder())->buildIndexedFolderQuery($path);

        self::assertSame($expected, RowCast::int($this->rawRowsFor($query)[0]['is_indexed_folder'] ?? null), $path);
    }

    /** @return array<string, array{0: string, 1: int}> */
    public static function indexedFolderProvider(): array
    {
        return [
            'files in the folder'        => ['/media/lib/Show', 1],
            'files only below it'        => ['/media', 1],
            'a trailing separator'       => ['/media/', 1],
            'a sibling sharing a prefix' => ['/media/lib/Sho', 0],
            'only a retired file'        => ['/media/gone/Retired', 0],
            'a missing file'             => ['/media/lib/Absent.mkv', 0],
            'a drive-letter folder'      => ['C:/TV/Show.Name (2026)', 1],
            'a drive-letter sibling'     => ['C:/TV/Show.Name', 0],
        ];
    }

    /**
     * The directory band and the index it seeks have to agree on what a file's parent is,
     * and the band computes it in PHP while the index computes it in SQL. A path with no
     * separator is the edge where the two could disagree.
     */
    public function testTheParentOfAPathWithNoSeparatorIsTheEmptyString(): void
    {
        $state = $this->makeState([], false, 'bare.mkv');
        $state->pathScopeIsFile = true;

        $query = (new FolderGroupQueryBuilder())->buildGroupStructureQuery($state);
        $bounds = array_map(static fn(array $binding): mixed => $binding[0], $query->bindings);

        self::assertContains('', $bounds);
    }

    /**
     * A folder-view state carrying a path scope and a filter join keeps the grouping hint,
     * because the band gives it something to seek. Left planner-free the same query
     * measured 407 ms on such a scope against 0.06 ms hinted, as the planner takes
     * the join's index and rebuilds the grouping order in a temp B-tree.
     */
    public function testABandedPathScopeKeepsTheGroupingHintThroughAJoin(): void
    {
        $state = $this->directoryScope();
        $state->filterRules = [['source' => 'general', 'field' => 'duration', 'operator' => 'gt', 'values' => ['60']]];

        $sql = (new FolderGroupQueryBuilder())->buildGroupStructureQuery($state)->sql;

        self::assertStringContainsString('JOIN', $sql);
        self::assertStringContainsString('INDEXED BY ' . self::GLOBAL_SORTED, $sql);
    }

    /**
     * A filter join walks the grouping index whatever its size, because the planner has
     * nothing to seek and groups every live file's match first. Files under 120 seconds,
     * 21,000 of them, cost 424 ms planner-free and 1.4 ms walked on a copy of a large library.
     *
     * @return iterable<string, array{0: int|null}>
     */
    public static function fileTotals(): iterable
    {
        yield 'before the count' => [null];
        yield 'at the seek limit' => [SettingsRegistry::ADDITIONAL_FILES_SEEK_MAX_ROWS];
        yield 'past the seek limit' => [SettingsRegistry::ADDITIONAL_FILES_SEEK_MAX_ROWS + 1];
    }

    #[DataProvider('fileTotals')]
    public function testAFilterJoinWalksTheGroupingIndex(?int $files): void
    {
        $state = $this->makeState([]);
        $state->filterRules = [['source' => 'general', 'field' => 'duration', 'operator' => 'lt', 'values' => ['120']]];

        $sql = (new FolderGroupQueryBuilder())->buildGroupStructureQuery($state, [], $files)->sql;

        self::assertStringContainsString('JOIN', $sql);
        self::assertStringContainsString('INDEXED BY ' . self::GLOBAL_SORTED, $sql);
    }

    /** Two libraries walk a filter join too, as the planner reads every live file there as well. */
    public function testATwoLibraryFilterJoinWalksTheGroupingIndex(): void
    {
        $state = $this->makeState([10, 11]);
        $state->filterRules = [['source' => 'general', 'field' => 'duration', 'operator' => 'lt', 'values' => ['120']]];

        self::assertStringContainsString('INDEXED BY ' . self::GLOBAL_SORTED, (new FolderGroupQueryBuilder())->buildGroupStructureQuery($state)->sql);
    }

    /** The count reads general-track keys once and leaves its file seeks to the planner. */
    public function testTheCountLeavesGeneralTrackKeySeeksToThePlanner(): void
    {
        $state = $this->makeState([]);
        $state->filterRules = [['source' => 'general', 'field' => 'duration', 'operator' => 'lt', 'values' => ['120']]];

        $sql = (new FolderGroupQueryBuilder())->buildGroupCountQuery($state)->sql;

        self::assertStringContainsString('mf.id IN (SELECT _fs.media_file_id AS id FROM mediainfo_general_tracks _fs', $sql);
        self::assertStringNotContainsString('LEFT JOIN mediainfo_general_tracks', $sql);
        self::assertStringNotContainsString('INDEXED BY', $sql);
    }

    /**
     * A materialized filter set seeks its few rows, so the planner keeps it up to the seek
     * limit and the structure walks past it. Files under 30 seconds, 2,123 of them, cost
     * 2.7 ms planner-free and 48 ms walked to the last group on a copy of a large library.
     */
    public function testAMaterializedFilterSetKeepsThePlannerUpToTheSeekLimit(): void
    {
        $state = $this->makeState([]);
        $state->filterRules = [['source' => 'general', 'field' => 'duration', 'operator' => 'lt', 'values' => ['30']]];
        $sources = (new FilterConditionBuilder())->collectFilterSetSources($state->filterRules);
        self::assertCount(1, $sources);
        $state->materializedFilterSets = [$sources[0]->fingerprint => 'tbr_filter_set_id_0'];
        $builder = new FolderGroupQueryBuilder();

        $uncounted = $builder->buildGroupStructureQuery($state)->sql;
        self::assertStringContainsString('tbr_filter_set_id_0', $uncounted);
        self::assertStringNotContainsString('INDEXED BY', $uncounted);
        self::assertStringNotContainsString('INDEXED BY', $builder->buildGroupStructureQuery($state, [], SettingsRegistry::ADDITIONAL_FILES_SEEK_MAX_ROWS)->sql);
        self::assertStringContainsString('INDEXED BY ' . self::GLOBAL_SORTED, $builder->buildGroupStructureQuery($state, [], SettingsRegistry::ADDITIONAL_FILES_SEEK_MAX_ROWS + 1)->sql);
    }

    /**
     * A broad Additional files membership walks the grouping index and streams its groups
     * with no sort, and returns exactly the groups the planner-free query does.
     */
    public function testABroadMembershipWalksTheGroupingIndexAndKeepsItsGroups(): void
    {
        $state = $this->wholeFolderMembership();
        $builder = new FolderGroupQueryBuilder();

        $walked = $builder->buildGroupStructureQuery($state, [], SettingsRegistry::ADDITIONAL_FILES_SEEK_MAX_ROWS + 1);
        $seeked = $builder->buildGroupStructureQuery($state, [], SettingsRegistry::ADDITIONAL_FILES_SEEK_MAX_ROWS);

        self::assertStringContainsString('INDEXED BY ' . self::GLOBAL_SORTED, $walked->sql);
        self::assertStringNotContainsString('INDEXED BY', $seeked->sql);
        $plan = implode(' | ', $this->planForQuery($walked));
        self::assertStringContainsString(self::GLOBAL_SORTED, $plan);
        self::assertDoesNotMatchRegularExpression(self::SORTS, $plan);
        self::assertSame([['/media/lib/Show', 2], ['/media/tv/Show', 2]], $this->rowsForQuery($walked));
        self::assertSame($this->rowsForQuery($seeked), $this->rowsForQuery($walked));
    }

    /**
     * A title rule compiles to a list of the matching titles' items, so the count and the
     * structure read no row of the item, the episode or the title, and leave out their joins.
     * For a series rule on a copy of a large library the three joins cost about 450 ms of a walked count.
     */
    public function testAGroupingQueryLeavesOutTheJoinsItsConditionsNeverRead(): void
    {
        $state = $this->titleKindState();
        $builder = new FolderGroupQueryBuilder();

        foreach ([$builder->buildGroupCountQuery($state), $builder->buildGroupStructureQuery($state, [], SettingsRegistry::ADDITIONAL_FILES_SEEK_MAX_ROWS + 1)] as $query) {
            self::assertStringContainsString('_smi', $query->sql);
            self::assertStringNotContainsString('LEFT JOIN', $query->sql);
        }
    }

    /** A rule that reads the title's own row keeps the joins that reach it. */
    public function testAGroupingQueryKeepsTheJoinsItsConditionsRead(): void
    {
        $state = $this->titleKindState();
        $state->filterRules = [['source' => 'title', 'field' => 'release_year', 'operator' => 'gt', 'values' => ['2000']]];

        self::assertStringContainsString('LEFT JOIN media_titles mt', (new FolderGroupQueryBuilder())->buildGroupCountQuery($state)->sql);
    }

    /**
     * The count of a broad title rule walks the grouping index, as the structure does past the
     * seek limit, and counts what the planner-free count counts. The count knows its files only
     * once it has counted them, so it takes the total last counted for the same request. For a
     * series rule on a copy of a large library, the planner-free count took 1,345 ms by seeking
     * each item's files and grouping them in a temp B-tree, and the walked count 405 ms.
     */
    public function testTheCountOfABroadRuleWalksTheGroupingIndexAndCountsTheSame(): void
    {
        $state = $this->titleKindState();
        $builder = new FolderGroupQueryBuilder();

        $walked = $builder->buildGroupCountQuery($state, [], SettingsRegistry::ADDITIONAL_FILES_SEEK_MAX_ROWS + 1);
        $seeked = $builder->buildGroupCountQuery($state, [], SettingsRegistry::ADDITIONAL_FILES_SEEK_MAX_ROWS);

        self::assertStringContainsString('INDEXED BY ' . self::GLOBAL_SORTED, $walked->sql);
        self::assertStringNotContainsString('INDEXED BY', $seeked->sql);
        self::assertStringNotContainsString('INDEXED BY', $builder->buildGroupCountQuery($state)->sql);
        self::assertStringContainsString(self::GLOBAL_SORTED, implode(' | ', $this->planForQuery($walked)));
        self::assertSame(['total_files' => 2, 'total_dirs' => 1], $this->countRowFor($this->inline($walked)));
        self::assertSame($this->countRowFor($this->inline($seeked)), $this->countRowFor($this->inline($walked)));
    }

    /**
     * A view no one counted yet reads how broad its filter is from the filter's media items,
     * which reads no file row, and the count then walks or seeks as it would for a view
     * counted before.
     */
    public function testTheBreadthOfAOneRuleFilterCountsItsMediaItems(): void
    {
        $query = (new FolderGroupQueryBuilder())->buildFilterBreadthQuery($this->titleKindState());

        self::assertNotNull($query);
        self::assertStringContainsString('LIMIT ' . (SettingsRegistry::ADDITIONAL_FILES_SEEK_MAX_ROWS + 1), $query->sql);
        self::assertStringNotContainsString('media_files', $query->sql);
        self::assertSame(1, RowCast::int($this->db->querySingle($this->inline($query))));
    }

    /** A view that something else narrows, or whose filter is not one rule that keeps items, has no breadth to read. */
    #[DataProvider('viewsWithNoFilterBreadth')]
    public function testAViewNarrowedOtherwiseHasNoFilterBreadth(\Closure $narrow): void
    {
        $state = $this->titleKindState();
        $narrow($state);

        self::assertNull((new FolderGroupQueryBuilder())->buildFilterBreadthQuery($state));
    }

    /** @return iterable<string, array{\Closure(MediaQueryState): void}> */
    public static function viewsWithNoFilterBreadth(): iterable
    {
        yield 'a library' => [static function (MediaQueryState $state): void {
            $state->activeLibraryIds = [10];
        }];
        yield 'a folder' => [static function (MediaQueryState $state): void {
            $state->path = '/media/tv';
        }];
        yield 'two rules' => [static function (MediaQueryState $state): void {
            $state->filterRules[] = ['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mkv']];
        }];
        yield 'a rule that leaves files out' => [static function (MediaQueryState $state): void {
            $state->filterRules[0]['operator'] = 'neq';
        }];
        yield 'a filter set' => [static function (MediaQueryState $state): void {
            $state->materializedFilterSets = ['rule' => 'tbr_filter_set_media_item_id_0'];
        }];
    }

    // a narrow File Extension rule

    /**
     * A File Extension rule that keeps few files seeks the extension's index, where walking the
     * grouping index tests every file of the library: srt, 180 files, counted in
     * about 120 ms walked and 2 ms sought.
     */
    public function testANarrowExtensionRuleCountSeeksTheExtensionIndexAndCountsTheSame(): void
    {
        $state = $this->extensionState('srt');
        $builder = new FolderGroupQueryBuilder();

        $sought = $builder->buildGroupCountQuery($state, [], 1);
        $walked = $builder->buildGroupCountQuery($state, [], null);

        self::assertStringContainsString('INDEXED BY ' . self::EXTENSION, $sought->sql);
        self::assertStringContainsString('SEARCH mf USING INDEX ' . self::EXTENSION, implode(' | ', $this->planForQuery($sought)));
        self::assertStringContainsString('INDEXED BY ' . self::GLOBAL_SORTED, $walked->sql);
        self::assertSame(['total_files' => 1, 'total_dirs' => 1], $this->countRowFor($this->inline($sought)));
        self::assertSame($this->countRowFor($this->inline($walked)), $this->countRowFor($this->inline($sought)));
    }

    /** A rule that keeps more files than a seek may read walks the grouping index as before. */
    public function testABroadExtensionRuleKeepsTheWalk(): void
    {
        $query = (new FolderGroupQueryBuilder())->buildGroupCountQuery($this->extensionState('mkv'), [], SettingsRegistry::ADDITIONAL_FILES_SEEK_MAX_ROWS + 1);

        self::assertStringContainsString('INDEXED BY ' . self::GLOBAL_SORTED, $query->sql);
        self::assertStringNotContainsString(self::EXTENSION, $query->sql);
    }

    public function testANarrowExtensionRuleListsItsFoldersFromTheExtensionIndex(): void
    {
        $state = $this->extensionState('srt');
        $builder = new FolderGroupQueryBuilder();

        $sought = $builder->buildGroupStructureQuery($state, [], 1);

        self::assertStringContainsString('INDEXED BY ' . self::EXTENSION, $sought->sql);
        self::assertSame([['/media/tv/Show', 1]], $this->rowsForQuery($sought));
        self::assertSame($this->rowsForQuery($builder->buildGroupStructureQuery($state)), $this->rowsForQuery($sought));
    }

    /** The folders after a given one, which a later page reads, come from the same seek and are the same folders. */
    public function testANarrowExtensionRuleListsTheFoldersAfterOneFromTheExtensionIndex(): void
    {
        $state = $this->extensionState('mkv');
        $builder = new FolderGroupQueryBuilder();

        $sought = $builder->buildGroupStructureQuery($state, [], 2, '/media/film/Movie');

        self::assertStringContainsString('INDEXED BY ' . self::EXTENSION, $sought->sql);
        // A group holds every spelling of a folder by its capital letters, and either plan may
        // name it by any of them, so the folders compare without case.
        self::assertNotSame([], $this->rowsForQuery($sought));
        self::assertSame(
            $this->withoutCase($this->rowsForQuery($builder->buildGroupStructureQuery($state, [], null, '/media/film/Movie'))),
            $this->withoutCase($this->rowsForQuery($sought)),
        );
    }

    /** How broad an extension rule is comes from the extension's index, which reads no file row. */
    public function testTheBreadthOfAnExtensionRuleCountsItsFilesInTheExtensionIndex(): void
    {
        $query = (new FolderGroupQueryBuilder())->buildFilterBreadthQuery($this->extensionState('mkv'));

        self::assertNotNull($query);
        self::assertStringContainsString('INDEXED BY ' . self::EXTENSION, $query->sql);
        self::assertMatchesRegularExpression('/SEARCH mf USING (COVERING )?INDEX ' . self::EXTENSION . '/', implode(' | ', $this->planForQuery($query)));
        $mkv = RowCast::int($this->db->querySingle("SELECT COUNT(*) FROM media_files WHERE deleted_at IS NULL AND file_extension = 'mkv'"));
        self::assertGreaterThan(1, $mkv);
        self::assertSame($mkv, RowCast::int($this->db->querySingle($this->inline($query))));
    }

    /** A second rule can keep files the extension's seek leaves out when joined by "or", so it keeps the walk. */
    public function testAnExtensionRuleBesideAnotherRuleKeepsTheWalk(): void
    {
        $state = $this->extensionState('srt');
        $state->filterRules[0]['connector'] = 'or';
        $state->filterRules[] = ['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mkv']];

        self::assertStringNotContainsString(self::EXTENSION, (new FolderGroupQueryBuilder())->buildGroupCountQuery($state, [], 1)->sql);
    }

    /**
     * A File Extension rule that is not some extensions keeps every other file, so its count, its
     * folders, and its breadth never read the extensions it leaves out as the files it keeps. With
     * two values the rule compiles to a negated `IN`, whose comparison the seek once took for the
     * rule and added beside it, so the Folder view showed no file at all.
     */
    public function testANotExtensionRuleCountsAndListsTheOtherFiles(): void
    {
        $state = $this->extensionState('srt');
        $state->filterRules[0]['operator'] = 'neq';
        $state->filterRules[0]['values'] = ['srt', 'jpg'];
        $builder = new FolderGroupQueryBuilder();
        $others = RowCast::int($this->db->querySingle("SELECT COUNT(*) FROM media_files WHERE deleted_at IS NULL AND file_extension NOT IN ('srt', 'jpg')"));
        self::assertGreaterThan(1, $others);

        foreach ([1, null] as $known) {
            $count = $builder->buildGroupCountQuery($state, [], $known);
            self::assertStringNotContainsString(self::EXTENSION, $count->sql);
            self::assertSame($others, $this->countRowFor($this->inline($count))['total_files']);
            self::assertSame($others, array_sum(array_column($this->rowsForQuery($builder->buildGroupStructureQuery($state, [], $known)), 1)));
        }
        self::assertNull($builder->buildFilterBreadthQuery($state), 'A rule that keeps the files of every other extension has no breadth in the extension index.');
    }

    /** A folder-view state whose one rule is File Extension is `$extension`, over files that are mkv but one srt. */
    private function extensionState(string $extension): MediaQueryState
    {
        $this->db->exec('CREATE INDEX ' . self::EXTENSION . ' ON media_files(file_extension COLLATE NOCASE, id DESC) WHERE deleted_at IS NULL');
        $this->db->exec("UPDATE media_files SET file_extension = 'mkv'");
        $this->db->exec("UPDATE media_files SET file_extension = 'srt', file_path = '/media/tv/Show/s01e01.srt', filename = 's01e01.srt' WHERE id = 1");
        $state = $this->makeState([]);
        $state->filterRules = [['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => [$extension], 'connector' => 'and']];

        return $state;
    }

    /** A folder-view state whose one rule keeps the files of series, the show of library 10. */
    private function titleKindState(): MediaQueryState
    {
        $this->db->exec('CREATE TABLE media_items (id INTEGER PRIMARY KEY, media_title_id INTEGER)');
        $this->db->exec('CREATE TABLE media_titles (id INTEGER PRIMARY KEY, kind TEXT, release_year INTEGER)');
        $this->db->exec('CREATE TABLE media_entry_items (media_entry_id INTEGER, media_item_id INTEGER, position INTEGER)');
        $this->db->exec("INSERT INTO media_titles (id, kind) VALUES (1, 'series'), (2, 'movie')");
        $this->db->exec('INSERT INTO media_items (id, media_title_id) VALUES (1, 1), (2, 2)');
        $this->db->exec('UPDATE media_files SET media_item_id = 1 WHERE id IN (1, 2)');
        $this->db->exec('UPDATE media_files SET media_item_id = 2 WHERE id = 3');
        $state = $this->makeState([]);
        $state->filterRules = [['source' => 'title', 'field' => 'kind', 'operator' => 'eq', 'values' => ['series']]];

        return $state;
    }

    /** A folder-view state whose Whole folder membership holds two folders. */
    private function wholeFolderMembership(): MediaQueryState
    {
        $this->db->exec('CREATE TEMP TABLE fc_groups (directory TEXT NOT NULL, media_title_id INTEGER, match_count INTEGER NOT NULL)');
        $this->db->exec("INSERT INTO fc_groups VALUES ('/media/tv/Show', NULL, 1), ('/media/lib/Show', NULL, 1)");
        $this->db->exec('CREATE INDEX temp.idx_fc_groups ON fc_groups (directory, media_title_id)');

        return $this->makeState([])->withFilterMembership(new FilterMembership(AdditionalFiles::WholeFolder, 'fc_groups'), $this->makeState([]));
    }

    /** A folder-view state scoped to a directory whose shape has been resolved. */
    private function directoryScope(): MediaQueryState
    {
        $state = $this->makeState([], false, '/media/lib/Show');
        $state->pathScopeIsFile = false;

        return $state;
    }

    /** A folder-view state scoped to a path that names a live file. */
    private function fileScope(): MediaQueryState
    {
        $state = $this->makeState([], false, '/media/lib/Movie.mkv');
        $state->pathScopeIsFile = true;

        return $state;
    }

    /**
     * The indexed expression as SQLite itself stored it, read back from sqlite_master so
     * the comparison cannot drift from the index this suite creates.
     */
    private function indexedExpressionOf(string $indexName): string
    {
        $sql = RowCast::string(
            $this->db->querySingle("SELECT sql FROM sqlite_master WHERE name = '{$indexName}'"),
        );
        $open = strpos($sql, '(');
        $close = strrpos($sql, ')');
        self::assertIsInt($open);
        self::assertIsInt($close);

        return substr($sql, $open + 1, $close - $open - 1);
    }

    /**
     * Binds a BuiltQuery and returns its query plan.
     *
     * @return list<string>
     */
    private function planForQuery(BuiltQuery $query): array
    {
        return $this->planFor($this->inline($query));
    }

    /**
     * Writes each folder of the rows in small letters, for plans that may name a group by any spelling.
     *
     * @param list<array{string, int}> $rows
     * @return list<array{string, int}>
     */
    private function withoutCase(array $rows): array
    {
        return array_map(static fn(array $row): array => [strtolower($row[0]), $row[1]], $rows);
    }

    /** @return list<array{string, int}> */
    private function rowsForQuery(BuiltQuery $query): array
    {
        return $this->rowsFor($this->inline($query));
    }

    /** @return list<array<string, mixed>> */
    private function rawRowsFor(BuiltQuery $query): array
    {
        $result = $this->db->query($this->inline($query));
        self::assertNotFalse($result);

        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Substitutes the bindings so the existing plan/row helpers can keep taking a plain
     * string. Test-only, and safe: every value here is a fixture path this test wrote.
     */
    private function inline(BuiltQuery $query): string
    {
        $sql = $query->sql;
        foreach ($query->bindings as $name => [$value, $_type]) {
            $sql = str_replace($name, "'" . str_replace("'", "''", (string) $value) . "'", $sql);
        }

        return $sql;
    }

    /**
     * @return list<array{string, int}>
     */
    private function rowsFor(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result);

        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = [RowCast::string($row['group_label'] ?? null), RowCast::int($row['cnt'] ?? null)];
        }

        return $rows;
    }

    /** @return array{total_files: int, total_dirs: int} */
    private function countRowFor(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result, 'The generated count SQL must prepare — INDEXED BY names a usable index.');

        $row = $result->fetchArray(SQLITE3_ASSOC);
        self::assertIsArray($row);

        return [
            'total_files' => RowCast::int($row['total_files'] ?? null),
            'total_dirs'  => RowCast::int($row['total_dirs'] ?? null),
        ];
    }
}
