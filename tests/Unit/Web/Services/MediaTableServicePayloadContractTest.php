<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\Config;
use App\Config\Registry\LibraryRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Extensions\ExtensionGroupService;
use App\Library\Libraries\LibraryRepository;
use App\Library\Paths\TitlePathResolver;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Presets\AdditionalFiles;
use App\Tasks\Execution\TaskCatalogRepository;
use App\Web\Models\MediaQueryState;
use App\Web\Models\MediaTableRow;
use App\Web\Repositories\DistinctFilterValueRepository;
use App\Web\Repositories\FieldPopulationRepository;
use App\Web\Repositories\FileHistoryRepository;
use App\Web\Repositories\FolderGrowthRepository;
use App\Web\Repositories\GeneralSearchRepository;
use App\Web\Repositories\MediaDetailRepository;
use App\Web\Repositories\MediaManagerLookupRepository;
use App\Web\Repositories\MediaTableRepository;
use App\Web\Services\FilterVocabularyProvider;
use App\Web\Services\MediaFilterRuleResolver;
use App\Web\Services\MediaRowEnricher;
use App\Web\Services\MediaServerGroupVisibility;
use App\Web\Services\MediaTableContextResolver;
use App\Web\Services\MediaTableService;
use App\Web\Services\StyleEvaluator;
use App\Web\Services\StyleEvaluatorFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\StubConnectionRegistry;

/**
 * The `/media` payload, pinned as a contract.
 *
 * Why a whole file for one array. `fetchRows()` and `fetchPageShell()` build the same payload.
 * The shell is the deferred variant the page renders before the table arrives, and every key the
 * client reads has to be in both. Nothing in the suite asserted a single key of either. A
 * mutation baseline over this file produced 44 `ArrayItem`, 14 `ArrayItemRemoval` and 69
 * `Coalesce` escapes, meaning every entry could be deleted, every `=>` turned into a comparison
 * and every context fallback inverted with the suite green. That is the shape where narrowing a
 * payload deletes stored bindings: the failure is a control that renders with no value, which
 * looks like a styling bug rather than a data one.
 *
 * Three things are asserted here that a single-key spot check cannot:
 *
 * 1. Key parity between the two builders, top level and per nested block. A key added
 *    to one and not the other is exactly how the deferred shell drifts from the render.
 * 2. Field identity, from a state whose every field holds a DIFFERENT value. With
 *    `q`/`type`/`sort`/`dir`/`view`/`path` all distinct, a swapped pair fails; with the
 *    fixture defaults they used to hold, it would not.
 * 3. Both directions of every `?? default`. The value when the context carries one,
 *    and the documented default when it does not.
 */
final class MediaTableServicePayloadContractTest extends TestCase
{
    /** Every context key the payload reads, each holding a value nothing else could produce. */
    private const array FULL_CONTEXT = [
        'visible_column_keys'        => ['ctx.col.a', 'ctx.col.b'],
        'visible_column_configs'     => [['key' => 'ctx.col.a', 'width' => 42]],
        'filter_presets'             => [['id' => 'ctx-filter-preset']],
        'column_presets'             => [['id' => 'ctx-column-preset']],
        'style_presets'              => [['id' => 'ctx-style-preset']],
        'active_style_preset_ids'    => ['ctx-active-style'],
        'resolved_filter_preset_id'  => 'ctx-resolved-filter',
        'resolved_column_preset_id'  => 'ctx-resolved-column',
    ];


    // Key parity. The shell is the deferred form of the render, not a subset


    public function testTheShellAndTheRenderCarryTheSameTopLevelKeys(): void
    {
        [$shell, $rows] = $this->bothPayloads();

        self::assertSame(
            array_keys($shell),
            array_keys($rows),
            'fetchPageShell() and fetchRows() must build the same payload keys in the same order — '
            . 'the shell is the deferred form of the render, and the client reads one script for both.',
        );
    }

