<?php

declare(strict_types=1);

namespace App\Library\Artwork;

use App\ImageCache\ArtworkFetchDiagnostics;
use App\Library\Models\ArtworkKind;

/**
 * Saves a title's poster before a page asks for it, from the source a page reads first, so the
 * first page that shows the title finds its poster saved.
 *
 * The source is {@see CachedTitleArtwork::pageSource()}, the one a card's address names. A title
 * that a media manager or a media server gives a poster for saves that poster, and the provider's
 * or the album folder's only where the artwork route would serve it anyway: when they all hold
 * none. A poster the cache holds is not fetched again, also one whose source is asked once a
 * page shows it, because that page shows the saved one at once.
 */
class TitlePosterSaver
{
    public function __construct(
        private readonly TitleArtworkFactsReader $facts,
        private readonly CachedTitleArtwork $artwork,
    ) {}

    /**
     * The titles among these whose poster a page would wait for, in the order given. It asks no
     * source, and reads the titles' sources in a fixed number of queries.
     *
     * @param list<int> $mediaTitleIds
     * @return list<int>
     */
    public function waiting(array $mediaTitleIds): array
    {
        $facts = $this->artwork->posterFacts($this->facts, $mediaTitleIds);

        return array_values(array_filter($mediaTitleIds, fn(int $id): bool => $this->artwork->posterWaits($id, $facts[$id] ?? null)));
    }

    /**
     * Saves the poster of one title.
     *
     * @param \Closure(int, ArtworkFrom): bool $isDown whether the connection, by its row id, is one
     *        the caller found not answering for images of this source, which is not asked
     */
    public function save(int $mediaTitleId, \Closure $isDown): PosterSave
    {
        $facts = $this->artwork->posterFacts($this->facts, [$mediaTitleId])[$mediaTitleId] ?? null;
        $source = $this->artwork->pageSource($mediaTitleId, $facts, ArtworkKind::Poster);
        $connection = $facts?->connectionAskedFirst(ArtworkKind::Poster, $source);
        if ($connection !== null && $isDown($connection, $source)) {
            return new PosterSave(PosterSaveOutcome::Unanswered, connection: $connection);
        }
        $diagnostics = new ArtworkFetchDiagnostics(quiet: true);
        $image = $this->artwork->savePoster($mediaTitleId, $source, $diagnostics);
        $unanswered = array_map(strval(...), array_keys($diagnostics->unansweredConnections));
        if ($image === null) {
            return new PosterSave($diagnostics->errors === [] ? PosterSaveOutcome::NoPoster : PosterSaveOutcome::Unanswered, connection: $connection, unanswered: $unanswered);
        }

        return new PosterSave(
            // The cache refuses an image without a word, as on a nearly full disk, so it is asked. The
            // facts are read again, because an album whose other sources hold none shows its folder's cover now.
            $this->artwork->posterWaits($mediaTitleId, $this->artwork->posterFacts($this->facts, [$mediaTitleId])[$mediaTitleId] ?? null) ? PosterSaveOutcome::NotKept : PosterSaveOutcome::Saved,
            strlen($image->body),
            $connection,
            $unanswered,
        );
    }
}
