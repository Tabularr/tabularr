<?php

declare(strict_types=1);

namespace App\ClockFixture;

use function time as wallTime;

function aliases(float $start): void
{
    $now = time();
    $a = $now - $start;
    $now = \microtime(true);
    $b = $now - $start;
    $now = wallTime();
    $c = $now - $start;
    $now = \time();
    $d = $now - $start;
    $now = microtime(true);
    $e = $now - $start;
}

function overwritten(float $start): void
{
    $now = time();
    $now = hrtime(true);
    $a = $now - $start;
    $now = microtime(false);
    $b = $now - $start;
    $now = microtime();
    $c = $now - $start;
}

function unrelated(float $now, float $start): void
{
    $a = $now - $start;
}

function nested(float $start): void
{
    $now = time();
    $closure = function (float $now, float $start): float {
        return $now - $start;
    };
    $a = $now - $start;
    $own = function (float $start): float {
        $now = microtime(true);
        return $now - $start;
    };
}

final class ClockAliases
{
    private float $startedAt = 0.0;

    public function elapsed(): float
    {
        $now = time();
        return $now - $this->startedAt;
    }

    public function unrelated(float $now): float
    {
        return $now - $this->startedAt;
    }
}

function conditional(bool $choose, float $start): void
{
    $now = hrtime(true);
    if ($choose) {
        $now = time();
    }
    $a = $now - $start;
    if ($choose) {
        $now = hrtime(true);
    } else {
        $now = 12;
    }
    $b = $now - $start;
}

function evasions(float $start): void
{
    $now = (int) time();
    $a = $now - $start;
    $copy = $now;
    $b = $copy - $start;
    $c = (float) $copy - $start;
    $copy -= $start;
}
