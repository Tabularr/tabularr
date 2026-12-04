<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\BindMounts;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A folder bind-mounted a second time is answered with the path the whole filesystem shows it at,
 * read from a `/proc/self/mountinfo` written as the kernel writes it, spaces escaped.
 */
final class BindMountsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private BindMounts $mounts;

    protected function setUp(): void
    {
        $file = $this->createTemporaryDirectory('bind-mounts') . '/mountinfo';
        file_put_contents($file, implode("\n", [
            '22 1 8:1 / / rw,relatime shared:1 - ext4 /dev/sda1 rw',
            '30 22 8:1 /media/TV/Show\\040A\\040(2010) /media/TV/A\\040Mirror\\040(2011) rw,relatime shared:1 - ext4 /dev/sda1 rw',
            '32 22 8:1 /media/TV/Show\\040A\\040(2010) /media/TV/Z\\040Mirror\\040(2011) rw,relatime shared:1 - ext4 /dev/sda1 rw',
            '40 22 8:17 / /mnt/nas rw - nfs nas:/export rw',
            '',
        ]));
        $this->mounts = new BindMounts($file);
    }

    public function testABindMountedFolderIsAnsweredWithItsWholePath(): void
    {
        self::assertSame('/media/TV/Show A (2010)/Season 01', $this->mounts->otherPathOf('/media/TV/A Mirror (2011)/Season 01'));
        self::assertSame('/media/TV/Show A (2010)', $this->mounts->otherPathOf('/media/TV/Z Mirror (2011)'), 'A second bind answers the original, not the first bind.');
    }

    public function testAFolderNoBindMountShowsHasNoOtherPath(): void
    {
        self::assertNull($this->mounts->otherPathOf('/media/TV/Show A (2010)'));
        self::assertNull($this->mounts->otherPathOf('/mnt/nas/TV'));
    }

    public function testAHostWithoutTheTableHasNoBindMounts(): void
    {
        self::assertNull((new BindMounts('/nonexistent/mountinfo'))->otherPathOf('/media/TV/A Mirror (2011)'));
    }
}
