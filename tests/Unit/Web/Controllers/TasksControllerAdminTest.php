<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\AppSettingsRepository;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Libraries\LibraryRepository;
use App\Realtime\Mercure\Events\TaskJobsMutatedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureSettings;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\Models\MasterOptions;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskLifecycleService;
use App\Tasks\Execution\TaskPresetEditor;
use App\Tasks\Execution\TaskPresetOptionsValidator;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskPresetTransfer;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\JobFolderProgressRepository;
use App\Tasks\Jobs\ReviewSource;
use App\Tasks\Jobs\TaskDashboardKind;
use App\Tasks\Jobs\TaskHistoryFilter;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Results\TaskResultRepository;
use App\Tasks\TrackEdit\Recipe\V2\TrackCustomRuleParser;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Parser;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\User\Convert\EditTracks;
use App\Tasks\User\Rename\RenameUndoLauncher;
use App\Tasks\User\Subtitles\EmbedSubtitles;
use App\Web\Controllers\TasksController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\TaskDefinitionPresenter;
use App\Web\Security\CsrfService;
use App\Web\Services\PinnedTasks\PinnedTaskService;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The admin/history + preset half of TasksController. The endpoints the sibling
 * {@see TasksControllerTest} (launch/cancel/retry via the live lifecycle) does not reach:
 * bulk status/delete, getOne, listPresets, and preset create/delete. What is pinned is
 * the guard-and-map layer the controller owns: CSRF on every mutation, the positive-int
 * job-id filter that collapses a `['0','-3']` list to nothing (400), the Mercure fan-out
 * that a successful bulk op must emit so other dashboards refresh, and the preset guards
 * (unknown task_key to 400, non-positive preset_id to 400, a delete no-op surfaced as a
 * failure rather than a silent success).
 *
 * These endpoints never touch the lifecycle service, so it is mocked here (bare).
 */
#[AllowMockObjectsWithoutExpectations]
final class TasksControllerAdminTest extends TestCase
{
    use \Tests\Support\Tasks\CreatesHistoryFilterResolver;

    private TaskHandler&Stub $taskHandler;
    private TaskLifecycleService&Stub $taskLifecycleService;
    private TaskJobRepository&MockObject $taskJobRepository;
    private TaskPresetRepository&MockObject $taskPresetRepository;
    private TaskRegistry&Stub $taskRegistry;
    private CsrfService&Stub $csrf;
    private LibraryRepository&Stub $libraryRepository;
    private MercurePublisher&MockObject $mercurePublisher;
    private ?\App\Tasks\Staging\StagedOutputNotifier $stagedOutputNotifier = null;

    protected function setUp(): void
    {
        $this->taskHandler = self::createStub(TaskHandler::class);
        $this->taskLifecycleService = self::createStub(TaskLifecycleService::class);
        $this->taskJobRepository = $this->createMock(TaskJobRepository::class);
        $this->taskPresetRepository = $this->createMock(TaskPresetRepository::class);
        $this->taskRegistry = self::createStub(TaskRegistry::class);
        $this->csrf = self::createStub(CsrfService::class);
        $this->libraryRepository = self::createStub(LibraryRepository::class);
        $this->mercurePublisher = $this->createMock(MercurePublisher::class);

        $this->mercurePublisher->method('publishJobsMutated')->willReturn(Result::success());
    }

