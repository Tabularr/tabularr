<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Core\Utils\PathNormalizer;
use App\Core\Utils\UnicodeLower;

/**
 * Reads a file's role in its film's folder from the path below the title path.
 *
 * It reads the path alone, so the scan, the live registrar and every consumer get one answer
 * for one path. The rules are Plex's naming conventions plus Jellyfin's `Extras` folder, and
 * docs/MEDIA_IDENTITY.md "Film extras" says why. A companion gets the role its position gives
 * it, so a subtitle inside `Trailers/` reads as a trailer.
 */
final class FilmFileRoleParser
{
    /** The folders whose files are a disc's own tree, lowercased, which Parse State's SQL also reads. */
    public const array DISC_FOLDERS = ['bdmv', 'video_ts'];

    /** Plex's extras folders and Jellyfin's `Extras`, lowercased, with the type each holds. */
    private const array EXTRA_FOLDERS = [
        'behind the scenes' => FilmFileRole::BehindTheScenes,
        'deleted scenes' => FilmFileRole::DeletedScene,
        'featurettes' => FilmFileRole::Featurette,
        'interviews' => FilmFileRole::Interview,
        'scenes' => FilmFileRole::Scene,
        'shorts' => FilmFileRole::Short,
        'trailers' => FilmFileRole::Trailer,
        'other' => FilmFileRole::OtherExtra,
        'extras' => FilmFileRole::OtherExtra,
    ];

    /** Plex's extras suffixes, each after a hyphen at the end of the stem, lowercased. */
    private const array EXTRA_SUFFIXES = [
        'trailer' => FilmFileRole::Trailer,
        'featurette' => FilmFileRole::Featurette,
        'behindthescenes' => FilmFileRole::BehindTheScenes,
        'deleted' => FilmFileRole::DeletedScene,
        'interview' => FilmFileRole::Interview,
        'scene' => FilmFileRole::Scene,
        'short' => FilmFileRole::Short,
        'other' => FilmFileRole::OtherExtra,
    ];

    /**
     * The role of $filePath in the title at $titlePath.
     *
     * A disc folder anywhere below the title path wins, then the file's parent folder, then
     * the suffix on its stem. A loose film, whose title path is the file itself, and a path
     * outside its title have no folder below the title, so only the suffix is read.
     */
    public function parse(string $filePath, string $titlePath): FilmFileRole
    {
        $components = self::belowTitle($filePath, $titlePath);
        $basename = array_pop($components);
        $folders = $components;

        foreach ($folders as $folder) {
            if (in_array(strtolower($folder), self::DISC_FOLDERS, true)) {
                return FilmFileRole::DiscMember;
            }
        }

        $parent = $folders === [] ? null : strtolower($folders[count($folders) - 1]);
        if ($parent !== null && isset(self::EXTRA_FOLDERS[$parent])) {
            return self::EXTRA_FOLDERS[$parent];
        }

        $stem = strtolower(pathinfo($basename, PATHINFO_FILENAME));
        $hyphen = strrpos($stem, '-');
        if ($hyphen !== false) {
            return self::EXTRA_SUFFIXES[substr($stem, $hyphen + 1)] ?? FilmFileRole::Feature;
        }

        return FilmFileRole::Feature;
    }

    /**
     * The key an extra's item is found by: the path below the title path, lowercased, without
     * its extension.
     *
     * A companion's key begins with its extra's key and a dot, so
     * `trailers/theatrical trailer.en` names the item of `trailers/theatrical trailer`. A loose
     * film and a path outside its title give the stem of the basename.
     */
    public function extraKey(string $filePath, string $titlePath): string
    {
        $components = self::belowTitle($filePath, $titlePath);
        $basename = array_pop($components);
        $components[] = pathinfo($basename, PATHINFO_FILENAME);

        return UnicodeLower::lower(implode('/', $components));
    }

    /**
     * The path's components below the title path, the basename last and never absent.
     *
     * @return non-empty-list<string>
     */
    private static function belowTitle(string $filePath, string $titlePath): array
    {
        $filePath = PathNormalizer::normalize($filePath);
        $titlePath = PathNormalizer::normalize($titlePath);
        if ($titlePath !== '' && str_starts_with($filePath, $titlePath . '/')) {
            return explode('/', substr($filePath, strlen($titlePath) + 1));
        }

        return [basename($filePath)];
    }
}