    #[DataProvider('nestedPayloadBlocks')]
    public function testTheShellAndTheRenderCarryTheSameKeysInEachNestedBlock(string $block): void
    {
        [$shell, $rows] = $this->bothPayloads();

        self::assertIsArray($shell[$block]);
        self::assertIsArray($rows[$block]);
        self::assertSame(array_keys($shell[$block]), array_keys($rows[$block]), $block . ' block drifted');
    }

    /** @return array<string, array{string}> */
    public static function nestedPayloadBlocks(): array
    {
        return ['meta' => ['meta'], 'state' => ['state']];
    }

    /**
     * The exact top-level key set, spelled out. Parity above only says the two agree;
     * this says WHAT they agree on, so a key deleted from both still fails.
     */
    public function testThePayloadCarriesExactlyTheKeysTheClientReads(): void
    {
        [, $rows] = $this->bothPayloads();

        self::assertSame([
            'rows',
            'meta',
            'state',
            'libraries',
            'filter_presets',
            'column_presets',
            'style_presets',
            'active_style_preset_ids',
            'style_evaluator',
            'column_metadata',
            'column_sort_keys',
            'filter_metadata',
            'condition_labels',
            'filter_lookup_data',
            'task_result_context',
            'visible_column_keys',
            'visible_column_configs',
            'posters_column_configs',
            'defer_initial_table_fetch',
            'work_folder_name',
            'filter_notice',
            'style_notice',
            'column_notice',
        ], array_keys($rows));
    }

    public function testTheMetaAndStateBlocksCarryExactlyTheirOwnKeys(): void
    {
        [, $rows] = $this->bothPayloads();

        self::assertIsArray($rows['meta']);
        self::assertSame(
            ['page', 'per_page', 'total_rows', 'total_files', 'counted', 'returned_rows', 'returned_files', 'total_matches', 'filter_narrows', 'lists_removed_files', 'total_pages', 'mode', 'shows_titles', 'untitled_files', 'albums_only'],
            array_keys($rows['meta']),
        );

        self::assertIsArray($rows['state']);
        self::assertSame([
            'q',
            'type',
            'sort',
            'dir',
            'view',
            'posters_sort',
            'posters_dir',
            'folder_sort',
            'folder_dir',
            'path',
            'library_ids',
            'filter_preset_id',
            'column_preset_id',
            'table_column_preset_id',
            'posters_column_preset_id',
            'column_draft',
            'style_preset_ids',
            'task_result_job_id',
            'work_folder_id',
            'temp_filters',
            'additional_files',
            'show_comparison_columns',
            'hide_task_context',
        ], array_keys($rows['state']));
    }


    // Field identity. Every state field distinct, so a swapped pair fails


    /**
     * @param string|int|null $expected
     */
    #[DataProvider('stateFieldsAndTheirValues')]
    public function testEachStateKeyCarriesItsOwnFieldInBothBuilders(string $key, string|int|null $expected): void
    {
        [$shell, $rows] = $this->bothPayloads();

        self::assertIsArray($shell['state']);
        self::assertIsArray($rows['state']);
        self::assertSame($expected, $rows['state'][$key], 'render: state.' . $key);
        self::assertSame($expected, $shell['state'][$key], 'shell: state.' . $key);
    }

    /** @return array<string, array{string, string|int|null}> */
    public static function stateFieldsAndTheirValues(): array
    {
        return [
            'q'                  => ['q', 'needle'],
            'type'               => ['type', 'movie'],
            'sort'               => ['sort', 'file.size'],
            'dir'                => ['dir', 'desc'],
            'view'               => ['view', 'folder'],
            'path'               => ['path', '/media/Movies'],
            // Both id lists are comma-joined, and they are joined from DIFFERENT fields.
            // a swap here would hand the client one preset's ids under the other's name.
            'library_ids'        => ['library_ids', '3,7'],
            'style_preset_ids'   => ['style_preset_ids', 'style-a,style-b'],
            'task_result_job_id' => ['task_result_job_id', 99],
            'work_folder_id'     => ['work_folder_id', 12],
            'temp_filters'       => ['temp_filters', 'temp-filter-blob'],
            'additional_files'            => ['additional_files', 'title'],
            'hide_task_context'  => ['hide_task_context', '1'],
        ];
    }

