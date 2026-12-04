<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\MountTable;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The shared parse of `/proc/self/mounts`, asked the two questions its consumers ask:
 * which mount carries a path ({@see \App\Core\Files\DeviceIdentity}, to catch two bind
 * mounts of one filesystem that share a device number and still cannot be renamed across)
 * and what type it is ({@see \App\Core\Diagnostics\FilesystemTypeReader}, to refuse a database
 * directory on a network share).
 *
 * Fixture-driven: the development host is Windows and has no mount table at all, which is also why
 * `mountsPath` is a constructor parameter rather than a constant read in place.
 */
final class MountTableTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $mountsPath;

    protected function setUp(): void
    {
        $this->mountsPath = $this->createTemporaryDirectory('mounts') . '/mounts';
    }

    /**
     *  Longest prefix, not first match. `/` covers every path, so a first-match walk would
     * report the root filesystem for a library three mounts deep, which is the whole
     * question both consumers are asking.
     */
    public function testTheLongestMatchingMountPointWins(): void
    {
        $table = $this->table(
            '/dev/sda1 / ext4 rw 0 0',
            '/dev/sdb1 /mnt ext4 rw 0 0',
            '//nas/media /mnt/media cifs rw 0 0',
        );

        self::assertSame('/mnt/media', $table->mountPointFor('/mnt/media/Movies/Movie.mkv'));
        self::assertSame('cifs', $table->typeFor('/mnt/media/Movies/Movie.mkv'));
    }

    /**
     * The root names its own mount. Its canonical form is the empty string, which a blank
     * path shares, so the two are told apart before the walk rather than by it.
     */
    public function testTheRootIsCarriedByTheRootMountAndABlankPathByNone(): void
    {
        $table = $this->table(
            '/dev/sda1 / ext4 rw 0 0',
            '/dev/sdb1 /mnt ext4 rw 0 0',
        );

        self::assertSame('/', $table->mountPointFor('/'));
        self::assertSame('ext4', $table->typeFor('//'));
        self::assertSame(['/', 'ext4', '/dev/sda1'], $table->entryFor('/'));
        self::assertSame('/', MountTable::mountPointIn($table->lines(), '/'));
        self::assertNull($table->mountPointFor(''));
        self::assertNull($table->typeFor('  '));
        self::assertNull(MountTable::mountPointIn($table->lines(), ''));
    }

    /** Whole segments only: `/mnt/data` is not a prefix of `/mnt/database`. */
    public function testAMountPointOnlyMatchesWholePathSegments(): void
    {
        $table = $this->table(
            '/dev/sda1 / ext4 rw 0 0',
            '/dev/sdb1 /mnt/data ext4 rw 0 0',
        );

        self::assertSame('/', $table->mountPointFor('/mnt/database/library.db'));
    }

    /**
     * The case this exists for: two bind mounts of ONE filesystem. Nothing in the device
     * number distinguishes them, and `rename()` across them still fails with `EXDEV`.
     */
    public function testTwoBindMountsOfOneDeviceAreTwoMountPoints(): void
    {
        $table = $this->table(
            '/dev/sda1 / ext4 rw 0 0',
            '/dev/sda1 /data ext4 rw 0 0',
            '/dev/sda1 /media ext4 rw 0 0',
        );

        self::assertSame('/data', $table->mountPointFor('/data/trash/Movie.mkv'));
        self::assertSame('/media', $table->mountPointFor('/media/Movies/Movie.mkv'));
    }

    /** The kernel's octal escaping for a mount point with a space in it. */
    public function testAnEscapedSpaceInAMountPointIsDecoded(): void
    {
        $table = $this->table('//nas/media /mnt/My\040Media cifs rw 0 0');

        self::assertSame('/mnt/My Media', $table->mountPointFor('/mnt/My Media/Movies/Movie.mkv'));
    }

    /**
     * Null, never a guess. Every caller treats it as "carry on". The device rung keeps
     * its answer, and the filesystem-type preflight lets the boot proceed.
     */
    public function testAnUnreadableMountsFileAnswersNull(): void
    {
        $table = new MountTable($this->mountsPath . '-does-not-exist');

        self::assertSame([], $table->lines());
        self::assertNull($table->mountPointFor('/mnt/media'));
        self::assertNull($table->typeFor('/mnt/media'));
    }

    /** A path no line covers is unanswerable, not "the root filesystem". */
    public function testAPathNoMountCoversAnswersNull(): void
    {
        $table = $this->table('/dev/sdb1 /mnt/media ext4 rw 0 0');

        self::assertNull($table->mountPointFor('/srv/data'));
    }

    /**
     * An automount point holds two lines while its share is mounted, the automounter's first
     * and the share's after it. The share is the mount in use, so a volume read there names the
     * share, not `autofs:systemd-1`, which every automount on the host shares.
     */
    public function testTheLastOfSeveralMountsOnOnePointWins(): void
    {
        $table = $this->table(
            '/dev/sda1 / ext4 rw 0 0',
            'systemd-1 /mnt/nas autofs rw,relatime,fd=55,pgrp=1,timeout=0,minproto=5,maxproto=5,direct 0 0',
            '//nas.local/media /mnt/nas cifs rw,relatime,vers=3.1.1 0 0',
        );

        self::assertSame(['/mnt/nas', 'cifs', '//nas.local/media'], $table->entryFor('/mnt/nas/Movies/a.mkv'));
        self::assertSame('cifs', $table->typeFor('/mnt/nas/Movies/a.mkv'));
        self::assertSame('/mnt/nas', $table->mountPointFor('/mnt/nas/Movies/a.mkv'));
    }

    /** An idle automount point has the automounter's line alone, and that line answers. */
    public function testAnIdleAutomountPointAnswersAsAutofs(): void
    {
        $table = $this->table(
            '/dev/sda1 / ext4 rw 0 0',
            'systemd-1 /mnt/nas autofs rw,relatime,fd=55,pgrp=1,timeout=0,minproto=5,maxproto=5,direct 0 0',
        );

        self::assertSame('autofs', $table->typeFor('/mnt/nas/Movies/a.mkv'));
    }

    /** A truncated line is skipped rather than parsed into nonsense. */
    public function testALineWithTooFewFieldsIsSkipped(): void
    {
        $table = $this->table(
            'garbage',
            '/dev/sdb1 /mnt/media ext4 rw 0 0',
        );

        self::assertSame([['/mnt/media', 'ext4', '/dev/sdb1']], $table->lines());
    }

    /** A Mac's `mount` listing, as macOS 27 wrote it on 2026-11-11, with spaces left as they are. */
    public function testAMacMountListingIsReadWhenThereIsNoMountsFile(): void
    {
        $listing = implode("\n", [
            '/dev/disk3s1s1 on / (apfs, sealed, local, read-only, journaled)',
            'map auto_home on /System/Volumes/Data/home (autofs, automounted, nobrowse)',
            '//lab@nas/share2 on /Users/me/Films Library/share (smbfs, nodev, nosuid, mounted by me)',
            '//lab@nas/share1 on /Volumes/share1 (smbfs, nodev, nosuid, mounted by me)',
            'not a mount line',
            '',
        ]) . "\r\n";
        $table = new MountTable($this->mountsPath . '-does-not-exist', static fn(): string => $listing);

        self::assertSame([
            ['/', 'apfs', '/dev/disk3s1s1'],
            ['/System/Volumes/Data/home', 'autofs', 'map auto_home'],
            ['/Users/me/Films Library/share', 'smbfs', '//lab@nas/share2'],
            ['/Volumes/share1', 'smbfs', '//lab@nas/share1'],
        ], $table->lines());
        self::assertSame('/Users/me/Films Library/share', $table->mountPointFor('/Users/me/Films Library/share/Film (2006)/a.mkv'));
    }

    /** A mount point holding ` on ` and ` (` splits at the first and the last. */
    public function testAMacMountPointMayHoldTheListingsSeparators(): void
    {
        self::assertSame(
            [['/Volumes/Live on Stage (Disc 1)', 'msdos', '/dev/disk5s1']],
            MountTable::listingLines('/dev/disk5s1 on /Volumes/Live on Stage (Disc 1) (msdos, local, nodev, nosuid)'),
        );
    }

    /** A readable mounts file is the table, and the listing is never asked. */
    public function testAMountsFileWinsOverTheListing(): void
    {
        file_put_contents($this->mountsPath, "/dev/sdb1 /mnt/media ext4 rw 0 0\n");
        $table = new MountTable($this->mountsPath, static function (): string {
            self::fail('The listing was asked although the mounts file answered.');
        });

        self::assertSame([['/mnt/media', 'ext4', '/dev/sdb1']], $table->lines());
    }

    /** The entry is chosen from lines already held, by the longest mount point, with no symlink resolved. */
    public function testTheEntryInHeldLinesIsTheLongestCoveringMount(): void
    {
        $lines = $this->table(
            '/dev/sda1 / ext4 rw 0 0',
            'nas:/media /media nfs4 rw 0 0',
        )->lines();

        self::assertSame(['/media', 'nfs4', 'nas:/media'], MountTable::entryIn($lines, '/media/films/A Film (2000)'));
        self::assertSame(['/', 'ext4', '/dev/sda1'], MountTable::entryIn($lines, '/home'));
        self::assertNull(MountTable::entryIn($lines, ''));
    }

    private function table(string ...$lines): MountTable
    {
        file_put_contents($this->mountsPath, implode("\n", $lines) . "\n");

        return new MountTable($this->mountsPath);
    }
}
