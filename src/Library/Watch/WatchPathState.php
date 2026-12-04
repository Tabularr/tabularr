<?php

declare(strict_types=1);

namespace App\Library\Watch;

/** What the watcher's last fill decided about one library path, as {@see WatchScopeRecord} stores it. */
enum WatchPathState: string
{
    /** The path fit under the kernel's watch limit and is watched. */
    case Watched = 'watched';

    /** Watching the path would pass the kernel's watch limit, so it is left out. */
    case LimitReached = 'limit';

    /** The last fill did not include the path, because its monitoring is off or it was not present. */
    case Off = 'off';
}