    public function testTheMetaBlockCarriesThePageAndModeFromTheState(): void
    {
        [$shell, $rows] = $this->bothPayloads();

        self::assertIsArray($rows['meta']);
        self::assertIsArray($shell['meta']);
        self::assertSame(4, $rows['meta']['page']);
        self::assertSame(4, $shell['meta']['page']);
        self::assertSame('paged', $rows['meta']['mode']);
        self::assertSame('paged', $shell['meta']['mode']);
    }


    // meta arithmetic


    /**
     * `total_pages` is `max(ceil(total / max(perPage, 1)), 1)`, and each of those four
     * pieces has its own way of being wrong: the rounding direction drops the last partial
     * page, the floor of 1 turns an empty table into "page 1 of 0", and the inner `max`
     * exists so a zero per-page cannot divide by zero.
     */
    #[DataProvider('paginationShapes')]
    public function testTotalPagesIsCeilingDividedAndNeverBelowOne(
        int  $totalRows,
        ?int $perPage,
        int  $expectedPages,
    ): void {
        $state = $this->stateWithDistinctFields();
        $state->perPage = $perPage;

        $payload = $this->renderPayload($state, $this->rowsResult([], $totalRows));

        self::assertIsArray($payload['meta']);
        self::assertSame($expectedPages, $payload['meta']['total_pages']);
        self::assertSame($totalRows, $payload['meta']['total_rows']);
    }

    /** @return array<string, array{int, int|null, int}> */
    public static function paginationShapes(): array
    {
        return [
            'an empty table is still one page'      => [0, 25, 1],
            'a partial page counts'                 => [26, 25, 2],
            'an exact multiple does not round up'   => [50, 25, 2],
            'one row under the boundary'            => [49, 25, 2],
            'a single full page'                    => [25, 25, 1],
            'unpaged means one page'                => [1_000, null, 1],
            'a zero per-page cannot divide by zero' => [10, 0, 10],
        ];
    }

    /** `per_page` reports the block size the request pages in, which the grid fetches by. */
    public function testPerPageReportsTheBlockSize(): void
    {
        $payload = $this->renderPayload($this->stateWithDistinctFields(), $this->rowsResult([], 3));

        self::assertIsArray($payload['meta']);
        self::assertSame(25, $payload['meta']['per_page']);
    }

    /** `returned_rows` counts the assembled row arrays, not the rows the repository handed back. */
    public function testReturnedRowsCountsWhatTheClientActuallyReceives(): void
    {
        $rows = [
            MediaTableRow::fromRow(['id' => 1, 'filename' => 'a.mkv']),
            MediaTableRow::fromRow(['id' => 2, 'filename' => 'b.mkv']),
            MediaTableRow::fromRow(['id' => 3, 'filename' => 'c.mkv']),
        ];

        $payload = $this->renderPayload($this->stateWithDistinctFields(), $this->rowsResult($rows, 900));

        self::assertIsArray($payload['meta']);
        self::assertSame(3, $payload['meta']['returned_rows']);
        self::assertSame(900, $payload['meta']['total_rows'], 'total_rows is the query total, not the window');
        self::assertIsArray($payload['rows']);
        self::assertCount(3, $payload['rows']);
    }

    /**
     * The footer counts files. A folder view interleaves a header per folder, which
     * `total_rows` and `returned_rows` count and `total_files` and `returned_files` do not.
     */
    public function testTheFileCountsLeaveOutTheFolderHeadersAFolderViewInterleaves(): void
    {
        $rows = [
            MediaTableRow::fromRow(['id' => 1, 'filename' => 'a.mkv']),
            MediaTableRow::fromRow(['id' => 2, 'filename' => 'b.mkv']),
            MediaTableRow::fromRow(['id' => 3, 'filename' => 'c.mkv']),
        ];
        $folderView = Result::successWithArray([
            'rows'        => $rows,
            'total_rows'  => 2623,
            'total_files' => 2340,
            'folder_plan' => [
                ['kind' => 'folder', 'group_label' => '/lib/A', 'file_count' => 2],
                ['kind' => 'files', 'count' => 2],
                ['kind' => 'folder', 'group_label' => '/lib/B', 'file_count' => 1],
                ['kind' => 'files', 'count' => 1],
            ],
        ], 'ok');

        $payload = $this->renderPayload($this->stateWithDistinctFields(), $folderView);

        self::assertIsArray($payload['meta']);
        self::assertSame(
            [2623, 2340, 5, 3],
            [$payload['meta']['total_rows'], $payload['meta']['total_files'], $payload['meta']['returned_rows'], $payload['meta']['returned_files']],
        );
    }

