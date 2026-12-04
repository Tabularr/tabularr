<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\MountTable;
use App\Core\Files\NameLengthUnit;
use App\Core\Files\NetworkShareLookup;
use App\Core\Platform\HostPlatform;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** A share is read from the path's spelling and the mount table, and the path itself is never touched. */
final class NetworkShareLookupTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testANetworkMountIsAShare(): void
    {
        $lookup = $this->linux('nas:/media /media/nas nfs4 rw 0 0', '//nas/films /media/smb cifs rw 0 0');

        self::assertTrue($lookup->isNetworkShare('/media/nas/Films'));
        self::assertTrue($lookup->isNetworkShare('/media/smb'));
    }

    public function testAnAutomountPointIsAShare(): void
    {
        self::assertTrue($this->linux('systemd-1 /mnt/nas autofs rw 0 0')->isNetworkShare('/mnt/nas/films'));
    }

    public function testALocalDiskIsNot(): void
    {
        self::assertFalse($this->linux('/dev/sdb1 /media/disk ext4 rw 0 0')->isNetworkShare('/media/disk/films'));
        self::assertFalse($this->linux()->isNetworkShare(''));
    }

    public function testAUncPathIsAShareOnEveryHost(): void
    {
        self::assertTrue($this->linux()->isNetworkShare('//nas/films'));
        $windows = new NetworkShareLookup(new MountTable(), HostPlatform::Windows, static fn(string $root): int => 3);
        self::assertTrue($windows->isNetworkShare('\\\\nas\\films'));
    }

    public function testAWindowsDriveIsAShareWhenItIsRemote(): void
    {
        $remote = new NetworkShareLookup(new MountTable(), HostPlatform::Windows, static fn(string $root): int => $root === 'Z:\\' ? 4 : 3);

        self::assertTrue($remote->isNetworkShare('Z:/Films'));
        self::assertFalse($remote->isNetworkShare('D:/Films'));
    }

    /**
     * A Windows host counts a name on a network share in bytes, because the server behind the
     * share may keep its names on ext4, which holds 255 bytes, and a name on a local drive in the
     * UTF-16 units NTFS counts. A long-path spelling is read as the path it names. Every other
     * host counts bytes, which no file system it writes to holds fewer of.
     */
    public function testANameIsCountedInBytesOnAShareAndInUnitsOnALocalWindowsDrive(): void
    {
        $windows = new NetworkShareLookup(new MountTable(), HostPlatform::Windows, static fn(string $root): int => $root === 'Z:\\' ? 4 : 3);

        self::assertSame(NameLengthUnit::Bytes, $windows->nameLengthUnit('\\\\nas\\tv\\Show'));
        self::assertSame(NameLengthUnit::Bytes, $windows->nameLengthUnit('//nas/tv/Show'));
        self::assertSame(NameLengthUnit::Bytes, $windows->nameLengthUnit('\\\\?\\UNC\\nas\\tv\\Show'));
        self::assertSame(NameLengthUnit::Bytes, $windows->nameLengthUnit('Z:\\tv\\Show'));
        self::assertSame(NameLengthUnit::Utf16Units, $windows->nameLengthUnit('C:\\media\\tv'));
        self::assertSame(NameLengthUnit::Utf16Units, $windows->nameLengthUnit('\\\\?\\C:\\media\\tv'));
        self::assertSame(NameLengthUnit::Utf16Units, $windows->nameLengthUnit('C:/media/tv'));
        self::assertSame(NameLengthUnit::Bytes, $this->linux('/dev/sdb1 /media/disk ext4 rw 0 0')->nameLengthUnit('/media/disk/tv'));
        self::assertSame(NameLengthUnit::Bytes, $this->linux('//nas/films /media/smb cifs rw 0 0')->nameLengthUnit('/media/smb/films'));
    }

    private function linux(string ...$lines): NetworkShareLookup
    {
        $mounts = $this->createTemporaryDirectory('share-lookup') . '/mounts';
        file_put_contents($mounts, implode("\n", ['/dev/sda1 / ext4 rw 0 0', ...$lines]) . "\n");

        return new NetworkShareLookup(new MountTable($mounts), HostPlatform::Linux);
    }
}
