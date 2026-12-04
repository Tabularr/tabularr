<?php

declare(strict_types=1);

namespace App\Library\Paths;

use App\Library\Scanner\FilmFileRoleParser;

/**
 * The folders that belong to the title around them rather than being titles of their own.
 *
 * A season folder, an extras folder and a disc folder each hold part of one title, so a title
 * folder whose files sit in them is still one title. The season names are the scanner's own,
 * from {@see TitlePathResolver::isSeasonFolder()}, and a film's `BDMV` and `VIDEO_TS` trees are
 * {@see FilmFileRoleParser::DISC_FOLDERS}. A name matches in any letter case.
 */
final class CompanionFolderNames
{
    /**
     * The extras folders Plex and Jellyfin read beside a title, and the `Sample`, `Subs` and
     * `Proof` folders a release carries, in lower case.
     */
    private const array EXTRAS_FOLDED = [
        'behind the scenes' => true,
        'clips' => true,
        'deleted scenes' => true,
        'extras' => true,
        'featurettes' => true,
        'interviews' => true,
        'other' => true,
        'proof' => true,
        'sample' => true,
        'samples' => true,
        'scenes' => true,
        'shorts' => true,
        'subs' => true,
        'subtitles' => true,
        'trailers' => true,
    ];

    /** A disc folder of a multi-disc album or film, such as `CD1`, `Disc 2` or `Part 3`. */
    private const string DISC_FOLDER_PATTERN = '/^(?:cd|disc|disk|part|pt)[ ._-]*\d+$/i';

    /** Whether the folder holds part of the title around it. */
    public static function isCompanionFolder(string $name): bool
    {
        return TitlePathResolver::isSeasonFolder($name) || self::isExtrasFolder($name) || self::isDiscFolder($name);
    }

    /** Whether the folder holds a title's extras or a release's companion files. */
    public static function isExtrasFolder(string $name): bool
    {
        return isset(self::EXTRAS_FOLDED[strtolower($name)]);
    }

    /** Whether the folder holds one disc or part of a title, or is a film's disc tree. */
    public static function isDiscFolder(string $name): bool
    {
        return preg_match(self::DISC_FOLDER_PATTERN, $name) === 1
            || in_array(strtolower($name), FilmFileRoleParser::DISC_FOLDERS, true);
    }
}
