<?php

declare(strict_types=1);

namespace App\Library\Watch;

/**
 * Counts the directories under the watched paths, each of which takes one inotify watch.
 *
 * It enters a path that is itself a linked folder, as `inotifywait` does, and no symlinked
 * directory below one, which `inotifywait -r` does not enter either. It stops once the count
 * reaches `$cap`, so a very large tree cannot make the walk unbounded.
 */
interface WatchScopeCounter
{
    /** @param list<string> $paths */
    public function count(array $paths, int $cap): WatchScopeCount;
}
