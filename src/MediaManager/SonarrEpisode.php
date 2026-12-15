<?php

declare(strict_types=1);

namespace App\MediaManager;

/**
 * An episode as Sonarr's own row gives it: the media entry the row is on, Sonarr's id, season, number,
 * and title of the episode, and the day it aired.
 */
final readonly class SonarrEpisode
{
    public function __construct(
        public int $entryId,
        public int $remoteId,
        public ?int $season,
        public int $number,
        public string $title,
        public ?string $releaseDate,
    ) {}
}
