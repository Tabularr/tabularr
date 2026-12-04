<?php

declare(strict_types=1);

namespace App\ClockFixture;

function overwrittenCapture(float $start): void
{
    $now = time();
    $read = function () use ($now, $start): float {
        $now = hrtime(true);
        return $now - $start;
    };
    $separate = function (float $now) use ($start): float {
        return $now - $start;
    };
    $arrow = fn(float $now): float => $now - $start;
}

final class MonotonicProperty
{
    private float $now = 0.0;

    public function capture(): void
    {
        $this->now = hrtime(true);
    }

    public function elapsed(float $start): float
    {
        return $this->now - $start;
    }
}

final class OverwrittenProperty
{
    private float $now = 0.0;

    public function capture(): void
    {
        $this->now = time();
    }

    public function elapsed(float $start): float
    {
        $this->now = hrtime(true);
        return $this->now - $start;
    }
}

final class UnrelatedProperty
{
    private float $now = 0.0;

    public function elapsed(float $start): float
    {
        return $this->now - $start;
    }

    public function nestedClass(): object
    {
        return new class {
            private float $now = 0.0;

            public function capture(): void
            {
                $this->now = microtime(true);
            }
        };
    }
}

final class StringClockProperty
{
    private string $now = '';

    public function capture(): void
    {
        $this->now = microtime(false);
    }

    public function elapsed(float $start): float
    {
        return (float) $this->now - $start;
    }
}