    /** The shell reports an empty table. It has run no query yet. */
    public function testTheShellReportsAnEmptyTableRatherThanTheLastKnownCounts(): void
    {
        [$shell] = $this->bothPayloads();

        self::assertIsArray($shell['meta']);
        self::assertSame([], $shell['rows']);
        self::assertSame(0, $shell['meta']['total_rows']);
        self::assertSame(0, $shell['meta']['returned_rows']);
        self::assertSame(1, $shell['meta']['total_pages']);
    }

    /**
     * The one flag the client switches on: the shell defers the table fetch, the render
     * does not. Getting it backwards means either a blank table or a double fetch.
     */
    public function testOnlyTheShellDefersTheInitialTableFetch(): void
    {
        [$shell, $rows] = $this->bothPayloads();

        self::assertTrue($shell['defer_initial_table_fetch']);
        self::assertFalse($rows['defer_initial_table_fetch']);
    }


    // Context fallbacks. Both directions of every `??`


    /** @param mixed $expected */
    #[DataProvider('contextBackedKeys')]
    public function testAContextValueReachesThePayloadUnchangedInBothBuilders(string $key, mixed $expected): void
    {
        [$shell, $rows] = $this->bothPayloads();

        self::assertSame($expected, $rows[$key], 'render: ' . $key);
        self::assertSame($expected, $shell[$key], 'shell: ' . $key);
    }

    /** @return array<string, array{string, mixed}> */
    public static function contextBackedKeys(): array
    {
        return [
            'filter_presets'           => ['filter_presets', [['id' => 'ctx-filter-preset']]],
            'column_presets'           => ['column_presets', [['id' => 'ctx-column-preset']]],
            'style_presets'            => ['style_presets', [['id' => 'ctx-style-preset']]],
            'active_style_preset_ids'  => ['active_style_preset_ids', ['ctx-active-style']],
            'visible_column_keys'      => ['visible_column_keys', ['ctx.col.a', 'ctx.col.b']],
            'visible_column_configs'   => ['visible_column_configs', [['key' => 'ctx.col.a', 'width' => 42]]],
        ];
    }

    /** @param mixed $expected */
    #[DataProvider('contextDefaults')]
    public function testAnEmptyContextFallsBackToTheDocumentedDefaultInBothBuilders(string $key, mixed $expected): void
    {
        [$shell, $rows] = $this->bothPayloads([]);

        self::assertSame($expected, $rows[$key], 'render: ' . $key);
        self::assertSame($expected, $shell[$key], 'shell: ' . $key);
    }

    /** @return array<string, array{string, mixed}> */
    public static function contextDefaults(): array
    {
        return [
            'filter_presets'           => ['filter_presets', []],
            'column_presets'           => ['column_presets', []],
            'style_presets'            => ['style_presets', []],
            'active_style_preset_ids'  => ['active_style_preset_ids', []],
            'visible_column_keys'      => ['visible_column_keys', []],
            'visible_column_configs'   => ['visible_column_configs', []],
        ];
    }

