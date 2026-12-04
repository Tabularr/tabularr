<?php

declare(strict_types=1);

namespace App\Web\Security;

/**
 * Which rail of {@see LoginRateLimiter} refused a sign-in.
 *
 * The ceiling refuses every unknown browser at once, so its record names no address.
 */
enum LoginThrottleReason
{
    /** The attempt's own bucket, an address, a /64 or a known browser, is over its threshold. */
    case Bucket;

    /** Failed sign-ins across every address are over the ceiling. */
    case Ceiling;
}
