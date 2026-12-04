<?php

declare(strict_types=1);

namespace App\MediaServer;

use App\Connections\Registry\ConnectionPort;
use App\ImageCache\ArtworkFetchDiagnostics;
use App\ImageCache\CoverImage;
use App\ImageCache\ImageValidator;
use App\Library\Models\ArtworkKind;

/**
 * Fetches a title's art from a media server, for the artwork proxy.
 *
 * {@see MediaServerArtworkSources} maps each type in {@see types()} to its implementation.
 * The implementation maps each {@see ArtworkKind} to the server's own image name.
 */
interface MediaServerArtworkSource extends ConnectionPort
{
    /**
     * One kind of art for an item, or null when the server serves none.
     *
     * @param string $remoteId The item's `remote_id` on the server, as the satellite row stores it.
     * @param bool $original The server's whole image rather than one of the size a page shows.
     * @param ImageValidator|null $held What the caller holds. A server that says it is still the
     *                                  image answers {@see CoverImage::unchanged()} and sends no bytes.
     */
    public function fetchArt(string $baseUrl, #[\SensitiveParameter] string $token, string $remoteId, ArtworkKind $kind, ?ArtworkFetchDiagnostics $diagnostics = null, bool $original = false, ?ImageValidator $held = null): ?CoverImage;
}
