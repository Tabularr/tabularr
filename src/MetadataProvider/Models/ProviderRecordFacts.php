<?php

declare(strict_types=1);

namespace App\MetadataProvider\Models;

/**
 * What a provider's stored record says of one title, as the comparison of a Matched view of
 * Metadata Matches lays it beside what Tabularr knows of the title: the record's name, year,
 * runtime, original language, the IDs it links on other sites, and the episodes of each season.
 *
 * A record that holds no runtime of its own, as TMDB leaves many long series, carries the median
 * runtime of its episodes, and `$runtimeOfEpisodes` says so, so the comparison can say whose
 * runtime it shows.
 */
final readonly class ProviderRecordFacts
{
    /**
     * @param array<string, string> $ids The IDs the record links, keyed by column, such as `imdb_id`.
     * @param array<int, int> $seasonEpisodes The episodes of each season, keyed by season number, with specials at 0.
     */
    public function __construct(
        public string $providerId,
        public string $title,
        public ?int $year,
        public ?float $runtimeSeconds,
        public string $languageCode,
        public array $ids,
        public array $seasonEpisodes,
        public bool $runtimeOfEpisodes = false,
    ) {}
}
