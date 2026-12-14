<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Core\Utils\PathNormalizer;
use App\Library\Scanner\MediaPartParser;
use App\MediaManager\Models\MediaManagerFileRename;

/**
 * Keeps the part ending of a file through a rename by Sonarr's names. Sonarr gives the episode one
 * name and leaves out an ending such as ` - part1` or ` pt2`, which is how a file of one part of an
 * episode split in two is named, so Plex stacks the parts and Tabularr reads them as parts. Each
 * name Sonarr suggests for a part file gets the file's own ending back, and the app writes it,
 * because Sonarr renames only to its own suggestion. A part Sonarr does not manage, which its
 * rename preview leaves out, is named from the new name of the part beside it, with its own ending.
 *
 * A group of files a person chose for one episode as its parts, in Choose Episodes and Rename, gets
 * part endings in its order: the first keeps a part ending it has, such as ` pt1`, or takes ` - part1`,
 * and every file after the first is named from the first one's new name with the same ending and
 * its own index, whatever Sonarr suggests for it, see {@see MediaPartParser::endingOfPart()}.
 */
final class MediaManagerPartEndings
{
    /**
     * The plan with every part ending kept.
     *
     * @param array<string, MediaManagerFileRename> $plan By path.
     * @param list<string> $paths The files of the run.
     * @param list<list<string>> $groups The paths of each group of files a person chose as the parts of one episode, part 1 first.
     * @return array<string, MediaManagerFileRename>
     */
    public static function kept(array $plan, array $paths, array $groups = []): array
    {
        $assigned = [];
        foreach ($groups as $group) {
            $like = MediaPartParser::partEnding(self::stem((string) ($group[0] ?? '')));
            foreach (array_values($group) as $index => $path) {
                $assigned[$path] = MediaPartParser::endingOfPart($index + 1, $like);
            }
        }
        /** @var array<string, string> $stems The new name without its ending and extension, by the folder and stem without ending of the part it was planned for. */
        $stems = [];
        foreach ($plan as $path => $rename) {
            $path = (string) $path;
            $ending = $assigned[$path] ?? MediaPartParser::partEnding(self::stem($path));
            if ($rename->skipReason !== null || $ending === '') {
                continue;
            }
            $base = self::withoutEnding(self::stem($rename->newPath));
            $stems[self::key($path)] = self::folder($rename->newPath) . '/' . $base;
            $newPath = self::folder($rename->newPath) . '/' . $base . $ending . self::extension($rename->newPath);
            if ($newPath === $rename->oldPath) {
                unset($plan[$path]);
                continue;
            }
            $plan[$path] = MediaManagerFileRename::byApp($rename->fileId, $rename->oldPath, $newPath);
        }
        foreach ($groups as $group) {
            $group = array_values($group);
            $first = $group[0] ?? null;
            // Part 1 whose name Sonarr keeps still gets its ending, which the app writes.
            if ($first !== null && !isset($plan[$first])) {
                $plan[$first] = MediaManagerFileRename::byApp(0, $first, self::folder($first) . '/' . self::withoutEnding(self::stem($first)) . $assigned[$first] . self::extension($first));
            }
            $newFirst = $first === null ? null : $plan[$first] ?? null;
            foreach (array_slice($group, 1) as $index => $path) {
                $base = $newFirst === null ? self::folder($first ?? $path) . '/' . self::withoutEnding(self::stem($first ?? $path)) : self::folder($newFirst->newPath) . '/' . self::withoutEnding(self::stem($newFirst->newPath));
                $newPath = $base . MediaPartParser::endingOfPart($index + 2, MediaPartParser::partEnding(self::stem($newFirst->newPath ?? $first ?? $path))) . self::extension($path);
                if ($newPath === $path) {
                    unset($plan[$path]);
                    continue;
                }
                $plan[$path] = MediaManagerFileRename::byApp($plan[$path]->fileId ?? 0, $path, $newPath);
            }
        }
        foreach ($paths as $path) {
            $ending = MediaPartParser::partEnding(self::stem($path));
            if (isset($plan[$path]) || isset($assigned[$path]) || $ending === '') {
                continue;
            }
            $base = $stems[self::key($path)] ?? null;
            $newPath = $base === null ? null : $base . $ending . self::extension($path);
            if ($newPath !== null && $newPath !== $path) {
                $plan[$path] = MediaManagerFileRename::byApp(0, $path, $newPath);
            }
        }

        return $plan;
    }

    /** The folder of a path and its name without its part ending, which the parts of one episode share. */
    private static function key(string $path): string
    {
        return PathNormalizer::onDiskKey(self::folder($path) . '/' . self::withoutEnding(self::stem($path)));
    }

    private static function withoutEnding(string $stem): string
    {
        return MediaPartParser::withoutPartEnding($stem);
    }

    private static function stem(string $path): string
    {
        return pathinfo($path, PATHINFO_FILENAME);
    }

    private static function extension(string $path): string
    {
        $extension = pathinfo($path, PATHINFO_EXTENSION);

        return $extension === '' ? '' : '.' . $extension;
    }

    private static function folder(string $path): string
    {
        return dirname($path);
    }
}
