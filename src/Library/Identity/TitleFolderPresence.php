<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Core\Files\FolderListing;
use App\Core\Process\WindowsLongPath;

/**
 * Whether a title folder is gone from disk while the folder that held it still answers.
 *
 * A missing folder alone cannot tell a deleted title from an unmounted share, because both
 * read as absent. A share that dropped also lists its folders as empty, so the parent must
 * open and list an entry before a missing title folder counts as gone.
 */
final class TitleFolderPresence
{
    /**
     * Whether `$titlePath` is absent while its parent folder opens and holds an entry. With
     * `$levels` above one, a missing parent passes the question to its own parent, so an album
     * whose artist folder moved with it is gone when the library folder answers.
     */
    public static function isGoneFromAnsweringParent(string $titlePath, int $levels = 1): bool
    {
        if (file_exists(WindowsLongPath::forPhp($titlePath))) {
            return false;
        }

        $folder = $titlePath;
        for ($level = 1; $level <= $levels; $level++) {
            $parent = dirname($folder);
            if ($parent === $folder || $parent === '' || $parent === '.') {
                return false;
            }
            if (file_exists(WindowsLongPath::forPhp($parent))) {
                return self::listsAnEntry($parent);
            }
            $folder = $parent;
        }

        return false;
    }

    private static function listsAnEntry(string $folder): bool
    {
        $handle = @opendir(WindowsLongPath::forPhp($folder));
        if ($handle === false) {
            return false;
        }

        try {
            while (($entry = FolderListing::read($handle)) !== false) {
                if ($entry !== '.' && $entry !== '..') {
                    return true;
                }
            }
        } finally {
            closedir($handle);
        }

        return false;
    }
}
