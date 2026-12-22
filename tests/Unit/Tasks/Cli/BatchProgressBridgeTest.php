<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Cli;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\Events\TaskProgressEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Batch\Progress\DiscoveredFilesRecorder;
use App\Tasks\Cli\BatchProgressBridge;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * Pins the CLI progress listener's mirroring decisions: every callback is a
 * no-op until a job is registered; once registered, onFileProgress mirrors the
 * computed percent + line into the repository and Mercure, onFileStatusChanged
 * forwards the file mutation, and onFilesDiscovered seeds via the recorder then
 * publishes. All collaborators are mockable (non-final / interfaces).
 *
 * Signal handling is pcntl-only (absent on Windows) and the ob-based output
 * capture writes to STDOUT; those process-scoped concerns are documented as out
 * of unit scope below. Every test that register()s also teardown()s to release
 * the output buffer register() opens.
 */
#[AllowMockObjectsWithoutExpectations]
final class BatchProgressBridgeTest extends TestCase
{
    /** @var TaskJobLifecycleRepository&\PHPUnit\Framework\MockObject\MockObject */
    private TaskJobLifecycleRepository $repo;

    /** @var MercurePublisher&\PHPUnit\Framework\MockObject\MockObject */
    private MercurePublisher $publisher;

    /** @var DiscoveredFilesRecorder&\PHPUnit\Framework\MockObject\MockObject */
    private DiscoveredFilesRecorder $recorder;

    private BatchProgressBridge $bridge;

    protected function setUp(): void
    {
        $this->repo = $this->createMock(TaskJobLifecycleRepository::class);
        $this->publisher = $this->createMock(MercurePublisher::class);
        $this->recorder = $this->createMock(DiscoveredFilesRecorder::class);

        $this->bridge = new BatchProgressBridge(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->repo,
            $this->publisher,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $this->recorder,
            new \App\Tasks\Batch\Progress\RunStopWrites(self::createStub(\App\Core\Logging\LoggerInterface::class), self::createStub(\App\Core\Database\MainConnection::class)),
        );
    }

    // Gating: nothing fires before register()

    public function testOnFileProgressIsNoOpWhenNotRegistered(): void
    {
        $this->repo->expects(self::never())->method('updateProgress');
        $this->publisher->expects(self::never())->method('publishTaskEvent');

        $this->bridge->onFileProgress('/media/a.mkv', 1, 2);
    }

    /** CLI progress honors the elapsed cadence even when the clock starts at zero. */
    public function testProgressThrottleUsesTheMonotonicBoundary(): void
    {
        $clock = new \Tests\Support\Clock\SettableMonotonicClock(0.0);
        $bridge = new BatchProgressBridge(
            $clock,
            $this->repo,
            $this->publisher,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $this->recorder,
            new \App\Tasks\Batch\Progress\RunStopWrites(self::createStub(\App\Core\Logging\LoggerInterface::class), self::createStub(\App\Core\Database\MainConnection::class)),
        );
        $this->repo->expects(self::exactly(2))->method('updateProgress')->willReturn(Result::success());
        $this->publisher->method('publishTaskEvent')->willReturn(Result::success());
        $bridge->register(42, 'task', ['/media']);
        try {
            $bridge->onFileProgress('/media/a.mkv', 1, 10);
            $clock->advance(\App\Config\SettingsRegistry::TASK_PROGRESS_EMIT_INTERVAL_SECONDS - 0.01);
            $bridge->onFileProgress('/media/b.mkv', 2, 10);
            $clock->advance(0.01);
            $bridge->onFileProgress('/media/c.mkv', 3, 10);
        } finally {
            $bridge->teardown();
        }
    }

    public function testOnFileStatusChangedIsNoOpWhenNotRegistered(): void
    {
        $this->publisher->expects(self::never())->method('publishFileUpdated');

        $this->bridge->onFileStatusChanged('changed', 99);
    }

    public function testOnFilesDiscoveredIsNoOpWhenNotRegistered(): void
    {
        $this->recorder->expects(self::never())->method('record');
        $this->publisher->expects(self::never())->method('publishTaskEvent');

        $this->bridge->onFilesDiscovered(['/a'], 1, 1);
    }

    // Registered behavior

