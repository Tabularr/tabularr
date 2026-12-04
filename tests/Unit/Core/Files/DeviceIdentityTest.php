<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\DeviceIdentity;
use App\Core\Files\MountTable;
use App\Core\Files\TempDirectoryNames;
use App\Core\Logging\LoggerInterface;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\PathNormalizer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FakeFilePermissions;
use Tests\Support\FileTransferFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * What the development host can actually prove about {@see DeviceIdentity}.
 *
 * A development host has one device, so "two directories here are the same device" and "the
 * hard-link probe agrees" are the honest assertions; a UNC path's `stat['dev']` and a
 * mapped drive's are measurements the lab plan takes, not claims made here.
 */
final class DeviceIdentityTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root;
    private DeviceIdentity $identity;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('device') . '/device';
        mkdir($this->root . '/a', 0777, true);
        mkdir($this->root . '/b', 0777, true);
        $this->identity = new DeviceIdentity(self::createStub(LoggerInterface::class), FileTransferFactory::inheritedPermissions());
    }

    protected function tearDown(): void
    {
        foreach ((array) glob($this->root . '/*/*') as $file) {
            @unlink((string) $file);
        }
        @rmdir($this->root . '/a');
        @rmdir($this->root . '/b');
        @unlink($this->root . '/mounts');
    }

    public function testTwoDirectoriesOnThisMachineAreTheSameDevice(): void
    {
        $source = $this->root . '/a/movie.mkv';
        file_put_contents($source, 'bytes');

        self::assertTrue($this->identity->sameDevice($source, $this->root . '/b'));
    }

    /**
     * The probe is the second rung and only runs when `stat()` could not answer, so the
     * only way to watch it decide is to ask it about a path `stat()` cannot describe.
     * A destination directory that does not exist is one: `stat()` fails on it, and the
     * probe cannot create its own scratch directory under it either, so the honest answer
     * is "undetermined" rather than a guess in either direction.
     */
    public function testAnUnreachableDestinationIsUndeterminedRatherThanGuessed(): void
    {
        $source = $this->root . '/a/movie.mkv';
        file_put_contents($source, 'bytes');

        self::assertNull($this->identity->sameDevice($source, $this->root . '/b/missing/deeper'));
    }

    public function testASourceThatIsNotThereCannotBeProbed(): void
    {
        self::assertNull($this->identity->sameDevice($this->root . '/a/gone.mkv', $this->root . '/nowhere'));
    }

    //  Rung 0: the answer the two path strings already carry

    /**
     *  Not an optimization. A correctness rung.
     *
     * `stat('//192.0.2.10/media')` fails from a session that has no credentials to the
     * share, and `link()` is refused outright by many SMB servers, so for a UNC-rooted
     * library both of the syscall rungs answer "different filesystems" and
     * {@see \App\Core\Files\FileTransfer::rename()} refuses every sidecar rename and every
     * version-tag bump. A directory cannot be on a different filesystem from itself, and
     * saying so needs no syscall at all, which is exactly why it survives a path neither
     * `stat()` nor `link()` can touch.
     */
    public function testADirectoryIsTheSameDeviceAsItselfWithoutAskingTheFilesystem(): void
    {
        $unreachable = '//198.51.100.7/media/Movies';

        self::assertTrue($this->identity->sameDevice($unreachable . '/Movie.mkv', $unreachable));
    }

    /** The staging hop: the destination is the source folder's own `.tmp/`. */
    public function testAFoldersOwnOutputTempIsTheSameDevice(): void
    {
        $unreachable = '//198.51.100.7/media/Movies';

        self::assertTrue($this->identity->sameDevice(
            $unreachable . '/Movie.mkv',
            TempDirectoryNames::outputTempDirectoryFor($unreachable),
        ));
    }

    /** And the install hop back out of it: the source sits in the destination's `.tmp/`. */
    public function testAFileInsideAnOutputTempIsTheSameDeviceAsItsParentFolder(): void
    {
        $unreachable = '//198.51.100.7/media/Movies';
        $staged = TempDirectoryNames::outputTempDirectoryFor($unreachable) . '/Movie.a1b2c3d4.mkv';

        self::assertTrue($this->identity->sameDevice($staged, $unreachable));
    }

    //  Rung 2: the mount point vetoes an equal device number

    /**
     *  Two bind mounts of ONE host filesystem report the same `st_dev` and still fail
     * `rename()` with `EXDEV`. At which point PHP performs its own silent, unverified
     * copy, which is the entire bug this engine exists to remove, reintroduced on the
     * trash hop where nobody would look. Docker is that shape whenever `/data` and the
     * media mount come from one host disk.
     *
     * Driven through a fixture mount table because the development host is Windows and has none;
     * the two directories really do share a device here, which is what makes the mount
     * table the only thing that can say no.
     */
    public function testTwoBindMountsOfOneFilesystemAreNotOneFilesystemForRename(): void
    {
        $identity = $this->linuxIdentity(
            '/dev/sda1 ' . $this->root . '/a ext4 rw 0 0',
            '/dev/sda1 ' . $this->root . '/b ext4 rw 0 0',
        );
        $source = $this->root . '/a/movie.mkv';
        file_put_contents($source, 'bytes');

        self::assertFalse($identity->sameDevice($source, $this->root . '/b'));
    }

    /** One mount covering both directories is the ordinary case, and still passes. */
    public function testOneMountCoveringBothDirectoriesStaysTheSameDevice(): void
    {
        $identity = $this->linuxIdentity('/dev/sda1 ' . $this->root . ' ext4 rw 0 0');
        $source = $this->root . '/a/movie.mkv';
        file_put_contents($source, 'bytes');

        self::assertTrue($identity->sameDevice($source, $this->root . '/b'));
    }

    /**
     * The rung can veto a same-device answer; it must never invent one. A container that
     * hid its mount table, or a platform without one, leaves `st_dev` standing.
     */
    public function testAnUnreadableMountTableLeavesTheDeviceNumberStanding(): void
    {
        $identity = new DeviceIdentity(
            self::createStub(LoggerInterface::class),
            FileTransferFactory::inheritedPermissions(),
            new MountTable($this->root . '/no-such-mounts'),
            HostPlatform::Linux,
        );
        $source = $this->root . '/a/movie.mkv';
        file_put_contents($source, 'bytes');

        self::assertTrue($identity->sameDevice($source, $this->root . '/b'));
    }

    public function testTheProbeLeavesNothingBehind(): void
    {
        $source = $this->root . '/a/movie.mkv';
        file_put_contents($source, 'bytes');

        $this->identity->sameDevice($source, $this->root . '/b');

        self::assertDirectoryDoesNotExist(TempDirectoryNames::outputTempDirectoryFor($this->root . '/b'));
        self::assertSame(
            ['movie.mkv'],
            array_values(array_diff((array) scandir($this->root . '/a'), ['.', '..'])),
        );
    }

    /**
     * The hard-link probe makes `.tmp/` the way a transfer does: it takes the folder's group
     * and mode, `2775` in a `2775` library, because a transfer that stages there before the
     * probe removes it keeps the folder.
     */
    public function testTheProbeGivesTheTmpItCreatesTheFoldersMode(): void
    {
        $source = $this->root . '/a/movie.mkv';
        file_put_contents($source, 'bytes');
        $permissions = (new FakeFilePermissions(900, 900, [1500]))->set($this->root . '/b', 02775, 1500, 1500);
        $identity = new DeviceIdentity(self::createStub(LoggerInterface::class), FileTransferFactory::inheritedPermissions($permissions));

        $probe = new \ReflectionMethod($identity, 'probeWithHardLink');
        $probe->invoke($identity, $source, $this->root . '/b');

        self::assertContains('mode ' . PathNormalizer::normalize(TempDirectoryNames::outputTempDirectoryFor($this->root . '/b')) . ' 2775', $permissions->changes);
        self::assertDirectoryDoesNotExist(TempDirectoryNames::outputTempDirectoryFor($this->root . '/b'), 'The probe removes the folder it made.');
    }

    /** A `.tmp/` that was there before the probe is not the probe's to remove. */
    public function testTheProbeLeavesATmpThatWasThereBefore(): void
    {
        $source = $this->root . '/a/movie.mkv';
        file_put_contents($source, 'bytes');
        $tmp = TempDirectoryNames::outputTempDirectoryFor($this->root . '/b');
        mkdir($tmp);

        $probe = new \ReflectionMethod($this->identity, 'probeWithHardLink');
        $probe->invoke($this->identity, $source, $this->root . '/b');

        self::assertDirectoryExists($tmp);
    }

    /**
     * A `DeviceIdentity` that reads the mount table from a fixture and believes it is on
     * Linux, so the mount rung is reachable from the Windows development host and from Linux CI
     * alike.
     */
    private function linuxIdentity(string ...$mountLines): DeviceIdentity
    {
        $mounts = $this->root . '/mounts';
        file_put_contents($mounts, implode("\n", $mountLines) . "\n");

        return new DeviceIdentity(
            self::createStub(LoggerInterface::class),
            FileTransferFactory::inheritedPermissions(),
            new MountTable($mounts),
            HostPlatform::Linux,
        );
    }
}
