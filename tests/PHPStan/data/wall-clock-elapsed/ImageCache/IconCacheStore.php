<?php

declare(strict_types=1);

namespace App\ClockFixture;

function sweep(int $mtime, int $localStart): void
{
    $now = time();
    $age = $now - $mtime;
    $elapsed = $now - $localStart;
}
