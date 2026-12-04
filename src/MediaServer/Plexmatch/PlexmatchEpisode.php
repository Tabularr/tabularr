<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

/** Where a Plex server shows one file now. */
final readonly class PlexmatchEpisode
{
    /** @param bool $matched Whether the server found an episode at that number. */
    public function __construct(public int $season, public int $episode, public bool $matched) {}

    public function place(): string
    {
        return $this->season . ':' . $this->episode;
    }
}
