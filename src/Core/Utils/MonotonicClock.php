<?php

declare(strict_types=1);

namespace App\Core\Utils;

/**
 * A monotonic clock for in-process elapsed-time measurement.
 *
 * Only differences between readings are meaningful. The absolute value has no relation to
 * wall-clock time and never goes backwards, which is what a cache-expiry window needs. It
 * is injected so a test can drive expiry with a fake clock instead of sleeping.
 */
interface MonotonicClock
{
    /** Monotonic time in fractional seconds. */
    public function now(): float;
}
