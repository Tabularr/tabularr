<?php

declare(strict_types=1);

namespace App\Library\Libraries;

use App\Config\Model\TitleFolderException;
use App\Library\Paths\CompanionFolderNames;

/**
 * Suggests a title folder exception for a folder directly under a library path, from the
 * folders its indexed media sits in. See docs/LIBRARY_SCAN_CONTRACT.md "Title folder
 * exceptions".
 *
 * A folder whose media sits in it or in its season, extras and disc folders is one title, so
 * its titles are the folder itself. A folder that holds no media of its own and two or more
 * plain folders, each read the same way one level down, holds its titles below it. Anything
 * else, a mix of the two or a single plain folder, suggests nothing. A folder is suggested only
 * when the depth it reads at differs from the path's Title Folders setting.
 *
 * On a copy of a real library of 140,000 files, every folder of its 21 paths read at the
 * path's own setting and nothing was suggested. The unmanicured fixtures read one folder too
 * deep suggest This Folder for every title, and a discography folder of album folders
 * suggests Directly Under Folder.
 */
final class TitleFolderSuggestions
{
    /**
     * The suggested depth of each folder that reads differently, counted from the folder.
     *
     * @param list<string> $mediaDirectories each directory below the path that holds live
     *        media, relative to the path with forward slashes, where '' is the path itself
     * @param int $pathTitleDepth the path's own Title Folders setting
     * @return array<string, int> folder name => depth, in the order the folders first appear
     */
    public static function suggest(array $mediaDirectories, int $pathTitleDepth): array
    {
        /** @var array<string, list<list<string>>> $byFolder */
        $byFolder = [];
        foreach ($mediaDirectories as $directory) {
            if ($directory === '') {
                continue;
            }
            $components = explode('/', $directory);
            $folder = array_shift($components);
            $byFolder[$folder][] = $components;
        }

        $suggestions = [];
        foreach ($byFolder as $folder => $directories) {
            $depth = self::titleDepthOf($directories, TitleFolderException::MAX_TITLE_DEPTH);
            if ($depth !== null && $depth + 1 !== $pathTitleDepth) {
                $suggestions[(string) $folder] = $depth;
            }
        }

        return $suggestions;
    }

    /**
     * Where a folder's titles sit, counted from it, or null when its layout names no one depth.
     *
     * @param list<list<string>> $directories the folders below it that hold media, as components,
     *        where an empty list is the folder itself
     */
    private static function titleDepthOf(array $directories, int $limit): ?int
    {
        $holdsOwnMedia = false;
        $holdsCompanion = false;
        /** @var array<string, list<list<string>>> $plain */
        $plain = [];
        foreach ($directories as $components) {
            if ($components === []) {
                $holdsOwnMedia = true;
            } elseif (CompanionFolderNames::isCompanionFolder($components[0])) {
                $holdsCompanion = true;
            } else {
                $child = array_shift($components);
                $plain[$child][] = $components;
            }
        }

        if ($plain === []) {
            return 0;
        }
        if ($holdsOwnMedia || $holdsCompanion || count($plain) < 2 || $limit === 0) {
            return null;
        }

        $childDepth = null;
        foreach ($plain as $childDirectories) {
            $depth = self::titleDepthOf($childDirectories, $limit - 1);
            if ($depth === null || ($childDepth !== null && $depth !== $childDepth)) {
                return null;
            }
            $childDepth = $depth;
        }

        return $childDepth + 1;
    }
}
