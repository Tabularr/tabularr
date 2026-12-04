<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Diagnostics;

use App\Core\Diagnostics\FilesystemTypeReader;
use App\Core\Platform\HostPlatform;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Exercises the `/proc/self/mounts` parsing against a fixture file.
 *
 * Same reasoning as {@see HostResourcesTest}: production reads a real Linux procfs that no
 * test on Windows can touch, and a misparse here does not fail loudly. It silently
 * answers "this is not a network filesystem" about a database directory that is one, which
 * is the exact state this reader exists to end.
 *
 * The fixtures reproduce the kernel's real shapes: the six whitespace-separated fields, a
 * root mount that prefixes every path, deeper mounts that must win over it, and the octal
 * escaping the kernel applies to a mount point containing a space.
 */
final class FilesystemTypeReaderTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $mountsPath = '';

    protected function setUp(): void
    {
        $this->mountsPath = $this->createTemporaryDirectory('mounts') . '/mounts';
    }

    /**
     * The OS family is stated rather than inherited: this suite runs on a
     * Windows development host as well as on Linux, and the reader now branches on it. A mounts
     * fixture is a question about the Linux branch wherever the test happens to run.
     */
    private function writeMounts(string ...$lines): FilesystemTypeReader
    {
        file_put_contents($this->mountsPath, implode("\n", $lines) . "\n");

        return new FilesystemTypeReader($this->mountsPath, HostPlatform::Linux);
    }

    /**
     *  The case the whole reader exists for, and the one a first-match scan gets wrong:
     * `/` covers every path, so the deeper mount has to win.
     */
    public function testTheDeepestMountWinsOverTheRoot(): void
    {
        $reader = $this->writeMounts(
            '/dev/sda2 / ext4 rw,relatime 0 0',
            '//nas/share /srv/appdata cifs rw,vers=3.1.1 0 0',
        );

        self::assertSame('cifs', $reader->forPath('/srv/appdata/databases'));
        self::assertSame('ext4', $reader->forPath('/var/lib/tabularr/databases'));
    }

    /** The root answers with the root mount's type, as every path under it does. */
    public function testTheRootAnswersWithTheRootMountsType(): void
    {
        $reader = $this->writeMounts(
            'proc /proc proc rw,nosuid 0 0',
            '/dev/sda2 / xfs rw,relatime 0 0',
        );

        self::assertSame('xfs', $reader->forPath('/'));
    }

    /**
     * The scan keeps going past a mount that does not contain the path.
     *
     * A real `/proc/mounts` is thirty-odd lines and the one that matters is rarely near
     * the top: `proc`, `sysfs`, `devtmpfs`, cgroup mounts and a dozen tmpfs entries come
     * first on every Linux box. Stopping at the first non-match answers null for every
     * path on the machine, which reads exactly like "this filesystem is fine".
     */
    public function testTheScanContinuesPastMountsThatDoNotContainThePath(): void
    {
        $reader = $this->writeMounts(
            'proc /proc proc rw,nosuid 0 0',
            'sysfs /sys sysfs rw,nosuid 0 0',
            'tmpfs /run tmpfs rw,nosuid 0 0',
            '//nas/share /srv/appdata cifs rw,vers=3.1.1 0 0',
        );

        self::assertSame('cifs', $reader->forPath('/srv/appdata/databases'));
    }

    /**
     * Three fields are enough. Device, mount point, type. Everything after them is
     * options and dump/pass numbers this reader has no use for, so the guard is a
     * minimum and not an exact arity.
     */
    public function testAMountLineOfExactlyThreeFieldsIsUsable(): void
    {
        $reader = $this->writeMounts('//nas/share /srv/appdata cifs');

        self::assertSame('cifs', $reader->forPath('/srv/appdata/databases'));
    }

    /**
     * And a line too short to be one is skipped rather than ending the scan. A blank
     * line is the ordinary way to get one, and it must not take the mounts below it
     * with it.
     */
    public function testAnUnparsableLineIsSkippedWithoutEndingTheScan(): void
    {
        $reader = $this->writeMounts(
            'garbage',
            '',
            '//nas/share /srv/appdata cifs rw 0 0',
        );

        self::assertSame('cifs', $reader->forPath('/srv/appdata/databases'));
    }

    /** Segment-wise, so a mount at /mnt/data never claims a directory in /mnt/database. */
    public function testAPrefixThatIsNotAPathSegmentDoesNotMatch(): void
    {
        $reader = $this->writeMounts(
            '/dev/sda2 / ext4 rw 0 0',
            '//nas/share /mnt/data cifs rw 0 0',
        );

        self::assertSame('ext4', $reader->forPath('/mnt/database'));
    }

    /** The mount point itself, not only paths under it. */
    public function testTheMountPointItselfMatches(): void
    {
        $reader = $this->writeMounts('192.0.2.10:/tank /mnt/nas nfs4 rw 0 0');

        self::assertSame('nfs4', $reader->forPath('/mnt/nas'));
    }

    /** Types are compared lowercased, so a mount table that shouts still matches. */
    public function testTheTypeIsLowercased(): void
    {
        $reader = $this->writeMounts('//nas/share /srv/data CIFS rw 0 0');

        self::assertSame('cifs', $reader->forPath('/srv/data/databases'));
    }

    /** The kernel escapes a space as \040; an unescaped read would split the line wrong. */
    public function testAnEscapedMountPointIsDecoded(): void
    {
        $reader = $this->writeMounts(
            '/dev/sda2 / ext4 rw 0 0',
            '//nas/share /mnt/My\040Share cifs rw 0 0',
        );

        self::assertSame('cifs', $reader->forPath('/mnt/My Share/databases'));
    }

    /** Windows, or any host without procfs: no answer rather than a wrong one. */
    public function testAnUnreadableMountsFileAnswersNothing(): void
    {
        self::assertNull((new FilesystemTypeReader($this->mountsPath, HostPlatform::Linux))->forPath('/srv/data'));
    }

    /** A blank path is not a question, and must not be answered with the root mount. */
    public function testAnEmptyPathAnswersNothing(): void
    {
        $reader = $this->writeMounts('/dev/sda2 / ext4 rw 0 0');

        self::assertNull($reader->forPath(''));
    }

    //  Windows
    //
    // Windows has no /proc, so this used to answer null for every path, which is how a
    // db_dir on a share reached SQLite and produced a bare HTTP 500 with nothing on the
    // share and no message naming a network filesystem, OS_TESTING_MATRIX.md row M20. The
    // OS family and the GetDriveTypeW call are both injected so these run on the Linux
    // CI that runs this suite; the real call is exercised on a lab guest, not here.

    /**
     * @param ?int $driveType what GetDriveTypeW answers for any drive root, or null for
     *        "FFI is not available", which is the no-PHPRC / ffi.enable=0 case.
     */
    private function windowsReader(?int $driveType): FilesystemTypeReader
    {
        return new FilesystemTypeReader(
            $this->mountsPath,
            HostPlatform::Windows,
            static fn(string $driveRoot): ?int => $driveType,
        );
    }

    public function testAUncDatabaseDirectoryIsANetworkLocationWithoutAskingWindowsAnything(): void
    {
        // null drive type = FFI unavailable. The UNC check must stand alone, because the
        // fallback is the whole reason a bundle without a rendered ini still refuses.
        $reader = $this->windowsReader(null);

        self::assertSame('smb', $reader->forPath('\\\\nas\\media\\db'));
    }

    /** config.json stores forward slashes, so the same share arrives written either way. */
    public function testAForwardSlashUncPathIsTheSameNetworkLocation(): void
    {
        self::assertSame('smb', $this->windowsReader(null)->forPath('//nas/media/db'));
    }

    public function testAMappedDriveWindowsCallsRemoteIsANetworkLocation(): void
    {
        // 4 = DRIVE_REMOTE.
        self::assertSame('smb', $this->windowsReader(4)->forPath('Z:/windb2'));
    }

    public function testAFixedDriveIsNotANetworkLocation(): void
    {
        // 3 = DRIVE_FIXED, the ordinary local disk every install uses.
        self::assertNull($this->windowsReader(3)->forPath('C:/ProgramData/Tabularr/databases'));
    }

    /**
     *  The degradation that must stay quiet. With no FFI a mapped drive cannot be
     * classified, and the answer is null. "carry on". Never a guess. A check that
     * guessed would trade one silent hang for a Windows install refusing to boot on a
     * machine it could not identify.
     */
    public function testAMappedDriveAnswersNothingWhenWindowsCannotBeAsked(): void
    {
        self::assertNull($this->windowsReader(null)->forPath('Z:/windb2'));
    }

    /**
     *  A drive letter this process does not have. On Windows that is what a user-mapped
     * network drive looks like to a service: drive letters are per-logon-session and the
     * service runs as LocalSystem. Measured on a lab guest with Z: mapped to a share.
     * `smb` when the signed-in user asks, DRIVE_NO_ROOT_DIR when the service does.
     */
    public function testADriveLetterThisProcessDoesNotHaveIsReportedAsUnmapped(): void
    {
        // 1 = DRIVE_NO_ROOT_DIR.
        self::assertSame('unmapped', $this->windowsReader(1)->forPath('Z:/windb2'));
    }

    public function testAPathWithNoDriveLetterAndNoUncPrefixAnswersNothing(): void
    {
        self::assertNull($this->windowsReader(4)->forPath('relative/databases'));
    }

    /**
     * Surrounding whitespace does not hide the drive letter.
     *
     * `db_dir` is hand-edited JSON, and a trailing space in it is invisible in every
     * view of the value. While an unrecognized path answers null, which is the same
     * answer as "this is an ordinary local disk". The one shape that must never read as
     * fine is the one nobody can see.
     */
    public function testAPathPaddedWithWhitespaceIsStillADriveLetter(): void
    {
        self::assertSame('smb', $this->windowsReader(4)->forPath("  Z:/windb2\t"));
    }

    /**
     * A colon that is not the drive's is not a drive letter.
     *
     * `report.txt:summary` is an NTFS alternate data stream, and an unanchored match
     * finds the `t:` in it, which then asks Windows about drive T: and reports whatever
     * that happens to be. The answer for a relative path is null whatever letters it
     * contains.
     */
    public function testAColonInsideARelativePathIsNotADriveLetter(): void
    {
        self::assertNull($this->windowsReader(4)->forPath('report.txt:summary'));
    }

    /**
     * Windows is asked about the drive ROOT, in the form `GetDriveTypeW` documents.
     * `C:\`, not `C:` and not the path itself. The call answers for a volume, and a
     * malformed argument is the kind that returns DRIVE_UNKNOWN rather than failing, so
     * nothing downstream would ever say the question was wrong.
     */
    public function testWindowsIsAskedAboutTheDriveRootAndNotThePath(): void
    {
        $asked = [];
        $reader = new FilesystemTypeReader(
            $this->mountsPath,
            HostPlatform::Windows,
            static function (string $driveRoot) use (&$asked): int {
                $asked[] = $driveRoot;

                return 3;
            },
        );

        $reader->forPath('Z:/windb2/tabularr.db');

        self::assertSame(['Z:\\'], $asked);
    }

    /**
     *  Every FFI call must be `@`-suppressed, and this is a source fence because no test
     * can observe the failure it prevents.
     *
     * `bin/_cli_bootstrap.php` installs an error handler that captures and then exits
     * rather than throwing, so a plain warning out of FFI ends the process before any
     * `catch` can run. That is not hypothetical: an unsuppressed `FFI::new()` here killed
     * a scan-enrichment lane at boot, and the only symptom was a lane exiting non-zero
     * with a stack trace naming this file. The handler defers to `@` by design, so
     * suppression is what makes the surrounding catch reachable at all. A best-effort
     * probe on the boot path must never be able to stop a boot.
     */
    public function testEveryFfiCallIsSuppressedSoAWarningCannotKillABoot(): void
    {
        $source = file_get_contents(dirname(__DIR__, 4) . '/src/Core/Diagnostics/FilesystemTypeReader.php');
        self::assertIsString($source);

        // Every static \FFI:: call and every call on the binding the cdef returns.
        $found = preg_match_all(
            '/(.)(\\\\FFI::\w+|\$kernel32->\w+)\(/',
            $source,
            $matches,
            PREG_SET_ORDER,
        );
        self::assertSame(
            3,
            $found,
            'Expected exactly three FFI calls (cdef, new, GetDriveTypeW). The probe changed '
            . 'shape, so re-read it and update this fence rather than deleting it.',
        );

        foreach ($matches as $match) {
            self::assertSame(
                '@',
                $match[1],
                $match[2] . '() is called without "@". The CLI boot handler exits on an '
                . 'unsuppressed warning instead of throwing, so a catch will not save the process.',
            );
        }
    }

    /**
     * The Linux branch must not start answering Windows questions: a mounts file is the
     * only thing that speaks on Linux, and a stray drive-letter string is not a mount.
     */
    public function testTheLinuxBranchIsUnchangedByTheWindowsOne(): void
    {
        $reader = $this->writeMounts(
            '/dev/sda2 / ext4 rw 0 0',
            '//nas/media /mnt/share cifs rw 0 0',
        );

        self::assertSame('cifs', $reader->forPath('/mnt/share/db'));
        self::assertSame('ext4', $reader->forPath('/var/lib/tabularr/databases'));
        self::assertNull($reader->forPath('Z:/windb2'));
    }
}
