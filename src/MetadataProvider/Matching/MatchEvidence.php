<?php

declare(strict_types=1);

namespace App\MetadataProvider\Matching;

/**
 * What the files on disk say of a title, which the matcher holds each candidate against.
 *
 * A movie's runtime is its longest video file, the main feature. A series' runtime is the
 * median of its episode files. Languages are ISO 639-1 codes, most used first.
 */
final readonly class MatchEvidence
{
    /**
     * @param array<int, int> $seasonEpisodes Episodes with a file per season number, specials left out.
     * @param list<string> $audioLanguages Lowercase ISO 639-1 codes of the audio tracks, most used first.
     */
    public function __construct(
        public array $seasonEpisodes = [],
        public ?float $runtimeSeconds = null,
        public array $audioLanguages = [],
    ) {}
}