    private function controller(?ViewRenderer $renderer = null, ?LoggerInterface $logger = null): TasksController
    {
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::successWithArray([]));
        return new TasksController(
            $this->taskHandler,
            $this->taskLifecycleService,
            $this->taskJobRepository,
            $this->taskPresetRepository,
            $this->taskRegistry,
            new TaskDefinitionPresenter(RunOptionsFactory::with([])),
            self::createStub(ResultHandler::class),
            $this->csrf,
            $renderer ?? self::createStub(ViewRenderer::class),
            $this->libraryRepository,
            $logger ?? self::createStub(LoggerInterface::class),
            $this->mercurePublisher,
            new MercureSettings('', null, null, false),
            new PinnedTaskService($settings, $this->taskRegistry, self::createStub(ResultHandler::class)),
            new RenameUndoLauncher(
                $this->taskJobRepository,
                self::createStub(TaskResultRepository::class),
                self::createStub(MediaFileRepository::class),
                $this->taskHandler,
                self::createStub(ResultHandler::class),
                self::createStub(LoggerInterface::class),
                new TaskRegistry(),
                new \App\Tasks\User\Rename\MoveBackPlan(
                    self::createStub(TaskResultRepository::class),
                    self::createStub(MediaFileRepository::class),
                    self::createStub(\App\Tasks\Batch\Processors\StoppedMoveLibraryRows::class),
                    new \App\Tasks\Batch\Progress\TaskRowMutationDispatcher($this->mercurePublisher, self::createStub(ResultHandler::class)),
                    self::createStub(ResultHandler::class),
                    self::createStub(LoggerInterface::class),
                    $this->taskJobRepository,
                ),
            ),
            $this->historyFilterResolver($this->taskRegistry),
            self::createStub(JobFolderProgressRepository::class),
            new TaskPresetEditor($this->taskPresetRepository, $this->taskRegistry, new LaunchOptionSanitizer(self::createStub(LoggerInterface::class)), self::createStub(ResultHandler::class), self::createStub(\App\Config\Cli\RunOptions::class)),
            self::taskPresetTransfer(),
            new \App\Web\Services\ExportedViewFiles($this->taskJobRepository, $this->taskRegistry, self::createStub(ResultHandler::class)),
            self::createStub(MediaFileRepository::class),
            new \App\Tasks\System\ViewExport\ViewCsvFileSweeper(self::createStub(\App\Core\Database\MainDatabase::class), new \App\Core\Database\SqliteRunnerFactory(), self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class)),
            new \App\Tasks\Execution\EditDryRunOptions($this->taskJobRepository, new TaskRegistry(), $this->taskLifecycleService, self::createStub(MediaFileRepository::class), self::createStub(TaskPresetRepository::class), self::createStub(ResultHandler::class), new \App\Core\Files\UnreachableRootGuard(new \Tests\Support\Logging\SpyLogger(), new \Tests\Support\Clock\SettableMonotonicClock(), new \Tests\Support\Files\InProcessDiskQuestions(), new \App\Core\Files\MountTable(sys_get_temp_dir() . '/tabularr-no-such-mounts-file'))),
            $this->stagedOutputNotifier ?? self::createStub(\App\Tasks\Staging\StagedOutputNotifier::class),
        );
    }

    /** A transfer the tests here never call, since the class is final. */
    private static function taskPresetTransfer(): TaskPresetTransfer
    {
        $logger = self::createStub(LoggerInterface::class);

        return new TaskPresetTransfer(
            self::createStub(TaskPresetRepository::class),
            self::createStub(TaskRegistry::class),
            new TaskPresetOptionsValidator(),
            new LaunchOptionSanitizer($logger),
            new TrackRecipeV2Parser(new TrackLanguageNormalizer(new LanguageUtils()), new TrackCustomRuleParser()),
            new \App\Tasks\Execution\TaskOptionReferences(self::createStub(TaskRegistry::class)),
            \Tests\Support\References\ReferenceDirectories::holding([]),
            new ResultHandler($logger),
            $logger,
        );
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $route
     */
    private function post(array $body = [], array $route = []): Request
    {
        return new Request('POST', '/ui/tasks', [], [], $body, $route);
    }

    /** @param array<string, mixed> $query */
    private function get(array $query = []): Request
    {
        return new Request('GET', '/ui/tasks', $query, [], [], []);
    }

    /** @return array<string, mixed> */
    private function body(Response $response): array
    {
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);
        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    // bulkSetStatus

    public function testBulkSetStatusRejectsAnEmptyIdList(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        // Non-positive ids are filtered out, leaving nothing to 400.
        $this->taskJobRepository->expects(self::never())->method('bulkSetStatus');

        $response = $this->controller()->bulkSetStatus($this->post(['job_ids' => ['0', '-3'], 'set_status' => 'completed']));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('No runs selected.', $this->body($response)['error']);
    }

    public function testBulkSetStatusUpdatesAndFansOutOverMercure(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        // The 0 is dropped; the surviving ids reach the repo, lowercased status.
        $this->taskJobRepository->expects(self::once())->method('bulkSetStatus')
            ->with([1, 2], 'completed')
            ->willReturn(Result::successWithArray(['changed' => 2, 'finished' => 0, 'live' => 0]));
        // The fan-out is load-bearing: other open dashboards must be told.
        $this->mercurePublisher->expects(self::once())->method('publishJobsMutated')->willReturn(Result::success());
        // A run ended by hand can have left an output partly in place, which waits from now on.
        $this->stagedOutputNotifier = $this->createMock(\App\Tasks\Staging\StagedOutputNotifier::class);
        $this->stagedOutputNotifier->expects(self::once())->method('runsEnded')->with([1, 2]);

        $response = $this->controller()->bulkSetStatus($this->post([
            'job_ids' => ['1', '2', '0'], 'set_status' => 'Completed',
        ]));

        self::assertSame(200, $response->getStatusCode());
        $body = $this->body($response);
        self::assertTrue($body['ok']);
        self::assertIsArray($body['data']);
        self::assertSame(['changed' => 2, 'finished' => 0, 'live' => 0], $body['data']);
    }

    public function testBulkSetStatusThatChangesNothingDoesNotFanOut(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->taskJobRepository->method('bulkSetStatus')
            ->willReturn(Result::successWithArray(['changed' => 0, 'finished' => 1, 'live' => 1]));
        // Every run was finished or live, so no dashboard has a row to refresh.
        $this->mercurePublisher->expects(self::never())->method('publishJobsMutated');

        $response = $this->controller()->bulkSetStatus($this->post(['job_ids' => ['1', '2'], 'set_status' => 'failed']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['changed' => 0, 'finished' => 1, 'live' => 1], $this->body($response)['data']);
    }

    public function testBulkSetStatusDoesNotFanOutOnRepoFailure(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->taskJobRepository->method('bulkSetStatus')->willReturn(Result::databaseFailure('boom'));
        // A failed write must NOT announce a phantom change to other dashboards.
        $this->mercurePublisher->expects(self::never())->method('publishJobsMutated');

        $response = $this->controller()->bulkSetStatus($this->post(['job_ids' => ['1'], 'set_status' => 'completed']));

        self::assertSame(400, $response->getStatusCode());
    }

    // bulkDelete

    public function testBulkDeleteRejectsAnEmptyIdList(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->taskJobRepository->expects(self::never())->method('bulkDelete');

        $response = $this->controller()->bulkDelete($this->post(['ids' => []]));

        self::assertSame(400, $response->getStatusCode());
    }

    public function testBulkDeleteRemovesAndFansOut(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        // The `ids` fallback key is honored when `job_ids` is absent.
        $this->taskJobRepository->expects(self::once())->method('bulkDelete')
            ->with([5, 6])
            ->willReturn(Result::successWithArray(['deleted' => 2, 'kept' => 0]));
        $this->mercurePublisher->expects(self::once())->method('publishJobsMutated')->willReturn(Result::success());

        $response = $this->controller()->bulkDelete($this->post(['ids' => ['5', '6']]));

        self::assertSame(200, $response->getStatusCode());
        $data = $this->body($response)['data'];
        self::assertIsArray($data);
        self::assertSame(2, $data['deleted']);
        self::assertSame(0, $data['kept']);
    }

    /** Jobs kept for their staged files are reported, and a delete that removed none says nothing to other dashboards. */
    public function testBulkDeleteReportsTheJobsItKept(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->taskJobRepository->method('bulkDelete')->willReturn(Result::successWithArray(['deleted' => 0, 'kept' => 2]));
        $this->mercurePublisher->expects(self::never())->method('publishJobsMutated');

        $response = $this->controller()->bulkDelete($this->post(['job_ids' => ['5', '6']]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['deleted' => 0, 'kept' => 2], $this->body($response)['data']);
    }

    // bulkReview

    public function testBulkReviewRefusesARequestThatDoesNotSayWhichWay(): void
    {
        $this->taskJobRepository->expects(self::never())->method('setReviewed');

        $response = $this->controller()->bulkReview($this->post(['job_ids' => ['1']]));

        self::assertSame(400, $response->getStatusCode());
    }

    public function testBulkReviewRejectsAnEmptyIdList(): void
    {
        $this->taskJobRepository->expects(self::never())->method('setReviewed');

        $response = $this->controller()->bulkReview($this->post(['job_ids' => ['0'], 'reviewed' => '1']));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('No runs selected.', $this->body($response)['error']);
    }

    public function testBulkReviewMarksTheNamedRunsAndFansOut(): void
    {
        $this->taskJobRepository->expects(self::once())->method('setReviewed')
            ->with([4, 7, 9], true, ReviewSource::Manual)
            ->willReturn(Result::successWithInt(2));
        $this->mercurePublisher->expects(self::once())->method('publishJobsMutated')
            ->with(self::callback(static fn(TaskJobsMutatedEvent $event): bool => $event->toArray()['action'] === 'reviewed'
                && $event->toArray()['reviewed'] === true
                && $event->toArray()['job_count'] === 2))
            ->willReturn(Result::success());

        $response = $this->controller()->bulkReview($this->post(['job_ids' => ['4', '7', '9'], 'reviewed' => '1']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['changed' => 2, 'requested' => 3], $this->body($response)['data']);
    }

    public function testBulkReviewClearsTheMark(): void
    {
        $this->taskJobRepository->expects(self::once())->method('setReviewed')
            ->with([4], false, ReviewSource::Manual)
            ->willReturn(Result::successWithInt(1));

        $response = $this->controller()->bulkReview($this->post(['job_ids' => [4], 'reviewed' => '0']));

        self::assertSame(200, $response->getStatusCode());
    }

    /** A request that changed nothing tells no other page. */
    public function testBulkReviewThatChangesNothingDoesNotFanOut(): void
    {
        $this->taskJobRepository->method('setReviewed')->willReturn(Result::successWithInt(0));
        $this->mercurePublisher->expects(self::never())->method('publishJobsMutated');

        $response = $this->controller()->bulkReview($this->post(['job_ids' => ['3'], 'reviewed' => '1']));

        self::assertSame(['changed' => 0, 'requested' => 1], $this->body($response)['data']);
    }

    /** `scope=matching` resolves the runs from the same filter fields the list reads. */
    public function testBulkReviewWithMatchingScopeResolvesTheFilter(): void
    {
        $this->taskRegistry->method('all')->willReturn([]);
        $this->taskJobRepository->expects(self::once())->method('historyJobIds')
            ->with(self::callback(static fn(TaskHistoryFilter $filter): bool => $filter->normalizedStatus() === 'errors'
                && $filter->search === 'remux'
                && $filter->historySince === null
                && $filter->kind === TaskDashboardKind::User
                && $filter->hidesReviewed()))
            ->willReturn(Result::successWithArray([11, 12]));
        $this->taskJobRepository->expects(self::once())->method('setReviewed')
            ->with([11, 12], true, ReviewSource::Manual)
            ->willReturn(Result::successWithInt(2));

        $response = $this->controller()->bulkReview($this->post([
            'scope' => 'matching', 'reviewed' => '1', 'status' => 'errors', 'search' => ' remux ', 'date_range' => 'all', 'kind' => 'user',
            'job_ids' => [99],
        ]));

        self::assertSame(['changed' => 2, 'requested' => 2], $this->body($response)['data']);
    }

    /** `scope=matching` reaches every bulk action, which acts on the runs the filter resolves rather than any posted ids. */
    public function testBulkSetStatusWithMatchingScopeResolvesTheFilter(): void
    {
        $this->taskRegistry->method('all')->willReturn([]);
        $this->taskJobRepository->expects(self::once())->method('historyJobIds')
            ->with(self::callback(static fn(TaskHistoryFilter $filter): bool => $filter->normalizedStatus() === 'active'
                && $filter->triggerSource === 'schedule'))
            ->willReturn(Result::successWithArray([21, 22, 23]));
        $this->taskJobRepository->expects(self::once())->method('bulkSetStatus')
            ->with([21, 22, 23], 'failed')
            ->willReturn(Result::successWithArray(['changed' => 1, 'finished' => 1, 'live' => 1]));
        // The event counts the changed runs and names none of the resolved ids.
        $this->mercurePublisher->expects(self::once())->method('publishJobsMutated')
            ->with(self::callback(static fn(TaskJobsMutatedEvent $event): bool => $event->toArray()['job_count'] === 1
                && !array_key_exists('job_ids', $event->toArray())))
            ->willReturn(Result::success());

        $response = $this->controller()->bulkSetStatus($this->post([
            'scope' => 'matching', 'set_status' => 'failed', 'status' => 'active', 'trigger_source' => 'schedule', 'job_ids' => [99],
        ]));

        self::assertSame(['changed' => 1, 'finished' => 1, 'live' => 1], $this->body($response)['data']);
    }

    /**
     * A matching delete hands the resolved runs to the repository, which keeps the active and
     * staged ones, and the reply carries those counts back.
     */
    public function testBulkDeleteWithMatchingScopeResolvesTheFilterAndReportsTheKeptRuns(): void
    {
        $this->taskRegistry->method('all')->willReturn([]);
        $this->taskJobRepository->expects(self::once())->method('historyJobIds')
            ->with(self::callback(static fn(TaskHistoryFilter $filter): bool => $filter->normalizedStatus() === ''
                && $filter->search === 'remux'))
            ->willReturn(Result::successWithArray([31, 32, 33, 34]));
        $this->taskJobRepository->expects(self::once())->method('bulkDelete')
            ->with([31, 32, 33, 34])
            ->willReturn(Result::successWithArray(['deleted' => 2, 'kept' => 1, 'active' => 1]));

        $response = $this->controller()->bulkDelete($this->post(['scope' => 'matching', 'status' => 'all', 'search' => 'remux']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['deleted' => 2, 'kept' => 1, 'active' => 1], $this->body($response)['data']);
    }

    /** A filter that matches nothing is not a refusal, and the repository reports zero. */
    public function testAMatchingScopeWithNoRunsChangesNothing(): void
    {
        $this->taskRegistry->method('all')->willReturn([]);
        $this->taskJobRepository->method('historyJobIds')->willReturn(Result::successWithArray([]));
        $this->taskJobRepository->expects(self::once())->method('bulkDelete')->with([])
            ->willReturn(Result::successWithArray(['deleted' => 0, 'kept' => 0, 'active' => 0]));
        $this->mercurePublisher->expects(self::never())->method('publishJobsMutated');

        $response = $this->controller()->bulkDelete($this->post(['scope' => 'matching', 'status' => 'failed']));

        self::assertSame(200, $response->getStatusCode());
    }

    /**
     * When the matching runs cannot be read, every bulk action answers 500 and touches nothing.
     *
     * @param non-empty-string $repositoryMethod
     * @param array<string, string> $body
     */
    #[DataProvider('bulkActions')]
    public function testAMatchingScopeThatCannotBeResolvedIsAServerFailure(string $action, string $repositoryMethod, array $body): void
    {
        $this->taskRegistry->method('all')->willReturn([]);
        $this->taskJobRepository->method('historyJobIds')->willReturn(Result::databaseFailure('the jobs table is locked'));
        $this->taskJobRepository->expects(self::never())->method($repositoryMethod);
        $this->mercurePublisher->expects(self::never())->method('publishJobsMutated');

        $response = $this->controller()->{$action}($this->post(['scope' => 'matching', ...$body]));

        self::assertInstanceOf(Response::class, $response);
        self::assertSame(500, $response->getStatusCode());
        self::assertSame(ReaderMessage::DATABASE_ERROR, $this->body($response)['error']);
    }

    /** @return array<string, array{string, non-empty-string, array<string, string>}> */
    public static function bulkActions(): array
    {
        return [
            'status'  => ['bulkSetStatus', 'bulkSetStatus', ['set_status' => 'failed']],
            'delete'  => ['bulkDelete', 'bulkDelete', []],
            'review'  => ['bulkReview', 'setReviewed', ['reviewed' => '1']],
        ];
    }

    public function testBulkReviewReportsARepositoryFailure(): void
    {
        $this->taskJobRepository->method('setReviewed')->willReturn(Result::databaseFailure('locked'));
        $this->mercurePublisher->expects(self::never())->method('publishJobsMutated');

        $response = $this->controller()->bulkReview($this->post(['job_ids' => ['1'], 'reviewed' => '1']));

        self::assertSame(500, $response->getStatusCode());
    }

    // getOne

    public function testGetOneRejectsAnInvalidId(): void
    {
        $this->taskJobRepository->expects(self::never())->method('getById');

        $response = $this->controller()->getOne($this->post([], ['id' => '0']));

        self::assertSame(400, $response->getStatusCode());
    }

    public function testGetOneReturns404WhenTheJobIsMissing(): void
    {
        $this->taskJobRepository->method('getById')->willReturn(Result::databaseFailure('not found'));

        $response = $this->controller()->getOne($this->post([], ['id' => '9']));

        self::assertSame(404, $response->getStatusCode());
    }

    public function testGetOneReturnsTheJob(): void
    {
        $this->taskJobRepository->method('getById')->willReturn(Result::successWithArray(['id' => 9, 'status' => 'completed']));

        $response = $this->controller()->getOne($this->post([], ['id' => '9']));

        self::assertSame(200, $response->getStatusCode());
        $body = $this->body($response);
        self::assertIsArray($body['data']);
        self::assertIsArray($body['data']['job']);
        self::assertSame(9, $body['data']['job']['id']);
    }

    // listPresets. The task_key filter

    public function testListPresetsFiltersByTaskKey(): void
    {
        $this->taskRegistry->method('all')->willReturn([]);
        $this->libraryRepository->method('listLibraries')->willReturn(Result::successWithArray([]));
        $this->taskPresetRepository->method('listAll')->willReturn(Result::successWithArray([
            $this->preset(1, TaskKeys::of(EditTracks::class)),
            $this->preset(2, 'convert'),
            $this->preset(3, TaskKeys::of(EditTracks::class)),
        ]));

        $response = $this->controller()->listPresets($this->get(['task_key' => TaskKeys::of(EditTracks::class)]));

        self::assertSame(200, $response->getStatusCode());
        $body = $this->body($response);
        self::assertIsArray($body['data']);
        $presets = $body['data']['presets'];
        self::assertIsArray($presets);
        // Only the two edit-tracks presets survive the filter.
        self::assertCount(2, $presets);
    }

    public function testListPresetsSurfacesARepoFailureAs500(): void
    {
        $this->taskPresetRepository->method('listAll')->willReturn(Result::databaseFailure('down'));
        $this->libraryRepository->method('listLibraries')->willReturn(Result::successWithArray([]));

        $response = $this->controller()->listPresets($this->get());

        self::assertSame(500, $response->getStatusCode());
    }

    // createPreset

    #[DataProvider('presetWriteActions')]
    public function testPresetWritesKeepMasterOptionsFractionsAndListOrder(string $action): void
    {
        $definition = self::createStub(TaskDefinition::class);
        $definition->method('getLabel')->willReturn('Example');
        $definition->method('getOptionsSchema')->willReturn([
            ['key' => 'ratio', 'type' => 'number', 'step' => 0.1],
            ['key' => 'languages', 'type' => 'ordered-list'],
        ]);
        $definition->method('getMasterOptionsSchema')->willReturn(MasterOptions::schemaFor([]));
        $this->taskRegistry->method('get')->willReturn($definition);
        $expected = ['dry_run' => true, 'delay_seconds' => 2, 'ratio' => 1.5, 'languages' => ['ja', 'en']];
        $options = ['dry_run' => 'true', 'delay_seconds' => '2', 'ratio' => '1.5', 'languages' => ['ja', 'en'], 'unknown' => 'drop'];
        if ($action === 'createPreset') {
            $this->taskPresetRepository->expects(self::once())->method('createPreset')
                ->with('Example', 'example', '', $expected)->willReturn(Result::successWithInt(7));
        } else {
            $this->taskPresetRepository->method('getById')->willReturn(Result::successWithObject($this->preset(7, 'example')));
            $this->taskPresetRepository->expects(self::once())->method('updatePreset')
                ->with(7, ['preset_name' => 'Example', 'task_key' => 'example', 'description' => '', 'options' => $expected])
                ->willReturn(Result::success());
        }
        $request = $this->post([
            'preset_id' => 7, 'task_key' => 'example', 'preset_name' => 'Example', 'options' => $options,
        ]);
        $controller = $this->controller();
        $response = $action === 'createPreset' ? $controller->createPreset($request) : $controller->savePreset($request);
        self::assertSame(200, $response->getStatusCode());
    }

    /** @return array<string, array{string}> */
    public static function presetWriteActions(): array
    {
        return ['create' => ['createPreset'], 'save' => ['savePreset']];
    }

    /** @return iterable<string, array{string, list<string>, bool}> */
    public static function unnamedPresetWrites(): iterable
    {
        foreach (['createPreset', 'savePreset'] as $action) {
            yield $action . ' missing' => [$action, [], false];
            yield $action . ' multiple' => [$action, ['en', 'fr'], false];
            yield $action . ' single' => [$action, ['en'], true];
        }
    }

    /** @param list<string> $languages */
    #[DataProvider('unnamedPresetWrites')]
    public function testPresetWritesEnforceSingleUnnamedLanguage(string $action, array $languages, bool $allowed): void
    {
        $key = TaskKeys::of(EmbedSubtitles::class);
        $definition = (new TaskRegistry())->get($key);
        self::assertNotNull($definition);
        $this->taskRegistry->method('get')->willReturn($definition);
        $options = ['unnamed_subtitles' => 'set', 'unnamed_subtitle_language' => $languages];
        $this->taskPresetRepository->method('getById')->willReturn(Result::successWithObject(
            new TaskPreset(7, 'Example', $key, '', [], '', '', null, null),
        ));
        $write = $action === 'createPreset' ? 'createPreset' : 'updatePreset';
        $this->taskPresetRepository->expects($allowed ? self::once() : self::never())->method($write)
            ->willReturn($action === 'createPreset' ? Result::successWithInt(7) : Result::success());
        $logger = self::createMock(LoggerInterface::class);
        if (!$allowed) {
            $logger->expects(self::once())->method('notice')->with(self::stringContains(NameMark::fromStars('*Set Language* requires exactly one *Language to Set*.')), self::anything());
        }
        $logger->expects(self::never())->method('warning');

        $request = $this->post([
            'preset_id' => 7, 'task_key' => $key, 'preset_name' => 'Example', 'options' => $options,
        ]);
        $controller = $this->controller(logger: $logger);
        $response = $action === 'createPreset' ? $controller->createPreset($request) : $controller->savePreset($request);
        self::assertSame($allowed ? 200 : 400, $response->getStatusCode());
        self::assertSame($allowed, $this->body($response)['ok']);
        if (!$allowed) {
            self::assertSame(NameMark::fromStars('*Set Language* requires exactly one *Language to Set*.'), $this->body($response)['error']);
        }
    }

    /**
     * The preset dialog posts its name and description as they stand, so an emptied description
     * is stored empty and an emptied name is refused, while the options bar, which posts neither,
     * keeps both.
     */
    public function testAnEmptiedPresetNameOrDescriptionIsNotReadAsUnchanged(): void
    {
        $definition = self::createStub(TaskDefinition::class);
        $definition->method('getOptionsSchema')->willReturn([]);
        $this->taskRegistry->method('get')->willReturn($definition);
        $this->taskPresetRepository->method('getById')->willReturn(Result::successWithObject(
            new TaskPreset(7, 'Example', 'example', 'Old words', [], '', '', null, null),
        ));
        $stored = [];
        $this->taskPresetRepository->method('updatePreset')->willReturnCallback(
            static function (int $id, array $fields) use (&$stored): Result {
                $stored[] = [$fields['preset_name'], $fields['description']];

                return Result::success();
            },
        );
        $controller = $this->controller();

        $cleared = $controller->savePreset($this->post(['preset_id' => 7, 'task_key' => 'example', 'preset_name' => 'Example', 'description' => '']));
        $unnamed = $controller->savePreset($this->post(['preset_id' => 7, 'task_key' => 'example', 'preset_name' => '', 'description' => 'New']));
        $untouched = $controller->savePreset($this->post(['preset_id' => 7, 'options' => ['x' => 1]]));

        self::assertSame([200, 400, 200], [$cleared->getStatusCode(), $unnamed->getStatusCode(), $untouched->getStatusCode()]);
        self::assertSame('A preset needs a name.', $this->body($unnamed)['error']);
        self::assertSame([['Example', ''], ['Example', 'Old words']], $stored);
    }

    public function testCreatePresetRejectsAnUnknownTaskKey(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->taskRegistry->method('get')->willReturn(null);
        $this->taskPresetRepository->expects(self::never())->method('createPreset');

        $response = $this->controller()->createPreset($this->post(['task_key' => 'nope']));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('This task no longer exists.', $this->body($response)['error']);
    }

    public function testCreatePresetPersistsForAKnownTask(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $definition = self::createStub(TaskDefinition::class);
        $definition->method('getLabel')->willReturn('Library Scan');
        $definition->method('getDescription')->willReturn('scan');
        $definition->method('getDefaultOptions')->willReturn(['deep' => true]);
        $definition->method('getOptionsSchema')->willReturn([]);
        $this->taskRegistry->method('get')->willReturn($definition);
        $this->taskPresetRepository->expects(self::once())->method('createPreset')->willReturn(Result::successWithInt(15));

        $response = $this->controller()->createPreset($this->post(['task_key' => 'library-scan', 'preset_name' => 'Nightly']));

        self::assertSame(200, $response->getStatusCode());
        $data = $this->body($response)['data'];
        self::assertIsArray($data);
        self::assertSame(15, $data['preset_id']);
    }

    public function testRenameKeepsTheStoredIdTaskAndOptions(): void
    {
        $preset = new TaskPreset(7, 'Old', 'scan', 'Keep', ['deep' => true], '', '', null, null);
        $this->taskPresetRepository->expects(self::once())->method('getById')->with(7)->willReturn(Result::successWithObject($preset));
        $this->taskPresetRepository->expects(self::once())->method('updatePreset')->with(7, [
            'preset_name' => 'New', 'task_key' => 'scan', 'description' => 'Keep', 'options' => ['deep' => true],
        ])->willReturn(Result::success());
        $response = $this->controller()->renamePreset($this->post([
            'preset_id' => '7', 'preset_name' => ' New ', 'task_key' => 'another', 'options' => ['deep' => false],
        ]));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['preset_id' => 7], $this->body($response)['data']);
    }

    public function testRenameReportsATakenNameAsAValidationFailure(): void
    {
        $preset = new TaskPreset(7, 'Old', 'scan', '', [], '', '', null, null);
        $this->taskPresetRepository->method('getById')->willReturn(Result::successWithObject($preset));
        $message = 'A preset named "Taken" already exists for Edit Tracks.';
        $this->taskPresetRepository->method('updatePreset')->willReturn(Result::invalidArgumentFailure($message));
        $response = $this->controller()->renamePreset($this->post(['preset_id' => '7', 'preset_name' => 'Taken']));
        self::assertSame(400, $response->getStatusCode());
        self::assertSame($message, $this->body($response)['error']);
    }

    public function testDuplicateCopiesTheTaskAndOptionsUnderAFreeName(): void
    {
        $preset = new TaskPreset(7, 'Nightly', 'scan', 'Keep', ['deep' => true], '', '', null, null);
        $this->taskPresetRepository->method('getById')->willReturn(Result::successWithObject($preset));
        $this->taskPresetRepository->expects(self::once())->method('copyName')->with('Nightly')->willReturn(Result::successWithString('Nightly (Copy 2)'));
        $this->taskPresetRepository->expects(self::once())->method('createPreset')
            ->with('Nightly (Copy 2)', 'scan', 'Keep', ['deep' => true])
            ->willReturn(Result::successWithInt(12));

        $response = $this->controller()->duplicatePreset($this->post(['preset_id' => '7']));

        self::assertSame(201, $response->getStatusCode());
        self::assertSame(['preset_id' => 12, 'preset_name' => 'Nightly (Copy 2)'], $this->body($response)['data']);
    }

    public function testDuplicateLeavesAnEditTracksPresetToItsRecipeBuilder(): void
    {
        $editTracks = TaskKeys::of(EditTracks::class);
        $this->taskRegistry->method('keyFor')->willReturn($editTracks);
        $this->taskPresetRepository->method('getById')->willReturn(Result::successWithObject(new TaskPreset(7, 'Tracks', $editTracks, '', [], '', '', null, null)));
        $this->taskPresetRepository->expects(self::never())->method('createPreset');

        $response = $this->controller()->duplicatePreset($this->post(['preset_id' => '7']));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(NameMark::fromStars('An *Edit Tracks* preset is duplicated from its recipe builder.'), $this->body($response)['error']);
    }

    public function testDuplicateReportsAnUnknownPreset(): void
    {
        $this->taskPresetRepository->method('getById')->willReturn(Result::fileNotFoundFailure('missing'));
        $this->taskPresetRepository->expects(self::never())->method('createPreset');

        self::assertSame(404, $this->controller()->duplicatePreset($this->post(['preset_id' => '7']))->getStatusCode());
        self::assertSame(404, $this->controller()->duplicatePreset($this->post([]))->getStatusCode());
    }

    public function testRenameRequiresAnIdAndName(): void
    {
        $this->taskPresetRepository->expects(self::never())->method('updatePreset');
        self::assertSame(400, $this->controller()->renamePreset($this->post(['preset_name' => 'New']))->getStatusCode());
        self::assertSame(400, $this->controller()->renamePreset($this->post(['preset_id' => 7]))->getStatusCode());
    }

    // deletePreset. No-op is a failure, not a silent success

    public function testDeletePresetRequiresAPositiveId(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->taskPresetRepository->expects(self::never())->method('deletePreset');

        $response = $this->controller()->deletePreset($this->post(['preset_id' => '0']));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('preset_id is required', $this->body($response)['error']);
    }

    public function testDeletePresetTreatsANoOpAsAFailure(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        // A delete that matched nothing is a no-op to surfaced as an error (400), not a silent 200.
        $this->taskPresetRepository->method('deletePreset')->willReturn(Result::noOp('already gone'));

        $response = $this->controller()->deletePreset($this->post(['preset_id' => '7']));

        self::assertSame(400, $response->getStatusCode());
    }

    public function testARefusedDeleteLogsAtNotice(): void
    {
        // The dialog shows the refusal, and a warning line would add an Events row.
        $this->taskPresetRepository->method('deletePreset')->willReturn(Result::invalidArgumentFailure('"Nightly" is used by the trigger "Sonarr".'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('notice');
        $logger->expects(self::never())->method('warning');

        $response = $this->controller(logger: $logger)->deletePreset($this->post(['preset_id' => '7']));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('"Nightly" is used by the trigger "Sonarr".', $this->body($response)['error']);
    }

    public function testARefusedSaveOfABuiltInPresetLogsAtNotice(): void
    {
        // The repository refuses at notice, and a warning line here would add an Events row.
        $this->taskPresetRepository->method('getById')->willReturn(Result::successWithObject($this->preset(7, 'scan')));
        $this->taskRegistry->method('get')->willReturn(self::createStub(TaskDefinition::class));
        $this->taskPresetRepository->method('updatePreset')
            ->willReturn(Result::invalidArgumentFailure(TaskPresetRepository::BUILT_IN_REFUSAL));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('notice');
        $logger->expects(self::never())->method('warning');

        $response = $this->controller(logger: $logger)->savePreset($this->post(['preset_id' => '7']));

        self::assertSame([400, TaskPresetRepository::BUILT_IN_REFUSAL], [$response->getStatusCode(), $this->body($response)['error']]);
    }

    public function testARefusedCreateLogsAtNotice(): void
    {
        $definition = self::createStub(TaskDefinition::class);
        $definition->method('getOptionsSchema')->willReturn([]);
        $this->taskRegistry->method('get')->willReturn($definition);
        $message = 'A preset named "Standard Fix" already exists for Fix Subtitle Files.';
        $this->taskPresetRepository->method('createPreset')->willReturn(Result::invalidArgumentFailure($message));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('notice');
        $logger->expects(self::never())->method('warning');

        $response = $this->controller(logger: $logger)->createPreset($this->post(['task_key' => 'scan', 'preset_name' => 'Standard Fix']));

        self::assertSame([400, $message], [$response->getStatusCode(), $this->body($response)['error']]);
    }

    public function testDeletePresetSucceeds(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->taskPresetRepository->method('deletePreset')->willReturn(Result::successWithInt(1));

        $response = $this->controller()->deletePreset($this->post(['preset_id' => '7']));

        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($this->body($response)['ok']);
    }

    /** The dashboard carries its initial filter and CSRF token in the rendered page. */
    public function testDashboardRendersTheStatusFilterInThePage(): void
    {
        $this->csrf->method('ensureSessionToken')->willReturn('dashboard-token');
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $response = $this->controller($renderer)->dashboard($this->get(['status' => ' FAILED ']));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('<h1>Task Dashboard</h1>', $response->getBody());
        self::assertStringContainsString('hx-get="/partials/task-dashboard?status=failed&amp;date_range=all&amp;kind=all"', $response->getBody());
        self::assertStringContainsString('window.mediaUiBootstrap.csrfToken = "dashboard-token"', $response->getBody());
    }

    /** A link may name a range and a kind, and a value that is neither is a plain visit. */
    public function testDashboardOpensOnTheRangeAndKindALinkNames(): void
    {
        $this->csrf->method('ensureSessionToken')->willReturn('dashboard-token');
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        foreach ([
            '?date_range=all&amp;kind=all' => ['date_range' => 'all', 'kind' => 'all'],
            '?date_range=all&amp;kind=system' => ['kind' => ' System '],
            '' => ['date_range' => 'decade', 'kind' => 'other'],
        ] as $expected => $query) {
            $html = $this->controller($renderer)->dashboard($this->get($query))->getBody();
            self::assertStringContainsString('hx-get="/partials/task-dashboard' . $expected . '"', $html);
        }
    }

    /** A link to a run lists every run behind its monitor, and a job that is no run is a plain visit. */
    public function testDashboardListsEveryRunBehindALinkedOne(): void
    {
        $this->csrf->method('ensureSessionToken')->willReturn('dashboard-token');
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $body = fn(string $job): string => $this->controller($renderer)->dashboard($this->get(['job' => $job]))->getBody();

        self::assertStringContainsString('hx-get="/partials/task-dashboard?date_range=all&amp;kind=all"', $body('41'));
        foreach (['', '0', '-3', 'abc'] as $notARun) {
            self::assertStringContainsString('hx-get="/partials/task-dashboard"', $body($notARun));
        }
    }

    /** @param array<string, mixed> $query */
    #[DataProvider('listRequests')]
    public function testListReturnsJobsAndOptionalMetadata(array $query, bool $metadata): void
    {
        $this->taskJobRepository->expects(self::once())->method('listJobs')
            ->with($metadata ? 'failed' : null, $metadata ? 1 : 50, $metadata ? 'manual' : null)
            ->willReturn(Result::successWithArray([['id' => 19]]));
        $this->taskPresetRepository->method('listAll')->willReturn(Result::successWithArray([['id' => 4]]));
        $this->taskJobRepository->method('summarizeByStatus')->willReturn(Result::successWithArray(['failed' => 3]));
        $this->libraryRepository->method('listLibraries')->willReturn(Result::successWithArray([['id' => 2]]));
        $definition = self::createStub(TaskDefinition::class);
        $definition->method('toArray')->willReturn(['id' => 'scan']);
        $this->taskRegistry->method('all')->willReturn([$definition]);

        $response = $this->controller()->list($this->get($query));

        self::assertSame([200, ['ok' => true, 'data' => [
            'jobs' => [['id' => 19]], 'status_summary' => $metadata ? ['failed' => 3] : [],
            'presets' => $metadata ? [['id' => 4]] : [], 'definitions' => [['id' => 'scan']],
            'libraries' => $metadata ? [['id' => 2]] : [],
        ]]], [$response->getStatusCode(), json_decode($response->getBody(), true)]);
    }

    /** @return array<string, array{array<string, mixed>, bool}> */
    public static function listRequests(): array
    {
        return [
            'metadata' => [['status' => ' failed ', 'trigger_source' => ' manual ', 'limit' => 0], true],
            'jobs only' => [['include_meta' => 'false'], false],
        ];
    }

    /** Failed metadata reads leave the job list available. */
    public function testListKeepsJobsWhenMetadataQueriesFail(): void
    {
        $this->taskJobRepository->method('listJobs')->willReturn(Result::successWithArray([['id' => 19]]));
        $this->taskJobRepository->method('summarizeByStatus')->willReturn(Result::databaseFailure('summary unavailable'));
        $this->taskPresetRepository->method('listAll')->willReturn(Result::databaseFailure('presets unavailable'));
        $this->libraryRepository->method('listLibraries')->willReturn(Result::databaseFailure('libraries unavailable'));
        $response = $this->controller()->list($this->get());

        self::assertSame([200, ['ok' => true, 'data' => [
            'jobs' => [['id' => 19]], 'status_summary' => [], 'presets' => [], 'definitions' => [], 'libraries' => [],
        ]]], [$response->getStatusCode(), json_decode($response->getBody(), true)]);
    }

    /** A failed job read returns its reason with an error status. */
    public function testListReportsTheJobQueryFailure(): void
    {
        $this->taskJobRepository->method('listJobs')->willReturn(Result::databaseFailure('jobs unavailable'));
        $response = $this->controller()->list($this->get(['include_meta' => 'false']));

        self::assertSame(
            [500, ['ok' => false, 'error' => ReaderMessage::DATABASE_ERROR]],
            [$response->getStatusCode(), json_decode($response->getBody(), true)],
        );
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('saveRefusals')]
    public function testSavePresetRefusesInvalidRequests(array $body, string $stage, int $status, string $error): void
    {
        $this->taskPresetRepository->method('getById')->willReturn($stage === 'lookup'
            ? Result::databaseFailure('preset unavailable') : Result::successWithObject($this->preset(7, 'scan')));
        $this->taskRegistry->method('get')->willReturn($stage === 'unknown task' ? null : self::createStub(TaskDefinition::class));
        $this->taskPresetRepository->expects($stage === 'write' ? self::once() : self::never())
            ->method('updatePreset')->willReturn(Result::databaseFailure('write unavailable'));
        $response = $this->controller()->savePreset($this->post($body));

        self::assertSame(
            [$status, ['ok' => false, 'error' => $error]],
            [$response->getStatusCode(), json_decode($response->getBody(), true)],
        );
    }

    /** @return array<string, array{array<string, mixed>, string, int, string}> */
    public static function saveRefusals(): array
    {
        return [
            'missing id' => [[], '', 400, 'preset_id is required'],
            'invalid id' => [['preset_id' => -1], '', 400, 'preset_id is required'],
            'missing preset' => [['preset_id' => 7], 'lookup', 404, ReaderMessage::DATABASE_ERROR],
            'empty name' => [['preset_id' => 7, 'preset_name' => ' '], '', 400, 'A preset needs a name.'],
            'empty task' => [['preset_id' => 7, 'task_key' => ' '], '', 400, 'A preset cannot move to another task.'],
            'another task' => [['preset_id' => 7, 'task_key' => 'convert', 'options' => ['deep' => true]], '', 400, 'A preset cannot move to another task.'],
            'unknown task' => [['preset_id' => 7, 'options' => ['deep' => true]], 'unknown task', 400, 'The preset\'s task is unavailable.'],
            'write failure' => [['preset_id' => 7], 'write', 500, ReaderMessage::DATABASE_ERROR],
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $expected
     */
    #[DataProvider('savedOptions')]
    public function testSavePresetPersistsTheSubmittedOptions(array $body, array $expected): void
    {
        $preset = $this->preset(7, 'scan', ['existing' => true]);
        $this->taskPresetRepository->method('getById')->willReturn(Result::successWithObject($preset));
        $definition = self::createStub(TaskDefinition::class);
        $definition->method('getOptionsSchema')->willReturn(self::optionsSchema());
        $this->taskRegistry->method('get')->willReturn($definition);
        $this->taskPresetRepository->expects(self::once())->method('updatePreset')->with(7, [
            'preset_name' => 'P7', 'task_key' => 'scan', 'description' => '', 'options' => $expected,
        ])->willReturn(Result::success());
        $response = $this->controller()->savePreset($this->post(['preset_id' => 7] + $body));

        self::assertSame([200, ['ok' => true]], [$response->getStatusCode(), json_decode($response->getBody(), true)]);
    }

    /** @return array<string, array{array<string, mixed>, array<string, mixed>}> */
    public static function savedOptions(): array
    {
        return [
            'array payload' => [['options_json' => ['deep' => true]], ['deep' => true]],
            'JSON payload' => [['options_json' => '{"deep":false}'], ['deep' => false]],
            'JSON payload is sanitized' => [['options_json' => '{"deep":"1","count":"3","stray":"x"}'], ['deep' => true, 'count' => 3]],
            'invalid JSON keeps options' => [['options_json' => '{'], ['existing' => true]],
            'scalar JSON keeps options' => [['options_json' => 'false'], ['existing' => true]],
            'form options' => [['options' => ['deep' => 'on', 'count' => '12', 'ratio' => '1.5', 'tags' => ' a, ,b ', 'name' => ' title ']],
                ['deep' => true, 'count' => 12, 'ratio' => 1.5, 'tags' => ['a', 'b'], 'name' => ' title ']],
            'config options' => [['config' => ['tags' => ['one', '', 'two']]],
                ['tags' => ['one', 'two']]],
            'empty form keeps options' => [['options' => []], ['existing' => true]],
        ];
    }

    /** @return list<mixed> */
    private static function optionsSchema(): array
    {
        return [null, ['key' => ''], ['key' => 'deep', 'type' => 'checkbox'], ['key' => 'count', 'type' => 'number'],
            ['key' => 'ratio', 'type' => 'number', 'step' => 0.1], ['key' => 'tags', 'type' => 'tag-input'], ['key' => 'name', 'type' => 'text']];
    }

    /** A generated preset name reaches persistence, and a failed write reaches the caller. */
    public function testCreatePresetReportsAWriteFailure(): void
    {
        $definition = self::createStub(TaskDefinition::class);
        $definition->method('getLabel')->willReturn('Scan');
        $this->taskRegistry->method('get')->willReturn($definition);
        $this->taskPresetRepository->expects(self::once())->method('createPreset')
            ->with(self::matchesRegularExpression('/^Preset - Scan - [0-9]{8}-[0-9]{6}$/'), 'scan', '', [])
            ->willReturn(Result::databaseFailure('write unavailable'));
        $response = $this->controller()->createPreset($this->post(['task_key' => 'scan']));

        self::assertSame(
            [400, ['ok' => false, 'error' => ReaderMessage::DATABASE_ERROR]],
            [$response->getStatusCode(), json_decode($response->getBody(), true)],
        );
    }

    /** @param array<string, mixed> $options */
    private function preset(int $id, string $taskKey, array $options = []): TaskPreset
    {
        return new TaskPreset(
            id: $id,
            presetName: 'P' . $id,
            taskKey: $taskKey,
            description: '',
            options: $options,
            createdAt: '',
            updatedAt: '',
            lastRunStatus: null,
            lastRunAt: null,
        );
    }
}
