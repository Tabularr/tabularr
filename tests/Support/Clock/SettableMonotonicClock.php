<?php

declare(strict_types=1);

namespace Tests\Support\Clock;

use App\Core\Utils\MonotonicClock;
use Override;

/**
 * A {@see MonotonicClock} a test drives by hand.
 *
 * Every expiry window in the app is a difference between two readings, so a test that
 * wanted to cross one had to sleep. Set {@see self::$now} instead.
 */
final class SettableMonotonicClock implements MonotonicClock
{
    public function __construct(public float $now = 1_000.0) {}

    /** Move the clock forward by `$seconds`. */
    public function advance(float $seconds): void
    {
        $this->now += $seconds;
    }

    #[Override]
    public function now(): float
    {
        return $this->now;
    }
}
