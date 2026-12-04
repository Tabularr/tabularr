<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Library\Models\ArtworkFlags;
use App\Library\Models\ArtworkKind;

/**
 * The single authority for the app's own cover-proxy URL shape, which is the route
 * {@see \App\Web\WebKernel} registers as `/MediaCover/{id}/{file}` and
 * {@see \App\Web\Controllers\MediaCoverController} serves.
 *
 * The file segment of a link this class builds is `{kind}.jpg`, such as `poster.jpg`. The
 * controller hands it to the connection type's
 * {@see \App\MediaManager\MediaManagerArtworkSource}, which owns the upstream name.
 *
 * It lives here because the shape had two homes, {@see MediaRowEnricher::buildCoverUrl()}
 * and a private copy in the library-statistics repository, which built the identical string
 * with the identical guards. Both route through here, so the route and the links to it
 * cannot drift apart.
 */
final class CoverProxyUrlBuilder
{
    /**
     * Builds a proxy cover URL from a media manager title id and a connection.
     *
     * Both values have to be valid, because without a connection_id the proxy cannot route
     * to the right media manager and serves the wrong image. When either is missing it
     * returns an empty string, so no cover is shown rather than a wrong one.
     */
    public function build(
        ?int $titleRemoteId,
        ?int $connectionId,
        ArtworkKind $kind,
        ?int $artworkFlags = null,
    ): string {
        if ($titleRemoteId === null || $titleRemoteId <= 0) {
            return '';
        }
        if ($connectionId === null || $connectionId <= 0) {
            return '';
        }
        // servarrHas, not has: this URL always routes to a media manager, whose image list
        // cannot prove a poster absent (ArtworkFlags::SERVARR_UNPROVABLE_ABSENCE).
        if ($kind->bit() !== null && ArtworkFlags::servarrHas($artworkFlags, $kind->bit()) === false) {
            return '';
        }

        return '/MediaCover/' . $titleRemoteId . '/' . $kind->value . '.jpg?connection_id=' . $connectionId;
    }
}
