<?php

declare(strict_types=1);

namespace App\Library\Watch;

use App\Core\Files\FolderListing;

/**
 * Counts the watch scope by walking it in this process.
 *
 * A walk here waits in the kernel on a share that stops answering, so the background runner
 * uses {@see ChildProcessWatchScopeCounter} wherever it can watch. This one serves a host
 * without `find`, where the watcher does not run.
 */
final class InProcessWatchScopeCounter implements WatchScopeCounter
{
    #[\Override]
    public function count(array $paths, int $cap): WatchScopeCount
    {
        $count = 0;
        $stack = [];
        foreach ($paths as $path) {
            if (is_dir($path)) {
                $stack[] = $path;
            }
        }

        while ($stack !== []) {
            $dir = array_pop($stack);
            $count++;
            if ($count >= $cap) {
                return new WatchScopeCount($count, false);
            }
            $entries = @FolderListing::scan($dir);
            if ($entries === false) {
                continue;
            }
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $full = $dir . '/' . $entry;
                if (is_dir($full) && !is_link($full)) {
                    $stack[] = $full;
                }
            }
        }

        return new WatchScopeCount($count, true);
    }
}
