<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory;

/**
 * A media server's clock, read once and carried on by this machine's steady counter.
 *
 * A play's time is the server's, and two machines' clocks differ, so what came after a save is
 * judged by the server's clock alone.
 */
final readonly class WatchClock
{
    private int $readAt;

    public function __construct(private int $serverTime)
    {
        $this->readAt = hrtime(true);
    }

    /** The server's time now, as a Unix time. */
    public function now(): int
    {
        return $this->serverTime + intdiv(hrtime(true) - $this->readAt, 1_000_000_000);
    }
}