    /**
     * The two preset ids in the `state` block report the RESOLVED id. What the request
     * actually got. Not the requested one, and fall back to the show-all/simple sentinels.
     * These are what the preset dropdowns select on, so a wrong value shows a preset the
     * table is not using.
     */
    public function testTheStateReportsTheResolvedPresetIdsAndFallsBackToTheSentinels(): void
    {
        [$shell, $rows] = $this->bothPayloads();
        self::assertIsArray($rows['state']);
        self::assertIsArray($shell['state']);
        self::assertSame('ctx-resolved-filter', $rows['state']['filter_preset_id']);
        self::assertSame('ctx-resolved-column', $rows['state']['column_preset_id']);
        self::assertSame('ctx-resolved-filter', $shell['state']['filter_preset_id']);
        self::assertSame('ctx-resolved-column', $shell['state']['column_preset_id']);

        [$bareShell, $bareRows] = $this->bothPayloads([]);
        self::assertIsArray($bareRows['state']);
        self::assertIsArray($bareShell['state']);
        self::assertSame(MediaTableMetadata::SHOW_ALL_FILTER_PRESET_ID, $bareRows['state']['filter_preset_id']);
        self::assertSame(MediaTableMetadata::SIMPLE_COLUMN_PRESET_ID, $bareRows['state']['column_preset_id']);
        self::assertSame(MediaTableMetadata::SHOW_ALL_FILTER_PRESET_ID, $bareShell['state']['filter_preset_id']);
        self::assertSame(MediaTableMetadata::SIMPLE_COLUMN_PRESET_ID, $bareShell['state']['column_preset_id']);
    }

    /**
     * The payload must hand on THE SAME evaluator instance the context resolved, not an
     * equal one: `resolveStyleMatchSets()` records its match sets on that object, so
     * a freshly constructed stand-in renders the page with those rules undecided. Identity,
     * not equality, is the assertion.
     */
    public function testThePayloadCarriesTheContextsOwnStyleEvaluatorInstance(): void
    {
        $evaluator = new StyleEvaluator(
            [],
            new MediaServerGroupVisibility(StubConnectionRegistry::allScanProviders()->providers()),
        );
        [$shell, $rows] = $this->bothPayloads(self::FULL_CONTEXT + ['style_evaluator' => $evaluator]);

        self::assertSame($evaluator, $rows['style_evaluator']);
        self::assertSame($evaluator, $shell['style_evaluator']);
    }

    /** With no evaluator in the context the payload still carries one, so the view can call it. */
    public function testAContextWithNoEvaluatorStillYieldsAUsableOne(): void
    {
        [$shell, $rows] = $this->bothPayloads([]);

        self::assertInstanceOf(StyleEvaluator::class, $rows['style_evaluator']);
        self::assertInstanceOf(StyleEvaluator::class, $shell['style_evaluator']);
    }

    /**
     * The enricher receives the context's evaluator, and receives NULL rather than a
     * stand-in when the context holds something that is not one. `styleEvaluatorFrom()`
     * is the guard, and a stand-in there is the silent-wrong-answer case above.
     */
    public function testTheStyleMatchPassReceivesTheContextsEvaluatorAndNullWhenThereIsNone(): void
    {
        $evaluator = new StyleEvaluator(
            [],
            new MediaServerGroupVisibility(StubConnectionRegistry::allScanProviders()->providers()),
        );
        $seen = [];

        $enricher = self::createStub(MediaRowEnricher::class);
        $enricher->method('resolveMediaManagerLookupColumns')->willReturnArgument(0);
        $enricher->method('resolveFileColumnLookups')->willReturnArgument(0);
        $enricher->method('resolveMultiTrackColumns')->willReturnArgument(0);
        $enricher->method('resolvePlexNotSentColumns')->willReturnArgument(0);
        $enricher->method('resolveEpisodeOrderColumn')->willReturnArgument(0);
        $enricher->method('resolveStyleMatchSets')
            ->willReturnCallback(function (array $rows, array $keys, ?StyleEvaluator $given) use (&$seen): array {
                $seen[] = $given;
                return $rows;
            });

        foreach ([
            'the context evaluator' => self::FULL_CONTEXT + ['style_evaluator' => $evaluator],
            'not an evaluator'      => self::FULL_CONTEXT + ['style_evaluator' => 'nonsense'],
            'absent'                => [],
        ] as $context) {
            $this->renderPayload($this->stateWithDistinctFields(), $this->rowsResult([], 0), $context, $enricher);
        }

        self::assertSame([$evaluator, null, null], $seen);
    }

