<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

use Tests\Support\Clock\WallClockSteps;

/** Supplies wall-clock steps without adjusting the operating system clock. */
function microtime(bool $asFloat): float
{
    return WallClockSteps::$seconds ?? \microtime(true);
}
