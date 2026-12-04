<?php

declare(strict_types=1);

namespace App\MetadataProvider\Models;

/**
 * The small facts a metadata provider answers about an episode beside its numbers, name, date,
 * plot, and crew, kept on the episode's provider row so a person can read them in the media table.
 * See docs/METADATA_PROVIDERS.md "Facts kept for the media table".
 *
 * TMDB answers the finale, the production code, and the rating, and TheTVDB answers the finale,
 * where a special airs among the episodes, and whether the episode is a movie. A null or '' is a
 * value the provider did not answer.
 */
final readonly class MetadataProviderEpisodeFacts
{
    /**
     * @param FinaleType|null $finale Whether the episode ends a part of its series, and which.
     * @param string $productionCode The studio's own code for the episode, such as `101`.
     * @param float|null $rating The provider's rating of the episode on its 0 to 10 scale, null with no votes.
     * @param int|null $voteCount How many people rated the episode on the provider.
     * @param int|null $airsBeforeSeason The season a special airs before, by TheTVDB's aired numbering.
     * @param int|null $airsBeforeEpisode The episode of that season a special airs before.
     * @param int|null $airsAfterSeason The season a special airs after, when it airs after a whole season.
     * @param bool|null $isMovie Whether TheTVDB marks the episode as a movie of the series.
     */
    public function __construct(
        public ?FinaleType $finale = null,
        public string $productionCode = '',
        public ?float $rating = null,
        public ?int $voteCount = null,
        public ?int $airsBeforeSeason = null,
        public ?int $airsBeforeEpisode = null,
        public ?int $airsAfterSeason = null,
        public ?bool $isMovie = null,
    ) {}
}
