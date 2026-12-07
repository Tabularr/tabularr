<?php

declare(strict_types=1);

namespace App\MetadataProvider\Models;

/**
 * One series' stored episodes for one provider type, as the detail panel shows them: the order
 * they were fetched in, what the provider offers, and how many files outside the specials are the
 * episode of their own number in it, another one, none, and one a person has to judge. An empty
 * `$order` means the episodes were never fetched, and `$request` is what the fetch asked the
 * provider for, as {@see ResolvedEpisodeOrder::requestKey()} writes it.
 */
final readonly class MetadataProviderEpisodeState
{
    /** @param list<MetadataProviderEpisodeOrder> $offered */
    public function __construct(
        public string $titlePath,
        public string $order,
        public string $orderName,
        public string $source,
        public bool $fellBack,
        public array $offered,
        public string $episodesFetchedAt,
        public string $failure,
        public int $atNumber,
        public int $atAnother,
        public int $withoutMatch,
        public int $toReview,
        public string $request = '',
    ) {}
}
