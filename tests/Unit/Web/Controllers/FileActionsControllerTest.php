<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Models\MediaFile;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\FileRestoreLauncher;
use App\Tasks\System\FileRestoreSystemTask;
use App\Web\Controllers\FileActionsController;
use App\Web\Http\Request;
use App\Web\Security\CsrfService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FileLookup;
use Tests\Support\Files\UnreadableMediaFiles;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * FileActionsController drives the restore endpoint.
 * Each test feeds a fake Request and asserts the HTTP status, the JSON body, and
 * the task launches.
 */
#[AllowMockObjectsWithoutExpectations]
final class FileActionsControllerTest extends TestCase
{
    use UnreadableMediaFiles;
    use CreatesTemporaryDirectories;
    /** @var MediaFileRepository&Stub */
    private MediaFileRepository $files;
    /** @var CsrfService&Stub */
    private CsrfService $csrf;
    /** @var ResultHandler&Stub */
    private ResultHandler $resultHandler;
    /** @var TaskHandler&MockObject */
    private TaskHandler $taskHandler;
    private FileActionsController $controller;

    protected function setUp(): void
    {
        $this->files = self::createStub(MediaFileRepository::class);
        $this->files->method('findFileById')->willReturnCallback(FileLookup::answering(static fn(int $id): ?MediaFile => match ($id) {
            5 => MediaFile::fromRow(['id' => 5, 'file_path' => '/media/Show/a.mkv', 'deleted_at' => '2026-10-01 00:00:00']),
            6 => MediaFile::fromRow(['id' => 6, 'file_path' => '/media/Show/b.mkv']),
            default => null,
        }));
        $this->csrf = self::createStub(CsrfService::class);
        $this->resultHandler = self::createStub(ResultHandler::class);
        $this->taskHandler = $this->createMock(TaskHandler::class);
        $logger = self::createStub(LoggerInterface::class);
        $this->controller = new FileActionsController(
            $logger,
            new FileRestoreLauncher($this->taskHandler, new TaskRegistry(), $this->resultHandler),
            $this->files,
            $this->resultHandler,
        );
    }

    // restore

    public function testRestoreRejectsInvalidId(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);

        $response = $this->controller->restore($this->request(route: 0));

        $this->assertSame(400, $response->getStatusCode());
    }

    public function testRestoreQueuesRestoreFileForTheVersionsPath(): void
    {
        $this->taskHandler->expects(self::once())->method('launch')->with([
            'task_key'       => TaskKeys::of(FileRestoreSystemTask::class),
            'media_file_id'  => 5,
            'options'        => ['restore_media_file_id' => 5],
            'target_paths'   => ['/media/Show/a.mkv'],
            'trigger_source' => 'manual',
        ])->willReturn(Result::successWithArray(['job_id' => 7, 'status' => 'starting']));

        $response = $this->controller->restore($this->request(route: 5));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['job_id' => 7, 'status' => 'starting'], $this->json($response->getBody())['data']);
    }

    /** An unknown version and the live version are refused before a job exists. */
    /** A version the database did not answer about is unavailable, never "no record of this version". */
    public function testAVersionReadThatFailsAnswersUnavailableAndLaunchesNothing(): void
    {
        $this->taskHandler->expects(self::never())->method('launch');
        $controller = new FileActionsController(
            self::createStub(LoggerInterface::class),
            new FileRestoreLauncher($this->taskHandler, new TaskRegistry(), $this->resultHandler),
            $this->unreadableMediaFiles($this->createTemporaryDirectory('unreadable')),
            $this->resultHandler,
        );

        self::assertSame(503, $controller->restore($this->request(route: 5))->getStatusCode());
    }

    public function testAnUnknownOrLiveVersionLaunchesNothing(): void
    {
        $this->taskHandler->expects(self::never())->method('launch');

        self::assertSame(404, $this->controller->restore($this->request(route: 99))->getStatusCode());
        $live = $this->controller->restore($this->request(route: 6));
        self::assertSame(409, $live->getStatusCode());
        self::assertStringContainsString('already the live file', $live->getBody());
    }

    public function testARefusedLaunchAnswersAConflictWithItsReason(): void
    {
        $this->taskHandler->method('launch')->willReturn(Result::invalidArgumentFailure('Restore File Version cannot run: the library is read only.'));

        $response = $this->controller->restore($this->request(route: 5));

        self::assertSame(409, $response->getStatusCode());
        self::assertStringContainsString('the library is read only', $response->getBody());
    }

    // Helpers

    /**
     * @param array<string, mixed> $body
     * @return Request&MockObject
     */
    private function request(int $route = 0, array $body = []): Request
    {
        /** @var Request&MockObject $request */
        $request = self::createStub(Request::class);
        $request->method('getIntRoute')->willReturn($route);
        $request->method('getBodyParam')->willReturnCallback(
            fn(string $key, mixed $default = null): mixed => $body[$key] ?? $default,
        );
        $request->method('getHeader')->willReturn('example.test');
        return $request;
    }

    /** @return array<string, mixed> */
    private function json(string $body): array
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        return $decoded;
    }
}