    public function testOnFileProgressMirrorsComputedPercentAndLine(): void
    {
        // 5/10 to floor(0.5 * 95) = 47, clamped into [6,95] to 47.
        $this->repo->expects(self::once())
            ->method('updateProgress')
            ->with(42, 'running', 47, 'Processing file 5/10: a.mkv')
            ->willReturn(Result::success());

        $this->publisher->expects(self::once())
            ->method('publishTaskEvent')
            ->with(42, self::isInstanceOf(TaskProgressEvent::class))
            ->willReturn(Result::success());

        $this->bridge->register(42, 'my-task', ['/media']);
        try {
            $this->bridge->onFileProgress('/media/a.mkv', 5, 10);
        } finally {
            $this->bridge->teardown();
        }
    }

    /**
     * A run from the command line writes its step list with its lines and says what it asks the
     * connections and what it waits for, as a run of the task worker does, so the Tasks page
     * does not show it stuck while it asks the connections or waits for Plex.
     */
    public function testARegisteredRunWritesItsStepsAndItsConnectionLines(): void
    {
        $written = [];
        $this->repo->method('updateProgress')->willReturnCallback(function (int $jobId, string $status, int $percent, ?string $line, ?string $raw = null, ?string $stages = null) use (&$written): Result {
            $written[] = [$line, $stages];

            return Result::success();
        });
        $this->publisher->method('publishTaskEvent')->willReturn(Result::success());
        $stages = new \App\Tasks\Execution\Support\BatchRunStages(true);

        $this->bridge->register(42, 'my-task', ['/media'], $stages);
        try {
            $this->bridge->onFileProgress('/media/Show/a.mkv', 1, 1);
            $this->bridge->onUpdateStarted('/media/Show');
            $this->bridge->onUpdateWaits(10, 'Plex');
            $this->bridge->onUpdateFinished();
            $stages->processed(0);
            $this->bridge->writeSteps(95, \App\Tasks\Execution\Support\BatchRunStages::FINALIZING_LINE);
        } finally {
            $this->bridge->teardown();
        }

        self::assertSame([
            'Processing file 1/1: a.mkv',
            'Asking connections to rescan Show…',
            'Waiting for Plex to list 10 moved titles at their new folders before it refreshes them.',
            'Connections asked.',
            'Task processing is complete. Finalizing the task.',
        ], array_column($written, 0));
        foreach ($written as [$line, $json]) {
            self::assertNotNull($json, 'every write carries the step list: ' . $line);
        }
    }

    public function testOnFileProgressPercentFloorsAtSix(): void
    {
        // 0/10 is the final-step guard's opposite; a tiny ratio must clamp up to 6.
        $this->repo->expects(self::once())
            ->method('updateProgress')
            ->with(7, 'running', 6, self::anything())
            ->willReturn(Result::success());
        $this->publisher->method('publishTaskEvent')->willReturn(Result::success());

        $this->bridge->register(7, 't', ['/m']);
        try {
            $this->bridge->onFileProgress('/m/x.mkv', 0, 10);
        } finally {
            $this->bridge->teardown();
        }
    }

    public function testOnFileStatusChangedForwardsFileMutation(): void
    {
        $this->publisher->expects(self::once())
            ->method('publishFileUpdated')
            ->with(7, 'converted', 1234)
            ->willReturn(Result::success());

        $this->bridge->register(7, 't', ['/m']);
        try {
            $this->bridge->onFileStatusChanged('converted', 1234);
        } finally {
            $this->bridge->teardown();
        }
    }

    public function testOnFilesDiscoveredRecordsThenPublishes(): void
    {
        $this->recorder->expects(self::once())
            ->method('record')
            ->willReturn(\App\Core\Models\Result::successWithInt(3)); // fresh count >= 1 to an event is published

        $this->publisher->expects(self::once())
            ->method('publishTaskEvent')
            ->with(9, self::isInstanceOf(TaskProgressEvent::class))
            ->willReturn(Result::success());

        $this->bridge->register(9, 't', ['/m']);
        try {
            $this->bridge->onFilesDiscovered(['/m/a'], 1, 1);
        } finally {
            $this->bridge->teardown();
        }
    }

    public function testUnregisteredTeardownPreservesTheCallersBuffer(): void
    {
        $initial = ob_get_level();
        ob_start();
        try {
            self::assertSame('', $this->bridge->teardown());
            self::assertSame($initial + 1, ob_get_level());
        } finally {
            while (ob_get_level() > $initial) {
                ob_end_clean();
            }
        }
    }

