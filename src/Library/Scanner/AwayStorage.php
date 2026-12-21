<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Config\Registry\LibraryRegistry;
use App\Core\Files\AwayShares;
use App\Core\Files\ConfiguredMounts;
use App\Core\Files\FolderListing;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathNormalizer;
use App\Library\Files\MediaFileScopeRepository;

/**
 * The folders where storage belongs and is not there now, judged as a library scan judges
 * them, so a request reads a file under one as not answering rather than as gone.
 *
 * Two sources answer. {@see ShareMountPoints} names a share that is away inside a library. A
 * library or work folder that is missing, or that lists nothing while files are indexed under
 * it, is away too, because the scan's pre-flight refuses both. That covers a share mounted by
 * hand on the library path itself, which no record holds, and a disk that took its drive letter
 * or its folder with it when it was removed.
 *
 * A missing work folder is gone rather than away when no file is indexed under it and the
 * nearest folder above it that is there opens and lists something, because then a person or an
 * undo took the folder away from a disk that answers, and nothing under it is lost by reading it as
 * gone. A move into it then makes its folders, as a move outside every work folder does. A missing
 * work folder that files are indexed under stays away, because the disk it was on may have been
 * removed with it. So does one whose nearest folder that is there lists nothing, because that is
 * what a share leaves when it is not mounted, its mount point as an empty folder on the computer's
 * own disk, and a mount that no scan saw and no mount configuration names is known by nothing
 * else, so a move into it would make its folders and copy its files on the computer's own disk.
 */
final class AwayStorage implements AwayShares
{
    public function __construct(
        private readonly ShareMountPoints $shares,
        private readonly LibraryRegistry $libraries,
        private readonly MediaFileScopeRepository $files,
    ) {}

    /**
     * The folders where storage is away that are one of `$paths` or hold one. Each library
     * folder is asked only about a path no share point covers, and once per call.
     */
    #[\Override]
    public function holding(array $paths): array
    {
        $away = $this->shares->holding($paths);
        $judged = [];
        foreach ($paths as $path) {
            if (ConfiguredMounts::deepestCovering($away, $path) !== null) {
                continue;
            }
            $owner = $this->libraries->findLibraryForPath($path);
            if ($owner === null) {
                continue;
            }
            $root = PathNormalizer::normalize($owner[1]->path);
            if (!array_key_exists($root, $judged)) {
                $judged[$root] = $this->isAway($root, $owner[0]->isWorkFolder());
                if ($judged[$root]) {
                    $away[] = $root;
                }
            }
        }

        return $away;
    }

    /**
     * Whether a library or work folder is missing, or lists nothing while files are indexed under
     * it, except a missing work folder that {@see isGoneWorkFolder()} reads as gone. A failed read
     * of the index keeps the folder away, which keeps its files unjudged.
     */
    private function isAway(string $root, bool $isWorkFolder): bool
    {
        $php = WindowsLongPath::forPhp($root);
        if (!is_dir($php)) {
            return !$isWorkFolder || !$this->isGoneWorkFolder($root);
        }
        if (!self::isEmptyFolder($php)) {
            return false;
        }

        return $this->holdsIndexedFiles($root);
    }

    /**
     * Whether a missing work folder has no file indexed under it and the nearest folder above it that is
     * there opens and lists something, as against the empty mount point a share that is not mounted leaves.
     */
    private function isGoneWorkFolder(string $root): bool
    {
        if ($this->holdsIndexedFiles($root)) {
            return false;
        }
        $folder = $root;
        while (($parent = PathNormalizer::normalize(dirname($folder))) !== '' && $parent !== $folder) {
            $folder = $parent;
            $php = WindowsLongPath::forPhp($folder);
            if (is_dir($php)) {
                return self::opens($php) && !self::isEmptyFolder($php);
            }
        }

        return false;
    }

    /** Whether files are indexed under the folder, which a failed read of the index answers yes to. */
    private function holdsIndexedFiles(string $root): bool
    {
        $indexed = $this->files->hasLiveFilesUnderPath($root);

        return $indexed->isFailure() || $indexed->getValue() === true;
    }

    private static function opens(string $folder): bool
    {
        $handle = @opendir($folder);
        if ($handle === false) {
            return false;
        }
        closedir($handle);

        return true;
    }

    /** Whether a folder opens and lists nothing. One that will not open is not empty. */
    private static function isEmptyFolder(string $folder): bool
    {
        $handle = @opendir($folder);
        if ($handle === false) {
            return false;
        }
        try {
            while (($entry = FolderListing::read($handle)) !== false) {
                if ($entry !== '.' && $entry !== '..') {
                    return false;
                }
            }
        } finally {
            closedir($handle);
        }

        return true;
    }
}
