<?php

declare(strict_types=1);

namespace Tests\Support\Clock;

use App\Core\Utils\MonotonicClock;
use Override;

/** A {@see MonotonicClock} that runs `$rate` times as fast as real time, so a deadline passes sooner. */
final class FastMonotonicClock implements MonotonicClock
{
    public function __construct(private readonly float $rate) {}

    #[Override]
    public function now(): float
    {
        return hrtime(true) / 1e9 * $this->rate;
    }
}
