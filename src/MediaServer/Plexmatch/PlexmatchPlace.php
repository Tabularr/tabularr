<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

use App\Connections\Registry\Connection;

/** One series in one library of one Plex server, with the order it is shown in there. */
final readonly class PlexmatchPlace
{
    /**
     * @param string $order The id of the order, the series' own or its library's.
     * @param string $orderName What Plex calls it.
     * @param string $tmdb TMDB's order it is: `aired`, an episode group's id, or '' for another provider's.
     */
    public function __construct(
        public Connection $connection,
        public string $baseUrl,
        public PlexmatchReader $reader,
        public PlexmatchLibrary $library,
        public PlexmatchShow $show,
        public string $order,
        public string $orderName,
        public string $tmdb,
    ) {}
}
