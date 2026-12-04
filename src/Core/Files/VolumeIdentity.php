<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Platform\HostPlatform;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathNormalizer;

/**
 * Names the volume an existing folder is on, so a trash copy can be judged by the volume it
 * went to rather than by whatever answers at its path later.
 *
 * - Linux reads the mount that carries the folder from the mount table. A block device is
 *   named by its filesystem UUID from `/dev/disk/by-uuid`, so a different disk that takes the
 *   same device name is a different volume. Anything else is its type and source, such as
 *   `cifs://server/share`, which a remount of the same share keeps.
 * - Windows reads the volume serial `stat()` reports, so a different disk that takes the same
 *   drive letter is a different volume.
 * - Elsewhere it is the device number `stat()` reports. macOS gives a share a new one on each
 *   mount, so a remounted share reads as a different volume there.
 *
 * Null means the volume could not be read. A caller treats that as a different volume, which
 * keeps a copy offline rather than gone.
 */
final class VolumeIdentity
{
    /** Where Linux names each block device by its filesystem UUID. A fixture path under test. */
    public const string DEFAULT_UUID_FOLDER = '/dev/disk/by-uuid';

    /** The prefix of a name read from a device number, which a remount may change. */
    public const string DEVICE_PREFIX = 'dev:';

    private readonly HostPlatform $platform;

    public function __construct(
        private readonly MountTable $mountTable = new MountTable(),
        private readonly string $uuidFolder = self::DEFAULT_UUID_FOLDER,
        ?HostPlatform $platform = null,
    ) {
        $this->platform = $platform ?? HostPlatform::current();
    }

    /** The volume `$folder` is on, or null when it cannot be read or does not exist. */
    public function of(string $folder): ?string
    {
        $stat = @stat(WindowsLongPath::forPhp($folder));
        if ($stat === false) {
            return null;
        }
        if ($this->platform === HostPlatform::Linux) {
            $entry = $this->mountTable->entryFor($folder);
            if ($entry !== null) {
                return $this->linuxName($entry[2], $entry[1]);
            }
        }

        $device = (int) $stat['dev'];
        if ($device === 0) {
            return null;
        }

        return $this->platform === HostPlatform::Windows
            ? sprintf('serial:%08x', $device & 0xFFFFFFFF)
            : self::DEVICE_PREFIX . $device;
    }

    /** A Linux mount's name: its filesystem UUID for a block device, else its type and source. */
    private function linuxName(string $source, string $type): string
    {
        if (str_starts_with($source, '/dev/')) {
            $uuid = $this->uuidOf($source);
            if ($uuid !== null) {
                return 'uuid:' . $uuid;
            }
        }

        return $type . ':' . $source;
    }

    /**
     * The UUID whose link in the UUID folder points at `$device`, or null. A link is read
     * through `realpath()`, and through its own text when the device node does not resolve, so
     * `/dev/mapper/vg-root` and the `../../dm-0` its UUID link names meet at `/dev/dm-0`.
     */
    private function uuidOf(string $device): ?string
    {
        $entries = @FolderListing::scan($this->uuidFolder);
        if ($entries === false) {
            return null;
        }
        $target = realpath($device);
        $targets = $target === false ? [$device] : [$device, $target];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $link = $this->uuidFolder . '/' . $entry;
            $resolved = realpath($link);
            if ($resolved === false) {
                $text = @readlink($link);
                if ($text === false) {
                    continue;
                }
                $resolved = PathNormalizer::collapseTraversal(str_starts_with($text, '/') ? $text : $this->uuidFolder . '/' . $text);
            }
            if (in_array($resolved, $targets, true)) {
                return $entry;
            }
        }

        return null;
    }
}
