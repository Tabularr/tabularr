<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Library\Artwork\ArtworkSourceRepository;
use App\Library\Artwork\ProviderArtworkSources;
use App\Library\Models\ArtworkFlags;

/**
 * The one choice of a title's, a season's and an episode's artwork URLs for every page that
 * shows them. See docs/METADATA_PROVIDERS.md "Provider artwork and credits".
 *
 * A kind that a media manager or media server may hold gets the artwork proxy's URL, which walks
 * `metadata.source_precedence`. A kind every such source proves absent goes to the title's
 * metadata providers, in the order {@see ProviderArtworkSources} gives, and gets their URL only
 * when an enabled provider holds it. So a provider's image never shows in place of Plex's,
 * Sonarr's or Radarr's.
 */
final class TitleArtworkUrls
{
    /** The kinds a metadata provider answers a path for, by the column that holds it. */
    private const array PROVIDER_PATH_COLUMNS = ['poster' => 'poster_path', 'fanart' => 'backdrop_path', 'banner' => 'banner_path'];

    public function __construct(
        private readonly ArtworkProxyUrlBuilder $urls,
        private readonly ArtworkSourceRepository $sources,
        private readonly ProviderArtworkSources $providers,
    ) {}

    /**
     * Each requested kind's URL, '' for a kind no source holds.
     *
     * @param list<string> $types The kinds, each one of poster|banner|fanart.
     * @param list<array{present: bool, flags: int|null}> $mediaServers One entry per media server.
     */
    public function forTitle(?int $mediaTitleId, array $types, bool $servarrPresent, ?int $servarrFlags, array $mediaServers): TitleArtwork
    {
        $urls = [];
        $missing = [];
        foreach ($types as $type) {
            if ($mediaTitleId === null || $mediaTitleId < 1) {
                $urls[$type] = '';
                continue;
            }
            $suppressed = ArtworkFlags::suppressArtworkUrl($type, $servarrPresent, $servarrFlags, $mediaServers);
            $urls[$type] = $suppressed ? '' : $this->urls->build($mediaTitleId, $type);
            if ($suppressed && isset(self::PROVIDER_PATH_COLUMNS[$type])) {
                $missing[] = $type;
            }
        }
        if ($missing === [] || $mediaTitleId === null) {
            return new TitleArtwork($urls);
        }
        $provided = $this->fromProviders($mediaTitleId, $missing);

        return new TitleArtwork(array_merge($urls, array_filter($provided->urls, static fn(string $url): bool => $url !== '')));
    }

    /**
     * Each kind's URL from the title's metadata providers, '' for a kind none holds. A caller asks
     * only for the kinds every other source lacks.
     *
     * @param list<string> $types The kinds, each one of poster|banner|fanart.
     */
    public function fromProviders(int $mediaTitleId, array $types): TitleArtwork
    {
        $urls = [];
        $rows = $mediaTitleId < 1 ? [] : $this->providers->title($mediaTitleId);
        foreach ($types as $type) {
            $urls[$type] = '';
            if (!isset(self::PROVIDER_PATH_COLUMNS[$type])) {
                continue;
            }
            foreach ($rows as $row) {
                if ($row[self::PROVIDER_PATH_COLUMNS[$type]] !== '') {
                    $urls[$type] = $this->urls->buildProvider($mediaTitleId, $type);
                    break;
                }
            }
        }

        return new TitleArtwork($urls);
    }

    /**
     * A season's `poster` URL: the media servers' where one holds the season, else the first
     * metadata provider's when one holds a poster for it, else ''.
     */
    public function forSeason(int $mediaTitleId, int $seasonNumber): TitleArtwork
    {
        $volumeId = $mediaTitleId < 1 || $seasonNumber < 0 ? null : $this->sources->resolveVolumeId($mediaTitleId, $seasonNumber);
        if ($volumeId === null) {
            return new TitleArtwork(['poster' => '']);
        }
        if ($this->sources->mediaServerHoldsVolume($volumeId)) {
            return new TitleArtwork(['poster' => $this->urls->buildSeason($mediaTitleId, $seasonNumber)]);
        }
        return new TitleArtwork(['poster' => self::anyPath($this->providers->season($mediaTitleId, $seasonNumber))
            ? $this->urls->buildSeason($mediaTitleId, $seasonNumber, true)
            : '']);
    }

    /**
     * An episode's `still` URL, chosen as {@see forSeason()} chooses a season's poster.
     */
    public function forEpisode(int $mediaTitleId, int $seasonNumber, int $episodeNumber): TitleArtwork
    {
        $entryId = $mediaTitleId < 1 || $seasonNumber < 0 || $episodeNumber < 1
            ? null
            : $this->sources->resolveEntryId($mediaTitleId, $seasonNumber, $episodeNumber);
        if ($entryId === null) {
            return new TitleArtwork(['still' => '']);
        }
        if ($this->sources->mediaServerHoldsEntry($entryId)) {
            return new TitleArtwork(['still' => $this->urls->buildEpisode($mediaTitleId, $seasonNumber, $episodeNumber)]);
        }
        return new TitleArtwork(['still' => self::anyPath($this->providers->episode($mediaTitleId, $seasonNumber, $episodeNumber))
            ? $this->urls->buildEpisode($mediaTitleId, $seasonNumber, $episodeNumber, true)
            : '']);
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
