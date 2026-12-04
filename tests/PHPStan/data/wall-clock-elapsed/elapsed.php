<?php

declare(strict_types=1);

namespace App\ClockFixture;

use function time as wallTime;

function elapsed(float $start): void
{
    $a = microtime(true) - $start;
    $b = time() - $start;
    $c = \microtime(true) - $start;
    $d = \time() - $start;
    $e = wallTime() - $start;
    $f = hrtime(true) - $start;
    $g = microtime(false);
    $h = microtime();
    $i = time();
    $j = $start - 1;
    $k = microtime(true) + 1;
}
