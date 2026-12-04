<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\ConfiguredMounts;
use App\Core\Files\SystemdMountUnits;
use App\Core\Utils\PathNormalizer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Which configured mount covers a path while nothing is mounted on it.
 *
 * The points lie under a folder no drive has at its root, because each is asked of the disk. On
 * Windows `/mnt` names a folder of the working directory's drive, which resolves with its letter.
 */
final class ConfiguredMountsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string FSTAB = <<<'FSTAB'
        # /etc/fstab: static file system information.
        UUID=1234 / ext4 errors=remount-ro 0 1
        UUID=5678 none swap sw 0 0
        #//old/share /nowhere/old cifs soft 0 0
        //nas/media /nowhere/nas cifs credentials=/root/smb.cred,soft 0 0
        //nas/archive /nowhere/nas/archive cifs soft 0 0
        //nas/my\040films /nowhere/srv/my\040films cifs soft 0 0
        FSTAB;

    private function mounts(string $mounted): ConfiguredMounts
    {
        $fstab = $this->createTemporaryFile('fstab', 'fstab');
        file_put_contents($fstab, self::FSTAB . "\n");
        $mounts = $this->createTemporaryFile('mounts', 'mounts');
        file_put_contents($mounts, $mounted);

        // No unit or mask directory, so the host's own systemd units, such as the
        // `proc-fs-nfsd.mount` nfs-common installs, change no answer.
        return new ConfiguredMounts($fstab, $mounts, [], []);
    }

    public function testTheDeepestUnmountedConfiguredMountCoversThePath(): void
    {
        $none = $this->mounts("/dev/sda1 / ext4 rw 0 0\n");

        self::assertSame([
            '/nowhere/nas',
            '/nowhere/nas/archive',
            '/nowhere/srv/my films',
            null,
            null,
            null,
        ], [
            $none->unmountedCovering('/nowhere/nas/Films/.trash'),
            $none->unmountedCovering('/nowhere/nas/archive/Old/.trash'),
            $none->unmountedCovering('/nowhere/srv/my films/.trash'),
            $none->unmountedCovering('/nowhere/old/Films/.trash'),
            $none->unmountedCovering('/home/me/Videos/.trash'),
            $none->unmountedCovering('/nowhere/nasty/.trash'),
        ]);
    }

    public function testAMountedShareCoversNothing(): void
    {
        $mounted = $this->mounts("/dev/sda1 / ext4 rw 0 0\n//nas/media /nowhere/nas cifs rw 0 0\n");

        self::assertSame([null, '/nowhere/nas/archive'], [
            $mounted->unmountedCovering('/nowhere/nas/Films/.trash'),
            $mounted->unmountedCovering('/nowhere/nas/archive/Old/.trash'),
        ]);
    }

    public function testAHostWithNoFstabAnswersNull(): void
    {
        self::assertNull((new ConfiguredMounts('/nonexistent/fstab', '/nonexistent/mounts'))->unmountedCovering('/nowhere/nas/.trash'));
    }

    /**
     * A Mac can carry an fstab, which its automounter reads, but has no mount table to say
     * what is mounted. Calling every entry unmounted there would keep files that are gone.
     */
    public function testAnFstabWithNoMountTableAnswersNothing(): void
    {
        $fstab = $this->createTemporaryFile('fstab', 'fstab');
        file_put_contents($fstab, self::FSTAB . "\n");
        $mounts = new ConfiguredMounts($fstab, $fstab . '.no-such-mounts');

        self::assertSame([], $mounts->unmountedPoints());
        self::assertNull($mounts->unmountedCovering('/nowhere/nas/Films/.trash'));
    }

    /** The points are read once, for a caller that asks about many paths. */
    public function testUnmountedPointsListsEveryConfiguredMountNothingIsOn(): void
    {
        $points = $this->mounts("/dev/sda1 / ext4 rw 0 0\n//nas/media /nowhere/nas cifs rw 0 0\n")->unmountedPoints();

        self::assertSame(['/nowhere/nas/archive', '/nowhere/srv/my films'], $points);
        self::assertSame('/nowhere/nas/archive', ConfiguredMounts::deepestCovering($points, '/nowhere/nas/archive/Old/a.mkv'));
        self::assertNull(ConfiguredMounts::deepestCovering($points, '/nowhere/nas/Films/a.mkv'));
    }

    /**
     * Asked about some paths, only the points holding one of them are asked of the disk, so a
     * point under a silent share holds no scan of another library.
     */
    public function testUnmountedPointsForPathsKeepsOnlyThePointsHoldingThem(): void
    {
        $mounts = $this->mounts("/dev/sda1 / ext4 rw 0 0
//nas/media /nowhere/nas cifs rw 0 0
");

        self::assertSame(['/nowhere/nas/archive'], $mounts->unmountedPoints(['/nowhere/nas/archive/Old', '/home/me/Videos']));
        self::assertSame(['/nowhere/srv/my films'], $mounts->unmountedPoints(['/nowhere/srv/my films']));
        self::assertSame([], $mounts->unmountedPoints(['/home/me/Videos', '/nowhere/srv']));
        self::assertSame([], $mounts->unmountedPoints([]));
    }

    /**
     * systemd's automount line stands alone while its share is away, and the share's own line
     * follows it once mounted, as `/proc/self/mounts` read on Debian 13 on 2026-11-11.
     */
    public function testAnAutomountPointIsIdleUntilAShareIsMountedOnIt(): void
    {
        $idle = $this->mounts("/dev/sda1 / ext4 rw 0 0\nsystemd-1 /nowhere/auto autofs rw,relatime,fd=60,direct 0 0\n");
        $mounted = $this->mounts("/dev/sda1 / ext4 rw 0 0\nsystemd-1 /nowhere/auto autofs rw,relatime,fd=60,direct 0 0\n"
            . "//nas/share1 /nowhere/auto cifs rw,relatime 0 0\n");

        self::assertSame('/nowhere/auto', $idle->idleAutomountCovering('/nowhere/auto/Films'));
        self::assertSame('/nowhere/auto', $idle->idleAutomountCovering('/nowhere/auto'));
        self::assertNull($idle->idleAutomountCovering('/nowhere/autos/Films'));
        self::assertNull($idle->idleAutomountCovering('/home/me/Videos'));
        self::assertNull($mounted->idleAutomountCovering('/nowhere/auto/Films'));
        self::assertSame(['/nowhere/auto'], $idle->automountPoints());
        self::assertSame(['/nowhere/auto'], $mounted->automountPoints());
    }

    /**
     * The autofs daemon's indirect map mounts each key below its point, so a path is idle only
     * while no share is mounted on its own key.
     */
    public function testAnIndirectMapIsIdleOnlyForAKeyWithNothingMounted(): void
    {
        $mounts = $this->mounts("/dev/sda1 / ext4 rw 0 0\n/etc/auto.misc /misc autofs rw,indirect 0 0\n"
            . "nas:/export/films /misc/films nfs4 rw 0 0\n");

        self::assertNull($mounts->idleAutomountCovering('/misc/films/Film (2020)'));
        self::assertSame('/misc', $mounts->idleAutomountCovering('/misc/shows/Show'));
    }

    /**
     * A systemd `.mount` unit configures a mount point as an fstab line does, so a share it
     * mounts is known before any scan has seen it mounted. The unit is named for the reader,
     * unless fstab names the same point.
     */
    public function testAMountUnitConfiguresAMountPointAsFstabDoes(): void
    {
        $units = $this->createTemporaryDirectory('units');
        file_put_contents($units . '/nowhere-srv-media-unit.mount', "[Mount]\nWhat=nas:/u\nWhere=/nowhere/srv/media/Unit Film\nType=nfs4\n");
        file_put_contents($units . '/nowhere-nas.mount', "[Mount]\nWhat=//nas/media\nWhere=/nowhere/nas\nType=cifs\n");
        $fstab = $this->createTemporaryFile('fstab', 'fstab');
        file_put_contents($fstab, self::FSTAB . "\n");
        $table = $this->createTemporaryFile('mounts', 'mounts');
        file_put_contents($table, "/dev/sda1 / ext4 rw 0 0\n");
        $mounts = new ConfiguredMounts($fstab, $table, [$units], []);

        self::assertSame(['/nowhere/srv/media/Unit Film'], $mounts->unmountedPoints(['/nowhere/srv/media/Unit Film/a.mkv']));
        self::assertSame(['/nowhere/nas'], $mounts->unmountedPoints(['/nowhere/nas/Films']), 'one point, though fstab and a unit both name it');
        self::assertSame($units . '/nowhere-srv-media-unit.mount', $mounts->mountUnitAt('/nowhere/srv/media/Unit Film'));
        self::assertNull($mounts->mountUnitAt('/nowhere/nas'));
        self::assertSame(['/nowhere/srv/media/Unit Film'], (new ConfiguredMounts('/nonexistent/fstab', $table, [$units], []))->unmountedPoints(['/nowhere/srv/media/Unit Film']));
    }

    /**
     * A unit masked by the name of an fstab line hides that line, because systemd then mounts
     * nothing there, so its folder is not read as a share.
     */
    public function testAnFstabLineAMaskedUnitHidesConfiguresNothing(): void
    {
        $masks = $this->createTemporaryDirectory('masks');
        file_put_contents($masks . '/nowhere-nas.mount', '');
        $fstab = $this->createTemporaryFile('fstab', 'fstab');
        file_put_contents($fstab, self::FSTAB . "
");
        $table = $this->createTemporaryFile('mounts', 'mounts');
        file_put_contents($table, "/dev/sda1 / ext4 rw 0 0
");
        $mounts = new ConfiguredMounts($fstab, $table, [], [$masks]);

        self::assertSame(
            [[], '/nowhere/nas/archive', ['/nowhere/srv/my films']],
            [$mounts->unmountedPoints(['/nowhere/nas/Films']), $mounts->unmountedCovering('/nowhere/nas/archive/Old'), $mounts->unmountedPoints(['/nowhere/srv/my films/a.mkv'])],
        );
    }

    /**
     * systemd names the unit of an fstab line for its mount point with the symlinks resolved,
     * so only a mask of that name hides the line. A mask spelled from the line's own path
     * leaves systemd mounting there, and the line still counts. Windows cannot hold a unit name
     * that spells a drive letter's colon.
     */
    #[\PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily('Linux')]
    public function testAMaskHidesAnFstabLineOnlyByTheNameOfItsResolvedPoint(): void
    {
        $root = $this->createTemporaryDirectory('linked');
        mkdir($root . '/real/x', 0777, true);
        if (!@symlink($root . '/real', $root . '/link')) {
            self::markTestSkipped('This account cannot create a symlink.');
        }
        $point = PathNormalizer::normalize($root) . '/link/x';
        $resolved = PathNormalizer::normalize((string) realpath($root . '/real/x'));
        $fstab = $this->createTemporaryFile('fstab', 'fstab');
        file_put_contents($fstab, 'tmpfs ' . str_replace(' ', '\040', $point) . " tmpfs noauto 0 0\n");
        $table = $this->createTemporaryFile('mounts', 'mounts');
        file_put_contents($table, "/dev/sda1 / ext4 rw 0 0\n");
        $masks = $this->createTemporaryDirectory('masks');
        $mounts = new ConfiguredMounts($fstab, $table, [], [$masks]);

        $answers = [];
        foreach ([$point, $resolved] as $maskedName) {
            array_map('unlink', glob($masks . '/*') ?: []);
            file_put_contents($masks . '/' . SystemdMountUnits::unitNameOf($maskedName), '');
            $answers[] = [$mounts->unmountedPoints([$point . '/a.mkv']), $mounts->mountUnitAt($point)];
        }

        self::assertSame([[[$point], null], [[], null]], $answers);
    }

    /** A host with no mount table, such as Windows or a Mac, has no automount to ask. */
    public function testAHostWithNoMountTableHasNoAutomount(): void
    {
        $mounts = new ConfiguredMounts('/nonexistent/fstab', '/nonexistent/mounts');

        self::assertNull($mounts->idleAutomountCovering('/nowhere/auto/Films'));
        self::assertSame([], $mounts->automountPoints());
    }
}
