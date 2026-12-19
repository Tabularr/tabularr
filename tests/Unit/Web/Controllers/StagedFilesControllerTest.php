<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\History\JobSettingsRepository;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Staging\JoinedInstallUndo;
use App\Tasks\Staging\SplitInstallUndo;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\StagedOutputDecisions;
use App\Tasks\Staging\StagedOutputNotifier;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\User\Manage\AcceptStagedOutput;
use App\Web\Controllers\StagedFilesController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\FileTransferFactory;
use Tests\Support\OutputTempPaths;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Pins staged decisions and their JSON responses at the controller boundary. */
final class StagedFilesControllerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private StagedOutputDecisions $decisions;
    private StagedOutputRepository&Stub $repository;
    private string $root;
    private string|false $previousDataDir;

    protected function setUp(): void
    {
        $this->previousDataDir = getenv('TABULARR_DATA_DIR');
        $this->root = $this->createTemporaryDirectory('staged-controller-data');
        putenv('TABULARR_DATA_DIR=' . $this->root);
        $this->decisions = self::createStub(StagedOutputDecisions::class);
        $this->repository = self::createStub(StagedOutputRepository::class);
        $this->repository->method('keepRejectedOutput')->willReturn(Result::success());
        $this->repository->method('dropRejectedOutputWithoutCopies')->willReturn(Result::success());
    }

    protected function tearDown(): void
    {
        putenv($this->previousDataDir === false ? 'TABULARR_DATA_DIR' : 'TABULARR_DATA_DIR=' . $this->previousDataDir);
    }

    /** @return iterable<string, array{string, mixed, string}> */
    public static function emptyIds(): iterable
    {
        foreach (['accept', 'reject'] as $action) {
            foreach ([null, '', '  ', 5, [], [0, -2, 'bad'], '[]', '0,-1,bad'] as $index => $raw) {
                yield $action . $index => [$action, $raw, 'Choose at least one staged file to ' . $action . '.'];
            }
        }
    }

    /** @param 'accept'|'reject' $action */
    #[DataProvider('emptyIds')]
    public function testEmptySelectionsAreValidationErrors(string $action, mixed $raw, string $message): void
    {
        $this->decisions = $this->createMock(StagedOutputDecisions::class);
        $this->decisions->expects(self::never())->method($action);
        $response = $this->controller()->$action(new Request('POST', '/', [], [], ['ids' => $raw]));
        $this->assertError($response, 400, 'validation_error', $message);
    }

    /** @return iterable<string, array{mixed}> */
    public static function idFormats(): iterable
    {
        yield 'array' => [[4, '7', 4, 0, -3, 'bad']];
        yield 'json' => ['[4,"7",4,0,-3,"bad"]'];
        yield 'csv' => ['4,7,4,0,-3,bad'];
    }

    #[DataProvider('idFormats')]
    public function testAcceptNormalizesIds(mixed $raw): void
    {
        $this->decisions = $this->createMock(StagedOutputDecisions::class);
        $this->decisions->expects(self::once())->method('accept')->with([4, 7])
            ->willReturn(Result::successWithArray([21, 22]));
        $response = $this->controller()->accept(new Request('POST', '/', [], [], ['ids' => $raw]));
        $this->assertResponse($response, 200, ['ok' => true, 'data' => ['job_ids' => [21, 22]], 'error' => null]);
    }

    /** @return iterable<string, array{bool}> */
    public static function skipChoices(): iterable
    {
        yield 'discard' => [false];
        yield 'skip later' => [true];
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function rejectChoices(): iterable
    {
        yield 'discard' => [false, false];
        yield 'skip later' => [true, false];
        yield 'to the trash only' => [false, true];
    }

    /** The skip choice and whether the page said the outputs go to the trash reach Reject. */
    #[DataProvider('rejectChoices')]
    public function testRejectCarriesTheSkipChoice(bool $skip, bool $trashOnly): void
    {
        $this->decisions = $this->createMock(StagedOutputDecisions::class);
        $this->decisions->expects(self::once())->method('reject')->with([4, 7], $skip, $trashOnly)->willReturn(Result::successWithInt(2));
        $response = $this->controller()->reject(new Request('POST', '/', [], [], ['ids' => '4,7,4', 'skip' => $skip ? 'true' : 'false', 'trash_only' => $trashOnly ? '1' : '0']));
        $this->assertResponse($response, 200, ['ok' => true, 'data' => ['rejected' => 2], 'error' => null]);
    }

    /** @return iterable<string, array{string, string, int, string}> */
    public static function failedDecisions(): iterable
    {
        yield 'accept failure' => ['accept', 'databaseFailure', 400, 'staged_accept_failed'];
        yield 'accept no op' => ['accept', 'noOp', 400, 'staged_accept_failed'];
        yield 'reject failure' => ['reject', 'fileSystemFailure', 500, 'staged_reject_failed'];
        yield 'allow missing' => ['allowAgain', 'fileNotFoundFailure', 404, 'allow_again_failed'];
        yield 'allow failure' => ['allowAgain', 'databaseFailure', 500, 'allow_again_failed'];
    }

    /** @param 'accept'|'reject'|'allowAgain' $action */
    #[DataProvider('failedDecisions')]
    public function testADecisionFailureAnswersWithAMessageForTheReader(string $action, string $factory, int $status, string $code): void
    {
        $decisions = self::createStub(StagedOutputDecisions::class);
        $decisions->method($action)->willReturn(Result::$factory('Decision refused.'));
        $this->decisions = $decisions;
        $request = (new Request('POST', '/', [], [], ['ids' => [4], 'media_file_id' => 8]))->withRouteParams(['id' => '12']);
        $this->assertError($this->controller()->$action($request), $status, $code, $factory === 'databaseFailure' ? ReaderMessage::DATABASE_ERROR : 'Decision refused.');
    }

    /** @return iterable<string, array{string, int}> */
    public static function invalidAllowIds(): iterable
    {
        yield 'missing job' => ['0', 8];
        yield 'missing file' => ['12', 0];
        yield 'negative file' => ['12', -2];
    }

    #[DataProvider('invalidAllowIds')]
    public function testAllowAgainRequiresBothIds(string $jobId, int $fileId): void
    {
        $this->decisions = $this->createMock(StagedOutputDecisions::class);
        $this->decisions->expects(self::never())->method('allowAgain');
        $request = (new Request('POST', '/', [], [], ['media_file_id' => $fileId]))->withRouteParams(['id' => $jobId]);
        $this->assertError($this->controller()->allowAgain($request), 400, 'validation_error', 'Invalid task or file ID.');
    }

    public function testAllowAgainReturnsTheLiftedCount(): void
    {
        $this->decisions = $this->createMock(StagedOutputDecisions::class);
        $this->decisions->expects(self::once())->method('allowAgain')->with(12, 8)->willReturn(Result::successWithInt(1));
        $request = (new Request('POST', '/', [], [], ['media_file_id' => '8']))->withRouteParams(['id' => '12']);
        $this->assertResponse($this->controller()->allowAgain($request), 200, ['ok' => true, 'data' => ['allowed' => 1], 'error' => null]);
    }

    public function testRejectionCountRequiresATask(): void
    {
        $this->repository = $this->createMock(StagedOutputRepository::class);
        $this->repository->method('keepRejectedOutput')->willReturn(Result::success());
        $this->repository->method('dropRejectedOutputWithoutCopies')->willReturn(Result::success());
        $this->repository->expects(self::never())->method('countRejections');
        $this->assertError($this->controller()->rejectionCount(new Request('GET', '/', ['task_key' => ' '])), 400, 'validation_error', 'task_key is required.');
    }

    public function testRejectionCountNormalizesItsFilters(): void
    {
        $this->repository = $this->createMock(StagedOutputRepository::class);
        $this->repository->method('keepRejectedOutput')->willReturn(Result::success());
        $this->repository->method('dropRejectedOutputWithoutCopies')->willReturn(Result::success());
        $this->repository->expects(self::once())->method('countRejections')->with('split', [4, 7], ['/library/Show', ' /library/Other '])
            ->willReturn(Result::successWithInt(3));
        $request = new Request('GET', '/', ['task_key' => ' split ', 'file_ids' => '[4,7,4,0]', 'folders' => ['/library/Show', '', ' ', ' /library/Other ']]);
        $this->assertResponse($this->controller()->rejectionCount($request), 200, ['ok' => true, 'data' => ['count' => 3], 'error' => null]);
    }

    public function testRejectionCountFailureReturnsJson(): void
    {
        $this->repository->method('countRejections')->willReturn(Result::databaseFailure('Count unavailable.'));
        $this->assertError($this->controller()->rejectionCount(new Request('GET', '/', ['task_key' => 'split'])), 500, 'rejection_count_failed', ReaderMessage::DATABASE_ERROR);
    }

    #[DataProvider('skipChoices')]
    public function testDiscardRemovesTheOutputOrSettlesAnOutputThatDisappeared(bool $missing): void
    {
        $row = $this->row($missing);
        $this->useRealDecisions($row);
        $response = $this->controller()->reject(new Request('POST', '/', [], [], ['ids' => [4]]));
        $this->assertResponse($response, 200, ['ok' => true, 'data' => ['rejected' => 1], 'error' => null]);
        self::assertSame([false, 'original'], [is_file($row->files[0]->tempPath), file_get_contents($row->sourcePath)]);
    }

    public function testOutsideStagingIsRefused(): void
    {
        $row = $this->row(false);
        $outside = $this->root . '/outside.mkv';
        file_put_contents($outside, 'keep');
        $malformed = new StagedOutput(
            4,
            12,
            'split',
            8,
            $row->sourcePath,
            8,
            1,
            [new StagedFile($outside, $this->root . '/part.mkv', StagedFileRole::Part)],
            4,
            '2026-10-06 12:00:00',
        );
        $this->useRealDecisions($malformed);

        $response = $this->controller()->reject(new Request('POST', '/', [], [], ['ids' => [4]]));

        $this->assertError(
            $response,
            500,
            'staged_reject_failed',
            NameMark::fromStars('Rejected 0 of 1. The rest stay in *Staged Files*: source.mkv: The staged output is outside the output temp folder: ') . PathNormalizer::forDisplay($outside),
        );
        self::assertSame(['keep', 'original'], [file_get_contents($outside), file_get_contents($row->sourcePath)]);
    }

    public function testAcceptQueuesTheInstallBeforeTouchingFiles(): void
    {
        $row = $this->row(false);
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launch')->with(self::callback(self::isAcceptPlan(...)))->willReturn(Result::successWithArray(['job_id' => 30]));
        $this->useRealDecisions($row, $handler);
        $this->assertResponse(
            $this->controller()->accept(new Request('POST', '/', [], [], ['ids' => [4]])),
            200,
            ['ok' => true, 'data' => ['job_ids' => [30]], 'error' => null],
        );
        self::assertSame(['output', 'original'], [file_get_contents($row->files[0]->tempPath), file_get_contents($row->sourcePath)]);
    }

    /** @param array{task_key: string, plan: array{entries: list<array{staged_id: int}>}} $input */
    private static function isAcceptPlan(array $input): bool
    {
        return $input['task_key'] === TaskKeys::of(AcceptStagedOutput::class) && $input['plan']['entries'][0]['staged_id'] === 4;
    }

    /** Creates an output and its original inside the temporary data root. */
    private function row(bool $missing): StagedOutput
    {
        mkdir($this->root . '/.tmp');
        file_put_contents($this->root . '/source.mkv', 'original');
        $temp = $this->root . '/.tmp/output.mkv';
        if (!$missing) {
            file_put_contents($temp, 'output');
        }
        return new StagedOutput(
            4,
            12,
            'split',
            8,
            $this->root . '/source.mkv',
            8,
            1,
            [
                new StagedFile($temp, $this->root . '/part.mkv', StagedFileRole::Part),
                new StagedFile($this->root . '/source.mkv', $this->root . '/Originals/source.mkv', StagedFileRole::Archive),
            ],
            6,
            '2026-10-06 12:00:00',
        );
    }

    /** Uses real file decisions with isolated repository and task boundaries. */
    private function useRealDecisions(StagedOutput $row, ?TaskHandler $handler = null): void
    {
        $this->repository->method('findMany')->willReturn(Result::successWithArray([$row]));
        $this->repository->method('idsBeingAccepted')->willReturn(Result::successWithArray([]));
        $this->repository->method('delete')->willReturn(Result::successWithInt(1));
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('getById')->willReturn(Result::fileNotFoundFailure('No run.'));
        $settings = self::createStub(JobSettingsRepository::class);
        $settings->method('forJob')->willReturn(Result::successWithArray([]));
        $lifecycle = self::createStub(TaskJobLifecycleRepository::class);
        $lifecycle->method('updateJobFileStatus')->willReturn(Result::successWithInt(1));
        if (!is_dir($this->root . '/.trash')) {
            mkdir($this->root . '/.trash');
        }
        $logger = FileTransferFactory::silentLogger();
        $copies = self::createStub(\App\Library\Files\TrashCopyRepository::class);
        $copies->method('record')->willReturn(Result::successWithInt(1));
        $this->decisions = new StagedOutputDecisions(
            $this->repository,
            $handler ?? self::createStub(TaskHandler::class),
            $jobs,
            $settings,
            $lifecycle,
            self::createStub(StagedOutputNotifier::class),
            FileTransferFactory::sameDevice(),
            new \Tests\Support\FlatTrashPathProvider(fn(): string => $this->root . '/.trash'),
            OutputTempPaths::alwaysReturning($this->root . '/.tmp/unused'),
            new ResultHandler($logger),
            $logger,
            new TaskRegistry(),
            $copies,
            self::createStub(\App\Streaming\HlsSessionStopper::class),
            new JoinedInstallUndo(FileTransferFactory::sameDevice(), FixedLongNameConfig::policy(), new ResultHandler($logger), $logger),
            new SplitInstallUndo(FileTransferFactory::sameDevice(), FixedLongNameConfig::policy(), new ResultHandler($logger), $logger),
        );
    }

    private function controller(): StagedFilesController
    {
        $logger = FileTransferFactory::silentLogger();
        return new StagedFilesController($this->decisions, $this->repository, new ResultHandler($logger), $logger, self::createStub(\App\Tasks\Execution\StagedRerun::class), self::createStub(\App\Tasks\Execution\TimelineAdjustment::class), self::createStub(\App\Tasks\Execution\ItemsAdjustment::class));
    }

    /** @param array<string, mixed> $payload */
    private function assertResponse(Response $response, int $status, array $payload): void
    {
        self::assertSame(
            [$status, 'application/json; charset=UTF-8', $payload],
            [$response->getStatusCode(), $response->getHeaders()['Content-Type'] ?? '', json_decode($response->getBody(), true)],
        );
    }

    private function assertError(Response $response, int $status, string $code, string $message): void
    {
        $this->assertResponse($response, $status, ['ok' => false, 'error' => ['code' => $code, 'message' => $message, 'meta' => []]]);
    }
}
