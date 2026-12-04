<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Process\WindowsLongPath;

/**
 * A file's size and modification time read through an open handle with `fstat()`, because a
 * bare `stat()` on an SMB or NFS share can answer from a client cache a minute old.
 */
final class FreshFileStat
{
    /** @return array{size: int, mtime: int}|null Null when the file does not open. */
    public static function of(string $path): ?array
    {
        $handle = @fopen(WindowsLongPath::forPhp($path), 'rb');
        if ($handle === false) {
            return null;
        }
        $stat = fstat($handle);
        fclose($handle);

        return $stat === false ? null : ['size' => $stat['size'], 'mtime' => $stat['mtime']];
    }

    /** Whether the file opens and carries this size and modification time. */
    public static function matches(string $path, int $size, int $mtime): bool
    {
        $stat = self::of($path);

        return $stat !== null && $stat['size'] === $size && $stat['mtime'] === $mtime;
    }
}
