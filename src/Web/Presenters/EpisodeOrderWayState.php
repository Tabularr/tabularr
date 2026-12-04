<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/** How a way out stands for one series. */
enum EpisodeOrderWayState: string
{
    /** The way that fits the series best, which its row marks. */
    case Best = 'best';

    /** A way that can be taken, after the best one. */
    case Open = 'open';

    /** A way that is not needed or not offered for the series, which a mark beside its name says. */
    case Out = 'out';
}
