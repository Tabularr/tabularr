<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Diagnostics\FilesystemTypeReader;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\PathNormalizer;

/**
 * Whether a path is on a network share, read from how it is spelled and from the mount table,
 * without touching the path.
 *
 * The library path dialog asks it as the path is typed, to say that monitoring misses changes
 * another machine makes on a share. Touching the path would hold the request on a silent share,
 * so it reads only the mount table: `/proc/self/mounts` on Linux, the `mount` listing on a Mac,
 * and on Windows a UNC spelling or a drive `GetDriveTypeW` calls remote. An automount point
 * counts as a share, as {@see UnreachableRootGuard} counts it.
 */
final class NetworkShareLookup
{
    private readonly HostPlatform $platform;

    /**
     * @param ?HostPlatform $platform The running host when null, and a test seam.
     * @param ?\Closure(string): ?int $windowsDriveType Resolves a drive root to a `GetDriveTypeW`
     *        code, and the real FFI call when null.
     */
    public function __construct(
        private readonly MountTable $mountTable = new MountTable(),
        ?HostPlatform $platform = null,
        private readonly ?\Closure $windowsDriveType = null,
    ) {
        $this->platform = $platform ?? HostPlatform::current();
    }

    public function isNetworkShare(string $path): bool
    {
        if (PathNormalizer::isBlank($path)) {
            return false;
        }
        if (preg_match('#^[/\\\\]{2}(?![.?][/\\\\])[^/\\\\]#', trim($path)) === 1) {
            return true;
        }
        if ($this->platform->isWindows()) {
            $reader = new FilesystemTypeReader(platform: HostPlatform::Windows, windowsDriveType: $this->windowsDriveType);

            return $reader->forPath($path) === 'smb';
        }

        $entry = MountTable::entryIn($this->mountTable->lines(), $path);
        if ($entry === null) {
            return false;
        }

        return $entry[1] === 'autofs' || in_array($entry[1], UnreachableRootGuard::NETWORK_TYPES, true);
    }

    /**
     * The unit the file system of `$folder` counts a file name in. A Windows host counts bytes on
     * a network share, because the server behind it may hold 255 bytes, and UTF-16 units on a
     * local drive, as NTFS does. Every other host counts bytes, because the file systems it keeps
     * names on count bytes, and a byte count is never smaller than the units a share's server
     * might count instead. A long-path spelling such as `\\?\UNC\nas\tv` or `\\?\C:\tv` is read
     * as the path it names.
     */
    public function nameLengthUnit(string $folder): NameLengthUnit
    {
        if (!$this->platform->isWindows()) {
            return NameLengthUnit::Bytes;
        }
        $unified = str_replace('/', '\\', trim($folder));
        if (stripos($unified, '\\\\?\\UNC\\') === 0) {
            $unified = '\\\\' . substr($unified, 8);
        } elseif (str_starts_with($unified, '\\\\?\\') || str_starts_with($unified, '\\\\.\\')) {
            $unified = substr($unified, 4);
        }

        return $this->isNetworkShare($unified) ? NameLengthUnit::Bytes : NameLengthUnit::Utf16Units;
    }
}
