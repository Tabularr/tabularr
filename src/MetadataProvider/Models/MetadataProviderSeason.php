<?php

declare(strict_types=1);

namespace App\MetadataProvider\Models;

/**
 * One season of a series in one episode order, as a metadata provider answers it. A date is
 * `Y-m-d`, the poster is the provider's image path, and the plot is the asked language's, each '' for
 * none. The rating is the provider's on its 0 to 10 scale, and null when it answers none.
 */
final readonly class MetadataProviderSeason
{
    public function __construct(
        public int $number,
        public string $name,
        public ?string $airDate = null,
        public ?int $episodeCount = null,
        public string $posterPath = '',
        public string $overview = '',
        public ?float $rating = null,
    ) {}
}
