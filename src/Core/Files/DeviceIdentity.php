<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Platform\HostPlatform;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathNormalizer;

/**
 * Answers whether two paths are on the same filesystem, before anything calls `rename()`.
 *
 * PHP's `rename()` hides the answer. Across devices the C library returns `EXDEV`, and PHP
 * does not surface it: on Linux it falls back to its own unverified copy through the
 * plain-files wrapper, and on Windows it passes `MOVEFILE_COPY_ALLOWED` to `MoveFileEx`.
 * Either way a 30 GB rename becomes a 30 GB copy that nothing verified and nothing
 * retried, so trying `rename()` and seeing can never be the detector.
 *
 * Four rungs, in order:
 *
 *  0. The same directory, or a directory's own `.tmp/`, answered from the two path strings
 *     with no syscall. This is a correctness rung rather than an optimization: a directory
 *     cannot be on a different filesystem from itself, and a `.tmp/` the app created
 *     inside one is never a mount point. It answers a sidecar rename into the file's own
 *     folder whatever credentials the session holds. That matters because
 *     `stat('//192.0.2.10/media')` fails and `link()` is refused from a session holding no
 *     credentials to that share, while from a session that holds them the share stats with
 *     a real device number and `link()` succeeds, measured 2026-09-06, so rung 1 decides a
 *     UNC-rooted library on its own.
 *  1. `stat()['dev']`, cheap and authoritative on Linux, and on Windows carrying the drive
 *     letter's volume serial for local paths.
 *  2. The mount point, when the two device numbers agree, on Linux only. Equal `st_dev`
 *     does not imply `rename()` will work: two bind mounts of one host filesystem report
 *     the same device number and still fail with `EXDEV`, at which point PHP performs its
 *     own copy. Docker is that shape whenever `/data` and the media mount come from one
 *     host disk, and so is a trash root on a second bind mount. Different longest-prefix
 *     mount points ({@see MountTable}) therefore veto an equal `st_dev`.
 *  3. A hard-link probe, used when either `dev` is `0` or a `stat()` failed, which is the
 *     shape Windows reports for some UNC paths and mapped drives. `link()` fails honestly
 *     across devices, so a successful link, removed immediately, proves one filesystem. A
 *     share that refuses hard links altogether reads as a different device, which is the
 *     safe direction, because the copy path is correct everywhere and only slower. The
 *     `.tmp/` it links into takes the folder's group and mode through
 *     {@see InheritedPermissions}, as a transfer's does, because a transfer that stages there
 *     before the probe removes it keeps the folder.
 *
 * Nothing here is cached. A `stat()` is cheap and a mount can change under a worker
 * that has been alive for days.
 *
 * Each path is opened in the spelling {@see WindowsLongPath::forPhp()} gives it. A share
 * folder past MAX_PATH stats with the same volume serial in that spelling as a short one does
 * in the stored spelling, so rung 1 compares the two.
 *
 * The class is not final. A development host has one device, so the cross-device half of
 * {@see FileTransfer}, which copies, verifies and then deletes the user's original, is
 * unreachable from any test unless this answer can be stood in for.
 */
class DeviceIdentity
{
    private readonly HostPlatform $platform;

    public function __construct(
        private readonly LoggerInterface      $logger,
        private readonly InheritedPermissions $inheritedPermissions,
        private readonly MountTable           $mountTable = new MountTable(),
        ?HostPlatform                         $platform = null,
    ) {
        $this->platform = $platform ?? HostPlatform::current();
    }

    /**
     * @param string $sourcePath           The file about to move (its directory is compared,
     *                                     and the file itself is what the link probe links).
     * @param string $destinationDirectory The directory it would land in.
     * @return bool|null                   Null when no rung could decide.
     */
    public function sameDevice(string $sourcePath, string $destinationDirectory): ?bool
    {
        $sourceDirectory = dirname($sourcePath);
        if ($this->isOneDirectoryOrItsOwnTemp($sourceDirectory, $destinationDirectory)) {
            return true;
        }

        $sourceDevice = $this->deviceOf($sourceDirectory);
        $destinationDevice = $this->deviceOf($destinationDirectory);

        if ($sourceDevice !== null && $destinationDevice !== null) {
            if ($sourceDevice !== $destinationDevice) {
                return false;
            }

            return $this->shareAMountPoint($sourceDirectory, $destinationDirectory);
        }

        return $this->probeWithHardLink($sourcePath, $destinationDirectory);
    }