    public function testRepeatedTeardownPreservesTheCallersBuffer(): void
    {
        $initial = ob_get_level();
        ob_start();
        try {
            $this->bridge->register(1, 'task', []);
            self::assertSame($initial + 2, ob_get_level());
            $this->bridge->teardown();
            self::assertSame($initial + 1, ob_get_level());
            $this->bridge->teardown();
            // @phpstan-ignore staticMethod.alreadyNarrowedType (teardown() ends an output buffer, which PHPStan does not see change ob_get_level())
            self::assertSame($initial + 1, ob_get_level());
        } finally {
            while (ob_get_level() > $initial) {
                ob_end_clean();
            }
        }
    }

    public function testTeardownLeavesABufferAboveTheCaptureOpen(): void
    {
        $initial = ob_get_level();
        $this->bridge->register(1, 'task', []);
        ob_start();
        try {
            $this->bridge->teardown();
            self::assertSame($initial + 2, ob_get_level());
            ob_end_clean();
            $this->bridge->teardown();
            self::assertSame($initial, ob_get_level());
        } finally {
            while (ob_get_level() > $initial) {
                ob_end_clean();
            }
        }
    }

    public function testTeardownPreservesABufferReplacingAnExternallyClosedCapture(): void
    {
        $initial = ob_get_level();
        $this->bridge->register(1, 'task', []);
        ob_end_clean();
        ob_start();
        try {
            $this->bridge->teardown();
            self::assertSame($initial + 1, ob_get_level());
        } finally {
            while (ob_get_level() > $initial) {
                ob_end_clean();
            }
        }
    }

    // Lifecycle

    public function testTeardownResetsRegistrationSoCallbacksGoQuietAgain(): void
    {
        $this->bridge->register(5, 't', ['/m']);
        $this->bridge->teardown();

        // After teardown the job id is cleared, so a late callback must not publish.
        $this->publisher->expects(self::never())->method('publishFileUpdated');
        $this->bridge->onFileStatusChanged('changed', 1);
    }

    // -- The progress throttle -------------------------------------------------

    /**
 * A batch of thousands of files calls onFileProgress once per file, and each
 * call is a DB write plus a Mercure publish. The emit interval is what keeps
 * that from becoming the run's dominant cost; without it a fast task spends
 * its time telling the browser about itself.
 */
    public function testProgressIsThrottledToOneEmitPerInterval(): void
    {
        $this->repo->expects(self::once())->method('updateProgress')->willReturn(Result::success());
        $this->publisher->expects(self::once())->method('publishTaskEvent')->willReturn(Result::success());

        $this->bridge->register(42, 't', ['/m']);
        try {
            $this->bridge->onFileProgress('/m/a.mkv', 1, 100);
            // Same millisecond, nowhere near the final step: suppressed.
            $this->bridge->onFileProgress('/m/b.mkv', 2, 100);
            $this->bridge->onFileProgress('/m/c.mkv', 3, 100);
        } finally {
            $this->bridge->teardown();
        }
    }

    /**
 * ...and the LAST file is exempt, whatever the clock says. Throttle the final
 * step away and the job's progress bar stops short of done and stays there
 * until the completion event replaces it.
 */
    public function testTheFinalStepIsNeverThrottledAway(): void
    {
        $percents = [];
        $this->repo->method('updateProgress')->willReturnCallback(
            static function (int $jobId, string $status, int $percent) use (&$percents): Result {
                $percents[] = $percent;
                return Result::success();
            },
        );
        $this->publisher->method('publishTaskEvent')->willReturn(Result::success());

        $this->bridge->register(42, 't', ['/m']);
        try {
            $this->bridge->onFileProgress('/m/a.mkv', 1, 10);
            $this->bridge->onFileProgress('/m/b.mkv', 2, 10);   // throttled
            $this->bridge->onFileProgress('/m/j.mkv', 10, 10);  // final step
        } finally {
            $this->bridge->teardown();
        }

        self::assertSame([9, 95], $percents, 'the first call and the final step emit; the middle one is throttled');
    }

    // -- Percent and counter arithmetic ---------------------------------------

