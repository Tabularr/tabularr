<?php

declare(strict_types=1);

namespace App\Library\Artwork;

use App\Library\Models\ArtworkKind;

/**
 * Saves a title's poster before a page asks for it, from the source a page reads first, so the
 * first page that shows the title finds its poster saved.
 *
 * The source is {@see CachedTitleArtwork::pageSource()}, the one a card's address names. A title
 * that a media manager or a media server gives a poster for saves that poster, and the provider's
 * only where the artwork route would serve the provider's anyway: when they all hold none. Each
 * read goes through {@see CachedTitleArtwork}, so a poster the cache holds and that is still
 * current asks no source, and one that aged asks its source whether it changed.
 */
class TitlePosterSaver
{
    public function __construct(
        private readonly TitleArtworkFactsReader $facts,
        private readonly CachedTitleArtwork $artwork,
    ) {}

    /**
     * Saves the poster of each title in the order given, and stops once `$outOfTime` says so.
     *
     * @param list<int> $mediaTitleIds
     * @param \Closure(): bool $outOfTime
     * @return list<int> the titles it reached, whose poster is saved or which have none
     */
    public function save(array $mediaTitleIds, \Closure $outOfTime): array
    {
        $facts = $this->facts->forTitles($mediaTitleIds);
        $reached = [];
        foreach ($mediaTitleIds as $id) {
            if ($outOfTime()) {
                break;
            }
            $this->saveOne($id, $facts[$id] ?? null);
            $reached[] = $id;
        }

        return $reached;
    }

    /**
     * Reads the poster as the artwork route reads the address a card shows, which stores it: a plain
     * address asks the media managers and media servers, and the provider when they give none.
     */
    private function saveOne(int $id, ?TitleArtworkFacts $facts): void
    {
        $source = $this->artwork->pageSource($id, $facts, ArtworkKind::Poster);
        if ($source === ArtworkFrom::Sources) {
            if ($this->artwork->image($id, ArtworkKind::Poster) === null) {
                $this->artwork->providerImage($id, ArtworkKind::Poster);
            }
        } elseif ($source === ArtworkFrom::Provider) {
            $this->artwork->providerImage($id, ArtworkKind::Poster);
        }
    }
}
