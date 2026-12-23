<?php

declare(strict_types=1);

namespace App\Connections\Tmdb;

use App\Connections\Registry\Connection;
use App\Core\Http\HttpClient;
use App\ImageCache\ArtworkFetchDiagnostics;
use App\ImageCache\CoverImage;
use App\Library\Models\ArtworkKind;
use App\MetadataProvider\MetadataProviderArtwork;
use App\MetadataProvider\MetadataProviderImageFetch;

/**
 * Fetches TMDB's posters, backdrops, stills and profile photos from its image host, which needs
 * no key.
 *
 * The sizes are the smallest `/configuration` lists that still fill the detail panel on a
 * high-density screen: a poster at `w500`, a backdrop and a still at `w1280` and a photo at
 * `w185`. An original, which Write Artwork Files saves, is the image at the size TMDB keeps it.
 * TMDB has no banner, so a banner is never asked. Redirects stay disabled, so the fixed
 * host is the only one ever reached.
 */
final readonly class TmdbArtwork implements MetadataProviderArtwork
{
    public const string IMAGE_BASE_URL = 'https://image.tmdb.org/t/p/';

    private const string POSTER_SIZE = 'w500';
    private const string BACKDROP_SIZE = 'w1280';
    private const string PROFILE_SIZE = 'w185';
    private const string ORIGINAL_SIZE = 'original';

    public function __construct(private HttpClient $httpClient) {}

    public function types(): array
    {
        return [TmdbModule::TYPE];
    }

    public function fetchTitleArt(Connection $connection, string $path, ArtworkKind $kind, bool $original = false, ?ArtworkFetchDiagnostics $diagnostics = null): ?CoverImage
    {
        $size = match ($kind) {
            ArtworkKind::Poster => $original ? self::ORIGINAL_SIZE : self::POSTER_SIZE,
            ArtworkKind::Fanart => $original ? self::ORIGINAL_SIZE : self::BACKDROP_SIZE,
            default             => null,
        };

        return $size === null ? null : $this->fetch($size, $path, $diagnostics);
    }

    public function fetchEpisodeStill(Connection $connection, string $path): ?CoverImage
    {
        return $this->fetch(self::BACKDROP_SIZE, $path);
    }

    public function fetchPersonPhoto(Connection $connection, string $path, ?ArtworkFetchDiagnostics $diagnostics = null): ?CoverImage
    {
        return $this->fetch(self::PROFILE_SIZE, $path, $diagnostics);
    }

    /** The image at the size TMDB keeps it, which a player that fetches it scales itself. */
    public function publicAddress(string $path): ?string
    {
        $clean = TmdbTitleMapper::imagePath($path);

        return $clean === '' ? null : self::IMAGE_BASE_URL . self::ORIGINAL_SIZE . $clean;
    }

    /**
     * A bounded raster image from the image host, or null for a refused path or a failed fetch. An
     * original takes the larger limit of an image Write Artwork Files saves.
     */
    private function fetch(string $size, string $path, ?ArtworkFetchDiagnostics $diagnostics = null): ?CoverImage
    {
        if (TmdbTitleMapper::imagePath($path) === '') {
            return null;
        }
        return MetadataProviderImageFetch::fetch($this->httpClient, self::IMAGE_BASE_URL . $size . $path, $size === self::ORIGINAL_SIZE, $diagnostics);
    }
}
