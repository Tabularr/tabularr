<?php

declare(strict_types=1);

namespace App\MetadataProvider\Models;

/**
 * The episode order the chain resolved for one title: the order, the name an alternate needs,
 * the provider order chosen by id, and the step that answered. `$fallback` is what the rest of the
 * chain resolves, for an order chosen by id that the provider does not offer.
 */
final readonly class ResolvedEpisodeOrder
{
    public function __construct(
        public EpisodeOrder $order,
        public EpisodeOrderSource $source,
        public string $name = '',
        public string $providerOrderId = '',
        public ?self $fallback = null,
    ) {}

    /**
     * What this resolution asks of a provider. A title is fetched again when its stored request
     * differs, so the order its episodes are stored in always follows the chain.
     */
    public function requestKey(): string
    {
        if ($this->providerOrderId !== '') {
            return 'id:' . $this->providerOrderId;
        }

        return $this->order === EpisodeOrder::Alternate ? 'alternate:' . $this->name : $this->order->value;
    }
}
