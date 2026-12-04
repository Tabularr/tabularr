<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\MetadataProvider\Models\MetadataProviderEpisodeOrder;

/** One provider's order a person picks for one series. */
final readonly class EpisodeOrderPick
{
    public function __construct(
        public string $service,
        public MetadataProviderEpisodeOrder $order,
    ) {}
}
