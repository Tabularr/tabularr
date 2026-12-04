<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeText;

/** A series that holds a file, with the episodes of that file in its own numbers. */
final readonly class SeriesFile
{
    /** @param list<array{season: int, number: int}> $episodes */
    public function __construct(
        public SeriesKey $series,
        public array $episodes,
    ) {}
}
