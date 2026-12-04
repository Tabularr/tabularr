<?php

declare(strict_types=1);

namespace App\MediaServer\Sync;

/**
 * What {@see MediaServerSatelliteWriter::writeTitle()} did with one title.
 *
 * `Filled` is a title the pass may fill: one in its update scope, or a new row. Its caller
 * goes on to the title's people, tags and full metadata. `Held` is a stored row outside a plain
 * pass's scope, left as it is for Scan & Update. `Refused` wrote nothing, because the title
 * lies outside the served paths or the write failed.
 */
enum MediaServerTitleWrite
{
    case Filled;
    case Held;
    case Refused;

    /** Whether the title has a row the pass accepted, held or filled. */
    public function accepted(): bool
    {
        return $this !== self::Refused;
    }
}
