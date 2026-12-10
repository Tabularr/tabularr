<?php

declare(strict_types=1);

namespace App\Connections\Plex\Cover;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionFailure;
use App\Core\Http\HttpClient;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\ImageCache\ArtworkFetchDiagnostics;
use App\ImageCache\CoverImage;
use App\ImageCache\ImageValidator;

/**
 * Fetches artwork from a Plex Media Server, mirroring
 * {@see \App\Connections\Servarr\Cover\ServarrCoverClient}.
 *
 * The `X-Plex-Token` is sent as a request header and is never appended to a URL handed to
 * the browser. The artwork proxy {@see \App\Web\Controllers\MediaArtworkController} is the
 * only caller, so the token stays server-side.
 *
 * Art types map to the Plex image routes: `thumb` for the poster, `art` for the background,
 * `banner` and `theme`.
 *
 * A poster and a background come resized from Plex's photo transcoder, by the versioned path the
 * item's metadata names, such as `/library/metadata/1/thumb/1795608870`. The version is what
 * says the picture changed, because Plex sends no tag or date with an image. Measured on
 * 2026-11-25 on Plex 1.43.3, a new poster moved the version, and the transcoder went on serving
 * the old poster for an unversioned path.
 */
final readonly class PlexArtworkClient
{
    /** Art types Plex serves at `/library/metadata/{ratingKey}/{type}`. */
    private const array ART_TYPES = ['thumb', 'art', 'banner', 'theme', 'clearLogo', 'squareArt'];

    public function __construct(
        private HttpClient $httpClient,
        private LoggerInterface $logger,
    ) {}

    /**
     * Fetches one artwork image for a rating key, or null when it does not resolve
     * to a 2xx image. `$artType` is validated against the known Plex routes.
     *
     * @param bool $original The item's whole image rather than one of the size a page shows.
     * @param ImageValidator|null $held What the caller holds, which the item's versioned path is
     *                                  compared with before any image is fetched.
     */
    public function fetchArt(string $baseUrl, #[\SensitiveParameter] string $token, int $ratingKey, string $artType, ?ArtworkFetchDiagnostics $diagnostics = null, bool $original = false, ?ImageValidator $held = null): ?CoverImage
    {
        $baseUrl = rtrim(trim($baseUrl), '/');
        $artType = match (strtolower(trim($artType))) {
            'clearlogo' => 'clearLogo', 'squareart' => 'squareArt', default => strtolower(trim($artType)),
        };
        if ($baseUrl === '' || $token === '' || $ratingKey < 1 || !in_array($artType, self::ART_TYPES, true)) {
            return null;
        }

        $size = $original ? null : match ($artType) {
            'thumb' => [SettingsRegistry::ARTWORK_POSTER_WIDTH_PX, SettingsRegistry::ARTWORK_POSTER_WIDTH_PX],
            'art'   => [SettingsRegistry::ARTWORK_FANART_WIDTH_PX, SettingsRegistry::ARTWORK_FANART_HEIGHT_PX],
            default => null,
        };
        $path = $size === null ? '' : $this->versionedPath($baseUrl, $token, $ratingKey, $artType, $diagnostics);
        if ($path === null) {
            return null;
        }
        if ($size !== null && $path !== '') {
            $address = $baseUrl . $path . '@' . $size[0];
            if ($held !== null && $held->names($address)) {
                return CoverImage::unchanged($held);
            }
            $resized = $this->fetchImage($baseUrl . '/photo/:/transcode?' . http_build_query([
                'width' => $size[0], 'height' => $size[1], 'minSize' => 1, 'upscale' => 0, 'quality' => 90, 'url' => $path,
            ], '', '&', PHP_QUERY_RFC3986), $token, ImageValidator::of($address), null, true);
            if ($resized !== null) {
                return $resized;
            }
            // A server whose transcoder cannot read the image still serves it whole.
            return $this->fetchImage($baseUrl . $path, $token, ImageValidator::of($address), $diagnostics);
        }

        return $this->fetchImage($baseUrl . '/library/metadata/' . $ratingKey . '/' . $artType, $token, null, $diagnostics);
    }

    /**
     * The path of an item's image with the version Plex names it by, '' when its metadata names
     * none, or null when the server did not answer for the item, whose image it would not serve
     * either. Only a path of an item's own is taken, because the answer came from the server.
     */
    private function versionedPath(string $baseUrl, #[\SensitiveParameter] string $token, int $ratingKey, string $artType, ?ArtworkFetchDiagnostics $diagnostics): ?string
    {
        $response = $this->httpClient->get($baseUrl . '/library/metadata/' . $ratingKey, [
            'Accept: application/json',
            'X-Plex-Token: ' . $token,
        ], [
            'connect_timeout' => SettingsRegistry::PLEX_ARTWORK_CONNECT_TIMEOUT_SECONDS,
            'timeout'         => SettingsRegistry::PLEX_ARTWORK_FETCH_TIMEOUT_SECONDS,
            'follow_location' => true,
            'max_bytes'       => SettingsRegistry::MEDIA_ARTWORK_ITEM_MAX_BYTES,
            'log_failure'     => false,
        ]);
        if ($response['status'] < 200 || $response['status'] >= 300) {
            $diagnostics?->record($response['status'], '', '');
            $this->logFailure($response, $baseUrl . '/library/metadata/' . $ratingKey, $token, false);

            return null;
        }
        $container = Json::decodeArrayOrEmpty($response['body'])['MediaContainer'] ?? null;
        $items = is_array($container) ? ($container['Metadata'] ?? null) : null;
        $item = is_array($items) ? ($items[0] ?? null) : null;
        $path = is_array($item) ? Cast::toString($item[$artType] ?? '') : '';

        return preg_match('~^/library/metadata/\d+/(?:thumb|art)/\d+$~D', $path) === 1 ? $path : '';
    }

    /**
     * @param bool $resizing whether this is the resized copy, which a server whose transcoder
     *                       cannot read the image refuses while it still serves the image whole,
     *                       so only no answer at all is a failure worth a line
     */
    private function fetchImage(string $url, #[\SensitiveParameter] string $token, ?ImageValidator $validator, ?ArtworkFetchDiagnostics $diagnostics, bool $resizing = false): ?CoverImage
    {
        $response = $this->httpClient->get($url, [
            'Accept: image/*',
            'X-Plex-Token: ' . $token,
        ], [
            'connect_timeout' => SettingsRegistry::PLEX_ARTWORK_CONNECT_TIMEOUT_SECONDS,
            'timeout'         => SettingsRegistry::PLEX_ARTWORK_FETCH_TIMEOUT_SECONDS,
            'follow_location' => true,
            'max_bytes'       => SettingsRegistry::MEDIA_ARTWORK_FETCH_MAX_BYTES,
            'log_failure'     => false,
        ]);

        $diagnostics?->record($response['status'], $response['body'], $response['content_type']);
        if ($response['status'] < 200 || $response['status'] >= 300) {
            $this->logFailure($response, $url, $token, $resizing);

            return null;
        }

        return CoverImage::fromFetchedBytes($response['body'], $validator);
    }

    /**
     * Writes the one line of a failed request, which names Plex, its address, and why. A 404 is
     * an image the server does not have, an answer rather than a failure, and so is any answer to
     * the resized copy when `$answeredIsFine`.
     *
     * @param array{status: int, ok?: bool, body?: string, error?: string|null, errno?: int, connected?: bool} $response
     */
    private function logFailure(array $response, string $url, #[\SensitiveParameter] string $token, bool $answeredIsFine): void
    {
        if ($answeredIsFine && $response['status'] >= 100) {
            return;
        }
        ConnectionFailure::logFor($this->logger, $response, 'Plex', 'GET', $url, ['X-Plex-Token: ' . $token], LogCategory::forClass(self::class), 'token', [404]);
    }
}
