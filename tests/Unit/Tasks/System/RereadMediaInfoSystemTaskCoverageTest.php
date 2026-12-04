<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Core\Logging\LoggerInterface;
use App\Core\Progress\WorkProgressListener;
use App\MediaInfo\Services\MediaInfoCheckProgressFactory;
use App\MediaInfo\Services\MediaInfoService;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\TaskRunSummary;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\System\MediaInfoTaskProgressFactory;
use App\Tasks\System\RereadMediaInfoSystemTask;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Tasks\TaskKeys;

final class RereadMediaInfoSystemTaskCoverageTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>, list<string>, bool}> */
    public static function validationCases(): iterable
    {
        yield 'empty' => [[], [], false];
        yield 'config' => [['target_paths' => ['/configured']], [], true];
        yield 'context' => [[], ['/context'], true];
        yield 'wrong config type' => [['target_paths' => null], ['/context'], true];
    }

    /**
     * @param array<string, mixed> $config
     * @param list<string> $paths
     */
    #[DataProvider('validationCases')]
    public function testValidationRequiresAScope(array $config, array $paths, bool $valid): void
    {
        $task = new RereadMediaInfoSystemTask(new \App\Core\Utils\SystemMonotonicClock(), self::createStub(MediaInfoService::class), self::createStub(LoggerInterface::class), self::progressFactory());
        $result = $task->validate($this->context($config, $paths));
        self::assertSame([$valid, !$valid], [$result->isSuccess(), $result->isInvalidArgumentFailure()]);
    }

    public function testMissingScopeFailsBeforeCallingTheService(): void
    {
        $service = $this->createMock(MediaInfoService::class);
        $service->expects(self::never())->method('populateForLibraryForceRefresh');
        $reporter = $this->createMock(TaskProgressReporter::class);
        $reporter->expects(self::once())->method('emit')->with('failed', 0, 'No target paths provided.', null, 'error');
        $result = (new RereadMediaInfoSystemTask(new \App\Core\Utils\SystemMonotonicClock(), $service, self::createStub(LoggerInterface::class), self::progressFactory()))->execute($this->context([], []), $reporter);
        self::assertTrue($result->isInvalidArgumentFailure());
    }

    /** @return iterable<string, array{array<string, mixed>, list<string>, list<string>}> */
    public static function scopes(): iterable
    {
        yield 'trim config' => [['target_paths' => [' ', ' /configured ', '']], ['/context'], ['/configured']];
        yield 'empty config fallback' => [['target_paths' => [' ', '']], ['/context'], ['/context']];
    }

    /**
     * @param array<string, mixed> $config
     * @param list<string> $paths
     * @param list<string> $expected
     */
    #[DataProvider('scopes')]
    public function testScopeAndProgressStayBounded(array $config, array $paths, array $expected): void
    {
        $service = $this->createMock(MediaInfoService::class);
        $service->expects(self::once())->method('populateForLibraryForceRefresh')->with($expected, self::isInstanceOf(WorkProgressListener::class))->willReturnCallback(
            static function (array $paths, WorkProgressListener $progress): array {
                foreach ([[0, 0], [1, 1000], [5, 10], [4, 10], [11, 10]] as [$done, $total]) {
                    $progress->advance($done, $total);
                }
                return ['processed' => 10, 'refreshed' => 0, 'skipped' => 10, 'failed' => 0, 'gone' => 0];
            },
        );
        $events = [];
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(static function (string $status, int $percent, string $message) use (&$events): void {
            $events[] = [$status, $percent, $message];
        });
        $result = (new RereadMediaInfoSystemTask(new \App\Core\Utils\SystemMonotonicClock(), $service, self::createStub(LoggerInterface::class), self::progressFactory()))->execute($this->context($config, $paths), $reporter);
        self::assertTrue($result->isSuccess());
        // Every count reaches the reporter, which spaces its writes. A count that would move
        // the bar back holds it where it was.
        self::assertSame([
            ['running', 10, 'Starting MediaInfo force refresh.'],
            ['running', 20, 'Refreshing MediaInfo...'],
            ['running', 20, 'Checked 0 of 0 files.'],
            ['running', 20, 'Checked 1 of 1,000 files.'],
            ['running', 57, 'Checked 5 of 10 files.'],
            ['running', 57, 'Checked 4 of 10 files.'],
            ['running', 95, 'Checked 11 of 10 files.'],
        ], $events);
    }

    /** @return iterable<string, array{int, int, int, int, string}> */
    public static function outcomes(): iterable
    {
        yield 'empty' => [0, 0, 0, 0, 'completed'];
        yield 'refreshed' => [3, 3, 0, 0, 'completed'];
        yield 'already fresh' => [3, 0, 3, 0, 'completed'];
        yield 'all failed' => [3, 0, 0, 3, 'completed_with_errors'];
        yield 'inconsistent tally clamp' => [1, 0, 0, 2, 'completed_with_errors'];
    }

    #[DataProvider('outcomes')]
    public function testSummaryMapsRefreshOutcomes(int $processed, int $refreshed, int $skipped, int $failed, string $terminal): void
    {
        $service = self::createStub(MediaInfoService::class);
        $service->method('populateForLibraryForceRefresh')->willReturn(compact('processed', 'refreshed', 'skipped', 'failed'));
        $result = (new RereadMediaInfoSystemTask(new \App\Core\Utils\SystemMonotonicClock(), $service, self::createStub(LoggerInterface::class), self::progressFactory()))->execute($this->context([], ['/context']), self::createStub(TaskProgressReporter::class));
        self::assertTrue($result->isSuccess());
        /** @var TaskRunSummary $summary */
        $summary = $result->getValue();
        self::assertSame([$processed, max(0, $processed - $failed), $failed, 0, $refreshed, $terminal], [$summary->total, $summary->evaluated, $summary->failed, $summary->skipped, $summary->changed, $summary->terminalStatus()]);
    }

    /**
     * @param array<string, mixed> $config
     * @param list<string> $paths
     */
    private function context(array $config, array $paths): TaskExecutionContext
    {
        return new TaskExecutionContext(7, TaskKeys::of(RereadMediaInfoSystemTask::class), $config, $paths, null);
    }

    private static function progressFactory(): MediaInfoTaskProgressFactory
    {
        return new MediaInfoTaskProgressFactory(new MediaInfoCheckProgressFactory(new SpyLogger(), new SettableMonotonicClock()));
    }
}
