<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Utils\PathNormalizer;

/**
 * The mounts `/etc/fstab` and systemd `.mount` units configure, asked which one covers a path
 * while nothing is mounted on it.
 *
 * A Linux share leaves its mount point behind when it unmounts, and that folder can hold
 * files written while nothing was mounted there. Only the configuration says the folder is
 * where a share belongs. A host with neither, such as Windows, answers null for every path.
 */
final class ConfiguredMounts
{
    /** The Linux mount configuration. A fixture path under test. */
    public const string DEFAULT_FSTAB_PATH = '/etc/fstab';

    /** The mount table's type for an automount point, systemd's or the autofs daemon's. */
    private const string AUTOFS = 'autofs';

    /**
     * @param list<string> $unitDirectories Where {@see SystemdMountUnits} looks. A test passes
     *        its own, or none.
     * @param list<string> $maskDirectories Where a masked unit hides an fstab line of its name.
     */
    public function __construct(
        private readonly string $fstabPath = self::DEFAULT_FSTAB_PATH,
        private readonly string $mountsPath = MountTable::DEFAULT_MOUNTS_PATH,
        private readonly array $unitDirectories = SystemdMountUnits::UNIT_DIRECTORIES,
        private readonly array $maskDirectories = SystemdMountUnits::FSTAB_MASK_DIRECTORIES,
    ) {}

    /**
     * The deepest configured mount point covering `$path` that is not mounted now, or null.
     *
     * The root filesystem and swap are never an answer, because neither is a share that
     * comes and goes. An unreadable mount table counts every configured mount as unmounted,
     * which keeps a caller that asks before declaring storage gone on the safe side.
     */
    public function unmountedCovering(string $path): ?string
    {
        return self::deepestCovering($this->unmountedPoints([$path]), $path);
    }

    /**
     * The configured mount points that are not mounted now and hold one of `$paths`, or every
     * one when `$paths` is null.
     *
     * The two tables decide by spelling which points to ask about, and only those are asked of
     * the disk. A point under a share that stopped answering otherwise holds the call for that
     * share's timeout. Measured on Debian 13 on 2026-11-11: one such point under a silent CIFS
     * mount cost every scan 30.6 s, whatever library it scanned.
     *
     * A host with no mount table to read, such as a Mac, where an fstab entry is mounted by
     * the automounter, answers none, because nothing there says what is mounted.
     *
     * @param list<string>|null $paths
     * @return list<string>
     */
    public function unmountedPoints(?array $paths = null): array
    {
        return $this->unmountedWhere(static fn(string $point): bool => $paths === null || self::holdsAny($point, $paths));
    }

    /**
     * The configured mount points that are not mounted now and lie strictly inside one of
     * `$roots`, leaving out any inside one of `$skipInside`, such as a share that stopped
     * answering. As {@see unmountedPoints()} does, it chooses the points by spelling before it
     * asks the disk about any of them.
     *
     * @param list<string> $roots
     * @param list<string> $skipInside
     * @return list<string>
     */
    public function unmountedPointsInside(array $roots, array $skipInside = []): array
    {
        return $this->unmountedWhere(static fn(string $point): bool => self::liesInsideAny($point, $roots)
            && !self::holdsAny($point, $skipInside)
            && !self::liesInsideAny($point, $skipInside));
    }

    /**
     * The configured mount points that are not mounted now and that `$chosen` picks by spelling.
     *
     * @param \Closure(string): bool $chosen
     * @return list<string>
     */
    private function unmountedWhere(\Closure $chosen): array
    {
        $fstab = (new MountTable($this->fstabPath))->lines();
        $configured = [...$fstab, ...SystemdMountUnits::lines($this->unitDirectories)];
        if ($configured === [] || !file_exists($this->mountsPath)) {
            return [];
        }

        $mounted = [];
        foreach ((new MountTable($this->mountsPath))->lines() as $line) {
            $mounted[PathNormalizer::normalize($line[0])] = true;
        }

        $points = [];
        foreach ($configured as $index => [$point, $type]) {
            $point = PathNormalizer::normalize($point);
            if (!PathNormalizer::isAbsolute($point) || $point === '' || $type === 'swap' || isset($mounted[$point])) {
                continue;
            }
            if (in_array($point, $points, true) || !$chosen($point)) {
                continue;
            }
            if (self::carriesAnotherDevice($point) || ($index < count($fstab) && $this->masked($point))) {
                continue;
            }
            $points[] = $point;
        }

        return $points;
    }

    /**
     * The unit file that mounts a share at `$point`, when a systemd `.mount` unit names it and
     * `/etc/fstab` does not, or null. It tells the reader which file to change.
     */
    public function mountUnitAt(string $point): ?string
    {
        $point = PathNormalizer::normalize($point);
        foreach ((new MountTable($this->fstabPath))->lines() as [$configured]) {
            if (PathNormalizer::normalize($configured) === $point && !$this->masked($point)) {
                return null;
            }
        }
        foreach (SystemdMountUnits::lines($this->unitDirectories) as [$configured, , $unit]) {
            if (PathNormalizer::normalize($configured) === $point) {
                return $unit;
            }
        }

        return null;
    }

