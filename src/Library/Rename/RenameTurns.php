<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Core\Files\FolderCase;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\PathNormalizer;

/**
 * The order in which the files of one run are renamed, so each new name is free when its turn comes,
 * and the rings of files that trade names, which no order frees.
 *
 * A file whose new name another file of the run holds now goes after that file. Two names that differ
 * only in their extension count as one, because the subtitles and the other files beside a video go by
 * the name without its extension, so they would change hands although the two videos do not collide. A
 * file waits for the file that has exactly its new name before it waits for one with that name and
 * another extension, so a video and a subtitle of one name that a run both renames each have a ring of
 * their own.
 */
final readonly class RenameTurns
{
    /**
     * @param list<string> $order Every path, each file that gives a name up before the file that takes it.
     * @param list<non-empty-list<string>> $rings The paths of each ring, in which every file takes the name
     *     of the next one and the last file takes the name of the first.
     * @param array<string, string> $waitsFor The file that has the new name of each file now, by the path
     *     of the one that takes it.
     */
    private function __construct(
        public array $order,
        public array $rings,
        public array $waitsFor,
    ) {}

    /**
     * @param array<string, string> $moves The new path of each file, by its path now.
     * @param bool $withSidecars Whether the files beside a video follow it, so a name counts without its extension.
     */
    public static function of(array $moves, bool $withSidecars = true): self
    {
        $folders = self::foldersIgnoringCase($moves);
        $byName = [];
        $byStem = [];
        foreach (array_keys($moves) as $path) {
            $path = (string) $path;
            $byName[self::key($path, $folders)] = $path;
            $stem = self::key(self::withoutExtension($path), $folders);
            if (!isset($byStem[$stem]) || (SidecarFiles::isVideo(basename($path)) && !SidecarFiles::isVideo(basename($byStem[$stem])))) {
                $byStem[$stem] = $path;
            }
        }
        $waitsFor = [];
        foreach ($moves as $path => $newPath) {
            $holder = $byName[self::key($newPath, $folders)]
                ?? ($withSidecars ? $byStem[self::key(self::withoutExtension($newPath), $folders)] ?? null : null)
                ?? (string) $path;
            if ($holder !== (string) $path) {
                $waitsFor[(string) $path] = $holder;
            }
        }
        $order = [];
        $placed = [];
        $rings = [];
        foreach (array_keys($moves) as $path) {
            // Each file waits for one file at most, so its waits form a line that ends at a file with a
            // free name, at a file that has its turn already, or back at a file of the line.
            $line = [];
            $at = (string) $path;
            while ($at !== null && !isset($placed[$at]) && !isset($line[$at])) {
                $line[$at] = true;
                $at = $waitsFor[$at] ?? null;
            }
            $members = array_map(strval(...), array_keys($line));
            if ($at !== null && isset($line[$at])) {
                $ring = array_slice($members, (int) array_search($at, $members, true));
                if ($ring !== []) {
                    $rings[] = $ring;
                }
            }
            foreach (array_reverse($members) as $next) {
                $order[] = $next;
                $placed[$next] = true;
            }
        }

        return new self($order, $rings, $waitsFor);
    }

    /**
     * Each folder the files are in, by its key, with whether it ignores letter case, which the folder
     * itself answers.
     *
     * @param array<string, string> $moves
     * @return array<string, bool>
     */
    private static function foldersIgnoringCase(array $moves): array
    {
        $names = [];
        $spelled = [];
        foreach (array_keys($moves) as $path) {
            $folder = dirname(PathNormalizer::normalize((string) $path));
            $key = PathNormalizer::onDiskKey($folder);
            $spelled[$key] ??= $folder;
            $names[$key][] = basename((string) $path);
        }
        $ignoring = [];
        foreach ($names as $key => $inFolder) {
            $ignoring[$key] = FolderCase::ignoresCase($spelled[$key], $inFolder);
        }

        return $ignoring;
    }

    /**
     * What a path is compared by: its folder as the host compares it, and its name as the folder does.
     *
     * @param array<string, bool> $folders
     */
    private static function key(string $path, array $folders): string
    {
        $folder = PathNormalizer::onDiskKey(dirname(PathNormalizer::normalize($path)));

        return $folder . '/' . FolderCase::key(basename($path), $folders[$folder] ?? HostPlatform::current()->hasCaseInsensitiveNames());
    }

    private static function withoutExtension(string $path): string
    {
        return PathNormalizer::join(dirname(PathNormalizer::normalize($path)), SidecarFiles::stem(basename($path)));
    }
}
