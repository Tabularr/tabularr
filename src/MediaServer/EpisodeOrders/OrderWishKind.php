<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

/** How an order is asked for, which each series answers with one of its own orders when the run reads it. */
enum OrderWishKind: string
{
    /** One order by its id. */
    case Order = 'order';

    /** The library's order. */
    case Library = 'library';

    /** The TMDB order that fits the most files. */
    case Best = 'best';

    /** TheTVDB's order the series follows through its library today. */
    case Pin = 'pin';

    /** The order from before the app changed it. */
    case Undo = 'undo';

    /**
     * The order the media server shows the series in now, which the dialog of the files a server
     * shows wrong reads, because that dialog only shows them. Set Episode Order never opens on it,
     * because it only changes an order.
     */
    case Now = 'now';
}
