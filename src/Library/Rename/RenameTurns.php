<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Core\Utils\PathNormalizer;

/**
 * The order in which the files of one run are renamed, so each new name is free when its turn comes,
 * and the rings of files that trade names, which no order frees.
 *
 * A file whose new name another file of the run holds now goes after that file. Two names that differ
 * only in their extension count as one, because the subtitles and the other files beside a video go by
 * the name without its extension, so they would change hands although the two videos do not collide.
 */
final readonly class RenameTurns
{
    /**
     * @param list<string> $order Every path, each file that gives a name up before the file that takes it.
     * @param list<non-empty-list<string>> $rings The paths of each ring, in which every file takes the name
     *     of the next one and the last file takes the name of the first.
     */
    private function __construct(
        public array $order,
        public array $rings,
    ) {}

    /** @param array<string, string> $moves The new path of each file, by its path now. */
    public static function of(array $moves): self
    {
        $byKey = [];
        foreach (array_keys($moves) as $path) {
            $byKey[self::key((string) $path)] = (string) $path;
        }
        $waitsFor = [];
        foreach ($moves as $path => $newPath) {
            $holder = $byKey[self::key($newPath)] ?? (string) $path;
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

        return new self($order, $rings);
    }

    /** What a name is compared by: its folder and its name without the extension, as the disk compares names. */
    private static function key(string $path): string
    {
        return PathNormalizer::onDiskKey(PathNormalizer::join(dirname(PathNormalizer::normalize($path)), SidecarFiles::stem(basename($path))));
    }
}
