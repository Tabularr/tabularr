<?php

declare(strict_types=1);

namespace App\Streaming;

/**
 * One stretch of video a Chromium browser drops from a Plex stream, in seconds.
 *
 * Playback stalls at the start and Plex's player jumps to the end.
 */
final readonly class PlexWebSkip
{
    public function __construct(
        public float $startSeconds,
        public float $endSeconds,
    ) {}

    public function seconds(): float
    {
        return $this->endSeconds - $this->startSeconds;
    }
}
