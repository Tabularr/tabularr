<?php

declare(strict_types=1);

namespace App\Library\Watch;

use App\Config\Model\TitleFolderException;
use App\Config\Model\TitleFolderLayout;
use App\Core\Utils\PathNormalizer;

/**
 * Maps a raw filesystem-event path to the title folder scanned in response, which is the unit
 * of a targeted watch-triggered scan. It performs no I/O and has no dependency, so it is
 * unit-testable in full.
 *
 * A title folder sits where the watched path's {@see TitleFolderLayout} puts it, which is the
 * answer the scanner uses. Scanning it re-ingests the whole title, every season of a series
 * included, rather than the entire library.
 */
final class WatchEventMapper
{
    /**
     * Resolves the scan target for an event path, or null when the path is not inside a
     * watched library path.
     *
     * A loose film sits at title depth itself, so its title path is the file, and the scan
     * takes that one file. The folder holding it is the library root for a film saved straight
     * into a movie library, and scanning it walks the whole library for one file.
     *
     * @param string $eventPath Absolute path reported by inotifywait (`%w%f`).
     * @param list<array{path: string, title_depth: int, title_folder_exceptions?: list<TitleFolderException>}> $targets
     *        Watched paths.
     */
    public static function mapToScanFolder(string $eventPath, array $targets): ?string
    {
        $event = PathNormalizer::normalize($eventPath);
        if ($event === '') {
            return null;
        }

        // A longest-prefix match to the owning watched path, mirroring LibraryPathMatcher.
        $bestRoot = null;
        $bestTarget = null;
        $bestLength = -1;
        foreach ($targets as $target) {
            $root = PathNormalizer::normalize($target['path']);
            if ($root === '') {
                continue;
            }
            if (!PathNormalizer::isDescendantOrSelf($event, $root)) {
                continue;
            }
            $length = strlen($root);
            if ($length <= $bestLength) {
                continue;
            }
            $bestRoot = $root;
            $bestTarget = $target;
            $bestLength = $length;
        }

        if ($bestRoot === null || $bestTarget === null) {
            return null;
        }

        // The components of the event path below the watched root. The event path carries the
        // changed file or directory as its final component, so keeping as many components as
        // the layout says form a title path yields the title folder. When the event sits at or above the
        // title level, with fewer components than the depth, as a newly created grouping
        // folder does, array_slice returns the deepest available prefix, and an event on the
        // root falls back to the root. Either way the scan takes the smallest safe enclosing
        // folder.
        $relative = ltrim(substr($event, strlen($bestRoot)), '/');
        if ($relative === '') {
            return $bestRoot;
        }

        $components = explode('/', $relative);
        $layout = new TitleFolderLayout($bestTarget['title_depth'], $bestTarget['title_folder_exceptions'] ?? []);
        $components = array_slice($components, 0, $layout->titleComponentCount($components));
        if ($components === []) {
            return $bestRoot;
        }

        return $bestRoot . '/' . implode('/', $components);
    }
}
