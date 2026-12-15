<?php

declare(strict_types=1);

namespace App\Connections\Plex\Cover;

use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Http\HttpClient;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\ImageCache\ArtworkFetchDiagnostics;
use App\ImageCache\CoverImage;
use App\ImageCache\ImageValidator;
use App\MediaServer\MediaServerCastPhotoSource;

/**
 * Fetches the person photos the Plex sync stores, from Plex's HTTPS image host or as a
 * relative path on a linked Plex connection.
 *
 * Redirects stay disabled, because an allowed origin can redirect to an arbitrary host.
 */
final readonly class PlexCastPhotoSource implements MediaServerCastPhotoSource
{
    /** The one absolute host a Plex photo URL may name. */
    private const string IMAGE_HOST = 'metadata-static.plex.tv';

    public function __construct(
        private ConnectionRegistry $connections,
        private HttpClient $httpClient,
        private LoggerInterface $logger,
    ) {}

    public function types(): array
    {
        return ['plex'];
    }

    public function fetchPhoto(string $photoUrl, array $connections, ?ImageValidator $held = null, ?ArtworkFetchDiagnostics $diagnostics = null): ?CoverImage
    {
        if (str_contains($photoUrl, '\\') || preg_match('/[\\x00-\\x20\\x7f]/', $photoUrl) === 1) {
            return null;
        }
        $parts = parse_url($photoUrl);
        if ($parts === false || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return null;
        }
        if (isset($parts['scheme']) || isset($parts['host'])) {
            if (strtolower($parts['scheme'] ?? '') !== 'https'
                || strtolower($parts['host'] ?? '') !== self::IMAGE_HOST
                || (isset($parts['port']) && $parts['port'] !== 443)) {
                return null;
            }
            return $this->fetchImage($photoUrl, null, $held, 'Plex', $diagnostics);
        }
        if (str_starts_with($photoUrl, '//') || ($parts['path'] ?? '') === '') {
            return null;
        }

        foreach ($connections as $connection) {
            $baseUrl = rtrim($this->connections->buildConnectionBaseUrl($connection), '/');
            if ($baseUrl === '') {
                continue;
            }
            $image = $this->fetchImage($baseUrl . '/' . ltrim($photoUrl, '/'), $connection->apiKey, $held, self::nameOf($connection), $diagnostics);
            if ($image !== null) {
                return $image;
            }
        }
        return null;
    }

    /** Fetches a bounded raster image, typed by its bytes, with the shared artwork timeouts and no redirects. */
    private function fetchImage(string $url, #[\SensitiveParameter] ?string $token, ?ImageValidator $held, string $label, ?ArtworkFetchDiagnostics $diagnostics): ?CoverImage
    {
        $headers = ['Accept: image/*', ...($held?->conditions($url) ?? [])];
        if ($token !== null) {
            $headers[] = 'X-Plex-Token: ' . $token;
        }
        $response = $this->httpClient->get($url, $headers, [
            'connect_timeout' => SettingsRegistry::PLEX_ARTWORK_CONNECT_TIMEOUT_SECONDS,
            'timeout' => SettingsRegistry::PLEX_ARTWORK_FETCH_TIMEOUT_SECONDS,
            'follow_location' => false,
            'max_bytes' => SettingsRegistry::PERSON_PHOTO_MAX_BYTES,
            'log_failure' => false,
        ]);
        if ($response['status'] === 304 && $held !== null && $held->names($url)) {
            return CoverImage::unchanged($held);
        }
        if (!$response['ok'] || $response['status'] < 200 || $response['status'] >= 300) {
            // A 404 is a photo the server does not have, which is an answer rather than a failure.
            ConnectionFailure::logFor($this->logger, $response, $label, 'GET', $url, $token === null ? [] : ['X-Plex-Token: ' . $token], LogCategory::forClass(self::class), 'token', [404]);
            $diagnostics?->record($response['status'], '', '');

            return null;
        }
        $image = CoverImage::fromFetchedBytes($response['body'], ImageValidator::of($url, $response['headers'] ?? []));
        if ($image === null) {
            $diagnostics?->record($response['status'], $response['body'], $response['content_type']);
        }

        return $image;
    }

    /** The name a failed request's line gives the connection. */
    private static function nameOf(Connection $connection): string
    {
        return $connection->name !== '' ? $connection->name : 'Plex';
    }
}
