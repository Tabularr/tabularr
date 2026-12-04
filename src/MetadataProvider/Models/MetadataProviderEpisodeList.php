<?php

declare(strict_types=1);

namespace App\MetadataProvider\Models;

/** A series' seasons and episodes in one episode order, as a metadata provider answers them. */
final readonly class MetadataProviderEpisodeList
{
    /**
     * @param list<MetadataProviderSeason> $seasons
     * @param list<MetadataProviderEpisode> $episodes
     */
    public function __construct(
        public MetadataProviderEpisodeOrder $order,
        public array $seasons,
        public array $episodes,
    ) {}
}
