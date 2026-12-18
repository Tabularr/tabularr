<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Platform\HostPlatform;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;

/**
 * Whether a folder finds a file by its name in any letter case, as the folder itself answers it.
 *
 * NTFS, a default APFS volume, and an ext4 or F2FS folder with the casefold attribute ignore case,
 * so `zodiac alone (2007).nfo` and `ZODIAC ALONE (2007).nfo` are one name there, while ext4, a
 * case-sensitive APFS volume, and a Windows folder set to tell case apart keep them two files.
 * {@see PathNormalizer::onDiskKey()} knows only how the host usually compares names, so the
 * folder is asked: one of its names, written in the other letter case, opens the same file in a
 * folder that ignores case, and nothing or another file in one that tells case apart. A folder
 * whose disk numbers no file, as FAT and some shares, gives no answer that way, so it is taken to
 * compare names as its host does.
 */
final class FolderCase
{
    /**
     * Whether the folder `$folder` ignores letter case, read from the first of `$names`, names of
     * files in it, whose letter case can change. `$stat` answers a path's stat for a test.
     *
     * @param list<string> $names
     * @param (\Closure(string): (array<array-key, mixed>|false))|null $stat
     */
    public static function ignoresCase(string $folder, array $names, ?\Closure $stat = null, ?HostPlatform $platform = null): bool
    {
        $stat ??= static function (string $path): array|false {
            clearstatcache(true, WindowsLongPath::forPhp($path));

            return @stat(WindowsLongPath::forPhp($path));
        };
        foreach ($names as $name) {
            $other = self::otherCase($name);
            if ($other === $name) {
                continue;
            }
            $own = $stat(PathNormalizer::join($folder, $name));
            if ($own === false) {
                continue;
            }
            $inOtherCase = $stat(PathNormalizer::join($folder, $other));
            if ($inOtherCase === false) {
                return false;
            }
            $inode = RowCast::int($own['ino'] ?? null);
            if ($inode === 0) {
                break;
            }

            return $inode === RowCast::int($inOtherCase['ino'] ?? null) && RowCast::int($own['dev'] ?? null) === RowCast::int($inOtherCase['dev'] ?? null);
        }

        return ($platform ?? HostPlatform::current())->hasCaseInsensitiveNames();
    }

    /**
     * The key of a file name for comparing it with the other names of its folder: the name itself
     * in a folder that tells case apart, and {@see PathNormalizer::onDiskKey()} as a host that ignores
     * case makes it in a folder that ignores case, whatever the host.
     */
    public static function key(string $name, bool $ignoresCase, ?HostPlatform $platform = null): string
    {
        if (!$ignoresCase) {
            return $name;
        }
        $platform ??= HostPlatform::current();

        return PathNormalizer::onDiskKey($name, $platform->hasCaseInsensitiveNames() ? $platform : HostPlatform::Windows);
    }

    /** The name in capitals, or in small letters when it is in capitals already. */
    private static function otherCase(string $name): string
    {
        $upper = mb_strtoupper($name, 'UTF-8');

        return $upper !== $name ? $upper : mb_strtolower($name, 'UTF-8');
    }
}
