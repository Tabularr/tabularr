<?php

declare(strict_types=1);

namespace App\Nfo\Scan;

use App\Config\Model\MediaKind;
use App\Nfo\Reading\NfoRoot;

/** What an NFO file is about, told by its name and its place. Stored as `nfo_files.role_kind`. */
enum NfoRole: string
{
    case Movie = 'movie';
    case Series = 'series';
    case Season = 'season';
    case Episode = 'episode';
    case Album = 'album';
    case Artist = 'artist';

    /** The root the file has to have. */
    public function root(): NfoRoot
    {
        return match ($this) {
            self::Movie => NfoRoot::Movie,
            self::Series => NfoRoot::Show,
            self::Season => NfoRoot::Season,
            self::Episode => NfoRoot::Episode,
            self::Album => NfoRoot::Album,
            self::Artist => NfoRoot::Artist,
        };
    }

    /**
     * The role a file's own name gives it in a library of the kind, whichever video lies beside
     * it, or null for a name that needs a video. `movie.nfo`, `tvshow.nfo`, and `album.nfo` speak for
     * the title folder they lie in, and `season.nfo` for any folder of its series. `artist.nfo` lies in
     * a folder of album folders, or in an album folder itself, and speaks for no title.
     */
    public static function ofName(string $path, string $titlePath, MediaKind $kind): ?self
    {
        $inTitleFolder = dirname($path) === $titlePath;

        return match (basename($path)) {
            'movie.nfo' => $kind === MediaKind::Movie && $inTitleFolder ? self::Movie : null,
            'tvshow.nfo' => $kind === MediaKind::Series && $inTitleFolder ? self::Series : null,
            'season.nfo' => $kind === MediaKind::Series ? self::Season : null,
            'album.nfo' => $kind === MediaKind::Music && $inTitleFolder ? self::Album : null,
            // A name above the title folders is its own title path.
            'artist.nfo' => $kind === MediaKind::Music && ($inTitleFolder || $path === $titlePath) ? self::Artist : null,
            default => null,
        };
    }

    /**
     * The role of a file named after the video beside it. A movie's video lies in its title folder
     * or is the title itself, and a video further down is an extra, whose file says nothing of the
     * movie.
     */
    public static function besideVideo(string $path, string $titlePath, string $videoPath, MediaKind $kind): ?self
    {
        if ($kind === MediaKind::Series) {
            return self::Episode;
        }

        return $kind === MediaKind::Movie && (dirname($path) === $titlePath || $videoPath === $titlePath) ? self::Movie : null;
    }

    /** Whether the name is one that speaks for a folder and not for a video. */
    public static function isFolderName(string $path): bool
    {
        return in_array(basename($path), ['movie.nfo', 'tvshow.nfo', 'season.nfo', 'album.nfo', 'artist.nfo'], true);
    }

    /**
     * The NFO files that may speak for a file scanned on its own, or for its title, season, or artist.
     *
     * @return list<string>
     */
    public static function pathsBeside(string $file, string $titlePath, ?MediaKind $kind): array
    {
        $paths = [self::pathNamedAfter($file)];
        // A loose movie is its own title, and has no folder of its own.
        if ($titlePath !== '' && $titlePath !== $file) {
            $paths = [...$paths, ...match ($kind) {
                MediaKind::Movie => [$titlePath . '/movie.nfo'],
                MediaKind::Series => [$titlePath . '/tvshow.nfo', dirname($file) . '/season.nfo'],
                MediaKind::Music => [$titlePath . '/album.nfo', $titlePath . '/artist.nfo', self::artistPathAbove($titlePath)],
                null => [],
            }];
        }

        return array_values(array_unique($paths));
    }

    /** The `artist.nfo` of the folder an album folder lies in. */
    public static function artistPathAbove(string $titlePath): string
    {
        return dirname($titlePath) . '/artist.nfo';
    }

    /** The NFO file named after a file. An NFO file's own path is itself. */
    public static function pathNamedAfter(string $file): string
    {
        return preg_replace('~\.[^./]+$~D', '', $file) . '.nfo';
    }
}
