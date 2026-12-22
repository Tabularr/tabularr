<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

use App\Core\Files\TempDirectoryNames;
use App\Core\Process\WindowsLongPath;

/**
 * The two files of one VobSub subtitle: an `.idx` index and the `.sub` file of pictures it
 * indexes, which share a name.
 *
 * New Subtitles lists such a subtitle once, by its `.idx`, because the two files are one
 * subtitle, and the `.idx` row's content covers the `.sub`, so a check of the `.idx` covers the
 * pictures too. A `.sub` with no `.idx` beside it is a MicroDVD text subtitle, which is listed by
 * itself. Each pair is found on the disk, because the two files of a download arrive together
 * and either can reach Tabularr first.
 */
final class VobSubPair
{
    /** The `.idx` beside a `.sub` file, or null when the file is no `.sub` or has no `.idx`. */
    public static function indexOf(string $path): ?string
    {
        return self::sibling($path, 'sub', 'idx');
    }

    /** The `.sub` beside an `.idx` file, or null when the file is no `.idx` or has no `.sub`. */
    public static function picturesOf(string $path): ?string
    {
        return self::sibling($path, 'idx', 'sub');
    }

    /** The file of the same name with the other extension, in the lower or upper case, when one is on the disk. */
    private static function sibling(string $path, string $from, string $to): ?string
    {
        $extension = TempDirectoryNames::extensionOf($path);
        if (strtolower($extension) !== $from) {
            return null;
        }
        $stem = substr($path, 0, -strlen($extension));
        foreach ([$to, strtoupper($to)] as $candidate) {
            if (is_file(WindowsLongPath::forPhp($stem . $candidate))) {
                return $stem . $candidate;
            }
        }

        return null;
    }
}
