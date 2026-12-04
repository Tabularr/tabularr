<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner\Parallel;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Progress\WorkProgressListener;
use App\Library\Scanner\Parallel\JobCancelRequests;
use App\Library\Scanner\Parallel\LaneAbortWatch;
use PHPUnit\Framework\TestCase;

/**
 * How a lane child learns it should stop (docs/LIBRARY_SCAN_CONTRACT.md "Running phases
 * in parallel").
 *
 * Canceling a scan kills the scanning process's PID and nothing else. There is no
 * cooperative token anywhere in the scan path, and a parent's `finally` does not run
 * under SIGKILL or `taskkill /F`. So a child cannot be told; it has to notice. Both
 * signals are covered here, and so is the one that must NOT stop it: a failed read.
 */
final class LaneAbortWatchTest extends TestCase
{
    /** A PID no process can hold, that Windows' `tasklist` filter still accepts. */
    private const int SENTINEL_DEAD_PID = 2_147_483_647;

    private function makeWatch(
        JobCancelRequests $jobs,
        int                        $cancelJobId = 27_667,
        int                        $parentPid = 0,
    ): LaneAbortWatch {
        return new LaneAbortWatch(
            new \App\Core\Utils\SystemMonotonicClock(),
            self::createStub(WorkProgressListener::class),
            $jobs,
            self::createStub(LoggerInterface::class),
            $cancelJobId,
            $parentPid,
        );
    }

    public function testACanceledJobStopsTheLane(): void
    {
        $jobs = self::createStub(JobCancelRequests::class);
        $jobs->method('isCancelRequested')->willReturn(Result::successWithBool(true));

        self::assertTrue($this->makeWatch($jobs)->aborted());
    }

    /** Cancellation polling uses elapsed time and accepts a zero clock origin. */
    public function testCancellationPollingUsesMonotonicSpacingAndPollsAtZero(): void
    {
        $clock = new \Tests\Support\Clock\SettableMonotonicClock(0.0);
        $jobs = $this->createMock(JobCancelRequests::class);
        $jobs->expects(self::exactly(2))->method('isCancelRequested')
            ->willReturnOnConsecutiveCalls(Result::successWithBool(false), Result::successWithBool(true));
        $watch = new LaneAbortWatch(
            $clock,
            self::createStub(WorkProgressListener::class),
            $jobs,
            self::createStub(LoggerInterface::class),
            42,
            0,
        );
        self::assertFalse($watch->aborted());
        $clock->advance(\App\Config\SettingsRegistry::SCAN_LANE_ABORT_POLL_SECONDS - 0.01);
        self::assertFalse($watch->aborted());
        $clock->advance(0.01);
        self::assertTrue($watch->aborted());
    }

    public function testAnUncanceledJobKeepsTheLaneRunning(): void
    {
        $jobs = self::createStub(JobCancelRequests::class);
        $jobs->method('isCancelRequested')->willReturn(Result::successWithBool(false));

        self::assertFalse($this->makeWatch($jobs)->aborted());
    }

    public function testADeadParentStopsTheLaneWithoutEvenQueryingTheJob(): void
    {
        // The orphan case: the scan process was killed outright, so nothing will ever
        // reap this child. A PID that cannot be alive stands in for that.

        // NOT PHP_INT_MAX. `ProcessUtils::isAlive()` falls back to
        // `tasklist /FI "PID eq <n>"` on Windows, whose filter is 32-bit: a 64-bit value
        // makes it write "ERROR: The search filter cannot be recognized." to STDERR.
        // `shell_exec()` does not capture STDERR, so the line leaks into the test run's own
        // STDERR. Harmless for PHPUnit (exit 0), fatal for Infection, which reads a non-empty
        // STDERR as "the project's tests are not passing" and refuses to mutate anything
        // under tests/Unit/Library/Scanner. See docs/TESTING.md "Mutation testing traps",
        // trap 9. SENTINEL_DEAD_PID is inside tasklist's range and still cannot be a live
        // process on either platform: Windows PIDs are multiples of 4, and Linux's pid_max
        // tops out at 2^22.
        $jobs = $this->createMock(JobCancelRequests::class);
        $jobs->expects(self::never())->method('isCancelRequested');

        $watch = $this->makeWatch($jobs, cancelJobId: 27_667, parentPid: self::SENTINEL_DEAD_PID);

        self::assertTrue($watch->aborted());
        self::assertStringContainsString('scan process is gone', $watch->reason());
    }

    public function testAFailedCancelReadIsNotAnAbort(): void
    {
        // The important one. A busy timeout is transient; treating it as "stop" would
        // silently truncate the lane's work and leave the library looking enriched when
        // it is not. A wrong answer that no later scan knows to correct.
        $jobs = self::createStub(JobCancelRequests::class);
        $jobs->method('isCancelRequested')->willReturn(Result::databaseFailure('database is locked'));

        self::assertFalse($this->makeWatch($jobs)->aborted());
    }

    public function testTheCancelReadIsThrottledRatherThanRunPerTitle(): void
    {
        // advance() fires once per title; a query each time would be thousands of reads
        // for a flag a human changes at most once.
        $jobs = $this->createMock(JobCancelRequests::class);
        $jobs->expects(self::once())
            ->method('isCancelRequested')
            ->willReturn(Result::successWithBool(false));

        $watch = $this->makeWatch($jobs);
        for ($title = 0; $title < 50; $title++) {
            $watch->advance($title, 50);
        }
    }

    public function testWithNoJobToWatchAndNoParentItSimplyRunsOn(): void
    {
        // A lane started outside the task engine (a CLI scan with no job row) has
        // neither signal, and must not abort itself for lack of one.
        $jobs = $this->createMock(JobCancelRequests::class);
        $jobs->expects(self::never())->method('isCancelRequested');

        self::assertFalse($this->makeWatch($jobs, cancelJobId: 0, parentPid: 0)->aborted());
    }

    public function testItForwardsProgressToTheListenerItDecorates(): void
    {
        $inner = $this->createMock(WorkProgressListener::class);
        $inner->expects(self::once())->method('advance')->with(3, 10, 'a title');
        $inner->expects(self::once())->method('note')->with('resolving');

        $jobs = self::createStub(JobCancelRequests::class);
        $jobs->method('isCancelRequested')->willReturn(Result::successWithBool(false));

        $watch = new LaneAbortWatch(
            new \App\Core\Utils\SystemMonotonicClock(),
            $inner,
            $jobs,
            self::createStub(LoggerInterface::class),
            0,
            0,
        );
        $watch->advance(3, 10, 'a title');
        $watch->note('resolving');
    }
}
