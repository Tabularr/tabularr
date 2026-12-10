<?php

declare(strict_types=1);

namespace App\Connections\Jellyfin\Cover;

use App\Config\SettingsRegistry;
use App\Connections\Jellyfin\Support\JellyfinFamilyAuth;
use App\Connections\Registry\ConnectionFailure;
use App\Core\Http\HttpClient;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\ImageCache\ArtworkFetchDiagnostics;
use App\ImageCache\CoverImage;
use App\ImageCache\ImageValidator;

/**
 * Fetches artwork from a Jellyfin or Emby server, mirroring
 * {@see \App\Connections\Plex\Cover\PlexArtworkClient}.
 *
 * The credential from {@see JellyfinFamilyAuth} is sent as a request header and is never
 * appended to a URL handed to the browser. The artwork proxy
 * {@see \App\Web\Controllers\MediaArtworkController} is the only caller, so the credential
 * stays server-side.
 *
 * Measured: `/Items/{id}/Images/{type}` answers 200 with image/jpeg for a type the server
 * holds and 404 for one it does not, so a miss is a clean null rather than a placeholder
 * image. It also answers without authentication, and the header is sent anyway, because an
 * unauthenticated endpoint staying unauthenticated across upgrades is not a contract worth
 * depending on. On 2026-08-08 Jellyfin 12.0 removed the header this class used to send and
 * only the shared authority's new scheme works, and artwork survived because the route is
 * unauthenticated, which is the accident this docblock declines to depend on.
 *
 * A width asks the server for a resized image, which each serves at a quality of 90 and never
 * larger than its own. Measured on 2026-11-25, Jellyfin 12 answers a held image's date with 304
 * and Emby a held image's tag, and a changed image moved the date, the tag, and the item's
 * `ImageTags` alike.
 *
 * `Backdrop` is the fanart type here, and it is the one place the naming does not line up
 * with `ImageTags`: posters and banners live in the `ImageTags` map and backdrops in the
 * sibling `BackdropImageTags` list. The route name is `Backdrop` either way.
 */
final readonly class JellyfinFamilyArtworkClient
{
    /** Art types these servers serve at `/Items/{id}/Images/{type}`. */
    private const array ART_TYPES = ['Primary', 'Backdrop', 'Banner', 'Logo', 'Thumb'];

    public function __construct(
        private HttpClient $httpClient,
        private LoggerInterface $logger,
    ) {}

    /**
     * Fetches one artwork image for an item id, or null when it does not resolve to a
     * 2xx image. `$artType` is validated against the known routes.
     *
     * `$itemId` is a string rather than an int, because Jellyfin's ids are 32 hex characters
     * and an int cast collapses every one of them to 0.
     *
     * @param int|null $maxWidth The width to resize to, or null for the server's own image.
     */
    public function fetchArt(string $baseUrl, #[\SensitiveParameter] string $token, string $itemId, string $artType, ?ArtworkFetchDiagnostics $diagnostics = null, ?int $maxWidth = null, ?ImageValidator $held = null): ?CoverImage
    {
        $baseUrl = rtrim(trim($baseUrl), '/');
        $itemId = trim($itemId);
        if ($baseUrl === '' || $token === '' || $itemId === '' || !in_array($artType, self::ART_TYPES, true)) {
            return null;
        }

        $url = $baseUrl . '/Items/' . rawurlencode($itemId) . '/Images/' . $artType
            . ($maxWidth === null ? '' : '?maxWidth=' . $maxWidth . '&quality=90');

        $response = $this->httpClient->get($url, [
            'Accept: image/*',
            ...JellyfinFamilyAuth::headers($token),
            ...($held?->conditions($url) ?? []),
        ], [
            'connect_timeout' => SettingsRegistry::PLEX_ARTWORK_CONNECT_TIMEOUT_SECONDS,
            'timeout'         => SettingsRegistry::PLEX_ARTWORK_FETCH_TIMEOUT_SECONDS,
            'follow_location' => true,
            'max_bytes'       => SettingsRegistry::MEDIA_ARTWORK_FETCH_MAX_BYTES,
            'log_failure'     => false,
        ]);

        $diagnostics?->record($response['status'], $response['body'], $response['content_type']);
        $body = $response['body'];

        if ($response['status'] === 304 && $held !== null && $held->names($url)) {
            return CoverImage::unchanged($held);
        }
        if ($response['status'] < 200 || $response['status'] >= 300) {
            // The client serves Jellyfin and Emby alike and is not told which, so the line names
            // the media server by its address. A 404 is an image the server does not have.
            ConnectionFailure::logFor($this->logger, $response, 'The media server', 'GET', $url, JellyfinFamilyAuth::headers($token), LogCategory::forClass(self::class), 'API key', [404]);

            return null;
        }

        return CoverImage::fromFetchedBytes($body, ImageValidator::of($url, $response['headers'] ?? []));
    }
}
