<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\FileStamp;
use App\Core\Files\MountTable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\AttributeCachingMount;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Pins the one rule for whether a file is still the one that was read. */
final class FileStampTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @return array<string, array{FileStamp|null, string}> */
    public static function changes(): array
    {
        return [
            'the same file' => [new FileStamp(100, 1000, 7), ''],
            'gone' => [null, 'it is gone'],
            'another size' => [new FileStamp(101, 1000, 7), 'it was 100 bytes and is 101 now'],
            'another time' => [new FileStamp(100, 1001, 7), 'its modified time changed'],
            'another file of the same size and time' => [new FileStamp(100, 1000, 8), 'another file has its name now'],
            'a filesystem that numbers no files' => [new FileStamp(100, 1000, null), ''],
        ];
    }

    #[DataProvider('changes')]
    public function testItNamesWhatChanged(?FileStamp $now, string $change): void
    {
        $before = new FileStamp(100, 1000, 7);

        self::assertSame([$change, $change === ''], [$before->changeIn($now), $before->matches($now)]);
    }

    public function testAStampKeptWithoutAnIdentityComparesSizeAndTime(): void
    {
        self::assertSame([true, false], [
            (new FileStamp(5, 9))->matches(new FileStamp(5, 9, 123)),
            (new FileStamp(5, 9))->matches(new FileStamp(5, 10, 123)),
        ]);
    }

    /**
     * A mount that answers `stat()` from its cache still shows a file another computer deleted,
     * and a stamp read through an open of the file asks the server, which says it is gone.
     */
    public function testAStampReadThroughAnOpenSeesAFileAnotherComputerDeleted(): void
    {
        $real = $this->createTemporaryDirectory('file-stamp-opened') . '/a.srt';
        file_put_contents($real, 'text');
        AttributeCachingMount::register();
        try {
            $path = AttributeCachingMount::path($real);
            $before = FileStamp::ofOpened($path);
            self::assertNotNull($before);
            self::assertTrue($before->matches(FileStamp::of($path)));
            unlink($real);

            self::assertNotNull(FileStamp::of($path), 'The cache still shows the file.');
            self::assertNull(FileStamp::ofOpened($path));
        } finally {
            AttributeCachingMount::unregister();
        }
    }

    public function testItReadsAFileAndNothingElse(): void
    {
        $root = $this->createTemporaryDirectory('file-stamp');
        file_put_contents($root . '/a.mkv', 'abc');
        touch($root . '/a.mkv', 1_700_000_000);

        $stamp = FileStamp::of($root . '/a.mkv');
        $handle = fopen($root . '/a.mkv', 'rb');
        self::assertIsResource($handle);
        $fromHandle = FileStamp::ofHandle($handle);
        fclose($handle);

        self::assertNotNull($stamp);
        self::assertSame([3, 1_700_000_000, true], [$stamp->size, $stamp->mtime, $stamp->matches($fromHandle)]);
        self::assertNull(FileStamp::of($root));
        self::assertNull(FileStamp::of($root . '/missing.mkv'));
    }

    /**
     * A CIFS mount without server inode numbers numbers each file itself, and gives a file a new
     * number when the file drops out of the cache, which the guest measured as 148 and then 201
     * for one unchanged file. A stamp read there has no identity, so the same file, read before
     * and after, is still the same file, and a change of size or time still shows.
     *
     * @return iterable<string, array{string, bool}>
     */
    public static function mountsAndWhetherTheirNumbersLast(): iterable
    {
        yield 'CIFS mounted with noserverino' => ['//nas/media %s cifs rw,relatime,vers=3.1.1,soft,nounix,mapposix,actimeo=1 0 0', false];
        yield 'SMB 3 mounted with noserverino' => ['//nas/media %s smb3 rw,relatime,vers=3.1.1,nounix 0 0', false];
        yield 'CIFS with server inode numbers' => ['//nas/media %s cifs rw,relatime,vers=3.1.1,soft,nounix,serverino,mapposix 0 0', true];
        // A FUSE file system such as sshfs, rclone, or a desktop's gvfs numbers each file itself
        // unless it passes numbers through, and sshfs gave an unchanged file a new number at each
        // drop of the cache, 90 numbers in one run of Fix Audio Sync Delay on a Debian 13 guest.
        yield 'sshfs' => ['lab@nas:/media %s fuse.sshfs rw,nosuid,nodev,relatime,user_id=0,group_id=0,allow_other 0 0', false];
        yield 'rclone' => ['nas: %s fuse.rclone rw,nosuid,nodev,relatime,user_id=1000,group_id=1000 0 0', false];
        yield 'a FUSE mount without a subtype' => ['nas %s fuse rw,nosuid,nodev,relatime,user_id=0,group_id=0 0 0', false];
        // A FUSE driver of a disk, such as NTFS-3G, numbers each file by its place on the disk.
        yield 'NTFS-3G' => ['/dev/sdc1 %s fuseblk rw,relatime,user_id=0,group_id=0,allow_other,blksize=4096 0 0', true];
        yield 'NFS' => ['nas:/media %s nfs4 rw,relatime,vers=4.2,hard 0 0', true];
        yield 'ext4' => ['/dev/sdb1 %s ext4 rw,noatime 0 0', true];
    }

    #[DataProvider('mountsAndWhetherTheirNumbersLast')]
    public function testAStampOnAMountWhoseNumbersDoNotLastHasNoIdentity(string $mountLine, bool $lasts): void
    {
        $root = $this->createTemporaryDirectory('file-stamp-mount');
        file_put_contents($root . '/a.mkv', 'abc');
        $mounts = $this->mountTable($root, sprintf($mountLine, $root));

        $stamp = FileStamp::of($root . '/a.mkv', $mounts);
        $handle = fopen($root . '/a.mkv', 'rb');
        self::assertIsResource($handle);
        $fromHandle = FileStamp::ofHandle($handle, $mounts);
        fclose($handle);
        $plain = FileStamp::of($root . '/a.mkv', $this->mountTable($root, '/dev/sda1 / ext4 rw 0 0'));
        self::assertNotNull($plain);
        if ($plain->identity === null) {
            self::markTestSkipped('This file system numbers no files, so there is no identity to leave out.');
        }

        self::assertSame(
            [$lasts, $lasts],
            [$stamp?->identity !== null, $fromHandle?->identity !== null],
        );
    }

    /**
     * The kernel turns a CIFS mount's server inode numbers off while it is mounted when a
     * server answers with numbers it cannot use, and the file read before then has another
     * number afterwards. The stamp read afterwards has no identity, so a task that read the file
     * before still installs its fixed file, and a file of another size is still refused.
     */
    public function testAFileReadBeforeTheKernelTurnedServerNumbersOffIsStillTheSameFile(): void
    {
        $root = $this->createTemporaryDirectory('file-stamp-kernel');
        file_put_contents($root . '/a.mkv', 'abc');
        $withServerNumbers = FileStamp::of($root . '/a.mkv', $this->mountTable($root, '//nas/media ' . $root . ' cifs rw,serverino 0 0'));
        self::assertNotNull($withServerNumbers);
        if ($withServerNumbers->identity === null) {
            self::markTestSkipped('This file system numbers no files, so there is no identity to leave out.');
        }
        // The stamp a task read while the server's number stood, which the client's own number replaces.
        $readBefore = new FileStamp($withServerNumbers->size, $withServerNumbers->mtime, $withServerNumbers->identity + 53);

        $after = FileStamp::of($root . '/a.mkv', $this->mountTable($root, '//nas/media ' . $root . ' cifs rw,nounix 0 0'));
        file_put_contents($root . '/a.mkv', 'abcd');
        $grown = FileStamp::of($root . '/a.mkv', $this->mountTable($root, '//nas/media ' . $root . ' cifs rw,nounix 0 0'));

        self::assertSame(
            ['another file has its name now', '', 'it was 3 bytes and is 4 now'],
            [$readBefore->changeIn($withServerNumbers), $readBefore->changeIn($after), $readBefore->changeIn($grown)],
        );
    }

    /**
     * On a mount whose file numbers do not last, another file that takes the name with the same
     * size and the same modified time is told apart by its edge hash, which the stamp reads
     * there. On guest 738 such a file kept its size, its modified time, and its change time on a
     * noserverino CIFS mount and over sshfs, and the stamp took it for the file a task read.
     */
    #[DataProvider('mountsAndWhetherTheirNumbersLast')]
    public function testAnotherFileOfTheSameSizeAndTimeIsToldApartWhereNumbersDoNotLast(string $mountLine, bool $lasts): void
    {
        $root = $this->createTemporaryDirectory('file-stamp-edges');
        $path = $root . '/a.mkv';
        file_put_contents($path, str_repeat('a', 200_000));
        touch($path, 1_700_000_000);
        $mounts = $this->mountTable($root, sprintf($mountLine, $root));
        $read = FileStamp::of($path, $mounts);
        self::assertNotNull($read);

        $unchanged = FileStamp::of($path, $mounts);
        file_put_contents($path . '.new', str_repeat('a', 100_000) . str_repeat('b', 100_000));
        touch($path . '.new', 1_700_000_000);
        if (!@rename($path . '.new', $path)) {
            unlink($path);
            rename($path . '.new', $path);
        }
        $handle = fopen($path, 'rb');
        self::assertIsResource($handle);
        fseek($handle, 7);
        $replacedFromHandle = FileStamp::ofHandle($handle, $mounts);
        $position = ftell($handle);
        fclose($handle);
        $replaced = FileStamp::of($path, $mounts);
        if ($lasts && $read->identity === null) {
            self::markTestSkipped('This file system numbers no files, so a replacement shows nowhere but in its contents.');
        }

        self::assertSame('', $read->changeIn($unchanged), 'The same file is still the file read.');
        self::assertSame('another file has its name now', $read->changeIn($replaced));
        self::assertSame('another file has its name now', $read->changeIn($replacedFromHandle));
        self::assertSame(7, $position, 'Reading the stamp of an open file leaves its position where it was.');
        self::assertSame(!$lasts, $read->edges !== null, 'The edges are read only where the numbers do not last.');
    }

    /**
     * A caller that compares only the size, the modified time, or whether the file is there
     * reads the stamp without the edges, which cost 0.31 s a stamp at 20 Mbit/s on a noserverino
     * CIFS mount, measured on Debian 13 on 2026-12-03, because the client read about 740 KB
     * ahead for the 128 KB. The stamp keeps its size, its time, and its identity where the numbers last.
     */
    #[DataProvider('mountsAndWhetherTheirNumbersLast')]
    public function testAStampReadWithoutEdgesReadsNoEdgesOnAnyMount(string $mountLine, bool $lasts): void
    {
        $root = $this->createTemporaryDirectory('file-stamp-no-edges');
        $path = $root . '/a.mkv';
        file_put_contents($path, str_repeat('a', 200_000));
        $mounts = $this->mountTable($root, sprintf($mountLine, $root));
        $full = FileStamp::of($path, $mounts);
        self::assertNotNull($full);

        $bare = FileStamp::ofWithoutEdges($path, $mounts);

        self::assertNotNull($bare);
        self::assertSame([200_000, $full->mtime, $full->identity, null], [$bare->size, $bare->mtime, $bare->identity, $bare->edges]);
        self::assertSame('', $full->changeIn($bare), 'A stamp without edges still matches the stamp with them.');
        self::assertNull(FileStamp::ofWithoutEdges($root, $mounts));
        self::assertNull(FileStamp::ofWithoutEdges($root . '/missing.mkv', $mounts));
    }

    private function mountTable(string $root, string $line): MountTable
    {
        $path = dirname($root) . '/' . basename($root) . '.mounts';
        file_put_contents($path, '/dev/sda1 / ext4 rw 0 0' . "
" . $line . "
");

        return new MountTable($path);
    }
}
