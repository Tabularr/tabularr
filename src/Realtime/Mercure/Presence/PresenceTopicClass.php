<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Presence;

/**
 * Presence cache TTL class for a topic.
 *
 * One presence query is amortized over the TTL window for its topic class, so thousands of
 * suppressed events cost at most one query per window. Job-monitor topics use a tighter
 * window, because a monitor opened mid-run has to start receiving live outcomes quickly.
 * Media Table and dashboard topics tolerate a longer window.
 */
enum PresenceTopicClass
{
    case JobMonitor;
    case Browser;

    /**
     * Cache freshness window, in fractional seconds.
     */
    public function ttlSeconds(): float
    {
        return match ($this) {
            self::JobMonitor => 0.5,
            self::Browser    => 1.0,
        };
    }
}
