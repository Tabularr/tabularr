<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

use Tests\Support\Clock\WallClockSteps;

/** Supplies wall-clock steps without changing the operating system clock. */
function time(): int
{
    return WallClockSteps::$seconds === null ? \time() : (int) WallClockSteps::$seconds;
}
