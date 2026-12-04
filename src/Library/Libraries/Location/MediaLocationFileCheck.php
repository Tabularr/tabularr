<?php

declare(strict_types=1);

namespace App\Library\Libraries\Location;

use App\Core\Files\FreshFileStat;
use App\Core\Process\WindowsLongPath;

/**
 * The filesystem questions a media location move asks of the new location: whether a
 * sampled file is there with the size and mtime the index holds, and whether names there
 * compare without case.
 *
 * Each answer opens the file through {@see FreshFileStat}, because a bare `stat()` on an SMB
 * or NFS share can answer from a client cache a minute old.
 */
class MediaLocationFileCheck
{
    /** Whether `$path` opens and carries the size and mtime a scan's fast path compares. */
    public function matches(string $path, int $size, int $mtime): bool
    {
        return FreshFileStat::matches($path, $size, $mtime);
    }

    /** Whether `$directory` exists as a directory. */
    public function isDirectory(string $directory): bool
    {
        clearstatcache(true, $directory);

        return is_dir(WindowsLongPath::forPhp($directory));
    }

    /**
     * Whether the filesystem holding `$path` treats names that differ only in case as one
     * name, or null when `$path` does not open or its name has no letter to change.
     */
    public function namesIgnoreCase(string $path): ?bool
    {
        $name = basename($path);
        $flipped = strtoupper($name) !== $name ? strtoupper($name) : strtolower($name);
        if ($flipped === $name || FreshFileStat::of($path) === null) {
            return null;
        }

        return FreshFileStat::of(substr($path, 0, -strlen($name)) . $flipped) !== null;
    }
}
