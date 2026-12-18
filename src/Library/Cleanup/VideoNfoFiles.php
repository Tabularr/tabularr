<?php

declare(strict_types=1);

namespace App\Library\Cleanup;

use App\Core\Files\FolderListing;
use App\Core\Files\NfoWriteGate;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathNormalizer;
use App\Library\Extensions\FileTypeService;
use App\Library\Rename\SidecarFiles;

/**
 * The NFO files that belong to a video, which go to the trash with it and come back with it.
 *
 * An NFO file named for the video, as `Sintel (2010).nfo` beside `Sintel (2010).mkv` or an
 * episode's own NFO file, belongs to that video alone. A `movie.nfo` describes the film its
 * folder holds, so it belongs to the folder's last video: it goes with the video only when no
 * other video stays in the folder, and an NFO file beside a video that stays never moves. A disc
 * image counts as a video here. A `tvshow.nfo` or a `season.nfo` describes a series or a season,
 * never one video.
 */
final class VideoNfoFiles
{
    /** The name of the NFO file Kodi, Jellyfin, and Emby read for the film its folder holds. */
    public const string MOVIE_NFO = 'movie.nfo';

    /**
     * The names among `$folderNames`, the files in the folder of the video `$videoName` without
     * the video, of the NFO files that belong to it, in folder order. `$ignoreCase` says that the
     * folder ignores letter case, as {@see SidecarFiles::ignoresCase()} reads it, so an NFO file
     * named for the video in other letters belongs to it.
     *
     * @param list<string> $folderNames
     * @return list<string>
     */
    public static function belongingTo(string $videoName, array $folderNames, bool $ignoreCase = false): array
    {
        if (!self::isFilm($videoName)) {
            return [];
        }
        $lastVideo = true;
        foreach ($folderNames as $name) {
            if ($name !== $videoName && self::isFilm($name)) {
                $lastVideo = false;
                break;
            }
        }
        $named = SidecarFiles::sidecarNames($videoName, $folderNames, $ignoreCase);

        return array_values(array_filter(
            $folderNames,
            static fn(string $name): bool => NfoWriteGate::names($name)
                && (in_array($name, $named, true) || ($lastVideo && strcasecmp($name, self::MOVIE_NFO) === 0)),
        ));
    }

    /**
     * The video among `$videoNames` that takes the NFO file `$nfoName` to the trash with it, when a
     * run moves those videos of the folder in that order and each takes what {@see belongingTo()}
     * gives it from what is left of `$folderNames`, the names of the files in the folder before the
     * run. A `movie.nfo` goes with the last video of the folder to leave, so with none while a video
     * of the folder stays. Null when no video of the run takes it. `$ignoreCase` is as
     * {@see belongingTo()} takes it.
     *
     * @param list<string> $videoNames
     * @param list<string> $folderNames
     */
    public static function ownerIn(string $nfoName, array $videoNames, array $folderNames, bool $ignoreCase = false): ?string
    {
        $left = $folderNames;
        foreach ($videoNames as $video) {
            if (!in_array($video, $left, true)) {
                continue;
            }
            $left = array_values(array_diff($left, [$video]));
            $taken = self::belongingTo($video, $left, $ignoreCase);
            if (in_array($nfoName, $taken, true)) {
                return $video;
            }
            $left = array_values(array_diff($left, $taken));
        }

        return null;
    }

    /**
     * Whether the file is a video or a disc image, which the media managers, Jellyfin, and Emby
     * hold as an episode or a film, so it owns NFO files and keeps a folder's `movie.nfo` while it
     * stays.
     */
    private static function isFilm(string $name): bool
    {
        $dot = strrpos($name, '.');
        $category = $dot !== false && $dot > 0 ? FileTypeService::getCategory(substr($name, $dot + 1)) : '';

        return $category === FileTypeService::CATEGORY_VIDEO || $category === FileTypeService::CATEGORY_DISC;
    }

    /**
     * The paths of the NFO files that belong to the video at `$videoPath`, read from its folder
     * after the video left it, so the video is not among the folder's videos.
     *
     * @return Result<list<string>>
     */
    public static function besideMovedVideo(string $videoPath): Result
    {
        return self::beside($videoPath);
    }

    /**
     * The paths of the NFO files that belong to the video at `$videoPath` while it is still in its
     * folder, which go to the trash with it, as {@see besideMovedVideo()} reads them once it left.
     *
     * @return Result<list<string>>
     */
    public static function besideVideo(string $videoPath): Result
    {
        return self::beside($videoPath, PathNormalizer::baseName($videoPath));
    }

    /**
     * The paths of the NFO files that belong to the video at `$videoPath`, its folder read without
     * the file named `$leaving`, the video itself while it has not left yet.
     *
     * @return Result<list<string>>
     */
    private static function beside(string $videoPath, ?string $leaving = null): Result
    {
        $folder = dirname(PathNormalizer::normalize($videoPath));
        $names = self::namesIn($folder);
        if ($names !== null && $leaving !== null) {
            $names = array_values(array_filter($names, static fn(string $name): bool => $name !== $leaving));
        }
        if ($names === null) {
            return Result::fileSystemFailure('The folder ' . LogText::path($folder) . ' could not be listed for the NFO files of ' . LogText::name(PathNormalizer::baseName($videoPath)) . '.', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray(
            array_map(static fn(string $name): string => PathNormalizer::join($folder, $name), self::belongingTo(PathNormalizer::baseName($videoPath), $names, SidecarFiles::ignoresCase($folder, $names))),
            '',
            LogLevel::Debug,
        );
    }

    /**
     * The names of the files in the folder, without its folders, or null when it cannot be listed.
     *
     * @return list<string>|null
     */
    public static function namesIn(string $folder): ?array
    {
        $entries = @FolderListing::scan(WindowsLongPath::forPhp($folder));
        if ($entries === false) {
            return null;
        }
        $names = [];
        foreach ($entries as $entry) {
            if ($entry !== '.' && $entry !== '..' && is_file(WindowsLongPath::forPhp(PathNormalizer::join($folder, $entry)))) {
                $names[] = $entry;
            }
        }

        return $names;
    }
}
