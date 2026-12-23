<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use App\Core\Files\ConfiguredMounts;
use App\Core\Files\MountTable;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Scanner\AwayStorage;
use App\Library\Scanner\ShareMountPoints;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Files\InMemoryMountPointRecord;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A library folder that is missing, or empty while files are indexed under it, is away, as the
 * scan's pre-flight judges it, beside the shares {@see ShareMountPoints} names.
 */
final class AwayStorageTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $base = '';

    protected function setUp(): void
    {
        $base = $this->createTemporaryDirectory('away-storage');
        $this->base = PathNormalizer::normalize(realpath($base) ?: $base);
    }

    /**
     * A share mounted by hand on the library path leaves an empty folder when it unmounts, and
     * no record names it. A removed disk takes its library folder with it.
     */
    public function testAnEmptyIndexedLibraryFolderAndAMissingOneAreAway(): void
    {
        $hand = $this->base . '/hand';
        mkdir($hand);
        $removed = $this->base . '/removed';

        $away = $this->storage([$hand, $removed], indexed: true)->holding([$hand . '/Film (2001)/Film.mkv', $removed . '/Film (2002)/Film.mkv']);

        self::assertSame([$hand, $removed], $away);
    }

    /**
     * An empty library folder with nothing indexed is a library not filled yet, and a folder
     * that holds anything is there, so a file missing from either is gone.
     */
    public function testAnEmptyFolderWithNothingIndexedAndAFolderThatHoldsAnythingAreThere(): void
    {
        $fresh = $this->base . '/fresh';
        $full = $this->base . '/full';
        mkdir($fresh);
        mkdir($full);
        file_put_contents($full . '/Other.mkv', 'x');

        self::assertSame([], $this->storage([$fresh], indexed: false)->holding([$fresh . '/Film.mkv']));
        self::assertSame([], $this->storage([$full], indexed: true)->holding([$full . '/Film.mkv']));
    }

    /** A path no library holds is judged by the shares alone, and a failed index read keeps the folder away. */
    public function testAPathOutsideEveryLibraryIsNotJudgedAndAFailedReadKeepsTheFolderAway(): void
    {
        $empty = $this->base . '/empty';
        mkdir($empty);
        $files = self::createStub(MediaFileScopeRepository::class);
        $files->method('hasLiveFilesUnderPath')->willReturn(Result::databaseFailure('locked'));
        $storage = new AwayStorage($this->shares(), FixedLibraryRegistry::of([$this->libraryOf($empty)]), $files);

        self::assertSame([], $storage->holding([$this->base . '/elsewhere/Film.mkv']));
        self::assertSame([$empty], $storage->holding([$empty . '/Film.mkv']));
    }

    /**
     * A work folder that an undo emptied and took away, or that a person deleted, is gone from a
     * disk that answers, so a move into it makes its folders rather than reading the drive as not
     * answering.
     */
    public function testAMissingWorkFolderWithNothingIndexedBelowAFolderThatAnswersIsGone(): void
    {
        mkdir($this->base . '/second');
        file_put_contents($this->base . '/second/Other.mkv', 'x');
        $work = $this->base . '/second/Show (2001)/Season 01';

        $away = $this->storage([], indexed: false, workFolders: [$work])->holding([$work . '/Show - S01E01.mkv']);

        self::assertSame([], $away);
    }

    /**
     * A work folder that files are indexed under may be a disk that was removed with its folder,
     * so its files stay unjudged as in a library folder, and so does a work folder whose nearest
     * folder that is there does not open.
     */
    public function testAMissingWorkFolderStaysAwayWithFilesIndexedOrBelowAFolderThatDoesNotOpen(): void
    {
        mkdir($this->base . '/second');
        $indexed = $this->base . '/second/Show (2001)';

        self::assertSame([$indexed], $this->storage([], indexed: true, workFolders: [$indexed])->holding([$indexed . '/Show.mkv']));

        $failed = self::createStub(MediaFileScopeRepository::class);
        $failed->method('hasLiveFilesUnderPath')->willReturn(Result::databaseFailure('locked'));
        $unread = new AwayStorage($this->shares(), FixedLibraryRegistry::of([$this->libraryOf($indexed, LibraryKind::WorkFolder)]), $failed);
        self::assertSame([$indexed], $unread->holding([$indexed . '/Show.mkv']));
    }

    /**
     * A share that is not mounted leaves its mount point behind as an empty folder on the computer's own
     * disk, and a mount that no scan saw and no mount configuration names is not known as one, so a missing
     * work folder whose nearest folder that is there lists nothing stays away. A move into it is refused then,
     * rather than making its folders on the computer's own disk under the mount point.
     */
    public function testAMissingWorkFolderBelowAnEmptyFolderStaysAway(): void
    {
        mkdir($this->base . '/mnt/nas', 0777, true);
        $work = $this->base . '/mnt/nas/Work';
        $deeper = $this->base . '/mnt/nas/Media/Work';

        self::assertSame([$work], $this->storage([], indexed: false, workFolders: [$work])->holding([$work . '/Show (2001)/Show - S01E01.mkv']));
        self::assertSame([$deeper], $this->storage([], indexed: false, workFolders: [$deeper])->holding([$deeper . '/Show (2001)/Show - S01E01.mkv']));
    }

    /** A missing work folder whose nearest folder that is there does not open stays away, because nothing below it can be read. */
    public function testAMissingWorkFolderBelowAFolderThatDoesNotOpenStaysAway(): void
    {
        mkdir($this->base . '/locked/inside', 0777, true);
        file_put_contents($this->base . '/locked/Other.mkv', 'x');
        $denied = DIRECTORY_SEPARATOR === '\\' ? \Tests\Support\Files\WindowsReadDeny::deny($this->base . '/locked', 'RD') : null;
        if (is_string($denied)) {
            self::markTestSkipped($denied);
        }
        if ($denied === null) {
            chmod($this->base . '/locked', 0o000);
        }
        try {
            if (@opendir($this->base . '/locked') !== false) {
                self::markTestSkipped('This account opens a folder whose reading is denied, as root does.');
            }
            $work = $this->base . '/locked/Work';

            self::assertSame([$work], $this->storage([], indexed: false, workFolders: [$work])->holding([$work . '/Show.mkv']));
        } finally {
            if ($denied instanceof \Tests\Support\Files\WindowsReadDeny) {
                $denied->lift();
            } else {
                chmod($this->base . '/locked', 0o777);
            }
        }
    }

    /** A missing library folder is away whatever its parent folder answers, as the scan's pre-flight refuses it. */
    public function testAMissingLibraryFolderBelowAFolderThatAnswersStaysAway(): void
    {
        mkdir($this->base . '/media');
        file_put_contents($this->base . '/media/Other.mkv', 'x');
        $library = $this->base . '/media/Films';

        self::assertSame([$library], $this->storage([$library], indexed: false)->holding([$library . '/Film (2001)/Film.mkv']));
    }

    /**
     * @param list<string> $roots
     * @param list<string> $workFolders
     */
    private function storage(array $roots, bool $indexed, array $workFolders = []): AwayStorage
    {
        $files = self::createStub(MediaFileScopeRepository::class);
        $files->method('hasLiveFilesUnderPath')->willReturn(Result::successWithBool($indexed));
        $entries = [
            ...array_map(fn(string $root): Library => $this->libraryOf($root), $roots),
            ...array_map(fn(string $root): Library => $this->libraryOf($root, LibraryKind::WorkFolder), $workFolders),
        ];

        return new AwayStorage($this->shares(), FixedLibraryRegistry::of($entries), $files);
    }

    private function shares(): ShareMountPoints
    {
        $files = self::createStub(MediaFileScopeRepository::class);
        $files->method('spreadLiveFilePathsUnderPath')->willReturn(Result::successWithArray([]));
        $table = $this->createTemporaryFile('mounts', 'mounts');
        file_put_contents($table, "/dev/sda1 / ext4 rw 0 0\n");

        return new ShareMountPoints(
            new InMemoryMountPointRecord(),
            $files,
            self::createStub(LoggerInterface::class),
            new ConfiguredMounts('/nonexistent/fstab', $table),
            new MountTable($table),
        );
    }

    private function libraryOf(string $path, LibraryKind $kind = LibraryKind::Library): Library
    {
        return new Library(md5($path), basename($path), '', [new LibraryPath($path, 'movie', 1, null, false)], $kind);
    }
}
