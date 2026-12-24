<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\BuiltQuery;
use App\Web\Models\MediaQueryState;
use App\Web\Query\FolderGroupQueryBuilder;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Query\TaskResultColumnSql;
use PHPUnit\Framework\TestCase;

final class MediaTableQueryBuilderTest extends TestCase
{
    public function testTemplateFieldValuesQueryProjectsMusicAndMultiTrackFields(): void
    {
        $query = (new MediaTableQueryBuilder())->buildTemplateFieldValuesQuery(
            [7, 8],
            ['music.album', 'audio.sampling_rate'],
        );

        self::assertStringContainsString('mm."album" AS col_music_album', $query->sql);
        self::assertStringContainsString('FROM mediainfo_audio_tracks mt', $query->sql);
        self::assertStringContainsString('LEFT JOIN mediainfo_music_tags mm', $query->sql);
        self::assertSame([7, 8], $this->boundValues($query->bindings));
    }

    /**
     * Build a minimal MediaQueryState.
     *
     * @param array<string, mixed> $overrides
     */
    private function makeState(array $overrides = []): MediaQueryState
    {
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->sort = 'created_at';
        $state->dir = 'desc';
        $state->page = 1;
        $state->perPage = 1000;
        $state->view = 'flat';
        $state->path = '';
        $state->activeLibraryIds = [];
        $state->filterPresetId = null;
        $state->columnPresetId = null;
        $state->mode = 'paged';
        $state->filterRules = [];

        foreach ($overrides as $key => $value) {
            $state->$key = $value;
        }

        return $state;
    }

    /**
     * The COUNT query this state compiles to. The public entry point the repository
     * calls, standing in for the private `buildWhere()` these tests used to reflect into.
     *
     * The WHERE assertions below all read this statement, which is stricter than the
     * fragment was: a condition is only correct if the joins it references are in the
     * same query, and the fragment could not see them.
     */
    private function buildWhereFragment(MediaQueryState $state): BuiltQuery
    {
        return (new MediaTableQueryBuilder())->buildCountQuery($state);
    }

    /** Convenience: the generated SQL string. */
    private function buildWhere(MediaQueryState $state): string
    {
        return $this->buildWhereFragment($state)->sql;
    }

    /**
     * The list of bound values (dropping the SQLITE3_* type tag).
     *
     * @param array<string, array{0: int|float|string|null, 1: int}> $bindings
     * @return list<int|float|string|null>
     */
    private function boundValues(array $bindings): array
    {
        return array_values(array_map(
            static fn(array $binding): int|float|string|null => $binding[0],
            $bindings,
        ));
    }

    // -------------------------------------------------------------------------
    // Task-results restriction
    // -------------------------------------------------------------------------

    public function testTaskResultJobIdRestrictsToResultBearingRows(): void
    {
        $state = $this->makeState(['taskResultJobId' => 42]);
        $query = $this->buildWhereFragment($state);
        $sql = $query->sql;

        self::assertStringContainsString('"runtime"."job_files"', $sql);
        self::assertStringContainsString('job_id = :v1', $sql);
        self::assertSame([42, SQLITE3_INTEGER], $query->bindings[':v1']);
        self::assertStringContainsString('matched = 1', $sql);
        self::assertStringContainsString('data_group_id IS NOT NULL', $sql);
        self::assertStringContainsString('data_json IS NOT NULL', $sql);
    }

    public function testNoTaskResultJobIdProducesNoRestriction(): void
    {
        $state = $this->makeState();
        $sql = $this->buildWhere($state);

        self::assertStringNotContainsString('job_files', $sql);
    }

    // -------------------------------------------------------------------------
    // Path scoping
    // -------------------------------------------------------------------------

    public function testPathEmptyProducesNoPathCondition(): void
    {
        $state = $this->makeState(['path' => '']);
        $sql = $this->buildWhere($state);

        self::assertStringNotContainsString('mf.file_path >=', $sql);
    }

    public function testPathWithTrailingSlashUsesSeekableRange(): void
    {
        $state = $this->makeState(['path' => '/media/movies/']);
        $fragment = $this->buildWhereFragment($state);

        // Seekable range shape preserved; the prefix is bound, not quoted inline.
        self::assertStringContainsString('mf.file_path >=', $fragment->sql);
        self::assertStringContainsString('AND mf.file_path <', $fragment->sql);
        self::assertContains('/media/movies/', $this->boundValues($fragment->bindings));
        self::assertContains('/media/movies0', $this->boundValues($fragment->bindings));
    }

