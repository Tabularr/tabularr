<?php

declare(strict_types=1);

namespace App\Library\Exclusions;

use App\Core\Utils\PathNormalizer;

/**
 * The folders a NAS, a filesystem or an operating system keeps beside the media. No library
 * scan walks one, and no watch event inside one schedules a scan.
 *
 * The list is built in, as Jellyfin's is, and "Files to skip" covers any other folder. A name
 * matches in any letter case, because Windows spells its bin `$RECYCLE.BIN` or `$Recycle.Bin`.
 */
final class SystemFolderNames
{
    /**
     * The names in lower case. Most carry no leading dot, so a library rooted at a share or a
     * drive root read `#recycle`, `#snapshot` or `$recycle.bin` as a title.
     */
    private const array FOLDED = [
        '#recycle' => true,
        '#snapshot' => true,
        '@recycle' => true,
        '@recently-snapshot' => true,
        '@eadir' => true,
        '$recycle.bin' => true,
        'system volume information' => true,
        'lost+found' => true,
        '.recycle' => true,
        '.snapshot' => true,
        '.snapshots' => true,
        '.zfs' => true,
        '.stversions' => true,
        '.@__thumb' => true,
        '.appledouble' => true,
        '.trashes' => true,
        '.spotlight-v100' => true,
        '.fseventsd' => true,
        '.temporaryitems' => true,
    ];

    /** A desktop's trash on a removable drive is this and a user id, such as `.Trash-1000`. */
    private const string TRASH_PREFIX = '.trash-';

    /** Whether one folder name is a system folder. */
    public static function isSystemFolder(string $name): bool
    {
        $folded = strtolower($name);

        return isset(self::FOLDED[$folded])
            || (str_starts_with($folded, self::TRASH_PREFIX) && ctype_digit(substr($folded, strlen(self::TRASH_PREFIX))));
    }

    /**
     * Whether any segment of the path is a system folder. Either separator splits it, and a
     * caller holding the library root asks about the part below it.
     *
     * Every listed name holds `#`, `@`, `$` or `+`, starts with a dot, or is
     * `System Volume Information`. The first test settles almost every path without the
     * split, and it is asked once per file of every scan.
     */
    public static function isInsideSystemFolder(string $path): bool
    {
        if (strpbrk($path, '#@$+') === false
            && !str_starts_with($path, '.')
            && !str_contains($path, '/.')
            && !str_contains($path, '\\.')
            && stripos($path, 'system volume information') === false) {
            return false;
        }

        foreach (explode('/', PathNormalizer::toUnix($path)) as $segment) {
            if ($segment !== '' && self::isSystemFolder($segment)) {
                return true;
            }
        }

        return false;
    }
}
