<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Cover;

use App\Config\SettingsRegistry;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Http\HttpClient;
use App\ImageCache\ArtworkFetchDiagnostics;
use App\ImageCache\CoverImage;
use App\ImageCache\ImageValidator;

/**
 * The single source of truth for talking to a Servarr instance's MediaCover endpoint. It
 * owns the upstream path and URL variants, the poster-size filename fallbacks and the HTTP
 * fetch and probe primitives, so the cover proxy
 * {@see \App\Web\Controllers\MediaCoverController} and the source-agnostic artwork proxy
 * share one implementation rather than each keeping a copy.
 *
 * The candidate list is narrow, and every entry was measured against the live Sonarr, Radarr
 * and Lidarr instances on 2026-08-01. Lidarr's API spellings were measured on 2026-11-15.
 *
 * `/api/{version}/MediaCover/…` is the route that serves images to an API-key client, so it
 * is tried first. The bare `/MediaCover/…` route is a browser-session route: with only an
 * `X-Api-Key` it answers 200 with the SPA shell as `text/html`, which then has to be
 * rejected. Trying it first costs an extra upstream request on every hit and produces the
 * bulk of the "MediaCover file not found" warnings in the upstream's log.
 *
 * The lowercase `/api/{version}/mediacover/…` spelling is not a separate candidate, because
 * ASP.NET routing is case-insensitive and the live servers serve both spellings identically.
 *
 * A guessed `/{service}` reverse-proxy prefix is not a candidate either. A connection that
 * needs a path prefix carries it in its own `base_url`; see
 * {@see \App\Connections\Registry\ConnectionRegistry::buildConnectionBaseUrl()}. That base URL is
 * what the metadata sync talks to, so a missing prefix would already be failing the sync
 * rather than only the covers.
 */
