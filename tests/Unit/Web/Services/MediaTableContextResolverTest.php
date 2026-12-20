<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\Config;
use App\Core\Cache\VersionedCache;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Extensions\ExtensionGroupService;
use App\Library\Libraries\LibraryRepository;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Presets\AdditionalFiles;
use App\MediaTable\Presets\StylePresetRepository;
use App\MediaTable\Presets\UiPreset;
use App\MediaTable\Presets\UiPresetRepository;
use App\Tasks\Execution\History\BlockedFileCounts;
use App\Tasks\Execution\History\TaskFileHistoryRepository;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultSnapshot;
use App\Tasks\Execution\Models\TaskResultWording;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\User\Find\FindUntrackedEpisodeFiles;
use App\Web\Config\TaskResultColumns;
use App\Web\Models\MediaQueryState;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\TaskResultPresenter;
use App\Web\Repositories\MediaManagerLookupRepository;
use App\Web\Services\MediaResultLayoutComposer;
use App\Web\Services\MediaServerGroupVisibility;
use App\Web\Services\MediaTableContextResolver;
use App\Web\Services\StyleEvaluator;
use App\Web\Services\StyleEvaluatorFactory;
use App\Web\Services\TempFilterRuleParser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Tasks\TaskKeys;

/**
 * Covers the preset-resolution precedence, task-result-column injection, style
 * selection/ordering, and lookup-dedup logic of {@see MediaTableContextResolver}.
 *
 * Doubling strategy:
 *  - The repositories that FEED the resolver are mocked, because each test needs
 *    to pin one exact preset state and drive one branch of the precedence ladder.
 *  - `StylePresetRepository` is `final`, so it is built REAL over a call-through
 *    `VersionedCache` mock; its `getStylePresets()` delegates to the same mocked
 *    `UiPresetRepository`, so the style state is controlled through one lever.
 *  - `StyleEvaluator` is `final` and built internally, so the style branch is
 *    proven the only way its selection is observable: through the DECORATIONS it
 *    emits. A preset excluded from the active set produces no decoration; the
 *    winning icon on a shared column reveals active-preset ORDER (first match wins).
 */
