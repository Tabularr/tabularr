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
            $owner = $this->libraries->findLibraryOrWorkFolderPathForPath($path);
            if ($owner === null) {
                continue;
            }
            $root = PathNormalizer::normalize($owner->path);
            if (!array_key_exists($root, $judged)) {
                $judged[$root] = $this->isAway($root);
                if ($judged[$root]) {
                    $away[] = $root;
                }
            }
        }

        return $away;
    }

    /**
     * Whether a library folder is missing, or lists nothing while files are indexed under it.
     * A failed read of the index keeps the folder away, which keeps its files unjudged.
     */
    private function isAway(string $root): bool
    {
        $php = WindowsLongPath::forPhp($root);
        if (!is_dir($php)) {
            return true;
        }
        if (!self::isEmptyFolder($php)) {
            return false;
        }
        $indexed = $this->files->hasLiveFilesUnderPath($root);

        return $indexed->isFailure() || $indexed->getValue() === true;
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
