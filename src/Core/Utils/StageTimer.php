<?php

declare(strict_types=1);

namespace App\Core\Utils;

use Closure;

/**
 * Collects named stage durations within a single method and formats a
 * one-line breakdown for debug logging.
 *
 * It is a pure value collector with no service dependencies, so it may be `new`ed anywhere
 * without tripping the DI rules, and the caller owns the Logger. Repeated stages
 * accumulate, so `start()` and `stop()` may be called for one name inside a loop.
 *
 *   $timer   = new StageTimer();
 *   $context = $timer->measure('context', fn() => $this->resolveTableContext($state));
 *   $timer->start('table_fetch');
 *   $timer->stop();
 *   $this->logger->debug('[MediaTableService] fetchRows ' . $timer->formatBreakdown());
 *
 * The clock is injectable and monotonic by default. Every reading is subtracted from
 * another reading, so this reports durations only, which makes `hrtime()` the correct
 * source: `microtime()` follows the wall clock, so an NTP correction or a DST jump
 * mid-stage can hand a stage a negative duration, while `hrtime(true)` counts nanoseconds
 * from an arbitrary origin and never goes backwards.
 * {@see \App\Core\Utils\MonotonicClock} records the same reasoning, and is not reused here
 * only because Core must not depend on the Realtime domain.
 *
 * The optional constructor argument lets a test drive the accumulation arithmetic
 * deterministically rather than sleeping and asserting a fuzzy lower bound. On Windows the
 * sleep granularity is about 15 ms, so a sleep-based assertion passes for reasons
 * unrelated to this class's arithmetic. It is a `Closure` rather than a service interface,
 * so the class keeps no required class-typed dependency and stays `new`-able in a hot
 * path.
 */
final class StageTimer
{
    /** @var array<string, float> stage name => accumulated elapsed milliseconds, in first-seen order */
    private array $stages = [];

    /** @var Closure(): float Monotonic reading in fractional milliseconds. */
    private readonly Closure $clockMs;

    private readonly float $startedAt;

    private ?float $currentStageStartedAt = null;

    private ?string $currentStageName = null;

    /**
     * @param (Closure(): float)|null $clockMs A monotonic clock returning fractional
     *        milliseconds. It defaults to `hrtime()`. Only differences between readings
     *        are meaningful, because the origin is arbitrary.
     */
    public function __construct(?Closure $clockMs = null)
    {
        $this->clockMs = $clockMs ?? static fn(): float => hrtime(true) / 1_000_000;
        $this->startedAt = ($this->clockMs)();
    }

    /**
     * Time a callable, record its duration under $stage, and return its value.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public function measure(string $stage, callable $fn): mixed
    {
        $this->start($stage);
        try {
            return $fn();
        } finally {
            $this->stop();
        }
    }

    /**
     * Begin timing a stage. Implicitly stops any stage still open.
     */
    public function start(string $stage): void
    {
        if ($this->currentStageName !== null) {
            $this->stop();
        }
        $this->currentStageName = $stage;
        $this->currentStageStartedAt = ($this->clockMs)();
        if (!array_key_exists($stage, $this->stages)) {
            $this->stages[$stage] = 0.0;
        }
    }

    /**
     * Stop the currently open stage, accumulating its elapsed milliseconds.
     * A no-op when no stage is open.
     */
    public function stop(): void
    {
        if ($this->currentStageName === null || $this->currentStageStartedAt === null) {
            return;
        }
        // Capture the name before the clock call: invoking the closure re-widens the
        // $this->currentStageName narrowing back to string|null in PHPStan's eyes (a
        // call may mutate $this), so read it into a local while it is still string.
        $name = $this->currentStageName;
        $elapsedMs = ($this->clockMs)() - $this->currentStageStartedAt;
        $this->stages[$name] += $elapsedMs;
        $this->currentStageName = null;
        $this->currentStageStartedAt = null;
    }

    /**
     * Accumulated milliseconds recorded for a stage (0.0 if never timed).
     */
    public function elapsedMs(string $stage): float
    {
        return $this->stages[$stage] ?? 0.0;
    }

    /**
     * Milliseconds elapsed since construction.
     */
    public function totalMs(): float
    {
        return ($this->clockMs)() - $this->startedAt;
    }

    /**
     * One-line breakdown, such as
     * "in 182.44ms (context=12.10ms libraries=3.22ms table_fetch=140.02ms)".
     *
     * Stages appear in first-seen order. The total is the wall clock since construction
     * rather than the sum of the stages.
     */
    public function formatBreakdown(): string
    {
        $this->stop();

        $parts = [];
        foreach ($this->stages as $name => $ms) {
            $parts[] = sprintf('%s=%.2fms', $name, $ms);
        }

        return sprintf('in %.2fms (%s)', $this->totalMs(), implode(' ', $parts));
    }
}
