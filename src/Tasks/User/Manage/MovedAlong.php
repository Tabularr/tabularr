<?php

declare(strict_types=1);

namespace App\Tasks\User\Manage;

use App\Core\Files\FolderListing;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathNormalizer;
use App\Library\Rename\SidecarMove;

/**
 * The files a move takes along with the file it is about, which its claim holds too, so no other
 * run changes one of them while it moves. A folder counts by every file below it.
 *
 * See docs/TASK_ENGINE.md "Files that move along".
 */
final class MovedAlong
{
    /** How deep a folder is read, which keeps a folder that links to its own parent from being read for ever. */
    private const int FOLDER_LEVELS = 8;

    /**
     * The files each sidecar move takes from where they are now.
     *
     * @param list<SidecarMove> $moves
     * @return list<string>
     */
    public static function ofSidecars(array $moves): array
    {
        $files = [];
        foreach ($moves as $move) {
            foreach ($move->isFolder ? self::filesBelow($move->oldPath) : [$move->oldPath] as $file) {
                $files[] = $file;
            }
        }

        return $files;
    }

    /**
     * Every file below `$folder`, read through the links in it.
     *
     * @return list<string>
     */
    public static function filesBelow(string $folder, int $levels = self::FOLDER_LEVELS): array
    {
        $files = [];
        foreach (@FolderListing::scan(WindowsLongPath::forPhp($folder)) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = PathNormalizer::join($folder, $entry);
            if (is_file(WindowsLongPath::forPhp($path))) {
                $files[] = $path;
            } elseif ($levels > 0 && is_dir(WindowsLongPath::forPhp($path))) {
                $files = [...$files, ...self::filesBelow($path, $levels - 1)];
            }
        }

        return $files;
    }
}
