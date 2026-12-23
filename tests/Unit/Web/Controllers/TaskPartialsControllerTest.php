<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\AppSettingsRepository;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Progress\StageSnapshot;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\History\BlockedFileCounts;
use App\Tasks\Execution\History\TaskFileHistoryRepository;
use App\Tasks\Execution\History\TaskMonitorTab;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultSnapshot;
use App\Tasks\Execution\Models\TaskResultWording;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\RunsDueNow;
use App\Tasks\Jobs\StartTimeWait;
use App\Tasks\Jobs\TaskHistoryFilter;
use App\Tasks\Jobs\TaskHistorySummary;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Logging\TaskLogRepository;
use App\Tasks\Logging\TaskLogStitcher;
use App\Tasks\User\Convert\ConvertToMkv;
use App\Tasks\User\Convert\ConvertToMp4;
use App\Tasks\User\Convert\EditTracks;
use App\Tasks\User\Manage\MoveFiles;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use App\Tasks\User\Rename\RenameFromMediaInfo;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Tasks\User\Subtitles\FixSubtitleFiles;
use App\Tasks\User\Subtitles\RemoveNonEnglishSubtitles;
use App\Web\Controllers\TaskPartialsController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Models\TaskFailureReasons;
use App\Web\Models\TaskMonitorMode;
use App\Web\Security\CsrfService;
use App\Web\Services\FileIconService;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

#[AllowMockObjectsWithoutExpectations]
final class TaskPartialsControllerTest extends TestCase
{
    use \Tests\Support\Config\BuildsWebSettings;

    use \Tests\Support\Tasks\CreatesHistoryFilterResolver;

    use \Tests\Support\AssertsResults;

    use \Tests\Support\Temp\CreatesTemporaryDirectories;

    private string $liveDirectory;
    private \App\Config\Config&Stub $settingsConfig;
    private TaskPartialsController $controller;
    private \App\Tasks\Results\TaskResultRepository&Stub $taskResults;
    private \App\Web\Services\TaskTargetNotices&Stub $targetNotices;
    private \App\Tasks\TrackEdit\TrackPropertyReverter&\PHPUnit\Framework\MockObject\Stub $trackReverter;

    /** @var MockObject&TaskJobRepository */
    private TaskJobRepository $taskJobRepository;
    /** @var MockObject&TaskFileHistoryRepository */
    private TaskFileHistoryRepository $taskFileHistoryRepository;
    /** @var Stub&TaskPresetRepository */
    private TaskPresetRepository $taskPresetRepository;
    /** @var Stub&TaskRegistry */
    private TaskRegistry $taskRegistry;
    /** @var Stub&ResultHandler */
    private ResultHandler $resultHandler;
    /** @var Stub&CsrfService */
    private CsrfService $csrfService;
    /** @var MockObject&ViewRenderer */
    private ViewRenderer $viewRenderer;

    /** @var \Closure(?\App\Web\Repositories\RunInfoRecordNames=): TaskPartialsController Builds the controller, with the names Run Info shows for a run's rows or without them. */
    private \Closure $buildController;
    /** @var MockObject&LoggerInterface */
    private LoggerInterface $logger;
    /** @var MockObject&TaskLogRepository */
    private TaskLogRepository $taskLogRepository;
    private TaskLogStitcher $taskLogStitcher;
    /** @var Stub&FileIconService */
    private FileIconService $fileIconService;
    /** @var MockObject&AppSettingsRepository */
    private AppSettingsRepository $appSettingsRepository;

    protected function setUp(): void
    {
        $this->taskJobRepository = $this->createMock(TaskJobRepository::class);
        $this->taskJobRepository->method('retryIdsFor')->willReturn(Result::successWithArray([]));
        $this->taskJobRepository->method('ranAgainIdsFor')->willReturn(Result::successWithArray([]));
        // Run 5 is a dry run that Run for Real stopped, and run 61 carries it out.
        $this->taskJobRepository->method('realRunIdsOf')->willReturnCallback(
            static fn(int $id): Result => Result::successWithArray($id === 5 ? [61] : []),
        );
        $this->taskJobRepository->method('laterSuccessesFor')->willReturn(Result::successWithArray([]));
        $this->taskJobRepository->method('listJobsEndedSince')->willReturn(Result::successWithArray([]));
        $this->taskFileHistoryRepository = $this->createMock(TaskFileHistoryRepository::class);
        $this->taskPresetRepository = self::createStub(TaskPresetRepository::class);
        $this->taskRegistry = self::createStub(TaskRegistry::class);
        $this->resultHandler = self::createStub(ResultHandler::class);
        $this->csrfService = self::createStub(CsrfService::class);
        $this->viewRenderer = $this->createMock(ViewRenderer::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->taskLogRepository = $this->createMock(TaskLogRepository::class);
        $this->taskLogStitcher = new TaskLogStitcher($this->taskLogRepository, $this->resultHandler, new ByteFormatter());
        $this->fileIconService = self::createStub(FileIconService::class);
        $this->appSettingsRepository = $this->createMock(AppSettingsRepository::class);
        $this->liveDirectory = $this->createTemporaryDirectory('task-live');
        $this->taskJobRepository->method('presetSnapshotOptions')->willReturn(Result::successWithArray([]));
        $jobSettings = self::createStub(\App\Tasks\Execution\History\JobSettingsRepository::class);
        $jobSettings->method('forJob')->willReturn(Result::successWithArray([]));
        $extensionGroups = self::createStub(\App\Library\Extensions\ExtensionGroupService::class);

        $this->settingsConfig = self::createStub(\App\Config\Config::class);
        $this->trackReverter = self::createStub(\App\Tasks\TrackEdit\TrackPropertyReverter::class);
        $this->taskResults = self::createStub(\App\Tasks\Results\TaskResultRepository::class);
        $this->taskResults->method('findGroupValues')->willReturn(Result::successWithArray([]));
        $this->targetNotices = self::createStub(\App\Web\Services\TaskTargetNotices::class);
        $this->buildController = fn(?\App\Web\Repositories\RunInfoRecordNames $recordNames = null): TaskPartialsController => new TaskPartialsController(
            $this->taskJobRepository,
            $this->taskFileHistoryRepository,
            $this->taskPresetRepository,
            $this->taskRegistry,
            $this->resultHandler,
            $this->csrfService,
            $this->viewRenderer,
            $this->logger,
            $this->taskLogRepository,
            $this->taskLogStitcher,
            $this->fileIconService,
            $this->appSettingsRepository,
            new \App\Web\Config\WebSettingsReader($this->settingsConfig),
            new \App\Realtime\Mercure\MercureSettings('', null, null, false),
            new \App\Web\Services\TaskJobActionResolver(
                $this->taskFileHistoryRepository,
                $this->taskLogRepository,
                $this->taskRegistry,
                $this->resultHandler,
                self::createStub(\App\Tasks\Results\TaskResultRepository::class),
                self::createStub(\App\MediaServer\MetadataLocks\FieldLockRepository::class),
            ),
            $jobSettings,
            new \App\Tasks\Execution\Support\TaskOptionApplier(
                new \App\Config\Cli\RunOptions([]),
                new \App\Tasks\Execution\TaskRunOptions(),
                $extensionGroups,
            ),
            $this->stagedOutputs(),
            new \App\Core\Logging\LogTailReader(),
            $this->libraryRepository(),
            new \App\Core\Logging\LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->liveDirectory),
            $this->historyFilterResolver($this->taskRegistry),
            \Tests\Support\References\ReferenceDirectories::holding(['library' => [['id' => 3, 'key' => 'anime', 'name' => 'Anime']]]),
            new \App\Tasks\Housekeeping\TaskResultRetention($this->settingsConfig),
            $this->trackReverter,
            $this->runningScanIntake(),
            new \App\Web\Services\ExportedViewFiles($this->taskJobRepository, $this->taskRegistry, $this->resultHandler),
            $this->taskResults,
            $this->targetNotices,
            new \App\Core\Background\WorkPause(),
            recordNames: $recordNames,
        );
        $this->controller = ($this->buildController)();
    }

    /**
     * The reader the controller asks which waiting scans a running scan takes in. It has
     * its own registry and stage reads, so a test that names no watch scan finds none.
     */
    private function runningScanIntake(): \App\Tasks\Jobs\RunningScanIntakeReader
    {
        $stages = self::createStub(TaskJobRepository::class);
        $stages->method('progressStages')->willReturn(Result::successWithObject(StageSnapshot::empty()));

        $owed = self::createStub(\App\Tasks\Jobs\ScanFoldersOwedRepository::class);
        $owed->method('lastWritesOf')->willReturn(Result::successWithArray([]));

        return new \App\Tasks\Jobs\RunningScanIntakeReader(new TaskRegistry(), $stages, $this->libraryRepository(), $this->resultHandler, $owed);
    }

    private function libraryRepository(): \App\Library\Libraries\LibraryRepository
    {
        $repository = self::createStub(\App\Library\Libraries\LibraryRepository::class);
        $repository->method('listActivePaths')->willReturn(Result::successWithArray([]));
        $repository->method('snapshotConfig')->willReturn(Result::successWithArray([]));
        $repository->method('listPathStrings')->willReturn(Result::successWithArray(['/media/tv']));
        return $repository;
    }

    /** No run on these pages has files waiting, unless a test says otherwise. */
    private function stagedOutputs(): \App\Tasks\Staging\StagedOutputRepository
    {
        $staged = self::createStub(\App\Tasks\Staging\StagedOutputRepository::class);
        $staged->method('countsByJob')->willReturnCallback(
            function (array $jobIds): Result {
                $this->stagedCountsAskedFor = array_values(array_filter($jobIds, is_int(...)));

                return Result::successWithArray($this->stagedCounts);
            },
        );

        return $staged;
    }

