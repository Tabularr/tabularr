<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Library\Artwork\ArtworkFrom;
use App\Library\Artwork\ArtworkSourceRepository;
use App\Library\Artwork\CachedTitleArtwork;
use App\Library\Artwork\ProviderArtworkSources;
use App\Library\Artwork\TitleArtworkFacts;
use App\Library\Artwork\TitleArtworkFactsReader;
use App\Library\Models\ArtworkKind;

/**
 * The one authority for the address of every image of a title a page shows: a title's poster,
 * banner and fanart, a season's poster, and an episode's still. See docs/METADATA_PROVIDERS.md
 * "Provider artwork and credits".
 *
 * A caller names the titles and the kinds, and this reads every source fact itself, through
 * {@see TitleArtworkFactsReader}, which reads a list of titles in a fixed number of queries. The
 * rule of which source gives each kind is {@see TitleArtworkFacts::from()}. A kind a media manager
 * or media server may hold gets the artwork route's plain address, which walks
 * `metadata.source_precedence`, unless the cache records that every one of them answered none and
 * a metadata provider holds it. A kind they all lack gets the provider's address where a usable
 * provider holds it, and no address otherwise, which the page draws as the empty frame. So a
 * provider's image never shows in place of Plex's, Sonarr's or Radarr's, and the route answers a
 * plain address none of them holds with the provider's image.
 *
 * {@see ArtworkProxyUrlBuilder} writes the addresses, and only this class and the artwork route
 * may use it, which `TitleArtworkAddressMustUseAuthorityRule` enforces.
 */
class TitleArtworkUrls
{
    public function __construct(
        private readonly ArtworkProxyUrlBuilder $urls,
        private readonly TitleArtworkFactsReader $facts,
        private readonly ArtworkSourceRepository $sources,
        private readonly ProviderArtworkSources $providers,
        private readonly CachedTitleArtwork $cache,
    ) {}

    /**
     * The images of each title, one entry for each id asked, with no address for an id that names
     * no title.
     *
     * @param list<int> $mediaTitleIds
     * @param list<ArtworkKind> $kinds
     * @return array<int, TitleArtwork>
     */
    public function forTitles(array $mediaTitleIds, array $kinds): array
    {
        $facts = $this->facts->forTitles($mediaTitleIds);
        $artwork = [];
        foreach ($mediaTitleIds as $id) {
            $artwork[$id] = $this->choose($id, $facts[$id] ?? null, $kinds);
        }

        return $artwork;
    }

    /**
     * The images of one title.
     *
     * @param list<ArtworkKind> $kinds
     */
    public function forTitle(?int $mediaTitleId, array $kinds): TitleArtwork
    {
        $id = $mediaTitleId ?? 0;

        return $this->forTitles([$id], $kinds)[$id];
    }

    /**
     * The poster address of each title, '' for a title no source holds a poster of.
     *
     * @param list<int> $mediaTitleIds
     * @return array<int, string>
     */
    public function posters(array $mediaTitleIds): array
    {
        return array_map(static fn(TitleArtwork $artwork): string => $artwork->url(ArtworkKind::Poster->value), $this->forTitles($mediaTitleIds, [ArtworkKind::Poster]));
    }

    /**
     * The poster of each card of the Posters view, whose address names the picture the cache holds,
     * so a browser keeps a copy until the picture changes. `held` is false for a poster whose source
     * is still to be asked, whose address names no picture and reaches the app.
     *
     * @param list<int> $mediaTitleIds
     * @return array<int, array{url: string, held: bool}>
     */
    public function cardPosters(array $mediaTitleIds): array
    {
        $facts = $this->facts->forTitles($mediaTitleIds);
        $cards = [];
        foreach ($mediaTitleIds as $id) {
            $titleFacts = $facts[$id] ?? null;
            $artwork = $this->choose($id, $titleFacts, [ArtworkKind::Poster]);
            $url = $artwork->url(ArtworkKind::Poster->value);
            $fromProvider = $artwork->from(ArtworkKind::Poster->value) === ArtworkFrom::Provider;
            $version = $url === '' || $titleFacts === null
                ? null
                : $this->cache->version($id, ArtworkKind::Poster, $fromProvider, $fromProvider ? $titleFacts->providerOrigin(ArtworkKind::Poster) : $titleFacts->origin());
            $cards[$id] = ['url' => $version === null || $version === '' ? $url : $url . '&v=' . $version, 'held' => $version !== null];
        }

        return $cards;
    }

