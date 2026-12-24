<?php

declare(strict_types=1);

namespace Tests\Unit\Scheduling;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Library\Files\LibraryFileCount;
use App\Scheduling\AutomaticScheduleInterval;
use App\Scheduling\Models\Schedule;
use App\Tasks\Jobs\ScheduleRun;
use App\Tasks\Jobs\TaskJobRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Verifies the cadence policy from supplied history and file counts. */
final class AutomaticScheduleIntervalTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    private function resolver(): AutomaticScheduleInterval
    {
        return new AutomaticScheduleInterval(self::createStub(TaskJobRepository::class), self::createStub(LibraryFileCount::class), new ResultHandler(self::createStub(LoggerInterface::class)));
    }

    private function schedule(string $key = 'scan-and-update'): Schedule
    {
        return self::assertSucceeded(Schedule::fromRow(['id' => 1, 'kind' => 'system', 'system_key' => $key, 'interval_mode' => 'automatic']));
    }

    private function finishedRun(int $seconds, int $changed = 0, int $count = 1000): ScheduleRun
    {
        return new ScheduleRun(DbClock::fromTimestamp(1000000), DbClock::fromTimestamp(1000000 + $seconds), $count, $changed);
    }

    /** @return iterable<string, array{string, int, int}> */
    public static function tiers(): iterable
    {
        foreach (['scan-and-update' => [0 => 7, 1 => 1, 49999 => 1, 50000 => 3, 250000 => 3, 250001 => 7], 'deep-scan-and-update' => [0 => 30, 1 => 14, 49999 => 14, 50000 => 30, 250000 => 30, 250001 => 30]] as $key => $cases) {
            foreach ($cases as $count => $days) {
                yield $key . ':' . $count => [$key, $count, $days];
            }
        }
    }

    #[DataProvider('tiers')]
    public function testTierBoundaries(string $key, int $count, int $days): void
    {
        self::assertSame($days, $this->resolver()->derive($this->schedule($key), [], $count)->asInt());
    }

    public function testInsufficientHistoryAndEmptyRunsUseTheTier(): void
    {
        $resolved = $this->resolver()->derive($this->schedule(), [$this->finishedRun(70000), $this->finishedRun(70000), $this->finishedRun(70000, count: 0)], 300_000);
        self::assertSame(7, $resolved->asInt());
        self::assertSame('Sized for 300,000 files until 3 runs have finished.', $resolved->derivation);
        self::assertSame('No library files yet. Runs wait 7 days until files are found.', $this->resolver()->derive($this->schedule(), [], 0)->derivation);
    }

    public function testMedianUsesFiveRepresentativeRunsAndLeavesOutBacklog(): void
    {
        $history = [$this->finishedRun(70000, 201), $this->finishedRun(13200), $this->finishedRun(40000), $this->finishedRun(500), $this->finishedRun(13200), $this->finishedRun(13200), $this->finishedRun(70000)];
        $resolved = $this->resolver()->derive($this->schedule(), $history, 1000);
        self::assertSame(2, $resolved->asInt());
        self::assertSame('The last 5 runs took a median of 3h 40m, kept under 10% of the time between runs. 1 run that filled the library is left out.', $resolved->derivation);
    }

    public function testEvenMedianAndBacklogBoundary(): void
    {
        $resolved = $this->resolver()->derive($this->schedule(), [$this->finishedRun(7200, 200), $this->finishedRun(14400), $this->finishedRun(7200), $this->finishedRun(14400)], 1000);
        self::assertSame(2, $resolved->asInt());
        self::assertSame('The last 4 runs took a median of 3h 00m, kept under 10% of the time between runs.', $resolved->derivation);
    }

    public function testCeilingFloorAndZeroLengthRuns(): void
    {
        $history = array_fill(0, 5, $this->finishedRun(72000));
        $resolved = $this->resolver()->derive($this->schedule(), $history, 1000);
        self::assertSame(7, $resolved->asInt());
        self::assertSame('The last 5 runs took a median of 20h 00m, which is capped at 7 days.', $resolved->derivation);
        self::assertSame(7, $this->resolver()->derive($this->schedule('deep-scan-and-update'), array_fill(0, 3, $this->finishedRun(0)), 1000)->asInt());
        self::assertSame(1, $this->resolver()->derive($this->schedule(), array_fill(0, 3, $this->finishedRun(0)), 1000)->asInt());
        self::assertSame(30, $this->resolver()->derive($this->schedule('deep-scan-and-update'), array_fill(0, 3, $this->finishedRun(1000000)), 1000)->asInt());
    }

    public function testMultipleBacklogRunsAndInvalidDurationsAreExcluded(): void
    {
        $history = [$this->finishedRun(90000, 900), $this->finishedRun(90000, 900), $this->finishedRun(-1), new ScheduleRun('invalid', 'invalid', 1000, 0)];
        self::assertSame('Sized for 1,000 files until 3 runs have finished. 2 runs that filled the library are left out.', $this->resolver()->derive($this->schedule(), $history, 1000)->derivation);
    }

    public function testOnlyEligibleSystemSchedulesResolve(): void
    {
        self::assertFalse($this->resolver()->isEligible($this->schedule('library-scan')));
        self::assertFalse($this->resolver()->isEligible(self::assertSucceeded(Schedule::fromRow(['kind' => 'user', 'system_key' => 'scan-and-update']))));
        self::assertTrue($this->resolver()->resolve($this->schedule('library-scan'))->isFailure());
    }

    public function testHistoryFailurePropagates(): void
    {
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('scheduleRuns')->willReturn(Result::databaseFailure('History unavailable.'));
        $files = self::createStub(LibraryFileCount::class);
        $files->method('count')->willReturn(Result::successWithInt(1000));
        $resolver = new AutomaticScheduleInterval($jobs, $files, new ResultHandler(self::createStub(LoggerInterface::class)));
        self::assertTrue($resolver->resolve($this->schedule())->isFailure());
    }

    public function testResolveEligibleCountsTheLibraryOnceForEverySchedule(): void
    {
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('scheduleRuns')->willReturn(Result::successWithArray([]));
        $files = $this->createMock(LibraryFileCount::class);
        $files->expects(self::once())->method('count')->willReturn(Result::successWithInt(1000));
        $resolver = new AutomaticScheduleInterval($jobs, $files, new ResultHandler(self::createStub(LoggerInterface::class)));

        $values = $resolver->resolveEligible([
            self::assertSucceeded(Schedule::fromRow(['id' => 1, 'kind' => 'system', 'system_key' => 'scan-and-update'])),
            self::assertSucceeded(Schedule::fromRow(['id' => 2, 'kind' => 'system', 'system_key' => 'deep-scan-and-update'])),
            self::assertSucceeded(Schedule::fromRow(['id' => 3, 'kind' => 'system', 'system_key' => 'library-scan'])),
        ]);

        self::assertSame([1, 2], array_keys($values));
        self::assertSame(1, $values[1]?->asInt());
        self::assertSame(14, $values[2]?->asInt());
    }

    public function testResolveEligibleLeavesEachValueEmptyWhenTheCountFails(): void
    {
        $files = self::createStub(LibraryFileCount::class);
        $files->method('count')->willReturn(Result::databaseFailure('Count unavailable.'));
        $resolver = new AutomaticScheduleInterval(self::createStub(TaskJobRepository::class), $files, new ResultHandler(self::createStub(LoggerInterface::class)));

        self::assertSame([1 => null], $resolver->resolveEligible([$this->schedule()]));
    }

    public function testResolveEligibleSkipsTheCountWithoutAnEligibleSchedule(): void
    {
        $files = $this->createMock(LibraryFileCount::class);
        $files->expects(self::never())->method('count');
        $resolver = new AutomaticScheduleInterval(self::createStub(TaskJobRepository::class), $files, new ResultHandler(self::createStub(LoggerInterface::class)));

        self::assertSame([], $resolver->resolveEligible([$this->schedule('library-scan')]));
    }

    /** Verifies that history includes room for excluded backlog runs. */
    public function testResolutionRequestsHistoryBeyondTheRepresentativeSample(): void
    {
        $jobs = $this->createMock(TaskJobRepository::class);
        $jobs->expects(self::once())->method('scheduleRuns')->with(1, 10)->willReturn(Result::successWithArray([]));
        $files = self::createStub(LibraryFileCount::class);
        $files->method('count')->willReturn(Result::successWithInt(1000));
        $result = (new AutomaticScheduleInterval($jobs, $files, new ResultHandler(self::createStub(LoggerInterface::class))))->resolve($this->schedule());
        self::assertTrue($result->isSuccess());
        self::assertSame(1, $result->getValue()->asInt());
    }

    /** Verifies that invalid history rows leave later representative runs available. */
    public function testInvalidHistoryDoesNotHideLaterRepresentativeRuns(): void
    {
        $history = [new ScheduleRun('invalid', '2026-07-01 12:00:00', 1000, 0), new ScheduleRun('2026-07-01 12:00:00', 'invalid', 1000, 0), $this->finishedRun(-1), $this->finishedRun(1, count: 0), $this->finishedRun(17280), $this->finishedRun(17280), $this->finishedRun(17280)];
        self::assertSame(2, $this->resolver()->derive($this->schedule(), $history, 1000)->asInt());
    }

    /** Verifies odd and even medians with unequal neighboring durations. */
    public function testMedianDistinguishesUnequalNeighbors(): void
    {
        $odd = [$this->finishedRun(100), $this->finishedRun(18000), $this->finishedRun(40000)];
        $even = [$this->finishedRun(100), $this->finishedRun(9000), $this->finishedRun(27000), $this->finishedRun(40000)];
        self::assertSame(3, $this->resolver()->derive($this->schedule(), $odd, 1000)->asInt());
        self::assertSame(3, $this->resolver()->derive($this->schedule(), $even, 1000)->asInt());
    }

    /** Verifies the day ceiling around exact run-share boundaries. */
    public function testTheRunShareRoundsUpAtEachWholeDayBoundary(): void
    {
        foreach ([8640 => 1, 8641 => 2, 17279 => 2, 17280 => 2, 17281 => 3] as $seconds => $days) {
            self::assertSame($days, $this->resolver()->derive($this->schedule(), array_fill(0, 3, $this->finishedRun($seconds)), 1000)->asInt());
        }
    }

}
