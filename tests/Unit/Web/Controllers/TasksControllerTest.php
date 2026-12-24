<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\AppSettingsRepository;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Process\SessionMembers;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Libraries\LibraryRepository;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureSettings;
use App\Tasks\Execution\History\TaskFileHistoryRepository;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\Support\StoppedRunEvent;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskLifecycleService;
use App\Tasks\Execution\TaskPresetEditor;
use App\Tasks\Execution\TaskPresetOptionsValidator;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskPresetTransfer;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\JobFolderProgressRepository;
use App\Tasks\Jobs\ReviewSource;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Results\TaskResultRepository;
use App\Tasks\TrackEdit\Recipe\V2\TrackCustomRuleParser;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Parser;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\User\Convert\ConvertToMkv;
use App\Tasks\User\Manage\RenameFiles;
use App\Tasks\User\Rename\RenameUndoLauncher;
use App\Web\Controllers\TasksController;
use App\Web\Http\Request;
use App\Web\Presenters\TaskDefinitionPresenter;
use App\Web\Security\CsrfService;
use App\Web\Services\PinnedTasks\PinnedTaskService;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FileRowLookup;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\BuildsStoppedRunLogs;
use Tests\Support\Tasks\TaskKeys;

/**
 * Controller-level tests for the launch/cancel/retry surface. The controller and the
 * live TaskLifecycleService are tested TOGETHER: cancel/retry are driven through a REAL
 * TaskLifecycleService (its repos mocked), so a passing test proves both that the
 * controller shapes the HTTP response correctly AND that the lifecycle drives the right
 * repository transition. launch delegates straight to TaskHandler, which is mocked.
 */
#[AllowMockObjectsWithoutExpectations]
final class TasksControllerTest extends TestCase
{
    use BuildsStoppedRunLogs;
    use \Tests\Support\Temp\CreatesTemporaryDirectories;
    use \Tests\Support\Tasks\CreatesHistoryFilterResolver;

    use \Tests\Support\AssertsResults;

    private TaskHandler&MockObject $taskHandler;
    private TaskJobRepository&Stub $jobRepo;
    private TaskJobLifecycleRepository&MockObject $lifecycleRepo;
    /** Set by a test that exercises the failed-file retry, else a stub answers. */
    private ?TaskFileHistoryRepository $fileHistoryRepo = null;
    /** Set by an Undo rename test, else stubs answer. */
    private ?TaskResultRepository $undoResults = null;
    private ?MediaFileRepository $undoFiles = null;
    /** Set by a test that reads a run's paths, else a stub answers. */
    private ?MediaFileRepository $pathFiles = null;
    private CsrfService&Stub $csrf;
    /** Set by a test that reads a rendered page, else a stub answers. */
    private ?ViewRenderer $viewRenderer = null;
    private ?\App\Tasks\Execution\DryRunFoundFiles $foundFiles = null;

    protected function setUp(): void
    {
        $this->taskHandler = $this->createMock(TaskHandler::class);
        $this->jobRepo = self::createStub(TaskJobRepository::class);
        $this->jobRepo->method('setReviewed')->willReturn(Result::successWithInt(0));
        // No dry run here has a real run yet, so Run for Real launches one.
        $this->jobRepo->method('realRunIdsOf')->willReturn(Result::successWithArray([]));
        $this->lifecycleRepo = $this->createMock(TaskJobLifecycleRepository::class);
        $this->csrf = self::createStub(CsrfService::class);
    }