    public function testPathWithoutTrailingSlashMatchesChildrenAndExact(): void
    {
        $state = $this->makeState(['path' => '/media/movies']);
        $fragment = $this->buildWhereFragment($state);

        self::assertStringContainsString('mf.file_path >=', $fragment->sql);
        self::assertStringContainsString('AND mf.file_path <', $fragment->sql);
        self::assertStringContainsString('mf.file_path =', $fragment->sql);

        $bound = $this->boundValues($fragment->bindings);
        self::assertContains('/media/movies/', $bound);
        self::assertContains('/media/movies', $bound);
    }

    // -------------------------------------------------------------------------
    // Direct-children mode
    // -------------------------------------------------------------------------

    public function testDirectChildrenOnlyProducesGroupLabelEqualityPredicate(): void
    {
        $state = $this->makeState([
            'path'               => '/media/movies',
            'directChildrenOnly' => true,
        ]);
        $fragment = $this->buildWhereFragment($state);

        // Fast path: exact match on the directory column (uses idx_media_files_sort_group_file_extension).
        self::assertStringContainsString('mf.directory =', $fragment->sql);
        self::assertContains('/media/movies', $this->boundValues($fragment->bindings));
        // No instr() scan and no file_path range condition.
        self::assertStringNotContainsString('instr(substr(', $fragment->sql);
        self::assertStringNotContainsString('mf.file_path >=', $fragment->sql);
    }

    public function testDirectChildrenOnlyFalseUsesPathOrDescendants(): void
    {
        $state = $this->makeState(['path' => '/media/movies']);
        $fragment = $this->buildWhereFragment($state);

        self::assertStringNotContainsString('instr(substr(', $fragment->sql);
        self::assertStringContainsString('mf.file_path >=', $fragment->sql);
        self::assertStringContainsString('mf.file_path =', $fragment->sql);

        $bound = $this->boundValues($fragment->bindings);
        self::assertContains('/media/movies/', $bound);
        self::assertContains('/media/movies', $bound);
    }

    public function testDirectChildrenOnlyTrueButEmptyPathNoOp(): void
    {
        $state = $this->makeState([
            'path'               => '',
            'directChildrenOnly' => true,
        ]);
        $sql = $this->buildWhere($state);

        // No path condition at all when path is empty
        self::assertStringNotContainsString('mf.file_path >=', $sql);
        self::assertStringNotContainsString('instr(substr(', $sql);
    }

    public function testDirectChildrenOnlyBindsPathWithSingleQuoteWithoutEscaping(): void
    {
        // A path with a single quote must be carried safely as a bound value. Never
        // hand-escaped into the SQL string (the O'Brien-class regression probe).
        $state = $this->makeState([
            'path'               => "/media/tv_it's/season_1",
            'directChildrenOnly' => true,
        ]);
        $fragment = $this->buildWhereFragment($state);

        self::assertStringContainsString('mf.directory =', $fragment->sql);
        // The raw value (single quote intact, underscores intact) is the bound value.
        self::assertContains("/media/tv_it's/season_1", $this->boundValues($fragment->bindings));
        // No SQL-level quote doubling anywhere. The value never touched the string.
        self::assertStringNotContainsString("''", $fragment->sql);
        self::assertStringNotContainsString('instr(substr(', $fragment->sql);
    }

    // -------------------------------------------------------------------------
    // Multi-track column exclusion (batch-fetched separately by
    // MediaTableService::resolveMultiTrackColumns() instead of correlated subqueries here)
    // -------------------------------------------------------------------------

    public function testBuildDataQueryExcludesMultiTrackColumnsFromSelect(): void
    {
        $builder = new MediaTableQueryBuilder();
        $state = $this->makeState();

        $sql = $builder->buildDataQuery($state, ['file.filename', 'video.format', 'audio.language'])->sql;

        self::assertStringContainsString('AS col_file_filename', $sql);
        self::assertStringNotContainsString('col_video_format', $sql);
        self::assertStringNotContainsString('col_audio_language', $sql);
        self::assertStringNotContainsString('group_concat', $sql);
    }

    public function testBuildSingleRowQueryExcludesMultiTrackColumnsFromSelect(): void
    {
        $builder = new MediaTableQueryBuilder();

        $sql = $builder->buildSingleRowQuery(42, ['file.filename', 'video.format'])->sql;

        self::assertStringContainsString('AS col_file_filename', $sql);
        self::assertStringNotContainsString('col_video_format', $sql);
        self::assertStringNotContainsString('group_concat', $sql);
    }

