<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\FolderListing;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Support\Files\EmptyVolumeListing;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Windows lists the root of an empty volume as one empty name and no `.` or `..`, and that name
 * joined to the folder names the folder itself. A stream wrapper lists the same names here.
 */
final class FolderListingTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string SCHEME = 'emptyvolume';

    protected function setUp(): void
    {
        if (!in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::SCHEME, EmptyVolumeListing::class);
        }
    }

    protected function tearDown(): void
    {
        if (in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_unregister(self::SCHEME);
        }
    }

    public function testAnEmptyVolumeListsNoName(): void
    {
        self::assertSame([''], scandir(self::SCHEME . '://empty'), 'The wrapper lists what Windows does.');
        self::assertSame([], FolderListing::scan(self::SCHEME . '://empty'));

        $handle = opendir(self::SCHEME . '://empty');
        self::assertNotFalse($handle);
        self::assertFalse(FolderListing::read($handle));
        closedir($handle);
    }

    public function testAVolumeHoldingFilesListsThemAll(): void
    {
        self::assertSame(['Show (2001)', 'top.mkv'], FolderListing::scan(self::SCHEME . '://filled'));

        $handle = opendir(self::SCHEME . '://filled');
        self::assertNotFalse($handle);
        $names = [];
        while (($name = FolderListing::read($handle)) !== false) {
            $names[] = $name;
        }
        closedir($handle);
        self::assertSame(['Show (2001)', 'top.mkv'], $names);
    }

    /** A plain folder keeps its dot entries and its order, as `scandir()` gives them. */
    public function testAFolderListsAsScandirListsIt(): void
    {
        $folder = $this->createTemporaryDirectory('folder-listing');
        touch($folder . '/b.mkv');
        touch($folder . '/a.mkv');

        self::assertSame(['.', '..', 'a.mkv', 'b.mkv'], FolderListing::scan($folder));
        self::assertSame(['b.mkv', 'a.mkv', '..', '.'], FolderListing::scan($folder, SCANDIR_SORT_DESCENDING));
        self::assertFalse(@FolderListing::scan($folder . '/missing'));
    }

    /** No folder at all cannot be listed, as a missing one cannot, rather than stopping the request with an error. */
    public function testAnEmptyFolderPathCannotBeListed(): void
    {
        self::assertFalse(@FolderListing::scan(''));
    }

    /**
     * Every listing in the app goes through {@see FolderListing}, so no caller meets the empty
     * name. A directory iterator skips it already.
     */
    public function testNoSourceListsAFolderAnotherWay(): void
    {
        $offenders = [];
        $scanned = 0;
        foreach (['src', 'bin'] as $root) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../../../../' . $root, RecursiveDirectoryIterator::SKIP_DOTS));
            /** @var SplFileInfo $file */
            foreach ($iterator as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php' || $file->getFilename() === 'FolderListing.php') {
                    continue;
                }
                $scanned++;
                foreach (file($file->getPathname()) ?: [] as $number => $line) {
                    if (preg_match('~^\s*(\*|//|/\*)~', $line) !== 1 && preg_match('/(?<![\w:>$])(scandir|readdir)\s*\(/', $line) === 1) {
                        $offenders[] = str_replace('\\', '/', $file->getPathname()) . ':' . ($number + 1) . ': ' . trim($line);
                    }
                }
            }
        }

        self::assertGreaterThan(900, $scanned, 'The scan of src/ and bin/ collapsed.');
        self::assertSame([], $offenders, "List a folder through FolderListing::scan() or FolderListing::read():\n  " . implode("\n  ", $offenders));
    }
}
