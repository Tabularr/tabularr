<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\MountTable;
use App\Core\Files\VolumeIdentity;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\PathNormalizer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The volume a trash copy went to, named so that a later answer at the same path can be told
 * apart: a share by its source, a Linux disk by its filesystem UUID, a Windows drive by its
 * volume serial.
 *
 * The Linux cases read a fixture mount table whose mount points are folders of the test's own,
 * because the development host is Windows.
 */
final class VolumeIdentityTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $base;

    protected function setUp(): void
    {
        $this->base = PathNormalizer::normalize((string) realpath($this->createTemporaryDirectory('volume-identity')));
    }

    /** A share is its type and source, which a remount of the same share keeps. */
    public function testALinuxShareIsNamedByItsTypeAndSource(): void
    {
        $media = $this->mountPoint('media');
        $films = $this->mountPoint('films');
        $volumes = $this->linux(["//nas/media $media cifs rw 0 0", "nas:/films $films nfs4 rw 0 0"]);

        self::assertSame('cifs://nas/media', $volumes->of($media . '/.trash'));
        self::assertSame('nfs4:nas:/films', $volumes->of($films . '/.trash'));
    }

    /**
     * A block device is its filesystem UUID, so a second disk that takes the same device name,
     * or a hand mount of another disk at the same folder, is another volume.
     */
    public function testALinuxDiskIsNamedByTheUuidWhoseLinkNamesItsDevice(): void
    {
        if (HostPlatform::current() === HostPlatform::Windows) {
            self::markTestSkipped('The fixture links name Linux device paths.');
        }
        $uuids = $this->base . '/by-uuid';
        mkdir($uuids);
        // A relative link is read from the folder it sits in, as `../../sdb1` is in
        // /dev/disk/by-uuid. Climbing past the root stops there, so this one names /dev/sdb1
        // from any fixture folder.
        if (!@symlink(str_repeat('../', 40) . 'dev/sdb1', $uuids . '/1111-aaaa') || !@symlink('/dev/sdc1', $uuids . '/2222-bbbb')) {
            self::markTestSkipped('This account may not create symbolic links.');
        }
        [$media, $backup, $spare] = [$this->mountPoint('media'), $this->mountPoint('backup'), $this->mountPoint('spare')];
        $volumes = $this->linux(["/dev/sdb1 $media ext4 rw 0 0", "/dev/sdc1 $backup ext4 rw 0 0", "/dev/sdd1 $spare ext4 rw 0 0"], $uuids);

        self::assertSame('uuid:1111-aaaa', $volumes->of($media . '/.trash'));
        self::assertSame('uuid:2222-bbbb', $volumes->of($backup . '/.trash'));
        self::assertSame('ext4:/dev/sdd1', $volumes->of($spare . '/.trash'), 'A disk with no UUID link is named by its source.');
    }

    /** Without a UUID folder, a disk is named by its source, as a share is. */
    public function testAMissingUuidFolderNamesTheDiskBySource(): void
    {
        $media = $this->mountPoint('media');
        $volumes = $this->linux(["/dev/sdb1 $media ext4 rw 0 0"], $this->base . '/absent');

        self::assertSame('ext4:/dev/sdb1', $volumes->of($media . '/.trash'));
    }

    /** A folder that does not exist has no volume, though a mount covers its path. */
    public function testAMissingLinuxFolderHasNoVolume(): void
    {
        $media = $this->mountPoint('media');
        $volumes = $this->linux(["//nas/media $media cifs rw 0 0"]);

        self::assertNull($volumes->of($media . '/missing'));
    }

    /** On Windows a folder is named by its drive's volume serial, which `stat()` reports as the device. */
    public function testAWindowsFolderIsNamedByItsVolumeSerial(): void
    {
        $stat = stat($this->base);
        self::assertIsArray($stat);
        if ((int) $stat['dev'] === 0) {
            self::markTestSkipped('This filesystem reports no device number.');
        }

        $volume = (new VolumeIdentity(new MountTable($this->base . '/no-mounts'), $this->base . '/absent', HostPlatform::Windows))->of($this->base);

        self::assertSame(sprintf('serial:%08x', (int) $stat['dev'] & 0xFFFFFFFF), $volume);
        self::assertMatchesRegularExpression('/^serial:[0-9a-f]{8}$/', (string) $volume);
    }

    /** Elsewhere a folder is named by its device number, and a folder that does not exist has no volume. */
    public function testAnotherPlatformUsesTheDeviceNumberAndAMissingFolderHasNone(): void
    {
        $volumes = new VolumeIdentity(new MountTable($this->base . '/no-mounts'), $this->base . '/absent', HostPlatform::MacOs);
        $stat = stat($this->base);
        self::assertIsArray($stat);

        self::assertSame((int) $stat['dev'] === 0 ? null : 'dev:' . $stat['dev'], $volumes->of($this->base));
        self::assertNull($volumes->of($this->base . '/missing'));
    }

    /** A Linux folder no line of the mount table covers falls back to its device number. */
    public function testALinuxFolderOutsideTheMountTableUsesItsDeviceNumber(): void
    {
        $volumes = $this->linux([]);
        $stat = stat($this->base);
        self::assertIsArray($stat);

        self::assertSame((int) $stat['dev'] === 0 ? null : 'dev:' . $stat['dev'], $volumes->of($this->base));
    }

    /** A folder of the test's own that a fixture line mounts something at, with a `.trash` inside. */
    private function mountPoint(string $name): string
    {
        mkdir($this->base . '/' . $name . '/.trash', 0777, true);

        return $this->base . '/' . $name;
    }

    /** @param list<string> $lines */
    private function linux(array $lines, ?string $uuids = null): VolumeIdentity
    {
        $mounts = $this->base . '/mounts';
        file_put_contents($mounts, implode("\n", $lines) . "\n");

        return new VolumeIdentity(new MountTable($mounts), $uuids ?? $this->base . '/absent', HostPlatform::Linux);
    }
}