    /**
     * A season's `poster`: the media servers' where one holds the season, else the first metadata
     * provider's when one holds a poster for it, else none.
     */
    public function forSeason(int $mediaTitleId, int $seasonNumber): TitleArtwork
    {
        $volumeId = $mediaTitleId < 1 || $seasonNumber < 0 ? null : $this->sources->resolveVolumeId($mediaTitleId, $seasonNumber);
        $from = match (true) {
            $volumeId === null                              => ArtworkFrom::Nothing,
            $this->sources->mediaServerHoldsVolume($volumeId) => ArtworkFrom::Sources,
            self::anyPath($this->providers->season($mediaTitleId, $seasonNumber)) => ArtworkFrom::Provider,
            default                                         => ArtworkFrom::Nothing,
        };

        return new TitleArtwork(
            ['poster' => $from === ArtworkFrom::Nothing ? '' : $this->urls->buildSeason($mediaTitleId, $seasonNumber, $from === ArtworkFrom::Provider)],
            ['poster' => $from],
        );
    }

    /**
     * An episode's `still`, chosen as {@see forSeason()} chooses a season's poster.
     */
    public function forEpisode(int $mediaTitleId, int $seasonNumber, int $episodeNumber): TitleArtwork
    {
        $entryId = $mediaTitleId < 1 || $seasonNumber < 0 || $episodeNumber < 1
            ? null
            : $this->sources->resolveEntryId($mediaTitleId, $seasonNumber, $episodeNumber);
        $from = match (true) {
            $entryId === null                                => ArtworkFrom::Nothing,
            $this->sources->mediaServerHoldsEntry($entryId)  => ArtworkFrom::Sources,
            self::anyPath($this->providers->episode($mediaTitleId, $seasonNumber, $episodeNumber)) => ArtworkFrom::Provider,
            default                                          => ArtworkFrom::Nothing,
        };

        return new TitleArtwork(
            ['still' => $from === ArtworkFrom::Nothing ? '' : $this->urls->buildEpisode($mediaTitleId, $seasonNumber, $episodeNumber, $from === ArtworkFrom::Provider)],
            ['still' => $from],
        );
    }

    /**
     * Each kind's address and source for one title. A kind the media managers and media servers may
     * hold, but which the cache records they answered none of, comes from a provider that holds it,
     * because the route would serve that provider's image anyway, and the address then names the
     * picture it shows.
     *
     * @param list<ArtworkKind> $kinds
     */
    private function choose(int $id, ?TitleArtworkFacts $facts, array $kinds): TitleArtwork
    {
        $urls = [];
        $from = [];
        $origin = null;
        foreach ($kinds as $kind) {
            $source = $facts === null || $id < 1 ? ArtworkFrom::Nothing : $facts->from($kind);
            if ($source === ArtworkFrom::Sources && $facts !== null && $facts->providerHolds($kind)
                && $this->cache->sourcesHoldNone($id, $kind, $origin ??= $facts->origin())) {
                $source = ArtworkFrom::Provider;
            }
            $urls[$kind->value] = match ($source) {
                ArtworkFrom::Sources  => $this->urls->build($id, $kind->value),
                ArtworkFrom::Provider => $this->urls->buildProvider($id, $kind->value),
                ArtworkFrom::Nothing  => '',
            };
            $from[$kind->value] = $source;
        }

        return new TitleArtwork($urls, $from);
    }

    /** @param list<array{type: string, path: string}> $rows */
    private static function anyPath(array $rows): bool
    {
        foreach ($rows as $row) {
            if ($row['path'] !== '') {
                return true;
            }
        }

        return false;
    }
}