    public function testBuildSingleRowQueryRestrictsAnActiveTaskResultToResultBearingRows(): void
    {
        $query = (new MediaTableQueryBuilder())->buildSingleRowQuery(42, ['file.filename'], 77);

        self::assertStringContainsString('"runtime"."job_files"', $query->sql);
        self::assertStringContainsString(
            '(matched = 1 OR data_group_id IS NOT NULL OR data_json IS NOT NULL)',
            $query->sql,
        );
        self::assertSame([42, 77], array_values(array_map(
            static fn(array $binding) => $binding[0],
            $query->bindings,
        )));
    }

    public function testSortingByMultiTrackColumnOrdersByItsTracks(): void
    {
        $builder = new MediaTableQueryBuilder();
        // The column is excluded from the SELECT, so the ORDER BY reads the tracks itself
        // rather than an alias the query never projects.
        $state = $this->makeState(['sort' => 'audio.format', 'dir' => 'desc', 'perPage' => null]);

        $sql = $builder->buildDataQuery($state, [])->sql;
        $orderBy = (string) strstr($sql, 'ORDER BY COALESCE((SELECT');

        self::assertStringNotContainsString('col_audio_format', $sql);
        self::assertStringContainsString('FROM mediainfo_audio_tracks sort_track', $orderBy);
        self::assertStringEndsWith('DESC, mf.filename COLLATE NOCASE ASC, mf.id ASC', $orderBy);
        self::assertStringNotContainsString('INDEXED BY idx_media_files_sort_file_path', $sql);
    }

    public function testSortingByAResultColumnOrdersByTheRunsValueWithoutASortIndex(): void
    {
        $builder = new MediaTableQueryBuilder();
        $columns = [['key' => 'deviation_pct', 'label' => 'Size Deviation %', 'type' => 'decimal', 'scope' => 'file']];
        foreach (['flat', 'folder'] as $view) {
            $state = $this->makeState([
                'sort' => 'task_result.deviation_pct', 'dir' => 'desc', 'perPage' => 200, 'view' => $view,
                'taskResultJobId' => 9, 'taskResultColumns' => TaskResultColumnSql::forRun(9, $columns, true),
            ]);

            $sql = $view === 'flat'
                ? $builder->buildDataQuery($state, [])->sql
                : $builder->buildFolderSliceQuery($state, [])->sql;
            $orderBy = (string) strstr($sql, 'ORDER BY');

            self::assertStringNotContainsString('INDEXED BY', $sql, $view);
            self::assertStringContainsString('json_extract(trf.data_json', $orderBy, $view);
            self::assertStringContainsString('DESC NULLS LAST, mf.file_path ASC, mf.id ASC', $orderBy, $view);
        }
    }

    // -------------------------------------------------------------------------
    // Music Tags group (mediainfo_music_tags). Single-row satellite join
    // -------------------------------------------------------------------------

    public function testSelectingAMusicColumnJoinsMediaInfoMusic(): void
    {
        $builder = new MediaTableQueryBuilder();
        $state = $this->makeState();

        $sql = $builder->buildDataQuery($state, ['file.filename', 'music.album'])->sql;

        self::assertStringContainsString('LEFT JOIN mediainfo_music_tags mm ON mm.media_file_id = mf.id', $sql);
        self::assertStringContainsString('AS col_music_album', $sql);
    }

    public function testFilteringOnMusicJoinsMediaInfoMusicEvenInCountQuery(): void
    {
        $builder = new MediaTableQueryBuilder();
        $state = $this->makeState([
            'filterRules' => [['source' => 'music', 'field' => 'album', 'operator' => 'eq', 'values' => ['X']]],
        ]);

        $sql = $builder->buildCountQuery($state, [])->sql;

        self::assertStringContainsString('LEFT JOIN mediainfo_music_tags mm ON mm.media_file_id = mf.id', $sql);
    }

    public function testFilteringOnPeopleJoinsMediaTitlesForTheAlbumLevelExists(): void
    {
        $builder = new MediaTableQueryBuilder();
        $state = $this->makeState([
            'filterRules' => [['source' => 'people', 'field' => 'performer', 'operator' => 'neq', 'values' => ['M2M']]],
        ]);

        $sql = $builder->buildCountQuery($state, [])->sql;

        // The album-level EXISTS references mt.id, so media_titles must be joined. (Only the
        // broad-match operators still compile to that EXISTS. See FilterConditionBuilder.)
        self::assertStringContainsString('LEFT JOIN media_titles mt', $sql);
        self::assertStringContainsString('media_entry_people', $sql);
    }

