<?php

declare(strict_types=1);

namespace App\MetadataProvider\Models;

/**
 * The small facts a metadata provider answers about a title beside what the canonical merge
 * reads, kept on the title's provider row so a person can read them in the media table. See
 * docs/METADATA_PROVIDERS.md "Facts kept for the media table".
 *
 * A field both providers answer with one meaning holds either one's answer, so the budget, the
 * production countries, the Wikidata id, and the last and next air dates read the same for TMDB
 * and TheTVDB. A field only one provider answers stays empty for the other. A null, '' or [] is a
 * value the provider did not answer. A date is `Y-m-d`, money is whole US dollars, and a country
 * is an ISO 3166-1 alpha-2 code.
 */
final readonly class MetadataProviderTitleFacts
{
    /**
     * @param list<string> $networks The names of the networks that air a series, in the provider's order.
     * @param int|null $voteCount How many people rated the title on the provider, which says how much its rating is worth.
     * @param string $wikidataId The title's Wikidata id, such as `Q23572`.
     * @param string $eidrId The title's EIDR id, such as `10.5240/C1B5-3BA1-8991-A571-8472-W`.
     * @param int|null $seasonCount The seasons the provider lists for a series, specials not counted.
     * @param bool|null $inProduction Whether a series is still being made.
     * @param string|null $lastAirDate The day a series' latest episode aired.
     * @param string|null $nextAirDate The day a series' next episode airs, as the provider knew it at the fetch.
     * @param int|null $nextSeasonNumber The season of the series' next episode.
     * @param int|null $nextEpisodeNumber The number of the series' next episode within its season.
     * @param list<string> $productionCountries The countries the title was made in, as alpha-2 codes.
     * @param string $homepage The title's own website, as an absolute https or http address.
     * @param bool|null $adult Whether the provider marks the title as adult content.
     * @param bool|null $softcore Whether the provider marks a series as softcore content.
     * @param int|null $collectionId The provider's id of the collection a movie belongs to.
     * @param int|null $budget What a movie cost to make.
     * @param int|null $boxOffice What a movie earned in cinemas worldwide.
     * @param int|null $boxOfficeUs What a movie earned in cinemas in the United States.
     * @param bool|null $video Whether the provider marks a movie as a video release rather than a film.
     * @param TvdbSeasonType|null $defaultSeasonType The episode order TheTVDB treats as a series' main one.
     * @param bool|null $orderRandomized Whether TheTVDB says its own episode order of a series is not to be trusted.
     * @param list<string> $airsDays The days of the week a series airs, Sunday first, as English day names.
     * @param string $airsTime The time of day a series airs, `HH:MM`, in the network's own time zone.
     */
    public function __construct(
        public array $networks = [],
        public ?int $voteCount = null,
        public string $wikidataId = '',
        public string $eidrId = '',
        public ?int $seasonCount = null,
        public ?SeriesType $seriesType = null,
        public ?bool $inProduction = null,
        public ?string $lastAirDate = null,
        public ?string $nextAirDate = null,
        public ?int $nextSeasonNumber = null,
        public ?int $nextEpisodeNumber = null,
        public array $productionCountries = [],
        public string $homepage = '',
        public ?bool $adult = null,
        public ?bool $softcore = null,
        public ?int $collectionId = null,
        public ?int $budget = null,
        public ?int $boxOffice = null,
        public ?int $boxOfficeUs = null,
        public ?bool $video = null,
        public ?TvdbSeasonType $defaultSeasonType = null,
        public ?bool $orderRandomized = null,
        public array $airsDays = [],
        public string $airsTime = '',
    ) {}
}