    /**
     * A library listing that fails is not fatal to the page. The payload degrades to no
     * libraries rather than refusing to render, in both builders.
     */
    public function testAFailedLibraryListingDegradesToNoLibrariesRatherThanFailingThePage(): void
    {
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listLibraries')->willReturn(Result::databaseFailure('libraries unreadable'));

        $service = $this->makeService($this->tableRepository($this->rowsResult([], 0)), self::FULL_CONTEXT, null, $libraries);

        foreach (['render' => $service->fetchRows($this->stateWithDistinctFields()), 'shell' => $service->fetchPageShell($this->stateWithDistinctFields())] as $label => $result) {
            self::assertTrue($result->isSuccess(), $label . ': ' . $result->getMessage());
            $payload = $result->getValue();
            self::assertIsArray($payload);
            self::assertSame([], $payload['libraries'], $label);
        }
    }

    public function testASuccessfulLibraryListingReachesThePayloadInBothBuilders(): void
    {
        $rowsFromDb = [['id' => 3, 'name' => 'Movies']];
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listLibraries')->willReturn(Result::successWithArray($rowsFromDb, 'ok'));

        $service = $this->makeService($this->tableRepository($this->rowsResult([], 0)), self::FULL_CONTEXT, null, $libraries);

        foreach (['render' => $service->fetchRows($this->stateWithDistinctFields()), 'shell' => $service->fetchPageShell($this->stateWithDistinctFields())] as $label => $result) {
            self::assertTrue($result->isSuccess(), $label . ': ' . $result->getMessage());
            $payload = $result->getValue();
            self::assertIsArray($payload);
            self::assertSame($rowsFromDb, $payload['libraries'], $label);
        }
    }

    /**
     * The two catalogs are handed to the client as LISTS. They are assembled as maps keyed
     * by column key, and a map serializes to a JSON object. Which the client iterates as
     * nothing at all.
     */
    public function testTheColumnAndFilterCatalogsAreHandedOverAsListsNotKeyedMaps(): void
    {
        [$shell, $rows] = $this->bothPayloads();

        foreach (['render' => $rows, 'shell' => $shell] as $label => $payload) {
            foreach (['column_metadata', 'filter_metadata'] as $key) {
                self::assertIsArray($payload[$key]);
                self::assertNotSame([], $payload[$key], $label . ': ' . $key . ' is empty');
                self::assertSame(
                    range(0, count($payload[$key]) - 1),
                    array_keys($payload[$key]),
                    $label . ': ' . $key . ' must be a list',
                );
            }
        }
    }

    /**
     * A context failure is the one case that must NOT degrade: without a column context
     * there is nothing to render, so both builders refuse rather than emit a payload with
     * no columns in it.
     */
    public function testAContextFailureRefusesBothBuildersRatherThanRenderingAnEmptyTable(): void
    {
        $contextResolver = self::createStub(MediaTableContextResolver::class);
        $contextResolver->method('resolveTableContext')->willReturn(Result::databaseFailure('context unreadable'));

        $service = $this->makeService($this->tableRepository($this->rowsResult([], 0)), null, $contextResolver);

        self::assertTrue($service->fetchRows($this->stateWithDistinctFields())->isFailure());
        self::assertTrue($service->fetchPageShell($this->stateWithDistinctFields())->isFailure());
    }

    /** A row-fetch failure fails the render (the shell never runs one). */
    public function testARowFetchFailureFailsTheRender(): void
    {
        $service = $this->makeService($this->tableRepository(Result::databaseFailure('rows unreadable')), self::FULL_CONTEXT);

        $result = $service->fetchRows($this->stateWithDistinctFields());
        self::assertTrue($result->isFailure());
        self::assertSame(ReaderMessage::DATABASE_ERROR, $result->getMessage());
        self::assertSame('rows unreadable', $result->getCause()?->getMessage());
    }

