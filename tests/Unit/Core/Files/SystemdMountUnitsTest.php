<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\SystemdMountUnits;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** The mount points systemd `.mount` unit files configure, read from their files. */
final class SystemdMountUnitsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** The unit session 19 mounted inside a library on Debian 13, with the path systemd escapes in its name. */
    private const string UNIT = <<<'UNIT'
        # A share inside the films library.
        [Unit]
        Description=Unit Film share
        Where=/not/this/section

        [Mount]
        What=nas:/srv/share1/Unit Film (2001)
        Where=/srv/media/movies/Unit Film (2001)
        Type=NFS4
        Options=soft,timeo=50

        [Install]
        WantedBy=multi-user.target
        UNIT;

    public function testAUnitNamesItsMountPointAndType(): void
    {
        $unit = $this->createTemporaryFile('unit', 'mount');
        file_put_contents($unit, self::UNIT);

        self::assertSame(['/srv/media/movies/Unit Film (2001)', 'nfs4'], SystemdMountUnits::parse($unit));
    }

    /** A masked unit links to `/dev/null`, and a unit with no absolute `Where=` names nothing. */
    public function testAMaskedOrPointlessUnitNamesNothing(): void
    {
        $empty = $this->createTemporaryFile('masked', 'mount');
        file_put_contents($empty, '');
        $relative = $this->createTemporaryFile('relative', 'mount');
        file_put_contents($relative, "[Mount]\nWhat=nas:/x\nWhere=media/x\n");

        self::assertNull(SystemdMountUnits::parse($empty));
        self::assertNull(SystemdMountUnits::parse($relative));
        self::assertNull(SystemdMountUnits::parse($empty . '.missing'));
    }

    /**
     * Every `.mount` file in the directories is read, other units are not, and the first
     * directory naming a point wins, as in systemd's search order.
     */
    public function testTheDirectoriesAreReadInOrder(): void
    {
        $admin = $this->createTemporaryDirectory('etc-units');
        $vendor = $this->createTemporaryDirectory('lib-units');
        file_put_contents($admin . '/srv-media-a.mount', "[Mount]\nWhere=/srv/media/a\nType=cifs\n");
        file_put_contents($vendor . '/srv-media-a.mount', "[Mount]\nWhere=/srv/media/a\nType=nfs\n");
        file_put_contents($vendor . '/srv-media-b.mount', "[Mount]\nWhere=/srv/media/b\nType=nfs\n");
        file_put_contents($vendor . '/srv-media-b.automount', "[Automount]\nWhere=/srv/media/c\n");

        self::assertSame([
            ['/srv/media/a', 'cifs', $admin . '/srv-media-a.mount'],
            ['/srv/media/b', 'nfs', $vendor . '/srv-media-b.mount'],
        ], SystemdMountUnits::lines([$admin, $vendor, $admin . '/missing']));
    }

    /**
     * A unit masked in an earlier directory hides the unit of the same name in a later one, as
     * `systemctl mask` does to a packaged unit, so its folder is not read as a share.
     */
    public function testAMaskedUnitHidesTheSameUnitInALaterDirectory(): void
    {
        $admin = $this->createTemporaryDirectory('etc-units');
        $vendor = $this->createTemporaryDirectory('lib-units');
        file_put_contents($admin . '/tmp.mount', '');
        file_put_contents($vendor . '/tmp.mount', "[Mount]
What=tmpfs
Where=/tmp
Type=tmpfs
");
        file_put_contents($vendor . '/srv-media-b.mount', "[Mount]
Where=/srv/media/b
Type=nfs
");

        self::assertSame(
            [['/srv/media/b', 'nfs', $vendor . '/srv-media-b.mount']],
            SystemdMountUnits::lines([$admin, $vendor]),
        );
    }

    /** A unit's name spells its mount point as `systemd-escape --path --suffix=mount` did with systemd 257. */
    public function testAUnitNameSpellsThePointAsSystemdEscapesIt(): void
    {
        $points = [
            '/srv/y' => 'srv-y.mount',
            '/' => '-.mount',
            '/mnt/nas media/Films (2001)' => 'mnt-nas\x20media-Films\x20\x282001\x29.mount',
            '/srv/my-share' => 'srv-my\x2dshare.mount',
            '/srv/.hidden/x' => 'srv-.hidden-x.mount',
            '/srv//double/' => 'srv-double.mount',
            "/mnt/\u{dc}n\u{ef}code/\u{df}" => 'mnt-\xc3\x9cn\xc3\xafcode-\xc3\x9f.mount',
            '/srv/a\b' => 'srv-a\x5cb.mount',
            "/srv/tab\tx" => 'srv-tab\x09x.mount',
            '/srv/x:y_z.w' => 'srv-x:y_z.w.mount',
            '/srv/./dot' => 'srv-dot.mount',
            '/.dot' => '\x2edot.mount',
        ];

        self::assertSame($points, array_map(SystemdMountUnits::unitNameOf(...), array_combine(array_keys($points), array_keys($points))));
    }

    /**
     * A unit masks its point when the first file of its name is empty, as `systemctl mask`
     * leaves it. A real unit in an earlier directory wins over a mask in a later one.
     */
    public function testTheFirstFileOfAUnitsNameDecidesWhetherItIsMasked(): void
    {
        $admin = $this->createTemporaryDirectory('etc-units');
        $runtime = $this->createTemporaryDirectory('run-units');
        file_put_contents($admin . '/mnt-nas.mount', '');
        file_put_contents($runtime . '/srv-films.mount', '');
        file_put_contents($admin . '/srv-kept.mount', "[Mount]\nWhere=/srv/kept\n");
        file_put_contents($runtime . '/srv-kept.mount', '');

        self::assertSame(
            [true, true, false, false],
            array_map(
                static fn(string $point): bool => SystemdMountUnits::masks($point, [$admin, $runtime]),
                ['/mnt/nas', '/srv/films', '/srv/kept', '/srv/other'],
            ),
        );
    }
}
