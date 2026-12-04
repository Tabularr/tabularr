<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Config\LibraryPathMatcher;
use App\Config\Model\Library;
use App\Core\Files\AwayShares;
use App\Core\Files\ConfiguredMounts;
use App\Core\Files\MacMountListing;
use App\Core\Files\MountTable;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\ValueObjects\LostRootReason;

/**
 * The places inside a library where a share belongs and nothing is mounted now, each with why
 * a scan should keep the rows beneath it.
 *
 * A share that unmounts leaves its mount point as an ordinary folder on the library's own disk,
 * so the folder alone cannot tell a share that is away from a folder the user emptied. Three
 * things can:
 *
 * | Source | Read as away when |
 * |---|---|
 * | `/etc/fstab` or a systemd `.mount` unit names the folder | nothing is mounted on it and it does not hold its indexed files, see {@see UnmountedSharePoints} |
 * | {@see MountPointRecord} holds it, from a scan that saw a mount there | nothing is mounted on it and it does not hold its indexed files, see {@see UnmountedSharePoints} |
 * | a systemd automount waits on it | the walk has asked it and nothing is mounted over the automount |
 *
 * A mount made by hand is in the mount table only while mounted, so {@see recordSeen()} records
 * it then. A mount unit is read from its file, as fstab is. A Mac's table is the `mount`
 * listing, which the kernel container passes in as {@see MacMountListing}. A host with no mount
 * table, such as Windows, records nothing and reads only `/etc/fstab`, which
 * {@see ConfiguredMounts} answers.
 */
class ShareMountPoints implements AwayShares
{
    /** The filesystem type a systemd automount leaves on its folder until something opens it. */
    private const string AUTOFS = 'autofs';

    public function __construct(
        private readonly MountPointRecord $record,
        private readonly MediaFileScopeRepository $files,
        private readonly LoggerInterface $logger,
        private readonly ConfiguredMounts $configured = new ConfiguredMounts(),
        private readonly MountTable $table = new MountTable(),
    ) {}

    /**
     * Records every mount in a library path that the scan's roots reach, by holding it or being
     * inside it, and forgets a recorded one whose folder is gone. A library path that is itself a
     * mount point is recorded too, because a share mounted by hand there and unmounted with a
     * folder left in the bare mount point otherwise had all its files marked missing, and the
     * stray folder became a new title. So is a share mounted above a library path, such as
     * `//nas/media` on `/mnt/smb` for a library at `/mnt/smb/Films`, because once it unmounts
     * the library folder is missing below an empty folder, which a scan otherwise read as a
     * folder that was renamed or misspelled. A local disk above a library is not recorded.
     *
     * @param list<string> $roots The folders the scan is about to walk.
     * @param iterable<Library> $libraries
     * @return Result<int> The number of rows written.
     */
    public function recordSeen(array $roots, iterable $libraries): Result
    {
        $lines = $this->table->lines();
        $mounts = [];
        foreach ($lines as [$point, $type, $source]) {
            $point = PathNormalizer::normalize($point);
            if ($point === '' || !PathNormalizer::isAbsolute($point) || !self::reachedBy($point, $roots)) {
                continue;
            }
            if (LibraryPathMatcher::match($libraries, $point) === null && !self::shareAboveALibrary($point, $type, $libraries)) {
                continue;
            }
            // A later line stacks over an earlier one, so the share mounted over an automount
            // is what gets recorded once the automount has been opened.
            $mounts[$point] = [$type, $source];
        }

        $written = $this->record->recordSeen($mounts);
        if ($written->isFailure() || $lines === []) {
            return $written;
        }
        $forgotten = $this->record->forget($this->removedPoints($lines, $roots));

        return $forgotten->isFailure() ? $forgotten : $written;
    }