    /**
 * The percent is clamped into [6, 95] so the bar never reads 0% while work is
 * happening nor 100% before the completion event, and the counters are
 * clamped so a caller that over-counts cannot produce 143/100 or a division
 * by zero.
 *
 * @param int $current
 * @param int $total
 */
    #[\PHPUnit\Framework\Attributes\DataProvider('progressArithmetic')]
    public function testProgressPercentAndLineAreClamped(int $current, int $total, int $percent, string $line): void
    {
        $this->repo->expects(self::once())
            ->method('updateProgress')
            ->with(42, 'running', $percent, $line)
            ->willReturn(Result::success());
        $this->publisher->method('publishTaskEvent')->willReturn(Result::success());

        $this->bridge->register(42, 't', ['/m']);
        try {
            $this->bridge->onFileProgress('/m/a.mkv', $current, $total);
        } finally {
            $this->bridge->teardown();
        }
    }

    /**
 * @return iterable<string, array{int, int, int, string}>
 */
    public static function progressArithmetic(): iterable
    {
        yield 'midway' => [5, 10, 47, 'Processing file 5/10: a.mkv'];
        yield 'floors at 6' => [0, 10, 6, 'Processing file 0/10: a.mkv'];
        yield 'caps at 95 on the last file' => [10, 10, 95, 'Processing file 10/10: a.mkv'];
        yield 'a total of zero becomes one' => [0, 0, 6, 'Processing file 0/1: a.mkv'];
        yield 'current above total is clamped down' => [30, 10, 95, 'Processing file 10/10: a.mkv'];
        yield 'a negative current is clamped up' => [-5, 10, 6, 'Processing file 0/10: a.mkv'];
    }

    /**
 * A blank file path falls back to the job's primary target path, so the line
 * still says which run it belongs to; with no target path either, the line
 * carries no name rather than a stray colon.
 */
    public function testTheProgressLineFallsBackToThePrimaryPathAndThenToNothing(): void
    {
        $lines = [];
        $this->repo->method('updateProgress')->willReturnCallback(
            static function (int $jobId, string $status, int $percent, string $line) use (&$lines): Result {
                $lines[] = $line;
                return Result::success();
            },
        );
        $this->publisher->method('publishTaskEvent')->willReturn(Result::success());

        $this->bridge->register(42, 't', ['/media/Movies']);
        try {
            $this->bridge->onFileProgress('   ', 10, 10);
        } finally {
            $this->bridge->teardown();
        }

        $this->bridge->register(43, 't', []);
        try {
            $this->bridge->onFileProgress('', 10, 10);
        } finally {
            $this->bridge->teardown();
        }

        self::assertSame([
            'Processing file 10/10: Movies',
            'Processing file 10/10',
        ], $lines);
    }

    /** The event carries the clamped counters, not the raw ones. */
    public function testTheProgressEventCarriesTheClampedCounters(): void
    {
        $payload = $this->capturePublishedEvent(static function (BatchProgressBridge $bridge): void {
            $bridge->onFileProgress('/m/a.mkv', 30, 10);
        });

        self::assertSame('cli', $payload['trigger_source'] ?? null);
        self::assertSame(10, $payload['current'] ?? null);
        self::assertSame(10, $payload['total'] ?? null);
        self::assertSame(95, $payload['percent'] ?? null);
        self::assertSame('/m/a.mkv', $payload['current_file'] ?? null);
    }

    // -- Discovery -------------------------------------------------------------

    /**
 * The discovery event is what the task modal draws its "found N, M eligible"
 * header from, and every number in it comes from arithmetic nothing asserted:
 * the scope is widened to at least the eligible count, the eligible count to
 * at least the number of files actually handed over.
 */
    public function testTheDiscoveryEventCarriesTheWidenedCounts(): void
    {
        $this->recorder->method('record')->willReturn(\App\Core\Models\Result::successWithInt(3));

        $payload = $this->capturePublishedEvent(static function (BatchProgressBridge $bridge): void {
            // 4 files handed over but a claimed total of 1, inside a claimed scope
            // of 2 - both understatements, both widened.
            $bridge->onFilesDiscovered(['/m/a', '/m/b', '/m/c', '/m/d'], 1, 2);
        });

        self::assertSame(5, $payload['percent'] ?? null);
        self::assertSame('Found 4 files; 4 eligible for this task.', $payload['message'] ?? null);
        self::assertSame(3, $payload['discovered_delta'] ?? null);
        self::assertSame(4, $payload['discovered_total'] ?? null);
        self::assertSame(4, $payload['scope_file_count'] ?? null);
        self::assertSame(4, $payload['eligible_file_count'] ?? null);
        self::assertSame('cli', $payload['trigger_source'] ?? null);
    }

