<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

/**
 * What a media manager last said about a title, kept after the title left it: the connection
 * that held it, its quality profile by name, whether it was monitored, and the ids it went by.
 */
final readonly class MediaManagerTitleAddFacts
{
    /**
     * @param list<string> $genres
     */
    public function __construct(
        public int $mediaTitleId,
        public int $connectionId,
        public string $service,
        public string $qualityProfile,
        public bool $monitored,
        public array $genres,
        public ?int $tvdbId,
        public ?int $tmdbId,
        public ?string $musicbrainzArtistId,
        public ?string $musicbrainzReleaseGroupId,
        public string $artistName,
    ) {}
}
