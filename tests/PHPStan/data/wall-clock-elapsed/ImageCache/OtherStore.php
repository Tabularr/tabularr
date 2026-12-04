<?php

declare(strict_types=1);

namespace App\ClockFixture;

function otherSweep(int $mtime): void
{
    $now = time();
    $age = $now - $mtime;
}
