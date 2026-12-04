<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Cover;

/**
 * Which entity a cover id names.
 *
 * Sonarr and Radarr only ever have one entity, the title, so the scope is redundant there.
 * Lidarr has two: an album's art lives under `MediaCover/Albums/{albumId}/` while an
 * artist's lives under `MediaCover/{artistId}/`, and the two id spaces overlap. Passing the
 * wrong scope for Lidarr does not merely 404. It can resolve to another entity's image, so
 * callers must say which id they hold.
 */
enum ServarrCoverScope
{
    /** The id is the servarr title id (Sonarr series, Radarr movie, Lidarr album). */
    case Title;

    /** The id is a Lidarr artist id. */
    case Artist;
}
