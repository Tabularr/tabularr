<?php

declare(strict_types=1);

namespace App\MediaServer;

/**
 * Re-reads the identity a media server reports about itself, such as the server id its
 * deep links need, for every enabled connection of the types an implementation speaks.
 *
 * A connection save calls it through {@see MediaServerIdentityRefreshes}, after the save has
 * committed. An implementation logs and swallows every failure, because an unreachable
 * server must not turn a saved setting into an error.
 */
interface MediaServerIdentityRefresh
{
    public function refreshAll(): void;
}
