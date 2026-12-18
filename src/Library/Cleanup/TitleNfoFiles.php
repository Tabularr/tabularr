<?php

declare(strict_types=1);

namespace App\Library\Cleanup;

use App\Core\Files\FilesystemLink;
use App\Core\Files\FolderListing;
use App\Core\Files\NfoWriteGate;
use App\Core\Files\TrashDirectoryNames;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathNormalizer;
use App\Library\Extensions\FileTypeService;
use App\Library\Rename\SidecarFiles;

/**
 * The NFO files a deleted title leaves in its folders, which Delete Title takes to the trash with
 * the title's videos, disc images, and audio files, each with the file whose restore puts it back.
 *
 * A folder in which no such file stays, in it or in a folder below it, is the deleted title's
 * alone, so every NFO file in it goes: a series' `tvshow.nfo`, a season's `season.nfo`, a film's
 * `movie.nfo`, an album's `album.nfo`, and the NFO files of its episodes and films. A folder in
 * which such a file stays holds the files of another title, or a file the title kept, so only the
 * NFO files named for a file the run moved from it go, and every other NFO file in it stays with
 * the file that stays. A linked folder below counts as one in which a file stays, because it is
 * not looked into. A file that lay directly in a library's own folder, or in any folder that is
 * not one of the title's folders, takes only the NFO files named for it, because that folder is
 * never the deleted title's alone. An NFO file named for a file goes with that file, and any other
 * NFO file goes with the first file the run moved from its folder or from a folder below it, so
 * restoring that file, or the whole title, puts it back into a folder the restore made again.
 */
final class TitleNfoFiles
{
    /**
     * The NFO files to take to the trash, each as its path and the path of the file it goes with,
     * in the order of `$folders`, then of the other folders the files left, and then of each
     * folder's listing. `$movedFiles` are the paths of the files the run moved to the trash, which
     * have left their folders, in the order the run moved them, of which only the videos, disc
     * images, and audio files take NFO files, and `$folders` are the folders those files left with
     * each folder above them up to the title's folder. A folder that cannot be listed gives nothing,
     * so its NFO files stay.
     *
     * @param list<string> $movedFiles
     * @param list<string> $folders
     * @return list<array{string, string}>
     */
    public static function leftBy(array $movedFiles, array $folders): array
    {
        $media = [];
        foreach ($movedFiles as $path) {
            if (self::isMedia(PathNormalizer::baseName($path))) {
                $media[] = PathNormalizer::normalize($path);
            }
        }
        if ($media === []) {
            return [];
        }

        // A folder the files left that is not one of the title's folders, such as a library's own
        // folder, follows the title's folders and gives up only the NFO files named for a file.
        $titleFolders = [];
        foreach ($folders as $folder) {
            $titleFolders[PathNormalizer::onDiskKey(PathNormalizer::normalize($folder))] = true;
        }
        $visits = array_map(static fn(string $folder): array => [$folder, true], $folders);
        foreach ($media as $file) {
            $own = PathNormalizer::normalize(dirname($file));
            if (!isset($titleFolders[PathNormalizer::onDiskKey($own)])) {
                $visits[] = [$own, false];
            }
        }

        $taken = [];
        $seen = [];
        foreach ($visits as [$folder, $titleFolder]) {
            $folder = PathNormalizer::normalize($folder);
            $key = PathNormalizer::onDiskKey($folder);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $below = array_values(array_filter($media, static fn(string $file): bool => PathNormalizer::isAncestorOrEqualOnDisk($folder, dirname($file))));
            $names = $below === [] ? [] : self::fileNames($folder);
            if ($names === []) {
                continue;
            }
            $here = array_values(array_filter($below, static fn(string $file): bool => PathNormalizer::equalsOnDisk(dirname($file), $folder)));
            $owners = self::namedOwners($here, $names, SidecarFiles::ignoresCase($folder, $names));
            $whole = $titleFolder && !self::holdsMedia($folder);
            foreach ($names as $name) {
                if (!NfoWriteGate::names($name)) {
                    continue;
                }
                $owner = $owners[$name] ?? ($whole ? $below[0] : null);
                if ($owner !== null) {
                    $taken[] = [PathNormalizer::join($folder, $name), $owner];
                }
            }
        }

        return $taken;
    }

