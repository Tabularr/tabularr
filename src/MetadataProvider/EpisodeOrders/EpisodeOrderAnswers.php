<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeOrders;

use App\MetadataProvider\Models\MetadataProviderEpisodeList;
use App\MetadataProvider\Models\MetadataProviderEpisodeOrder;

/**
 * What a provider answered for a series' orders. An order in none of the lists keeps what is stored
 * of it, so an answer that says nothing of an order never reads as an order that went away.
 */
final readonly class EpisodeOrderAnswers
{
    /**
     * @param list<MetadataProviderEpisodeOrder> $offered The orders the provider's record of the series names.
     * @param list<MetadataProviderEpisodeList> $lists The orders that answered with episodes.
     * @param list<MetadataProviderEpisodeOrder> $gone The orders the provider says it does not hold.
     * @param list<array{order: MetadataProviderEpisodeOrder, reason: string}> $failed The orders that failed.
     * @param bool $complete Whether each order asked for answered or failed, rather than the pass ending first.
     * @param bool $every Whether the fetch asked for every order the record offers that was due, rather
     *                    than only those a media server shows the series in.
     */
    public function __construct(
        public array $offered,
        public array $lists,
        public array $gone,
        public array $failed,
        public bool $complete,
        public int $requests,
        public bool $every = true,
    ) {}
}