    /**
     * The repository's own payload may be missing either key. It is a `Result` value, not
     * a typed object. And the render must not fatal on that.
     */
    public function testARowPayloadMissingItsKeysRendersAnEmptyPageRatherThanFataling(): void
    {
        $service = $this->makeService($this->tableRepository(Result::successWithArray([], 'ok')), self::FULL_CONTEXT);

        $result = $service->fetchRows($this->stateWithDistinctFields());
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $payload = $result->getValue();
        self::assertIsArray($payload);
        self::assertSame([], $payload['rows']);
        self::assertIsArray($payload['meta']);
        self::assertSame(0, $payload['meta']['total_rows']);
    }


    // Harness


    /**
     * Both payloads from one context.
     *
     * @param  array<string, mixed>|null $context
     * @return array{array<mixed>, array<mixed>} [shell, render]
     */
    private function bothPayloads(?array $context = null): array
    {
        $service = $this->makeService($this->tableRepository($this->rowsResult([], 0)), $context ?? self::FULL_CONTEXT);

        $shell = $service->fetchPageShell($this->stateWithDistinctFields());
        $rows = $service->fetchRows($this->stateWithDistinctFields());

        self::assertTrue($shell->isSuccess(), 'shell: ' . $shell->getMessage());
        self::assertTrue($rows->isSuccess(), 'render: ' . $rows->getMessage());

        $shellPayload = $shell->getValue();
        $rowsPayload = $rows->getValue();
        self::assertIsArray($shellPayload);
        self::assertIsArray($rowsPayload);

        return [$shellPayload, $rowsPayload];
    }

    /**
     * @param  Result<mixed>            $rowsResult
     * @param  array<string, mixed>|null $context
     * @return array<mixed>
     */
    private function renderPayload(
        MediaQueryState   $state,
        Result            $rowsResult,
        ?array            $context = null,
        ?MediaRowEnricher $enricher = null,
    ): array {
        $result = $this->makeService($this->tableRepository($rowsResult), $context ?? self::FULL_CONTEXT, null, null, $enricher)
            ->fetchRows($state);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $payload = $result->getValue();
        self::assertIsArray($payload);

        return $payload;
    }

    /**
     * A state whose every field holds a value no other field holds, so a payload that
     * reads the wrong one cannot coincide with the right answer.
     */
    private function stateWithDistinctFields(): MediaQueryState
    {
        $state = new MediaQueryState();
        $state->q = 'needle';
        $state->type = 'movie';
        $state->sort = 'file.size';
        $state->dir = 'desc';
        $state->page = 4;
        $state->perPage = 25;
        $state->view = 'folder';
        $state->path = '/media/Movies';
        $state->mode = 'paged';
        $state->activeLibraryIds = [3, 7];
        $state->activeStylePresetIds = ['style-a', 'style-b'];
        $state->taskResultJobId = 99;
        $state->workFolderId = 12;
        $state->tempFiltersRaw = 'temp-filter-blob';
        $state->additionalFiles = AdditionalFiles::WholeTitle;
        $state->showTaskContextColumns = false;
        $state->filterPresetId = 'requested-filter';
        $state->columnPresetId = 'requested-column';

        return $state;
    }

    /**
     * @param  list<MediaTableRow> $rows
     * @return Result<mixed>
     */
    private function rowsResult(array $rows, int $totalRows): Result
    {
        return Result::successWithArray(['rows' => $rows, 'total_rows' => $totalRows], 'ok');
    }

    /** @param Result<mixed> $fetchRows */
    private function tableRepository(Result $fetchRows): MediaTableRepository
    {
        $repository = self::createStub(MediaTableRepository::class);
        $repository->method('fetchRows')->willReturn($fetchRows);

        return $repository;
    }

