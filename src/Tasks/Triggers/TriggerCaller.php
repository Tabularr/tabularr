<?php

declare(strict_types=1);

namespace App\Tasks\Triggers;

/**
 * Where a request to a trigger came from, as far as it tells a stranger from the trigger's app.
 *
 * `isNear` is a caller on the local network or on this machine. `address` is the caller's
 * network address, an IPv6 one by its /64, and '' for a request whose address names nobody in
 * particular, such as one an unlisted proxy passed on.
 */
final readonly class TriggerCaller
{
    public function __construct(
        public string $address = '',
        public bool   $isNear = false,
    ) {}
}
