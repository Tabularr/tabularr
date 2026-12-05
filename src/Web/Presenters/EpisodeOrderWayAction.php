<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/** A button of a way out, which the Episodes partial draws with its request. */
enum EpisodeOrderWayAction: string
{
    /** Use the best TMDB order in Tabularr. */
    case UseOrder = 'use-order';

    /** Open Set Episode Order in Plex for the series. */
    case SetInPlex = 'set-in-plex';

    /** Queue Write .plexmatch Files for the series. */
    case WritePlexmatch = 'write-plexmatch';

    /** Open the Episode Groups section of the series' edit page on TMDB. */
    case EpisodeGroups = 'episode-groups';

    /** Queue Rename Files to Episode Order for the series. */
    case Rename = 'rename';
}