#[AllowMockObjectsWithoutExpectations]
final class MediaTableContextResolverTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    private UiPresetRepository&Stub $uiPresets;
    private TaskJobRepository&Stub $taskJobs;
    private TaskResultColumns&MockObject $taskResultColumns;
    private LibraryRepository&Stub $libraries;
    private TaskFileHistoryRepository&Stub $taskFiles;
    private StagedOutputRepository&Stub $stagedOutputs;
    /** @var Result<array<int, BlockedFileCounts>> */
    private Result $blocked;
    /** @var Result<array<int, int>> */
    private Result $staged;
    private MediaManagerLookupRepository&MockObject $servarrLookup;
    /** @var array<int, array<string, mixed>> */
    private array $scopeLibraries = [];
    /** @var Result<list<int>> */
    private Result $workFolderIds;

    /** Task context carries the persisted identity and completion time. */
    public function testTaskContextPreservesItsSnapshotAndHiddenTail(): void
    {
        $this->stubStates(columns: $this->presetState([$this->columnPreset(11, 'Layout', [
            ['key' => 'file.filename'], ['key' => 'file.file_size', 'enabled' => false],
        ])], ));
        $job = self::assertSucceeded(TaskJob::fromRow([
            'id' => 5, 'task_key' => 'find', 'options_json' => '{"limit":17}',
            'created_at' => '2026-10-01 01:00:00', 'started_at' => '2026-10-01 02:00:00', 'finished_at' => '2026-10-01 03:00:00',
        ]));
        $this->taskJobs->method('getById')->willReturn(Result::successWithObject($job));
        $this->taskResultColumns->method('forJob')->willReturn([['key' => 'recorded', 'label' => 'Recorded', 'type' => 'text', 'scope' => 'file']]);
        $this->taskResultColumns->method('toPresetColumnsFor')->willReturn([['key' => 'task_result.recorded']]);
        $this->taskResultColumns->method('labelForTaskKey')->willReturn('Find files');
        $context = $this->ok($this->resolver()->resolveTableContext($this->state(columnPresetId: '11', taskResultJobId: 5), 'ctx'));
        self::assertIsArray($context['task_result_context']);
        self::assertFalse($context['task_result_context']['is_finder']);
        self::assertArrayIsIdenticalToArrayOnlyConsideringListOfKeys([
            'job_id' => 5, 'task_key' => 'find', 'task_label' => 'Find files',
            'run_at' => '2026-10-01 03:00:00',
        ], $context['task_result_context'], ['job_id', 'task_key', 'task_label', 'run_at']);
        self::assertSame(['file.filename', 'task_result.recorded'], $this->visibleKeys($context));
    }

    protected function setUp(): void
    {
        $this->workFolderIds = Result::successWithArray([]);
        $this->blocked = Result::successWithArray([]);
        $this->staged = Result::successWithArray([]);
        $this->taskFiles = self::createStub(TaskFileHistoryRepository::class);
        $this->taskFiles->method('blockedCountsForJobs')->willReturnCallback(fn(): Result => $this->blocked);
        $this->stagedOutputs = self::createStub(StagedOutputRepository::class);
        $this->stagedOutputs->method('countsByJob')->willReturnCallback(fn(): Result => $this->staged);
        $this->uiPresets = self::createStub(UiPresetRepository::class);
        $this->taskJobs = self::createStub(TaskJobRepository::class);
        $this->taskJobs->method('newerCompletedForScope')->willReturn(Result::successWithNullableInt(9));
        $this->taskResultColumns = $this->createMock(TaskResultColumns::class);
        $this->libraries = self::createStub(LibraryRepository::class);
        $this->libraries->method('listHiddenLibraryIds')->willReturnCallback(fn(): Result => $this->workFolderIds);
        $this->libraries->method('listLibrariesWithPaths')->willReturnCallback(fn(): Result => Result::successWithArray($this->scopeLibraries));
        $this->servarrLookup = $this->createMock(MediaManagerLookupRepository::class);
    }

    /** The strip names the blocked and the staged files, and a failed read of either names none. */
    public function testResultsStripCountsBlockedAndStagedFiles(): void
    {
        $this->stubStates();
        $job = self::assertSucceeded(TaskJob::fromRow(['id' => 5, 'task_key' => 'gone', 'status' => 'completed', 'result_total' => 5, 'result_evaluated' => 3, 'result_skipped' => 2]));
        $this->taskJobs->method('getById')->willReturn(Result::successWithObject($job));
        $texts = function (): array {
            $context = $this->ok($this->resolver()->resolveTableContext($this->state(columnPresetId: '11', taskResultJobId: 5), 'ctx'))['task_result_context'];
            self::assertIsArray($context);
            self::assertIsArray($context['outcomes']);
            return array_column($context['outcomes'], 'text');
        };
        $this->blocked = Result::successWithArray([5 => new BlockedFileCounts(1)]);
        $this->staged = Result::successWithArray([5 => 3]);
        self::assertSame(['1 blocked', '1 skipped', '3 staged'], $texts());
        $this->blocked = Result::databaseFailure('locked');
        $this->staged = Result::databaseFailure('locked');
        self::assertSame(['3 files processed', '2 skipped'], $texts());
    }

    public function testResultsStripCarriesTheOutcomeAndFinderWords(): void
    {
        $this->stubStates();
        $job = self::assertSucceeded(TaskJob::fromRow([
            'id' => 5, 'task_key' => TaskKeys::of(FindUntrackedEpisodeFiles::class), 'status' => 'completed',
            'target_paths_json' => '["/media/tv"]', 'target_summary' => 'Imported 2 files',
            'options_json' => '{"video_extensions":["mkv"],"include_extensions":[],"exclude_paths":["Extras"],"dry_run":false,"cleanup":true}',
            'result_total' => 3800, 'result_evaluated' => 3600, 'result_matched' => 12, 'result_skipped' => 200,
        ]));
        $this->taskJobs->method('getById')->willReturn(Result::successWithObject($job));
        $context = $this->ok($this->resolver()->resolveTableContext($this->state(columnPresetId: '11', taskResultJobId: 5), 'ctx'))['task_result_context'];
        self::assertIsArray($context);

        self::assertSame([
            ['text' => '12 untracked', 'tone' => BadgeTone::Accent, 'hint' => '12 untracked of 3,600 checked; 200 skipped'],
            ['text' => '200 skipped', 'tone' => BadgeTone::Muted, 'hint' => ''],
        ], $context['outcomes']);
        self::assertSame([], array_intersect(['option_groups', 'scope_label', 'scope_paths'], array_keys($context)));
        self::assertSame(12, $context['match_count']);
        self::assertTrue($context['is_finder']);
        self::assertSame(['match' => 'Untracked', 'related' => 'Related', 'not_match' => 'Tracked'], $context['result_words']);
        self::assertSame(9, $context['newer_job_id']);
        self::assertTrue($context['can_retry']);
        self::assertFalse($context['writes_files']);
    }

    public function testAnOlderRunKeepsTheLayoutAndWordsItRanWithAfterItsTaskChanges(): void
    {
        $this->stubStates();
        $ranWith = new TaskResultSnapshot(
            TaskResultProfile::Finder,
            TaskResultWording::forProfile(TaskResultProfile::Finder, resultWords: ['match' => 'Orphaned', 'not_match' => 'Kept']),
            [['column' => 'file.file_size']],
        );
        $job = self::assertSucceeded(TaskJob::fromRow([
            'id' => 5, 'task_key' => TaskKeys::of(FindUntrackedEpisodeFiles::class), 'status' => 'completed',
            'result_evaluated' => 30, 'result_matched' => 2, 'result_snapshot_json' => json_encode($ranWith->toArray()),
        ]));
        $this->taskJobs->method('getById')->willReturn(Result::successWithObject($job));

        $context = $this->ok($this->resolver()->resolveTableContext($this->state(columnPresetId: '11', taskResultJobId: 5), 'ctx'));

        self::assertSame(['file.filename', 'task_result.match', 'file.file_size'], array_slice($this->visibleKeys($context), 0, 3));
        $configs = $context['visible_column_configs'];
        self::assertIsArray($configs);
        $resultColumn = null;
        foreach ($configs as $config) {
            if (is_array($config) && ($config['key'] ?? null) === 'task_result.match') {
                $resultColumn = $config;
            }
        }
        self::assertIsArray($resultColumn);
        self::assertIsArray($resultColumn['meta']);
        self::assertSame(['match' => 'Orphaned', 'related' => 'Related', 'not_match' => 'Kept'], $resultColumn['meta']['words']);
        $header = $context['task_result_context'];
        self::assertIsArray($header);
        self::assertIsArray($header['outcomes']);
        self::assertSame(['2 orphaned'], array_column($header['outcomes'], 'text'));
        self::assertSame(['match' => 'Orphaned', 'related' => 'Related', 'not_match' => 'Kept'], $header['result_words']);
    }

    public function testARunFromBeforeItsTaskBecameAFinderHasNoResultColumn(): void
    {
        $this->stubStates();
        $ranWith = new TaskResultSnapshot(TaskResultProfile::Mutation, TaskResultWording::forProfile(TaskResultProfile::Mutation));
        $job = self::assertSucceeded(TaskJob::fromRow([
            'id' => 5, 'task_key' => TaskKeys::of(FindUntrackedEpisodeFiles::class), 'status' => 'completed',
            'result_snapshot_json' => json_encode($ranWith->toArray()),
        ]));
        $this->taskJobs->method('getById')->willReturn(Result::successWithObject($job));

        $context = $this->ok($this->resolver()->resolveTableContext($this->state(columnPresetId: '11', taskResultJobId: 5), 'ctx'));

        self::assertNotContains('task_result.match', $this->visibleKeys($context));
        $header = $context['task_result_context'];
        self::assertIsArray($header);
        self::assertFalse($header['is_finder']);
    }

    public function testAnUnfinishedRunCannotBeRunAgainFromItsResults(): void
    {
        $this->stubStates();
        $job = self::assertSucceeded(TaskJob::fromRow([
            'id' => 5, 'task_key' => TaskKeys::of(FindUntrackedEpisodeFiles::class), 'status' => 'running',
        ]));
        $this->taskJobs->method('getById')->willReturn(Result::successWithObject($job));
        $context = $this->ok($this->resolver()->resolveTableContext($this->state(columnPresetId: '11', taskResultJobId: 5), 'ctx'))['task_result_context'];
        self::assertIsArray($context);

        self::assertFalse($context['can_retry']);
    }

    // failure propagation

    public function testColumnPresetFailureShortCircuits(): void
    {
        $this->uiPresets->method('getColumnPresets')->willReturn(Result::databaseFailure('boom'));

        $result = $this->resolver()->resolveTableContext($this->state(), 'ctx');

        self::assertTrue($result->isFailure());
    }

    public function testFilterPresetFailureShortCircuits(): void
    {
        $this->uiPresets->method('getColumnPresets')->willReturn($this->presetState([]));
        $this->uiPresets->method('getFilterPresets')->willReturn(Result::databaseFailure('boom'));

        $result = $this->resolver()->resolveTableContext($this->state(), 'ctx');

        self::assertTrue($result->isFailure());
    }

    public function testStylePresetFailureShortCircuits(): void
    {
        $this->uiPresets->method('getColumnPresets')->willReturn($this->presetState([]));
        $this->uiPresets->method('getFilterPresets')->willReturn($this->presetState([]));
        $this->uiPresets->method('getStylePresets')->willReturn(Result::databaseFailure('boom'));

        $result = $this->resolver()->resolveTableContext($this->state(), 'ctx');

        self::assertTrue($result->isFailure());
    }

    // work folder scope

    public function testEveryWorkFolderIsHiddenAndLeavesTheLibraryScope(): void
    {
        $this->stubStates();
        $this->workFolderIds = Result::successWithArray([7, 9]);
        $state = $this->state();
        $state->activeLibraryIds = [1, 7];

        $this->ok($this->resolver()->resolveTableContext($state, 'ctx'));

        self::assertSame([7, 9], $state->hiddenLibraryIds);
        self::assertSame([1], $state->activeLibraryIds);
        self::assertNull($state->workFolderId);
    }

    public function testAWorkFolderIdShowsThatWorkFolderInPlaceOfTheLibraryScope(): void
    {
        $this->stubStates();
        $this->workFolderIds = Result::successWithArray([7, 9]);
        $state = $this->state();
        $state->activeLibraryIds = [1];
        $state->workFolderId = 7;

        $this->ok($this->resolver()->resolveTableContext($state, 'ctx'));

        self::assertSame(7, $state->workFolderId);
        self::assertSame([], $state->activeLibraryIds);
        self::assertSame([], $state->hiddenLibraryIds);
    }

    public function testAWorkFolderIdThatNamesNoWorkFolderIsDropped(): void
    {
        $this->stubStates();
        $this->workFolderIds = Result::successWithArray([7]);
        $state = $this->state();
        $state->workFolderId = 1;

        $this->ok($this->resolver()->resolveTableContext($state, 'ctx'));

        self::assertNull($state->workFolderId);
        self::assertSame([7], $state->hiddenLibraryIds);
    }

    /** A task's results are that job's own files, so a job run in a work folder shows them. */
    public function testATaskResultViewHidesNoWorkFolder(): void
    {
        $this->stubStates();
        $this->taskJobs->method('getById')->willReturn(Result::databaseFailure('no such job'));
        $this->workFolderIds = Result::successWithArray([7]);
        $state = $this->state(columnPresetId: '11', taskResultJobId: 5);

        $this->ok($this->resolver()->resolveTableContext($state, 'ctx'));

        self::assertSame([], $state->hiddenLibraryIds);
    }

    public function testAnUnreadableWorkFolderListFailsTheContext(): void
    {
        $this->stubStates();
        $this->workFolderIds = Result::databaseFailure('boom');

        self::assertTrue($this->resolver()->resolveTableContext($this->state(), 'ctx')->isFailure());
    }

    // column-preset precedence

    public function testExplicitSavedColumnPresetIsKept(): void
    {
        $preset = $this->columnPreset(11, 'Wide', [['key' => 'file.filename', 'pinned' => true], ['key' => 'file.file_size']]);
        $this->stubStates(columns: $this->presetState([$preset]));

        $ctx = $this->ok($this->resolver()->resolveTableContext($this->state(columnPresetId: '11'), 'ctx'));

        self::assertSame('11', $ctx['resolved_column_preset_id']);
        self::assertSame(['file.filename', 'file.file_size'], $ctx['visible_column_keys']);
    }

    /**
     * Settings, Media Table names the default preset and the controller puts it in the state,
     * so a state that names none opens the built-in layout whatever presets are saved.
     */
    public function testAStateThatNamesNoColumnPresetOpensTheBuiltInLayout(): void
    {
        $preset = $this->columnPreset(11, 'Wide', [['key' => 'file.filename', 'pinned' => true]]);
        $this->stubStates(columns: $this->presetState([$preset]));

        $ctx = $this->ok($this->resolver()->resolveTableContext($this->state(columnPresetId: null), 'ctx'));

        self::assertSame(MediaTableMetadata::SIMPLE_COLUMN_PRESET_ID, $ctx['resolved_column_preset_id']);
        self::assertArrayNotHasKey('default_column_preset_id', $ctx);
    }

    /**
     * No saved presets and no default is the state of a FRESH INSTALL. Nothing is seeded
     * into ui_presets for column any more. The built-in the browser lands on is the
     * catalog's own declared layout, not a second hardcoded set: this used to render a
     * "Minimal" four-column list kept in the resolver while a seeded "Default" preset row
     * held defaultColumnKeys(), so the two disagreed about what the default columns were.
     */
    public function testColumnPresetFallsBackToTheCatalogDefaultLayoutWhenNoDefault(): void
    {
        $this->stubStates(); // empty presets, no default

        $ctx = $this->ok($this->resolver()->resolveTableContext($this->state(columnPresetId: null), 'ctx'));

        self::assertSame(MediaTableMetadata::SIMPLE_COLUMN_PRESET_ID, $ctx['resolved_column_preset_id']);
        self::assertSame(
            MediaColumnReferenceCatalog::defaultColumnKeys(),
            $this->visibleKeys($ctx),
        );
    }

    /**
     * A stored column preset whose columns cannot be read, or name no column this version knows,
     * still draws the default columns, and the context carries the sentence that names the preset
     * and says what to do, because the default columns alone look like the preset's own.
     */
    public function testAColumnPresetThatCannotBeReadShowsTheDefaultColumnsAndSaysSo(): void
    {
        foreach (['no columns' => [], 'no known column' => [['key' => 'file.no_such_column']]] as $case => $columns) {
            $this->setUp();
            $this->stubStates(columns: $this->presetState([$this->columnPreset(11, 'Wide', $columns)]));

            $ctx = $this->ok($this->resolver()->resolveTableContext($this->state(columnPresetId: '11'), 'ctx'));

            self::assertSame('11', $ctx['resolved_column_preset_id'], $case);
            self::assertSame(MediaColumnReferenceCatalog::defaultColumnKeys(), $this->visibleKeys($ctx), $case);
            self::assertSame(
                NameMark::fromStars('The column preset "Wide" could not be read, so the table shows *Built-In Columns* instead. Choose another')
                . NameMark::fromStars(' preset in the *Columns* menu, or choose the columns you want and save them as "Wide" again.'),
                $ctx['column_preset_notice'] ?? null,
                $case,
            );
        }

        $this->setUp();
        $this->stubStates(columns: $this->presetState([$this->columnPreset(11, 'Wide', [['key' => 'file.filename']])]));
        $ctx = $this->ok($this->resolver()->resolveTableContext($this->state(columnPresetId: '11'), 'ctx'));
        self::assertSame('', $ctx['column_preset_notice'] ?? null, 'a preset that reads says nothing');
    }

    public function testAColumnPresetTheStateNamesThatIsGoneOpensTheBuiltInLayout(): void
    {
        $this->stubStates(columns: $this->presetState([]));

        $ctx = $this->ok($this->resolver()->resolveTableContext($this->state(columnPresetId: 'ghost'), 'ctx'));

        self::assertSame(MediaTableMetadata::SIMPLE_COLUMN_PRESET_ID, $ctx['resolved_column_preset_id']);
    }

    // column-preset sort

    /** With no sort in the request, the preset's sort replaces the saved default. */
    public function testThePresetSortReplacesTheSavedDefault(): void
    {
        $state = $this->resolveSortWith([['key' => 'file.filename'], ['key' => 'file.file_size', 'sort' => 'desc']], explicit: false);

        self::assertSame('size', $state->sort, 'The column key resolves to its sort key.');
        self::assertSame('desc', $state->dir);
    }

    /** A header click travels as `sort` in the request, and it wins over the preset. */
    public function testASortTheRequestNamedBeatsThePresetSort(): void
    {
        $state = $this->resolveSortWith([['key' => 'file.file_size', 'sort' => 'desc']], explicit: true);

        self::assertSame('filename', $state->sort);
        self::assertSame('asc', $state->dir);
    }

    /** A preset that sets no sort leaves the saved default in place. */
    public function testAPresetWithNoSortKeepsTheSavedDefault(): void
    {
        $state = $this->resolveSortWith([['key' => 'file.file_size']], explicit: false);

        self::assertSame('filename', $state->sort);
        self::assertSame('asc', $state->dir);
    }

    /** A results view sorts by a value its run recorded, and its Result column. */
    public function testAResultsViewSortsByAValueItsRunRecorded(): void
    {
        foreach (['task_result.recorded', 'task_result.match'] as $sort) {
            $state = $this->resolveResultSort($sort, recorded: true);

            self::assertSame($sort, $state->sort);
            self::assertSame('desc', $state->dir);
            self::assertTrue($state->sortExplicit);
        }
    }

    /** A value the run did not record cannot sort, so the preset's sort applies. */
    public function testAResultSortTheRunDidNotRecordReadsAsUnnamed(): void
    {
        $state = $this->resolveResultSort('task_result.other', recorded: true);

        self::assertSame('size', $state->sort);
        self::assertSame('desc', $state->dir);
        self::assertFalse($state->sortExplicit);
    }

    /** Outside a results view no result column sorts, so the preset's sort applies. */
    public function testAResultSortOutsideAResultsViewReadsAsUnnamed(): void
    {
        $state = $this->resolveResultSort('task_result.recorded', recorded: false);

        self::assertNull($state->taskResultColumns);
        self::assertSame('size', $state->sort);
    }

    public function testAResultsViewCarriesItsRunsValuesForSortsFiltersAndTheBuilders(): void
    {
        $this->stubStates();
        $job = self::assertSucceeded(TaskJob::fromRow([
            'id' => 5, 'task_key' => TaskKeys::of(FindUntrackedEpisodeFiles::class), 'status' => 'completed',
        ]));
        $this->taskJobs->method('getById')->willReturn(Result::successWithObject($job));
        $columns = [['key' => 'tracked_file', 'label' => 'Tracked File', 'type' => 'text', 'scope' => 'file']];
        $this->taskResultColumns->method('forJob')->willReturn($columns);
        $this->taskResultColumns->expects(self::once())->method('conditionGroupFor')
            ->with($columns, self::isInstanceOf(TaskResultWording::class))
            ->willReturn(['group' => 'task_result', 'label' => 'Task run values', 'multi_track' => false, 'fields' => []]);
        $state = $this->state(columnPresetId: '11', taskResultJobId: 5);

        $context = $this->ok($this->resolver()->resolveTableContext($state, 'ctx'));

        self::assertNotNull($state->taskResultColumns);
        self::assertSame(5, $state->taskResultColumns->jobId);
        self::assertTrue($state->taskResultColumns->has('match'), 'A finder run sorts by its Result column.');
        self::assertTrue($state->taskResultColumns->has('tracked_file'));
        $header = $context['task_result_context'];
        self::assertIsArray($header);
        $conditionGroup = $header['condition_group'] ?? null;
        self::assertIsArray($conditionGroup);
        self::assertSame('task_result', $conditionGroup['group'] ?? null);
    }

    /** A hidden column cannot sort, so its stored sort is ignored. */
    public function testAHiddenColumnsSortIsIgnored(): void
    {
        $state = $this->resolveSortWith(
            [['key' => 'file.filename'], ['key' => 'file.file_size', 'sort' => 'desc', 'enabled' => false]],
            explicit: false,
        );

        self::assertSame('filename', $state->sort);
    }

    // filter-preset precedence

    /**
     * Default's Resolution and Video Codec hold only dashes in a music library, so a view of
     * music alone leaves them out, and a series library or a view across both shows them.
     */
    public function testDefaultLeavesItsVideoColumnsOutOfAViewOfMusicAlone(): void
    {
        $this->stubStates(columns: $this->presetState([]));
        $this->scopeLibraries = self::musicAndSeries();
        $default = MediaColumnReferenceCatalog::defaultColumnKeys();
        $withoutVideo = array_values(array_diff($default, ['video.resolution', 'video.format']));
        self::assertNotSame($default, $withoutVideo, 'Default shows a video column.');

        self::assertSame($withoutVideo, $this->visibleKeys($this->ok($this->resolver()->resolveTableContext($this->stateIn([9]), 'ctx'))));
        self::assertSame($default, $this->visibleKeys($this->ok($this->resolver()->resolveTableContext($this->stateIn([10]), 'ctx'))));
        self::assertSame($default, $this->visibleKeys($this->ok($this->resolver()->resolveTableContext($this->stateIn([9, 10]), 'ctx'))));
        self::assertSame($default, $this->visibleKeys($this->ok($this->resolver()->resolveTableContext($this->stateIn([]), 'ctx'))));
        // A library of Other paths can hold video, and so can a work folder this list does not hold.
        $this->scopeLibraries[] = ['id' => 11, 'paths' => [['path' => '/media/Other', 'media_type' => 'unknown']]];
        self::assertSame($default, $this->visibleKeys($this->ok($this->resolver()->resolveTableContext($this->stateIn([9, 11]), 'ctx'))));
        self::assertSame($default, $this->visibleKeys($this->ok($this->resolver()->resolveTableContext($this->stateIn([9, 40]), 'ctx'))));
    }

    /** A music column stays out of a view of movies and series, and a person's own unmarked columns all show. */
    public function testAMarkedMusicColumnLeavesAVideoViewAndUnmarkedColumnsStay(): void
    {
        $marked = $this->columnPreset(11, 'Marked', [['key' => 'file.filename', 'pinned' => true], ['key' => 'music.album', 'shows_for' => 'music'], ['key' => 'video.format', 'shows_for' => 'video']]);
        $own = $this->columnPreset(12, 'Own', [['key' => 'file.filename', 'pinned' => true], ['key' => 'music.album'], ['key' => 'video.format']]);
        $this->stubStates(columns: $this->presetState([$marked, $own]));
        $this->scopeLibraries = self::musicAndSeries();

        self::assertSame(['file.filename', 'video.format'], $this->visibleKeys($this->ok($this->resolver()->resolveTableContext($this->stateIn([10], '11'), 'ctx'))));
        self::assertSame(['file.filename', 'music.album'], $this->visibleKeys($this->ok($this->resolver()->resolveTableContext($this->stateIn([9], '11'), 'ctx'))));
        self::assertSame(['file.filename', 'music.album', 'video.format'], $this->visibleKeys($this->ok($this->resolver()->resolveTableContext($this->stateIn([9, 10], '11'), 'ctx'))));
        self::assertSame(['file.filename', 'music.album', 'video.format'], $this->visibleKeys($this->ok($this->resolver()->resolveTableContext($this->stateIn([9], '12'), 'ctx'))));
    }

    /**
     * A sort by a column the view leaves out does not apply there, whether the request, the
     * preset, or the saved default names it, and it applies again in a view that shows the column.
     */
    public function testASortByALeftOutColumnFallsBackAndComesBackWithTheColumn(): void
    {
        $preset = $this->columnPreset(11, 'Sorted', [['key' => 'file.filename', 'pinned' => true], ['key' => 'video.format', 'shows_for' => 'video', 'sort' => 'desc'], ['key' => 'file.file_size']]);
        $this->stubStates(columns: $this->presetState([$preset]));
        $this->scopeLibraries = self::musicAndSeries();
        $codecSort = MediaColumnReferenceCatalog::columns()['video.format']['sort_key'] ?? null;
        self::assertIsString($codecSort);
        self::assertNotSame('', $codecSort);

        $music = $this->stateIn([9], '11');
        $this->ok($this->resolver()->resolveTableContext($music, 'ctx'));
        self::assertNotSame($codecSort, $music->sort, 'The preset sort by a left out column applied.');

        $named = $this->stateIn([9], '11');
        $named->sort = $codecSort;
        $named->dir = 'asc';
        $named->sortExplicit = true;
        $this->ok($this->resolver()->resolveTableContext($named, 'ctx'));
        self::assertNotSame($codecSort, $named->sort, 'The named sort by a left out column applied.');

        $series = $this->stateIn([10], '11');
        $this->ok($this->resolver()->resolveTableContext($series, 'ctx'));
        self::assertSame([$codecSort, 'desc'], [$series->sort, $series->dir]);

        $namedSeries = $this->stateIn([10], '11');
        $namedSeries->sort = $codecSort;
        $namedSeries->dir = 'asc';
        $namedSeries->sortExplicit = true;
        $this->ok($this->resolver()->resolveTableContext($namedSeries, 'ctx'));
        self::assertSame([$codecSort, 'asc'], [$namedSeries->sort, $namedSeries->dir]);
    }

    /** @return list<array<string, mixed>> */
    private static function musicAndSeries(): array
    {
        return [
            ['id' => 9, 'paths' => [['path' => '/media/Music', 'media_type' => 'music']]],
            ['id' => 10, 'paths' => [['path' => '/media/TV', 'media_type' => 'series'], ['path' => '/media/TV-4K', 'media_type' => 'series']]],
        ];
    }

    /** @param list<int> $libraryIds */
    private function stateIn(array $libraryIds, ?string $columnPresetId = null): MediaQueryState
    {
        $state = $this->state(columnPresetId: $columnPresetId);
        $state->activeLibraryIds = $libraryIds;

        return $state;
    }

    public function testExplicitSavedFilterPresetIsKept(): void
    {
        $preset = $this->filterPreset(21, 'Movies');
        $this->stubStates(filters: $this->presetState([$preset]));

        $ctx = $this->ok($this->resolver()->resolveTableContext($this->state(filterPresetId: '21'), 'ctx'));

        self::assertSame('21', $ctx['resolved_filter_preset_id']);
    }

    public function testFilterPresetFallsBackToShowAllWhenUnknown(): void
    {
        $this->stubStates();

        $ctx = $this->ok($this->resolver()->resolveTableContext($this->state(filterPresetId: 'nope'), 'ctx'));

        self::assertSame(MediaTableMetadata::SHOW_ALL_FILTER_PRESET_ID, $ctx['resolved_filter_preset_id']);
    }

    /** A page load that names no Also Show mode opens in the chosen preset's default. */
    public function testAPageLoadWithNoContextOpensInThePresetsDefault(): void
    {
        $this->stubStates(filters: $this->presetState([$this->filterPreset(21, 'SD', AdditionalFiles::WholeTitle)]));
        $state = $this->state(filterPresetId: '21');
        $state->additionalFilesExplicit = false;

        $this->ok($this->resolver()->resolveTableContext($state, 'ctx'));

        self::assertSame(AdditionalFiles::WholeTitle, $state->additionalFiles);
        self::assertTrue($state->additionalFilesExplicit, 'A second resolve of the same request keeps the mode.');
    }

    /** A request that named its Additional files, or a partial fetch naming none, keeps it. */
    public function testANamedContextBeatsThePresetsDefault(): void
    {
        $this->stubStates(filters: $this->presetState([$this->filterPreset(21, 'SD', AdditionalFiles::WholeTitle)]));
        $state = $this->state(filterPresetId: '21');
        $state->additionalFiles = AdditionalFiles::WholeFolder;

        $this->ok($this->resolver()->resolveTableContext($state, 'ctx'));

        self::assertSame(AdditionalFiles::WholeFolder, $state->additionalFiles);
    }

    /** A URL naming `matches` keeps Matching files on a preset whose default is another mode. */
    public function testAPageLoadNamingMatchesKeepsMatchingFiles(): void
    {
        $this->stubStates(filters: $this->presetState([$this->filterPreset(21, 'SD', AdditionalFiles::WholeTitle)]));
        $state = $this->state(filterPresetId: '21');
        $state->additionalFiles = AdditionalFiles::fromRequestValue('Matches');

        $this->ok($this->resolver()->resolveTableContext($state, 'ctx'));

        self::assertSame(AdditionalFiles::MatchingFiles, $state->additionalFiles);
    }

    /** Show All and an unknown preset have no default, so a page load opens in Matching files. */
    public function testAPageLoadWithoutAPresetOpensInMatchingFiles(): void
    {
        $this->stubStates(filters: $this->presetState([$this->filterPreset(21, 'SD', AdditionalFiles::WholeTitle)]));
        $state = $this->state(filterPresetId: 'nope');
        $state->additionalFiles = AdditionalFiles::WholeTitle;
        $state->additionalFilesExplicit = false;

        $this->ok($this->resolver()->resolveTableContext($state, 'ctx'));

        self::assertSame(AdditionalFiles::MatchingFiles, $state->additionalFiles);
    }

    /** A results view opens on the run's findings, and Also Show is a mode a reader picks. */
    public function testAResultsViewWithNoContextOpensInMatchingFiles(): void
    {
        $this->stubStates(filters: $this->presetState([$this->filterPreset(21, 'SD', AdditionalFiles::WholeTitle)]));
        $this->taskJobs->method('getById')->willReturn(Result::databaseFailure('no such job'));
        $state = $this->state(filterPresetId: '21', taskResultJobId: 5);
        $state->additionalFilesExplicit = false;

        $this->ok($this->resolver()->resolveTableContext($state, 'ctx'));

        self::assertSame(AdditionalFiles::MatchingFiles, $state->additionalFiles);

        $named = $this->state(filterPresetId: '21', taskResultJobId: 5);
        $named->additionalFiles = AdditionalFiles::WholeFolder;
        $this->ok($this->resolver()->resolveTableContext($named, 'ctx'));
        self::assertSame(AdditionalFiles::WholeFolder, $named->additionalFiles, 'A named mode still widens a results view.');
    }

    // task-result columns

    public function testTaskResultColumnsInjectedAfterPinnedColumns(): void
    {
        // A preset whose FIRST column is pinned. One leading pinned column. The built-in
        // layout pins nothing, so leaning on it would test the zero-pinned case twice and
        // never the offset this method is named for.
        $preset = $this->columnPreset(11, 'Pinned first', [
            ['key' => 'file.filename', 'pinned' => true],
            ['key' => 'file.file_size'],
        ]);
        $this->stubStates(columns: $this->presetState([$preset]));
        $this->taskJobs->method('getById')->willReturn(Result::successWithObject(self::assertSucceeded(TaskJob::fromRow(['id' => 5, 'task_key' => 'find']))));
        $this->taskResultColumns->method('forJob')->willReturn([['key' => 'result_a', 'label' => 'Result A', 'type' => 'text', 'scope' => 'file']]);
        $this->taskResultColumns->method('toColumnKeysFor')->willReturn(['task.result_a']);
        $this->taskResultColumns->method('toPresetColumnsFor')->willReturn([['key' => 'task.result_a', 'pinned' => false]]);

        $ctx = $this->ok($this->resolver()->resolveTableContext($this->state(columnPresetId: '11', taskResultJobId: 5), 'ctx'));

        // Result column lands right after the single pinned column.
        $keys = $this->visibleKeys($ctx);
        self::assertSame('file.filename', $keys[0]);
        self::assertSame('task.result_a', $keys[1]);
    }

    public function testTaskResultColumnsSkippedWhenJobLookupFails(): void
    {
        $this->stubStates();
        $this->taskJobs->method('getById')->willReturn(Result::databaseFailure('no such job'));
        $this->taskResultColumns->expects(self::never())->method('forJob');

        $ctx = $this->ok($this->resolver()->resolveTableContext($this->state(columnPresetId: '11', taskResultJobId: 5), 'ctx'));

        self::assertNotContains('task.result_a', $this->visibleKeys($ctx));
    }

    // style-preset selection & ordering

    public function testAllSentinelSelectsEveryShownStylePreset(): void
    {
        $this->stubStates(styles: $this->presetState([
            $this->stylePreset(1, 'One', 'HEVC', 'fa-one'),
            $this->stylePreset(2, 'Two', 'AVC', 'fa-two'),
        ]));

        $ctx = $this->ok($this->resolver()->resolveTableContext($this->state(activeStylePresetIds: ['__all__']), 'ctx'));

        $evaluator = $ctx['style_evaluator'];
        self::assertInstanceOf(StyleEvaluator::class, $evaluator);
        self::assertNotNull($evaluator->evaluate('video.format', 'AVC'));
        self::assertNotNull($evaluator->evaluate('video.format', 'HEVC'));
    }

    /** With no style preset, every choice draws nothing, and the toolbar names no id that is gone. */
    public function testAnInstallWithNoStylePresetDrawsNothing(): void
    {
        $this->stubStates(styles: $this->presetState([]));

        foreach ([[['__all__'], ['__all__']], [[], []], [['1'], []]] as [$ids, $shown]) {
            $ctx = $this->ok($this->resolver()->resolveTableContext($this->state(activeStylePresetIds: $ids), 'ctx'));
            self::assertInstanceOf(StyleEvaluator::class, $ctx['style_evaluator']);
            self::assertNull($ctx['style_evaluator']->evaluate('video.format', 'AVC'));
            self::assertSame($shown, $ctx['active_style_preset_ids']);
        }
    }

    public function testAStylePresetThatIsGoneLeavesTheOthersInTheirOrder(): void
    {
        $this->stubStates(styles: $this->presetState([$this->stylePreset(2, 'Two', 'AVC', 'fa-two'), $this->stylePreset(5, 'Five', 'HEVC', 'fa-five')]));

        $ctx = $this->ok($this->resolver()->resolveTableContext($this->state(activeStylePresetIds: ['5', '1', '2']), 'ctx'));

        self::assertSame(['5', '2'], $ctx['active_style_preset_ids']);
    }

    /** All Styles is what the Styles menu lists, and a hidden style is not on it. */
    public function testAllSentinelLeavesOutAHiddenStylePreset(): void
    {
        $this->stubStates(styles: $this->presetState([
            $this->stylePreset(2, 'Shown', 'AVC', 'fa-shown'),
            $this->stylePreset(3, 'Hidden', 'HEVC', 'fa-hidden', isHidden: true),
        ]));

        $evaluator = $this->ok($this->resolver()->resolveTableContext($this->state(activeStylePresetIds: ['__all__']), 'ctx'))['style_evaluator'];

        self::assertInstanceOf(StyleEvaluator::class, $evaluator);
        self::assertNotNull($evaluator->evaluate('video.format', 'AVC'));
        self::assertNull($evaluator->evaluate('video.format', 'HEVC'));
    }

    public function testAHiddenStylePresetNamedByIdStillApplies(): void
    {
        $this->stubStates(styles: $this->presetState([
            $this->stylePreset(2, 'Shown', 'AVC', 'fa-shown'),
            $this->stylePreset(3, 'Hidden', 'HEVC', 'fa-hidden', isHidden: true),
        ]));

        $evaluator = $this->ok($this->resolver()->resolveTableContext($this->state(activeStylePresetIds: ['2', '3']), 'ctx'))['style_evaluator'];

        self::assertInstanceOf(StyleEvaluator::class, $evaluator);
        self::assertSame('fa-hidden', $evaluator->evaluate('video.format', 'HEVC')?->icon);
    }

    /** A tab, a link, a workspace, and a default name a preset by id, and hiding changes none of them. */
    public function testAHiddenColumnAndFilterPresetStillResolveById(): void
    {
        $this->stubStates(
            columns: $this->presetState([
                new UiPreset(11, 'column', 'Hidden layout', false, true, [['key' => 'file.filename']], '', ''),
            ]),
            filters: $this->presetState([
                new UiPreset(21, 'filter', 'Hidden filter', false, true, ['rules' => [], 'additional_files' => 'title'], '', ''),
            ]),
        );
        $state = $this->state(columnPresetId: '11', filterPresetId: '21');
        $state->additionalFilesExplicit = false;

        $ctx = $this->ok($this->resolver()->resolveTableContext($state, 'ctx'));

        self::assertSame('11', $ctx['resolved_column_preset_id']);
        self::assertSame(['file.filename'], $this->visibleKeys($ctx));
        self::assertSame('21', $ctx['resolved_filter_preset_id']);
        self::assertSame(AdditionalFiles::WholeTitle, $state->additionalFiles);
    }

    public function testAHiddenPresetTheStateNamesStillApplies(): void
    {
        $this->stubStates(
            columns: $this->presetState([
                new UiPreset(11, 'column', 'Hidden layout', false, true, [['key' => 'file.filename']], '', ''),
            ]),
        );

        $ctx = $this->ok($this->resolver()->resolveTableContext($this->state(columnPresetId: '11'), 'ctx'));

        self::assertSame('11', $ctx['resolved_column_preset_id']);
    }

    public function testExplicitStylePresetOrderDrivesFirstMatchWins(): void
    {
        // Both presets decorate the SAME value with different icons; the active-id
        // order decides which one wins under first-match-wins evaluation.
        $presetTen = $this->stylePreset(10, 'Ten', 'HEVC', 'fa-ten');
        $presetTwenty = $this->stylePreset(20, 'Twenty', 'HEVC', 'fa-twenty');
        $this->stubStates(styles: $this->presetState([$presetTen, $presetTwenty]));

        $ctx = $this->ok($this->resolver()->resolveTableContext($this->state(activeStylePresetIds: ['20', '10']), 'ctx'));

        $evaluator = $ctx['style_evaluator'];
        self::assertInstanceOf(StyleEvaluator::class, $evaluator);
        $deco = $evaluator->evaluate('video.format', 'HEVC');
        self::assertNotNull($deco);
        // '20' was listed first, so its decoration wins.
        self::assertSame('fa-twenty', $deco->icon);
    }

    // temp filter rules

    public function testTempFilterRulesAreParsedOntoTheContext(): void
    {
        $this->stubStates();
        $raw = '[{"source":"file","field":"file_extension","operator":"eq","values":["mkv"]}]';

        $ctx = $this->ok($this->resolver()->resolveTableContext($this->state(tempFiltersRaw: $raw), 'ctx'));

        self::assertIsArray($ctx['temp_filter_rules']);
        self::assertCount(1, $ctx['temp_filter_rules']);
        self::assertSame([], $ctx['temp_filter_errors']);
    }

    public function testMalformedTemporaryComparisonCarriesARequestScopedContextError(): void
    {
        $this->stubStates();
        $raw = '[{"source":"file","field":"file_size","operator":"percent_above_gte","values":[],"percent":"10"}]';

        $ctx = $this->ok($this->resolver()->resolveTableContext($this->state(tempFiltersRaw: $raw), 'ctx'));

        self::assertSame([], $ctx['temp_filter_rules']);
        self::assertSame(
            ['Invalid field comparison: Select a comparison field.'],
            $ctx['temp_filter_errors'],
        );
    }

    // buildFilterLookupData

    public function testBuildFilterLookupDedupesNamesCaseInsensitivelyAndSortsNaturally(): void
    {

        $result = $this->resolver()->buildFilterLookupData(
            libraries: [],
            tagMapsByType: ['radarr' => [1 => 'Action', 2 => 'anime'], 'sonarr' => [3 => 'ACTION', 4 => 'Drama']],
            cfMapsByType: [],
        );

        // 'ACTION' is a case-insensitive duplicate of 'Action'. Kept once; natural sort.
        self::assertSame(
            [['name' => 'Action'], ['name' => 'anime'], ['name' => 'Drama']],
            $result['mediamanager_tags'],
        );
    }

    public function testBuildFilterLookupMergesRootPathsPerLibrary(): void
    {
        $this->scopeLibraries = [
            ['id' => 7, 'paths' => [['id' => 31, 'path' => '/m/a'], ['id' => 32, 'path' => '/m/b']]],
        ];

        $result = $this->resolver()->buildFilterLookupData(
            libraries: [['id' => 7, 'name' => 'Alpha'], ['id' => 8, 'name' => 'Beta']],
            tagMapsByType: [],
            cfMapsByType: [],
        );

        self::assertSame(
            [
                ['id' => 7, 'name' => 'Alpha', 'root_paths' => ['/m/a', '/m/b'], 'folders' => [['id' => 31, 'path' => '/m/a'], ['id' => 32, 'path' => '/m/b']]],
                ['id' => 8, 'name' => 'Beta', 'root_paths' => [], 'folders' => []],
            ],
            $result['libraries'],
        );
        self::assertSame(
            [
                ['id' => 31, 'name' => '/m/a', 'library_id' => 7, 'group' => 'Alpha'],
                ['id' => 32, 'name' => '/m/b', 'library_id' => 7, 'group' => 'Alpha'],
            ],
            $result['library_folders'],
            'The Library Folder list names each folder by its path under the name of its library.',
        );
    }

    public function testBuildFilterLookupLoadsMapsFromRepositoryWhenNull(): void
    {
        $this->servarrLookup->expects(self::once())->method('loadTagMapsByType')
            ->willReturn(Result::successWithArray(['radarr' => [1 => 'Kids']]));
        $this->servarrLookup->expects(self::once())->method('loadCustomFormatMapsByType')
            ->willReturn(Result::successWithArray(['radarr' => [1 => 'x264']]));

        $result = $this->resolver()->buildFilterLookupData([]);

        self::assertSame([['name' => 'Kids']], $result['mediamanager_tags']);
        self::assertSame([['name' => 'x264']], $result['mediamanager_custom_formats']);
    }

    public function testBuildFilterLookupSkipsLibrariesMissingIdOrName(): void
    {

        $result = $this->resolver()->buildFilterLookupData(
            libraries: [['id' => 7], ['name' => 'NoId'], ['id' => 9, 'name' => 'Good']],
            tagMapsByType: [],
            cfMapsByType: [],
        );

        self::assertCount(1, $result['libraries']);
        self::assertSame('Good', $result['libraries'][0]['name']);
    }

    // A tab's draft

    public function testADraftChangesTheColumnsOfThePresetItIsSentWith(): void
    {
        $this->stubStates(columns: $this->presetState([
            $this->columnPreset(11, 'Layout', [['key' => 'file.filename'], ['key' => 'file.file_size']]),
        ]));
        $state = $this->state(columnPresetId: '11');
        $state->columnDraft = '11:*file.file_size,-file.filename;12:file.file_mtime';

        $context = $this->ok($this->resolver()->resolveTableContext($state, 'ctx'));

        self::assertSame(['file.file_size'], $this->visibleKeys($context));
        self::assertSame($state->columnDraft, $context['column_draft']);
        $configs = $context['visible_column_configs'];
        self::assertIsArray($configs);
        self::assertIsArray($configs[0]);
        self::assertTrue($configs[0]['highlight'] ?? false);
    }

    public function testADraftSentWithAPresetThatIsGoneAppliesToNothing(): void
    {
        $this->stubStates(columns: $this->presetState([
            $this->columnPreset(11, 'Layout', [['key' => 'file.filename'], ['key' => 'file.file_size']]),
        ]));
        $state = $this->state(columnPresetId: '99');
        $state->columnDraft = '99:file.file_size';

        $context = $this->ok($this->resolver()->resolveTableContext($state, 'ctx'));

        self::assertSame(MediaColumnReferenceCatalog::defaultColumnKeys(), $this->visibleKeys($context));
        self::assertSame('', $context['column_draft']);
    }

    // The Posters view's preset and sort

    /**
     * The Posters view has a column preset of its own, after its five fixed columns. With none
     * chosen, or one that is gone, it opens with the built-in Default.
     */
    public function testThePostersViewHasAColumnPresetOfItsOwn(): void
    {
        $this->stubStates(columns: $this->presetState([
            $this->columnPreset(11, 'Layout', [['key' => 'file.file_size']]),
            $this->columnPreset(12, 'Of titles', [['key' => 'file.file_mtime'], ['key' => 'video.format', 'enabled' => false]]),
        ]));
        $state = $this->titlesState();

        $context = $this->ok($this->resolver()->resolveTableContext($state, 'ctx'));
        $fixed = ['file.filename', 'title.release_year', 'title.added_at', 'calc_title.file_count', 'calc_title.total_file_size'];
        self::assertSame('__none__', $context['resolved_column_preset_id']);
        self::assertSame([...$fixed, 'video.resolution', 'video.format', 'file.file_type', 'file.file_mtime'], $this->titlesKeys($context), 'The Year is a fixed column, and File Size is the Total Size of a title.');

        $state = $this->titlesState();
        $state->postersColumnPresetId = '12';
        $context = $this->ok($this->resolver()->resolveTableContext($state, 'ctx'));
        self::assertSame(['12', [...$fixed, 'file.file_mtime']], [$context['resolved_column_preset_id'], $this->titlesKeys($context)]);

        foreach (['99' => 'One that is gone.', '__posters__' => 'The Titles preset, which is gone.'] as $gone => $message) {
            $state = $this->titlesState();
            $state->postersColumnPresetId = (string) $gone;
            self::assertSame('__none__', $this->ok($this->resolver()->resolveTableContext($state, 'ctx'))['resolved_column_preset_id'], $message);
        }

        $state = $this->state(columnPresetId: '11');
        $state->postersColumnPresetId = '12';
        $context = $this->ok($this->resolver()->resolveTableContext($state, 'ctx'));
        self::assertSame(['11', []], [$context['resolved_column_preset_id'], $this->titlesKeys($context)], 'A table of files.');
    }

    /** A draft of the Posters view's preset changes the headers after the fixed ones, and a draft of another preset does not. */
    public function testADraftOfThePostersViewsPresetChangesItsHeaders(): void
    {
        $this->stubStates();
        $state = $this->titlesState();
        $state->columnDraft = '__none__:audio.format,file.filename;7:file.file_mtime';

        $context = $this->ok($this->resolver()->resolveTableContext($state, 'ctx'));

        self::assertSame(
            ['file.filename', 'title.release_year', 'title.added_at', 'calc_title.file_count', 'calc_title.total_file_size', 'audio.format'],
            $this->titlesKeys($context),
        );
    }

    /** @return iterable<string, array{string, string, array{string, string}}> */
    public static function postersSorts(): iterable
    {
        yield 'a column the headers show' => ['audio.format', 'desc', ['audio.format', 'desc']];
        yield 'none named takes the preset\'s own' => ['', 'asc', ['title.release_year', 'desc']];
        yield 'a column that left the preset' => ['video.format', 'asc', ['title.release_year', 'desc']];
        yield 'a hidden column' => ['text.format', 'asc', ['title.release_year', 'desc']];
        yield 'a column that sorts no titles' => ['file.file_path', 'asc', ['title.release_year', 'desc']];
        yield 'no column' => ['x', 'desc', ['title.release_year', 'desc']];
    }

    /** @param array{string, string} $expected */
    #[DataProvider('postersSorts')]
    public function testThePostersViewSortsByAColumnItShowsOrThePresetsOwn(string $sort, string $direction, array $expected): void
    {
        $this->stubStates(columns: $this->presetState([
            $this->columnPreset(12, 'Of titles', [['key' => 'audio.format'], ['key' => 'title.release_year', 'sort' => 'desc'], ['key' => 'text.format', 'enabled' => false], ['key' => 'file.file_path']]),
        ]));
        $state = $this->titlesState();
        $state->postersColumnPresetId = '12';
        $state->postersSort = $sort;
        $state->postersDirection = $direction;

        $this->ok($this->resolver()->resolveTableContext($state, 'ctx'));

        self::assertSame($expected, [$state->postersSort, $state->postersDirection]);
    }

    /** A preset that sorts by nothing a title has one value of goes on with the title. */
    public function testAPresetWithNoSortOfTitlesGoesOnWithTheTitle(): void
    {
        $this->stubStates(columns: $this->presetState([
            $this->columnPreset(12, 'Of files', [['key' => 'file.file_path', 'sort' => 'desc'], ['key' => 'audio.format']]),
        ]));
        $state = $this->titlesState();
        $state->postersColumnPresetId = '12';
        $state->postersSort = 'gone.column';
        $state->postersDirection = 'desc';

        $this->ok($this->resolver()->resolveTableContext($state, 'ctx'));

        self::assertSame(['file.filename', 'asc'], [$state->postersSort, $state->postersDirection]);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function folderSorts(): iterable
    {
        yield 'a column the headers show' => ['folder', 'audio.format', 'audio.format'];
        yield 'a hidden column' => ['folder', 'text.format', ''];
        yield 'a column that left the preset' => ['folder', 'video.format', ''];
        yield 'a column no folder has one value of' => ['folder', 'file.file_path', ''];
        yield 'another view' => ['flat', 'audio.format', ''];
    }

    /** The folders' order is a column the headers show that a folder has one value of, and the preset's sort never is. */
    #[DataProvider('folderSorts')]
    public function testTheFoldersOrderIsAColumnTheHeadersShow(string $view, string $asked, string $expected): void
    {
        $this->stubStates(columns: $this->presetState([
            $this->columnPreset(12, 'Wide', [['key' => 'audio.format', 'sort' => 'desc'], ['key' => 'text.format', 'enabled' => false], ['key' => 'file.file_path']]),
        ]));
        $state = $this->state(columnPresetId: '12');
        $state->view = $view;
        $state->folderSort = $asked;
        $this->ok($this->resolver()->resolveTableContext($state, 'ctx'));
        self::assertSame($expected, $state->folderSort);

        $state = $this->state(columnPresetId: '12');
        $state->view = 'folder';
        $this->ok($this->resolver()->resolveTableContext($state, 'ctx'));
        self::assertSame('', $state->folderSort);
    }

    private function titlesState(): MediaQueryState
    {
        $state = $this->state(columnPresetId: '11');
        $state->showsTitles = true;

        return $state;
    }

    /**
     * @param array<string, mixed> $context
     * @return list<string>
     */
    private function titlesKeys(array $context): array
    {
        $columns = $context['posters_column_configs'] ?? [];
        self::assertIsArray($columns);

        return array_map(static fn(mixed $column): string => is_array($column) ? Cast::toString($column['key'] ?? '') : '', array_values($columns));
    }

    // The context payload, as a contract

    /**
     * The context is the only thing standing between the preset repositories and
     * everything that renders `/media`. Both payload builders, the tree, the subfolder
     * query, the single-row swap and the filter resolver all read it by key, and each has
     * its own `?? default` for a key that is not there. So a context that quietly drops a
     * key does not fail: it degrades every one of those surfaces to its fallback at once,
     * which reads as "my presets are gone".
     *
     * Nothing asserted the key set. This pins it whole, in order.
     */
    public function testTheContextCarriesExactlyTheKeysItsConsumersRead(): void
    {
        $this->stubStates();

        $ctx = $this->ok($this->resolver()->resolveTableContext($this->state(), 'ctx'));

        self::assertSame([
            'resolved_column_preset_id',
            'column_draft',
            'posters_column_configs',
            'resolved_filter_preset_id',
            'temp_filter_rules',
            'temp_filter_errors',
            'column_presets',
            'filter_presets',
            'style_presets',
            'active_style_preset_ids',
            'style_evaluator',
            'visible_column_configs',
            'visible_column_keys',
            'column_metadata',
            'task_result_context',
            'column_preset_notice',
        ], array_keys($ctx));
    }

    /**
     * Each of the three preset lists reaches the context from its OWN repository state.
     * The three are built by the same code path and differ only in which state they read,
     * so a swap is invisible in any test that drives one list at a time. Here all three
     * hold different presets.
     */
    public function testEachPresetListComesFromItsOwnState(): void
    {
        $this->stubStates(
            columns: $this->presetState([$this->columnPreset(11, 'A column preset', [['key' => 'file.filename']])]),
            filters: $this->presetState([$this->filterPreset(22, 'A filter preset')]),
            styles: $this->presetState([$this->stylePreset(33, 'A style preset', 'HEVC', 'star', false)]),
        );

        $ctx = $this->ok($this->resolver()->resolveTableContext($this->state(), 'ctx'));

        self::assertSame(['A column preset'], self::presetNames($ctx['column_presets']));
        self::assertSame(['A filter preset'], self::presetNames($ctx['filter_presets']));
        self::assertSame(['A style preset'], self::presetNames($ctx['style_presets']));
    }

    /**
     * The active style ids are echoed back in their order. The client reads them to check the
     * right chips, and the evaluator's own ORDER is derived from them, so a context that
     * reported a different list would show a selection the table is not using.
     */
    public function testTheActiveStyleIdsAreEchoedBackAsGiven(): void
    {
        $this->stubStates(styles: $this->presetState([$this->stylePreset(4, 'Four', 'AVC', 'fa-four'), $this->stylePreset(9, 'Nine', 'HEVC', 'fa-nine')]));

        $ctx = $this->ok($this->resolver()->resolveTableContext($this->state(activeStylePresetIds: ['9', '4']), 'ctx'));

        self::assertSame(['9', '4'], $ctx['active_style_preset_ids']);
    }

    /** The column catalog reaches the client as a LIST. A keyed map iterates as nothing. */
    public function testTheColumnCatalogIsHandedOverAsAList(): void
    {
        $this->stubStates();

        $ctx = $this->ok($this->resolver()->resolveTableContext($this->state(), 'ctx'));

        self::assertIsArray($ctx['column_metadata']);
        self::assertNotSame([], $ctx['column_metadata']);
        self::assertSame(range(0, count($ctx['column_metadata']) - 1), array_keys($ctx['column_metadata']));
    }

    /** An evaluator is always present, so every consumer can call it without a null check. */
    public function testAnEvaluatorIsAlwaysPresentEvenWithNoStylePresets(): void
    {
        $this->stubStates();

        $ctx = $this->ok($this->resolver()->resolveTableContext($this->state(), 'ctx'));

        self::assertInstanceOf(StyleEvaluator::class, $ctx['style_evaluator']);
    }

    // Result layout composition

    /**
     * Filename owns the first position and task columns form one contiguous block after it.
     * The composer unpins every later column for this view so the saved preset can keep its
     * own pin choices without violating the table's contiguous pinned-prefix contract.
     *
     * @param array<int, array<string, bool|string>> $columns
     * @param list<string>                            $expected
     */
    #[DataProvider('pinnedLayouts')]
    public function testResultColumnsAreComposedAfterFilename(array $columns, array $expected): void
    {
        $this->stubStates(columns: $this->presetState([$this->columnPreset(11, 'Layout', $columns)]));
        $this->taskJobs->method('getById')->willReturn(Result::successWithObject(self::assertSucceeded(TaskJob::fromRow(['id' => 5, 'task_key' => 'find']))));
        $this->taskResultColumns->method('forJob')->willReturn([['key' => 'result_a', 'label' => 'Result A', 'type' => 'text', 'scope' => 'file']]);
        $this->taskResultColumns->method('toColumnKeysFor')->willReturn(['task.result_a']);
        $this->taskResultColumns->method('toPresetColumnsFor')->willReturn([['key' => 'task.result_a', 'pinned' => false]]);

        $ctx = $this->ok($this->resolver()->resolveTableContext($this->state(columnPresetId: '11', taskResultJobId: 5), 'ctx'));

        self::assertSame($expected, $this->visibleKeys($ctx));
    }

    /** @return array<string, array{array<int, array<string, bool|string>>, list<string>}> */
    public static function pinnedLayouts(): array
    {
        return [
            'nothing pinned' => [
                [['key' => 'file.filename'], ['key' => 'file.file_size']],
                ['file.filename', 'task.result_a', 'file.file_size'],
            ],
            'one leading pinned column' => [
                [['key' => 'file.filename', 'pinned' => true], ['key' => 'file.file_size']],
                ['file.filename', 'task.result_a', 'file.file_size'],
            ],
            'two leading pinned columns' => [
                [
                    ['key' => 'file.filename', 'pinned' => true],
                    ['key' => 'file.file_path', 'pinned' => true],
                    ['key' => 'file.file_size'],
                ],
                ['file.filename', 'task.result_a', 'file.file_path', 'file.file_size'],
            ],
            'a pin further down does not count as leading' => [
                [
                    ['key' => 'file.filename', 'pinned' => true],
                    ['key' => 'file.file_size'],
                    ['key' => 'file.file_path', 'pinned' => true],
                ],
                ['file.filename', 'task.result_a', 'file.file_size', 'file.file_path'],
            ],
            'every column pinned' => [
                [
                    ['key' => 'file.filename', 'pinned' => true],
                    ['key' => 'file.file_size', 'pinned' => true],
                ],
                ['file.filename', 'task.result_a', 'file.file_size'],
            ],
        ];
    }

    /** The same splice moves the CONFIGS, or the table renders a header with no column under it. */
    public function testTheColumnConfigsAreSplicedInStepWithTheKeys(): void
    {
        $this->stubStates(columns: $this->presetState([$this->columnPreset(11, 'Layout', [
            ['key' => 'file.filename', 'pinned' => true],
            ['key' => 'file.file_size'],
        ])], ));
        $this->taskJobs->method('getById')->willReturn(Result::successWithObject(self::assertSucceeded(TaskJob::fromRow(['id' => 5, 'task_key' => 'find']))));
        $this->taskResultColumns->method('forJob')->willReturn([['key' => 'result_a', 'label' => 'Result A', 'type' => 'text', 'scope' => 'file']]);
        $this->taskResultColumns->method('toColumnKeysFor')->willReturn(['task.result_a']);
        $this->taskResultColumns->method('toPresetColumnsFor')->willReturn([['key' => 'task.result_a', 'pinned' => false]]);

        $ctx = $this->ok($this->resolver()->resolveTableContext($this->state(columnPresetId: '11', taskResultJobId: 5), 'ctx'));

        $configs = $ctx['visible_column_configs'];
        self::assertIsArray($configs);
        $keys = [];
        foreach ($configs as $config) {
            self::assertIsArray($config);
            $keys[] = $config['key'] ?? null;
        }

        self::assertSame($this->visibleKeys($ctx), $keys, 'the configs must be in step with the keys');
    }

    /**
     * A job that declares no result columns leaves the preset's layout entirely alone.
     * no splice, no reordering.
     */
    public function testAJobWithNoResultColumnsLeavesTheLayoutUntouched(): void
    {
        $this->stubStates(columns: $this->presetState([$this->columnPreset(11, 'Layout', [
            ['key' => 'file.filename', 'pinned' => true],
            ['key' => 'file.file_size'],
        ])], ));
        $this->taskJobs->method('getById')->willReturn(Result::successWithObject(self::assertSucceeded(TaskJob::fromRow(['id' => 5, 'task_key' => 'find']))));
        $this->taskResultColumns->method('forJob')->willReturn([]);
        $this->taskResultColumns->expects(self::never())->method('toColumnKeysFor');

        $ctx = $this->ok($this->resolver()->resolveTableContext($this->state(columnPresetId: '11', taskResultJobId: 5), 'ctx'));

        self::assertSame(['file.filename', 'file.file_size'], $this->visibleKeys($ctx));
    }

    /**
     * @param  mixed $presets
     * @return list<string>
     */
    private static function presetNames(mixed $presets): array
    {
        self::assertIsArray($presets);

        $names = [];
        foreach ($presets as $preset) {
            self::assertInstanceOf(UiPreset::class, $preset);
            $names[] = $preset->name;
        }

        return $names;
    }

    // helpers

    private function resolver(): MediaTableContextResolver
    {
        $logger = self::createStub(LoggerInterface::class);
        $resultHandler = new ResultHandler($logger);

        // Call-through cache: StylePresetRepository::getStylePresets() delegates to
        // the loader, which reads the same mocked UiPresetRepository.
        $cache = self::createStub(VersionedCache::class);
        $cache->method('get')->willReturnCallback(
            static fn(string $ns, string $key, callable $loader): mixed => $loader(),
        );
        $stylePresetRepository = new StylePresetRepository($this->uiPresets, $cache, $resultHandler);

        return new MediaTableContextResolver(
            $resultHandler,
            $this->uiPresets,
            $stylePresetRepository,
            $this->taskJobs,
            $this->taskResultColumns,
            $this->libraries,
            $this->servarrLookup,
            new TempFilterRuleParser($logger),
            new StyleEvaluatorFactory(
                new MediaServerGroupVisibility(StubConnectionRegistry::allScanProviders()->providers()),
                self::createStub(ExtensionGroupService::class),
                self::createStub(\App\Library\Libraries\LibraryRepository::class),
            ),
            new MediaResultLayoutComposer(),
            self::createStub(Config::class),
            new TaskRegistry(),
            new TaskResultPresenter(),
            $this->taskFiles,
            $this->stagedOutputs,
        );
    }

    /**
     * Convenience: pin all three preset states at once. Defaults are empty valid
     * states so a test only has to name the one it drives.
     */
    /**
     * @param Result<array<mixed>>|null $columns
     * @param Result<array<mixed>>|null $filters
     * @param Result<array<mixed>>|null $styles
     */
    private function stubStates(?Result $columns = null, ?Result $filters = null, ?Result $styles = null): void
    {
        $this->uiPresets->method('getColumnPresets')->willReturn($columns ?? $this->presetState([]));
        $this->uiPresets->method('getFilterPresets')->willReturn($filters ?? $this->presetState([]));
        $this->uiPresets->method('getStylePresets')->willReturn($styles ?? $this->presetState([]));
    }

    /**
     * @param list<UiPreset> $presets
     * @return Result<array<mixed>>
     */
    private function presetState(array $presets): Result
    {
        return Result::successWithArray(['presets' => $presets]);
    }

    /**
     * @param string[] $activeStylePresetIds
     */
    private function state(
        ?string $columnPresetId = null,
        ?string $filterPresetId = null,
        ?int    $taskResultJobId = null,
        array   $activeStylePresetIds = [],
        string  $tempFiltersRaw = '',
    ): MediaQueryState {
        $state = new MediaQueryState();
        $state->columnPresetId = $columnPresetId;
        $state->filterPresetId = $filterPresetId;
        $state->taskResultJobId = $taskResultJobId;
        $state->activeStylePresetIds = $activeStylePresetIds;
        $state->tempFiltersRaw = $tempFiltersRaw;

        return $state;
    }

    /**
     * Resolves preset 11 with these columns over a state holding the saved default sort,
     * `filename` ascending, and returns that state.
     *
     * @param array<int, array<string, bool|string>> $columns
     */
    private function resolveSortWith(array $columns, bool $explicit): MediaQueryState
    {
        $this->stubStates(columns: $this->presetState([$this->columnPreset(11, 'Sorted', $columns)]));
        $state = $this->state(columnPresetId: '11');
        $state->sort = 'filename';
        $state->dir = 'asc';
        $state->sortExplicit = $explicit;

        $this->ok($this->resolver()->resolveTableContext($state, 'ctx'));

        return $state;
    }

    /**
     * Resolves a request that names `$sort` descending, over preset 11 whose sort is size
     * descending, on the results view of a finder run that recorded `recorded` when
     * `$recorded`, and on the plain table otherwise.
     */
    private function resolveResultSort(string $sort, bool $recorded): MediaQueryState
    {
        $this->stubStates(columns: $this->presetState([$this->columnPreset(11, 'Sorted', [['key' => 'file.file_size', 'sort' => 'desc']])]));
        $job = self::assertSucceeded(TaskJob::fromRow([
            'id' => 5, 'task_key' => TaskKeys::of(FindUntrackedEpisodeFiles::class), 'status' => 'completed',
        ]));
        $this->taskJobs->method('getById')->willReturn(Result::successWithObject($job));
        $this->taskResultColumns->method('forJob')->willReturn([['key' => 'recorded', 'label' => 'Recorded', 'type' => 'decimal', 'scope' => 'file']]);
        $state = $this->state(columnPresetId: '11', taskResultJobId: $recorded ? 5 : null);
        $state->sort = $sort;
        $state->dir = 'desc';
        $state->sortExplicit = true;

        $this->ok($this->resolver()->resolveTableContext($state, 'ctx'));

        return $state;
    }

    /** @param array<int, array<string, bool|string>> $columns */
    private function columnPreset(int $id, string $name, array $columns): UiPreset
    {
        return new UiPreset($id, 'column', $name, false, false, $columns, '', '');
    }

    private function filterPreset(int $id, string $name, AdditionalFiles $additionalFiles = AdditionalFiles::MatchingFiles): UiPreset
    {
        return new UiPreset($id, 'filter', $name, false, false, ['rules' => [], 'additional_files' => $additionalFiles->value], '', '');
    }

    private function stylePreset(int $id, string $name, string $matchValue, string $icon, bool $isHidden = false): UiPreset
    {
        $style = [
            'id'         => 's' . $id,
            'enabled'    => true,
            'columns'    => [['source' => 'video', 'field' => 'format']],
            'operator'   => 'eq',
            'values'     => [$matchValue],
            'decoration' => ['icon' => $icon, 'iconColor' => '', 'borderColor' => '', 'textColor' => ''],
        ];

        return new UiPreset($id, 'style', $name, false, $isHidden, ['version' => 1, 'styles' => [$style]], '', '');
    }

    /**
     * @param array<string, mixed> $ctx
     * @return list<mixed>
     */
    private function visibleKeys(array $ctx): array
    {
        self::assertArrayHasKey('visible_column_keys', $ctx);
        $keys = $ctx['visible_column_keys'];
        self::assertIsArray($keys);

        return array_values($keys);
    }

    /**
     * @param Result<array<mixed>> $result
     * @return array<string, mixed>
     */
    private function ok(Result $result): array
    {
        self::assertTrue($result->isSuccess(), 'resolveTableContext must succeed');
        $value = $result->getValue();
        self::assertIsArray($value);

        /** @var array<string, mixed> $value */
        return $value;
    }
    /** @return iterable<string, array{?string}> */
    public static function missingSelections(): iterable
    {
        yield 'no selection' => [null];
        yield 'deleted selection' => ['99'];
        yield 'invalid selection' => ['ghost'];
    }

    /** A selection that names no saved preset opens the catalog layout and Show All even when other saved presets exist. */
    #[\PHPUnit\Framework\Attributes\DataProvider('missingSelections')]
    public function testMissingSelectionsUseTheBuiltInLayoutAndShowAll(?string $selectedId): void
    {
        $this->stubStates(
            columns: $this->presetState([$this->columnPreset(11, 'Other layout', [['key' => 'file.file_size']])]),
            filters: $this->presetState([$this->filterPreset(12, 'Other filter')]),
        );
        $ctx = $this->ok($this->resolver()->resolveTableContext($this->state(columnPresetId: $selectedId, filterPresetId: $selectedId), 'ctx'));

        self::assertSame([
            MediaTableMetadata::SIMPLE_COLUMN_PRESET_ID, MediaTableMetadata::SHOW_ALL_FILTER_PRESET_ID,
            MediaColumnReferenceCatalog::defaultColumnKeys(),
        ], [
            $ctx['resolved_column_preset_id'], $ctx['resolved_filter_preset_id'], $ctx['visible_column_keys'],
        ]);
    }
}
