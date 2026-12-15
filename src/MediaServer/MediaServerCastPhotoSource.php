<?php

declare(strict_types=1);

namespace App\MediaServer;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionPort;
use App\ImageCache\ArtworkFetchDiagnostics;
use App\ImageCache\CoverImage;
use App\ImageCache\ImageValidator;

/**
 * Fetches a person's photo from the URL a media server's sync stored in `people.photo_url`.
 *
 * {@see MediaServerCastPhotoSources} maps each type in {@see types()} to its implementation.
 * The implementation decides which URLs it trusts, because the URL came from the server.
 */
interface MediaServerCastPhotoSource extends ConnectionPort
{
    /**
     * The photo, or null when this source does not serve the URL or the fetch fails.
     *
     * @param list<Connection> $connections The usable connections of one type of {@see types()}
     *        that hold a title the person is credited on, in connection order. A relative URL is
     *        fetched from them, and an absolute one may need none.
     * @param ImageValidator|null $held What the caller holds, which the server may confirm with
     *        {@see CoverImage::unchanged()} instead of sending it again.
     * @param ArtworkFetchDiagnostics|null $diagnostics collects each request that got no answer, which
     *        tells a server that may hold the photo from one that has none
     */
    public function fetchPhoto(string $photoUrl, array $connections, ?ImageValidator $held = null, ?ArtworkFetchDiagnostics $diagnostics = null): ?CoverImage;
}
