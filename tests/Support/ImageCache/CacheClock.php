<?php

declare(strict_types=1);

namespace Tests\Support\ImageCache {
    /** Fixes cache expiry time in isolated test processes. */
    final class CacheClock
    {
        public const int NOW = 1750000000;
    }
}

namespace App\ImageCache {
    /** Returns the fixture clock for cache expiry decisions. */
    function time(): int
    {
        return \Tests\Support\ImageCache\CacheClock::NOW;
    }
}
