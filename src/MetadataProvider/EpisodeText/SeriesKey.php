<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeText;

/**
 * A series' row, named so that a row of another database is never taken for it. An id is given out
 * again in a database made anew, and its creation time is not.
 */
final readonly class SeriesKey
{
    public function __construct(
        public int $titleId,
        public string $createdAt,
        public ?int $tvdbId,
        public ?int $tmdbId,
    ) {}

    /** Whether both are one show by an id both hold. */
    public function isTheShowOf(self $other): bool
    {
        return $this->titleId === $other->titleId
            || ($this->tvdbId !== null && $this->tvdbId === $other->tvdbId)
            || ($this->tmdbId !== null && $this->tmdbId === $other->tmdbId);
    }
}
