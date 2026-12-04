<?php

declare(strict_types=1);

namespace App\ClockFixture;

use function time as wallTime;

function capturedClock(float $start): void
{
    $now = time();
    $read = function () use ($now, $start): float {
        return $now - $start;
    };
    $nested = function () use ($now, $start): void {
        $read = function () use ($now, $start): float {
            $copy = (float) $now;
            return $copy - $start;
        };
    };
    $arrow = fn(): float => $now - $start;
}

final class PropertyClock
{
    private float $now = 0.0;
    private float $fractional = 0.0;

    public function elapsed(float $start): float
    {
        return $this->now - $start;
    }

    public function fractionalElapsed(float $start): float
    {
        $copy = (float) $this->fractional;
        return $copy - $start;
    }

    public function capture(): void
    {
        $this->now = wallTime();
        $this->fractional = microtime(true);
    }

    public function reduce(float $start): void
    {
        $this->fractional -= $start;
    }

    public function inClosure(float $start): void
    {
        $read = function () use ($start): float {
            return $this->now - $start;
        };
    }
}
