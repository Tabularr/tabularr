<?php

declare(strict_types=1);

namespace App\Connections\Jellyfin\Services;

/**
 * What a full walk of one Jellyfin or Emby library on a pass that does not sweep proved about the
 * library's incremental baseline, which decides whether the walk may record its count.
 */
enum JellyfinFamilyFullWalkProof
{
    /** The walk saw every item the server counts, no page failed, and no stale row is left. */
    case Count;

    /** The walk saw every item the server counts, and rows of items the server no longer lists remain. */
    case CountButStaleRows;

    /** The walk proved nothing about the count. */
    case Nothing;
}
