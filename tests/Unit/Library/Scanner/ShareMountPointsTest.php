<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Core\Files\ConfiguredMounts;
use App\Core\Files\MountTable;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Scanner\ShareMountPoints;
use App\Library\ValueObjects\LostRootReason;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Files\InMemoryMountPointRecord;
use Tests\Support\Files\InProcessDiskQuestions;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Where a share belongs inside a library and nothing is mounted: an fstab line, a mount an
 * earlier scan saw that is now an empty folder, and an automount the walk could not mount.
 */
final class ShareMountPointsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $library = '';

    protected function setUp(): void
    {
        $base = $this->createTemporaryDirectory('share-mounts');
        $this->library = PathNormalizer::normalize((realpath($base) ?: $base) . '/Films');
        mkdir($this->library);
    }

    /**
     * A scan records each mount in a library path that its roots reach, the library path itself
     * included, by the line on top, and leaves a mount outside every library and one in a folder
     * the run does not reach.
     */
    public function testAScanRecordsTheMountsInsideALibraryItsRootsReach(): void
    {
        $record = new InMemoryMountPointRecord();
        $other = PathNormalizer::normalize(dirname($this->library) . '/Shows');
        $shares = $this->shares($record, $this->table([
            "/dev/sda1 / ext4 rw 0 0",
            "nas:/films {$this->escaped($this->library)} nfs4 rw 0 0",
            "nas:/a {$this->escaped($this->library . '/Hand Film (2000)')} nfs4 rw 0 0",
            "systemd-1 {$this->escaped($this->library . '/Auto Film (2002)')} autofs rw 0 0",
            "nas:/b {$this->escaped($this->library . '/Auto Film (2002)')} nfs4 rw 0 0",
            "nas:/c {$this->escaped($other . '/Nested')} nfs4 rw 0 0",
            "nas:/d /mnt/elsewhere nfs4 rw 0 0",
        ]));

        $written = $shares->recordSeen([$this->library], [$this->libraryOf($this->library), $this->libraryOf($other)]);

        self::assertSame(3, $written->getValue());
        self::assertSame([
            $this->library => ['nfs4', 'nas:/films'],
            $this->library . '/Hand Film (2000)' => ['nfs4', 'nas:/a'],
            $this->library . '/Auto Film (2002)' => ['nfs4', 'nas:/b'],
        ], $record->rows);
    }

    /**
     * A share mounted by hand above a library's path, such as `//nas/media` on `~/mnt/smb` for a
     * library at `~/mnt/smb/Films`, is recorded too, because once it unmounts it leaves an empty
     * folder above a missing library folder, which otherwise reads as a folder renamed or
     * misspelled. A local disk above a library, and the root filesystem, are not recorded.
     */
    public function testAShareMountedAboveALibraryIsRecordedAndReadAsAwayOnceItUnmounts(): void
    {
        $point = PathNormalizer::normalize(dirname($this->library) . '/smb');
        mkdir($point);
        $library = $point . '/Films';
        $record = new InMemoryMountPointRecord();
        $mounted = $this->table([
            '/dev/sda1 / ext4 rw 0 0',
            "/dev/sdb1 {$this->escaped(dirname($this->library))} ext4 rw 0 0",
            "//nas/media {$this->escaped($point)} cifs rw 0 0",
        ]);

        $written = $this->shares($record, $mounted)->recordSeen([$library], [$this->libraryOf($library)]);

        self::assertTrue($written->isSuccess(), $written->getMessage());
        self::assertSame(1, $written->getValue());
        self::assertSame([$point => ['cifs', '//nas/media']], $record->rows);

        $unmounted = $this->table(['/dev/sda1 / ext4 rw 0 0', "/dev/sdb1 {$this->escaped(dirname($this->library))} ext4 rw 0 0"]);
        self::assertSame(
            [$point => LostRootReason::RecordedUnmounted],
            $this->shares(new InMemoryMountPointRecord([$point]), $unmounted)->unmountedHolding([$library], false),
        );
    }

    /** A targeted scan of a folder inside a mount records the mount that holds it. */
    public function testAScanOfAFolderInsideAMountRecordsThatMount(): void
    {
        $record = new InMemoryMountPointRecord();
        $point = $this->library . '/Hand Film (2000)';
        $shares = $this->shares($record, $this->table(["nas:/a {$this->escaped($point)} nfs4 rw 0 0"]));

        $written = $shares->recordSeen([$point . '/Extras'], [$this->libraryOf($this->library)]);

        self::assertSame(1, $written->getValue());
        self::assertSame([$point], array_keys($record->rows));
    }

    /**
     * A recorded mount point that is an empty folder with nothing mounted on it is a share
     * that is away, and only for the paths it holds.
     */
    public function testARecordedEmptyFolderIsAShareThatIsAway(): void
    {
        $point = $this->library . '/Hand Film (2000)';
        mkdir($point);
        $shares = $this->shares(new InMemoryMountPointRecord([$point]), $this->table(['/dev/sda1 / ext4 rw 0 0']));

        self::assertSame(
            [$point => LostRootReason::RecordedUnmounted],
            $shares->unmountedHolding([$point . '/Film part1.mkv', $this->library . '/Other.mkv'], false),
        );
        self::assertSame([], $shares->unmountedHolding([$this->library . '/Other.mkv'], false));
    }

    /**
     * A recorded folder that holds three quarters of its indexed files is a folder again, as an
     * fstab point is, so its files reconcile as usual and a real removal there is marked.
     */
    public function testARecordedFolderThatHoldsItsIndexedFilesIsAFolderAgain(): void
    {
        $point = $this->library . '/Hand Film (2000)';
        mkdir($point);
        $indexed = [];
        foreach (['a', 'b', 'c', 'd'] as $name) {
            $indexed[] = $point . '/' . $name . '.mkv';
        }
        foreach (array_slice($indexed, 0, 3) as $file) {
            file_put_contents($file, 'x');
        }
        $shares = $this->sharesIndexing(new InMemoryMountPointRecord([$point]), $this->table(['/dev/sda1 / ext4 rw 0 0']), $indexed);

        self::assertSame([], $shares->unmountedHolding([$point . '/a.mkv', $point . '/d.mkv'], true));
    }

    /**
     * A recorded folder that lists entries but not its indexed files is a share that is away.
     * On a lab guest a share mounted by hand was unmounted with a show folder written into the
     * bare mount point, and the next scan marked all 18 of its files missing and indexed the
     * stray folder as a new title.
     */
    public function testARecordedFolderWithAStrayFolderButNotItsFilesIsAway(): void
    {
        $point = $this->library . '/Hand Film (2000)';
        mkdir($point . '/Stray Show', 0777, true);
        file_put_contents($point . '/Stray Show/Stray Show - S01E01.mkv', 'x');
        $shares = $this->sharesIndexing(
            new InMemoryMountPointRecord([$point]),
            $this->table(['/dev/sda1 / ext4 rw 0 0']),
            [$point . '/Show A/a.mkv', $point . '/Show B/b.mkv'],
        );

        self::assertSame([$point => LostRootReason::RecordedUnmounted], $shares->unmountedHolding([$point], false));
    }

    /**
     * A library path that is itself a mount point, recorded while mounted, reads as away once
     * it is unmounted with a stray folder left in it, and as mounted again once it is mounted.
     */
    public function testALibraryPathThatIsItsOwnMountPointIsRecordedAndReadAsAwayWhenUnmounted(): void
    {
        $record = new InMemoryMountPointRecord();
        $library = [$this->libraryOf($this->library)];
        $mounted = $this->table(['/dev/sda1 / ext4 rw 0 0', "nas:/films {$this->escaped($this->library)} nfs4 rw 0 0"]);
        $indexed = [$this->library . '/Show A/a.mkv', $this->library . '/Show B/b.mkv'];

        self::assertSame(1, $this->sharesIndexing($record, $mounted, $indexed)->recordSeen([$this->library], $library)->getValue());
        mkdir($this->library . '/Stray Show');
        file_put_contents($this->library . '/Stray Show/Stray Show - S01E01.mkv', 'x');

        $unmounted = $this->sharesIndexing(new InMemoryMountPointRecord(array_keys($record->rows)), $this->table(['/dev/sda1 / ext4 rw 0 0']), $indexed);
        self::assertSame([$this->library => LostRootReason::RecordedUnmounted], $unmounted->unmountedHolding([$this->library], false));
        self::assertSame([], $this->sharesIndexing(new InMemoryMountPointRecord(array_keys($record->rows)), $mounted, $indexed)->unmountedHolding([$this->library], false));
    }

    /** A recorded mount that is mounted now is no share that is away. */
    public function testARecordedMountThatIsMountedIsNotAway(): void
    {
        $point = $this->library . '/Hand Film (2000)';
        mkdir($point);
        $shares = $this->shares(
            new InMemoryMountPointRecord([$point]),
            $this->table(['/dev/sda1 / ext4 rw 0 0', "nas:/a {$this->escaped($point)} nfs4 rw 0 0"]),
        );

        self::assertSame([], $shares->unmountedHolding([$point . '/Film part1.mkv'], true));
    }

    /** Without a mount table nothing says whether a recorded folder is mounted, so none is away. */
    public function testWithNoMountTableNoRecordedFolderIsAway(): void
    {
        $point = $this->library . '/Hand Film (2000)';
        mkdir($point);
        $shares = $this->shares(new InMemoryMountPointRecord([$point]), new MountTable('/nonexistent/mounts'));

        self::assertSame([], $shares->unmountedHolding([$point . '/Film part1.mkv'], true));
    }

    /**
     * A Mac has no /proc/self/mounts, so the `mount` listing records a share mounted by hand
     * inside a library, and its empty folder after macOS unmounts it is a share that is away.
     * Measured on macOS 27 on 2026-11-11, a dropped SMB share unmounted under a scan, which
     * then read its empty folder and marked every file missing.
     */
    public function testAMacsMountListingRecordsAShareAndReadsItsEmptyFolderAsAway(): void
    {
        $point = $this->library . '/share';
        mkdir($point);
        $listing = "/dev/disk3s1s1 on / (apfs, sealed, local, read-only, journaled)\n"
            . "//lab@nas/films on {$point} (smbfs, nodev, nosuid, mounted by me)\n";
        $record = new InMemoryMountPointRecord();
        $shares = $this->shares($record, new MountTable('/nonexistent/mounts', static function () use (&$listing): string {
            return $listing;
        }));

        self::assertSame(1, $shares->recordSeen([$this->library], [$this->libraryOf($this->library)])->getValue());
        self::assertSame([$point => ['smbfs', '//lab@nas/films']], $record->rows);
        self::assertSame([], $shares->unmountedHolding([$point . '/Film (2006)/a.mkv'], true));

        $listing = "/dev/disk3s1s1 on / (apfs, sealed, local, read-only, journaled)\n";

        self::assertSame(
            [$point => LostRootReason::RecordedUnmounted],
            $shares->unmountedHolding([$point . '/Film (2006)/a.mkv'], true),
        );
    }

    /**
     * The network shares strictly inside the roots, from the table alone: not a disk, not the
     * library path itself and not a share outside every root.
     */
    public function testTheSharesMountedInsideTheRootsAreNamedFromTheTable(): void
    {
        $shares = $this->shares(new InMemoryMountPointRecord(), $this->table([
            '/dev/sda1 / ext4 rw 0 0',
            "nas:/films {$this->escaped($this->library)} nfs4 rw 0 0",
            "//nas/a {$this->escaped($this->library . '/Hand Film (2000)')} cifs rw 0 0",
            "/dev/sdb1 {$this->escaped($this->library . '/Disk')} ext4 rw 0 0",
            'nas:/c /mnt/elsewhere nfs4 rw 0 0',
        ]));

        self::assertSame([$this->library . '/Hand Film (2000)'], $shares->sharesMountedInside([$this->library]));
        self::assertSame([], $shares->sharesMountedInside(['/srv/other']));
    }

    /**
     * A recorded mount point inside the folders a scan walks, with nothing mounted on it and a
     * stray file in its bare folder, is one the walk leaves out, while the library path itself,
     * a mounted point, and a point outside the walked folders are not.
     */
    public function testARecordedPointInsideTheWalkedFoldersThatIsAwayIsLeftOutOfTheWalk(): void
    {
        $away = $this->library . '/Lift to Hell (2013)';
        $mounted = $this->library . '/Mounted Film (2003)';
        $elsewhere = dirname($this->library) . '/Elsewhere';
        mkdir($away . '/Extras', 0777, true);
        file_put_contents($away . '/Extras/Stray Clip.mkv', 'x');
        mkdir($mounted);
        $shares = $this->sharesIndexing(
            new InMemoryMountPointRecord([$away, $mounted, $elsewhere, $this->library]),
            $this->table(['/dev/sda1 / ext4 rw 0 0', "nas:/m {$this->escaped($mounted)} nfs4 rw 0 0"]),
            [$away . '/Lift to Hell (2013).mkv'],
        );

        self::assertSame([$away => LostRootReason::RecordedUnmounted], $shares->unmountedInside([$this->library]));
        self::assertSame([], $shares->unmountedInside([]));
    }

    /**
     * A recorded point inside the walked folders that holds three quarters of its indexed files
     * is a folder again and is walked, and one inside a root that did not answer is not asked.
     */
    public function testARecordedPointThatHoldsItsFilesOrLiesInASilentRootIsWalkedOrNotAsked(): void
    {
        $point = $this->library . '/Hand Film (2000)';
        mkdir($point);
        $indexed = [];
        foreach (['a', 'b', 'c', 'd'] as $name) {
            $indexed[] = $point . '/' . $name . '.mkv';
        }
        foreach (array_slice($indexed, 0, 3) as $file) {
            file_put_contents($file, 'x');
        }
        $holding = $this->sharesIndexing(new InMemoryMountPointRecord([$point]), $this->table(['/dev/sda1 / ext4 rw 0 0']), $indexed);
        $empty = $this->shares(new InMemoryMountPointRecord([$point]), $this->table(['/dev/sda1 / ext4 rw 0 0']));

        self::assertSame([], $holding->unmountedInside([$this->library]));
        self::assertSame([], $empty->unmountedInside([$this->library], [$this->library]));
        self::assertSame([$point => LostRootReason::RecordedUnmounted], $empty->unmountedInside([$this->library]));
    }

    /** With no mount table nothing says a recorded point is unmounted, so none is left out. */
    public function testWithNoMountTableNoRecordedPointIsLeftOutOfTheWalk(): void
    {
        $point = $this->library . '/Hand Film (2000)';
        mkdir($point);

        self::assertSame([], $this->shares(new InMemoryMountPointRecord([$point]), new MountTable($this->library . '/no-mounts'))->unmountedInside([$this->library]));
    }

    /** An fstab share inside the walked folders with nothing mounted and without its files is left out of the walk too. */
    public function testAnUnmountedFstabShareInsideTheWalkedFoldersIsLeftOutOfTheWalk(): void
    {
        $point = $this->library . '/nas';
        mkdir($point);
        file_put_contents($point . '/written-while-away.mkv', 'x');
        $fstab = $this->createTemporaryFile('fstab', 'fstab');
        file_put_contents($fstab, "//nas/media {$this->escaped($point)} cifs soft 0 0\n//nas/other {$this->escaped(dirname($this->library) . '/Other')} cifs soft 0 0\n");
        $table = $this->createTemporaryFile('mounts', 'mounts');
        file_put_contents($table, "/dev/sda1 / ext4 rw 0 0\n");
        $shares = new ShareMountPoints(
            new InMemoryMountPointRecord(),
            $this->indexing([$point . '/a.mkv']),
            self::createStub(LoggerInterface::class),
            new ConfiguredMounts($fstab, $table, [], []),
            new MountTable($table),
        );

        self::assertSame([$point => LostRootReason::FstabUnmounted], $shares->unmountedInside([$this->library]));
    }

    /** A recorded folder inside a root that did not answer is not opened. */
    public function testARecordedFolderInsideASilentRootIsNotOpened(): void
    {
        $point = $this->library . '/Hand Film (2000)';
        mkdir($point);
        $shares = $this->shares(new InMemoryMountPointRecord([$point]), $this->table(['/dev/sda1 / ext4 rw 0 0']));

        self::assertSame([], $shares->unmountedHolding([$point], false, [$this->library]));
    }

    /**
     * An automount with nothing mounted over it is waiting before the walk, because opening it
     * mounts its share, and a share that did not mount once the walk has asked it. Measured on
     * Debian 13 on 2026-11-11, a cut server left only the autofs line after a 90 s open.
     */
    public function testAnAutomountCountsOnlyOnceTheWalkHasAskedIt(): void
    {
        $point = $this->library . '/Auto Film (2002)';
        $shares = $this->shares(new InMemoryMountPointRecord([$point]), $this->table([
            '/dev/sda1 / ext4 rw 0 0',
            "systemd-1 {$this->escaped($point)} autofs rw,direct 0 0",
        ]));

        self::assertSame([], $shares->unmountedHolding([$point . '/a.mkv'], false));
        self::assertSame([$point => LostRootReason::AutomountFailed], $shares->unmountedHolding([$point . '/a.mkv'], true));
    }

    /** An automount with its share mounted over it is mounted. */
    public function testAnAutomountWithItsShareMountedIsMounted(): void
    {
        $point = $this->library . '/Auto Film (2002)';
        $shares = $this->shares(new InMemoryMountPointRecord(), $this->table([
            "systemd-1 {$this->escaped($point)} autofs rw,direct 0 0",
            "nas:/b {$this->escaped($point)} nfs4 rw 0 0",
        ]));

        self::assertSame([], $shares->unmountedHolding([$point . '/a.mkv'], true));
    }

    /** An fstab share with nothing mounted is away while its indexed files are not there, whatever else its folder lists. */
    public function testAnUnmountedFstabShareIsAwayWhateverItLists(): void
    {
        $point = $this->library . '/nas';
        mkdir($point);
        file_put_contents($point . '/written-while-away.mkv', 'x');
        $fstab = $this->createTemporaryFile('fstab', 'fstab');
        file_put_contents($fstab, "//nas/media {$this->escaped($point)} cifs soft 0 0\n");
        $table = $this->createTemporaryFile('mounts', 'mounts');
        file_put_contents($table, "/dev/sda1 / ext4 rw 0 0\n");
        $shares = new ShareMountPoints(
            new InMemoryMountPointRecord(),
            $this->indexing([$point . '/a.mkv']),
            self::createStub(LoggerInterface::class),
            new ConfiguredMounts($fstab, $table),
            new MountTable($table),
        );

        self::assertSame([$point => LostRootReason::FstabUnmounted], $shares->unmountedHolding([$point . '/a.mkv'], false));
    }

    /**
     * A request asks after it has touched the disk, so an automount has had its chance, and it
     * reads each kind of away share as the scan does: a recorded empty folder, an automount with
     * nothing over it, and an fstab share without its files. A mounted share is not away.
     */
    public function testARequestReadsEveryKindOfAwayShareAsTheScanDoes(): void
    {
        $recorded = $this->library . '/Hand Film (2000)';
        $automount = $this->library . '/Auto Film (2002)';
        $mounted = $this->library . '/Mounted Film (2003)';
        $fstabPoint = $this->library . '/nas';
        mkdir($recorded);
        mkdir($fstabPoint);
        $fstab = $this->createTemporaryFile('fstab', 'fstab');
        file_put_contents($fstab, "//nas/media {$this->escaped($fstabPoint)} cifs soft 0 0\n");
        $table = $this->createTemporaryFile('mounts', 'mounts');
        file_put_contents($table, implode("\n", [
            '/dev/sda1 / ext4 rw 0 0',
            "systemd-1 {$this->escaped($automount)} autofs rw,direct 0 0",
            "nas:/m {$this->escaped($mounted)} nfs4 rw 0 0",
        ]) . "\n");
        $shares = new ShareMountPoints(
            new InMemoryMountPointRecord([$recorded, $mounted]),
            $this->indexing([$fstabPoint . '/a.mkv']),
            self::createStub(LoggerInterface::class),
            new ConfiguredMounts($fstab, $table, []),
            new MountTable($table),
        );

        $away = $shares->holding([$recorded . '/a.mkv', $automount . '/a.mkv', $mounted . '/a.mkv', $fstabPoint . '/a.mkv', $this->library . '/Local.mkv']);
        sort($away);

        self::assertSame([$automount, $recorded, $fstabPoint], $away);
    }

    /**
     * The guard asks the scan's judgment about a false answer, so a file under a recorded share
     * that unmounted and left its empty folder reads as not answering, and a missing file beside
     * it reads as missing.
     */
    public function testTheGuardReadsAFileUnderARecordedEmptyFolderAsNotAnswering(): void
    {
        $point = $this->library . '/Hand Film (2000)';
        mkdir($point);
        $shares = $this->shares(new InMemoryMountPointRecord([$point]), $this->table(['/dev/sda1 / ext4 rw 0 0']));
        $guard = new UnreachableRootGuard(
            new SpyLogger(),
            new SettableMonotonicClock(),
            new InProcessDiskQuestions(),
            new MountTable('/nonexistent/mounts'),
            away: $shares,
        );

        self::assertNull($guard->fileExists($point . '/Film part1.mkv'));
        self::assertFalse($guard->fileExists($this->library . '/Other.mkv'));
    }

    /**
     * A share a systemd `.mount` unit mounts is away before any scan has seen it mounted, read
     * from the unit file as an fstab line is, and says so by its own reason.
     */
    public function testAnUnmountedMountUnitShareIsAwayBeforeAnyScanSawIt(): void
    {
        $point = $this->library . '/Unit Film (2001)';
        mkdir($point);
        $units = $this->createTemporaryDirectory('units');
        file_put_contents($units . '/unit-film.mount', "[Mount]\nWhat=nas:/u\nWhere={$point}\nType=nfs4\n");
        $table = $this->createTemporaryFile('mounts', 'mounts');
        file_put_contents($table, "/dev/sda1 / ext4 rw 0 0\n");
        $shares = new ShareMountPoints(
            new InMemoryMountPointRecord(),
            $this->indexing([$point . '/a.mkv']),
            self::createStub(LoggerInterface::class),
            new ConfiguredMounts('/nonexistent/fstab', $table, [$units]),
            new MountTable($table),
        );

        self::assertSame([$point => LostRootReason::UnitUnmounted], $shares->unmountedHolding([$point . '/a.mkv'], false));
    }

    /**
     * Deleting a recorded mount point's folder retires it, so a later folder of the same name
     * is an ordinary folder. A recorded folder that is still there stays recorded, and so does
     * one under another mount, which is not asked.
     */
    public function testARecordedMountPointWhoseFolderIsGoneIsForgotten(): void
    {
        $gone = $this->library . '/Hand Film (2000)';
        $empty = $this->library . '/Kept Film (2001)';
        mkdir($empty);
        $other = $this->library . '/Other Share';
        $underOther = $other . '/Inner';
        $record = new InMemoryMountPointRecord([$gone, $empty, $underOther]);
        $shares = $this->shares($record, $this->table([
            '/dev/sda1 / ext4 rw 0 0',
            "nas:/o {$this->escaped($other)} nfs4 rw 0 0",
        ]));

        self::assertTrue($shares->recordSeen([$this->library], [$this->libraryOf($this->library)])->isSuccess());

        self::assertSame([$empty, $underOther, $other], array_keys($record->rows));
    }

    /** A storage failure keeps no more than the mount the file is on inside its library path. */
    public function testTheNarrowestMountWithinALibraryPathHoldsAFailure(): void
    {
        $point = $this->library . '/Auto Film (2002)';
        $shares = $this->shares(new InMemoryMountPointRecord(), $this->table([
            '/dev/sda1 / ext4 rw 0 0',
            "systemd-1 {$this->escaped($point)} autofs rw 0 0",
        ]));

        self::assertSame($point, $shares->narrowestMountWithin($this->library, $point . '/a.mkv'));
        self::assertSame($this->library, $shares->narrowestMountWithin($this->library, $this->library . '/Local/a.mkv'));
    }

    private function shares(InMemoryMountPointRecord $record, MountTable $table): ShareMountPoints
    {
        return $this->sharesIndexing($record, $table, []);
    }

    /** @param list<string> $indexed The sample of the files indexed under any folder. */
    private function sharesIndexing(InMemoryMountPointRecord $record, MountTable $table, array $indexed): ShareMountPoints
    {
        return new ShareMountPoints(
            $record,
            $this->indexing($indexed),
            self::createStub(LoggerInterface::class),
            new ConfiguredMounts('/nonexistent/fstab', '/nonexistent/mounts'),
            $table,
        );
    }

    /**
     * A scope repository whose sample of the files indexed under any folder is `$files`.
     *
     * @param list<string> $files
     */
    private function indexing(array $files): MediaFileScopeRepository
    {
        $repository = self::createStub(MediaFileScopeRepository::class);
        $repository->method('spreadLiveFilePathsUnderPath')->willReturn(Result::successWithArray($files));

        return $repository;
    }

    /** @param list<string> $lines */
    private function table(array $lines): MountTable
    {
        $path = $this->createTemporaryFile('mounts', 'mounts');
        file_put_contents($path, implode("\n", $lines) . "\n");

        return new MountTable($path);
    }

    /** A path as the mount table spells it, with a space as `\040`. */
    private function escaped(string $path): string
    {
        return str_replace(' ', '\040', $path);
    }

    private function libraryOf(string $path): Library
    {
        return new Library(md5($path), basename($path), '', [new LibraryPath($path, 'movie', 1, null, false)]);
    }
}
