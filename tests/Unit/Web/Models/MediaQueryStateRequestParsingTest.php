<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Models;

use App\MediaTable\Fields\MediaTableMetadata;
use App\Web\Http\Request;
use App\Web\Models\MediaQueryState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every query parameter `/media` accepts, and what it becomes.
 *
 * ## Why this is the app's trust boundary and not merely parsing
 *
 * `fromRequest()` is the only thing between a URL anyone can type and the state the whole
 * media stack plans from: the sort key picks an `INDEXED BY`, the view picks a query
 * shape, and `library_ids` becomes an inlined integer list in SQL. Nothing downstream
 * re-validates any of it, because this is where validation lives.
 *
 * So each parameter has two answers worth pinning, and this file pins both:
 *
 *  - what a good value becomes. The value survives, in the canonical form the rest of
 *    the stack matches on (lowercased, trimmed, one of a closed set);
 *  - what a bad value becomes. A *named* fallback, never an error and never the raw
 *    input. A `sort` nobody recognizes falls back to `file.file_path`; a `view` falls back
 *    to `flat`; a non-numeric `library_ids` entry is dropped rather than becoming `0`,
 *    which would be a library id that matches nothing while looking like a filter.
 *
 * The fallbacks are where the risk concentrates, and they are all silent by construction.
 * a request with a typo'd `view` renders a perfectly good page of the wrong shape.
 */
final class MediaQueryStateRequestParsingTest extends TestCase
{
    /** The headers HTMX puts on a swap, and on the virtual-scroll fetch that imitates one. */
    private const array HTMX = ['HX-Request' => 'true'];

    /** The headers the virtual-scroll fetch sets on its own, without HTMX in the request. */
    private const array XHR = ['X-Requested-With' => 'XMLHttpRequest'];

    /**
     * @param array<string, mixed> $query
     * @param array<string, string> $headers
     */
    private function stateFor(array $query, array $headers = []): MediaQueryState
    {
        return MediaQueryState::fromRequest(new Request('GET', '/media', $query, $headers));
    }

    public function testComparisonColumnsRequireTheExplicitOneFlag(): void
    {
        self::assertTrue($this->stateFor(['show_comparison_columns' => '1'])->showComparisonColumns);
        self::assertFalse($this->stateFor(['show_comparison_columns' => '0'])->showComparisonColumns);
        self::assertFalse($this->stateFor(['show_comparison_columns' => 'true'])->showComparisonColumns);
        self::assertFalse($this->stateFor([])->showComparisonColumns);
    }

    public function testTheTabsColumnDraftIsReadAsSent(): void
    {
        self::assertSame('^file.filename,-title.title', $this->stateFor(['column_draft' => ' ^file.filename,-title.title '])->columnDraft);
        self::assertSame('', $this->stateFor([])->columnDraft);
    }

    public function testTaskContextIsVisibleUnlessTheInverseFlagIsExplicitlyOne(): void
    {
        self::assertFalse($this->stateFor(['hide_task_context' => '1'])->showTaskContextColumns);
        self::assertTrue($this->stateFor(['hide_task_context' => '0'])->showTaskContextColumns);
        self::assertTrue($this->stateFor(['hide_task_context' => 'true'])->showTaskContextColumns);
        self::assertTrue($this->stateFor([])->showTaskContextColumns);
    }

