<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Config\Model\Library;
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

    /** @param list<string> $roots */
    private function storage(array $roots, bool $indexed): AwayStorage
    {
        $files = self::createStub(MediaFileScopeRepository::class);
        $files->method('hasLiveFilesUnderPath')->willReturn(Result::successWithBool($indexed));

        return new AwayStorage($this->shares(), FixedLibraryRegistry::of(array_map($this->libraryOf(...), $roots)), $files);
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

    private function libraryOf(string $path): Library
    {
        return new Library(md5($path), basename($path), '', [new LibraryPath($path, 'movie', 1, null, false)]);
    }
}
