<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Process\WindowsLongPath;

/** Recognizes symbolic links and Windows junctions without following their targets. */
final class FilesystemLink
{
    /**
     * Junctions have type `unknown` in PHP and expose their target through `readlink()`.
     *
     * @phpstan-impure
     */
    public static function isLink(string $path): bool
    {
        $phpPath = WindowsLongPath::forPhp($path);

        return @is_link($phpPath) || (@filetype($phpPath) === 'unknown' && @readlink($phpPath) !== false);
    }
}
