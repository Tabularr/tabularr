<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Process\WindowsLongPath;

/**
 * How many names a file has, as `stat()` reports it.
 *
 * NTFS, NFS and a Linux host's SMB mount report the true count. A Windows host reading a
 * Samba share is told 1 for every file, so a link there goes unseen. A file that cannot be
 * read counts as one name. Measured 2026-10-28.
 */
final class HardLinkCount
{
    public static function of(string $path): int
    {
        $phpPath = WindowsLongPath::forPhp($path);
        clearstatcache(true, $phpPath);
        $stat = @stat($phpPath);

        return $stat === false ? 1 : max(1, $stat['nlink']);
    }
}
