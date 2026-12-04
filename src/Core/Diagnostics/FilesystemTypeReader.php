<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

use App\Core\Files\MountTable;
use App\Core\Platform\HostPlatform;

/**
 * What kind of filesystem a path sits on, such as `ext4`, `zfs`, `cifs` or `nfs4`.
 *
 * It reads `/proc/self/mounts` rather than an extension, for the reason {@see HostResources}
 * reads `/proc/meminfo`: no PHP API reports it, and shelling out to `findmnt` or `stat -f`
 * at boot would be slower and absent from a minimal image. The root is a constructor
 * parameter so a test can point at a fixture file.
 *
 * The parse and the longest-prefix walk live in {@see MountTable}, because
 * {@see \App\Core\Files\DeviceIdentity} needs both, for a sharper reason: two bind mounts of
 * one filesystem share a device number and still refuse to `rename()` across each other.
 *
 * `/proc/self/mounts` is namespace-local, which is what is wanted. Inside a container it
 * lists the mounts that container can see, so a host path bind-mounted from an SMB share
 * reports `cifs` here rather than the host's view of it.
 *
 * The class is dependency-free and extension-free, because
 * {@see \App\Config\Loading\DatabaseDirectoryPreflight} calls it from `bin/provision.php`,
 * which runs on a bare bundle before any php.ini exists. Nothing here is more than string
 * handling over one file.
 *
 * Windows has no `/proc` and gets its own answer. A lab guest measured what a
 * missing answer costs: a `db_dir` on a UNC path produced a bare HTTP 500 with nothing
 * created on the share and no message naming a network filesystem, where Linux refuses the
 * same configuration at boot with a message naming the fix. Section 6.11 decided Windows
 * gets the same refusal, since the platform that popularized mapped drives is not the one to
 * exempt.
 *
 * It asks two questions in order:
 *
 *  1. a UNC path, spelled `\\server\share`, is a network path by construction, so no API
 *     call is needed and none is made, which is what makes the refusal work when FFI is
 *     unavailable;
 *  2. a drive letter is resolved with `GetDriveTypeW` through FFI, since the Windows bundle
 *     ships `php_ffi.dll` and `ffi.enable=1` in `deploy/php.windows.ini`. `DRIVE_REMOTE` is
 *     the answer that matters. `GetDriveTypeW` reports that a drive is remote rather than
 *     which protocol carries it, SMB is what a mapped drive is on Windows unless somebody
 *     arranged otherwise, and every remote protocol has the same hazard and the same fix, so
 *     all of them report `smb` here.
 *
 * Without FFI, under a `php-cli` run with no `PHPRC` or with `ffi.enable=0`, the UNC check
 * stands alone and a mapped drive answers null. Degrading is the point, so this never
 * becomes a reason a Windows install refuses to boot on a machine it could not identify.
 *
 * It returns null rather than a guess whenever it cannot answer: on an unreadable mounts
 * file, for a path no mount line covers, or for a Windows drive it could not classify. Every
 * caller reads null as carrying on rather than as a local filesystem.
 */
final class FilesystemTypeReader
{
    /**
     * `GetDriveTypeW`'s answer for a network drive.
     *
     * winbase.h lists UNKNOWN 0, NO_ROOT_DIR 1, REMOVABLE 2, FIXED 3, REMOTE 4, CDROM 5 and
     * RAMDISK 6. The whole list is written out because 3 and 4 are one apart and adjacent in
     * meaning, and reading REMOTE as 3 makes every ordinary local disk a network share and
     * refuses to boot on it.
     */
    private const int DRIVE_REMOTE = 4;

    /**
     * `GetDriveTypeW`'s answer for a drive letter not assigned in the asking process's logon
     * session, which is what a user-mapped network drive looks like to a service running as
     * LocalSystem.
     */
    private const int DRIVE_NO_ROOT_DIR = 1;

    /**
     * The one name every Windows network location reports, chosen so it lands in
     * {@see \App\Config\Loading\DatabaseDirectoryPreflight}'s refused list beside `cifs` and
     * reads correctly in the refusal that list produces.
     */
    private const string WINDOWS_NETWORK_TYPE = 'smb';

    /**
     * The type reported for a drive letter this process does not have.
     *
     * It has its own name because it earns its own message. The fix is not to move off the
     * share, it is that this account cannot see that drive.
     */
    private const string WINDOWS_UNMAPPED_DRIVE = 'unmapped';

    private readonly HostPlatform $platform;

    /**
     * @param string $mountsPath The Linux mounts file, or a fixture path under test.
     * @param ?HostPlatform $platform The running host when null, and injectable so the
     *        Windows branch is testable from the Linux CI that runs this suite, and the reverse.
     * @param ?\Closure(string): ?int $windowsDriveType Resolves a drive root such as `'Z:\'`
     *        to a `GetDriveTypeW` code, or null when it cannot. It is injectable for the same
     *        reason, and defaults to the real FFI call.
     */
    public function __construct(
        private readonly string $mountsPath = MountTable::DEFAULT_MOUNTS_PATH,
        ?HostPlatform $platform = null,
        private readonly ?\Closure $windowsDriveType = null,
    ) {
        $this->platform = $platform ?? HostPlatform::current();
    }