final readonly class ServarrCoverClient
{
    public function __construct(
        private HttpClient $httpClient,
    ) {}

    /**
     * Fetches a cover image, trying every poster-size filename fallback and every upstream
     * path variant in turn. Returns the first candidate that responds with a 2xx image, or
     * null when none resolve.
     *
     * @param array<string, mixed> $query Extra query parameters forwarded upstream, already
     *                                     stripped of the proxy-only keys.
     * @param (\Closure(): bool)|null $outOfTime Whether the caller's time is spent, checked
     *                                           before each candidate after the first.
     * @param ImageValidator|null $held What the caller holds, which the candidate it came from is
     *                                  asked about by the date its file had.
     */
    public function fetchCover(
        string            $baseUrl,
        string            $service,
        string            $coverId,
        string            $filename,
        #[\SensitiveParameter]
        string            $apiKey,
        array             $query = [],
        ServarrCoverScope $scope = ServarrCoverScope::Title,
        bool $original = false,
        ?ArtworkFetchDiagnostics $diagnostics = null,
        ?\Closure $outOfTime = null,
        ?ImageValidator $held = null,
    ): ?CoverImage {
        if (!self::namesACoverFile($coverId, $filename)) {
            return null;
        }
        $queryString = http_build_query($query);
        $serviceAnswered = false;
        $asked = false;

        foreach ($this->buildFilenameCandidates($service, $scope, $filename, $original) as $candidate) {
            foreach ($this->buildUpstreamPaths($service, $scope, $coverId, $candidate) as $path => $isApiRoute) {
                if (!$isApiRoute && $serviceAnswered) {
                    // The API route answered for this connection, so it exists and reads the
                    // MediaCover directory the static route serves from. Asking the static
                    // route for a file the API route said is missing adds an upstream request
                    // and an upstream log line.
                    continue;
                }
                if ($asked && $outOfTime !== null && $outOfTime()) {
                    return null;
                }
                $asked = true;
                $url = $baseUrl . $path . ($queryString !== '' ? '?' . $queryString : '');
                $attempt = $this->attemptFetch($url, $apiKey, $diagnostics, $held);
                if ($attempt['image'] !== null) {
                    return $attempt['image'];
                }
                if ($isApiRoute && $attempt['answered']) {
                    $serviceAnswered = true;
                }
            }
        }

        return null;
    }

    /**
     * Whether an id and a file name name one file of a MediaCover folder. A media manager's ids are
     * numbers, and a dot segment would take the request, with the API key, to another address.
     */
    private static function namesACoverFile(string $coverId, string $filename): bool
    {
        return preg_match('/^\d{1,18}$/D', $coverId) === 1 && preg_match('/^[A-Za-z0-9_-][A-Za-z0-9_.-]{0,99}$/D', $filename) === 1;
    }

    /**
     * The poster-size fallbacks. Servarr stores several rescaled variants, so a request for
     * the generic name tries the sized variants first.
     *
     * Lidarr albums are the exception. Their art is a `cover.jpg` rather than a `poster.jpg`,
     * and an album carries no banner and no wide fanart, because those are artist-scoped, so
     * those types resolve to no candidate and cost no upstream requests rather than a full
     * walk that can only 404.
     *
     * @return list<string>
     */
    private function buildFilenameCandidates(string $service, ServarrCoverScope $scope, string $filename, bool $original = false): array
    {
        $normalized = strtolower($filename);

        if ($this->isLidarrAlbum($service, $scope)) {
            return match ($normalized) {
                'poster.jpg', 'cover.jpg' => $original ? ['cover.jpg', 'cover-500.jpg', 'cover-250.jpg'] : ['cover-500.jpg', 'cover-250.jpg', 'cover.jpg'],
                'banner.jpg', 'fanart.jpg', 'clearlogo.png' => [],
                default => [$filename],
            };
        }

        if ($normalized === 'poster.jpg') {
            return $original ? ['poster.jpg', 'poster-500.jpg', 'poster-250.jpg'] : ['poster-500.jpg', 'poster-250.jpg', 'poster.jpg'];
        }
        if ($normalized === 'banner.jpg') {
            return ['banner.jpg', 'banner-360.jpg'];
        }
        if ($normalized === 'fanart.jpg') {
            return ['fanart.jpg'];
        }

        return [$filename];
    }

    /**
     * Every upstream path a MediaCover image might live under, API route first.
     *
     * Lidarr's two routes spell the entity differently. Its API route names it, as
     * `Album/{albumId}` or `Artist/{artistId}`, and answers 404 for a bare id. Its static route
     * follows the folders on disk, `Albums/{albumId}` and a bare artist id. The bare static
     * space belongs to artists, so asking it for an album can return another artist's poster.
     *
     * @return array<string, bool> path to whether it is the API route
     */
    private function buildUpstreamPaths(string $service, ServarrCoverScope $scope, string $coverId, string $filename): array
    {
        $reference = rawurlencode($coverId) . '/' . rawurlencode($filename);
        [$apiReference, $staticReference] = match (true) {
            $this->isLidarrAlbum($service, $scope) => ['Album/' . $reference, 'Albums/' . $reference],
            strtolower($service) === 'lidarr' => ['Artist/' . $reference, $reference],
            default => [$reference, $reference],
        };

        return [
            '/api/' . $this->apiVersion($service) . '/MediaCover/' . $apiReference => true,
            '/MediaCover/' . $staticReference                                     => false,
        ];
    }

    private function isLidarrAlbum(string $service, ServarrCoverScope $scope): bool
    {
        return strtolower($service) === 'lidarr' && $scope === ServarrCoverScope::Title;
    }

    /**
     * The wire API version for the service, from the one registry that owns it. Lidarr is
     * `v1`, and Sonarr and Radarr are `v3`. An unknown service falls back to `v3`, which is
     * the guess the rest of the app makes for an unrecognized type.
     */
    private function apiVersion(string $service): string
    {
        $meta = ServarrTypeMeta::forType(strtolower($service));

        return $meta === null ? 'v3' : $meta->apiVersion;
    }

    /**
     * Fetches a single URL, retrying with the API key as a query parameter only when the
     * upstream rejected the header-based credential, since some upstreams and some reverse
     * proxies accept only `apikey=`. Retrying on any failure doubles every walk for the far
     * more common answer that there is no such image.
     *
     * @return array{image: ?CoverImage, answered: bool}
     */
    private function attemptFetch(string $url, #[\SensitiveParameter] string $apiKey, ?ArtworkFetchDiagnostics $diagnostics = null, ?ImageValidator $held = null): array
    {
        $response = $this->httpFetch($url, $apiKey, false, $held?->conditions($url) ?? []);
        $diagnostics?->record($response['status'], $response['body'], $response['content_type']);
        $image = $this->imageFrom($response, $url, $held);
        $answered = $response['status'] > 0;
        if ($image !== null || $apiKey === '' || !$this->isAuthRejection($response['status'])) {
            return ['image' => $image, 'answered' => $answered];
        }

        $urlWithKey = $this->appendApiKeyToUrl($url, $apiKey);
        if ($urlWithKey === $url) {
            return ['image' => null, 'answered' => $answered];
        }

        $retry = $this->httpFetch($urlWithKey, '', false, $held?->conditions($url) ?? []);
        $diagnostics?->record($retry['status'], $retry['body'], $retry['content_type']);

        return [
            'image'    => $this->imageFrom($retry, $url, $held),
            'answered' => $answered || $retry['status'] > 0,
        ];
    }

    /** A 401 or 403 means the credential was not accepted rather than that there is no such image. */
    private function isAuthRejection(int $status): bool
    {
        return $status === 401 || $status === 403;
    }

    private function appendApiKeyToUrl(string $url, #[\SensitiveParameter] string $apiKey): string
    {
        if ($apiKey === '' || str_contains($url, 'apikey=')) {
            return $url;
        }

        return $url . (str_contains($url, '?') ? '&' : '?') . 'apikey=' . rawurlencode($apiKey);
    }

    /**
     * Returns the image on a 2xx whose bytes are a raster image, and the held one's confirmation
     * on a 304. Null on any failure. `$url` is the address without a credential.
     *
     * @param array{status: int, content_type: string, body: string, headers: array<string, string>} $response
     */
    private function imageFrom(array $response, string $url, ?ImageValidator $held): ?CoverImage
    {
        if ($response['status'] === 304 && $held !== null && $held->names($url)) {
            return CoverImage::unchanged($held);
        }
        if ($response['status'] < 200 || $response['status'] >= 300) {
            return null;
        }

        return CoverImage::fromFetchedBytes($response['body'], ImageValidator::of($url, $response['headers']));
    }

    /**
     * The low-level HTTP request the fetch and probe paths share, routed through the shared
     * {@see HttpClient} transport. `$bodyless` issues a HEAD, which probes existence and the
     * Content-Type without downloading the payload. A connectivity failure surfaces as status
     * 0 with an empty body, which both callers treat as not an image.
     *
     * `$urlWithKey` is named that way because this is the only `$url` in the app that carries
     * a credential by design: {@see attemptFetch()} retries through
     * {@see appendApiKeyToUrl()}, so the argument can be `?apikey=<live key>`.
     *
     * @param list<string> $conditions
     * @return array{status: int, content_type: string, body: string, headers: array<string, string>}
     */
    private function httpFetch(#[\SensitiveParameter] string $urlWithKey, #[\SensitiveParameter] string $apiKey, bool $bodyless, array $conditions = []): array
    {
        $headers = ['Accept: image/*', ...$conditions];
        if ($apiKey !== '') {
            $headers[] = 'X-Api-Key: ' . $apiKey;
        }

        $options = [
            'connect_timeout' => SettingsRegistry::SERVARR_COVER_CONNECT_TIMEOUT_SECONDS,
            'timeout'         => $bodyless ? SettingsRegistry::SERVARR_COVER_PROBE_TIMEOUT_SECONDS : SettingsRegistry::SERVARR_COVER_FETCH_TIMEOUT_SECONDS,
            'follow_location' => true,
            'max_bytes'       => SettingsRegistry::MEDIA_ARTWORK_FETCH_MAX_BYTES,
        ];

        $response = $bodyless
            ? $this->httpClient->head($urlWithKey, $headers, $options)
            : $this->httpClient->get($urlWithKey, $headers, $options);

        return [
            'status'       => $response['status'],
            'content_type' => $response['content_type'],
            'body'         => $response['body'],
            'headers'      => $response['headers'] ?? [],
        ];
    }
}
