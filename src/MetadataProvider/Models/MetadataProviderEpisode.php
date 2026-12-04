<?php

declare(strict_types=1);

namespace App\MetadataProvider\Models;

/**
 * One episode of a series in one episode order, as a metadata provider answers it. The season and
 * episode numbers are the order's, and the absolute number is set in an absolute order alone. A
 * date is `Y-m-d`, a duration is seconds, and the still is the provider's image path, or ''. The
 * position is 1 for the first episode at its numbers, and counts up over any others there. The plot
 * is the asked language's, or '', and the directors and writers are names, empty where the provider
 * gives none with the list. The facts are the small values the media table shows beside them.
 */
final readonly class MetadataProviderEpisode
{
    /**
     * @param list<string> $directors
     * @param list<string> $writers
     */
    public function __construct(
        public int $seasonNumber,
        public int $episodeNumber,
        public ?int $absoluteNumber,
        public string $providerId,
        public string $name,
        public ?string $airDate = null,
        public ?float $durationSeconds = null,
        public string $stillPath = '',
        public int $position = 1,
        public string $overview = '',
        public array $directors = [],
        public array $writers = [],
        public MetadataProviderEpisodeFacts $facts = new MetadataProviderEpisodeFacts(),
    ) {}

    /** The same episode numbered `$absoluteNumber` in an absolute run. */
    public function withAbsoluteNumber(int $absoluteNumber): self
    {
        return clone($this, ['absoluteNumber' => $absoluteNumber]);
    }
}
