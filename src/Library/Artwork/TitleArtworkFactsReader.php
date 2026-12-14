<?php

declare(strict_types=1);

namespace App\Library\Artwork;

/**
 * Reads {@see TitleArtworkFacts} of a list of titles in a fixed number of queries, whatever the
 * list's length: one for the media managers, one for the media servers, one for the metadata
 * providers, and one for the source order a person chose.
 */
class TitleArtworkFactsReader
{
    public function __construct(
        private readonly ArtworkSourceRepository $repository,
        private readonly ProviderArtworkSources $providers,
        private readonly TitleSourceOrder $order,
    ) {}

    /**
     * The facts of each real title among the ids.
     *
     * @param list<int> $mediaTitleIds
     * @return array<int, TitleArtworkFacts>
     */
    public function forTitles(array $mediaTitleIds): array
    {
        $ids = array_values(array_unique(array_filter($mediaTitleIds, static fn(int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $orders = $this->order->ofTitles($ids);
        $managers = $this->repository->servarrSourcesOf($ids);
        $servers = $this->repository->mediaServerSourcesOf($ids);
        $providers = $this->providers->titles($ids, $orders);
        $facts = [];
        foreach ($ids as $id) {
            $facts[$id] = new TitleArtworkFacts($managers[$id] ?? null, $servers[$id] ?? [], $providers[$id] ?? [], TitleSourceOrder::walk($orders[$id] ?? []));
        }

        return $facts;
    }

    /** The facts of one title, which hold nothing for an id that names none. */
    public function forTitle(int $mediaTitleId): TitleArtworkFacts
    {
        return $this->forTitles([$mediaTitleId])[$mediaTitleId] ?? new TitleArtworkFacts(null, [], [], TitleSourceOrder::walk($this->order->of(0)));
    }
}
