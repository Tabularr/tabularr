<?php

declare(strict_types=1);

namespace App\MetadataProvider\Matching;

use App\MetadataProvider\Models\MetadataProviderTitle;

/**
 * The fields of a provider's title the matcher scores, read once per candidate.
 *
 * Durations are seconds. Season episode counts are keyed by season number in the provider's
 * aired order. `$externalIds` holds the ids the provider links the title to, its own included.
 */
final readonly class MatchDetail
{
    /**
     * @param list<string> $alternateTitles
     * @param array<int, int> $seasonEpisodes
     * @param array<string, string> $externalIds
     */
    public function __construct(
        public string $providerId,
        public string $title,
        public string $originalTitle,
        public ?int $year,
        public string $originalLanguageCode,
        public array $alternateTitles,
        public ?float $runtimeSeconds,
        public array $seasonEpisodes,
        public array $externalIds = [],
    ) {}

    public static function fromTitle(MetadataProviderTitle $title): self
    {
        return new self(
            $title->providerId,
            $title->title,
            $title->originalTitle,
            $title->year,
            $title->originalLanguageCode,
            $title->alternateTitles,
            $title->durationSeconds,
            $title->seasonEpisodeCounts,
            $title->externalIds,
        );
    }
}
