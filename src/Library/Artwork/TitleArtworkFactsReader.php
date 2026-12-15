<?php

declare(strict_types=1);

namespace App\Library\Artwork;

use App\Library\Models\ArtworkKind;

/**
 * Reads {@see TitleArtworkFacts} of a list of titles in a fixed number of queries, whatever the
 * list's length: one for the media managers, one for the media servers, one for the metadata
 * providers, and one for the source order a person chose.
 *
 * An album's cover art in its own folder is the last source of its poster, so it is looked up only
 * by a caller that asks, and {@see withFolderCovers()} looks it up only for the albums that can show
 * it. On a library whose albums Lidarr or a media server holds, that is none of a page's albums.
 */
class TitleArtworkFactsReader
{
    public function __construct(
        private readonly ArtworkSourceRepository $repository,
        private readonly ProviderArtworkSources $providers,
        private readonly TitleSourceOrder $order,
    ) {}

    /**
     * The facts of each real title among the ids, without any album's folder cover.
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

    /**
     * The facts with the folder cover of each album whose poster may come from its own folder: one
     * that no media manager or media server may hold a poster for, and one whose sources answered
     * that they hold none, which `$sourcesHoldNone` says from the artwork cache. It is asked only
     * about albums, because it looks at a file for each. A title a metadata provider answered is left
     * out, because only an album has a folder cover and no provider holds albums.
     *
     * @param array<int, TitleArtworkFacts> $facts
     * @param \Closure(int, TitleArtworkFacts): bool $sourcesHoldNone
     * @return array<int, TitleArtworkFacts>
     */
    public function withFolderCovers(array $facts, \Closure $sourcesHoldNone): array
    {
        $wanted = [];
        $held = [];
        foreach ($facts as $id => $titleFacts) {
            if ($titleFacts->providers !== []) {
                continue;
            }
            $titleFacts->sourcesMayHold(ArtworkKind::Poster) ? $held[] = $id : $wanted[] = $id;
        }
        foreach ($this->repository->albumsAmong($held) as $id) {
            if ($sourcesHoldNone($id, $facts[$id])) {
                $wanted[] = $id;
            }
        }
        foreach ($this->repository->folderCoversOf($wanted) as $id => $cover) {
            $facts[$id] = $facts[$id]->withFolderCover($cover);
        }

        return $facts;
    }

    /** The facts of one title without its folder cover, which hold nothing for an id that names none. */
    public function forTitle(int $mediaTitleId): TitleArtworkFacts
    {
        return $this->forTitles([$mediaTitleId])[$mediaTitleId] ?? new TitleArtworkFacts(null, [], [], TitleSourceOrder::walk($this->order->of(0)));
    }

    /** {@see forTitle()} with the cover an album's own folder holds, whatever its other sources hold. */
    public function forTitleWithFolderCover(int $mediaTitleId): TitleArtworkFacts
    {
        $facts = $this->forTitle($mediaTitleId);

        return $facts->providers === [] ? $facts->withFolderCover($this->repository->folderCoversOf([$mediaTitleId])[$mediaTitleId] ?? null) : $facts;
    }
}