    /**
     * The recorded points inside the roots whose folders are gone while the folder holding each
     * is there. Only a point on its root's own filesystem is asked, so no question reaches a
     * share mounted between them, which could be silent.
     *
     * @param list<array{0: string, 1: string, 2: string}> $lines
     * @param list<string> $roots
     * @return list<string>
     */
    private function removedPoints(array $lines, array $roots): array
    {
        $mounted = [];
        foreach ($lines as [$point]) {
            $mounted[PathNormalizer::normalize($point)] = true;
        }

        $removed = [];
        foreach ($this->recordedPoints() as $point) {
            if (isset($mounted[$point])) {
                continue;
            }
            foreach ($roots as $root) {
                if (PathNormalizer::isAncestorOrEqualOnDisk(PathNormalizer::normalize($root), $point)
                    && MountTable::mountPointIn($lines, $point) === MountTable::mountPointIn($lines, $root)
                    && !file_exists($point)
                    && is_dir(dirname($point))) {
                    $removed[] = $point;
                    break;
                }
            }
        }

        return $removed;
    }

    /**
     * The points where a share belongs and nothing is mounted now that are one of `$paths` or
     * hold one, each with why.
     *
     * Before the walk an automount counts as mounted, because opening it is what mounts its
     * share. Once the walk has asked it, `$automountsAsked` reads an automount with nothing
     * over it as a share that did not mount. Measured on Debian 13 on 2026-11-11, a systemd
     * automount whose NFS server was cut failed the walk's open with "No such device" after
     * 90 s and left only the autofs line in the mount table.
     *
     * @param list<string> $paths
     * @param list<string> $skipInside Folders not to open, such as roots that did not answer.
     * @return array<string, LostRootReason>
     */
    public function unmountedHolding(array $paths, bool $automountsAsked, array $skipInside = []): array
    {
        if ($paths === []) {
            return [];
        }

        $lines = $this->table->lines();
        /** @var array<string, list<string>> $typesAt */
        $typesAt = [];
        foreach ($lines as [$point, $type]) {
            $typesAt[PathNormalizer::normalize($point)][] = $type;
        }

        /** @var array<string, LostRootReason> $candidates */
        $candidates = [];
        // Only the configured points holding an asked path are read from disk, because a point
        // under a share that stopped answering holds the question for that share's timeout.
        $asked = array_values(array_filter($paths, static fn(string $path): bool => !self::insideAny($path, $skipInside)));
        $configured = UnmountedSharePoints::withoutTheirFiles($this->configured->unmountedPoints($asked), $this->files, $this->logger);
        foreach ($configured as $point) {
            $candidates[$point] = $this->configured->mountUnitAt($point) === null
                ? LostRootReason::FstabUnmounted
                : LostRootReason::UnitUnmounted;
        }
        if ($automountsAsked) {
            foreach ($typesAt as $point => $types) {
                if (array_diff($types, [self::AUTOFS]) === []) {
                    $candidates[$point] = LostRootReason::AutomountFailed;
                }
            }
        }
        // Without a mount table nothing says whether a recorded folder is mounted now, so none
        // is read as away.
        if ($lines !== []) {
            foreach ($this->recordedPoints() as $point) {
                if (!isset($candidates[$point]) && !isset($typesAt[$point])) {
                    $candidates[$point] = LostRootReason::RecordedUnmounted;
                }
            }
        }

        $holding = [];
        $recorded = [];
        foreach ($candidates as $point => $reason) {
            if (!self::holdsAny($point, $paths)) {
                continue;
            }
            if ($reason !== LostRootReason::RecordedUnmounted) {
                $holding[$point] = $reason;
                continue;
            }
            // A folder inside one that did not answer is not opened.
            if (!self::holdsAny($point, $skipInside) && !self::insideAny($point, $skipInside)) {
                $recorded[] = $point;
            }
        }
        // A recorded folder that holds three quarters of its indexed files is a folder again, as
        // an fstab point is, so its files reconcile as in any other folder. One that lists other
        // entries, such as a folder a program wrote into the bare mount point, is still away.
        foreach (UnmountedSharePoints::withoutTheirFiles($recorded, $this->files, $this->logger) as $point) {
            $holding[$point] = LostRootReason::RecordedUnmounted;
        }

        return $holding;
    }

