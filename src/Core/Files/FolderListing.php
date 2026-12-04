<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * A folder's names as `scandir()` and `readdir()` give them, without the empty name.
 *
 * On Windows PHP lists the root of an empty volume, a drive or a disk mounted in a folder, as
 * one empty name and no `.` or `..`. That name joined to the folder names the folder itself, so
 * a caller took it for an entry: the scan's empty-folder guard read such a disk as holding a
 * file, and the scan marked every file under it deleted rather than skipping a disk that looks
 * unmounted. Every listing in the app goes through here, which `FolderListingGuardTest` holds.
 */
final class FolderListing
{
    /**
     * The names `scandir()` gives in `$order`, `.` and `..` among them where the folder lists
     * them, without the empty name, or false when the folder cannot be listed. A caller that
     * wants the warning silenced calls it with `@`, as it would `scandir()`.
     *
     * @param int<0, 2> $order One of the `SCANDIR_SORT_*` constants.
     * @return list<string>|false
     */
    public static function scan(string $directory, int $order = SCANDIR_SORT_ASCENDING): array|false
    {
        $names = scandir($directory, $order);
        if ($names === false) {
            return false;
        }

        return array_values(array_filter($names, static fn(string $name): bool => $name !== ''));
    }

    /**
     * The next name `readdir()` gives for `$handle`, past any empty name, or false at the end.
     *
     * @param resource $handle
     */
    public static function read($handle): string|false
    {
        do {
            $name = self::readName($handle);
        } while ($name === '');

        return $name;
    }

    /**
     * `readdir()`'s answer as PHP gives it, which on Windows may be the empty name.
     *
     * @param resource $handle
     */
    private static function readName($handle): string|false
    {
        return readdir($handle);
    }
}
