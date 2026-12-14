<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Config\SettingsRegistry;
use App\Core\Http\HttpClient;
use App\ImageCache\CoverImage;

/**
 * Fetches one image from a provider's image host within the registry's time and size bounds.
 *
 * Redirects stay disabled, so the host the caller names is the only one ever reached. Only a
 * body whose bytes are a JPEG, PNG or WebP image is kept, whatever type the host wrote.
 */
final class MetadataProviderImageFetch
{
    private const array RASTER_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    /**
     * The image at a full address, or null for a failed fetch or a body that is not a raster image.
     * An `$original`, which Write Artwork Files saves, may be as large as a media server's original,
     * and an image a page shows keeps the smaller limit of its size.
     */
    public static function fetch(HttpClient $http, string $url, bool $original = false): ?CoverImage
    {
        $response = $http->get($url, ['Accept: image/*'], [
            'connect_timeout' => SettingsRegistry::METADATA_PROVIDER_IMAGE_CONNECT_TIMEOUT_SECONDS,
            'timeout'         => SettingsRegistry::METADATA_PROVIDER_IMAGE_FETCH_TIMEOUT_SECONDS,
            'follow_location' => false,
            'max_bytes'       => $original ? SettingsRegistry::MEDIA_ARTWORK_FETCH_MAX_BYTES : SettingsRegistry::METADATA_PROVIDER_IMAGE_MAX_BYTES,
        ]);
        if (!$response['ok'] || $response['status'] < 200 || $response['status'] >= 300) {
            return null;
        }

        $image = CoverImage::fromFetchedBytes($response['body']);

        return $image !== null && in_array($image->contentType, self::RASTER_TYPES, true) ? $image : null;
    }
}