    /** One file is "1 file", not "1 files". */
    public function testTheDiscoveryLabelIsSingularForOneFile(): void
    {
        $this->recorder->method('record')->willReturn(\App\Core\Models\Result::successWithInt(1));

        $payload = $this->capturePublishedEvent(static function (BatchProgressBridge $bridge): void {
            $bridge->onFilesDiscovered(['/m/a'], 1, 1);
        });

        self::assertSame('Found 1 file; 1 eligible for this task.', $payload['message'] ?? null);
    }

    /**
 * A scope with nothing eligible says so instead of claiming "0 eligible" -
 * "none matched this task's input rules" is the sentence that tells a user
 * the run was fine and the filter was wrong.
 */
    public function testAScopeWithNothingEligibleSaysWhy(): void
    {
        $this->recorder->method('record')->willReturn(\App\Core\Models\Result::successWithInt(0));

        $payload = $this->capturePublishedEvent(static function (BatchProgressBridge $bridge): void {
            $bridge->onFilesDiscovered([], 0, 1200);
        });

        self::assertSame("Found 1,200 files; none matched this task's input rules.", $payload['message'] ?? null);
        self::assertSame(0, $payload['discovered_delta'] ?? null);
        self::assertSame(1200, $payload['scope_file_count'] ?? null);
    }

    /**
 * Silence is only for a re-announcement of nothing: no fresh files AND no
 * scope to report. A repeat batch inside a known scope still publishes,
 * because the scope total is the number the header shows.
 */
    public function testDiscoveryIsSilentOnlyWhenThereIsNeitherAFreshFileNorAScope(): void
    {
        $this->recorder->method('record')->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->publisher->expects(self::never())->method('publishTaskEvent');

        $this->bridge->register(9, 't', ['/m']);
        try {
            $this->bridge->onFilesDiscovered([], 0, 0);
        } finally {
            $this->bridge->teardown();
        }
    }

    public function testARepeatBatchInsideAKnownScopeStillPublishes(): void
    {
        $this->recorder->method('record')->willReturn(\App\Core\Models\Result::successWithInt(0));

        $payload = $this->capturePublishedEvent(static function (BatchProgressBridge $bridge): void {
            $bridge->onFilesDiscovered([], 0, 40);
        });

        self::assertSame(0, $payload['discovered_delta'] ?? null);
        self::assertSame(40, $payload['scope_file_count'] ?? null);
    }

    // -- Captured output -------------------------------------------------------

    /**
 * teardown() returns the run's console text as it will be stored: the inline
 * \r progress redraws removed (a terminal spinner stored verbatim is
 * thousands of unreadable lines), runs of blank lines collapsed to one, and
 * the whole thing trimmed.
 *
 * The capture writes each chunk straight through to STDOUT so the terminal
 * still shows the run live - that pass-through is why this test prints.
 */
    public function testTeardownReturnsTheCapturedOutputCleaned(): void
    {
        $this->bridge->register(5, 't', ['/m']);
        echo "
  
startredraw 1redraw 2
done



end
";
        ob_flush(); // hand the chunk to the capture callback now, not at teardown

        $out = $this->bridge->teardown();

        self::assertSame("start
done

end", $out);
    }

    // -- Helpers ---------------------------------------------------------------

    /**
 * Runs one registered callback and returns the single published event's
 * payload.
 *
 * @param callable(BatchProgressBridge): void $act
 * @return array<string, mixed>
 */
    private function capturePublishedEvent(callable $act): array
    {
        $events = [];
        $this->repo->method('updateProgress')->willReturn(Result::success());
        $this->publisher->method('publishTaskEvent')->willReturnCallback(
            static function (int $jobId, TaskProgressEvent $event) use (&$events): Result {
                $events[] = $event->toArray();
                return Result::success();
            },
        );

        $this->bridge->register(42, 'my-task', ['/m']);
        try {
            $act($this->bridge);
        } finally {
            $this->bridge->teardown();
        }

        self::assertCount(1, $events, 'expected exactly one published event');
        return $events[0];
    }

    // NOTE: SIGINT/SIGTERM handling (registerSignalHandlers) is pcntl-gated and
    // therefore inert on Windows, and the ob_start-based terminal output capture /
    // 2 MB cap writes directly to STDOUT. Both are process-scoped side effects, not
    // pure decisions, and are left out of these hermetic unit tests. The progress-
    // mirroring contract (the class's actual job) is covered above.
}
