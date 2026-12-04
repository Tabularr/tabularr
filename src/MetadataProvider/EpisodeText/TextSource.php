<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeText;

/**
 * A metadata provider's row of a series whose episodes' directors, writers, and stills may be handed
 * to another program. `$episodeConnections` lists the provider's connections whose episodes may be,
 * the lowest first, which can name a connection other than the one the title row comes from, and
 * `$stills` says whether its episodes' stills may be.
 */
final readonly class TextSource
{
    /** @param list<int> $episodeConnections */
    public function __construct(
        public string $service,
        public array $episodeConnections,
        public bool $stills = false,
    ) {}
}
