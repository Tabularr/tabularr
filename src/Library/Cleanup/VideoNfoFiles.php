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
     * the video, of the NFO files that belong to it, in folder order.
     *
     * @param list<string> $folderNames
     * @return list<string>
     */
    public static function belongingTo(string $videoName, array $folderNames): array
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
        $named = SidecarFiles::sidecarNames($videoName, $folderNames);

        return array_values(array_filter(
            $folderNames,
            static fn(string $name): bool => NfoWriteGate::names($name)
                && (in_array($name, $named, true) || ($lastVideo && strcasecmp($name, self::MOVIE_NFO) === 0)),
        ));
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
        $folder = dirname(PathNormalizer::normalize($videoPath));
        $entries = @FolderListing::scan(WindowsLongPath::forPhp($folder));
        if ($entries === false) {
            return Result::fileSystemFailure('The folder ' . LogText::path($folder) . ' could not be listed for the NFO files of ' . LogText::name(PathNormalizer::baseName($videoPath)) . '.', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $names = [];
        foreach ($entries as $entry) {
            if ($entry !== '.' && $entry !== '..' && is_file(WindowsLongPath::forPhp(PathNormalizer::join($folder, $entry)))) {
                $names[] = $entry;
            }
        }

        return Result::successWithArray(
            array_map(static fn(string $name): string => PathNormalizer::join($folder, $name), self::belongingTo(PathNormalizer::baseName($videoPath), $names)),
            '',
            LogLevel::Debug,
        );
    }
}
