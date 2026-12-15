<?php

declare(strict_types=1);

namespace App\Connections\Jellyfin\Cover;

use App\Config\SettingsRegistry;
use App\Connections\Jellyfin\Services\JellyfinFamilySyncService;
use App\Connections\Jellyfin\Support\JellyfinFamilyAuth;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Http\HttpClient;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\ImageCache\ArtworkFetchDiagnostics;
use App\ImageCache\CoverImage;
use App\ImageCache\ImageValidator;
use App\MediaServer\MediaServerCastPhotoSource;

/**
 * Fetches the person photos the Jellyfin and Emby syncs store, each from the one connection whose
 * sync stored it.
 *
 * A server answers a person's photo only at its own address, so the sync stores an address that
 * names the connection, `jellyfin://<connection key>/Items/<person id>/Images/Primary?tag=<tag>`, or
 * `emby://` for Emby, built by {@see photoUrl()}. This source fetches it only from that connection,
 * and only while it is one of the connections the caller hands over, which are those in use that
 * hold a title the person is credited on. Any other address, a Plex one included, is not this
 * source's, and a Plex photo source refuses these, because their scheme is not HTTPS.
 *
 * The tag names the photo's version, so a new photo on the server gives a new address. The photo
 * is asked for {@see SettingsRegistry::JELLYFIN_FAMILY_PERSON_PHOTO_WIDTH_PX} wide, because the
 * server's own copy is many times what the Cast pane shows. Redirects stay disabled.
 */
final readonly class JellyfinFamilyCastPhotoSource implements MediaServerCastPhotoSource
{
    /** The address {@see photoUrl()} builds, with the type, the connection key, the person, and the tag. */
    private const string URL_PATTERN = '~^(jellyfin|emby)://([A-Za-z0-9._-]+)/Items/([A-Za-z0-9-]+)/Images/Primary(?:\?tag=([A-Za-z0-9]+))?$~';

    public function __construct(
        private ConnectionRegistry $connections,
        private HttpClient $httpClient,
        private LoggerInterface $logger,
    ) {}

    public function types(): array
    {
        return JellyfinFamilySyncService::familyTypes();
    }

    /**
     * The address the sync stores for a person's photo on one connection, or null for a person
     * the server holds no photo of.
     */
    public static function photoUrl(string $type, string $connectionKey, string $personId, ?string $imageTag): ?string
    {
        $imageTag = trim((string) $imageTag);
        $url = $type . '://' . $connectionKey . '/Items/' . trim($personId) . '/Images/Primary' . ($imageTag === '' ? '' : '?tag=' . $imageTag);

        return $imageTag !== '' && preg_match(self::URL_PATTERN, $url) === 1 ? $url : null;
    }

    /** The key of the connection whose sync stored `$photoUrl`, or null when it is no address of this source. */
    public static function connectionKeyOf(string $photoUrl): ?string
    {
        return preg_match(self::URL_PATTERN, $photoUrl, $parts) === 1 ? $parts[2] : null;
    }

    public function fetchPhoto(string $photoUrl, array $connections, ?ImageValidator $held = null, ?ArtworkFetchDiagnostics $diagnostics = null): ?CoverImage
    {
        if (preg_match(self::URL_PATTERN, $photoUrl, $parts) !== 1) {
            return null;
        }
        [, $type, $key, $personId] = $parts;
        $tag = $parts[4] ?? '';
        $connection = array_find($connections, static fn(Connection $candidate): bool => $candidate->id === $key && strtolower($candidate->type) === $type);
        if ($connection === null) {
            return null;
        }
        $baseUrl = rtrim($this->connections->buildConnectionBaseUrl($connection), '/');
        $token = trim($connection->apiKey);
        if ($baseUrl === '' || $token === '') {
            return null;
        }

        $url = $baseUrl . '/Items/' . rawurlencode($personId) . '/Images/Primary?' . http_build_query(array_filter([
            'tag'      => $tag,
            'maxWidth' => SettingsRegistry::JELLYFIN_FAMILY_PERSON_PHOTO_WIDTH_PX,
            'quality'  => 90,
        ], static fn(string|int $value): bool => $value !== ''));
        $response = $this->httpClient->get($url, [
            'Accept: image/*',
            ...JellyfinFamilyAuth::headers($token),
            ...($held?->conditions($url) ?? []),
        ], [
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
            ConnectionFailure::logFor($this->logger, $response, $connection->name !== '' ? $connection->name : ConnectionTypeCatalog::label($connection->type), 'GET', $url, JellyfinFamilyAuth::headers($token), LogCategory::forClass(self::class), 'API key', [404]);
            $diagnostics?->record($response['status'], '', '');

            return null;
        }
        $image = CoverImage::fromFetchedBytes($response['body'], ImageValidator::of($url, $response['headers'] ?? []));
        if ($image === null) {
            $diagnostics?->record($response['status'], $response['body'], $response['content_type']);
        }

        return $image;
    }
}