    // -------------------------------------------------------------------------
    // Servarr Title satellite. Joined on its own flag, not on media_titles
    // -------------------------------------------------------------------------

    /**
     * The `mmt` ON clause is a correlated scalar subquery, so joining it alongside
     * media_titles cost one mediamanager_titles seek per candidate row for every query that
     * merely showed or filtered a title column (measured on a large production copy:
     * a title-filtered count 879ms -> 725ms, the unfiltered folder data query 759ms ->
     * 693ms). It belongs to needs_mediamanager_title, which was already computed.
     */
    public function testTitleColumnsAloneDoNotDragInTheServarrTitleSatellite(): void
    {
        $builder = new MediaTableQueryBuilder();
        $state = $this->makeState();

        $sql = $builder->buildDataQuery($state, ['file.filename', 'title.title'])->sql;

        self::assertStringContainsString('LEFT JOIN media_titles mt', $sql);
        self::assertStringNotContainsString('mediamanager_titles mmt', $sql);
    }

    public function testServarrTitleColumnStillJoinsTheSatelliteAndItsTitle(): void
    {
        $builder = new MediaTableQueryBuilder();
        $state = $this->makeState();

        $sql = $builder->buildDataQuery($state, ['file.filename', 'mediamanager_title.slug'])->sql;

        // The mmt ON clause references mt.id, so media_titles must come with it.
        self::assertStringContainsString('LEFT JOIN media_titles mt', $sql);
        self::assertStringContainsString('LEFT JOIN mediamanager_titles mmt', $sql);
    }

    /**
     * A mediamanager_file custom-formats filter reads its rows inside its own EXISTS, so it
     * joins neither mediamanager_files nor the title satellite's winning row.
     */
    public function testServarrFileFilterJoinsNoSatellite(): void
    {
        $builder = new MediaTableQueryBuilder();
        $state = $this->makeState([
            'filterRules' => [['source' => 'mediamanager_file', 'field' => 'custom_formats', 'operator' => 'eq', 'values' => ['1']]],
        ]);

        $sql = $builder->buildCountQuery($state, [])->sql;

        self::assertStringNotContainsString('LEFT JOIN mediamanager_files mmf', $sql);
        self::assertStringNotContainsString('LEFT JOIN mediamanager_titles mmt', $sql);
    }

    // -------------------------------------------------------------------------
    // Index hints yield to a media-item semi-join
    // -------------------------------------------------------------------------

    /**
     * INDEXED BY is a hard constraint: forcing the sort index over a query whose filter
     * compiled to a `mf.media_item_id` semi-join takes away the one seek that makes it fast
     * (429ms forced vs 35ms free, person-filter data query on a copy of a large library). The
     * unfiltered page must keep its hint. That is what the hint was added for.
     */
    public function testASeekableIdentityFilterDropsTheForcedSortIndex(): void
    {
        $builder = new MediaTableQueryBuilder();

        $unfiltered = $builder->buildDataQuery($this->makeState(), ['file.filename'])->sql;
        self::assertStringContainsString('INDEXED BY idx_media_files_sort', $unfiltered);

        $filtered = $builder->buildDataQuery($this->makeState([
            'filterRules' => [['source' => 'people', 'field' => 'person', 'operator' => 'eq', 'values' => ['Tom Cruise']]],
        ]), ['file.filename'])->sql;
        self::assertStringNotContainsString('INDEXED BY', $filtered);
    }

    public function testAFolderGroupQueryAlsoYieldsItsForcedIndexToASemiJoin(): void
    {
        $builder = new FolderGroupQueryBuilder();
        $state = $this->makeState([
            'view'             => 'folder',
            'activeLibraryIds' => [7],
            'filterRules'      => [['source' => 'people', 'field' => 'person', 'operator' => 'eq', 'values' => ['Tom Cruise']]],
        ]);

        // Without the override the single-library branch would force
        // idx_media_files_group_dir_by_library and forbid the media_item seek.
        self::assertStringNotContainsString('INDEXED BY', $builder->buildGroupStructureQuery($state, [])->sql);
        self::assertStringNotContainsString('INDEXED BY', $builder->buildGroupCountQuery($state, [])->sql);
    }

    // -------------------------------------------------------------------------
    // buildSelectionCountQuery. Selection-summary endpoint (files + folders as a unit)
    // -------------------------------------------------------------------------