    public function testTaskLogPartialInvalidIdRendersErrorModal(): void
    {
        $request = self::createStub(Request::class);
        $request->method('getRouteId')->willReturn(null);
        $request->method('getIntQuery')->willReturn(0);

        // The invalid-id guard renders the modal with the error message and never
        // touches the repositories.
        $this->taskJobRepository->expects($this->never())->method('getById');
        $this->viewRenderer->expects($this->once())
            ->method('render')
            ->with(
                'partials/task-log-modal.php',
                $this->callback(static fn(array $data): bool => ($data['error'] ?? '') === 'Invalid task ID.'),
            )
            ->willReturn('<div>MODAL</div>');

        $response = $this->controller->taskLogPartial($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('MODAL', $response->getBody());
    }

    public function testActiveCardsEmptySuccessReturnsJson(): void
    {
        $request = self::createStub(Request::class);
        $this->unfinishedByStatus(static fn(): Result => Result::successWithArray([]));

        $response = $this->controller->activeCards($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('"ok":true', $response->getBody());
        $this->assertStringContainsString('"cards":[]', $response->getBody());
    }

    public function testTaskResultsListPartialRendersEmptyState(): void
    {
        $request = self::createStub(Request::class);
        $this->taskJobRepository->method('listRecentCompletedWithResults')
            ->willReturn(Result::successWithArray([]));
        $this->viewRenderer->expects($this->once())
            ->method('render')
            ->with('partials/task-results-list.php', ['jobs' => []])
            ->willReturn('<ul>RESULTS</ul>');

        $response = $this->controller->taskResultsListPartial($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('RESULTS', $response->getBody());
    }

    public function testTopbarTaskCountUsesTheDedicatedIndexedCount(): void
    {
        $this->taskJobRepository->expects($this->once())
            ->method('countRunsDueNow')
            ->willReturn(Result::successWithObject(new RunsDueNow(4)));
        $this->viewRenderer->expects($this->once())
            ->method('render')
            ->with('partials/topbar-task-count.php', [
                'activeTaskCount' => 4,
                'activeTaskNextStartMs' => 0,
            ])
            ->willReturn('<span>4</span>');

        $response = $this->controller->topbarTaskCountPartial(
            new Request('GET', '/partials/topbar-task-count'),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('<span>4</span>', $response->getBody());
    }

    public function testTopbarTaskCountLeavesTheCurrentBadgeInPlaceWhenTheCountFails(): void
    {
        $this->taskJobRepository->method('countRunsDueNow')
            ->willReturn(Result::databaseFailure('Count failed.'));
        $this->viewRenderer->expects($this->never())->method('render');

        $response = $this->controller->topbarTaskCountPartial(
            new Request('GET', '/partials/topbar-task-count'),
        );

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('', $response->getBody());
    }

    public function testTaskDashboardAllRangePassesNoHistoryCutoff(): void
    {
        $request = new Request('GET', '/partials/task-dashboard', ['date_range' => 'all']);
        $this->settingsConfig->method('getDatabaseSetting')
            ->willReturn(null);
        $noCutoff = $this->callback(static fn(TaskHistoryFilter $filter): bool => $filter->historySince === null && $filter->status === null);
        $this->taskJobRepository->expects($this->once())
            ->method('countHistory')
            ->with($noCutoff)
            ->willReturn(Result::successWithInt(0));
        $this->taskJobRepository->expects($this->once())
            ->method('listHistory')
            ->with($noCutoff, 25, 0)
            ->willReturn(Result::successWithArray([]));
        $this->taskJobRepository->expects($this->once())
            ->method('summarizeHistory')
            ->with($noCutoff)
            ->willReturn(Result::successWithObject(new TaskHistorySummary()));
        $this->taskJobRepository->expects($this->once())
            ->method('listRunsDueNow')
            ->willReturn(Result::successWithArray([]));
        $this->taskJobRepository->method('listStartTimeWaits')->willReturn(Result::successWithArray([]));
        $this->taskRegistry->method('all')->willReturn([]);
        $this->viewRenderer->expects($this->once())
            ->method('render')
            ->with(
                'partials/task-dashboard-content.php',
                $this->callback(static fn(array $data): bool => ($data['dateRange'] ?? null) === 'all'),
            )
            ->willReturn('<div>ALL RANGE</div>');

        $response = $this->controller->taskDashboardPartial($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('ALL RANGE', $response->getBody());
    }

    /**
     * Active Now turned off reaches the view, which then draws no card, and the history is read
     * as it always is.
     */
    public function testTaskDashboardPassesActiveNowTurnedOffToTheView(): void
    {
        $request = new Request('GET', '/partials/task-dashboard', ['active_now' => 'off']);
        $this->settingsConfig->method('getDatabaseSetting')->willReturn(null);
        $this->taskJobRepository->method('countHistory')->willReturn(Result::successWithInt(0));
        $this->taskJobRepository->method('listHistory')->willReturn(Result::successWithArray([]));
        $this->taskJobRepository->method('summarizeHistory')->willReturn(Result::successWithObject(new TaskHistorySummary()));
        $this->unfinished([]);
        $this->taskRegistry->method('all')->willReturn([]);
        $this->viewRenderer->expects($this->once())
            ->method('render')
            ->with(
                'partials/task-dashboard-content.php',
                $this->callback(static fn(array $data): bool => ($data['activeNowOn'] ?? null) === false && ($data['endedJobs'] ?? null) === []),
            )
            ->willReturn('<div>OFF</div>');

        self::assertSame(200, $this->controller->taskDashboardPartial($request)->getStatusCode());
    }

    /** The kind filter reaches the list, its count and the status pills alike. */
    public function testTaskDashboardPassesTheKindFilterToEveryHistoryQuery(): void
    {
        $request = new Request('GET', '/partials/task-dashboard', ['kind' => 'system']);
        $kind = \App\Tasks\Jobs\TaskDashboardKind::System;
        $this->settingsConfig->method('getDatabaseSetting')
            ->willReturn(null);
        $ofKind = $this->callback(static fn(TaskHistoryFilter $filter): bool => $filter->kind === $kind);
        $this->taskJobRepository->expects($this->once())
            ->method('countHistory')
            ->with($ofKind)
            ->willReturn(Result::successWithInt(0));
        $this->taskJobRepository->expects($this->once())
            ->method('listHistory')
            ->with($ofKind, self::anything(), 0)
            ->willReturn(Result::successWithArray([]));
        $this->taskJobRepository->expects($this->once())
            ->method('summarizeHistory')
            ->with($ofKind)
            ->willReturn(Result::successWithObject(new TaskHistorySummary()));
        $this->unfinished([]);
        $this->taskRegistry->method('all')->willReturn([]);
        $this->viewRenderer->expects($this->once())
            ->method('render')
            ->with(
                'partials/task-dashboard-content.php',
                $this->callback(static fn(array $data): bool => ($data['kind'] ?? null) === $kind),
            )
            ->willReturn('<div>SYSTEM ONLY</div>');

        $response = $this->controller->taskDashboardPartial($request);

        self::assertSame(200, $response->getStatusCode());
    }

    // Active cards (sidebar + dashboard JSON)

    /**
     * A job that is queued when the first query runs and running by the third would appear
     * twice in the sidebar. The dedupe is keyed on the job id, so whichever status won the
     * race is the one shown, once.
     */
    public function testActiveCardsListsEachJobOnceAcrossTheThreeActiveStatuses(): void
    {
        $this->unfinishedByStatus(
            fn(?string $status): Result => Result::successWithArray(match ($status) {
                'queued' => [$this->job(5, TaskKeys::of(ConvertToMkv::class), 'queued', percent: 0)],
                'running' => [$this->job(5, TaskKeys::of(ConvertToMkv::class), 'running', percent: 40)],
                default => [],
            }),
        );

        $cards = $this->cards($this->controller->activeCards(new Request('GET', '/ui/tasks/active-cards')));

        self::assertCount(1, $cards);
        self::assertSame(5, $cards[0]['id']);
        // Queued is queried first, so its snapshot is the one kept. The later status does
        // not overwrite it. Which one wins matters less than that only one is emitted, but
        // "only one" cannot be told from "written twice to the same key" without saying so.
        self::assertSame('queued', $cards[0]['status']);
        self::assertSame(0, $cards[0]['percent']);
    }

    public function testActiveCardsSortByJobIdWhateverOrderTheQueriesReturned(): void
    {
        $this->unfinishedByStatus(
            fn(?string $status): Result => Result::successWithArray(match ($status) {
                'queued' => [$this->job(9, 'a', 'queued')],
                'running' => [$this->job(2, 'b', 'running')],
                default => [$this->job(7, 'c', 'starting')],
            }),
        );

        $cards = $this->cards($this->controller->activeCards(new Request('GET', '/ui/tasks/active-cards')));

        self::assertSame([2, 7, 9], array_column($cards, 'id'));
    }

    public function testActiveCardsDropTheSystemPrefixAndReportTheDeclaredScope(): void
    {
        $this->taskRegistry->method('get')->willReturn($this->definition('Library Scan', 'system'));
        $this->onlyRunning($this->job(1, TaskKeys::scan('scan'), 'running'));

        $card = $this->cards($this->controller->activeCards(new Request('GET', '/x')))[0];

        self::assertSame('Library Scan', $card['title']);
        self::assertSame('system', $card['scope']);
    }

    public function testAnUnregisteredTaskFallsBackToItsIdAndTheUserScope(): void
    {
        $this->taskRegistry->method('get')->willReturn(null);
        $this->onlyRunning($this->job(1, 'since-removed', 'running'));

        $card = $this->cards($this->controller->activeCards(new Request('GET', '/x')))[0];

        self::assertSame('since-removed', $card['title']);
        self::assertSame('user', $card['scope']);
    }

    /**
     * A cancel that has been asked for but not yet taken effect is its own state on the
     * card. Reported as plain "running" the Cancel button stays live and the user presses
     * it again, which is how the duplicate-cancel reports started.
     */
    public function testARunningJobWithACancelRequestReportsCancelRequested(): void
    {
        $this->onlyRunning($this->job(1, TaskKeys::of(ConvertToMkv::class), 'running', cancelRequestedAt: '2026-08-31 10:00:00'));

        self::assertSame('cancel_requested', $this->cards($this->controller->activeCards(new Request('GET', '/x')))[0]['status']);
    }

    public function testACancelRequestOnAQueuedJobDoesNotRewriteItsStatus(): void
    {
        $this->unfinishedByStatus(
            fn(?string $status): Result => Result::successWithArray(
                $status === 'queued' ? [$this->job(1, TaskKeys::of(ConvertToMkv::class), 'queued', cancelRequestedAt: 'now')] : [],
            ),
        );

        self::assertSame('queued', $this->cards($this->controller->activeCards(new Request('GET', '/x')))[0]['status']);
    }

    /** The cards know which folder is a whole library, so a run in it names the rename of it and not its conversion. */
    public function testAQueuedRunInALibraryNamesOnlyARunThatMovesItsFiles(): void
    {
        $waiting = $this->job(2, TaskKeys::of(CleanSubtitleFiles::class), 'queued', targetPaths: ['/media/tv/Show/a.mkv']);
        foreach ([ConvertToMkv::class => '', RenameFromMediaInfo::class => 'Waiting for Rename from MediaInfo #1 to finish.'] as $task => $line) {
            $this->setUp();
            $this->taskRegistry->method('get')->willReturnCallback(static fn(string $key): ?TaskDefinition => new TaskRegistry()->get($key));
            $atWork = $this->job(1, TaskKeys::of($task), 'running', targetPaths: ['/media/tv']);
            $this->unfinishedByStatus(
                static fn(?string $status): Result => Result::successWithArray(match ($status) {
                    'running' => [$atWork],
                    'queued' => [$waiting],
                    default => [],
                }),
            );

            self::assertSame($line, array_column($this->cards($this->controller->activeCards(new Request('GET', '/x'))), 'log', 'id')[2] ?? null, $task);
        }
    }

    /**
     * The rule: a run that waits for a start time set on it is not supposed
     * to run yet, so the top bar's count leaves it out and is read again when it starts.
     */
    public function testTheTopBarCountLeavesOutARunThatWaitsForItsStartTime(): void
    {
        $this->taskJobRepository->expects($this->never())->method('countActiveJobs');
        $this->taskJobRepository->method('countRunsDueNow')->willReturn(Result::successWithObject(new RunsDueNow(2, time() + 600)));

        $data = $this->renderOf(fn() => $this->controller->topbarTaskCountPartial(new Request('GET', '/x')));

        self::assertSame(2, $data['activeTaskCount']);
        self::assertIsInt($data['activeTaskNextStartMs']);
        self::assertGreaterThan(595_000, $data['activeTaskNextStartMs']);
        self::assertLessThanOrEqual(600_000, $data['activeTaskNextStartMs']);
    }

    /**
     * The Media Table's task chips leave out a run that waits for its start time and say when the
     * first one starts, and a run that waits only behind another run keeps its chip.
     */
    public function testTheTaskChipsLeaveOutARunThatWaitsForItsStartTime(): void
    {
        $this->unfinishedByStatus(
            fn(?string $status): Result => Result::successWithArray(match ($status) {
                'queued' => [
                    $this->job(3, 'c', 'queued', notBefore: DbClock::fromTimestamp(time() + 600)),
                    $this->job(2, 'b', 'queued'),
                ],
                'running' => [$this->job(1, 'a', 'running')],
                default => [],
            }),
        );

        $response = $this->controller->activeCards(new Request('GET', '/ui/tasks/active-cards'));

        self::assertSame([1, 2], array_column($this->cards($response), 'id'));
        /** @var array{next_start_ms: int} $body */
        $body = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertGreaterThan(595_000, $body['next_start_ms']);
        self::assertLessThanOrEqual(600_000, $body['next_start_ms']);
    }

    /** The sidebar's Task Activity leaves out a run that waits for its start time, as the chips do. */
    public function testTheSidebarLeavesOutARunThatWaitsForItsStartTime(): void
    {
        $this->unfinishedByStatus(
            fn(?string $status): Result => Result::successWithArray(match ($status) {
                'queued' => [
                    $this->job(3, 'c', 'queued', notBefore: DbClock::fromTimestamp(time() + 600)),
                    $this->job(2, 'b', 'queued'),
                ],
                default => [],
            }),
        );

        $this->renderOf(fn() => $this->controller->scanActivityPartial(new Request('GET', '/x')));

        self::assertSame([2], array_column(array_values($this->renderedArray('cards')), 'id'));
        self::assertIsInt($this->rendered['nextStartMs'] ?? null);
        self::assertGreaterThan(595_000, $this->rendered['nextStartMs']);
    }

    /**
     * The sidebar keeps its own copy of the card-building rules, so the cancel state has to
     * be pinned on both surfaces: a queued job with a cancel already requested is still
     * queued, and the sidebar has drifted from the dashboard here before.
     */
    public function testTheSidebarAlsoLeavesAQueuedJobsStatusAloneOnACancelRequest(): void
    {
        $this->unfinishedByStatus(
            fn(?string $status): Result => Result::successWithArray(match ($status) {
                'queued' => [$this->job(1, 'a', 'queued', cancelRequestedAt: 'now')],
                'running' => [$this->job(2, 'b', 'running', cancelRequestedAt: 'now')],
                default => [],
            }),
        );

        $this->renderOf(fn() => $this->controller->scanActivityPartial(new Request('GET', '/x')));
        $cards = array_values($this->renderedArray('cards'));

        self::assertSame(['queued', 'cancel_requested'], array_column($cards, 'status'));
    }

    /**
     * A waiting scan whose folders the running scan takes in keeps a card of its own, in the
     * sidebar and in the active cards alike, and the card names the scan it joins. The running
     * scan's card still says how many folders it takes in.
     */
    public function testAWatchScanTheRunningScanTakesInHasACardThatNamesTheScanItJoins(): void
    {
        $scanKey = (new TaskRegistry())->scanKeyFor('scan');
        $this->taskRegistry->method('get')->willReturn($this->definition('Library Scan', 'system'));
        $watch = self::assertSucceeded(TaskJob::fromRow([
            'id' => 2,
            'task_key' => $scanKey,
            'status' => 'queued',
            'trigger_source' => \App\Tasks\Jobs\TaskQueueRepository::WATCH_TRIGGER,
            'target_paths_json' => '["/media/library/A (2026)","/media/library/B (2025)","/media/library/C (2024)"]',
            // A waiting scan's folders wait in the folders scans owe, which a job read shows as its target paths.
            'options_json' => '{"' . TaskJob::OWED_FOLDERS_OPTION . '":true}',
        ]));
        $this->unfinishedByStatus(
            fn(?string $status): Result => Result::successWithArray(match ($status) {
                'running' => [$this->job(1, $scanKey, 'running')],
                'queued' => [$watch],
                default => [],
            }),
        );

        $chips = $this->cards($this->controller->activeCards(new Request('GET', '/x')));
        self::assertSame([1, 2], array_column($chips, 'id'));
        self::assertSame(['', 'Joins Library Scan #1'], array_column($chips, 'log'));
        $this->renderOf(fn() => $this->controller->scanActivityPartial(new Request('GET', '/x')));
        $cards = array_values($this->renderedArray('cards'));
        self::assertSame([1, 2], array_column($cards, 'id'));
        $lines = $this->row($cards, 0)['lines'];
        self::assertIsArray($lines);
        self::assertContains(['label' => 'Changes', 'value' => '3 folders changed during the running scan'], $lines);
        self::assertNotContains(['label' => 'Joins', 'value' => 'Library Scan #1'], $lines);
        $watchLines = $this->row($cards, 1)['lines'];
        self::assertIsArray($watchLines);
        self::assertContains(['label' => 'Joins', 'value' => 'Library Scan #1'], $watchLines);
    }

    public function testAPercentOutsideTheBarIsClampedToIt(): void
    {
        $this->unfinishedByStatus(
            fn(?string $status): Result => Result::successWithArray(match ($status) {
                'running' => [$this->job(1, 'a', 'running', percent: 150)],
                'queued' => [$this->job(2, 'b', 'queued', percent: -5)],
                default => [],
            }),
        );

        $cards = $this->cards($this->controller->activeCards(new Request('GET', '/x')));
        self::assertSame([100, 0], array_column($cards, 'percent'));
    }

    /**
     * The card shows one line of log, so it must be the line a user can act on. Level and
     * process prefixes are noise at that width, and a VERBOSE/DEBUG line is not a status
     * at all. Showing it parks internal tracing on the dashboard.
     */
    public function testTheCardsLogLineIsStrippedOfItsPrefixesAndSkipsTracing(): void
    {
        $this->unfinishedByStatus(
            fn(?string $status): Result => Result::successWithArray(match ($status) {
                'running' => [$this->job(1, 'a', 'running', latestLogLine: '[INFO][LibraryScan] Indexed 12 files')],
                'queued' => [$this->job(2, 'b', 'queued', latestLogLine: '[VERBOSE] probing /media/x')],
                default => [],
            }),
        );

        $cards = $this->cards($this->controller->activeCards(new Request('GET', '/x')));
        self::assertSame(['Indexed 12 files', ''], array_column($cards, 'log'));
    }

    public function testACardWithoutTargetPathsCarriesAnEmptyPath(): void
    {
        $this->onlyRunning($this->job(1, 'a', 'running', targetPaths: []));

        self::assertSame('', $this->cards($this->controller->activeCards(new Request('GET', '/x')))[0]['path']);
    }

    public function testActiveCardsSurviveARepositoryThatThrows(): void
    {
        $this->taskJobRepository->method('listRunsDueNow')->willThrowException(new \RuntimeException('db gone'));
        $this->logger->expects($this->once())->method('error');

        $response = $this->controller->activeCards(new Request('GET', '/x'));

        self::assertSame(500, $response->getStatusCode());
        self::assertStringContainsString('"ok":false', $response->getBody());
    }

    // Sidebar scan activity

    /**
     * The sidebar is narrow, and the two truncations point opposite ways on purpose: a path
     * is identified by its tail, a log line by its head.
     */
    public function testTheSidebarKeepsThePathTailAndTheLogHead(): void
    {
        $this->onlyRunning($this->job(
            1,
            'a',
            'running',
            targetPaths: ['/media/' . str_repeat('deep/', 12) . 'Feature Film (1999).mkv'],
            latestLogLine: '[INFO] ' . str_repeat('word ', 20),
        ));
        $this->viewRenderer->method('render')->willReturnCallback(
            function (string $template, array $data): string {
                /** @var array<string, mixed> $data */
                $this->rendered = $data;

                return '<div>SIDEBAR</div>';
            },
        );

        $this->controller->scanActivityPartial(new Request('GET', '/partials/sidebar-scan-activity'));

        $card = $this->row(array_values($this->renderedArray('cards')), 0);
        $lines = $this->row($card, 'lines');
        $path = $this->row($lines, 0);
        $log = $this->row($lines, 1);
        self::assertSame('Path', $path['label']);
        self::assertIsString($path['value']);
        self::assertStringStartsWith('…', $path['value']);
        self::assertStringEndsWith('Feature Film (1999).mkv', $path['value']);
        self::assertSame('Log', $log['label']);
        self::assertIsString($log['value']);
        self::assertStringEndsWith('…', $log['value']);
        self::assertStringStartsWith('word', $log['value']);
    }

    public function testASidebarCardWithNoPathAndOnlyTracingHasNoLinesAtAll(): void
    {
        $this->onlyRunning($this->job(1, 'a', 'running', targetPaths: [], latestLogLine: '[DEBUG] internal'));
        $this->viewRenderer->method('render')->willReturnCallback(
            function (string $template, array $data): string {
                /** @var array<string, mixed> $data */
                $this->rendered = $data;

                return '';
            },
        );

        $this->controller->scanActivityPartial(new Request('GET', '/x'));

        self::assertSame([], $this->row(array_values($this->renderedArray('cards')), 0)['lines']);
    }

    /**
     * The sidebar island must never be the thing that breaks the page. Its failure answer
     * is a hidden, well-formed container. Not a half-rendered fragment HTMX would swap in.
     */
    public function testTheSidebarCollapsesToAHiddenContainerWhenTheQueryThrows(): void
    {
        $this->taskJobRepository->method('listRunsDueNow')->willThrowException(new \RuntimeException('db gone'));
        $this->logger->expects($this->once())->method('error');

        $response = $this->controller->scanActivityPartial(new Request('GET', '/x'));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('id="sidebar-scan-activity"', $response->getBody());
        self::assertStringContainsString('display:none', $response->getBody());
    }

    /**
     * The failure answer takes the widget's place, so it keeps the attributes that refresh it.
     * Without them the next task's events never reach the sidebar until the page is reloaded.
     */
    public function testTheSidebarsFailureAnswerStillRefreshesLikeTheEmptyWidget(): void
    {
        $this->taskJobRepository->method('listRunsDueNow')->willThrowException(new \RuntimeException('db gone'));
        $empty = (new \Tests\Support\Web\CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))
            ->render('partials/sidebar-scan-activity.php', ['cards' => []]);

        $failure = $this->controller->scanActivityPartial(new Request('GET', '/x'))->getBody();

        self::assertSame($this->rootAttributes($empty), $this->rootAttributes($failure));
    }

    /** @return array<string, string> the attributes of the markup's root element, by name */
    private function rootAttributes(string $html): array
    {
        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8"?>' . $html);
        $root = $document->getElementById('sidebar-scan-activity');
        self::assertInstanceOf(\DOMElement::class, $root);
        $attributes = [];
        foreach ($root->attributes as $attribute) {
            $attributes[$attribute->name] = trim((string) $attribute->value);
        }
        ksort($attributes);

        return $attributes;
    }

    // Scan button state

    public function testTheScanButtonIsIdleWhenNoScanFamilyJobIsInFlight(): void
    {
        $this->latestCompletedScan([]);
        $this->activeJobs([$this->job(1, TaskKeys::of(ConvertToMkv::class), 'running')]);

        $data = $this->renderOf(fn() => $this->controller->scanButtonPartial(new Request('GET', '/partials/scan-button')));

        self::assertFalse($data['scanActive']);
        self::assertSame(0, $data['scanQueuedCount']);
        self::assertSame([], $data['scanPresetState']);
        self::assertFalse($data['scanSmall']);
    }

    /**
     * A scan that waits for its start time, such as a schedule queued for midnight, is not in
     * flight, so the button is idle and names when it starts, and a scan that waits behind another
     * run still counts.
     */
    public function testTheScanButtonLeavesOutAScanThatWaitsForItsStartTime(): void
    {
        $this->withRealDefinitions();
        $this->latestCompletedScan([]);
        $this->activeJobs([$this->job(1, TaskKeys::scan('scan'), 'queued', notBefore: DbClock::fromTimestamp(time() + 600))]);

        $data = $this->renderOf(fn() => $this->controller->scanButtonPartial(new Request('GET', '/x')));

        self::assertFalse($data['scanActive']);
        self::assertSame(0, $data['scanCount']);
        self::assertSame([], $data['scanPresetState']);
        self::assertIsInt($data['scanNextStartMs']);
        self::assertGreaterThan(595_000, $data['scanNextStartMs']);

        $this->setUp();
        $this->withRealDefinitions();
        $this->latestCompletedScan([]);
        $this->activeJobs([$this->job(1, TaskKeys::scan('scan'), 'queued')]);

        $behind = $this->renderOf(fn() => $this->controller->scanButtonPartial(new Request('GET', '/x')));

        self::assertTrue($behind['scanActive']);
        self::assertSame(1, $behind['scanQueuedCount']);
        self::assertSame(0, $behind['scanNextStartMs']);
    }

    /** A detail head asks for the compact button, and only the one size it names is compact. */
    /**
     * The path bar's scan button asks the scan state, which a scan that waits for its start time
     * leaves idle, as it leaves the Scan Libraries button idle, and a scan that waits behind
     * another run holds busy.
     */
    public function testTheScanStateLeavesOutAScanThatWaitsForItsStartTime(): void
    {
        $this->withRealDefinitions();
        $this->latestCompletedScan([]);
        $this->activeJobs([$this->job(1, TaskKeys::scan('scan'), 'queued', notBefore: DbClock::fromTimestamp(time() + 600))]);

        $waiting = $this->controller->scanState(new Request('GET', '/ui/tasks/scan-state'));

        self::assertSame(['ok' => true, 'active' => false], json_decode($waiting->getBody(), true, 512, JSON_THROW_ON_ERROR));
        self::assertSame('no-store', $waiting->getHeaders()['Cache-Control'] ?? null);

        $this->setUp();
        $this->withRealDefinitions();
        $this->latestCompletedScan([]);
        $this->activeJobs([$this->job(1, TaskKeys::scan('scan'), 'queued')]);

        self::assertSame(['ok' => true, 'active' => true], json_decode($this->controller->scanState(new Request('GET', '/ui/tasks/scan-state'))->getBody(), true, 512, JSON_THROW_ON_ERROR));
    }

    public function testTheScanButtonTakesTheSizeItsPlaceAsksFor(): void
    {
        foreach (['sm' => true, 'lg' => false] as $size => $small) {
            $this->latestCompletedScan([]);
            $this->activeJobs([]);

            $data = $this->renderOf(fn() => $this->controller->scanButtonPartial(new Request('GET', '/partials/scan-button', ['size' => $size])));

            self::assertSame($small, $data['scanSmall'], $size);
        }
    }

    /**
     * The preset is read from the job's recorded `scan_gates` option; the task's own preset
     * is only the fallback for jobs that predate it being written, and it cannot tell "Scan"
     * from "Force Re-read MediaInfo" because both run as Library Scan.
     */
    public function testEachScanIsBadgedByItsRecordedPresetAndFallsBackToItsTaskKey(): void
    {
        $this->withRealDefinitions();
        $this->latestCompletedScan([]);
        $this->activeJobs([
            $this->job(1, TaskKeys::scan('scan'), 'running', options: ['scan_gates' => 'force-populate-mediainfo']),
            $this->job(2, TaskKeys::scan('scan-and-update'), 'queued'),
        ]);

        $data = $this->renderOf(fn() => $this->controller->scanButtonPartial(new Request('GET', '/x')));

        self::assertTrue($data['scanActive']);
        self::assertSame(2, $data['scanCount']);
        self::assertSame(1, $data['scanQueuedCount']);
        self::assertSame(
            ['force-populate-mediainfo' => 'running', 'scan-and-update' => 'queued'],
            $data['scanPresetState'],
        );
    }

    public function testARunningScanOutranksAQueuedOneForTheSamePreset(): void
    {
        $this->withRealDefinitions();
        $this->latestCompletedScan([]);
        $this->activeJobs([
            $this->job(1, TaskKeys::scan('scan'), 'running'),
            $this->job(2, TaskKeys::scan('scan'), 'queued'),
        ]);

        $data = $this->renderOf(fn() => $this->controller->scanButtonPartial(new Request('GET', '/x')));

        self::assertSame(['scan' => 'running'], $data['scanPresetState']);
        self::assertSame(1, $data['scanQueuedCount'], 'The queued one still counts toward the badge.');
    }

    public function testARunningScanStillWinsWhenTheQueuedOneWasSeenFirst(): void
    {
        $this->withRealDefinitions();
        $this->latestCompletedScan([]);
        $this->activeJobs([
            $this->job(1, TaskKeys::scan('scan'), 'queued'),
            $this->job(2, TaskKeys::scan('scan'), 'running'),
        ]);

        self::assertSame(
            ['scan' => 'running'],
            $this->renderOf(fn() => $this->controller->scanButtonPartial(new Request('GET', '/x')))['scanPresetState'],
        );
    }

    /**
     * The last completed scan is what lets the media table tell "nothing has scanned yet"
     * apart from "a scan ran and indexed nothing". The same empty table, and for a while
     * the same message.
     */
    public function testTheButtonCarriesTheLastCompletedScanSoAnEmptyTableCanExplainItself(): void
    {
        $this->latestCompletedScan(['id' => 41, 'skipped' => 7]);
        $this->activeJobs([]);

        $data = $this->renderOf(fn() => $this->controller->scanButtonPartial(new Request('GET', '/x')));

        self::assertSame(41, $data['scanLastCompletedId']);
        self::assertSame(7, $data['scanLastCompletedSkipped']);
    }

    /**
     * A button that cannot read the state must still be pressable, so the failure answer is
     * idle rather than busy.
     */
    public function testAFailedActiveJobQueryStillLeavesTheLastCompletedScanReadable(): void
    {
        $this->latestCompletedScan(['id' => 41, 'skipped' => 7]);
        $this->taskJobRepository->method('listRunsDueNow')->willReturn(Result::databaseFailure('jobs table locked'));
        $this->taskJobRepository->method('listStartTimeWaits')->willReturn(Result::successWithArray([]));

        $data = $this->renderOf(fn() => $this->controller->scanButtonPartial(new Request('GET', '/x')));

        self::assertFalse($data['scanActive']);
        self::assertSame(0, $data['scanQueuedCount']);
        self::assertSame(41, $data['scanLastCompletedId']);
    }

    // Picker preset bar

    public function testThePresetBarShowsOnlyThePresetsForTheTaskItWasAskedAbout(): void
    {
        $this->taskPresetRepository->method('listAll')->willReturn(Result::successWithArray([
            $this->preset(1, TaskKeys::of(ConvertToMkv::class), 'Remux', ['keep_original' => true]),
            $this->preset(2, TaskKeys::of(FixSubtitleFiles::class), 'Clean'),
            $this->preset(3, TaskKeys::of(ConvertToMkv::class), 'Archive'),
        ]));

        $data = $this->renderOf(fn() => $this->controller->pickerPresetBarPartial(
            new Request('GET', '/partials/task-picker-preset-bar', ['task_key' => ' ' . TaskKeys::of(ConvertToMkv::class) . ' ', 'selected_preset_id' => '3']),
        ));

        $presets = $this->row($data, 'presets');
        self::assertSame([1, 3], array_column($presets, 'id'));
        self::assertSame(TaskKeys::of(ConvertToMkv::class), $data['taskKey']);
        self::assertSame(3, $data['selectedPresetId']);
    }

    /**
     * The partial and its data-presets JSON read each preset as an array of the model's
     * frontend shape, and the option filler reads `options` from it.
     */
    public function testThePresetBarHandsThePartialEachPresetInItsFrontendShape(): void
    {
        $this->taskPresetRepository->method('listAll')->willReturn(Result::successWithArray([
            $this->preset(4, TaskKeys::of(EditTracks::class), 'English first', ['audio_languages' => ['eng']]),
        ]));

        $data = $this->renderOf(fn() => $this->controller->pickerPresetBarPartial(
            new Request('GET', '/x', ['task_key' => TaskKeys::of(EditTracks::class)]),
        ));

        $preset = $this->row($this->row($data, 'presets'), 0);
        self::assertSame(4, $preset['id']);
        self::assertSame('English first', $preset['preset_name']);
        self::assertArrayNotHasKey('is_default', $preset);
        self::assertSame(['audio_languages' => ['eng']], $preset['options']);
    }

    public function testThePresetBarIsEmptyWhenNoTaskWasNamed(): void
    {
        $this->taskPresetRepository->method('listAll')->willReturn(Result::successWithArray([
            $this->preset(1, TaskKeys::of(ConvertToMkv::class), 'Remux'),
        ]));

        $data = $this->renderOf(fn() => $this->controller->pickerPresetBarPartial(
            new Request('GET', '/partials/task-picker-preset-bar'),
        ));

        self::assertSame([], $data['presets']);
        self::assertNull($data['selectedPresetId']);
    }

    public function testThePresetBarRendersEmptyWhenThePresetQueryFails(): void
    {
        $this->taskPresetRepository->method('listAll')->willReturn(Result::databaseFailure('no presets table'));

        $data = $this->renderOf(fn() => $this->controller->pickerPresetBarPartial(
            new Request('GET', '/x', ['task_key' => TaskKeys::of(ConvertToMkv::class)]),
        ));

        self::assertSame([], $data['presets']);
    }

    // Task results list

    public function testTheResultsListLabelsEachJobFromItsTaskDefinition(): void
    {
        $this->taskRegistry->method('get')->willReturnCallback(
            function (string $id): ?object {
                if ($id !== TaskKeys::of(ConvertToMkv::class)) {
                    return null;
                }
                return $this->definition('Convert to MKV', 'user', 'fa-film');
            },
        );
        $this->taskJobRepository->method('listRecentCompletedWithResults')->willReturn(Result::successWithArray([
            self::assertSucceeded(TaskJob::fromRow(['id' => 5, 'task_key' => TaskKeys::of(ConvertToMkv::class), 'result_matched' => 3, 'result_total' => 9, 'finished_at' => '2026-08-31 10:00:00'])),
            self::assertSucceeded(TaskJob::fromRow(['id' => 6, 'task_key' => 'since-removed', 'result_matched' => 1, 'result_total' => 1])),
            self::assertSucceeded(TaskJob::fromRow(['id' => 0, 'task_key' => 'ignored'])),
        ]));

        $this->renderOf(fn() => $this->controller->taskResultsListPartial(new Request('GET', '/x')));
        $jobs = $this->renderedArray('jobs');

        self::assertCount(2, $jobs, 'A row with no usable job id is dropped.');
        $first = $this->row($jobs, 0);
        $second = $this->row($jobs, 1);
        self::assertSame('Convert to MKV', $first['label']);
        self::assertSame('fa-film', $first['icon']);
        self::assertSame(3, $first['found']);
        self::assertSame(9, $first['total']);
        self::assertSame('2026-08-31 10:00:00', $first['finished_at']);
        self::assertSame('since-removed', $second['label'], 'An unregistered task shows its id.');
        self::assertSame('', $second['finished_at']);
    }

    public function testResultsListSkipsInvalidRowsWithoutDroppingLaterJobs(): void
    {
        $this->taskJobRepository->expects(self::once())->method('listRecentCompletedWithResults')->with(25)
            ->willReturn(Result::successWithArray([self::assertSucceeded(TaskJob::fromRow(['id' => 0])), self::assertSucceeded(TaskJob::fromRow(['id' => 1])), self::assertSucceeded(TaskJob::fromRow(['id' => 2, 'task_key' => 'removed']))]));
        $data = $this->renderOf(fn() => $this->controller->taskResultsListPartial(new Request('GET', '/x')));

        self::assertSame(['jobs' => [
            ['job_id' => 1, 'task_key' => '', 'label' => 'Task', 'icon' => \App\Web\Config\Icon::Tasks->glyph(), 'found' => 0, 'found_word' => 'modified', 'none_word' => 'None modified', 'is_finder' => false, 'scope' => 'Scope not recorded', 'scope_labels' => ['Scope not recorded'], 'total' => 0, 'finished_at' => '', 'older_runs' => []],
            ['job_id' => 2, 'task_key' => 'removed', 'label' => 'removed', 'icon' => \App\Web\Config\Icon::Tasks->glyph(), 'found' => 0, 'found_word' => 'modified', 'none_word' => 'None modified', 'is_finder' => false, 'scope' => 'Scope not recorded', 'scope_labels' => ['Scope not recorded'], 'total' => 0, 'finished_at' => '', 'older_runs' => []],
        ]], $data);
    }

    public function testResultsListFoldsEarlierRunsUnderTheNewestRunOfEachTask(): void
    {
        $this->withRealDefinitions();
        $finder = TaskKeys::of(\App\Tasks\User\Find\FindUntrackedEpisodeFiles::class);
        $rows = [
            ['id' => 12, 'task_key' => $finder, 'target_paths_json' => '["/tv"]'],
            ['id' => 11, 'task_key' => 'removed', 'target_paths_json' => '["/films"]'],
            ['id' => 10, 'task_key' => $finder, 'target_paths_json' => '["/anime","/anime-dub"]'],
        ];
        $this->taskJobRepository->method('listRecentCompletedWithResults')->willReturn(Result::successWithArray(
            array_map(static fn(array $row): TaskJob => self::assertSucceeded(TaskJob::fromRow($row)), $rows),
        ));
        $this->renderOf(fn() => $this->controller->taskResultsListPartial(new Request('GET', '/x')));
        $jobs = $this->renderedArray('jobs');
        self::assertCount(2, $jobs);
        $latest = $this->row($jobs, 0);
        self::assertSame(12, $latest['job_id']);
        self::assertSame('/tv', $latest['scope']);
        self::assertSame('untracked', $latest['found_word']);
        self::assertTrue($latest['is_finder']);
        self::assertIsArray($latest['older_runs']);
        $older = $this->row($latest['older_runs'], 0);
        self::assertSame(10, $older['job_id']);
        self::assertSame('/anime and 1 more', $older['scope']);
        self::assertSame(['/anime', '/anime-dub'], $older['scope_labels']);
        self::assertSame(11, $this->row($jobs, 1)['job_id']);
    }

    public function testEachRunInTheResultsListReadsTheWordsItRanWith(): void
    {
        $this->withRealDefinitions();
        $finder = TaskKeys::of(\App\Tasks\User\Find\FindUntrackedEpisodeFiles::class);
        $ranWith = new TaskResultSnapshot(TaskResultProfile::Finder, TaskResultWording::forProfile(TaskResultProfile::Finder, resultWords: ['match' => 'Orphaned']));
        $this->taskJobRepository->method('listRecentCompletedWithResults')->willReturn(Result::successWithArray([
            self::assertSucceeded(TaskJob::fromRow(['id' => 12, 'task_key' => $finder, 'result_matched' => 3, 'result_snapshot_json' => json_encode($ranWith->toArray())])),
            self::assertSucceeded(TaskJob::fromRow(['id' => 10, 'task_key' => $finder, 'result_matched' => 1])),
        ]));
        $this->renderOf(fn() => $this->controller->taskResultsListPartial(new Request('GET', '/x')));
        $latest = $this->row($this->renderedArray('jobs'), 0);

        self::assertSame('orphaned', $latest['found_word']);
        self::assertTrue($latest['is_finder']);
        self::assertIsArray($latest['older_runs']);
        self::assertSame('untracked', $this->row($latest['older_runs'], 0)['found_word'], 'A run that stored no words reads its task.');
    }

    public function testZeroActiveTasksKeepAZeroCount(): void
    {
        $this->taskJobRepository->method('countRunsDueNow')->willReturn(Result::successWithObject(new RunsDueNow(0)));
        $data = $this->renderOf(fn() => $this->controller->topbarTaskCountPartial(new Request('GET', '/x')));
        self::assertSame(['activeTaskCount' => 0, 'activeTaskNextStartMs' => 0], $data);
    }

    /**
     * Active Now reads the runs due now and the runs that wait for their start time apart, so
     * hundreds of waiting runs never push the run at work out of its one limit: the run at work
     * and the soonest waiting run both reach the view.
     */
    public function testActiveNowReadsTheRunsDueNowApartFromTheRunsThatWait(): void
    {
        $this->taskRegistry->method('all')->willReturn([]);
        $this->taskJobRepository->method('countHistory')->willReturn(Result::successWithInt(0));
        $this->taskJobRepository->method('listHistory')->willReturn(Result::successWithArray([]));
        $this->taskJobRepository->method('summarizeHistory')->willReturn(Result::successWithObject(new TaskHistorySummary()));
        $this->taskFileHistoryRepository->method('jobIdsWithFileHistory')->willReturn(Result::successWithArray([]));
        $this->taskLogRepository->method('jobIdsWithLogs')->willReturn(Result::successWithArray([]));
        $this->settingsConfig->method('getDatabaseSetting')->willReturn(50);
        $this->taskJobRepository->expects($this->never())->method('listActiveJobs');
        $this->taskJobRepository->expects($this->once())->method('listRunsDueNow')->with(200)
            ->willReturn(Result::successWithArray([$this->job(1, 'a', 'running')]));
        $this->taskJobRepository->expects($this->once())->method('listStartTimeWaits')->with(200)
            ->willReturn(Result::successWithArray([$this->job(900, 'b', 'queued', notBefore: DbClock::fromTimestamp(time() + 600))]));

        $data = $this->renderOf(fn() => $this->controller->taskDashboardPartial(new Request('GET', '/x')));

        self::assertSame([1, 900], array_map(static fn(mixed $job): int => $job instanceof TaskJob ? $job->id : 0, array_values($this->renderedArray('activeJobs'))));
        self::assertTrue($data['activeNowOn']);
    }

    public function testDashboardCarriesAllDeclaredTaskMapsAndNonemptySummary(): void
    {
        $firstSnapshot = new TaskResultSnapshot(TaskResultProfile::Mutation, new TaskResultWording('processed', 'changed'));
        $secondSnapshot = new TaskResultSnapshot(TaskResultProfile::System, new TaskResultWording('checked', 'updated'));
        $first = $this->definition('First', 'user', snapshot: $firstSnapshot);
        $first->method('getKey')->willReturn('first');
        $first->method('writesFiles')->willReturn(true);
        $second = $this->definition('Second', 'system', snapshot: $secondSnapshot);
        $second->method('getKey')->willReturn('second');
        $second->method('writesFiles')->willReturn(false);
        $this->taskRegistry->method('all')->willReturn(['first' => $first, 'second' => $second]);
        $this->taskJobRepository->method('countHistory')->willReturn(Result::successWithInt(0));
        $this->taskJobRepository->method('listHistory')->willReturn(Result::successWithArray([]));
        $this->taskJobRepository->method('summarizeHistory')->willReturn(Result::successWithObject(new TaskHistorySummary(['completed' => 3])));
        $active = $this->job(4, 'first', 'running');
        $this->unfinished([$active]);
        $this->taskFileHistoryRepository->method('jobIdsWithFileHistory')->willReturn(Result::successWithArray([]));
        $this->taskLogRepository->method('jobIdsWithLogs')->willReturn(Result::successWithArray([]));
        $this->settingsConfig->method('getDatabaseSetting')->willReturn(50);
        $data = $this->renderOf(fn() => $this->controller->taskDashboardPartial(new Request('GET', '/x')));

        self::assertEquals(new TaskHistorySummary(['completed' => 3]), $data['summary']);
        self::assertSame([$active], $data['activeJobs']);
        self::assertSame(['first' => true, 'second' => false], $data['writingTasks']);
        self::assertSame(['first' => $firstSnapshot, 'second' => $secondSnapshot], $data['resultSnapshots']);
        self::assertSame([1, 1, 0], [$data['page'], $data['totalPages'], $data['totalCount']]);
    }

    public function testTheResultsListStillRendersItsEmptyStateWhenTheQueryFails(): void
    {
        $this->taskJobRepository->method('listRecentCompletedWithResults')
            ->willReturn(Result::databaseFailure('jobs table locked'));

        $data = $this->renderOf(fn() => $this->controller->taskResultsListPartial(new Request('GET', '/x')));

        self::assertSame(['jobs' => []], $data);
    }

    // Task log modal

    public function testRunningLogLoadsAvailableFileLogsWithoutAJobLog(): void
    {
        $this->taskJobRepository->method('getById')->willReturn(Result::successWithObject(
            self::assertSucceeded(TaskJob::fromRow(['id' => 5, 'task_key' => TaskKeys::of(ConvertToMkv::class), 'status' => 'running'])),
        ));
        $this->taskLogRepository->method('getJobLog')->willReturn(Result::successWithString(''));
        $this->taskLogRepository->expects($this->once())->method('getAvailableFileLogs')->with(5)
            ->willReturn(Result::successWithString('previous file output'));
        $data = $this->renderOf(fn() => $this->controller->taskLogPartial(
            new Request('GET', '/partials/task-log/5', routeParams: ['id' => '5']),
        ));
        self::assertTrue($data['liveLog']);
        self::assertSame('previous file output', $data['jobRawOutput']);
    }

    public function testCompletedLogDoesNotStartLiveReadsOrLoadAvailableFileLogs(): void
    {
        $this->taskJobRepository->method('getById')->willReturn(Result::successWithObject(
            self::assertSucceeded(TaskJob::fromRow(['id' => 5, 'task_key' => TaskKeys::of(ConvertToMkv::class), 'status' => 'completed'])),
        ));
        $this->taskLogRepository->method('getJobLog')->willReturn(Result::successWithString('complete output'));
        $this->taskLogRepository->expects($this->never())->method('getAvailableFileLogs');
        $data = $this->renderOf(fn() => $this->controller->taskLogPartial(
            new Request('GET', '/partials/task-log/5', routeParams: ['id' => '5']),
        ));
        self::assertFalse($data['liveLog']);
        self::assertSame('complete output', $data['jobRawOutput']);
    }

    /** The tail reads the job's own live file, never the shared task log or another job's file. */
    public function testLogTailReadsOnlyNewBytesOfTheJobsLiveFile(): void
    {
        file_put_contents($this->liveDirectory . '/job-5.log', "old\nnew\n");
        file_put_contents($this->liveDirectory . '/job-6.log', "another job\n");
        $this->taskJobRepository->method('getById')->willReturn(Result::successWithObject(
            self::assertSucceeded(TaskJob::fromRow(['id' => 5, 'task_key' => TaskKeys::of(ConvertToMkv::class), 'status' => 'running', 'latest_log_line' => 'Processing file 3/57: a.mkv'])),
        ));
        $this->taskLogRepository->expects($this->never())->method('getJobLog');
        $this->taskLogRepository->expects($this->never())->method('getAvailableFileLogs');
        $response = $this->controller->taskLogTail(new Request(
            'GET',
            '/ui/tasks/5/log-tail',
            query: ['offset' => 4, 'file' => '../../outside.log'],
            routeParams: ['id' => 5],
        ));
        self::assertSame(200, $response->getStatusCode());
        $data = self::responseData($response);
        self::assertSame("new\n", $data['chunk']);
        self::assertSame(8, $data['nextOffset']);
        self::assertFalse($data['terminal']);
        self::assertFalse($data['ended']);
        self::assertSame('Processing file 3/57: a.mkv', $data['progress']);
        self::assertIsInt($data['lastActiveAge']);
        self::assertFileDoesNotExist($this->liveDirectory . '/job-5.watch');
    }

    /**
     * A run that writes only debug lines, which reach no file, and moves its card's line still
     * reads as working, because its age is the newest of its live file, the mark every line it
     * logs leaves, and its row's last write.
     */
    public function testLogTailAgesTheRunByItsNewestSignOfWork(): void
    {
        $hoursAgo = time() - 3 * 3600;
        file_put_contents($this->liveDirectory . '/job-5.log', "old\n");
        touch($this->liveDirectory . '/job-5.log', $hoursAgo);
        $updatedAt = '';
        $this->taskJobRepository->method('getById')->willReturnCallback(static function () use (&$updatedAt): Result {
            return Result::successWithObject(self::assertSucceeded(TaskJob::fromRow(['id' => 5, 'task_key' => TaskKeys::of(ConvertToMkv::class), 'status' => 'running', 'latest_log_line' => 'Updating TMDB data', 'updated_at' => $updatedAt])));
        });
        $tail = function (string $rowWrittenAt) use (&$updatedAt): int {
            $updatedAt = $rowWrittenAt;
            $response = $this->controller->taskLogTail(new Request('GET', '/ui/tasks/5/log-tail', query: ['offset' => 0], routeParams: ['id' => 5]));
            self::assertSame(200, $response->getStatusCode());

            return Cast::toInt(self::responseData($response)['lastActiveAge'] ?? null);
        };

        self::assertGreaterThanOrEqual(3 * 3600, $tail(gmdate('Y-m-d H:i:s', $hoursAgo)), 'A run with no sign of work for three hours says so.');

        touch($this->liveDirectory . '/job-5.active', time() - 2);
        self::assertLessThan(60, $tail(gmdate('Y-m-d H:i:s', $hoursAgo)), 'A debug line two seconds ago is a sign of work.');

        touch($this->liveDirectory . '/job-5.active', $hoursAgo);
        self::assertLessThan(60, $tail(gmdate('Y-m-d H:i:s', time() - 5)), 'A change to the card\'s line five seconds ago is a sign of work.');
    }

    public function testMissingLiveFileWaitsForFirstOutput(): void
    {
        $this->taskJobRepository->method('getById')->willReturn(Result::successWithObject(
            self::assertSucceeded(TaskJob::fromRow(['id' => 5, 'task_key' => TaskKeys::of(ConvertToMkv::class), 'status' => 'running'])),
        ));
        // A run that has logged only debug lines has no live file yet, and its mark says it works.
        touch($this->liveDirectory . '/job-5.active', time() - 2);
        $response = $this->controller->taskLogTail(new Request('GET', '/ui/tasks/5/log-tail', routeParams: ['id' => 5]));
        self::assertSame(200, $response->getStatusCode());
        $data = self::responseData($response);
        self::assertTrue($data['waiting']);
        self::assertFalse($data['ended']);
        self::assertIsInt($data['lastActiveAge']);
        self::assertLessThan(60, $data['lastActiveAge']);
    }

    /** A finished run removed its live file, so the viewer can read the saved log at once. */
    public function testAFinishedRunWithNoLiveFileHasEnded(): void
    {
        $this->taskJobRepository->method('getById')->willReturn(Result::successWithObject(
            self::assertSucceeded(TaskJob::fromRow(['id' => 5, 'task_key' => TaskKeys::of(ConvertToMkv::class), 'status' => 'completed', 'latest_log_line' => 'Done'])),
        ));
        $data = self::responseData($this->controller->taskLogTail(new Request('GET', '/ui/tasks/5/log-tail', routeParams: ['id' => 5])));
        self::assertSame([true, false, true, '', null], [$data['terminal'], $data['waiting'], $data['ended'], $data['progress'], $data['lastActiveAge']]);
    }

    /** Asking for detail touches the running job's watch file, and asks a finished one nothing. */
    public function testDetailTouchesTheWatchFileOfARunningJobOnly(): void
    {
        $this->taskJobRepository->method('getById')->willReturnOnConsecutiveCalls(
            Result::successWithObject(self::assertSucceeded(TaskJob::fromRow(['id' => 5, 'task_key' => TaskKeys::of(ConvertToMkv::class), 'status' => 'running']))),
            Result::successWithObject(self::assertSucceeded(TaskJob::fromRow(['id' => 7, 'task_key' => TaskKeys::of(ConvertToMkv::class), 'status' => 'completed']))),
        );
        $this->controller->taskLogTail(new Request('GET', '/ui/tasks/5/log-tail', query: ['detail' => 1], routeParams: ['id' => 5]));
        $this->controller->taskLogTail(new Request('GET', '/ui/tasks/7/log-tail', query: ['detail' => 1], routeParams: ['id' => 7]));

        self::assertFileExists($this->liveDirectory . '/job-5.watch');
        self::assertFileDoesNotExist($this->liveDirectory . '/job-7.watch');
    }

    public function testFinalSavedRequestLoadsTheLogAfterATerminalState(): void
    {
        $this->taskJobRepository->method('getById')->willReturn(Result::successWithObject(
            self::assertSucceeded(TaskJob::fromRow(['id' => 5, 'task_key' => TaskKeys::of(ConvertToMkv::class), 'status' => 'completed_with_errors'])),
        ));
        $this->taskLogRepository->expects($this->once())->method('getJobLog')->with(5)
            ->willReturn(Result::successWithString('saved final output'));
        $response = $this->controller->taskLogTail(new Request(
            'GET',
            '/ui/tasks/5/log-tail',
            query: ['saved' => 1],
            routeParams: ['id' => 5],
        ));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('saved final output', self::responseData($response)['saved']);
    }

    public function testUnknownJobTailReturnsNotFound(): void
    {
        $this->taskJobRepository->method('getById')->willReturn(Result::fileNotFoundFailure('Task not found'));
        $response = $this->controller->taskLogTail(new Request('GET', '/ui/tasks/5/log-tail', routeParams: ['id' => 5]));
        self::assertSame(404, $response->getStatusCode());
        self::assertSame(
            ['ok' => false, 'error' => ['code' => 'not_found', 'message' => 'Task not found', 'meta' => []]],
            json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function testTemporaryDatabaseFailureKeepsTheLiveViewerRetryable(): void
    {
        $this->taskJobRepository->method('getById')->willReturn(Result::databaseFailure('Database unavailable'));
        $response = $this->controller->taskLogTail(new Request('GET', '/ui/tasks/5/log-tail', routeParams: ['id' => 5]));
        self::assertSame(503, $response->getStatusCode());
        self::assertSame(
            ['ok' => false, 'error' => ['code' => 'task_unavailable', 'message' => 'Task state unavailable', 'meta' => []]],
            json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    /** @return iterable<string, array{bool, string}> */
    public static function unavailableSavedLogs(): iterable
    {
        yield 'job log' => [false, 'Saved task log unavailable'];
        yield 'file logs' => [true, 'Saved file logs unavailable'];
    }

    #[DataProvider('unavailableSavedLogs')]
    public function testSavedLogFailuresKeepTheirExactResponse(bool $emptyJobLog, string $message): void
    {
        $this->taskJobRepository->method('getById')->willReturn(Result::successWithObject(
            self::assertSucceeded(TaskJob::fromRow(['id' => 5, 'task_key' => TaskKeys::of(ConvertToMkv::class), 'status' => 'completed'])),
        ));
        $this->taskLogRepository->method('getJobLog')->willReturn($emptyJobLog
            ? Result::successWithString('')
            : Result::databaseFailure('Saved log read refused.'));
        $this->taskLogRepository->method('getAvailableFileLogs')->willReturn(Result::databaseFailure('Saved file logs read refused.'));
        $response = $this->controller->taskLogTail(new Request('GET', '/ui/tasks/5/log-tail', ['saved' => 1], routeParams: ['id' => 5]));
        self::assertSame([503, ['ok' => false, 'error' => ['code' => 'log_unavailable', 'message' => $message, 'meta' => []]]], [
            $response->getStatusCode(), json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR),
        ]);
    }

    public function testTheFileTableRejectsAnInvalidJobIdWithItsExactBody(): void
    {
        $response = $this->controller->taskMonitorFilesPartial(new Request('GET', '/partials/task-monitor/0/files'));
        self::assertSame([200, '<div class="task-monitor-inner-error">Invalid task ID.</div>'], [$response->getStatusCode(), $response->getBody()]);
    }

    /** @return array<array-key, mixed> */
    private static function responseData(\App\Web\Http\Response $response): array
    {
        $payload = \App\Core\Utils\Json::decodeObjectOrEmpty($response->getBody());
        self::assertIsArray($payload['data']);
        return $payload['data'];
    }

    public function testTheLogModalStitchesTheJobLogAndSurfacesAFailedJobLookup(): void
    {
        $this->taskJobRepository->method('getById')->willReturn(Result::fileNotFoundFailure('No job 5.'));
        $this->taskLogRepository->method('getJobLog')->willReturn(Result::successWithString('raw output'));

        $data = $this->renderOf(fn() => $this->controller->taskLogPartial(
            new Request('GET', '/partials/task-log/5', routeParams: ['id' => '5']),
        ));

        self::assertSame(5, $data['jobId']);
        self::assertSame('No job 5.', $data['error']);
        self::assertSame([], $data['job']);
        self::assertSame('raw output', $data['jobRawOutput']);
    }

    public function testAnExplicitFileHistoryIdWinsOverTheMediaFileLookup(): void
    {
        $this->taskJobRepository->method('getById')->willReturn(Result::success('ok'));
        $this->taskLogRepository->method('getJobLog')->willReturn(Result::successWithString(''));
        $this->taskFileHistoryRepository->expects($this->once())
            ->method('getFileHistoryByIdForJob')
            ->with(5, 77)
            ->willReturn(Result::successWithArray(['id' => 77, 'media_file_id' => 900]));
        $this->taskFileHistoryRepository->expects($this->never())->method('getLatestFileHistoryForJobAndMediaFile');
        $this->taskLogRepository->method('getFileLog')->willReturn(Result::successWithString('per-file log'));

        $data = $this->renderOf(fn() => $this->controller->taskLogPartial(new Request(
            'GET',
            '/partials/task-log/5',
            // Both ids arrive together: the row link carries the history id, and the modal
            // it opens from still knows which media file the user clicked. Checked in the
            // other order, clicking one attempt of a retried file opened the latest one.
            query: ['file_history_id' => '77', 'media_file_id' => '900'],
            routeParams: ['id' => '5'],
        )));

        self::assertSame(['id' => 77, 'media_file_id' => 900], $data['selectedFileHistory']);
        self::assertSame(900, $data['selectedMediaFileId']);
        self::assertSame('per-file log', $data['fileRawOutput']);
    }

    /**
     * A per-file log can be attached to a *different* history row than the one the modal
     * resolved. A retry writes a new row. Without the fallback the modal opened on a file
     * that plainly had output and showed nothing.
     */
    public function testAnEmptyPerFileLogFallsBackToTheLatestLogForThatMediaFile(): void
    {
        $this->taskJobRepository->method('getById')->willReturn(Result::success('ok'));
        $this->taskLogRepository->method('getJobLog')->willReturn(Result::successWithString(''));
        $this->taskFileHistoryRepository->method('getLatestFileHistoryForJobAndMediaFile')
            ->willReturn(Result::successWithArray(['id' => 12, 'media_file_id' => 900]));
        $this->taskLogRepository->method('getFileLog')->willReturn(Result::successWithString('   '));
        $this->taskLogRepository->expects($this->once())
            ->method('getLatestFileLogForJobAndMediaFile')
            ->with(5, 900)
            ->willReturn(Result::successWithString('recovered log'));

        $data = $this->renderOf(fn() => $this->controller->taskLogPartial(new Request(
            'GET',
            '/partials/task-log/5',
            query: ['media_file_id' => '900'],
            routeParams: ['id' => '5'],
        )));

        self::assertSame('recovered log', $data['fileRawOutput']);
    }

    // Task monitor

    public function testTheMonitorRefusesAnInvalidJobId(): void
    {
        $this->viewRenderer->expects($this->never())->method('render');

        $response = $this->controller->taskMonitorPartial(new Request('GET', '/partials/task-monitor/0'));

        self::assertStringContainsString('Invalid task ID.', $response->getBody());
        self::assertSame([200, '<div class="modal-backdrop" data-modal-dismiss="taskMonitorCloseModal"><div class="modal-content task-monitor-inner-error">Invalid task ID.</div></div>'], [
            $response->getStatusCode(), $response->getBody(),
        ]);
    }

    /**
     * The monitor body has to be the one the dashboard button promised, so both ask the
     * same resolver. A system task with no per-file history gets the stage checklist.
     */
    public function testASystemJobWithNoFileHistoryOpensTheStageChecklist(): void
    {
        $job = $this->job(5, TaskKeys::scan('scan'), 'running');
        $this->taskJobRepository->method('getById')->willReturn(Result::successWithObject($job));
        $this->taskRegistry->method('get')->willReturn($this->definition('Library Scan', 'system'));
        $this->taskFileHistoryRepository->method('jobIdsWithFileHistory')->willReturn(Result::successWithArray([]));
        $this->taskLogRepository->method('jobIdsWithLogs')->willReturn(Result::successWithArray([]));
        $this->taskJobRepository->expects($this->once())->method('progressStages')->with(5)
            ->willReturn(Result::databaseFailure('no stages'));
        $this->taskFileHistoryRepository->expects($this->never())->method('getTabCountsForJob');

        $data = $this->renderOf(fn() => $this->controller->taskMonitorPartial(
            new Request('GET', '/partials/task-monitor/5', routeParams: ['id' => '5']),
        ));

        // One shell for both kinds of run; the mode decides its main column.
        self::assertSame('partials/task-monitor-modal.php', $this->renderedTemplate);
        self::assertSame(TaskMonitorMode::Stages, $data['mode']);
        self::assertInstanceOf(StageSnapshot::class, $data['snapshot']);
        self::assertNotSame('', $data['liveUrl'], 'A running stage-mode run subscribes to its progress.');
    }

    /**
     * The monitor hands Run Info the names of the rows a run's options hold, so a Set Episode
     * Order run reads each series by its series title and its order rather than the stored option.
     */
    public function testTheMonitorHandsRunInfoTheNamesOfTheRowsARunHolds(): void
    {
        $dir = $this->createTemporaryDirectory('task-monitor-record-names');
        $config = self::createStub(\App\Config\Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $logger = self::createStub(LoggerInterface::class);
        $main = new \App\Core\Database\MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, $logger);
        (new \App\Core\Database\Schema\CurrentSchema($main, new \App\Core\Database\Schema\SchemaDdlOperations($main, $logger)))->create();
        self::assertTrue((new \App\Core\Database\RuntimeDatabase($logger, $dir))->ensureAttached($main->getDb())->isSuccess());
        self::assertTrue($main->getDb()->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (12, 'Dragon Ball Super', '/tv/Dragon Ball Super', 'series', 'now', 'now')"));
        $factory = new \App\Core\Database\SqliteRunnerFactory();
        $controller = ($this->buildController)(new \App\Web\Repositories\RunInfoRecordNames($main, $logger, $factory, new \App\MediaServer\EpisodeOrders\KeptOrderRepository($main, $logger, $factory), new ResultHandler($logger)));
        $key = TaskKeys::of(\App\Tasks\System\SetEpisodeOrderSystemTask::class);
        $this->withRealDefinitions();
        $this->taskJobRepository->method('getById')->willReturn(Result::successWithObject($this->job(5, $key, 'completed', options: [\App\Tasks\System\SetEpisodeOrderSystemTask::OPTION_SERIES => ['12=order:tvdbDvd']])));
        $this->taskFileHistoryRepository->method('jobIdsWithFileHistory')->willReturn(Result::successWithArray([]));
        $this->taskLogRepository->method('jobIdsWithLogs')->willReturn(Result::successWithArray([]));
        $this->taskJobRepository->method('progressStages')->willReturn(Result::successWithObject(StageSnapshot::empty()));

        $data = $this->renderOf(fn() => $controller->taskMonitorPartial(new Request('GET', '/partials/task-monitor/5', routeParams: ['id' => '5'])));
        $main->getDb()->close();

        self::assertSame([\App\Tasks\System\SetEpisodeOrderSystemTask::OPTION_SERIES => ['Dragon Ball Super: TVDB DVD']], $data['recordNames']);
    }

    public function testAJobThatHasWrittenFileRowsOpensTheFileMonitor(): void
    {
        $job = $this->job(5, TaskKeys::scan('scan'), 'running');
        $this->taskJobRepository->method('getById')->willReturn(Result::successWithObject($job));
        $this->taskRegistry->method('get')->willReturn($this->definition('Library Scan', 'system'));
        $this->taskFileHistoryRepository->method('jobIdsWithFileHistory')->willReturn(Result::successWithArray([5]));
        $this->taskLogRepository->method('jobIdsWithLogs')->willReturn(Result::successWithArray([]));
        $this->taskJobRepository->method('progressStages')->willReturn(Result::successWithObject(StageSnapshot::empty()));
        $this->taskFileHistoryRepository->method('getTabCountsForJob')
            ->willReturn(Result::successWithArray(['all' => 3, 'changed' => 1, 'unchanged' => 2, 'skipped' => 0, 'failed' => 0]));

        $data = $this->renderOf(fn() => $this->controller->taskMonitorPartial(
            new Request('GET', '/partials/task-monitor/5', routeParams: ['id' => '5']),
        ));

        self::assertSame('partials/task-monitor-modal.php', $this->renderedTemplate);
        self::assertSame(TaskMonitorMode::Files, $data['mode']);
        self::assertSame(3, $this->row($data, 'tabCounts')['all'], 'The shell paints the tab counts before its first pull.');
    }

    /**
     * A Finder's monitor counts its related files under a tab of their own, so it asks the history
     * for them apart, and a task of any other kind asks for none.
     *
     */
    #[\PHPUnit\Framework\Attributes\TestWith([TaskResultProfile::Finder, true])]
    #[\PHPUnit\Framework\Attributes\TestWith([TaskResultProfile::Mutation, false])]
    public function testOnlyAFindersMonitorCountsItsRelatedFilesApart(TaskResultProfile $profile, bool $apart): void
    {
        $this->fileTableJob($this->job(5, TaskKeys::of(ConvertToMkv::class), 'completed'), failingCounts: true);
        $this->taskRegistry->method('get')->willReturn($this->definition('A Task', 'user', snapshot: TaskResultSnapshot::forProfile($profile)));
        $this->taskFileHistoryRepository->method('blockedCountsForJobs')->willReturn(Result::successWithArray([]));
        $this->taskFileHistoryRepository->method('getFileHistoryPageForJob')->willReturn(Result::successWithArray(['rows' => []]));
        $this->taskFileHistoryRepository->method('notReachedCountForJob')->willReturn(Result::successWithInt(0));
        $this->taskFileHistoryRepository->method('canceledWhileWorkingCountForJob')->willReturn(Result::successWithInt(0));
        $this->taskFileHistoryRepository->method('jobIdsWithFileHistory')->willReturn(Result::successWithArray([5]));
        $this->taskLogRepository->method('jobIdsWithLogs')->willReturn(Result::successWithArray([]));
        $this->taskJobRepository->method('progressStages')->willReturn(Result::successWithObject(StageSnapshot::empty()));
        $asked = [];
        $this->taskFileHistoryRepository->method('getTabCountsForJob')->willReturnCallback(static function (int $id, string $class, bool $relatedApart = false) use (&$asked): Result {
            $asked[] = $relatedApart;

            return Result::successWithArray(['all' => 1]);
        });

        $this->renderOf(fn() => $this->controller->taskMonitorPartial(
            new Request('GET', '/partials/task-monitor/5', routeParams: ['id' => '5']),
        ));

        self::assertSame([$apart], array_values(array_unique($asked)));
    }

    /** A dry run that Run for Real stopped hands its real runs to the footer of both monitor bodies. */
    public function testAStoppedDryRunHandsItsRealRunToTheFooter(): void
    {
        $this->fileTableJob($this->job(5, TaskKeys::of(ConvertToMkv::class), 'canceled', options: ['dry_run' => true]));
        $this->taskRegistry->method('get')->willReturn($this->definition('Convert to MKV', 'convert'));
        $this->taskFileHistoryRepository->method('jobIdsWithFileHistory')->willReturn(Result::successWithArray([5]));
        $this->taskLogRepository->method('jobIdsWithLogs')->willReturn(Result::successWithArray([]));
        $this->taskJobRepository->method('progressStages')->willReturn(Result::successWithObject(StageSnapshot::empty()));
        $this->taskFileHistoryRepository->method('getFileHistoryPageForJob')->willReturn(Result::successWithArray(['rows' => []]));
        $this->taskFileHistoryRepository->expects(self::atLeastOnce())->method('notReachedCountForJob')->with(5)->willReturn(Result::successWithInt(4));
        $this->taskFileHistoryRepository->method('canceledWhileWorkingCountForJob')->willReturn(Result::successWithInt(0));

        $shell = $this->renderOf(fn() => $this->controller->taskMonitorPartial(
            new Request('GET', '/partials/task-monitor/5', routeParams: ['id' => '5']),
        ));
        self::assertSame([61], $shell['realRunIds'] ?? null);
        self::assertSame(4, $shell['notReached'] ?? null, 'A canceled run says how many files it never reached.');

        $files = $this->renderOf(fn() => $this->controller->taskMonitorFilesPartial(
            new Request('GET', '/partials/task-monitor/5/files', routeParams: ['id' => '5']),
        ));
        self::assertSame([61], $files['realRunIds'] ?? null);
    }

    /** A finished dry run hands its real run to the footer too, so its footer opens it in place of Run for Real. */
    public function testAFinishedDryRunHandsItsRealRunToTheFooter(): void
    {
        $this->fileTableJob($this->job(5, TaskKeys::of(ConvertToMkv::class), 'completed', options: ['dry_run' => true]));
        $this->taskRegistry->method('get')->willReturn($this->definition('Convert to MKV', 'convert'));
        $this->taskFileHistoryRepository->method('jobIdsWithFileHistory')->willReturn(Result::successWithArray([5]));
        $this->taskLogRepository->method('jobIdsWithLogs')->willReturn(Result::successWithArray([]));
        $this->taskJobRepository->method('progressStages')->willReturn(Result::successWithObject(StageSnapshot::empty()));
        $this->taskFileHistoryRepository->method('getFileHistoryPageForJob')->willReturn(Result::successWithArray(['rows' => []]));

        $files = $this->renderOf(fn() => $this->controller->taskMonitorFilesPartial(
            new Request('GET', '/partials/task-monitor/5/files', routeParams: ['id' => '5']),
        ));
        self::assertSame([61], $files['realRunIds'] ?? null);
    }

    // Task monitor file table

    public function testFileRefreshCarriesTheStoredFinishForTheFooterDuration(): void
    {
        $this->fileTableJob(self::assertSucceeded(TaskJob::fromRow([
            'id' => 5,
            'task_key' => TaskKeys::of(ConvertToMkv::class),
            'status' => 'completed',
            'started_at' => '2026-09-22 12:01:00',
            'finished_at' => '2026-09-22 12:06:04',
        ])));
        $this->taskFileHistoryRepository->method('getFileHistoryPageForJob')
            ->willReturn(Result::successWithArray(['rows' => []]));
        $stages = StageSnapshot::fromJson('{"stages":[{"key":"reconcile","label":"Reconcile","state":"done"}],"tail":""}', $jsonProblem);
        $this->taskJobRepository->expects($this->once())->method('progressStages')->with(5)->willReturn(Result::successWithObject($stages));

        $data = $this->renderOf(fn() => $this->controller->taskMonitorFilesPartial(
            new Request('GET', '/partials/task-monitor/5/files', routeParams: ['id' => '5']),
        ));

        self::assertSame('2026-09-22T12:01:00+00:00', $data['startedAtIso']);
        self::assertSame('2026-09-22T12:06:04+00:00', $data['finishedAtIso']);
        self::assertSame($stages, $data['sideStages']);
    }

    /** A run past the no-op cutoff counts its cleared tabs from the job and says how long they were kept. */
    public function testAClearedRunsFilePullCountsItsClearedTabsFromTheJob(): void
    {
        $this->settingsConfig->method('settingBool')->willReturnMap([['tasks.prune.enabled', true]]);
        $this->settingsConfig->method('settingInt')->willReturnMap([['tasks.prune.noop_age_days', 30]]);
        $this->fileTableJob(self::assertSucceeded(TaskJob::fromRow([
            'id' => 5, 'task_key' => TaskKeys::of(ConvertToMkv::class), 'status' => 'completed',
            'finished_at' => '2020-01-01 00:00:00', 'result_total' => 10, 'result_evaluated' => 8, 'result_skipped' => 2,
        ])), failingCounts: true);
        $this->taskFileHistoryRepository->method('getTabCountsForJob')
            ->willReturn(Result::successWithArray(['all' => 3, 'changed' => 3, 'unchanged' => 0, 'skipped' => 0]));
        $this->taskFileHistoryRepository->method('getFileHistoryPageForJob')->willReturn(Result::successWithArray(['rows' => []]));
        $this->taskJobRepository->method('progressStages')->willReturn(Result::successWithObject(StageSnapshot::empty()));

        $data = $this->renderOf(fn() => $this->controller->taskMonitorFilesPartial(
            new Request('GET', '/partials/task-monitor/5/files', routeParams: ['id' => '5']),
        ));

        self::assertSame(['all' => 10, 'changed' => 3, 'unchanged' => 5, 'skipped' => 2], $data['tabCounts']);
        self::assertSame(30, $data['noopsClearedDays']);
    }

    /**
     * A running run that has not counted its files, or that went back to the queue and starts
     * again at none done, may still be finding them, so its file pull reads the checklist and,
     * while Find Files is on, shows none of the list the run is still writing.
     *
     * @return iterable<string, array{array<string, int|string>}>
     */
    public static function runsThatMayStillFindTheirFiles(): iterable
    {
        yield 'a run that has not counted its files' => [['percent' => 0, 'scope_file_count' => 0]];
        yield 'a run started from the command line, which starts at 5 percent' => [['percent' => 5, 'scope_file_count' => 0]];
        yield 'a run sent back to the queue, which starts again at none done' => [['percent' => 0, 'scope_file_count' => 10]];
    }

    /** @param array<string, int|string> $counts */
    #[DataProvider('runsThatMayStillFindTheirFiles')]
    public function testARunThatMayStillFindItsFilesShowsNoneOfItsListWhileItFindsThem(array $counts): void
    {
        $this->fileTableJob(self::assertSucceeded(TaskJob::fromRow(['id' => 5, 'task_key' => TaskKeys::of(ConvertToMkv::class), 'status' => 'running', 'started_at' => '2026-09-22 12:01:00'] + $counts)));
        $this->taskFileHistoryRepository->expects($this->never())->method('getFileHistoryPageForJob');
        $finding = StageSnapshot::fromJson('{"stages":[{"key":"find","label":"Find files","state":"active"}],"tail":""}', $jsonProblem);
        $this->taskJobRepository->expects($this->once())->method('progressStages')->with(5)->willReturn(Result::successWithObject($finding));

        $data = $this->renderOf(fn() => $this->controller->taskMonitorFilesPartial(
            new Request('GET', '/partials/task-monitor/5/files', routeParams: ['id' => '5']),
        ));

        self::assertTrue($data['findingFiles']);
        self::assertSame([], $data['files']);
        self::assertNull($data['sideStages']);
    }

    /**
     * A run that ended while it was finding its files again, after a first look that worked its
     * files, keeps the rows of that first look, so its Task Monitor shows them rather than an
     * empty list.
     */
    public function testAnEndedRunThatKeptRowsWhileFindingItsFilesShowsThem(): void
    {
        $this->fileTableJob(self::assertSucceeded(TaskJob::fromRow(['id' => 5, 'task_key' => TaskKeys::of(ConvertToMkv::class), 'status' => 'canceled', 'percent' => 0, 'scope_file_count' => 10, 'started_at' => '2026-09-22 12:01:00', 'finished_at' => '2026-09-22 12:09:00'])));
        $this->taskFileHistoryRepository->expects($this->once())->method('getFileHistoryPageForJob')
            ->willReturn(Result::successWithArray(['rows' => [], 'page' => 1, 'page_size' => 50, 'total' => 3, 'total_pages' => 1]));
        $finding = StageSnapshot::fromJson('{"stages":[{"key":"find","label":"Find files","state":"stopped"}],"tail":""}', $jsonProblem);
        $this->taskJobRepository->method('progressStages')->willReturn(Result::successWithObject($finding));
        $this->taskFileHistoryRepository->method('notReachedCountForJob')->willReturn(Result::successWithInt(0));
        $this->taskFileHistoryRepository->method('canceledWhileWorkingCountForJob')->willReturn(Result::successWithInt(0));

        $data = $this->renderOf(fn() => $this->controller->taskMonitorFilesPartial(
            new Request('GET', '/partials/task-monitor/5/files', routeParams: ['id' => '5']),
        ));

        self::assertTrue($data['findingFiles'], 'The run ended while it was finding files.');
        self::assertIsArray($data['paging']);
        self::assertSame(3, $data['paging']['total'] ?? null, 'Its kept rows are read.');
    }

    /**
     * The file pull of a running run that works its files leaves its Stages card to the live
     * updates and reads no checklist.
     */
    public function testARunningFileRefreshSendsNoStagesCard(): void
    {
        $this->fileTableJob(self::assertSucceeded(TaskJob::fromRow(['id' => 5, 'task_key' => TaskKeys::of(ConvertToMkv::class), 'status' => 'running', 'percent' => 40, 'scope_file_count' => 10, 'started_at' => '2026-09-22 12:01:00'])));
        $this->taskFileHistoryRepository->method('getFileHistoryPageForJob')
            ->willReturn(Result::successWithArray(['rows' => []]));
        $this->taskJobRepository->expects($this->never())->method('progressStages');

        $data = $this->renderOf(fn() => $this->controller->taskMonitorFilesPartial(
            new Request('GET', '/partials/task-monitor/5/files', routeParams: ['id' => '5']),
        ));

        self::assertNull($data['sideStages']);
    }

    /**
     * A running run's pull that asks for the Stages card, as the browser's pull does while push
     * is down, sends the stored checklist, so the card's line keeps up with the file list.
     */
    public function testARunningFileRefreshSendsTheStagesCardWhenThePullAsksForIt(): void
    {
        $this->fileTableJob(self::assertSucceeded(TaskJob::fromRow(['id' => 5, 'task_key' => TaskKeys::of(ConvertToMkv::class), 'status' => 'running', 'started_at' => '2026-09-22 12:01:00'])));
        $this->taskFileHistoryRepository->method('getFileHistoryPageForJob')
            ->willReturn(Result::successWithArray(['rows' => []]));
        $stages = StageSnapshot::empty();
        $this->taskJobRepository->expects($this->once())->method('progressStages')->with(5)->willReturn(Result::successWithObject($stages));

        $data = $this->renderOf(fn() => $this->controller->taskMonitorFilesPartial(
            new Request('GET', '/partials/task-monitor/5/files', ['stages' => '1'], routeParams: ['id' => '5']),
        ));

        self::assertSame($stages, $data['sideStages']);
    }

    public function testTheFileTableRefusesAnUnknownJobRatherThanFakingARunningOne(): void
    {
        $this->taskJobRepository->method('getById')->willReturn(Result::databaseFailure('gone'));
        $this->taskFileHistoryRepository->expects($this->never())->method('getFileHistoryPageForJob');

        $response = $this->controller->taskMonitorFilesPartial(
            new Request('GET', '/partials/task-monitor/5/files', routeParams: ['id' => '5']),
        );

        self::assertStringContainsString('Task not found.', $response->getBody());
        self::assertSame([200, '<div class="task-monitor-inner-error">Task not found.</div>'], [$response->getStatusCode(), $response->getBody()]);
    }

    public function testTheFileTableClampsThePageAndPageSizeItWasAsked(): void
    {
        $this->fileTableJob();
        $this->taskFileHistoryRepository->expects($this->once())
            ->method('getFileHistoryPageForJob')
            ->with(5, 1, 500, 'alien', TaskMonitorTab::Failed)
            ->willReturn(Result::successWithArray(['rows' => []]));

        $data = $this->renderOf(fn() => $this->controller->taskMonitorFilesPartial(new Request(
            'GET',
            '/partials/task-monitor/5/files',
            query: ['page' => '-3', 'page_size' => '9000', 'q' => '  alien  ', 'tab' => 'Failed'],
            routeParams: ['id' => '5'],
        )));
        $paging = $this->renderedArray('paging');

        // The clamped values travel back out in the paging block, because the view builds
        // its page buttons from them rather than from the raw query string.
        self::assertSame(1, $paging['page']);
        self::assertSame(500, $paging['page_size']);
        self::assertSame('alien', $paging['q']);
        self::assertSame(TaskMonitorTab::Failed, $data['tab']);
    }

    #[DataProvider('followLiveRequests')]
    public function testFollowingTargetsOnlyAnActiveJobsCurrentFile(string $status, int $follow, int $expectedId): void
    {
        $job = self::assertSucceeded(TaskJob::fromRow([
            'id' => 5, 'task_key' => TaskKeys::of(ConvertToMkv::class), 'status' => $status, 'current_media_file_id' => 703,
        ]));
        $this->taskJobRepository->method('getById')->willReturn(Result::successWithObject($job));
        $this->taskJobRepository->method('progressStages')->willReturn(Result::successWithObject(StageSnapshot::empty()));
        $this->taskJobRepository->method('retryIdsFor')->willReturn(Result::successWithArray([]));
        $this->taskJobRepository->method('ranAgainIdsFor')->willReturn(Result::successWithArray([]));
        $this->taskFileHistoryRepository->method('getTabCountsForJob')->willReturn(Result::successWithArray([]));
        $this->taskFileHistoryRepository->expects($this->once())->method('getFileHistoryPageForJob')
            ->with(5, 1, 25, '', TaskMonitorTab::All, $expectedId)
            ->willReturn(Result::successWithArray(['rows' => []]));
        $this->controller->taskMonitorFilesPartial(new Request(
            'GET',
            '/x',
            query: ['follow_live' => (string) $follow],
            routeParams: ['id' => '5'],
        ));
    }

    /** @return iterable<string, array{string, int, int}> */
    public static function followLiveRequests(): iterable
    {
        yield 'following' => ['running', 1, 703];
        yield 'paused' => ['running', 0, 0];
        yield 'finished' => ['completed', 1, 0];
    }

    /** A tab the monitor does not know opens All rather than an empty list. */
    public function testAnUnknownTabOpensAll(): void
    {
        $this->fileTableJob();
        $this->taskFileHistoryRepository->expects($this->once())
            ->method('getFileHistoryPageForJob')
            ->with(5, 1, 25, '', TaskMonitorTab::All)
            ->willReturn(Result::successWithArray(['rows' => []]));

        $data = $this->renderOf(fn() => $this->controller->taskMonitorFilesPartial(new Request(
            'GET',
            '/x',
            query: ['tab' => 'hide_completed'],
            routeParams: ['id' => '5'],
        )));

        self::assertSame(TaskMonitorTab::All, $data['tab']);
    }

    /**
     * The "open the log" control on a row is drawn from `has_file_log`, so a row whose log
     * was never captured has to come back false rather than absent. The view would offer
     * a modal that opens empty.
     */
    public function testEachFileRowIsToldWhetherItHasALogAndWhichIconToUse(): void
    {
        $this->taskJobRepository->method('getById')
            ->willReturn(Result::successWithObject($this->job(5, TaskKeys::of(ConvertToMkv::class), 'running', 40, scopeFileCount: 10)));
        $this->taskFileHistoryRepository->method('getTabCountsForJob')->willReturn(Result::successWithArray([]));
        $this->taskFileHistoryRepository->method('getFileHistoryPageForJob')->willReturn(Result::successWithArray([
            'rows' => [
                ['id' => 11, 'file_path' => '/media/a.mkv'],
                ['id' => 12, 'file_path' => '/media/b.srt', 'file_extension' => 'SRT'],
            ],
        ]));
        $this->taskLogRepository->method('getFileHistoryIdsWithLogs')->willReturn(Result::successWithArray([11]));
        $this->fileIconService->method('buildExtensionMap')->willReturn(['mkv' => 'video']);
        $this->fileIconService->method('resolveIconSpec')->willReturnCallback(
            static fn(string $ext): string => 'spec:' . $ext,
        );
        $this->fileIconService->method('renderIconHtml')->willReturnCallback(
            static fn(string $spec): string => '<i>' . $spec . '</i>',
        );

        $this->renderOf(fn() => $this->controller->taskMonitorFilesPartial(
            new Request('GET', '/x', routeParams: ['id' => '5']),
        ));
        $files = $this->renderedArray('files');
        $withLog = $this->row($files, 0);
        $withoutLog = $this->row($files, 1);

        self::assertTrue($withLog['has_file_log']);
        self::assertFalse($withoutLog['has_file_log']);
        self::assertSame('<i>spec:mkv</i>', $withLog['file_icon_html'], 'The extension came from the path.');
        self::assertSame('<i>spec:srt</i>', $withoutLog['file_icon_html'], 'A stored extension is lower-cased.');
    }

    /**
     * The database stores instants as naive UTC, and `Date.parse("Y-m-d H:i:s")` reads them
     * as *local* time. Which skewed the client-side ETA by the viewer's UTC offset on
     * every progress event. The browser gets an explicit-UTC ISO string instead.
     */
    public function testTheStartTimeReachesTheBrowserAsExplicitUtc(): void
    {
        $this->fileTableJob($this->job(5, 'a', 'running', 40, startedAt: '2026-08-31 14:05:09', scopeFileCount: 10));
        $this->taskFileHistoryRepository->method('getFileHistoryPageForJob')->willReturn(Result::successWithArray(['rows' => []]));

        $data = $this->renderOf(fn() => $this->controller->taskMonitorFilesPartial(
            new Request('GET', '/x', routeParams: ['id' => '5']),
        ));

        self::assertSame('2026-08-31T14:05:09+00:00', $data['startedAtIso']);
    }

    public function testAJobThatHasNotStartedCarriesNoStartTime(): void
    {
        $this->fileTableJob($this->job(5, 'a', 'queued', startedAt: null));
        $this->taskJobRepository->method('progressStages')->willReturn(Result::successWithObject(StageSnapshot::empty()));
        $this->taskFileHistoryRepository->method('getFileHistoryPageForJob')->willReturn(Result::successWithArray(['rows' => []]));

        self::assertSame('', $this->renderOf(fn() => $this->controller->taskMonitorFilesPartial(
            new Request('GET', '/x', routeParams: ['id' => '5']),
        ))['startedAtIso']);
    }

    public function testTheFileTableFallsBackToTheRequestedPagingWhenTheQueryFails(): void
    {
        $this->fileTableJob(failingCounts: true);
        $this->taskFileHistoryRepository->method('getFileHistoryPageForJob')->willReturn(Result::databaseFailure('locked'));
        $this->taskFileHistoryRepository->method('getTabCountsForJob')->willReturn(Result::databaseFailure('locked'));

        $data = $this->renderOf(fn() => $this->controller->taskMonitorFilesPartial(new Request(
            'GET',
            '/x',
            query: ['page' => '2', 'page_size' => '25'],
            routeParams: ['id' => '5'],
        )));

        self::assertSame([], $data['files']);
        $paging = $this->row($data, 'paging');
        self::assertSame(2, $paging['page']);
        self::assertSame(25, $paging['page_size']);
        self::assertSame(0, $paging['total']);
        self::assertSame([], $data['tabCounts']);
    }

    // Single-row swap

    /** @return iterable<string, array{array<string, string>}> */
    public static function unusableRowRoutes(): iterable
    {
        yield 'no job' => [['jobId' => '0', 'mediaFileId' => '9']];
        yield 'no media file' => [['jobId' => '5', 'mediaFileId' => '0']];
    }

    /**
     * The row endpoint answers a Mercure push, so its refusal has to be an empty body: any
     * error markup would be swapped into the table in place of the row.
     *
     * @param array<string, string> $routeParams
     */
    #[DataProvider('unusableRowRoutes')]
    public function testAnUnusableRowRequestSwapsNothingIn(array $routeParams): void
    {
        $this->taskFileHistoryRepository->expects($this->never())->method('getLatestFileHistoryForJobAndMediaFile');

        $response = $this->controller->taskMonitorRowPartial(new Request('GET', '/x', routeParams: $routeParams));

        self::assertSame('', $response->getBody());
    }

    public function testARowThatNoLongerExistsSwapsNothingIn(): void
    {
        $this->taskFileHistoryRepository->method('getLatestFileHistoryForJobAndMediaFile')
            ->willReturn(Result::successWithArray([]));

        $response = $this->controller->taskMonitorRowPartial(
            new Request('GET', '/x', routeParams: ['jobId' => '5', 'mediaFileId' => '9']),
        );

        self::assertSame('', $response->getBody());
    }

    public function testASwappedRowCarriesTheSameLogFlagAndIconAsTheFullRefresh(): void
    {
        $this->taskFileHistoryRepository->method('getLatestFileHistoryForJobAndMediaFile')
            ->willReturn(Result::successWithArray(['id' => 11, 'file_path' => '/media/a.mkv']));
        $this->taskLogRepository->method('getFileHistoryIdsWithLogs')->willReturn(Result::successWithArray([11]));
        $this->fileIconService->method('buildExtensionMap')->willReturn([]);
        $this->fileIconService->method('resolveIconSpec')->willReturnCallback(static fn(string $e): string => 'spec:' . $e);
        $this->fileIconService->method('renderIconHtml')->willReturnCallback(static fn(string $s): string => '<i>' . $s . '</i>');
        $this->taskJobRepository->method('getById')->willReturn(Result::successWithObject($this->job(5, TaskKeys::of(ConvertToMkv::class), 'running')));
        $this->taskRegistry->method('get')->willReturn($this->definition('Convert to MKV', 'user'));

        $data = $this->renderOf(fn() => $this->controller->taskMonitorRowPartial(
            new Request('GET', '/x', routeParams: ['jobId' => '5', 'mediaFileId' => '9']),
        ));

        $row = $this->row($data, 'row');
        self::assertTrue($row['has_file_log']);
        self::assertSame('<i>spec:mkv</i>', $row['file_icon_html']);
        self::assertSame(5, $data['jobId']);
        self::assertNotSame([], $data['definition']);
    }

    /** A row with a track record carries File History's verdict, so Restore is offered only where it can run. */
    public function testARowWithATrackRecordCarriesFileHistorysVerdict(): void
    {
        $this->taskFileHistoryRepository->method('getLatestFileHistoryForJobAndMediaFile')
            ->willReturn(Result::successWithArray(['id' => 11, 'media_file_id' => 9, 'file_path' => '/media/a.mkv', 'has_track_revert' => 1]));
        $this->taskLogRepository->method('getFileHistoryIdsWithLogs')->willReturn(Result::successWithArray([]));
        $this->taskJobRepository->method('getById')->willReturn(Result::successWithObject($this->job(5, TaskKeys::of(ConvertToMkv::class), 'completed')));
        $this->taskRegistry->method('get')->willReturn($this->definition('Edit Tracks', 'user'));
        $this->trackReverter->method('check')->willReturnCallback(
            static fn(int $versionId): \App\Tasks\TrackEdit\TrackRevertCheck => $versionId === 9
                ? \App\Tasks\TrackEdit\TrackRevertCheck::refused('The file has changed since this edit, so its track properties cannot be written back.')
                : \App\Tasks\TrackEdit\TrackRevertCheck::none(),
        );

        $data = $this->renderOf(fn() => $this->controller->taskMonitorRowPartial(
            new Request('GET', '/x', routeParams: ['jobId' => '5', 'mediaFileId' => '9']),
        ));

        self::assertSame('The file has changed since this edit, so its track properties cannot be written back.', $this->row($data, 'row')['track_revert_refusal']);
    }

    public function testASwappedRowReadsTheWordsItsRunStored(): void
    {
        $this->taskFileHistoryRepository->method('getLatestFileHistoryForJobAndMediaFile')
            ->willReturn(Result::successWithArray(['id' => 11, 'file_path' => '/media/a.mkv']));
        $this->taskLogRepository->method('getFileHistoryIdsWithLogs')->willReturn(Result::successWithArray([]));
        $this->fileIconService->method('buildExtensionMap')->willReturn([]);
        $ranWith = new TaskResultSnapshot(TaskResultProfile::Finder, TaskResultWording::forProfile(TaskResultProfile::Finder, resultWords: ['match' => 'Orphaned']));
        $this->taskJobRepository->method('getById')->willReturn(Result::successWithObject(self::assertSucceeded(TaskJob::fromRow([
            'id' => 5, 'task_key' => 'finder', 'status' => 'completed', 'result_snapshot_json' => json_encode($ranWith->toArray()),
        ]))));
        $this->taskRegistry->method('get')->willReturn($this->definition('Find files', 'user'));

        $data = $this->renderOf(fn() => $this->controller->taskMonitorRowPartial(
            new Request('GET', '/x', routeParams: ['jobId' => '5', 'mediaFileId' => '9']),
        ));

        $definition = $this->row($data, 'definition');
        self::assertSame('Find files', $definition['label']);
        self::assertSame('finder', $definition['result_profile']);
        self::assertEquals($ranWith->wording, TaskResultWording::fromDefinitionArray($definition));
    }

    // Path disclosure

    public function testThePathDisclosureShowsOnlyThePathsBeyondThePreview(): void
    {
        $this->taskJobRepository->method('getById')->willReturn(Result::successWithObject($this->job(
            5,
            TaskKeys::of(ConvertToMkv::class),
            'completed',
            targetPaths: ['/a', '/b', '/c', '/d', '/e'],
        )));

        $data = $this->renderOf(fn() => $this->controller->taskPathsPartial(new Request(
            'GET',
            '/partials/task-paths/5',
            body: ['expanded' => '1'],
            routeParams: ['id' => '5'],
        )));

        self::assertSame(['/d', '/e'], $data['paths']);
        self::assertTrue($data['pathsExpanded']);
        self::assertSame(5, $data['pathsJobId']);
    }

    public function testTheCollapsedDisclosureIsTheSameResponseWithoutTheFlag(): void
    {
        $this->taskJobRepository->method('getById')->willReturn(Result::successWithObject($this->job(
            5,
            TaskKeys::of(ConvertToMkv::class),
            'completed',
            targetPaths: ['/a', '/b', '/c', '/d'],
        )));

        self::assertFalse($this->renderOf(fn() => $this->controller->taskPathsPartial(
            new Request('GET', '/x', routeParams: ['id' => '5']),
        ))['pathsExpanded']);
    }

    public function testThePathDisclosureRendersNothingForAJobItCannotRead(): void
    {
        $this->taskJobRepository->method('getById')->willReturn(Result::databaseFailure('gone'));
        $this->viewRenderer->expects($this->never())->method('render');

        self::assertSame('', $this->controller->taskPathsPartial(
            new Request('GET', '/x', routeParams: ['id' => '5']),
        )->getBody());
    }

    public function testThePathDisclosureRendersNothingWithoutAJobId(): void
    {
        $this->viewRenderer->expects($this->never())->method('render');

        self::assertSame('', $this->controller->taskPathsPartial(new Request('GET', '/x'))->getBody());
    }

    // Dashboard page size

    /**
     * The dashboard POLLS with its current page_size, so persisting unconditionally turned
     * a read-only poll into a writer-lock contender on the shared jobs database. A real
     * source of slow-request spikes during webhook storms.
     */
    public function testAPollAtTheAlreadyPersistedPageSizeWritesNothing(): void
    {
        $this->dashboardQueries();
        $this->settingsConfig->method('getDatabaseSetting')->willReturn(50);
        $this->appSettingsRepository->expects($this->never())->method('upsertRaw');

        $data = $this->renderOf(fn() => $this->controller->taskDashboardPartial(
            new Request('GET', '/partials/task-dashboard', body: ['page_size' => '50']),
        ));

        self::assertSame(50, $data['pageSize']);
    }

    public function testAPreferenceWriteFailureStillRendersTheRequestedPageSize(): void
    {
        $this->dashboardQueries();
        $this->settingsConfig->method('getDatabaseSetting')->willReturn(50);
        $this->appSettingsRepository->expects($this->once())->method('upsertRaw')
            ->with('task_dashboard.page_size', '25')
            ->willReturn(Result::databaseFailure('Settings write refused.'));
        $data = $this->renderOf(function (): \App\Web\Http\Response {
            $response = $this->controller->taskDashboardPartial(new Request('GET', '/x', body: ['page_size' => '25']));
            self::assertSame([200, '<div>partials/task-dashboard-content.php</div>'], [$response->getStatusCode(), $response->getBody()]);
            return $response;
        });
        self::assertSame(25, $data['pageSize']);
    }

    public function testChangingThePageSizePersistsItOnce(): void
    {
        $this->dashboardQueries();
        $this->settingsConfig->method('getDatabaseSetting')->willReturn(50);
        $this->appSettingsRepository->expects($this->once())
            ->method('upsertRaw')
            ->with('task_dashboard.page_size', '25')
            ->willReturn(Result::successWithBool(true, 'saved'));

        self::assertSame(25, $this->renderOf(fn() => $this->controller->taskDashboardPartial(
            new Request('GET', '/x', body: ['page_size' => '25']),
        ))['pageSize']);
    }

    /** A new installation, with no page size stored, lists 25 tasks a page as the other paged lists do. */
    public function testAnInstallWithNoStoredPageSizeListsTwentyFiveTasks(): void
    {
        $this->dashboardQueries();
        $this->settingsConfig->method('getDatabaseSetting')->willReturn(null);
        $this->appSettingsRepository->expects($this->never())->method('upsertRaw');

        self::assertSame(25, $this->renderOf(fn() => $this->controller->taskDashboardPartial(
            new Request('GET', '/x'),
        ))['pageSize']);
    }

    public function testARequestWithNoPageSizeUsesThePersistedOne(): void
    {
        $this->dashboardQueries();
        $this->settingsConfig->method('getDatabaseSetting')->willReturn(75);
        $this->appSettingsRepository->expects($this->never())->method('upsertRaw');

        self::assertSame(75, $this->renderOf(fn() => $this->controller->taskDashboardPartial(
            new Request('GET', '/x'),
        ))['pageSize']);
    }

    public function testTheStatusFilterAllMeansNoStatusFilterAtAll(): void
    {
        $this->settingsConfig->method('getDatabaseSetting')->willReturn(null);
        $this->taskRegistry->method('all')->willReturn([]);
        $this->taskJobRepository->method('summarizeHistory')->willReturn(Result::successWithObject(new TaskHistorySummary()));
        $this->unfinished([]);
        $this->taskFileHistoryRepository->method('jobIdsWithFileHistory')->willReturn(Result::successWithArray([]));
        $this->taskLogRepository->method('jobIdsWithLogs')->willReturn(Result::successWithArray([]));
        $this->taskJobRepository->expects($this->once())->method('countHistory')
            ->with($this->callback(static fn(TaskHistoryFilter $filter): bool => [$filter->status, $filter->triggerSource, $filter->search, $filter->historySince] === [null, 'webhook', 'alien', null]))
            ->willReturn(Result::successWithInt(0));
        $this->taskJobRepository->method('listHistory')->willReturn(Result::successWithArray([]));

        $data = $this->renderOf(fn() => $this->controller->taskDashboardPartial(new Request('GET', '/x', body: [
            'status' => ' ALL ',
            'trigger_source' => ' webhook ',
            'search' => ' alien ',
            'date_range' => 'all',
        ])));

        self::assertSame('', $data['status']);
        self::assertSame('webhook', $data['source']);
        self::assertSame('alien', $data['search']);
    }

    public function testDashboardSearchResolvesFriendlyNamesForCountAndPage(): void
    {
        $definition = new TaskDefinition(
            key: TaskKeys::of(MoveFiles::class),
            className: 'MoveFiles',
            label: 'Move Files',
            description: '',
            canRunParallel: true,
            allowDuplicateWhileRunning: false,
            parallelLimit: 1,
            scope: 'user',
            optionsSchema: [],
            defaultOptions: [],
        );
        $this->taskRegistry->method('all')->willReturn([TaskKeys::of(MoveFiles::class) => $definition]);
        $this->settingsConfig->method('getDatabaseSetting')->willReturn(null);
        $byLabel = $this->callback(static fn(TaskHistoryFilter $filter): bool => $filter->search === 'move files' && $filter->matchingTaskKeys === [TaskKeys::of(MoveFiles::class)]);
        $this->taskJobRepository->expects($this->once())->method('countHistory')
            ->with($byLabel)
            ->willReturn(Result::successWithInt(0));
        $this->taskJobRepository->expects($this->once())->method('listHistory')
            ->with($byLabel, 25, 0)
            ->willReturn(Result::successWithArray([]));
        $this->taskJobRepository->method('summarizeHistory')->willReturn(Result::successWithObject(new TaskHistorySummary()));
        $this->unfinished([]);
        $this->taskFileHistoryRepository->method('jobIdsWithFileHistory')->willReturn(Result::successWithArray([]));
        $this->taskLogRepository->method('jobIdsWithLogs')->willReturn(Result::successWithArray([]));

        $data = $this->renderOf(fn() => $this->controller->taskDashboardPartial(new Request('GET', '/x', body: [
            'search' => 'move files',
            'date_range' => 'all',
        ])));

        // A run of a retired task shows its readable name, marked as retired.
        $retired = [];
        foreach (array_keys(TaskRegistry::RETIRED_KEYS) as $key) {
            $retired[$key] = (new TaskRegistry())->retiredName($key) . ' (Retired)';
        }
        self::assertSame('Ask Media Servers to Rescan (Retired)', $retired['3cde026f']);
        self::assertSame($retired + [TaskKeys::of(MoveFiles::class) => 'Move Files'], $data['taskLabels']);
    }

    public function testDashboardKeepsTheTypedClientPathWhileQueriesUseServerPaths(): void
    {
        $this->taskRegistry->method('all')->willReturn([]);
        $this->settingsConfig->method('getDatabaseSetting')->willReturn(null);
        $serverPath = $this->callback(static fn(TaskHistoryFilter $filter): bool => $filter->search === '/srv/library/media/Series/Coven Academy');
        $this->taskJobRepository->expects($this->once())->method('countHistory')->with($serverPath)->willReturn(Result::successWithInt(0));
        $this->taskJobRepository->expects($this->once())->method('listHistory')->with($serverPath, 25, 0)->willReturn(Result::successWithArray([]));
        $this->taskJobRepository->method('summarizeHistory')->willReturn(Result::successWithObject(new TaskHistorySummary()));
        $this->unfinished([]);
        $this->taskFileHistoryRepository->method('jobIdsWithFileHistory')->willReturn(Result::successWithArray([]));
        $this->taskLogRepository->method('jobIdsWithLogs')->willReturn(Result::successWithArray([]));

        $data = $this->renderOf(fn() => $this->controller->taskDashboardPartial(new Request('GET', '/x', body: [
            'search' => 'Z:\\Series\\Coven Academy',
            'date_range' => 'all',
        ])));

        self::assertSame('Z:\\Series\\Coven Academy', $data['search']);
    }

    /**
     * A page number past the end has to be pulled back rather than issuing an offset query
     * for rows that cannot exist. The history list came back blank with no way to get out
     * of it except reloading the page.
     */
    public function testAPageBeyondTheLastOneIsPulledBackToIt(): void
    {
        $this->settingsConfig->method('getDatabaseSetting')->willReturn(25);
        $this->taskRegistry->method('all')->willReturn([]);
        $this->taskJobRepository->method('summarizeHistory')->willReturn(Result::successWithObject(new TaskHistorySummary()));
        $this->unfinished([]);
        $this->taskFileHistoryRepository->method('jobIdsWithFileHistory')->willReturn(Result::successWithArray([]));
        $this->taskLogRepository->method('jobIdsWithLogs')->willReturn(Result::successWithArray([]));
        $this->taskJobRepository->method('countHistory')->willReturn(Result::successWithInt(30));
        $this->taskJobRepository->expects($this->once())->method('listHistory')
            ->with(self::anything(), 25, 25)
            ->willReturn(Result::successWithArray([]));

        $data = $this->renderOf(fn() => $this->controller->taskDashboardPartial(
            new Request('GET', '/x', body: ['page' => '99', 'date_range' => 'all']),
        ));

        self::assertSame(2, $data['page']);
        self::assertSame(2, $data['totalPages']);
        self::assertSame(30, $data['totalCount']);
    }

    // The review list

    /** The page keeps no review mode, so a stray review field stores nothing and the view gets no mode. */
    public function testAReviewFieldStoresNothing(): void
    {
        $this->dashboardQueries();
        $this->settingsConfig->method('getDatabaseSetting')->willReturn(null);
        $this->appSettingsRepository->expects($this->never())->method('upsertRaw');

        $data = $this->renderOf(fn() => $this->controller->taskDashboardPartial(new Request('GET', '/x', body: ['review' => '1'])));

        self::assertArrayNotHasKey('reviewMode', $data);
    }

    /** The error filters hide reviewed runs until the request asks to show them. */
    public function testShowReviewedReachesTheFilterAndTheView(): void
    {
        $this->taskRegistry->method('all')->willReturn([]);
        $this->settingsConfig->method('getDatabaseSetting')->willReturn(null);
        $this->taskJobRepository->expects($this->once())->method('countHistory')
            ->with($this->callback(static fn(TaskHistoryFilter $filter): bool => $filter->showReviewed && !$filter->hidesReviewed()))
            ->willReturn(Result::successWithInt(0));
        $this->taskJobRepository->method('listHistory')->willReturn(Result::successWithArray([]));
        $this->taskJobRepository->method('summarizeHistory')->willReturn(Result::successWithObject(new TaskHistorySummary()));
        $this->unfinished([]);

        $data = $this->renderOf(fn() => $this->controller->taskDashboardPartial(new Request('GET', '/x', body: ['status' => 'errors', 'show_reviewed' => '1'])));

        self::assertTrue($data['showReviewed']);
    }

    // Helpers

    /** @var array<string, mixed> */
    private array $rendered = [];

    /** @var array<int, int> What the staged repository answers, by job id. */
    private array $stagedCounts = [];

    /** @var list<int> The runs the dashboard asked the staged repository about. */
    private array $stagedCountsAskedFor = [];
    private string $renderedTemplate = '';

    /**
     * Run one action with the view renderer recording instead of rendering, and hand back
     * the data the controller passed to the template.
     *
     * @param callable():mixed $action
     * @return array<string, mixed>
     */
    private function renderOf(callable $action): array
    {
        $this->viewRenderer->method('render')->willReturnCallback(
            function (string $template, array $data = []): string {
                /** @var array<string, mixed> $data */
                $this->renderedTemplate = $template;
                $this->rendered = $data;

                return '<div>' . $template . '</div>';
            },
        );
        $action();

        return $this->rendered;
    }

    /**
     * One key of the recorded view data, narrowed to an array. Everything read this way is
     * a list the view iterates, so a non-array answer is itself the failure.
     *
     * @return array<mixed>
     */
    private function renderedArray(string $key): array
    {
        $value = $this->rendered[$key] ?? null;
        self::assertIsArray($value, $key . ' should be an array.');

        return $value;
    }

    /**
     * One row out of a recorded list, narrowed the same way.
     *
     * @param array<mixed> $rows
     * @return array<string, mixed>
     */
    private function row(array $rows, int|string $index): array
    {
        $value = $rows[$index] ?? null;
        self::assertIsArray($value, 'row ' . $index . ' should be an array.');

        /** @var array<string, mixed> $value */
        return $value;
    }

    /** @return list<array<string, mixed>> */
    private function cards(Response $response): array
    {
        /** @var array{cards: list<array<string, mixed>>} $body */
        $body = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        return $body['cards'];
    }

    private function onlyRunning(TaskJob $job): void
    {
        $this->unfinished([$job]);
    }

    /** @param list<TaskJob> $jobs */
    private function activeJobs(array $jobs): void
    {
        $this->unfinished($jobs);
    }

    /**
     * Answers the two reads of the runs a page shows as the repository would from these runs:
     * the runs that do not wait for their start time, and the runs that do, soonest first.
     *
     * @param list<TaskJob> $jobs
     */
    private function unfinished(array $jobs): void
    {
        $now = time();
        $waits = array_values(array_filter($jobs, static fn(TaskJob $job): bool => StartTimeWait::holds($job, $now)));
        usort($waits, static fn(TaskJob $a, TaskJob $b): int => [$a->notBefore, $a->id] <=> [$b->notBefore, $b->id]);
        $this->taskJobRepository->method('listRunsDueNow')->willReturn(Result::successWithArray(StartTimeWait::withoutWaits($jobs, $now)));
        $this->taskJobRepository->method('listStartTimeWaits')->willReturn(Result::successWithArray($waits));
    }

    /**
     * {@see self::unfinished()} with the runs each unfinished status holds, in the order of the
     * statuses, so a run listed under two statuses is listed twice, as a status that changes
     * between two reads would list it.
     *
     * @param callable(?string): Result<list<TaskJob>> $byStatus
     */
    private function unfinishedByStatus(callable $byStatus): void
    {
        $jobs = [];
        foreach (JobLifecycle::cases() as $status) {
            if ($status->isUnfinished()) {
                /** @var list<TaskJob> $listed */
                $listed = $byStatus($status->value)->getValue();
                array_push($jobs, ...$listed);
            }
        }
        $this->unfinished($jobs);
    }

    /** @param array<string, mixed> $row */
    private function latestCompletedScan(array $row): void
    {
        $this->taskJobRepository->method('latestCompletedScanJob')->willReturn(Result::successWithArray($row));
    }

    private function fileTableJob(?TaskJob $job = null, bool $failingCounts = false): void
    {
        $this->taskJobRepository->method('getById')
            ->willReturn(Result::successWithObject($job ?? $this->job(5, TaskKeys::of(ConvertToMkv::class), 'running', 40, scopeFileCount: 10)));
        if (!$failingCounts) {
            $this->taskFileHistoryRepository->method('getTabCountsForJob')->willReturn(Result::successWithArray([]));
        }
        $this->taskLogRepository->method('getFileHistoryIdsWithLogs')->willReturn(Result::successWithArray([]));
        $this->fileIconService->method('buildExtensionMap')->willReturn([]);
        $this->fileIconService->method('resolveIconSpec')->willReturn('spec');
        $this->fileIconService->method('renderIconHtml')->willReturn('<i></i>');
    }

    /** The five collaborators the dashboard render always touches, all answering empty. */
    /** Each listed run's files waiting in Staged files reach the view, from one grouped read. */
    public function testTheDashboardGetsEachListedRunsStagedCount(): void
    {
        $this->taskRegistry->method('all')->willReturn([]);
        $this->taskJobRepository->method('countHistory')->willReturn(Result::successWithInt(2));
        $this->taskJobRepository->method('listHistory')->willReturn(Result::successWithArray([
            $this->job(12, TaskKeys::of(SplitMultiEpisodeFile::class), 'completed'),
            $this->job(13, TaskKeys::of(ConvertToMp4::class), 'completed'),
        ]));
        $this->taskJobRepository->method('summarizeHistory')->willReturn(Result::successWithObject(new TaskHistorySummary()));
        $this->unfinished([]);
        $this->taskFileHistoryRepository->method('jobIdsWithFileHistory')->willReturn(Result::successWithArray([]));
        $this->taskLogRepository->method('jobIdsWithLogs')->willReturn(Result::successWithArray([]));
        $this->settingsConfig->method('getDatabaseSetting')->willReturn(50);
        $this->stagedCounts = [12 => 3];

        $data = $this->renderOf(fn() => $this->controller->taskDashboardPartial(new Request('GET', '/partials/task-dashboard')));

        self::assertSame([12, 13], $this->stagedCountsAskedFor);
        self::assertSame([12 => 3], $data['stagedCounts']);
    }

    /** The dashboard counts the blocked files of its finished runs, one read for each task on the page. */
    public function testTheDashboardCountsBlockedFilesOncePerTask(): void
    {
        $row = static fn(int $id, string $task, int $skipped, int $evaluated, int $changed, string $status = 'completed'): TaskJob => self::assertSucceeded(TaskJob::fromRow([
            'id' => $id, 'task_key' => TaskKeys::of($task), 'status' => $status, 'updated_at' => '2026-10-16 10:00:00',
            'result_skipped' => $skipped, 'result_evaluated' => $evaluated, 'result_changed' => $changed,
        ]));
        $this->taskRegistry->method('all')->willReturn([]);
        $this->taskRegistry->method('get')->willReturnCallback(static fn(string $key): ?TaskDefinition => (new TaskRegistry())->get($key));
        $this->taskJobRepository->method('countHistory')->willReturn(Result::successWithInt(5));
        $this->taskJobRepository->method('listHistory')->willReturn(Result::successWithArray([
            $row(12, ConvertToMp4::class, 1, 4, 4),
            $row(13, SplitMultiEpisodeFile::class, 0, 2, 1),
            $row(14, ConvertToMp4::class, 2, 0, 0),
            $row(15, ConvertToMp4::class, 0, 3, 3),
            $row(16, ConvertToMp4::class, 2, 0, 0, 'running'),
        ]));
        $this->taskJobRepository->method('summarizeHistory')->willReturn(Result::successWithObject(new TaskHistorySummary()));
        $this->unfinished([]);
        $this->taskFileHistoryRepository->method('jobIdsWithFileHistory')->willReturn(Result::successWithArray([]));
        $this->taskLogRepository->method('jobIdsWithLogs')->willReturn(Result::successWithArray([]));
        $this->settingsConfig->method('getDatabaseSetting')->willReturn(50);
        $asked = [];
        $this->taskFileHistoryRepository->method('blockedCountsForJobs')->willReturnCallback(static function (array $jobIds, string $taskClass) use (&$asked): Result {
            $asked[$taskClass] = $jobIds;
            return $taskClass === ConvertToMp4::class ? Result::successWithArray([14 => new BlockedFileCounts(2)]) : Result::databaseFailure('locked');
        });

        // Only the finished runs that skipped files are asked for what waited, in one read.
        $this->taskFileHistoryRepository->expects($this->once())->method('waitingInStagedFilesForJobs')->with([12, 14])
            ->willReturn(Result::successWithArray([14 => ['Convert to MKV' => 2]]));

        $data = $this->renderOf(fn() => $this->controller->taskDashboardPartial(new Request('GET', '/partials/task-dashboard')));

        self::assertSame([14 => ['Convert to MKV' => 2]], $data['waitingCounts']);
        self::assertSame([ConvertToMp4::class => [12, 14], SplitMultiEpisodeFile::class => [13]], $asked);
        self::assertEquals([14 => new BlockedFileCounts(2)], $data['blockedCounts']);
    }

    /** Only the error runs whose message is the count sentence get a reason, all from one grouped read. */
    public function testTheDashboardReadsFailureReasonsOnceForTheCountSentenceRows(): void
    {
        $row = static fn(int $id, string $status, string $message, bool $isCount = true): TaskJob => self::assertSucceeded(TaskJob::fromRow([
            'id' => $id, 'task_key' => TaskKeys::of(RemoveNonEnglishSubtitles::class), 'status' => $status, 'error_message' => $message,
            'message_is_failure_count' => $isCount ? 1 : 0, 'updated_at' => '2026-10-16 10:00:00',
        ]));
        $this->taskRegistry->method('all')->willReturn([]);
        $this->taskJobRepository->method('countHistory')->willReturn(Result::successWithInt(4));
        $this->taskJobRepository->method('listHistory')->willReturn(Result::successWithArray([
            $row(21, 'completed_with_errors', 'Finished with 1 error(s) (0 checked of 1).'),
            $row(22, 'failed', '2 files failed (0 checked of 2).'),
            $row(23, 'failed', 'ffmpeg exited with code 1', false),
            $row(24, 'completed', 'Finished with 1 error(s) (0 checked of 1).'),
        ]));
        $this->taskJobRepository->method('summarizeHistory')->willReturn(Result::successWithObject(new TaskHistorySummary()));
        $this->unfinished([]);
        $this->taskFileHistoryRepository->method('jobIdsWithFileHistory')->willReturn(Result::successWithArray([]));
        $this->taskFileHistoryRepository->expects($this->once())->method('getFailureGroupsForJobs')->with([21, 22])
            ->willReturn(Result::successWithArray([21 => [['reason' => 'Command timed out after 10s', 'count' => 1, 'folder' => '']]]));
        $this->taskLogRepository->method('jobIdsWithLogs')->willReturn(Result::successWithArray([]));
        $this->settingsConfig->method('getDatabaseSetting')->willReturn(50);

        $data = $this->renderOf(fn() => $this->controller->taskDashboardPartial(new Request('GET', '/partials/task-dashboard')));

        self::assertInstanceOf(TaskFailureReasons::class, $data['failureReasons']);
        self::assertSame('Command timed out after 10s', $data['failureReasons']->describe(21));
        self::assertNull($data['failureReasons']->describe(22));
    }

    private function dashboardQueries(): void
    {
        $this->taskRegistry->method('all')->willReturn([]);
        $this->taskJobRepository->method('countHistory')->willReturn(Result::successWithInt(0));
        $this->taskJobRepository->method('listHistory')->willReturn(Result::successWithArray([]));
        $this->taskJobRepository->method('summarizeHistory')->willReturn(Result::successWithObject(new TaskHistorySummary()));
        $this->unfinished([]);
        $this->taskFileHistoryRepository->method('jobIdsWithFileHistory')->willReturn(Result::successWithArray([]));
        $this->taskLogRepository->method('jobIdsWithLogs')->willReturn(Result::successWithArray([]));
    }

    /**
     * @param list<string> $targetPaths
     * @param array<string, mixed> $options
     */
    private function job(
        int $id,
        string $taskKey,
        string $status,
        int $percent = 0,
        array $targetPaths = ['/media/library'],
        ?string $latestLogLine = null,
        ?string $cancelRequestedAt = null,
        array $options = [],
        ?string $startedAt = '2026-08-31 10:00:00',
        ?string $notBefore = null,
        int $scopeFileCount = 0,
    ): TaskJob {
        return new TaskJob(
            $id,
            $taskKey,
            $status,
            $percent,
            $targetPaths,
            'manual',
            $latestLogLine,
            null,
            0,
            0,
            0,
            0,
            0,
            $options,
            [],
            null,
            $cancelRequestedAt,
            null,
            '2026-08-31 09:59:00',
            $startedAt,
            null,
            '2026-08-31 09:59:00',
            '2026-08-31 09:59:00',
            notBefore: $notBefore,
            scopeFileCount: $scopeFileCount,
        );
    }

    /** @param array<string, mixed> $options */
    private function preset(int $id, string $taskKey, string $name, array $options = []): TaskPreset
    {
        return self::assertSucceeded(TaskPreset::fromRow([
            'id'           => $id,
            'preset_name'  => $name,
            'task_key'      => $taskKey,
            'options_json' => json_encode($options, JSON_THROW_ON_ERROR),
            'created_at'   => '2026-10-01 10:00:00',
            'updated_at'   => '2026-10-01 10:00:00',
        ]));
    }

    /** @return Stub&TaskDefinition */
    private function definition(string $label, string $scope, string $icon = 'fa-gear', ?TaskResultSnapshot $snapshot = null): TaskDefinition
    {
        $definition = self::createStub(TaskDefinition::class);
        $definition->method('getResultSnapshot')->willReturn($snapshot ?? TaskResultSnapshot::forProfile(TaskResultProfile::Mutation));
        $definition->method('getLabel')->willReturn($label);
        $definition->method('getScope')->willReturn($scope);
        $definition->method('getIcon')->willReturn($icon);
        $definition->method('toArray')->willReturn(['id' => 'x', 'label' => $label]);

        return $definition;
    }

    /** The registry answers with the real definitions, so a scan job reads its own preset. */
    private function withRealDefinitions(): void
    {
        $registry = new TaskRegistry();
        $this->taskRegistry->method('get')->willReturnCallback(static fn(string $key): ?TaskDefinition => $registry->get($key));
    }
}
