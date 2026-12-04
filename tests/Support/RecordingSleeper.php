<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * A clock whose only self-propelled way to move is being slept on.
 *
 * Paired with {@see \App\MediaServer\Notify\RequestPacer}'s two constructor seams, this lets a
 * pacing test assert exact durations while spending none of them. `sleep()` records the
 * microseconds it was asked for and advances the clock by that much, so the pacer's next piece
 * of arithmetic sees the world its own wait produced.
 *
 * {@see advanceMilliseconds()} is the other half, time passing for a reason that is not a wait,
 * which is what makes a gap already served by the time the next request comes around.
 *
 * The unit is microseconds throughout, matching the pacer's own clock. The instants it hands out
 * are written into a lock file and read back by another process, so they are wall-clock rather
 * than monotonic.
 *
 * A test that measured real elapsed time instead would be asserting the host's scheduling
 * accuracy, and would have to spend seconds to say anything at all.
 */
final class RecordingSleeper
{
    /** @var list<int> Microseconds, one entry per sleep, in call order. */
    public array $sleeps = [];

    /**
     * The origin is arbitrary and is not zero. Code that spelled "no previous request" as a zero
     * instant would pass against a zero origin and fail in production.
     */
    public function __construct(private int $microseconds = 1_000_000) {}

    public function now(): int
    {
        return $this->microseconds;
    }

    public function sleep(int $microseconds): void
    {
        $this->sleeps[] = $microseconds;
        $this->microseconds += $microseconds;
    }

    public function advanceMilliseconds(int $milliseconds): void
    {
        $this->microseconds += $milliseconds * 1_000;
    }
}