    /**
     * The points strictly inside `$roots` where a share belongs and nothing is mounted now, each
     * with why, which a scan leaves out of its walk before it walks into them.
     *
     * {@see unmountedHolding()} answers for the points at or above a folder the scan opens, which
     * the scan refuses. A point inside a library is passed by the walk, which would otherwise
     * enter its bare folder and index whatever another program wrote there while the share was
     * away, before the reconcile learned that the share is away. A point is read as away as
     * {@see unmountedHolding()} reads it, so one that holds three quarters of its indexed files is
     * walked as a folder. An automount counts as mounted, because the walk's own opening is what
     * mounts its share.
     *
     * @param list<string> $roots The folders the scan walks.
     * @param list<string> $skipInside Folders not to open, such as roots that did not answer.
     * @return array<string, LostRootReason>
     */
    public function unmountedInside(array $roots, array $skipInside = []): array
    {
        if ($roots === []) {
            return [];
        }
        $roots = array_map(PathNormalizer::normalize(...), $roots);
        $chosen = static fn(string $point): bool => self::liesInsideAny($point, $roots)
            && !self::holdsAny($point, $skipInside)
            && !self::insideAny($point, $skipInside);

        $away = [];
        $configured = UnmountedSharePoints::withoutTheirFiles($this->configured->unmountedPointsInside($roots, $skipInside), $this->files, $this->logger);
        foreach ($configured as $point) {
            $away[$point] = $this->configured->mountUnitAt($point) === null
                ? LostRootReason::FstabUnmounted
                : LostRootReason::UnitUnmounted;
        }

        // Without a mount table nothing says whether a recorded folder is mounted now, so none
        // is read as away.
        $lines = $this->table->lines();
        if ($lines === []) {
            return $away;
        }
        $mounted = [];
        foreach ($lines as [$point]) {
            $mounted[PathNormalizer::normalize($point)] = true;
        }
        $recorded = array_values(array_filter(
            $this->recordedPoints(),
            static fn(string $point): bool => !isset($mounted[$point]) && !isset($away[$point]) && $chosen($point),
        ));
        foreach (UnmountedSharePoints::withoutTheirFiles($recorded, $this->files, $this->logger) as $point) {
            $away[$point] = LostRootReason::RecordedUnmounted;
        }

        return $away;
    }

    /**
     * Whether a network share is mounted at `$path` or above it now, as the mount table says.
     * A Linux SMB mount whose server stopped answering is still mounted and lists nothing, so
     * an empty folder there is a silent share rather than an unmounted one.
     */
    public function isOnMountedShare(string $path): bool
    {
        return in_array($this->table->typeFor($path), UnreachableRootGuard::NETWORK_TYPES, true);
    }

    /**
     * Whether the mount table lists a network share mounted at `$path` itself. A folder there that
     * does not open is a share that did not answer, never a misspelled name, whatever error its
     * client gave: a soft SMB mount on Debian 13 failed its mount point with an error that is not
     * one of a failed share's while its server was silent.
     */
    public function isShareMountPoint(string $path): bool
    {
        $entry = $this->table->entryFor($path);

        return $entry !== null
            && PathNormalizer::equalsOnDisk(PathNormalizer::normalize($entry[0]), PathNormalizer::normalize($path))
            && in_array($entry[1], UnreachableRootGuard::NETWORK_TYPES, true);
    }

    /**
     * The network shares mounted strictly inside any of `$roots`, read from the mount table
     * alone, so a share that stopped answering is named without asking it.
     *
     * @param list<string> $roots
     * @return list<string>
     */
    public function sharesMountedInside(array $roots): array
    {
        $roots = array_map(PathNormalizer::normalize(...), $roots);
        $shares = [];
        foreach ($this->table->lines() as [$point, $type]) {
            $point = PathNormalizer::normalize($point);
            if (!in_array($type, UnreachableRootGuard::NETWORK_TYPES, true)) {
                continue;
            }
            foreach ($roots as $root) {
                if ($root !== $point && PathNormalizer::isAncestorOrEqualOnDisk($root, $point)) {
                    $shares[$point] = true;
                    break;
                }
            }
        }

        return array_keys($shares);
    }

