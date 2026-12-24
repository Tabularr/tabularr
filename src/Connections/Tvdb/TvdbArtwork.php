<?php

declare(strict_types=1);

namespace App\Connections\Tvdb;

use App\Connections\Registry\Connection;
use App\Core\Http\HttpClient;
use App\Core\Utils\Cast;
use App\ImageCache\ArtworkFetchDiagnostics;
use App\ImageCache\CoverImage;
use App\Library\Models\ArtworkKind;
use App\MetadataProvider\MetadataProviderArtwork;
use App\MetadataProvider\MetadataProviderImageFetch;

/**
 * Fetches TheTVDB's posters, backgrounds, banners, season posters, episode stills and people
 * photos from its artwork host, which needs no key.
 *
 * TheTVDB answers a title's images as full addresses and an episode's as a path, both on
 * `artworks.thetvdb.com`, and keeps one size of each, so an original is the image every page
 * shows. {@see path()} turns either into the path this class stores and fetches, and refuses any
 * other host. Redirects stay disabled, so the fixed host is the only one ever reached.
 */
final readonly class TvdbArtwork implements MetadataProviderArtwork
{
    public const string IMAGE_BASE_URL = 'https://artworks.thetvdb.com';

    private const string PATH_PATTERN = '~^/banners/[A-Za-z0-9_-]+(?:/[A-Za-z0-9_.-]+)*\.(jpg|jpeg|png|webp)$~i';

    public function __construct(private HttpClient $httpClient) {}

    public function types(): array
    {
        return [TvdbModule::TYPE];
    }

    /**
     * The path of an image TheTVDB names by address or by path, or '' for anything its artwork
     * host would not serve.
     */
    public static function path(mixed $value): string
    {
        $text = trim(Cast::toString($value));
        foreach ([self::IMAGE_BASE_URL, 'http://artworks.thetvdb.com'] as $base) {
            if (str_starts_with(strtolower($text), $base . '/')) {
                $text = substr($text, strlen($base));
                break;
            }
        }

        return preg_match(self::PATH_PATTERN, $text) === 1 && !str_contains($text, '..') ? $text : '';
    }

    public function fetchTitleArt(Connection $connection, string $path, ArtworkKind $kind, bool $original = false, ?ArtworkFetchDiagnostics $diagnostics = null): ?CoverImage
    {
        return in_array($kind, [ArtworkKind::Poster, ArtworkKind::Fanart, ArtworkKind::Banner], true) ? $this->fetch($path, $original, $diagnostics) : null;
    }

    public function fetchEpisodeStill(Connection $connection, string $path): ?CoverImage
    {
        return $this->fetch($path);
    }

    public function fetchPersonPhoto(Connection $connection, string $path, ?ArtworkFetchDiagnostics $diagnostics = null): ?CoverImage
    {
        return $this->fetch($path, diagnostics: $diagnostics);
    }

    public function publicAddress(string $path): ?string
    {
        $clean = self::path($path);

        return $clean === '' ? null : self::IMAGE_BASE_URL . $clean;
    }

    /**
     * A bounded raster image from the artwork host, or null for a refused path or a failed fetch. An
     * `$original`, which Write Artwork Files saves, takes the larger limit of a saved image.
     */
    private function fetch(string $value, bool $original = false, ?ArtworkFetchDiagnostics $diagnostics = null): ?CoverImage
    {
        $path = self::path($value);
        if ($path === '') {
            return null;
        }
        return MetadataProviderImageFetch::fetch($this->httpClient, self::IMAGE_BASE_URL . $path, $original, $diagnostics);
    }
}