    /**
     * Whether a masked unit hides the `/etc/fstab` line at `$point`, as systemd then mounts
     * nothing there. systemd names that unit for the point with its symlinks resolved, measured
     * with systemd 257 on 2026-11-12, so the name is spelled from the resolved point. Resolving
     * reads the point's folders, so only a point the caller stats anyway is asked.
     */
    private function masked(string $point): bool
    {
        $resolved = @realpath($point);
        if ($resolved === false) {
            $parent = @realpath(dirname($point));
            $resolved = $parent === false ? $point : rtrim($parent, '/\\') . '/' . basename($point);
        }

        return SystemdMountUnits::masks(PathNormalizer::normalize($resolved), $this->maskDirectories);
    }

    /**
     * Whether `$point` is one of `$paths` or holds one, by spelling alone.
     *
     * @param list<string> $paths
     */
    private static function holdsAny(string $point, array $paths): bool
    {
        foreach ($paths as $path) {
            if (PathNormalizer::isAncestorOrEqualOnDisk($point, PathNormalizer::normalize($path))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether `$point` lies strictly inside one of `$folders`, by spelling alone.
     *
     * @param list<string> $folders
     */
    private static function liesInsideAny(string $point, array $folders): bool
    {
        foreach ($folders as $folder) {
            $folder = PathNormalizer::normalize($folder);
            if (!PathNormalizer::equalsOnDisk($folder, $point) && PathNormalizer::isAncestorOrEqualOnDisk($folder, $point)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a folder lies on another device than the folder holding it, so something is
     * mounted there whatever the table says, as when fstab names it through a symbolic link.
     * A folder that cannot be asked does not.
     */
    private static function carriesAnotherDevice(string $point): bool
    {
        $own = @stat($point);
        $parent = @stat(dirname($point));

        return $own !== false && $parent !== false && $own['dev'] !== $parent['dev'];
    }

    /**
     * The automount points in the mount table, whether a share is mounted on them now or not.
     * A caller with many paths to ask about reads them once and asks
     * {@see idleAutomountCovering()} only about a path one of them holds.
     *
     * @return list<string>
     */
    public function automountPoints(): array
    {
        return self::automountPointsIn((new MountTable($this->mountsPath))->lines());
    }

    /**
     * {@see automountPoints()} over mount table lines the caller already holds.
     *
     * @param list<array{0: string, 1: string, 2: string}> $lines From {@see MountTable::lines()}.
     * @return list<string>
     */
    public static function automountPointsIn(array $lines): array
    {
        $points = [];
        foreach ($lines as [$point, $type]) {
            if ($type === self::AUTOFS) {
                $points[] = PathNormalizer::normalize($point);
            }
        }

        return $points;
    }

    /**
     * The automount point holding `$path` with nothing mounted on it now, or null.
     *
     * The automounter's own line stands in the mount table while its share is away, so the
     * fstab rules read the point as mounted. Every access below it asks systemd to mount the
     * share again, and five failed starts in 10 s stop the automount until someone restarts
     * it. A caller asks here, once an access has had its chance to mount the share, rather
     * than asking the disk again. The table is read fresh and nothing under the point is asked.
     *
     * A share mounted on the point is listed after the automounter's line, so the last of the
     * deepest lines holding the path decides. A host with no mount table answers null.
     */
    public function idleAutomountCovering(string $path): ?string
    {
        return self::idleAutomountIn((new MountTable($this->mountsPath))->lines(), $path);
    }

    /**
     * {@see idleAutomountCovering()} over mount table lines the caller has just read.
     *
     * @param list<array{0: string, 1: string, 2: string}> $lines From {@see MountTable::lines()}.
     */
    public static function idleAutomountIn(array $lines, string $path): ?string
    {
        $target = PathNormalizer::normalize($path);
        $deepest = null;
        $deepestType = '';
        foreach ($lines as [$point, $type]) {
            $point = PathNormalizer::normalize($point);
            if ($point === '' || !PathNormalizer::isAncestorOrEqualOnDisk($point, $target)) {
                continue;
            }
            if ($deepest === null || strlen($point) >= strlen($deepest)) {
                $deepest = $point;
                $deepestType = $type;
            }
        }

        return $deepestType === self::AUTOFS ? $deepest : null;
    }

    /**
     * The deepest of `$points` that is `$path` or holds it, or null for none.
     *
     * @param list<string> $points From {@see unmountedPoints()}.
     */
    public static function deepestCovering(array $points, string $path): ?string
    {
        $target = PathNormalizer::normalize($path);
        $best = null;
        foreach ($points as $point) {
            if (PathNormalizer::isAncestorOrEqualOnDisk($point, $target) && ($best === null || strlen($point) > strlen($best))) {
                $best = $point;
            }
        }

        return $best;
    }
}