    /**
     * The file among `$mediaPaths` that an NFO file at `$nfoPath` goes to the trash with, when a run
     * takes the NFO file as a file of its own, as a library that lists NFO files hands it to Delete
     * Title: the video in its folder it is named for, read as {@see namedOwners()} reads one, or
     * else the first file at or below its folder, as {@see leftBy()} chooses for a folder's NFO
     * file. Null when no such file is among them, so the NFO file goes on its own.
     *
     * @param list<string> $mediaPaths the paths of the files the run moves, in its order
     */
    public static function ownerAmong(string $nfoPath, array $mediaPaths): ?string
    {
        $nfoPath = PathNormalizer::normalize($nfoPath);
        $folder = PathNormalizer::normalize(dirname($nfoPath));
        $below = [];
        foreach ($mediaPaths as $path) {
            if (self::isMedia(PathNormalizer::baseName($path)) && PathNormalizer::isAncestorOrEqualOnDisk($folder, dirname($path))) {
                $below[] = PathNormalizer::normalize($path);
            }
        }
        if ($below === []) {
            return null;
        }
        $here = array_values(array_filter($below, static fn(string $file): bool => PathNormalizer::equalsOnDisk(dirname($file), $folder)));

        $nfoName = PathNormalizer::baseName($nfoPath);

        return self::namedOwners($here, [$nfoName], SidecarFiles::ignoresCase($folder, [$nfoName]))[$nfoName] ?? $below[0];
    }

    /**
     * Whether the file is one that takes NFO files: a video, a disc image, or an audio file, by its
     * extension's category in {@see FileTypeService}. A disc image counts, because the media
     * managers, Jellyfin, and Emby hold one as an episode or a film, as {@see SidecarFiles} does.
     */
    public static function isMedia(string $name): bool
    {
        $dot = strrpos($name, '.');
        $category = $dot !== false && $dot > 0 ? FileTypeService::getCategory(substr($name, $dot + 1)) : '';

        return $category === FileTypeService::CATEGORY_VIDEO
            || $category === FileTypeService::CATEGORY_DISC
            || $category === FileTypeService::CATEGORY_AUDIO;
    }

    /**
     * The video each NFO file of the folder is named for, among the videos the run moved from it,
     * read as {@see SidecarFiles::sidecarNames()} reads a sidecar, with the moved videos listed
     * again so a longer name of one of them keeps its own NFO file, in the letter case the folder
     * compares in. No NFO file is named for a track of an album, so an audio file owns none here.
     *
     * @param list<string> $here
     * @param list<string> $names
     * @return array<string, string>
     */
    private static function namedOwners(array $here, array $names, bool $ignoreCase): array
    {
        $listing = [...$names, ...array_map(static fn(string $file): string => PathNormalizer::baseName($file), $here)];
        $owners = [];
        foreach ($here as $file) {
            foreach (SidecarFiles::sidecarNames(PathNormalizer::baseName($file), $listing, $ignoreCase) as $name) {
                if (NfoWriteGate::names($name)) {
                    $owners[$name] ??= $file;
                }
            }
        }

        return $owners;
    }

    /**
     * The names of the files in the folder, or none when it cannot be listed.
     *
     * @return list<string>
     */
    private static function fileNames(string $folder): array
    {
        $entries = @FolderListing::scan(WindowsLongPath::forPhp($folder));
        if ($entries === false) {
            return [];
        }
        $names = [];
        foreach ($entries as $entry) {
            if ($entry !== '.' && $entry !== '..' && is_file(WindowsLongPath::forPhp(PathNormalizer::join($folder, $entry)))) {
                $names[] = $entry;
            }
        }

        return $names;
    }

    /**
     * Whether a video, a disc image, or an audio file stays in the folder or in a folder below it.
     * The trash's own folder is not looked into, and a trashed copy is none because its name ends
     * in {@see TrashDirectoryNames::SUFFIX}. A linked folder is not looked into either, and it
     * counts as one that holds such a file, as a folder that cannot be listed does, so a guess
     * never takes an NFO file another title may need.
     */
    private static function holdsMedia(string $folder): bool
    {
        $entries = @FolderListing::scan(WindowsLongPath::forPhp($folder));
        if ($entries === false) {
            return true;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = PathNormalizer::join($folder, $entry);
            if (!is_dir(WindowsLongPath::forPhp($path))) {
                if (self::isMedia($entry)) {
                    return true;
                }
                continue;
            }
            if ($entry !== TrashDirectoryNames::DIRECTORY && (FilesystemLink::isLink($path) || self::holdsMedia($path))) {
                return true;
            }
        }

        return false;
    }
}
