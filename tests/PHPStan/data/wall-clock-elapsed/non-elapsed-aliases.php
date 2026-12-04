<?php

declare(strict_types=1);

namespace App\ClockFixture;

function monotonicAlias(float $start): float
{
    $now = hrtime(true);
    return $now - $start;
}

function overwrittenAlias(float $start): float
{
    $now = time();
    $now = hrtime(true);
    return $now - $start;
}

function wallClockValue(): int
{
    $now = time();
    return $now;
}

function parameterWithTheSameName(float $now, float $start): float
{
    return $now - $start;
}

function stringClockAliases(): void
{
    $now = microtime(false);
    $other = microtime();
    $callable = time(...);
}