    /**
     * The filesystem type of the mount that carries `$path`, lowercased, or null when it
     * cannot be determined. The longest prefix wins, as {@see MountTable::typeFor()} says.
     */
    public function forPath(string $path): ?string
    {
        if ($this->platform->isWindows()) {
            return $this->windowsType($path);
        }

        return (new MountTable($this->mountsPath))->typeFor($path);
    }

    /**
     * The Windows answer: `smb` for a network location, `unmapped` for a drive letter that
     * does not exist for this process, and null for everything else, which is every local
     * drive and every drive this could not classify.
     */
    private function windowsType(string $path): ?string
    {
        $trimmed = trim($path);
        if ($trimmed === '') {
            return null;
        }

        // Both separators, because config.json stores forward slashes and an operator may
        // type either. `//server/share` and a backslash UNC path name the same location.
        $unified = str_replace('/', '\\', $trimmed);
        if (str_starts_with($unified, '\\\\')) {
            return self::WINDOWS_NETWORK_TYPE;
        }

        if (!preg_match('/^([A-Za-z]):/', $unified, $matches)) {
            return null;
        }

        $code = ($this->windowsDriveType ?? $this->ffiDriveType(...))($matches[1] . ':\\');

        if ($code === self::DRIVE_REMOTE) {
            return self::WINDOWS_NETWORK_TYPE;
        }

        // DRIVE_NO_ROOT_DIR means the drive letter is not assigned in this process's logon
        // session, which is what a mapped network drive looks like to the service, because a
        // drive letter is per logon session and the service runs as LocalSystem. Measured on
        // a lab guest: with Z: mapped to a share by the
        // signed-in user, this reader answers `smb` when the logged-on user asks and
        // DRIVE_NO_ROOT_DIR when the service does. Without this branch the service starts on
        // a database directory that cannot exist and answers HTTP 500, which is the failure
        // the preflight ends.
        //
        // It is safe as a refusal because it is about the drive rather than the directory.
        // GetDriveTypeW is asked about `Z:\`, so a databases folder not yet created on a real
        // drive is unaffected, and a db_dir naming a drive this process does not have is
        // broken however it got that way.
        return $code === self::DRIVE_NO_ROOT_DIR ? self::WINDOWS_UNMAPPED_DRIVE : null;
    }

    /**
     * `GetDriveTypeW` for one drive root, or null when FFI cannot be used.
     *
     * Everything here is best-effort. A missing FFI extension, `ffi.enable=0`, a
     * preload-only policy, or a kernel32 that will not load all return null, and null means
     * carrying on to every caller. The wide string is built byte by byte rather than through
     * mbstring, because a drive root is ASCII and this class is called from
     * `bin/provision.php`, which does not depend on an extension being present.
     *
     * Every FFI call is `@`-suppressed as well as wrapped in a catch, and the pair is
     * required. `bin/_cli_bootstrap.php` installs an error handler that captures and then
     * exits rather than throwing, so a plain warning out of FFI kills the process before any
     * catch can run. That is how this first landed: a scan-enrichment lane died at boot on a
     * machine whose only fault was that this probe warned. The handler defers to `@`, because
     * it returns false when `error_reporting()` is masked, so the suppression is what makes
     * the catch reachable. A diagnostic probe on the boot path does not stop a boot.
     */
    private function ffiDriveType(string $driveRoot): ?int
    {
        if (!extension_loaded('ffi') || !class_exists(\FFI::class)) {
            return null;
        }

        try {
            $kernel32 = @\FFI::cdef(
                'unsigned long GetDriveTypeW(const unsigned short *lpRootPathName);',
                'kernel32.dll',
            );

            // UTF-16LE, one code unit per ASCII character plus the terminator. It is
            // allocated through the binding's own new() rather than FFI::new(), so the array
            // type resolves against the scope this cdef created.
            $length = strlen($driveRoot) + 1;
            $buffer = @$kernel32->new('unsigned short[' . $length . ']');
            for ($i = 0, $max = strlen($driveRoot); $i < $max; $i++) {
                // @phpstan-ignore offsetAccess.nonOffsetAccessible (FFI\CData is indexable at runtime)
                $buffer[$i] = ord($driveRoot[$i]);
            }
            // @phpstan-ignore offsetAccess.nonOffsetAccessible (FFI\CData is indexable at runtime)
            $buffer[$length - 1] = 0;

            // @phpstan-ignore method.notFound (bound dynamically by the cdef above)
            $code = @$kernel32->GetDriveTypeW($buffer);

            // GetDriveTypeW returns a UINT. Anything else means the binding did not do what
            // was asked, and an unclassifiable drive is one that boots.
            return is_int($code) ? $code : null;
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            // There is nothing to log to, because this class is dependency-free so
            // bin/provision.php can call it on a bare bundle before the container or any
            // logger exists. A machine whose FFI cannot reach kernel32 is not a machine to
            // refuse to boot, and null means carrying on to every caller.
            return null;
        }
    }
}
