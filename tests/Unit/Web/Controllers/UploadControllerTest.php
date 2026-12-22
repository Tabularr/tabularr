<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Files\UploadStaging;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\Library\Cleanup\TrashFileMover;
use App\Library\Libraries\LibraryRepository;
use App\Library\Paths\TitlePathResolver;
use App\MediaManager\MediaManagerFileRenamers;
use App\MediaManager\MediaManagerPathContexts;
use App\MediaManager\MediaManagerUpdateOptionsResolver;
use App\MediaServer\Notify\AskConnectionsOptionsResolver;
use App\MediaServer\Notify\MediaServerNotifyOptionsResolver;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskLifecycleService;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Plans\UploadConflictPolicy;
use App\Tasks\Plans\UploadPlan;
use App\Tasks\User\Manage\CopyFiles;
use App\Tasks\User\Manage\UploadFiles;
use App\Web\Controllers\UploadController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\UploadPlanBuilder;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TitleTagPolicyFixture;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The chunk endpoint reads `php://input`, which is empty under the CLI, so every chunk here
 * is an empty body. That is enough to prove how the endpoint answers each state, which is
 * this test's subject. The byte handling itself is `UploadStagingTest`'s.
 */
final class UploadControllerTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    use CreatesTemporaryDirectories;

    private const string STAGING_ID = '0123456789abcdef';
    private const string EMPTY_CRC = '00000000';

    private string $libRoot;
    private string $folder;
    private UploadStaging $staging;
    private ViewRenderer $dialogViews;
    /** @var array<string, mixed> */
    private array $dialogData = [];
    private string|false $previousDataDir;

    protected function setUp(): void
    {
        $this->previousDataDir = getenv('TABULARR_DATA_DIR');
        putenv('TABULARR_DATA_DIR=' . $this->createTemporaryDirectory('upload-controller-data'));
        $this->libRoot = PathNormalizer::normalize($this->createTemporaryDirectory('uploadcontroller'));
        $this->folder = $this->libRoot . '/Show';
        mkdir($this->folder, 0777, true);
        $this->staging = new UploadStaging(self::createStub(LoggerInterface::class), \Tests\Support\FileTransferFactory::sameDevice());
    }

    protected function tearDown(): void
    {
        putenv($this->previousDataDir === false ? 'TABULARR_DATA_DIR' : 'TABULARR_DATA_DIR=' . $this->previousDataDir);
    }

    /** @return iterable<string, array{string, string}> */
    public static function refusedNames(): iterable
    {
        yield 'empty' => ['', 'A file has no name.'];
        yield 'parent' => ['../escape.srt', 'A file name cannot be a path: ../escape.srt'];
        yield 'backslash' => ['..\\escape.srt', 'A file name cannot be a path: ..\\escape.srt'];
        yield 'absolute' => ['/escape.srt', 'A file name cannot be a path: /escape.srt'];
        yield 'control' => ["a\x01.srt", "This file name holds a control character: a\x01.srt"];
        if (PHP_OS_FAMILY === 'Windows') {
            yield 'reserved extension' => ['CON.srt', 'Windows reserves this file name: CON.srt'];
            yield 'stream extension' => ['a.srt:payload.php', 'Windows does not allow this file name: a.srt:payload.php'];
            yield 'trailing dot' => ['a.srt.', 'Windows does not allow this file name: a.srt.'];
        }
    }

    #[DataProvider('refusedNames')]
    public function testRefusedNamesQueueNothingAndWriteNothing(string $name, string $error): void
    {
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');
        $response = $this->controller(null, taskHandler: $handler)->launch(new Request('POST', '/', [], [], [
            'destination_dir' => $this->folder, 'files' => [['name' => $name, 'size' => 10]],
        ]));
        $this->assertJsonResponse($response, 400, ['ok' => false, 'error' => $error]);
        self::assertSame([], glob($this->libRoot . '/*/*') ?: []);
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidSizes(): iterable
    {
        yield 'missing' => [null];
        yield 'negative' => [-1];
        yield 'non numeric' => ['bad'];
    }

    #[DataProvider('invalidSizes')]
    public function testInvalidSizesRefuseBeforeWriting(mixed $size): void
    {
        $response = $this->controller(null)->launch(new Request('POST', '/', [], [], [
            'destination_dir' => $this->folder, 'files' => [['name' => 'a.srt', 'size' => $size]],
        ]));
        $this->assertJsonResponse($response, 400, ['ok' => false, 'error' => 'The size of a.srt is missing.']);
        self::assertDirectoryDoesNotExist($this->folder . '/.tmp');
    }

    public function testTheCombinedSizesCannotExceedFreeSpace(): void
    {
        $response = $this->controller(null, freeBytes: 10)->launch(new Request('POST', '/', [], [], [
            'destination_dir' => $this->folder, 'files' => [['name' => 'a.srt', 'size' => 6], ['name' => 'b.srt', 'size' => 5]],
        ]));
        $this->assertJsonResponse($response, 400, ['ok' => false, 'error' => "The files need 11 B and the folder's disk has 10 B free."]);
        self::assertDirectoryDoesNotExist($this->folder . '/.tmp');
    }

    public function testTheFileCountLimitRefusesBeforeWriting(): void
    {
        $response = $this->controller(null)->launch(new Request('POST', '/', [], [], [
            'destination_dir' => $this->folder, 'files' => array_fill(0, SettingsRegistry::UPLOAD_MAX_FILES + 1, ['name' => 'a.srt', 'size' => 1]),
        ]));
        $this->assertJsonResponse($response, 400, ['ok' => false, 'error' => 'An upload carries at most 1,000 files. Upload them in smaller batches.']);
        self::assertDirectoryDoesNotExist($this->folder . '/.tmp');
    }

    public function testAPathOutsideTheLibraryIsRefusedWithoutWriting(): void
    {
        $outside = PathNormalizer::normalize($this->createTemporaryDirectory('upload-outside'));
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');
        $response = $this->controller(null, taskHandler: $handler)->launch(new Request('POST', '/', [], [], [
            'destination_dir' => $this->folder . '/../../' . basename($outside), 'files' => [['name' => 'a.srt', 'size' => 1]],
        ]));
        $this->assertJsonResponse($response, 400, ['ok' => false, 'error' => 'Files can only be uploaded into a library folder.']);
        self::assertSame([], glob($outside . '/*') ?: []);
    }

    public function testExtensionsAndTheFreeSpaceBoundaryStayInsideTheDestination(): void
    {
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturn(Result::successWithArray(['job_id' => 12]));
        $response = $this->controller(null, taskHandler: $handler, freeBytes: 10)->launch(new Request('POST', '/', [], [], [
            'destination_dir' => ' ' . $this->folder . ' ',
            'files' => [['name' => 'payload.php', 'size' => 10], ['name' => 'empty.srt', 'size' => 0]],
        ]));
        $this->assertJsonResponse($response, 200, ['ok' => true, 'data' => ['job_id' => 12, 'chunk_bytes' => SettingsRegistry::UPLOAD_CHUNK_BYTES, 'files' => 2, 'bytes' => 10]]);
        $paths = glob($this->folder . '/.tmp/.upload-*') ?: [];
        self::assertSame([3, [0, 0, 0], []], [count($paths), array_map(filesize(...), $paths), glob($this->folder . '/*.*') ?: []]);
    }

    public function testAStagingFailureReturns500AndQueuesNothing(): void
    {
        file_put_contents($this->folder . '/.tmp', 'blocked');
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');
        $response = $this->controller(null, taskHandler: $handler)->launch(new Request('POST', '/', [], [], [
            'destination_dir' => $this->folder, 'files' => [['name' => 'a.srt', 'size' => 10]],
        ]));
        $this->assertJsonResponse($response, 500, ['ok' => false, 'error' => 'The folder could not receive the upload.']);
        self::assertSame('blocked', file_get_contents($this->folder . '/.tmp'));
    }

    public function testAMissingStagingFileReturns410(): void
    {
        $plan = $this->stagedPlan(10);
        $this->staging->discard($this->stagingPath($plan));
        $response = $this->controller($this->job('running', $plan))->chunk($this->chunkRequest(0, 0));
        $this->assertJsonResponse($response, 410, ['ok' => false, 'error' => 'This upload was canceled or has expired.']);
    }

    /**
     * A chunk for a folder on a share that gives no answer is answered 503 at once, which the
     * sender retries. Each chunk asks the share again rather than waiting out its mark.
     */
    public function testAChunkForASilentShareReturns503AndTheNextChunkAsksAgain(): void
    {
        $plan = UploadPlan::fromArray([
            'version'         => 1,
            'staging_id'      => self::STAGING_ID,
            'destination_dir' => '//nas/media/Film',
            'entries'         => [['name' => 'a.srt', 'path' => '//nas/media/Film/a.srt', 'size' => 10]],
        ])->getValue();
        self::assertInstanceOf(UploadPlan::class, $plan);
        $disk = new \Tests\Support\Files\InProcessDiskQuestions();
        $controller = $this->controller($this->job('running', $plan), rootGuard: \Tests\Support\Files\ProbeGuardFactory::silentShare('//nas/media', $disk));

        foreach ([1, 2] as $ignored) {
            $this->assertJsonResponse($controller->chunk($this->chunkRequest(0, 0)), 503, ['ok' => false, 'error' => 'The drive that holds this folder is not answering.']);
        }
        self::assertSame(['//nas/media', '//nas/media'], $disk->asked);
    }

    public function testAnUploadWithAnInvalidPlanReturns409(): void
    {
        $job = self::assertSucceeded(TaskJob::fromRow(['id' => 7, 'task_key' => TaskKeys::of(UploadFiles::class), 'status' => 'running', 'plan_json' => '{}']));
        $response = $this->controller($job)->chunk($this->chunkRequest(0, 0));
        $this->assertJsonResponse($response, 409, ['ok' => false, 'error' => 'This upload cannot receive files.']);
    }

    public function testCancelForAMissingUploadReturns404(): void
    {
        $response = $this->controller(null)->cancel((new Request('POST', '/'))->withRouteParams(['id' => '0']));
        $this->assertJsonResponse($response, 404, ['ok' => false, 'error' => 'There is no such upload.']);
    }

    /** @return iterable<string, array{mixed}> */
    public static function badOffsets(): iterable
    {
        yield 'missing' => [null];
        yield 'negative' => ['-1'];
        yield 'non numeric' => ['bad'];
    }

    #[DataProvider('badOffsets')]
    public function testInvalidOffsetsReturn400(mixed $offset): void
    {
        $request = (new Request('PUT', '/', ['offset' => $offset], [UploadController::CHECKSUM_HEADER => self::EMPTY_CRC]))
            ->withRouteParams(['id' => '7', 'index' => '0']);
        $this->assertJsonResponse($this->controller(null)->chunk($request), 400, ['ok' => false, 'error' => 'The chunk carries no valid offset or checksum.']);
    }

    public function testAFinalChunkWhoseMarkerCannotBeWrittenReturns500(): void
    {
        $plan = $this->stagedPlan(0);
        unlink(UploadStaging::markerPathFor($this->stagingPath($plan)));
        mkdir(UploadStaging::markerPathFor($this->stagingPath($plan)));
        $response = $this->controller($this->job('running', $plan))->chunk($this->chunkRequest(0, 0));
        $this->assertJsonResponse($response, 500, ['ok' => false, 'error' => 'The server could not write the file. The disk may be full.']);
    }

    /** @return iterable<string, array{bool}> */
    public static function dialogFolders(): iterable
    {
        yield 'no folder' => [false];
        yield 'chosen folder' => [true];
    }

    #[DataProvider('dialogFolders')]
    public function testDialogRendersItsDestinationAndRefusal(bool $chosen): void
    {
        $this->dialogViews = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $renderer = self::createStub(ViewRenderer::class);
        $renderer->method('render')->willReturnCallback($this->renderDialog(...));
        $response = $this->controller(null, renderer: $renderer)->dialogPartial(new Request('GET', '/', ['folder_path' => $chosen ? $this->folder : '']));
        self::assertSame(
            [200, 'text/html; charset=UTF-8', $chosen ? $this->folder : '', $chosen ? '' : 'No folder was chosen.',
                SettingsRegistry::UPLOAD_MAX_FILES, '', false],
            [$response->getStatusCode(), $response->getHeaders()['Content-Type'] ?? '', $this->dialogData['folderPath'], $this->dialogData['refusal'],
                $this->dialogData['maxFiles'], $this->dialogData['trashRefusal'], $this->dialogData['askConnectionsDefaultChecked']],
        );
        self::assertStringContainsString($chosen ? htmlspecialchars($this->folder, ENT_QUOTES, 'UTF-8') : 'No folder was chosen.', $response->getBody());
    }

    /**
     * The dialog for a share on another computer outside every library refuses it, and the
     * share is never asked about, so a page that names one cannot make the server reach it.
     */
    public function testDialogRefusesAShareOutsideEveryLibraryWithoutAskingIt(): void
    {
        $this->dialogViews = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $renderer = self::createStub(ViewRenderer::class);
        $renderer->method('render')->willReturnCallback($this->renderDialog(...));
        $disk = new \Tests\Support\Files\InProcessDiskQuestions();
        $controller = $this->controller(null, renderer: $renderer, rootGuard: \Tests\Support\Files\ProbeGuardFactory::silentShare('//attacker/share', $disk));

        $controller->dialogPartial(new Request('GET', '/', ['folder_path' => '//attacker/share/x']));

        self::assertSame([], $disk->asked);
        self::assertSame(
            ['Files can only be uploaded into a library folder.', ''],
            [$this->dialogData['refusal'], $this->dialogData['trashRefusal']],
        );
    }

    /** @param array<string, mixed> $data */
    private function renderDialog(string $template, array $data): string
    {
        $this->dialogData = $data;
        return $this->dialogViews->render($template, $data);
    }

    /** @param array<string, mixed> $payload */
    private function assertJsonResponse(Response $response, int $status, array $payload): void
    {
        self::assertSame(
            [$status, 'application/json; charset=UTF-8', $payload],
            [$response->getStatusCode(), $response->getHeaders()['Content-Type'] ?? '', json_decode($response->getBody(), true)],
        );
    }

    public function testAChunkForAnUploadThatWasCanceledIsGoneAndItsStagingIsDeleted(): void
    {
        $plan = $this->stagedPlan(10);

        $response = $this->controller($this->job('canceled', $plan))->chunk($this->chunkRequest(0, 0));

        self::assertSame(410, $response->getStatusCode());
        $this->assertJsonResponse($response, 410, ['ok' => false, 'error' => 'This upload was canceled or has ended.']);
        self::assertFileDoesNotExist($this->stagingPath($plan));
    }

    /** A task canceled from the task monitor is stopped outright, so the endpoint cleans up. */
    public function testAChunkForAnUploadWhoseCancelWasRequestedIsGone(): void
    {
        $plan = $this->stagedPlan(10);

        $response = $this->controller($this->job('running', $plan, cancelRequested: true))->chunk($this->chunkRequest(0, 0));

        self::assertSame(410, $response->getStatusCode());
        self::assertFileDoesNotExist($this->stagingPath($plan));
    }

    public function testAChunkAtTheWrongOffsetAnswersWhereTheFileEnds(): void
    {
        $plan = $this->stagedPlan(10);

        $response = $this->controller($this->job('running', $plan))->chunk($this->chunkRequest(0, 4));

        self::assertSame(409, $response->getStatusCode());
        $this->assertJsonResponse($response, 409, ['ok' => false, 'error' => 'The file continues at a different byte.', 'data' => ['received' => 0, 'complete' => false]]);
        self::assertSame(0, $this->data($response)['received']);
    }

    public function testADamagedChunkIsAnsweredSoItIsSentAgain(): void
    {
        $plan = $this->stagedPlan(10);

        $response = $this->controller($this->job('running', $plan))->chunk($this->chunkRequest(0, 0, 'deadbeef'));

        self::assertSame(422, $response->getStatusCode());
        $this->assertJsonResponse($response, 422, ['ok' => false, 'error' => 'The chunk arrived damaged.', 'data' => ['received' => 0, 'complete' => false]]);
    }

    public function testAnIntactChunkIsAccepted(): void
    {
        $plan = $this->stagedPlan(10);

        $response = $this->controller($this->job('queued', $plan))->chunk($this->chunkRequest(0, 0));

        self::assertSame(200, $response->getStatusCode());
        $this->assertJsonResponse($response, 200, ['ok' => true, 'data' => ['received' => 0, 'complete' => false]]);
        self::assertSame(['received' => 0, 'complete' => false], $this->data($response));
    }

    public function testAChunkWithoutAChecksumIsRefused(): void
    {
        $plan = $this->stagedPlan(10);

        $response = $this->controller($this->job('running', $plan))->chunk($this->chunkRequest(0, 0, ''));

        self::assertSame(400, $response->getStatusCode());
    }

    public function testAChunkForAFileTheUploadDoesNotHaveIsRefused(): void
    {
        $plan = $this->stagedPlan(10);

        $response = $this->controller($this->job('running', $plan))->chunk($this->chunkRequest(5, 0));

        self::assertSame(400, $response->getStatusCode());
    }

    public function testAChunkForAJobThatIsNotAnUploadIsNotFound(): void
    {
        $plan = $this->stagedPlan(10);

        $response = $this->controller($this->job('running', $plan, taskKey: TaskKeys::of(CopyFiles::class)))->chunk($this->chunkRequest(0, 0));

        self::assertSame(404, $response->getStatusCode());
        self::assertFileExists($this->stagingPath($plan));
    }

    public function testCancelStopsTheTaskAndDeletesTheStaging(): void
    {
        $plan = $this->stagedPlan(10);
        $lifecycle = $this->createMock(TaskLifecycleService::class);
        $lifecycle->expects(self::once())->method('cancel')->with(7)->willReturn(Result::successWithArray([]));

        $response = $this->controller($this->job('running', $plan), $lifecycle)
            ->cancel((new Request('POST', '/ui/upload/7/cancel'))->withRouteParams(['id' => '7']));

        self::assertSame(200, $response->getStatusCode());
        $this->assertJsonResponse($response, 200, ['ok' => true]);
        self::assertFileDoesNotExist($this->stagingPath($plan));
    }

    public function testALaunchTheBuilderRefusesQueuesNothing(): void
    {
        $taskHandler = $this->createMock(TaskHandler::class);
        $taskHandler->expects(self::never())->method('launch');

        $response = $this->controller(null, null, $taskHandler)->launch(new Request('POST', '/ui/upload', [], [], [
            'destination_dir' => $this->folder,
            'files'           => [],
        ]));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('No files were chosen.', $this->payload($response)['error']);
    }

    public function testALaunchStagesEveryFileBeforeQueuingTheTask(): void
    {
        $staged = [];
        $taskHandler = $this->createMock(TaskHandler::class);
        $taskHandler->expects(self::once())->method('launch')->willReturnCallback(
            function () use (&$staged): Result {
                $staged = glob($this->folder . '/.tmp/.upload-*-0000.tabularr-part') ?: [];

                return Result::successWithArray(['job_id' => 12]);
            },
        );

        $response = $this->controller(null, null, $taskHandler)->launch(new Request('POST', '/ui/upload', [], [], [
            'destination_dir' => $this->folder,
            'files'           => [['name' => 'a.srt', 'size' => 10]],
        ]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(12, $this->data($response)['job_id']);
        self::assertCount(1, $staged);
    }

    public function testALaunchTheEngineRefusesLeavesNoStagingBehind(): void
    {
        $taskHandler = self::createStub(TaskHandler::class);
        $taskHandler->method('launch')->willReturn(Result::invalidArgumentFailure('Refused.'));

        $response = $this->controller(null, null, $taskHandler)->launch(new Request('POST', '/ui/upload', [], [], [
            'destination_dir' => $this->folder,
            'files'           => [['name' => 'a.srt', 'size' => 10]],
        ]));

        self::assertSame(400, $response->getStatusCode());
        $this->assertJsonResponse($response, 400, ['ok' => false, 'error' => 'Refused.']);
        self::assertDirectoryDoesNotExist($this->folder . '/.tmp');
    }

    /** The dialog's choice reaches the plan the task runs. */
    public function testALaunchCarriesTheConflictPolicyIntoThePlan(): void
    {
        file_put_contents($this->folder . '/a.srt', 'there');
        $launched = [];
        $taskHandler = $this->createMock(TaskHandler::class);
        $taskHandler->expects(self::once())->method('launch')->willReturnCallback(
            static function (array $request) use (&$launched): Result {
                $launched = $request;

                return Result::successWithArray(['job_id' => 12]);
            },
        );

        $response = $this->controller(null, null, $taskHandler)->launch(new Request('POST', '/ui/upload', [], [], [
            'destination_dir' => $this->folder,
            'files'           => [['name' => 'a.srt', 'size' => 10]],
            'on_conflict'     => 'keep_both',
        ]));

        self::assertSame(200, $response->getStatusCode());
        /** @var array<string, mixed> $raw */
        $raw = $launched['plan'] ?? [];
        $plan = UploadPlan::fromArray($raw)->getValue();
        self::assertInstanceOf(UploadPlan::class, $plan);
        self::assertSame(UploadConflictPolicy::KeepBoth, $plan->onConflict);
        self::assertSame([$this->folder . '/a (1).srt'], $plan->targetPaths());
    }

    public function testConflictsListsTheChosenNamesAlreadyInTheFolder(): void
    {
        file_put_contents($this->folder . '/a.srt', 'there');

        $response = $this->controller(null)->conflicts(new Request('POST', '/ui/upload/conflicts', [], [], [
            'destination_dir' => $this->folder,
            'names'           => ['new.mkv', 'a.srt'],
        ]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            [['index' => 1, 'name' => 'a.srt', 'kept_as' => 'a (1).srt', 'is_folder' => false]],
            $this->data($response)['conflicts'],
        );
    }

    public function testConflictsForAFolderThatDoesNotExistIsRefused(): void
    {
        $response = $this->controller(null)->conflicts(new Request('POST', '/ui/upload/conflicts', [], [], [
            'destination_dir' => $this->folder . '/missing',
            'names'           => ['a.srt'],
        ]));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('That folder does not exist.', $this->payload($response)['error']);
    }

    private function stagedPlan(int $size): UploadPlan
    {
        $plan = UploadPlan::fromArray([
            'version'         => 1,
            'staging_id'      => self::STAGING_ID,
            'destination_dir' => $this->folder,
            'entries'         => [['name' => 'a.srt', 'path' => $this->folder . '/a.srt', 'size' => $size]],
        ])->getValue();
        self::assertInstanceOf(UploadPlan::class, $plan);
        self::assertTrue($this->staging->create($this->stagingPath($plan), $size)->isSuccess());

        return $plan;
    }

    private function stagingPath(UploadPlan $plan): string
    {
        return $plan->stagingPathFor($plan->entries()[0]);
    }

    private function job(string $status, UploadPlan $plan, bool $cancelRequested = false, ?string $taskKey = null): TaskJob
    {
        $taskKey ??= TaskKeys::of(UploadFiles::class);
        return self::assertSucceeded(TaskJob::fromRow([
            'id'                  => 7,
            'task_key'             => $taskKey,
            'status'              => $status,
            'plan_json'           => json_encode([
                'version'         => 1,
                'staging_id'      => $plan->stagingId,
                'destination_dir' => $plan->destinationDir,
                'entries'         => array_map(static fn($e): array => [
                    'name' => $e->name, 'path' => $e->path, 'size' => $e->size,
                ], $plan->entries()),
            ]),
            'cancel_requested_at' => $cancelRequested ? '2026-09-23 10:00:00' : null,
        ]));
    }

    private function chunkRequest(int $index, int $offset, string $checksum = self::EMPTY_CRC): Request
    {
        return (new Request('PUT', '/ui/upload/7/' . $index, ['offset' => (string) $offset], [
            UploadController::CHECKSUM_HEADER => $checksum,
        ]))->withRouteParams(['id' => '7', 'index' => (string) $index]);
    }

    /** @return array<mixed> */
    private function payload(Response $response): array
    {
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /** @return array<mixed> */
    private function data(Response $response): array
    {
        $data = $this->payload($response)['data'] ?? null;
        self::assertIsArray($data);

        return $data;
    }

    private function controller(
        ?TaskJob              $job,
        ?TaskLifecycleService $lifecycle = null,
        ?TaskHandler          $taskHandler = null,
        ?ViewRenderer         $renderer = null,
        float                 $freeBytes = PHP_FLOAT_MAX,
        ?\App\Core\Files\UnreachableRootGuard $rootGuard = null,
    ): UploadController {
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('getById')->willReturn($job === null
            ? Result::fileNotFoundFailure('No job.')
            : Result::successWithObject($job));

        $libraryRepository = self::createStub(LibraryRepository::class);
        $libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->libRoot]));
        $guard = new LibraryPathGuard(
            $libraryRepository,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
        );
        $builder = new UploadPlanBuilder(
            $guard,
            FixedWritePolicy::readAndWrite(),
            new ByteFormatter(),
            self::createStub(TrashFileMover::class),
            (new TitleTagPolicyFixture())->service,
            self::createStub(LoggerInterface::class),
            freeSpaceProbe: static fn(string $directory): float => $freeBytes,
            namePlanner: new \App\Tasks\Plans\FileOperationNamePlanner(\Tests\Support\Config\FixedLongNameConfig::policy(), self::createStub(\App\Core\Utils\ResultHandler::class)),
            resultHandler: self::createStub(\App\Core\Utils\ResultHandler::class),
            rootGuard: $rootGuard ?? \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
            scriptTasks: self::createStub(\App\Tasks\Scripts\ScriptTaskMasterSwitch::class),
            subtitleNames: new \App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser(new \App\Core\Utils\LanguageUtils()),
            config: self::createStub(\App\Config\Config::class),
        );

        return new UploadController(
            $builder,
            $this->staging,
            $taskHandler ?? self::createStub(TaskHandler::class),
            $jobs,
            $lifecycle ?? self::createStub(TaskLifecycleService::class),
            $renderer ?? self::createStub(ViewRenderer::class),
            new AskConnectionsOptionsResolver(
                new MediaManagerUpdateOptionsResolver(self::createStub(MediaManagerPathContexts::class), self::createStub(TitlePathResolver::class), new MediaManagerFileRenamers([])),
                new MediaServerNotifyOptionsResolver(
                    self::createStub(LibraryRegistry::class),
                    self::createStub(ConnectionRegistry::class),
                    self::createStub(TitlePathResolver::class),
                ),
            ),
            FixedWritePolicy::readAndWrite(),
            self::createStub(ResultHandler::class),
            self::createStub(LoggerInterface::class),
            new TaskRegistry(),
            $rootGuard ?? \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
        );
    }
}
