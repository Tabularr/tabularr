<?php

declare(strict_types=1);

namespace App\Library\Watch;

/**
 * Fills the kernel's inotify watch limit path by path, in the order the libraries list them.
 *
 * Each watched folder takes one watch, and one `inotifywait` that meets the limit stops
 * watching every path, so the watcher hands it only the paths that fit. A path that does not
 * fit is skipped and a later, smaller one may still fit. A count that stopped early is a lower
 * bound, so it is left out only when that bound already passes what is left, and the kernel's
 * refusal at run time catches the rest through `$evicted`.
 */
final class WatchLimitFill
{
    /**
     * @param list<array{path: string, count: WatchScopeCount}> $paths In fill order.
     * @param array<string, true> $evicted Paths the kernel refused at run time, left out whatever they count.
     * @return array{fit: list<string>, unfit: list<string>, used: int}
     */
    public static function fill(array $paths, int $limit, array $evicted = []): array
    {
        $fit = [];
        $unfit = [];
        $used = 0;
        foreach ($paths as $entry) {
            $directories = $entry['count']->directories;
            if (isset($evicted[$entry['path']]) || $used + $directories > $limit) {
                $unfit[] = $entry['path'];
                continue;
            }
            $fit[] = $entry['path'];
            $used += $directories;
        }

        return ['fit' => $fit, 'unfit' => $unfit, 'used' => $used];
    }
}
