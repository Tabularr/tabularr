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
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\SystemTaskLines;
use Tests\Support\Tasks\TaskKeys;

final class RereadMediaInfoSystemTaskTest extends TestCase
{
    private function context(): TaskExecutionContext
    {
        return new TaskExecutionContext(
            jobId      : 7,
            taskKey     : TaskKeys::of(RereadMediaInfoSystemTask::class),
            config     : ['target_paths' => ['/media/shows']],
            targetPaths: ['/media/shows'],
            mediaFileId: null,
        );
    }

    public function testExecuteReturnsSummaryMappedFromMediaInfoStats(): void
    {
        $service = self::createStub(MediaInfoService::class);
        // refreshed to succeeded ("did the work"); skipped to completed ("up to date").
        $service->method('populateForLibraryForceRefresh')->willReturn(
            ['processed' => 10, 'refreshed' => 6, 'skipped' => 3, 'failed' => 1, 'gone' => 0],
        );

        $task = new RereadMediaInfoSystemTask(new \App\Core\Utils\SystemMonotonicClock(), $service, self::createStub(LoggerInterface::class), self::progressFactory());
        $result = $task->execute($this->context(), self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        $this->assertTrue($result->isSuccess());
        $summary = $result->getValue();
        $this->assertInstanceOf(TaskRunSummary::class, $summary);
        $this->assertSame(10, $summary->total);
        $this->assertSame(6, $summary->changed);
        $this->assertSame(1, $summary->failed);
        $this->assertSame(0, $summary->skipped);
        // 6 refreshed + 3 no-op = 9 evaluated (10 processed − 1 failed).
        $this->assertSame(9, $summary->evaluated);
        $this->assertSame(1, $summary->failed);
        // Item failures at normal finalization ⇒ completed_with_errors, not a
        // run-level 'failed'.
        $this->assertSame('completed_with_errors', $summary->terminalStatus());
    }

    public function testExecuteAdvancesProgressInsteadOfFreezingAt20(): void
    {
        // The service invokes the progress callback as files are processed; the
        // task must translate that into rising percents so the bar never sticks.
        $service = self::createStub(MediaInfoService::class);
        $service->method('populateForLibraryForceRefresh')->willReturnCallback(
            function (array $paths, WorkProgressListener $progress): array {
                $progress->advance(5, 10);
                $progress->advance(10, 10);
                return ['processed' => 10, 'refreshed' => 10, 'skipped' => 0, 'failed' => 0, 'gone' => 0];
            },
        );

        $runningPercents = [];
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(
            function (string $status, int $percent, string $message, ?string $file = null, string $level = 'info', array $extra = []) use (&$runningPercents): void {
                if ($status === 'running') {
                    $runningPercents[] = $percent;
                }
            },
        );

        $task = new RereadMediaInfoSystemTask(new \App\Core\Utils\SystemMonotonicClock(), $service, self::createStub(LoggerInterface::class), self::progressFactory());
        $executeResult = $task->execute($this->context(), $reporter);
        SystemTaskLines::assertLeavesTheCountToTheBar($executeResult);
        $this->assertTrue($executeResult->isSuccess());

        // Read the reported percents once. `$runningPercents` is captured by reference by
        // the reporter closure above, so every assertion below would otherwise be reading a
        // variable that is still writable -- which is also why the non-empty check could
        // not narrow it for `max()`.
        $percents = $runningPercents;

        // A `fail()` rather than `assertNotEmpty()`: this has to establish non-emptiness for
        // the `max()` below, and only the early return narrows the type.
        if ($percents === []) {
            self::fail('the reporter never reported a running percent');
        }

        // Progress must climb past the initial 20% floor and reach the 95% cap.
        $this->assertGreaterThan(20, max($percents));
        $this->assertContains(95, $percents);
        // Percents are monotonic (throttled to whole-number increases only).
        $sorted = $percents;
        sort($sorted);
        $this->assertSame($sorted, $percents);
    }

    private static function progressFactory(): MediaInfoTaskProgressFactory
    {
        return new MediaInfoTaskProgressFactory(new MediaInfoCheckProgressFactory(new SpyLogger(), new SettableMonotonicClock()));
    }
}