    /**
     * `type` is a closed set, matched case- and whitespace-insensitively, with `all` as
     * the fallback.
     *
     * The fallback direction matters: an unrecognized type must widen to everything, never
     * narrow. `type` compiles to a predicate on the identity chain, so falling back to a
     * *specific* type would silently hide rows the user did not ask to hide.
     */
    #[DataProvider('typeProvider')]
    public function testTheTypeFilterIsAClosedSetThatFallsBackToAll(string $raw, string $expected): void
    {
        self::assertSame($expected, $this->stateFor(['type' => $raw])->type);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function typeProvider(): array
    {
        return [
            'all'          => ['all', 'all'],
            'movie'        => ['movie', 'movie'],
            'episode'      => ['episode', 'episode'],
            'other'        => ['other', 'other'],
            'uppercase'    => ['MOVIE', 'movie'],
            'padded'       => ['  episode  ', 'episode'],
            'unknown'      => ['series', 'all'],
            'empty'        => ['', 'all'],
            'sql-ish junk' => ["movie' OR 1=1", 'all'],
        ];
    }

    /**
     * `view` is a closed set too, and its fallback is `flat`.
     *
     * Each of the three names a different query shape. Flat rows, directory groups, a
     * tree. So an unrecognized value cannot be passed through: `buildIndexHint()` and
     * `folderGroupIndexFor()` both branch on it, and a fourth value would fall through
     * every branch and take the hint with it.
     */
    #[DataProvider('viewProvider')]
    public function testTheViewIsAClosedSetThatFallsBackToFlat(string $raw, string $expected): void
    {
        self::assertSame($expected, $this->stateFor(['view' => $raw])->view);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function viewProvider(): array
    {
        return [
            'flat'      => ['flat', 'flat'],
            'folder'    => ['folder', 'folder'],
            'tree'      => ['tree', 'tree'],
            'uppercase' => ['FOLDER', 'folder'],
            'padded'    => [" tree\t", 'tree'],
            'unknown'   => ['grid', 'flat'],
            'empty'     => ['', 'flat'],
        ];
    }

    /**
     * The Posters view is read as Folder view in every statement, and the reader's choice stays
     * Posters. An address saved while the view was called Titles, with `view=titles`, opens the
     * Posters view too, because a bookmark or a link kept in a note cannot be migrated.
     */
    #[DataProvider('postersViewProvider')]
    public function testThePostersViewIsReadAsFolderViewAndStaysChosen(string $raw): void
    {
        $state = $this->stateFor(['view' => $raw]);

        self::assertSame('folder', $state->view);
        self::assertTrue($state->postersView);
        self::assertSame('posters', $state->viewName());
    }

    /** @return array<string, array{0: string}> */
    public static function postersViewProvider(): array
    {
        return [
            'posters'          => ['posters'],
            'uppercase'        => ['POSTERS'],
            'the earlier name' => ['titles'],
            'earlier, padded'  => [' Titles '],
        ];
    }

    /**
     * `dir` is `asc` only when it says so; everything else is `desc`.
     *
     * The asymmetry is deliberate and worth stating: this is not a closed set with a
     * fallback but a single test against one word, so the *shape* of a change here (making
     * `desc` the tested word instead) would invert every default ordering in the app while
     * still passing a test that only checked `asc`.
     */
    #[DataProvider('directionProvider')]
    public function testTheSortDirectionIsAscendingOnlyWhenItSaysSo(string $raw, string $expected): void
    {
        self::assertSame($expected, $this->stateFor(['dir' => $raw])->dir);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function directionProvider(): array
    {
        return [
            'asc'       => ['asc', 'asc'],
            'uppercase' => ['ASC', 'asc'],
            'mixed'     => ['Asc', 'asc'],
            'desc'      => ['desc', 'desc'],
            'unknown'   => ['sideways', 'desc'],
            'empty'     => ['', 'desc'],
            // Not trimmed. Only lowercased. So a padded value is not `asc`.
            'padded'    => [' asc ', 'desc'],
        ];
    }

    /** `page` is at least 1, however it is asked for. */
    #[DataProvider('pageProvider')]
    public function testThePageNumberIsNeverBelowOne(mixed $raw, int $expected): void
    {
        self::assertSame($expected, $this->stateFor(['page' => $raw])->page);
    }

    /** @return array<string, array{0: mixed, 1: int}> */
    public static function pageProvider(): array
    {
        return [
            'first'     => ['1', 1],
            'a page'    => ['7', 7],
            'zero'      => ['0', 1],
            'negative'  => ['-3', 1],
            'not a number' => ['abc', 1],
            'empty'     => ['', 1],
        ];
    }

    /** An absent `page` is the first page. */
    public function testAnAbsentPageIsTheFirstPage(): void
    {
        self::assertSame(1, $this->stateFor([])->page);
    }

    /**
     * `library_ids` is a comma list of positive integers; everything else is dropped.
     *
     * Dropping rather than coercing is the load-bearing half. The parsed ids are inlined
     * into SQL as integers (they are validated here precisely so they can be), and a `0`
     * from `(int)'abc'` would be a library id that exists nowhere. A filter that silently
     * matches nothing while the chip above the table says a library is selected.
     *
     * `__all__` and `__none__` are the UI's own sentinels for "no library filter" and both
     * resolve to the empty list: the difference between them is a *display* state the
     * control keeps, not a query.
     *
     * @param list<int> $expected
     */
    #[DataProvider('libraryIdsProvider')]
    public function testLibraryIdsKeepsOnlyPositiveIntegers(string $raw, array $expected): void
    {
        self::assertSame($expected, $this->stateFor(['library_ids' => $raw])->activeLibraryIds);
    }

    /** @return array<string, array{0: string, 1: list<int>}> */
    public static function libraryIdsProvider(): array
    {
        return [
            'one id'            => ['3', [3]],
            'several'           => ['3,7,11', [3, 7, 11]],
            'padded entries'    => [' 3 , 7 ', [3, 7]],
            'zero is dropped'   => ['0,3', [3]],
            'negatives dropped' => ['-1,3', [3]],
            'junk dropped'      => ['abc,3', [3]],
            'all junk'          => ['abc,def', []],
            'empty entries'     => ['3,,7', [3, 7]],
            'the all sentinel'  => ['__all__', []],
            'the none sentinel' => ['__none__', []],
            'empty'             => ['', []],
            // The list is not deduped or reordered here. The query builder inlines it as
            // written, and an `IN (3, 3)` is the same set as `IN (3)`.
            'duplicates kept'   => ['3,3', [3, 3]],
        ];
    }

    /**
     * `style_preset_ids` has three states, and `__all__` is a value rather than a clearing
     * sentinel.
     *
     * This is the one list parameter where a sentinel survives into the state: "every style
     * preset" is a real selection the renderer acts on, whereas `__none__` (and an absent
     * parameter) mean "no styles". Folding `__all__` into the empty list. The shape the
     * library-ids parser uses. Would silently turn every styled cell plain.
     *
     * @param list<string> $expected
     */
    #[DataProvider('stylePresetProvider')]
    public function testTheStylePresetListDistinguishesAllFromNone(string $raw, array $expected): void
    {
        self::assertSame($expected, $this->stateFor(['style_preset_ids' => $raw])->activeStylePresetIds);
    }

    /** @return array<string, array{0: string, 1: list<string>}> */
    public static function stylePresetProvider(): array
    {
        return [
            'all is kept as a value' => ['__all__', ['__all__']],
            'none clears'            => ['__none__', []],
            'empty clears'           => ['', []],
            'one preset'             => ['aaaaaaaa', ['aaaaaaaa']],
            'several'                => ['aaaaaaaa,bbbbbbbb', ['aaaaaaaa', 'bbbbbbbb']],
            'padded entries'         => [' aaaaaaaa , bbbbbbbb ', ['aaaaaaaa', 'bbbbbbbb']],
            'blank entries dropped'  => ['aaaaaaaa,,bbbbbbbb', ['aaaaaaaa', 'bbbbbbbb']],
        ];
    }

    /**
     * `task_result_job_id` is a positive job id or nothing at all.
     *
     * Null and 0 are not interchangeable downstream: null means "no task-result scope" and
     * the query adds no restriction, while a 0 would restrict the table to a job that does
     * not exist and show an empty library.
     */
    #[DataProvider('taskResultJobIdProvider')]
    public function testTheTaskResultScopeIsAPositiveJobIdOrNothing(mixed $raw, ?int $expected): void
    {
        self::assertSame($expected, $this->stateFor(['task_result_job_id' => $raw])->taskResultJobId);
    }

    /** @return array<string, array{0: mixed, 1: int|null}> */
    public static function taskResultJobIdProvider(): array
    {
        return [
            'a job'        => ['18314', 18314],
            'zero'         => ['0', null],
            'negative'     => ['-1', null],
            'not a number' => ['abc', null],
            'empty'        => ['', null],
        ];
    }

    /** An absent task-result scope is null, not 0. */
    public function testAnAbsentTaskResultScopeIsNull(): void
    {
        self::assertNull($this->stateFor([])->taskResultJobId);
    }

    /** `work_folder_id` is a positive id or nothing, and the hidden work folders never come from the request. */
    public function testTheWorkFolderScopeIsAPositiveIdAndTheHiddenListIsNotARequestParameter(): void
    {
        self::assertSame(7, $this->stateFor(['work_folder_id' => '7'])->workFolderId);
        self::assertNull($this->stateFor(['work_folder_id' => '0'])->workFolderId);
        self::assertNull($this->stateFor([])->workFolderId);
        self::assertSame([], $this->stateFor(['hidden_library_ids' => '7', 'hiddenLibraryIds' => '7'])->hiddenLibraryIds);
    }

    /** Blank query and path values disable their scopes, and case is preserved. */
    public function testTheQueryAndPathAreTrimmedWithCasePreserved(): void
    {
        $state = $this->stateFor(['q' => '  brooklyn nine-nine  ', 'path' => "  /media/tv/Show \t"]);

        self::assertSame('brooklyn nine-nine', $state->q);
        self::assertSame('/media/tv/Show', $state->path);

        $whitespaceOnly = $this->stateFor(['q' => '   ', 'path' => '   ']);
        self::assertSame('', $whitespaceOnly->q, 'A blank search must read as no search.');
        self::assertSame('', $whitespaceOnly->path, 'A blank path must read as no path scope.');

        // Case is the user's: the search is matched case-insensitively in SQL, and
        // lowercasing here would lose what they typed from the box they typed it in.
        self::assertSame('Brooklyn', $this->stateFor(['q' => 'Brooklyn'])->q);
    }

    #[DataProvider('pathSeparatorsProvider')]
    public function testWindowsPathsMatchTheStoredSeparatorsWithoutLosingTrailingScope(string $path, string $expected): void
    {
        self::assertSame($expected, $this->stateFor(['path' => $path])->path);
    }

    /** @return array<string, array{string, string}> */
    public static function pathSeparatorsProvider(): array
    {
        return [
            'drive path' => ['C:\\media\\Series-LQ\\Show (2020)', 'C:/media/Series-LQ/Show (2020)'],
            'mixed path' => ['C:\\media\\Series-LQ/Show (2020)', 'C:/media/Series-LQ/Show (2020)'],
            'UNC path' => ['\\\\nas\\media\\Series-LQ\\Show (2020)', '//nas/media/Series-LQ/Show (2020)'],
            'descendants only' => ['C:\\media\\Series-LQ\\', 'C:/media/Series-LQ/'],
        ];
    }

    /**
     * Every request pages in the grid's block size, whatever page size a URL names, so a
     * hand-edited URL never builds one unbounded statement.
     */
    public function testEveryRequestPagesInTheGridsBlockSize(): void
    {
        foreach ([[], ['per_page' => 'ALL'], ['per_page' => '1'], ['per_page' => '']] as $query) {
            $state = $this->stateFor($query);

            self::assertSame('virtual', $state->mode);
            self::assertSame(MediaTableMetadata::GRID_BLOCK_ROWS, $state->perPage);
        }
    }

    /**
     * The query-plan flags are programmatic, never parsed.
     *
     * Both decide a *plan* rather than a row set, and both are set later by the paginator.
     * A request that could set them would let a URL choose the query plan. And
     * `directChildrenOnly` in particular changes what the WHERE clause means, so a
     * request-settable one would be a path scope the user did not ask for.
     */
    public function testThePlanFlagsCannotBeSetFromTheQueryString(): void
    {
        $state = $this->stateFor([
            'directChildrenOnly' => '1',
            'direct_children_only' => '1',
            'pathScopeIsFile' => '1',
            'path_scope_is_file' => '1',
        ]);

        self::assertFalse($state->directChildrenOnly);
        self::assertNull($state->pathScopeIsFile);
    }

    /**
     * The one total a request may carry, and the shapes that refuse it.
     *
     * The canvas grid sends back the total it already holds so a block it fetches reports it
     * instead of counting the filtered set again, and the first page is included: every
     * first render of the table is a server-rendered shell swap, which recomputes the total
     * and resets the grid. The refusals are what keep the parameter from answering a
     * question the request is actually asking. Only the grid's block fetch adds it, and it
     * sets X-Requested-With, so a full-page request carrying it by hand is ignored, and a
     * non-positive value is no answer.
     *
     * @param array<string, string> $query
     * @param array<string, string> $headers
     */
    #[DataProvider('knownTotalRowsProvider')]
    public function testTheKnownTotalIsAcceptedOnlyFromAGridFetch(
        array $query,
        ?int $expected,
        array $headers = self::HTMX,
    ): void {
        self::assertSame($expected, $this->stateFor($query, $headers)->knownTotalRows);
    }

    /** @return array<string, array{0: array<string, string>, 1: int|null, 2?: array<string, string>}> */
    public static function knownTotalRowsProvider(): array
    {
        $virtual = static fn(string $page, string $total): array => [
            'page' => $page, 'known_total_rows' => $total,
        ];

        return [
            'a later virtual page'  => [$virtual('2', '685534'), 685534],
            'the first page'        => [$virtual('1', '685534'), 685534],
            'an XHR without HTMX'   => [$virtual('1', '685534'), 685534, self::XHR],
            'a full-page request'   => [$virtual('2', '685534'), null, []],
            'zero'                  => [$virtual('2', '0'), null],
            'negative'              => [$virtual('2', '-5'), null],
            'not a number'          => [$virtual('2', 'lots'), null],
            'absent'                => [['page' => '2'], null],
        ];
    }
}
