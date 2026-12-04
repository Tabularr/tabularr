<?php

declare(strict_types=1);

namespace Tests\Support\Web\Security {
    /** Supplies a fixed instant to isolated security boundary tests. */
    final class SecurityClock
    {
        public static int $now = 1_800_000_000;
    }
}

namespace App\Web\Security {
    /** Returns the isolated test's fixed instant. */
    function time(): int
    {
        return \Tests\Support\Web\Security\SecurityClock::$now;
    }
}
