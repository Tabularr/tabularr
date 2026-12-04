<?php

declare(strict_types=1);

namespace App\Library\Cleanup;

use App\Core\Files\ConfiguredMounts;
use App\Core\Files\FolderListing;
use App\Core\Files\VolumeIdentity;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathNormalizer;

/**
 * Judges a trash root from the disk: there, offline, or gone for good.
 *
 * Every question it asks goes to the root or the folders above it, and it takes everything it
 * knows about the configuration as arguments. `bin/trash-survey.php` runs it in a child of its
 * own for a web request, which must never wait on a silent share, and
 * {@see TrashLocations::isGone()} runs it in a worker.
 */
final class TrashRootJudgment
{
    /** The root folder exists, on the volume its copies were trashed on when that is known. */
    public const string PRESENT = 'present';

    /** The root folder is missing and may come back. */
    public const string OFFLINE = 'offline';

    /**
     * The root folder answers from another volume than the one its copies were trashed on. A
     * copy found at its path is there. One that is not may be on the volume that went away.
     */
    public const string ELSEWHERE = 'elsewhere';

    /** The root folder is missing, and nothing brings it back. */
    public const string GONE = 'gone';

    /**
     * The folders removable drives and shares are mounted in on macOS and Linux. One of them
     * answering says nothing about the storage a missing folder under it was on.
     */
    private const array MOUNT_FOLDERS = ['/', '/Volumes', '/mnt', '/media', '/run/media'];

    public function __construct(
        private readonly ConfiguredMounts $configuredMounts = new ConfiguredMounts(),
        private readonly VolumeIdentity $volumes = new VolumeIdentity(),
    ) {}

    /**
     * The state of `$root`, one of the four constants.
     *
     * @param bool $claimed Whether the configuration names the root.
     * @param list<string> $configuredFolders The trash directory, libraries and work folders.
     * @param string|null $volume The volume the root's copies were trashed on, when recorded.
     */
    public function state(string $root, bool $claimed, array $configuredFolders, ?string $volume): string
    {
        if (is_dir(WindowsLongPath::forPhp($root))) {
            return $this->onAnotherVolume($root, $volume) ? self::ELSEWHERE : self::PRESENT;
        }

        return $this->isGone($root, $claimed, $configuredFolders, $volume) ? self::GONE : self::OFFLINE;
    }

    /**
     * Whether a missing root is gone for good rather than offline.
     *
     * Gone needs three things. The volume its copies went to is recorded, because without it a
     * disk that took another's place cannot be told apart. Nothing in the configuration names
     * the root, so no setting brings it back. And the storage it was on still answers, as
     * {@see storageAnswersAbove()} reads it.
     *
     * @param list<string> $configuredFolders
     */
    public function isGone(string $root, bool $claimed, array $configuredFolders, ?string $volume): bool
    {
        return $volume !== null && !$claimed
            && $this->storageAnswersAbove(PathNormalizer::normalize($root), $configuredFolders, $volume);
    }

    /** The volume `$folder` is on, as {@see VolumeIdentity::of()} names it. */
    public function volumeOf(string $folder): ?string
    {
        return $this->volumes->of($folder);
    }

    /**
     * Whether a folder whose volume reads `$current` is on `$recorded`, the volume a copy was
     * trashed on, so a copy missing there is missing. An unrecorded volume and an unread one
     * are not. A device number is taken as it stands, because macOS gives a disk or share a new
     * one each time it mounts.
     */
    public static function onRecordedVolume(?string $recorded, ?string $current): bool
    {
        if ($recorded === null || $recorded === '') {
            return false;
        }

        return str_starts_with($recorded, VolumeIdentity::DEVICE_PREFIX) || ($current !== null && $current === $recorded);
    }

    /**
     * Whether a root that exists is on another volume than the one its copies went to, as when
     * another disk took a drive letter and holds the same folders. Only a name that stays the
     * same across mounts counts: a device number changes each time a disk or share is mounted
     * on macOS, so a root named by one is taken as it stands.
     */
    private function onAnotherVolume(string $root, ?string $volume): bool
    {
        if ($volume === null || str_starts_with($volume, VolumeIdentity::DEVICE_PREFIX)) {
            return false;
        }
        $current = $this->volumes->of($root);

        return $current !== null && $current !== $volume;
    }

    /**
     * Whether the storage a missing `$path` was on still answers.
     *
     * It answers when the nearest existing folder above `$path` is on the volume the copies
     * were trashed on, holds something, is not a folder drives are mounted in, and has every
     * configured folder below it present. A share that fstab mounts and that is unmounted never answers, whatever its mount point
     * holds. The walk stops at a share's root, because `\\server` answers nothing about the
     * share and `/` above it would be the system drive.
     *
     * @param list<string> $configuredFolders
     */
    private function storageAnswersAbove(string $path, array $configuredFolders, ?string $volume): bool
    {
        if ($this->configuredMounts->unmountedCovering($path) !== null) {
            return false;
        }
        $parent = PathNormalizer::normalize(dirname($path));
        while ($parent !== $path && $parent !== '' && $parent !== '.') {
            $path = $parent;
            $php = WindowsLongPath::forPhp($path);
            if (is_dir($php)) {
                return $this->volumes->of($path) === $volume
                    && !in_array($path, self::MOUNT_FOLDERS, true)
                    && preg_match('#^/(media|run/media)/[^/]+$#', $path) !== 1
                    && self::holdsAnEntry($php)
                    && !self::configuredFolderMissingUnder($path, $configuredFolders);
            }
            if (preg_match('#^//[^/]+/[^/]+$#', $path) === 1) {
                return false;
            }
            $parent = PathNormalizer::normalize(dirname($path));
        }

        return false;
    }

    /**
     * Whether a configured folder under `$folder` is missing. Several libraries on one share go
     * missing together when it unmounts, and the ones still configured say the storage below
     * `$folder` is not all there.
     *
     * @param list<string> $configuredFolders
     */
    private static function configuredFolderMissingUnder(string $folder, array $configuredFolders): bool
    {
        foreach ($configuredFolders as $candidate) {
            if ($candidate !== '' && PathNormalizer::isAncestorOrEqualOnDisk($folder, $candidate)
                && !is_dir(WindowsLongPath::forPhp($candidate))) {
                return true;
            }
        }

        return false;
    }

    /** Whether a readable folder holds at least one entry, read without listing it all. */
    private static function holdsAnEntry(string $folder): bool
    {
        $handle = @opendir($folder);
        if ($handle === false) {
            return false;
        }
        try {
            while (($entry = FolderListing::read($handle)) !== false) {
                if ($entry !== '.' && $entry !== '..') {
                    return true;
                }
            }
            return false;
        } finally {
            closedir($handle);
        }
    }
}
