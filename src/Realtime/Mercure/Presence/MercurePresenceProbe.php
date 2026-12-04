<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Presence;

use App\Core\Models\Result;

/**
 * Narrow seam over the Mercure subscriptions API, which reports presence.
 *
 * {@see CachedMercurePresence} depends on this interface rather than the concrete
 * {@see MercurePresenceClient}, so a test can drive presence with a fake probe. The
 * production implementation is the one place that signs the subscriber JWT and talks to the
 * hub.
 */
interface MercurePresenceProbe
{
    /**
     * Ask the hub whether an exact topic currently has any active subscriber.
     *
     * @return Result<bool> success(true) when at least one active subscriber exists,
     *   success(false) when none, and a failure Result for any transport, authorization or
     *   decoding problem. Callers map a failure to {@see PresenceState::Unknown}.
     */
    public function hasSubscribers(string $topic): Result;

    /** Closes any connection to the hub the probe keeps open between queries. */
    public function closeConnection(): void;
}
