<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryAffinityRefresh;
use App\Library\Libraries\LibraryRepository;
use App\Library\ValueObjects\ScanGates;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Services\LibraryScanService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/** Pins scan queue responses without starting a worker. */
final class LibraryScanServiceTest extends TestCase
{
    /** A supplied directory bypasses configured paths and absent launch flags use their defaults. */
    public function testScopedScanTrimsItsPathAndUsesMissingLaunchDefaults(): void
    {
        $repository = $this->createMock(LibraryRepository::class);
        $repository->expects(self::never())->method('listActivePaths');
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launch')->with([
            'task_key' => TaskKeys::scan('scan'), 'target_paths' => ['/library/scoped'], 'trigger_source' => 'scan-all',
        ])->willReturn(Result::successWithArray([]));
        $response = $this->service($repository, $handler)->queueScansForPaths(null, scopedPath: ' /library/scoped ');
        self::assertSame(200, $response->getStatusCode());
        $body = json_decode($response->getBody(), true);
        self::assertIsArray($body);
        self::assertSame([
            'queued' => [['paths' => ['/library/scoped'], 'job_id' => 0]], 'queued_count' => 1, 'scanned_paths_count' => 1,
            'deduplicated' => false, 'queued_only' => false,
        ], $body['data']);
    }

    /** A folder scan with no folder never reaches the task, which reads no target as every library. */
    public function testAFolderScanWithNoFolderIsRefused(): void
    {
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');

        $launched = $this->service(self::createStub(LibraryRepository::class), $handler)->launchForFolders([' ', ''], ScanGates::scan(), 'external');

        self::assertTrue($launched->isInvalidArgumentFailure());
    }

    /** Failed prerequisites never launch a scan. */
    #[DataProvider('refusedScopes')]
    public function testAnUnusableScopeReturnsItsError(string $scenario, int $status, string $error): void
    {
        $repository = self::createStub(LibraryRepository::class);
        $repository->method('listActivePaths')->willReturn(match ($scenario) {
            'paths' => Result::databaseFailure('no such table: libraries'),
            'empty' => Result::successWithArray([]),
            default => Result::successWithArray([' ', "\t"]),
        });
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');

        $affinity = $scenario === 'affinity' ? Result::databaseFailure('no such table: libraries') : Result::success();
        $response = $this->service($repository, $handler, $affinity)->queueScansForPaths([7]);

        self::assertSame([$status, ['ok' => false, 'error' => $error]], [
            $response->getStatusCode(), json_decode($response->getBody(), true),
        ]);
    }

    /** @return iterable<string, array{string, int, string}> */
    public static function refusedScopes(): iterable
    {
        yield 'affinity failure' => ['affinity', 500, ReaderMessage::DATABASE_ERROR];
        yield 'path query failure' => ['paths', 500, ReaderMessage::DATABASE_ERROR];
        yield 'no configured paths' => ['empty', 400, 'No library paths configured for scan.'];
        yield 'blank paths' => ['blank', 400, 'No valid library paths after filtering.'];
    }

    /** A launch failure differs from a scan already running. */
    #[DataProvider('refusedLaunches')]
    public function testLaunchRefusalsReachTheCaller(bool $alreadyRunning): void
    {
        $repository = self::createStub(LibraryRepository::class);
        $repository->method('listActivePaths')->willReturn(Result::successWithArray(['/library']));
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturn(
            $alreadyRunning ? Result::noOp('running') : Result::runtimeFailure('worker refused'),
        );

        $response = $this->service($repository, $handler)->queueScansForPaths(null);

        $body = $alreadyRunning
            ? ['ok' => false, 'error' => 'Scan already running for these paths.', 'data' => ['queued' => [], 'scanned_paths' => ['/library']]]
            : ['ok' => false, 'error' => 'worker refused'];
        self::assertSame([$alreadyRunning ? 409 : 500, $body, $alreadyRunning ? '{"refresh-scan-button":"body"}' : null], [
            $response->getStatusCode(), json_decode($response->getBody(), true), $response->getHeaders()['HX-Trigger'] ?? null,
        ]);
    }

    /** @return iterable<string, array{bool}> */
    public static function refusedLaunches(): iterable
    {
        yield 'failed' => [false];
        yield 'already running' => [true];
    }

    /** Queue responses distinguish new work from a repeated request. */
    #[DataProvider('queueOutcomes')]
    public function testQueueOutcomePreservesThePathsAndFlags(bool $deduplicated, bool $queuedOnly, string $message): void
    {
        $repository = $this->createMock(LibraryRepository::class);
        $repository->expects(self::once())->method('listActivePaths')->with([7])
            ->willReturn(Result::successWithArray([' /library/a ', '/library/a', ' ', '/library/b']));
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launch')->with([
            'task_key' => TaskKeys::scan('scan-and-update'), 'target_paths' => ['/library/a', '/library/b'],
            'trigger_source' => 'manual', 'scan_gates' => 'scan-and-update',
        ])->willReturn(Result::successWithArray(['job_id' => 42, 'deduplicated' => $deduplicated, 'queued_only' => $queuedOnly]));

        $response = $this->service($repository, $handler)->queueScansForPaths([7], ScanGates::scanAndUpdate());

        self::assertSame([200, [
            'ok' => true, 'message' => $message, 'data' => [
                'queued' => [['paths' => ['/library/a', '/library/b'], 'job_id' => 42]],
                'queued_count' => $deduplicated ? 0 : 1, 'scanned_paths_count' => 2,
                'deduplicated' => $deduplicated, 'queued_only' => $queuedOnly,
            ],
        ], '{"refresh-scan-button":"body","refresh":"#sidebar-scan-activity"}'], [
            $response->getStatusCode(), json_decode($response->getBody(), true), $response->getHeaders()['HX-Trigger'] ?? null,
        ]);
    }

    /** @return iterable<string, array{bool, bool, string}> */
    public static function queueOutcomes(): iterable
    {
        yield 'new scan' => [false, false, 'Queued a scan of 2 folders.'];
        yield 'behind a running scan' => [false, true, 'Queued a scan of 2 folders behind the running scan.'];
        yield 'already queued' => [true, true, 'This scan is already queued as job #42, so nothing was added.'];
    }

    /** @param Result<mixed>|null $affinity what the launch's affinity recompute answers, a success by default */
    private function service(LibraryRepository $repository, TaskHandler $handler, ?Result $affinity = null): LibraryScanService
    {
        $logger = self::createStub(LoggerInterface::class);
        $refresh = self::createStub(LibraryAffinityRefresh::class);
        $refresh->method('recomputeIfPathsMoved')->willReturn($affinity ?? Result::success());

        return new LibraryScanService($repository, $refresh, $handler, new ResultHandler($logger), $logger, new TaskRegistry());
    }
}