    private function controller(): TasksController
    {
        $mercure = self::createStub(MercurePublisher::class);
        $mercure->method('publishJobQueued')->willReturn(Result::success());
        // Result is final, so every publish the controller makes needs a real one back.
        $mercure->method('publishJobsMutated')->willReturn(Result::success());

        // The live lifecycle service. The same TaskHandler + jobRepo instances the
        // controller holds, so cancel/retry route through real orchestration.
        $lifecycle = new TaskLifecycleService(
            $this->taskHandler,
            $this->jobRepo,
            $this->lifecycleRepo,
            $mercure,
            self::createStub(ResultHandler::class),
            self::createStub(LoggerInterface::class),
            $this->fileHistoryRepo ?? self::createStub(TaskFileHistoryRepository::class),
            new SessionMembers(),
            new TaskRegistry(),
            self::stoppedRunLog(),
            self::createStub(StoppedRunEvent::class),
            self::noProviderLaneStates(),
        );

        return new TasksController(
            $this->taskHandler,
            $lifecycle,
            $this->jobRepo,
            self::createStub(TaskPresetRepository::class),
            self::createStub(TaskRegistry::class),
            // final classes. Construct real instances (unused by launch/cancel/retry).
            new TaskDefinitionPresenter(RunOptionsFactory::with([])),
            self::createStub(ResultHandler::class),
            $this->csrf,
            $this->viewRenderer ?? self::createStub(ViewRenderer::class),
            self::createStub(LibraryRepository::class),
            self::createStub(LoggerInterface::class),
            $mercure,
            new MercureSettings('', null, null, false),
            new PinnedTaskService(self::createStub(AppSettingsRepository::class), self::createStub(TaskRegistry::class), self::createStub(ResultHandler::class)),
            new RenameUndoLauncher(
                $this->jobRepo,
                $this->undoResults ?? self::createStub(TaskResultRepository::class),
                $this->undoFiles ?? self::createStub(MediaFileRepository::class),
                $this->taskHandler,
                self::createStub(ResultHandler::class),
                self::createStub(LoggerInterface::class),
                new TaskRegistry(),
                new \App\Tasks\User\Rename\MoveBackPlan(
                    $this->undoResults ?? self::createStub(TaskResultRepository::class),
                    $this->undoFiles ?? self::createStub(MediaFileRepository::class),
                    self::createStub(\App\Tasks\Batch\Processors\StoppedMoveLibraryRows::class),
                    new \App\Tasks\Batch\Progress\TaskRowMutationDispatcher(self::createStub(\App\Realtime\Mercure\MercurePublisher::class), self::createStub(ResultHandler::class)),
                    self::createStub(ResultHandler::class),
                    self::createStub(LoggerInterface::class),
                    $this->jobRepo,
                ),
            ),
            $this->historyFilterResolver(self::createStub(TaskRegistry::class)),
            self::createStub(JobFolderProgressRepository::class),
            new TaskPresetEditor(self::createStub(TaskPresetRepository::class), self::createStub(TaskRegistry::class), new LaunchOptionSanitizer(self::createStub(LoggerInterface::class)), self::createStub(ResultHandler::class), self::createStub(\App\Config\Cli\RunOptions::class)),
            self::taskPresetTransfer(),
            new \App\Web\Services\ExportedViewFiles($this->jobRepo, self::createStub(TaskRegistry::class), self::createStub(ResultHandler::class)),
            $this->pathFiles ?? self::createStub(MediaFileRepository::class),
            new \App\Tasks\System\ViewExport\ViewCsvFileSweeper(self::createStub(\App\Core\Database\MainDatabase::class), new \App\Core\Database\SqliteRunnerFactory(), self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class)),
            new \App\Tasks\Execution\EditDryRunOptions($this->jobRepo, new TaskRegistry(), $lifecycle, $this->pathFiles ?? self::createStub(MediaFileRepository::class), self::createStub(TaskPresetRepository::class), self::createStub(ResultHandler::class), new \App\Core\Files\UnreachableRootGuard(new \Tests\Support\Logging\SpyLogger(), new \Tests\Support\Clock\SettableMonotonicClock(), new \Tests\Support\Files\InProcessDiskQuestions(), new \App\Core\Files\MountTable(sys_get_temp_dir() . '/tabularr-no-such-mounts-file'))),
            self::createStub(\App\Tasks\Staging\StagedOutputNotifier::class),
            $this->foundFiles,
        );
    }

    /** Download CSV is a link the browser follows, so a deleted file answers in a page of the app. */
    public function testAnExportWithNoFileIsAPageOfTheApp(): void
    {
        $this->jobRepo->method('getById')->willReturn(Result::fileNotFoundFailure('no run'));
        $rendered = [];
        $this->viewRenderer = self::createStub(ViewRenderer::class);
        $this->viewRenderer->method('render')->willReturnCallback(static function (string $view, array $data) use (&$rendered): string {
            $rendered = ['view' => $view] + $data;

            return '<page>';
        });

        $response = $this->controller()->exportDownload((new Request('GET', '/ui/tasks/12/export', [], ['accept' => 'text/html,*/*']))->withRouteParams(['id' => '12']));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('<page>', $response->getBody());
        self::assertStringStartsWith('text/html', $response->getHeaders()['Content-Type'] ?? '');
        self::assertSame('layout.php', $rendered['view'] ?? null);
        self::assertIsString($rendered['contentHtml'] ?? null);
        self::assertStringContainsString('Run 12 saved no CSV file, or its file was deleted.', str_replace('&nbsp;', ' ', $rendered['contentHtml']));

        $json = $this->controller()->exportDownload((new Request('GET', '/ui/tasks/12/export', [], ['accept' => 'application/json']))->withRouteParams(['id' => '12']));
        self::assertSame(404, $json->getStatusCode());
        self::assertStringContainsString('"not_found"', $json->getBody());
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
     * @param array<string, mixed> $routeParams
     */
    private function request(array $body = [], array $routeParams = []): Request
    {
        return new Request('POST', '/tasks', [], [], $body, $routeParams); // @phpstan-ignore mercure.hardcodedTopic
    }

    /** @param list<string> $targetPaths */
    private function terminalJob(array $targetPaths = ['/library/A']): TaskJob
    {
        return new TaskJob(
            7,
            TaskKeys::of(ConvertToMkv::class),
            'completed',
            100,
            $targetPaths,
            'manual',
            null,
            null,
            0,
            0,
            0,
            0,
            0,
            [],
            [],
            0,
            null,
            null,
            'now',
            null,
            null,
            'now',
            'now',
        );
    }

    // launch

    public function testRunForRealLaunchesTheDryRunsOptionsWithDryRunDisabled(): void
    {
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject(self::assertSucceeded(TaskJob::fromRow([
            'id' => 7,
            'task_key' => TaskKeys::of(ConvertToMkv::class),
            'status' => 'completed',
            'trigger_source' => 'manual',
            'target_paths_json' => '["/library/A"]',
            'options_json' => '{"dry_run":true,"update_version_tag":0}',
        ]))));
        $this->taskHandler->expects($this->once())->method('launch')->with(self::callback(static function (array $input): bool {
            return $input['options'] === ['dry_run' => false, 'update_version_tag' => 0]
                && $input['target_paths'] === ['/library/A'];
        }))->willReturn(Result::successWithArray(['job_id' => 99]));

        $response = $this->controller()->runForReal($this->request(routeParams: ['id' => '7']));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"job_id":99', $response->getBody());
    }

    /**
     * Edit Options answers the dry run's options with Dry Run on and its files, and its launch
     * starts a person's run over those files with the posted options and nothing else from the
     * request: no target and no origin a request names.
     */
    public function testEditOptionsAnswersTheDryRunAndLaunchesTheEditedRun(): void
    {
        $file = str_replace('\\', '/', $this->createTemporaryFile('edit-options', 'a.mkv'));
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject(self::assertSucceeded(TaskJob::fromRow([
            'id' => 7,
            'task_key' => TaskKeys::of(ConvertToMkv::class),
            'status' => 'completed',
            'trigger_source' => 'schedule',
            'origin' => 'schedule',
            'target_paths_json' => json_encode([$file]),
            'options_json' => '{"dry_run":true,"update_version_tag":0}',
        ]))));
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findLiveFileIdsByPaths')->willReturn(Result::successWithArray([$file => 5]));
        $this->pathFiles = $files;
        $this->taskHandler->expects($this->once())->method('launch')->with(self::callback(static function (array $input) use ($file): bool {
            return $input['options'] === ['dry_run' => true, 'update_version_tag' => 1]
                && $input['target_paths'] === [$file]
                && $input['origin'] === 'manual'
                && $input['preset_ids'] === [];
        }))->willReturn(Result::successWithArray(['job_id' => 99]));
        $controller = $this->controller();

        $form = $controller->editOptions($this->request(routeParams: ['id' => '7']));
        self::assertSame(200, $form->getStatusCode());
        $body = json_decode($form->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsArray($body['data'] ?? null);
        self::assertSame(['dry_run' => true, 'update_version_tag' => 0], $body['data']['options']);
        self::assertSame([['type' => 'file', 'path' => $file, 'id' => 5]], $body['data']['targets']);

        $launch = $controller->runEditedOptions($this->request([
            'options' => ['dry_run' => true, 'update_version_tag' => 1],
            'target_paths' => ['/elsewhere'],
            'origin' => 'sonarr',
        ], ['id' => '7']));
        self::assertSame(200, $launch->getStatusCode());
        self::assertStringContainsString('"job_id":99', $launch->getBody());
    }

    /** Edit Options refuses a real run, so no request opens one or starts a run from it. */
    public function testEditOptionsRefusesARealRun(): void
    {
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject($this->terminalJob()));
        $this->taskHandler->expects($this->never())->method('launch');
        $controller = $this->controller();

        self::assertSame(400, $controller->editOptions($this->request(routeParams: ['id' => '7']))->getStatusCode());
        self::assertSame(400, $controller->runEditedOptions($this->request(['options' => ['dry_run' => true]], ['id' => '7']))->getStatusCode());
    }

    public function testUndoRenameLaunchesTheRenameBackAndReturnsTheNewTask(): void
    {
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject(
            self::assertSucceeded(TaskJob::fromRow(['id' => 7, 'task_key' => TaskKeys::of(RenameFiles::class), 'status' => 'completed', 'result_changed' => 1])),
        ));
        $results = self::createStub(TaskResultRepository::class);
        $results->method('findGroupValues')->willReturn(Result::successWithArray(['moves' => [['old_path' => '/l/a.mkv', 'new_path' => '/l/b.mkv']]]));
        $results->method('groupListItemsWithFieldAfter')->willReturn(Result::successWithArray([]));
        $this->undoResults = $results;
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findMediaFileIdentityByPath')->willReturn(FileRowLookup::found(['id' => 5, 'media_item_id' => 1]));
        $this->undoFiles = $files;
        $this->taskHandler->expects($this->once())->method('launch')->with(self::callback(
            static fn(array $input): bool => $input['task_key'] === TaskKeys::of(RenameFiles::class)
                && is_array($input['plan'] ?? null) && $input['plan']['undo_of'] === 7,
        ))->willReturn(Result::successWithArray(['job_id' => 99]));

        $response = $this->controller()->undoRename($this->request(routeParams: ['id' => '7']));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"job_id":99', $response->getBody());
        self::assertStringContainsString('"undone_files":1', $response->getBody());
    }

    /**
     * An undo whose records the database did not answer about answers 503 with the reader's
     * sentence for a database error, and launches nothing.
     */
    public function testUndoRenameWhoseRecordReadFailsAnswersUnavailable(): void
    {
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject(
            self::assertSucceeded(TaskJob::fromRow(['id' => 7, 'task_key' => TaskKeys::of(RenameFiles::class), 'status' => 'completed', 'result_changed' => 1])),
        ));
        $results = self::createStub(TaskResultRepository::class);
        $results->method('findGroupValues')->willReturn(Result::successWithArray(['moves' => [['old_path' => '/l/a.mkv', 'new_path' => '/l/b.mkv']]]));
        $results->method('groupListItemsWithFieldAfter')->willReturn(Result::successWithArray([]));
        $this->undoResults = $results;
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findMediaFileIdentityByPath')->willReturn(FileRowLookup::failed());
        $this->undoFiles = $files;
        $this->taskHandler->expects($this->never())->method('launch');

        $response = $this->controller()->undoRename($this->request(routeParams: ['id' => '7']));

        self::assertSame(
            [503, true],
            [$response->getStatusCode(), str_contains($response->getBody(), \App\Core\Models\ReaderMessage::DATABASE_ERROR)],
            $response->getBody(),
        );
    }

    public function testUndoRenameRejectsAMissingJobAndOneWithNoMoves(): void
    {
        $this->jobRepo->method('getById')->willReturnOnConsecutiveCalls(
            Result::fileNotFoundFailure('Task not found.'),
            Result::successWithObject(self::assertSucceeded(TaskJob::fromRow(['id' => 7, 'task_key' => TaskKeys::of(RenameFiles::class), 'status' => 'completed']))),
        );
        $results = self::createStub(TaskResultRepository::class);
        $results->method('findGroupValues')->willReturn(Result::successWithArray([]));
        $this->undoResults = $results;
        $this->taskHandler->expects($this->never())->method('launch');
        $controller = $this->controller();

        self::assertSame(404, $controller->undoRename($this->request(routeParams: ['id' => '7']))->getStatusCode());
        $noMoves = $controller->undoRename($this->request(routeParams: ['id' => '7']));
        self::assertSame(400, $noMoves->getStatusCode());
        self::assertStringContainsString('task_undo_failed', $noMoves->getBody());
    }

    /**
     * A check box of a finished dry run's list stores its row as the box is now: a file row by its
     * place in the run, left out once cleared, and a title row by its id, kept once checked.
     */
    public function testACheckBoxOfAFinishedDryRunStoresItsRowAsTheBoxIsNow(): void
    {
        $dryRun = self::assertSucceeded(TaskJob::fromRow(['id' => 7, 'task_key' => TaskKeys::of(ConvertToMkv::class), 'status' => 'completed', 'options_json' => '{"dry_run":true}']));
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject($dryRun));
        $this->jobRepo->method('realRunIdsOf')->willReturn(Result::successWithArray([]));
        $this->foundFiles = $this->createMock(\App\Tasks\Execution\DryRunFoundFiles::class);
        $this->foundFiles->expects(self::exactly(2))->method('choose')
            ->willReturnCallback(static function (TaskJob $job, bool $ranForReal, int $id, bool $unit, bool $leftOut): Result {
                self::assertSame(7, $job->id);
                self::assertFalse($ranForReal);
                self::assertSame($unit ? [5, false] : [12, true], [$id, $leftOut]);

                return Result::successWithInt(1);
            });
        $controller = $this->controller();

        $cleared = $controller->chooseFoundFile($this->request(['row' => '12'], ['id' => '7']));
        $checked = $controller->chooseFoundFile($this->request(['unit' => '5', 'checked' => '1'], ['id' => '7']));

        self::assertSame(200, $cleared->getStatusCode());
        self::assertStringContainsString('"checked":false', $cleared->getBody());
        self::assertStringContainsString('"checked":true', $checked->getBody());
    }

    /**
     * Run for Real asks for the files a dry run found when its button says so, which a lifecycle
     * without them refuses, and for the whole scope otherwise.
     */
    public function testRunForRealAsksForTheFilesFoundWhenTheButtonSaysSo(): void
    {
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject(self::assertSucceeded(TaskJob::fromRow([
            'id' => 7, 'task_key' => TaskKeys::of(ConvertToMkv::class), 'status' => 'completed',
            'target_paths_json' => '["/library/A"]', 'options_json' => '{"dry_run":true}',
        ]))));
        $this->jobRepo->method('realRunIdsOf')->willReturn(Result::successWithArray([]));
        $this->taskHandler->expects($this->once())->method('launch')->willReturn(Result::successWithArray(['job_id' => 98]));
        $controller = $this->controller();

        $found = $controller->runForReal($this->request(['found_files' => '1'], ['id' => '7']));
        $every = $controller->runForReal($this->request([], ['id' => '7']));

        self::assertSame(400, $found->getStatusCode());
        self::assertStringContainsString('not available', $found->getBody());
        self::assertStringContainsString('"job_id":98', $every->getBody());
    }

    public function testRunForRealRejectsAMissingOrNonDryJob(): void
    {
        $this->jobRepo->method('getById')->willReturnOnConsecutiveCalls(
            Result::fileNotFoundFailure('Task not found.'),
            Result::successWithObject($this->terminalJob()),
        );
        $this->taskHandler->expects($this->never())->method('launch');
        $controller = $this->controller();

        self::assertSame(404, $controller->runForReal($this->request(routeParams: ['id' => '7']))->getStatusCode());
        self::assertSame(400, $controller->runForReal($this->request(routeParams: ['id' => '7']))->getStatusCode());
    }

    public function testLaunchDelegatesToTaskHandlerAndReturnsData(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->taskHandler->method('launch')->willReturn(Result::successWithArray(['job_id' => 42, 'status' => 'queued']));

        $response = $this->controller()->launch($this->request(['task_key' => TaskKeys::of(ConvertToMkv::class)]));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"ok":true', $response->getBody());
        self::assertStringContainsString('"job_id":42', $response->getBody());
    }

    /** A launch from the app is a person's run, so a label the request names stays a label. */
    public function testALaunchFromTheAppRecordsAPersonWhateverItsLabel(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $launched = [];
        $this->taskHandler->method('launch')->willReturnCallback(static function (array $input) use (&$launched): Result {
            $launched[] = [$input['trigger_source'] ?? null, $input['origin'] ?? null];

            return Result::successWithArray(['job_id' => 42]);
        });

        $this->controller()->launch($this->request(['task_key' => TaskKeys::of(ConvertToMkv::class), 'trigger_source' => 'sonarr']));
        $this->controller()->launch($this->request(['task_key' => TaskKeys::of(ConvertToMkv::class)]));

        self::assertSame([['sonarr', 'manual'], ['manual', 'manual']], $launched);
    }

    public function testLaunchFailureIsA400Failed(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->taskHandler->method('launch')->willReturn(Result::commandFailure('bad task'));

        $response = $this->controller()->launch($this->request(['task_key' => 'x']));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"status":"failed"', $response->getBody());
    }

    /** Whoever presses Run reads the refusal, so it is no Events row, and a real failure keeps its row. */
    public function testALaunchRefusedToAPersonIsANotice(): void
    {
        $refused = Result::invalidArgumentFailure('The path is outside every library.', LogLevel::Warning);
        $failed = Result::databaseFailure('database is locked');
        $this->taskHandler->method('launch')->willReturnOnConsecutiveCalls($refused, $failed);

        $this->controller()->launch($this->request(['task_key' => 'x']));
        $response = $this->controller()->launch($this->request(['task_key' => 'x']));

        self::assertSame(LogLevel::Notice, $refused->getLogLevel());
        self::assertSame(LogLevel::Error, $failed->getLogLevel());
        self::assertStringContainsString(ReaderMessage::DATABASE_BUSY, $response->getBody());
    }

    /** A no-op launch (e.g. a duplicate suppressed) is reported as skipped, not failed. */
    public function testLaunchNoOpIsA400Skipped(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->taskHandler->method('launch')->willReturn(Result::noOp('already running'));

        $response = $this->controller()->launch($this->request(['task_key' => 'x']));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"status":"skipped"', $response->getBody());
    }

    // cancel (controller + live lifecycle)

    public function testCancelRejectsInvalidRouteId(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        // No 'id' route param -> getRouteId() null -> 0.
        $response = $this->controller()->cancel($this->request());
        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('Invalid task ID', $response->getBody());
    }

    /** A missing job flows lifecycle fileNotFound -> HTTP 404. */
    public function testCancelMissingJobIs404(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->jobRepo->method('getById')->willReturn(Result::commandFailure('no row'));

        $response = $this->controller()->cancel($this->request([], ['id' => 7]));

        self::assertSame(404, $response->getStatusCode());
        self::assertStringContainsString('"ok":false', $response->getBody());
    }

    /** A terminal job cancels cleanly: lifecycle reports it, controller returns 200. */
    public function testCancelTerminalJobIs200(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject($this->terminalJob()));
        $this->lifecycleRepo->expects($this->never())->method('requestCancel');

        $response = $this->controller()->cancel($this->request([], ['id' => 7]));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"ok":true', $response->getBody());
        self::assertStringContainsString('already_terminal', $response->getBody());
    }

    // paths

    public function testPathsRejectsInvalidRouteId(): void
    {
        $response = $this->controller()->paths($this->request());

        self::assertSame(400, $response->getStatusCode());
    }

    public function testPathsOfAMissingRunIs404(): void
    {
        $this->jobRepo->method('getById')->willReturn(Result::commandFailure('no row'));

        $response = $this->controller()->paths($this->request([], ['id' => 7]));

        self::assertSame(404, $response->getStatusCode());
    }

    /** A target the library holds as a file is a file, and any other target is a folder. */
    public function testPathsMarksEachTargetAFileOrAFolder(): void
    {
        $job = $this->terminalJob(['/library/A', '/library/B/b.mkv']);
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject($job));
        $files = $this->createMock(MediaFileRepository::class);
        $files->expects($this->once())->method('findRecordedFilePaths')
            ->with(['/library/A', '/library/B/b.mkv'])
            ->willReturn(Result::successWithArray(['/library/B/b.mkv']));
        $this->pathFiles = $files;

        $response = $this->controller()->paths($this->request([], ['id' => 7]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            ['ok' => true, 'data' => ['paths' => [['path' => '/library/A', 'folder' => true], ['path' => '/library/B/b.mkv', 'folder' => false]]]],
            json_decode($response->getBody(), true),
        );
    }

    // retry (controller + live lifecycle)

    public function testRetryRejectsInvalidRouteId(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $response = $this->controller()->retry($this->request());
        self::assertSame(400, $response->getStatusCode());
    }

    /** A missing job flows lifecycle fileNotFound -> HTTP 404 task_not_found. */
    public function testRetryMissingJobIs404(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->jobRepo->method('getById')->willReturn(Result::commandFailure('no row'));

        $response = $this->controller()->retry($this->request([], ['id' => 7]));

        self::assertSame(404, $response->getStatusCode());
        self::assertStringContainsString('task_not_found', $response->getBody());
    }

    /** A retry re-launches through the live lifecycle and returns 200 with the payload. */
    public function testRetrySuccessRelaunchesAndReturns200(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject($this->terminalJob()));

        $captured = null;
        $this->taskHandler->method('launch')->willReturnCallback(function (array $input) use (&$captured): Result {
            $captured = $input;
            return Result::successWithArray(['job_id' => 100, 'status' => 'queued']);
        });

        $response = $this->controller()->retry($this->request([], ['id' => 7]));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"ok":true', $response->getBody());
        self::assertStringContainsString('"job_id":100', $response->getBody());
        // The relaunch carried the original job's task id through the lifecycle.
        self::assertNotNull($captured);
        self::assertSame(TaskKeys::of(ConvertToMkv::class), $captured['task_key']);
    }

    /**
     * The task monitor's Retry runs the task over the failed files alone, not the whole
     * scope, and says how many it retried. A row's Retry names its own file.
     */
    public function testRetryingTheFailedFilesTargetsOnlyThem(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject($this->terminalJob()));
        $this->fileHistoryRepo = $this->createMock(TaskFileHistoryRepository::class);
        $this->fileHistoryRepo->expects($this->once())
            ->method('getFailedFilePathsForJob')
            ->with(7, [31, 32])
            ->willReturn(Result::successWithArray(['/library/A/one.mkv', '/library/A/two.mkv']));

        $captured = null;
        $this->taskHandler->method('launch')->willReturnCallback(function (array $input) use (&$captured): Result {
            $captured = $input;
            return Result::successWithArray(['job_id' => 101, 'status' => 'queued']);
        });

        $response = $this->controller()->retry($this->request(['media_file_ids' => '31,32'], ['id' => 7]));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"job_id":101', $response->getBody());
        self::assertStringContainsString('"retried_files":2', $response->getBody());
        self::assertNotNull($captured);
        self::assertSame(['/library/A/one.mkv', '/library/A/two.mkv'], $captured['target_paths']);
        self::assertSame(TaskKeys::of(ConvertToMkv::class), $captured['task_key']);
    }

    /**
     * Retry Blocked posts `blocked=1`, which runs the task again on the blocked files alone, read
     * by the run's task, so the reasons that task declares blocked pick them.
     */
    public function testBlockedRetryTargetsOnlyBlockedFiles(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject($this->terminalJob()));
        $this->fileHistoryRepo = $this->createMock(TaskFileHistoryRepository::class);
        $this->fileHistoryRepo->expects($this->once())
            ->method('getBlockedFilePathsForJob')
            ->with(7, ConvertToMkv::class, [])
            ->willReturn(Result::successWithArray(['/library/A/one.mkv']));

        $captured = null;
        $this->taskHandler->method('launch')->willReturnCallback(function (array $input) use (&$captured): Result {
            $captured = $input;
            return Result::successWithArray(['job_id' => 102, 'status' => 'queued']);
        });

        $response = $this->controller()->retry($this->request(['blocked' => '1'], ['id' => 7]));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"retried_files":1', $response->getBody());
        self::assertNotNull($captured);
        self::assertSame(['/library/A/one.mkv'], $captured['target_paths']);
        self::assertSame(7, $captured['retry_of_job_id']);
    }

    /** Deferred retries use their recorded subset rather than the whole scope or failures. */
    public function testDeferredRetryTargetsOnlyDeferredFilesAndRetainsItsOrigin(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject($this->terminalJob()));
        $this->fileHistoryRepo = $this->createMock(TaskFileHistoryRepository::class);
        $this->fileHistoryRepo->expects($this->once())
            ->method('getDeferredFilePathsForJob')
            ->with(7, [31, 32])
            ->willReturn(Result::successWithArray(['/library/A/one.mkv', '/library/A/two.mkv']));

        $captured = null;
        $this->taskHandler->method('launch')->willReturnCallback(function (array $input) use (&$captured): Result {
            $captured = $input;
            return Result::successWithArray(['job_id' => 101, 'status' => 'queued']);
        });

        $response = $this->controller()->retry($this->request(['deferred' => '1', 'media_file_ids' => '31,32'], ['id' => 7]));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"job_id":101', $response->getBody());
        self::assertStringContainsString('"retried_files":2', $response->getBody());
        self::assertNotNull($captured);
        self::assertSame(['/library/A/one.mkv', '/library/A/two.mkv'], $captured['target_paths']);
        self::assertSame(TaskKeys::of(ConvertToMkv::class), $captured['task_key']);
        self::assertSame(7, $captured['retry_of_job_id']);
    }

    /**
     * Read Detailed MediaInfo and Run Again posts `detailed=1`, which runs the task again on the
     * files that wait for their Detailed MediaInfo, with the origin that reads it first.
     */
    public function testReadDetailedMediaInfoAndRunAgainTargetsTheFilesThatWaitForIt(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject($this->terminalJob()));
        $this->fileHistoryRepo = $this->createMock(TaskFileHistoryRepository::class);
        $this->fileHistoryRepo->expects($this->once())
            ->method('getDetailedMediaInfoWaitPathsForJob')
            ->with(7, [])
            ->willReturn(Result::successWithArray(['/library/A/one.mkv']));
        $this->fileHistoryRepo->expects($this->never())->method('getDeferredFilePathsForJob');

        $captured = null;
        $this->taskHandler->method('launch')->willReturnCallback(function (array $input) use (&$captured): Result {
            $captured = $input;
            return Result::successWithArray(['job_id' => 101, 'status' => 'queued']);
        });

        $response = $this->controller()->retry($this->request(['detailed' => '1'], ['id' => 7]));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"reads_detailed_mediainfo":true', $response->getBody());
        self::assertNotNull($captured);
        self::assertSame(['/library/A/one.mkv'], $captured['target_paths']);
        self::assertSame(TaskLifecycleService::READ_DETAILED_AND_RETRY, $captured['origin']);
    }

    /**
     * The Task dashboard row's Retry failed files posts `failed=1` alone. It retries every failed
     * file, names the run it retries on the launch, and reviews that run with the source `retry`.
     */
    public function testTheRowsRetryFailedFilesRetriesEveryFailedFileAndReviewsTheRun(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $jobRepo = $this->createMock(TaskJobRepository::class);
        $jobRepo->method('getById')->willReturn(Result::successWithObject($this->terminalJob()));
        $jobRepo->expects($this->once())->method('setReviewed')
            ->with([7], true, ReviewSource::Retry)
            ->willReturn(Result::successWithInt(1));
        $this->jobRepo = $jobRepo;
        $this->fileHistoryRepo = $this->createMock(TaskFileHistoryRepository::class);
        $this->fileHistoryRepo->expects($this->once())
            ->method('getFailedFilePathsForJob')
            ->with(7, [])
            ->willReturn(Result::successWithArray(['/library/A/one.mkv']));

        $captured = null;
        $this->taskHandler->method('launch')->willReturnCallback(function (array $input) use (&$captured): Result {
            $captured = $input;
            return Result::successWithArray(['job_id' => 102, 'status' => 'queued']);
        });

        $response = $this->controller()->retry($this->request(['_csrf' => 'token', 'failed' => '1'], ['id' => 7]));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"retried_files":1', $response->getBody());
        self::assertNotNull($captured);
        self::assertSame(['/library/A/one.mkv'], $captured['target_paths']);
        self::assertSame(7, $captured['retry_of_job_id']);
    }

    /** Asking to retry a run's failures when it has none says so rather than relaunching it. */
    public function testRetryingFailuresOfARunWithNoneLaunchesNothing(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->jobRepo->method('getById')->willReturn(Result::successWithObject($this->terminalJob()));
        $this->fileHistoryRepo = self::createStub(TaskFileHistoryRepository::class);
        $this->fileHistoryRepo->method('getFailedFilePathsForJob')->willReturn(Result::successWithArray([]));
        $this->taskHandler->expects($this->never())->method('launch');

        $response = $this->controller()->retry($this->request(['failed' => '1'], ['id' => 7]));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('no failed files to retry', $response->getBody());
    }
    // The JSON envelope on the bulk and preset endpoints

    /**
     * The task dashboard branches on `ok` alone: on true it removes the selected rows
     * from the table and clears the selection. A mutation baseline found the flag
     * flippable on every failure path here. The existing cases assert the status code and
     * never the flag. So a refused bulk delete would clear the rows from the screen while
     * every job stayed in the database, and the user would only find out on the next
     * reload.
     *
     * @param array<string, mixed> $body
     */
    #[DataProvider('bulkRefusals')]
    public function testEveryBulkRefusalIsAWellFormedFailureEnvelope(
        string $method,
        array  $body,
        string $expectedError,
    ): void {
        $this->csrf->method('validateRequest')->willReturn(true);

        $response = $this->call($method, $this->request($body));

        self::assertSame(400, $response->getStatusCode(), $method);
        $decoded = self::decode($response);
        self::assertFalse($decoded['ok'] ?? null, $method . ' must report ok=false');
        self::assertSame($expectedError, $decoded['error'] ?? null, $method);
        self::assertArrayNotHasKey('data', $decoded, $method . ' must carry no data');
    }

    /** @return array<string, array{string, array<string, mixed>, string}> */
    public static function bulkRefusals(): array
    {
        return [
            'a status change with no ids'  => ['bulkSetStatus', [], 'No runs selected.'],
            'a status change with only junk ids' => ['bulkSetStatus', ['job_ids' => ['0', '-1', 'abc']], 'No runs selected.'],
            'a delete with no ids'         => ['bulkDelete', [], 'No runs selected.'],
            'a delete with only junk ids'  => ['bulkDelete', ['job_ids' => ['0', '-1', 'abc']], 'No runs selected.'],
            'a preset delete with no id'   => ['deletePreset', [], 'preset_id is required'],
            'a preset delete with a zero id' => ['deletePreset', ['preset_id' => '0'], 'preset_id is required'],
            'a preset delete with a negative id' => ['deletePreset', ['preset_id' => '-3'], 'preset_id is required'],
        ];
    }

    /**
     * Only ids above zero survive the filter, and the rest are dropped rather than
     * coerced. `(int)'abc'` is 0, and a bulk delete that reached the repository with a 0
     * in its list is a delete against whatever row that matches.
     */
    public function testOnlyPositiveJobIdsReachTheRepository(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $seen = null;
        $this->jobRepo = $this->createMock(TaskJobRepository::class);
        $this->jobRepo->method('bulkDelete')->willReturnCallback(
            static function (array $ids) use (&$seen): Result {
                $seen = $ids;

                return Result::successWithArray(['deleted' => count($ids), 'kept' => 0], 'deleted');
            },
        );

        $this->call('bulkDelete', $this->request(['job_ids' => ['7', 0, '-1', 'abc', '', '12']]));

        self::assertSame([7, 12], $seen);
    }

    /** The id list is read from `job_ids`, falling back to the older `ids` spelling. */
    public function testTheJobIdListIsReadFromEitherSpelling(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $seen = null;
        $this->jobRepo = $this->createMock(TaskJobRepository::class);
        $this->jobRepo->method('bulkDelete')->willReturnCallback(
            static function (array $ids) use (&$seen): Result {
                $seen = $ids;

                return Result::successWithArray(['deleted' => count($ids), 'kept' => 0], 'deleted');
            },
        );

        $this->call('bulkDelete', $this->request(['ids' => ['4']]));
        self::assertSame([4], $seen, 'the older spelling still works');

        $this->call('bulkDelete', $this->request(['job_ids' => ['5'], 'ids' => ['4']]));
        self::assertSame([5], $seen, 'job_ids wins when both are present');
    }

    /**
     * A repository failure is a failure envelope carrying the repository's OWN message.
     *
     * @param array<string, mixed> $body
     */
    #[DataProvider('bulkRepositoryFailures')]
    public function testABulkRepositoryFailureIsReportedAndPublishesNothing(
        string $method,
        string $repositoryMethod,
        array  $body,
    ): void {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->jobRepo = $this->createMock(TaskJobRepository::class);
        $this->jobRepo->method($repositoryMethod)->willReturn(Result::runtimeFailure('the jobs table is locked'));

        $response = $this->call($method, $this->request($body));

        self::assertSame(400, $response->getStatusCode());
        $decoded = self::decode($response);
        self::assertFalse($decoded['ok'] ?? null);
        self::assertSame('the jobs table is locked', $decoded['error'] ?? null);
    }

    /** @return array<string, array{string, string, array<string, mixed>}> */
    public static function bulkRepositoryFailures(): array
    {
        return [
            'setting a status' => ['bulkSetStatus', 'bulkSetStatus', ['job_ids' => ['7'], 'set_status' => 'queued']],
            'deleting'         => ['bulkDelete', 'bulkDelete', ['job_ids' => ['7']]],
        ];
    }

    /**
     * …and a success is a well-formed success envelope naming each count under its own
     * key, so the dashboard can say how many rows moved rather than guessing from its own
     * selection.
     *
     * @param array<string, mixed> $body
     * @param Result<mixed> $repositoryResult
     * @param array<string, int> $data
     */
    #[DataProvider('bulkSuccesses')]
    public function testEveryBulkSuccessIsAWellFormedSuccessEnvelope(
        string $method,
        string $repositoryMethod,
        array  $body,
        Result $repositoryResult,
        array  $data,
    ): void {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->jobRepo = $this->createMock(TaskJobRepository::class);
        $this->jobRepo->method($repositoryMethod)->willReturn($repositoryResult);

        $response = $this->call($method, $this->request($body));

        self::assertSame(200, $response->getStatusCode(), $method);
        $decoded = self::decode($response);
        self::assertTrue($decoded['ok'] ?? null, $method . ' must report ok=true');
        self::assertSame($data, $decoded['data'] ?? null, $method);
        self::assertArrayNotHasKey('error', $decoded, $method);
    }

    /** @return array<string, array{string, string, array<string, mixed>, Result<mixed>, array<string, int>}> */
    public static function bulkSuccesses(): array
    {
        return [
            'setting a status' => ['bulkSetStatus', 'bulkSetStatus', ['job_ids' => ['7'], 'set_status' => 'queued'], Result::successWithArray(['changed' => 3, 'finished' => 1, 'live' => 2], 'done'), ['changed' => 3, 'finished' => 1, 'live' => 2]],
            'deleting'         => ['bulkDelete', 'bulkDelete', ['job_ids' => ['7']], Result::successWithArray(['deleted' => 3, 'kept' => 0], 'done'), ['deleted' => 3, 'kept' => 0]],
        ];
    }

    /** One dispatch, so each provider above can name a real handler. */
    private function call(string $method, Request $request): \App\Web\Http\Response
    {
        $response = $this->controller()->{$method}($request);
        self::assertInstanceOf(\App\Web\Http\Response::class, $response, $method . ' must return a Response');

        return $response;
    }

    /** @return array<string, mixed> */
    private static function decode(\App\Web\Http\Response $response): array
    {
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
