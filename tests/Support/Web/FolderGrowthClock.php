<?php

declare(strict_types=1);

namespace Tests\Support\Web {
    /** Supplies a wall clock inside an isolated folder growth test process. */
    final class FolderGrowthClock
    {
        public static int $now = 0;
    }
}

namespace App\Web\Repositories {
    /** Reads the test clock in the process that explicitly loads this fixture. */
    function time(): int
    {
        return \Tests\Support\Web\FolderGrowthClock::$now;
    }
}
