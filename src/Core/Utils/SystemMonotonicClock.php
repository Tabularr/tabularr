<?php

declare(strict_types=1);

namespace App\Core\Utils;

/**
 * Production {@see MonotonicClock} backed by {@see hrtime()}.
 *
 * `hrtime(true)` returns nanoseconds from an arbitrary, monotonically increasing origin,
 * and dividing by 1e9 yields the fractional seconds TTL math needs.
 */
final class SystemMonotonicClock implements MonotonicClock
{
    public function now(): float
    {
        return hrtime(true) / 1_000_000_000;
    }
}