    public function testSelectionCountQueryWithNoFilesOrFoldersIsANoOp(): void
    {
        $builder = new MediaTableQueryBuilder();
        $state = $this->makeState();

        $query = $builder->buildSelectionCountQuery($state, [], []);

        self::assertSame('SELECT 0 AS cnt', $query->sql);
        self::assertSame([], $query->bindings);
    }

    public function testSelectionCountQueryWithOnlyFileIdsBindsThemAsOneList(): void
    {
        $builder = new MediaTableQueryBuilder();
        $state = $this->makeState();

        $query = $builder->buildSelectionCountQuery($state, [3, 1, 2], []);

        self::assertStringContainsString('COUNT(DISTINCT mf.id)', $query->sql);
        self::assertStringContainsString('FROM (SELECT value AS id FROM json_each(', $query->sql);
        self::assertStringNotContainsString('file_path', $query->sql);
        self::assertSame(['[3,1,2]'], $this->boundValues($query->bindings));
    }

    /**
     * A select all holds hundreds of thousands of ids, and a statement that inlined them grew by
     * megabytes, so the statement is the same whatever the selection holds.
     */
    public function testTheSelectionStatementIsTheSameForAnyNumberOfFilesAndFolders(): void
    {
        $builder = new MediaTableQueryBuilder();
        $state = $this->makeState();
        $folders = array_map(static fn(int $n): string => '/media/Show ' . $n, range(1, 3000));

        $small = $builder->buildSelectionIdsQuery($state, [1, 2], ['/media/Show 1']);
        $large = $builder->buildSelectionIdsQuery($state, range(1, 300_000), $folders);

        self::assertSame($small->sql, $large->sql);
        self::assertCount(2, $large->bindings);
    }

    public function testSelectionCountQueryWithOnlyFolderPathsUsesPathOrDescendants(): void
    {
        $builder = new MediaTableQueryBuilder();
        $state = $this->makeState();

        $query = $builder->buildSelectionCountQuery($state, [], ['/media/Show']);

        self::assertStringNotContainsString('mf.id IN (SELECT value', $query->sql);
        self::assertStringContainsString("sel.file_path >= json_extract(folder.value, '$[0]')", $query->sql);
        self::assertStringContainsString("sel.file_path < json_extract(folder.value, '$[1]')", $query->sql);
        self::assertStringContainsString("sel.file_path = json_extract(folder.value, '$[2]')", $query->sql);
        self::assertSame(['[["/media/Show/","/media/Show0","/media/Show"]]'], $this->boundValues($query->bindings));
    }

    /** The selected files and the files of the selected folders form one list of candidates, which leads the statement. */
    public function testSelectionCountQueryCombinesFilesAndFoldersInOneListOfCandidates(): void
    {
        $builder = new MediaTableQueryBuilder();
        $state = $this->makeState();

        $sql = $builder->buildSelectionCountQuery($state, [1], ['/media/Show'])->sql;

        self::assertMatchesRegularExpression(
            '/FROM \(SELECT value AS id FROM json_each\(:\w+\) UNION ALL SELECT sel\.id .*file_path.*\) candidate CROSS JOIN media_files mf NOT INDEXED ON mf\.id = candidate\.id/s',
            $sql,
        );
    }

    public function testSelectionCountQueryBindsFolderPathWithSingleQuote(): void
    {
        $builder = new MediaTableQueryBuilder();
        $state = $this->makeState();

        $query = $builder->buildSelectionCountQuery($state, [], ["/media/tv_it's/season_1"]);

        // The single quote rides in the bindings, not hand-doubled into the SQL.
        self::assertStringContainsString("/media/tv_it's/season_1", (string) $this->boundValues($query->bindings)[0]);
        self::assertStringNotContainsString("tv_it", $query->sql);
    }

    public function testSelectionCountQueryIgnoresBlankFolderPaths(): void
    {
        $builder = new MediaTableQueryBuilder();
        $state = $this->makeState();

        $query = $builder->buildSelectionCountQuery($state, [], ['', '   ', '/media/Show']);

        // Only the one real path is in the bound list. Blanks are skipped rather than
        // producing an empty-string match.
        self::assertSame(['[["/media/Show/","/media/Show0","/media/Show"]]'], $this->boundValues($query->bindings));
    }

    public function testSelectionCountQueryRespectsActiveFilters(): void
    {
        $builder = new MediaTableQueryBuilder();
        $state = $this->makeState(['activeLibraryIds' => [7]]);

        $sql = $builder->buildSelectionCountQuery($state, [1], [])->sql;

        self::assertStringContainsString('mf.library_id IN (7)', $sql);
        self::assertStringContainsString('mf.deleted_at IS NULL', $sql);
    }
}
