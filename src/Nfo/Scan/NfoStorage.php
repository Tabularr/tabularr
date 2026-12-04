<?php

declare(strict_types=1);

namespace App\Nfo\Scan;

use App\Core\Files\FolderListing;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathReachability;
use App\MediaInfo\Services\SilentShareBudget;

/** What the disk says of one NFO file, and whether its share still answers. */
class NfoStorage
{
    private const int FILE_TYPE = 0o170000;

    private const int REGULAR_FILE = 0o100000;

    /** Whether a stat's mode is a regular file's, which is all the reader reads. */
    public static function isRegular(int $mode): bool
    {
        return ($mode & self::FILE_TYPE) === self::REGULAR_FILE;
    }

    /** Whether a regular file is there. */
    public function holds(string $path): bool
    {
        return @is_file(WindowsLongPath::forPhp($path));
    }

    /** @return list<string> the names a folder lists, or none for a folder that cannot be listed */
    public function names(string $folder): array
    {
        $names = @FolderListing::scan(WindowsLongPath::forPhp($folder));

        return $names === false ? [] : $names;
    }

    /** Whether the storage failed to answer for the path, so nothing is known of it. */
    public function failed(string $path): bool
    {
        return PathReachability::storageFailed(WindowsLongPath::forPhp($path));
    }

    /**
     * Gives the path's share up when the share itself fails to answer. A file whose own storage
     * fails, such as one on a bad sector, says nothing of the files beside it.
     */
    public function giveUpFailed(SilentShareBudget $shares, string $path): void
    {
        $share = $shares->shareOf($path);
        if ($this->failed($share . '/')) {
            $shares->giveUp($share);
        }
    }
}
