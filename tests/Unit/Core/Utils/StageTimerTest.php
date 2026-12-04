<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\StageTimer;
use Closure;
use PHPUnit\Framework\TestCase;

/**
 * These tests drive {@see StageTimer} with a fake clock the test advances by hand.
 *
 * The previous version of this file slept (`usleep(1000)` ×3) and asserted
 * `assertGreaterThan(1.5, elapsedMs('loop'))`. That is flaky *and* near-vacuous:
 * Windows sleep granularity is ~15 ms, so three 1 ms sleeps produce ~45 ms and the
 * ">1.5" bound is met no matter what the accumulation arithmetic does. Replacing
 * `+=` with `=` in `stop()` left every one of those assertions green (verified by
 * mutation, 2026-07-17). A clock the test controls turns "more than one slice"
 * into `assertSame(6.0, …)`, which is what actually pins the accumulation.
 *
 * The clock only ever moves when a test moves it, so nothing here can flake.
 */
final class StageTimerTest extends TestCase
{
    public function testMeasureReturnsCallableValue(): void
    {
        $timer = new StageTimer($this->clock()->reader());
        $value = $timer->measure('stage', static fn(): int => 42);
        self::assertSame(42, $value);
    }

    public function testMeasureRecordsExactStageDuration(): void
    {
        $clock = $this->clock();
        $timer = new StageTimer($clock->reader());

        $timer->measure('work', static function () use ($clock): void {
            $clock->advance(2.5);
        });

        self::assertSame(2.5, $timer->elapsedMs('work'));
    }

    public function testRepeatedStartAccumulatesEverySlice(): void
    {
        $clock = $this->clock();
        $timer = new StageTimer($clock->reader());

        foreach ([1.0, 2.0, 3.0] as $slice) {
            $timer->start('loop');
            $clock->advance($slice);
            $timer->stop();
        }

        // The whole point of the class: slices add up rather than overwrite.
        self::assertSame(6.0, $timer->elapsedMs('loop'));
    }

    public function testReStartingAKnownStageDoesNotResetItsAccumulatedTotal(): void
    {
        $clock = $this->clock();
        $timer = new StageTimer($clock->reader());

        $timer->start('loop');
        $clock->advance(5.0);
        $timer->stop();

        // Interleave another stage, then come back. The zero-init guard in start()
        // must not wipe 'loop' the second time it is seen.
        $timer->measure('other', static fn(): null => null);

        $timer->start('loop');
        $clock->advance(1.0);
        $timer->stop();

        self::assertSame(6.0, $timer->elapsedMs('loop'));
    }

    public function testStartAutoStopsOpenStageAndDoesNotLeakTimeIntoIt(): void
    {
        $clock = $this->clock();
        $timer = new StageTimer($clock->reader());

        $timer->start('first');
        $clock->advance(3.0);
        $timer->start('second'); // implicitly stops 'first'. At exactly 3.0ms
        $clock->advance(7.0);
        $timer->stop();

        self::assertSame(3.0, $timer->elapsedMs('first'));
        self::assertSame(7.0, $timer->elapsedMs('second'));
    }

    public function testStopWithoutAnOpenStageIsANoOp(): void
    {
        $clock = $this->clock();
        $timer = new StageTimer($clock->reader());

        $timer->start('one');
        $clock->advance(2.0);
        $timer->stop();

        $clock->advance(100.0); // time passing while nothing is open
        $timer->stop();         // must not attribute it to 'one', must not error

        self::assertSame(2.0, $timer->elapsedMs('one'));
    }

    public function testElapsedMsIsZeroForUnknownStage(): void
    {
        $timer = new StageTimer($this->clock()->reader());
        self::assertSame(0.0, $timer->elapsedMs('never-timed'));
    }

    public function testFormatBreakdownRendersExactValuesInInsertionOrder(): void
    {
        $clock = $this->clock();
        $timer = new StageTimer($clock->reader());

        $timer->measure('alpha', static fn() => $clock->advance(1.0));
        $timer->measure('beta', static fn() => $clock->advance(20.5));
        // Not a .xx5 half-way value on purpose: sprintf('%.2f') rounds half-to-even,
        // so 300.125 renders as "300.12". Rounding policy is not this test's subject.
        $timer->measure('gamma', static fn() => $clock->advance(300.128));

        // Exact string: pins the order, the labels, the 2-decimal rounding, and the
        // total. The old regex only pinned the shape and would accept any numbers.
        self::assertSame(
            'in 321.63ms (alpha=1.00ms beta=20.50ms gamma=300.13ms)',
            $timer->formatBreakdown(),
        );
    }

    public function testFormatBreakdownClosesOpenStage(): void
    {
        $clock = $this->clock();
        $timer = new StageTimer($clock->reader());

        $timer->start('open');
        $clock->advance(12.0);

        self::assertSame('in 12.00ms (open=12.00ms)', $timer->formatBreakdown());
        self::assertSame(12.0, $timer->elapsedMs('open'));
    }

    public function testTotalMsCoversWholeLifetimeNotJustStages(): void
    {
        $clock = $this->clock();
        $timer = new StageTimer($clock->reader());

        $clock->advance(10.0);           // untimed gap before any stage
        $timer->measure('work', static fn() => $clock->advance(5.0));
        $clock->advance(2.0);            // untimed gap after

        self::assertSame(17.0, $timer->totalMs());
        self::assertSame(5.0, $timer->elapsedMs('work'));
    }

    public function testDefaultClockIsMonotonicAndProducesRealDurations(): void
    {
        // One tolerant smoke check that the *default* (production) clock is wired up
        // and counts forward. The only thing the fake clock cannot tell us. It
        // deliberately asserts nothing about magnitude, so no sleep granularity can
        // make it flake.
        $timer = new StageTimer();
        $timer->measure('work', static fn(): int => array_sum(range(1, 1000)));

        self::assertGreaterThanOrEqual(0.0, $timer->elapsedMs('work'));
        self::assertGreaterThanOrEqual($timer->elapsedMs('work'), $timer->totalMs());

        // The UNIT, which "counts forward" does not pin: `hrtime(true)` is nanoseconds,
        // and every caller prints these numbers as milliseconds. A stage that really took
        // a couple of milliseconds must not read as a million of them. The bounds are two
        // orders of magnitude either side of the sleep, so scheduler granularity cannot
        // reach them.
        $timer->start('slept');
        usleep(2_000);
        $timer->stop();

        self::assertGreaterThan(0.2, $timer->elapsedMs('slept'), 'a 2 ms stage cannot measure as zero');
        self::assertLessThan(2_000.0, $timer->elapsedMs('slept'), 'a 2 ms stage cannot measure in nanoseconds');
    }

    private function clock(): FakeStageClock
    {
        return new FakeStageClock();
    }
}

/**
 * A clock that only moves when the test moves it.
 *
 * Readings are fractional milliseconds from an arbitrary origin, matching the
 * contract of the `$clockMs` closure {@see StageTimer} accepts.
 */
final class FakeStageClock
{
    private float $nowMs = 1_000.0;

    public function advance(float $ms): void
    {
        $this->nowMs += $ms;
    }

    /** @return Closure(): float */
    public function reader(): Closure
    {
        return fn(): float => $this->nowMs;
    }

}