    /** @param array<string, mixed>|null $context */
    private function makeService(
        MediaTableRepository       $tableRepository,
        ?array                     $context = null,
        ?MediaTableContextResolver $contextResolver = null,
        ?LibraryRepository         $libraryRepository = null,
        ?MediaRowEnricher          $enricher = null,
    ): MediaTableService {
        $logger = self::createStub(LoggerInterface::class);
        $resultHandler = new ResultHandler($logger);

        if ($contextResolver === null) {
            $contextResolver = self::createStub(MediaTableContextResolver::class);
            $contextResolver->method('resolveTableContext')->willReturn(Result::successWithArray($context ?? [], 'ok'));
            $contextResolver->method('buildFilterLookupData')->willReturn([]);
        }

        if ($libraryRepository === null) {
            $libraryRepository = self::createStub(LibraryRepository::class);
            $libraryRepository->method('listLibraries')->willReturn(Result::successWithArray([], 'ok'));
        }

        if ($enricher === null) {
            $enricher = self::createStub(MediaRowEnricher::class);
            $enricher->method('resolveMediaManagerLookupColumns')->willReturnArgument(0);
            $enricher->method('resolveFileColumnLookups')->willReturnArgument(0);
            $enricher->method('resolveMultiTrackColumns')->willReturnArgument(0);
            $enricher->method('resolvePlexNotSentColumns')->willReturnArgument(0);
            $enricher->method('resolveEpisodeOrderColumn')->willReturnArgument(0);
            $enricher->method('resolveStyleMatchSets')->willReturnArgument(0);
        }

        $servarr = self::createStub(MediaManagerLookupRepository::class);
        $servarr->method('loadTagMapsByType')->willReturn(Result::successWithArray([], 'ok'));
        $servarr->method('loadCustomFormatMapsByType')->willReturn(Result::successWithArray([], 'ok'));

        $visibility = new MediaServerGroupVisibility(StubConnectionRegistry::allScanProviders()->providers());
        $filterResolver = self::createStub(MediaFilterRuleResolver::class);
        $filterResolver->method('resolveFilterRulesWithErrorsFromContext')
            ->willReturn(['rules' => [], 'errors' => [], 'missing' => [], 'missing_details' => [], 'unreadable' => [], 'unusable_managers' => []]);

        return new MediaTableService(
            $logger,
            $resultHandler,
            $tableRepository,
            self::createStub(MediaDetailRepository::class),
            self::createStub(FileHistoryRepository::class),
            self::createStub(FolderGrowthRepository::class),
            self::createStub(DistinctFilterValueRepository::class),
            $libraryRepository,
            self::createStub(TaskCatalogRepository::class),
            $servarr,
            self::createStub(TitlePathResolver::class),
            $filterResolver,
            $enricher,
            $contextResolver,
            new FilterVocabularyProvider($libraryRepository, $contextResolver, $resultHandler, $visibility, self::createConfiguredStub(LibraryRegistry::class, ['hasMusicLibraries' => true])),
            self::createStub(FieldPopulationRepository::class),
            self::createStub(GeneralSearchRepository::class),
            new StyleEvaluatorFactory($visibility, self::createStub(ExtensionGroupService::class), self::createStub(\App\Library\Libraries\LibraryRepository::class)),
            self::createStub(Config::class),
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
            \Tests\Support\Web\TitleArtworkUrlsFactory::withoutProviders(self::createStub(\App\Core\Database\MainDatabase::class), self::createStub(\App\Connections\Registry\ConnectionRegistry::class)),
            \Tests\Support\Web\TitleProviderCreditsFactory::withoutProviders(self::createStub(\App\Core\Database\MainDatabase::class)),
            self::createStub(\App\Connections\Registry\ConnectionRegistry::class),
            \Tests\Support\MetadataProvider\FixedNfoIds::none(),
            self::createStub(\App\Web\Services\FolderValues::class),
            self::createStub(\App\Web\Services\TitleCards::class),
            new \App\MetadataProvider\MetadataProviderGoneMatches(new \App\MetadataProvider\MetadataProviderTitlesRegistry([]), self::createStub(\App\MetadataProvider\Repositories\MetadataProviderConversionAbsenceRepository::class), new \App\Core\Utils\ResultHandler(self::createStub(\App\Core\Logging\LoggerInterface::class))),
            new \App\MetadataProvider\MetadataProviderDeclines(new \App\MetadataProvider\MetadataProviderTitlesRegistry([]), self::createStub(\App\MetadataProvider\Repositories\MetadataProviderTitleChoiceRepository::class), new \App\Core\Utils\ResultHandler(self::createStub(\App\Core\Logging\LoggerInterface::class))),
        );
    }
}
