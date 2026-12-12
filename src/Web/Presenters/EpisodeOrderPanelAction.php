<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/** The button of a panel under an Episode Matching card, which the card's view draws with its request. */
enum EpisodeOrderPanelAction: string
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

    /** Fetch and count every other order of TMDB and TVDB for the series, as the card's Fetch Other Orders does. */
    case FetchOrders = 'fetch-orders';

    /**
     * Open the series in Sonarr, where Manage Episodes moves a file to the episode it holds. Rename in
     * Sonarr stands beside the card's warning of the files named for other episodes, above the table.
     */
    case OpenInManager = 'open-in-manager';

    /** Ask the panel's Plex server to refresh the series, as Set Episode Order's Refresh in Plex does. */
    case RefreshInPlex = 'refresh-in-plex';
}