    /**
     * Rung 0, the answer two path strings already carry.
     *
     * Either the same directory, or one of them is the other's `.tmp/`. Both are the
     * shapes the engine asks about most: a sidecar rename and the version-tag bump are
     * same-directory by construction, and the cross-device staging hop asks about a
     * `.tmp/` the app itself just created inside the destination folder.
     */
    private function isOneDirectoryOrItsOwnTemp(string $sourceDirectory, string $destinationDirectory): bool
    {
        if (PathNormalizer::equalsOnDisk($sourceDirectory, $destinationDirectory)) {
            return true;
        }

        return PathNormalizer::equalsOnDisk(
            TempDirectoryNames::outputTempDirectoryFor($sourceDirectory),
            $destinationDirectory,
        ) || PathNormalizer::equalsOnDisk(
            $sourceDirectory,
            TempDirectoryNames::outputTempDirectoryFor($destinationDirectory),
        );
    }

    /**
     * Rung 2, whether these two directories sit under the same mount point.
     *
     * It is asked only once `st_dev` said yes, and only on Linux, because Windows has no
     * mount table to read and its volume serials do not have the bind-mount problem. A
     * mount table that could not be read answers true and leaves `st_dev` standing. This
     * rung can veto a same-device answer and never invent one.
     */
    private function shareAMountPoint(string $sourceDirectory, string $destinationDirectory): bool
    {
        if ($this->platform !== HostPlatform::Linux) {
            return true;
        }

        $sourceMount = $this->mountTable->mountPointFor($sourceDirectory);
        $destinationMount = $this->mountTable->mountPointFor($destinationDirectory);
        if ($sourceMount === null || $destinationMount === null) {
            return true;
        }

        if ($sourceMount === $destinationMount) {
            return true;
        }

        $this->logger->debug(sprintf(
            'Same device number but different mount points (%s vs %s) for %s → %s: '
            . 'treating as a different filesystem, because a rename across bind mounts of one '
            . 'filesystem fails with EXDEV.',
            LogText::path($sourceMount),
            LogText::path($destinationMount),
            LogText::path($sourceDirectory),
            LogText::path($destinationDirectory),
        ), LogCategory::forClass(self::class));

        return false;
    }

    /**
     * The device id of a directory, or null when `stat()` could not answer.
     *
     * A `dev` of `0` counts as "could not answer": Windows reports it for paths whose
     * volume it did not resolve, and treating it as a real device would make every such
     * path look like every other such path.
     */
    private function deviceOf(string $directory): ?int
    {
        $stat = @stat(WindowsLongPath::forPhp($directory));
        if ($stat === false) {
            return null;
        }

        $device = (int) ($stat['dev'] ?? 0);

        return $device === 0 ? null : $device;
    }

    /**
     * Link the source into the destination's temp directory and delete the link again.
     *
     * The link is a directory entry rather than a copy, so it costs nothing on a file of
     * any size, and it is removed immediately whether it worked or not. The temp directory
     * is removed only when this probe created it, and only while it is empty. Null means the
     * probe could not be attempted, because there was no source file or the temp directory
     * could not be created. That answer is distinct from a different device, and the two
     * have different consequences at the call site.
     */
    private function probeWithHardLink(string $sourcePath, string $destinationDirectory): ?bool
    {
        if (!is_file(WindowsLongPath::forPhp($sourcePath)) || !is_dir(WindowsLongPath::forPhp($destinationDirectory))) {
            return null;
        }

        // Non-recursive, because a probe that built a directory tree the caller never
        // asked for would be answering a question about a layout it had just invented.
        $probeDirectory = TempDirectoryNames::outputTempDirectoryFor($destinationDirectory);
        $created = false;
        if (!is_dir(WindowsLongPath::forPhp($probeDirectory))) {
            $created = @mkdir(WindowsLongPath::forPhp($probeDirectory), 0777);
            if (!$created && !is_dir(WindowsLongPath::forPhp($probeDirectory))) {
                return null;
            }
            if ($created) {
                $note = $this->inheritedPermissions->settleNewFolder($probeDirectory);
                if ($note !== '') {
                    $this->logger->notice($note, LogCategory::forClass(self::class));
                }
            }
        }

        $probePath = $probeDirectory . DIRECTORY_SEPARATOR . 'devprobe.' . bin2hex(random_bytes(4));
        $linked = @link(WindowsLongPath::forPhp($sourcePath), WindowsLongPath::forPhp($probePath));
        if (is_file(WindowsLongPath::forPhp($probePath)) || is_link(WindowsLongPath::forPhp($probePath))) {
            @unlink(WindowsLongPath::forPhp($probePath));
        }
        if ($created) {
            @rmdir(WindowsLongPath::forPhp($probeDirectory));
        }

        $this->logger->debug(sprintf(
            'Hard-link device probe %s → %s: %s.',
            LogText::path($sourcePath),
            LogText::path($destinationDirectory),
            $linked ? 'same device' : 'different device (or links unsupported)',
        ), LogCategory::forClass(self::class));

        return $linked;
    }
}