    /**
     * The points where a share is away that are one of `$paths` or hold one, for a request
     * that has just asked the disk about them, so an automount has had its chance to mount.
     */
    #[\Override]
    public function holding(array $paths): array
    {
        return array_keys($this->unmountedHolding($paths, true));
    }

    /**
     * The automount point holding `$path` with nothing mounted on it now, or null. A caller
     * asks once an access has had its chance to mount the share, rather than asking the disk
     * again. See {@see ConfiguredMounts::idleAutomountCovering()}.
     */
    public function idleAutomountCovering(string $path): ?string
    {
        return ConfiguredMounts::idleAutomountIn($this->table->lines(), $path);
    }

    /**
     * The automount points in the mount table, mounted or not, for a caller that asks
     * {@see idleAutomountCovering()} only about a path one of them holds.
     *
     * @return list<string>
     */
    public function automountPoints(): array
    {
        return ConfiguredMounts::automountPointsIn($this->table->lines());
    }

    /**
     * The deepest mount point that holds `$path` inside `$anchor`, or `$anchor` when none does.
     *
     * A file whose storage failed takes its rows' keeping no wider than the mount it is on, so
     * a share nested in a library that stays up does not keep a real deletion beside it.
     */
    public function narrowestMountWithin(string $anchor, string $path): string
    {
        $anchor = PathNormalizer::normalize($anchor);
        $point = MountTable::mountPointIn($this->table->lines(), $path);
        if ($point === null) {
            return $anchor;
        }
        $point = PathNormalizer::normalize($point);

        return $point !== $anchor && PathNormalizer::isAncestorOrEqualOnDisk($anchor, $point) ? $point : $anchor;
    }

    /** @return list<string> */
    private function recordedPoints(): array
    {
        $points = $this->record->points();

        return $points->isSuccess() ? array_values(array_map(strval(...), $points->getValue())) : [];
    }

    /**
     * Whether `$point` is a network share mounted above a library path, which holds the path
     * without being one.
     *
     * @param iterable<Library> $libraries
     */
    private static function shareAboveALibrary(string $point, string $type, iterable $libraries): bool
    {
        if (!in_array($type, UnreachableRootGuard::NETWORK_TYPES, true)) {
            return false;
        }
        foreach ($libraries as $library) {
            foreach ($library->paths as $libraryPath) {
                $path = PathNormalizer::normalize($libraryPath->path);
                if ($path !== '' && PathNormalizer::isAncestorOrEqualOnDisk($point, $path)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether `$point` holds a root or lies inside one.
     *
     * @param list<string> $roots
     */
    private static function reachedBy(string $point, array $roots): bool
    {
        foreach ($roots as $root) {
            if (PathNormalizer::isAncestorOrEqualOnDisk($point, $root) || PathNormalizer::isAncestorOrEqualOnDisk($root, $point)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether `$point` is one of `$paths` or holds one.
     *
     * @param list<string> $paths
     */
    private static function holdsAny(string $point, array $paths): bool
    {
        foreach ($paths as $path) {
            if (PathNormalizer::isAncestorOrEqualOnDisk($point, $path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether `$point` lies strictly inside one of `$folders`.
     *
     * @param list<string> $folders
     */
    private static function liesInsideAny(string $point, array $folders): bool
    {
        foreach ($folders as $folder) {
            if (!PathNormalizer::equalsOnDisk($folder, $point) && PathNormalizer::isAncestorOrEqualOnDisk($folder, $point)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether `$point` lies inside one of `$folders`.
     *
     * @param list<string> $folders
     */
    private static function insideAny(string $point, array $folders): bool
    {
        foreach ($folders as $folder) {
            if (PathNormalizer::isAncestorOrEqualOnDisk($folder, $point)) {
                return true;
            }
        }

        return false;
    }
}
