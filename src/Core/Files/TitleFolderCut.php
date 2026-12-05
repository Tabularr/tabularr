<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Utils\MountMapResolver;

/**
 * Cuts the title in a title folder's name, for the Shorten the Title Folder option of Shorten
 * Long Paths for Windows. It is pure and never touches the disk.
 *
 * A title folder's name is its title followed by the year and the tags in brackets or braces,
 * as `A Journey Through Another World (2024) {tvdb-442839}`, and only the title is cut, after a
 * whole word with three dots, the way {@see WholeWordCut} cuts the title in a file name. The year
 * and every tag stay whole, because Sonarr, Radarr, and the media servers read the ID tag. A name
 * with nothing after its title is never cut, because its cut would end in a dot, and Windows keeps
 * no folder name that ends in a dot or a space.
 */
final class TitleFolderCut
{
    /** The year and the tags in brackets or braces at the end of a folder's name. */
    private const string TAIL = '/^(.*?)((?:\s*(?:\(\d{4}\)|\[[^\[\]]*\]|\{[^{}]*\}))+)\s*$/u';

    /**
     * The folder's title and what follows it, the year and the tags with the space before them,
     * or the whole name with nothing after it when no year or tag ends the name.
     *
     * @return array{string, string}
     */
    public static function split(string $folderName): array
    {
        if (preg_match(self::TAIL, $folderName, $match) !== 1 || trim($match[1]) === '') {
            return [$folderName, ''];
        }

        return [rtrim($match[1]), $match[2]];
    }

    /**
     * The folder's name with its title cut after the most whole words that make it at least
     * `$loss` UTF-16 units shorter, as Windows counts a path, while the title keeps at least
     * `$floor` characters, or null when no such cut exists or the name ends in its title.
     */
    public static function cut(string $folderName, int $loss, int $floor): ?string
    {
        [$title, $tail] = self::split($folderName);
        if ($tail === '' || $loss < 1) {
            return null;
        }
        [$ends] = WholeWordCut::wordEnds($title);
        $length = MountMapResolver::utf16Length($folderName);
        $fewest = WholeWordCut::fewestWords($title, $ends, $floor);
        for ($words = count($ends) - 1; $words >= $fewest && $words >= 1; $words--) {
            $candidate = WholeWordCut::keep($title, $ends, $words) . $tail;
            if ($length - MountMapResolver::utf16Length($candidate) >= $loss) {
                return $candidate;
            }
        }

        return null;
    }
}
