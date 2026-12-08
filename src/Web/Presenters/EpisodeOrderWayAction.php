<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/** The button of a panel under an Episode Matching card, which the card's view draws with its request. */
enum EpisodeOrderWayAction: string
{
    /** Set the card's order in Tabularr. */
    case UseOrder = 'use-order';

    /** Open Set Episode Order for the series on the panel's media server with the card's order chosen. */
    case SetInPlex = 'set-in-plex';

    /** Queue Write .plexmatch Files for the series. */
    case WritePlexmatch = 'write-plexmatch';

    /** Open the page on the order's provider where its episodes are corrected. */
    case CorrectOnSite = 'correct-on-site';

    /** Queue Rename Files to Episode Order for the series. */
    case Rename = 'rename';
}
