<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Core\Files\AwayShares;
use App\Core\Files\MountTable;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Utils\PathNormalizer;
use App\Library\Scanner\FilesGoneFromDisk;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Files\FixedAwayShares;
use Tests\Support\Files\InProcessDiskQuestions;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A file is gone only where the disk that held it is there, as a library scan judges it, so a drive
 * or share that is not mounted never reads as files that are gone.
 */
final class FilesGoneFromDiskTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $library = '';

    protected function setUp(): void
    {
        $base = $this->createTemporaryDirectory('gone-from-disk');
        $this->library = PathNormalizer::normalize(realpath($base) ?: $base) . '/Series';
        mkdir($this->library);
    }

    /** Sonarr moved the series to another library folder, so its folder is gone and the rest of the library is there. */
    public function testAFileIsGoneWithItsFolderWhereItsLibraryFolderIsThere(): void
    {
        mkdir($this->library . '/Another Show');

        self::assertSame([$this->moved() => true], $this->gone()->among([$this->moved()]));
    }

    /** The folder that held the file is there, and the file is not, as after a rename. */
    public function testAFileIsGoneWhereItsFolderIsThereWhateverLibraryHoldsIt(): void
    {
        mkdir($this->library . '/Some Show/Season 01', recursive: true);

        self::assertSame([$this->moved() => true], $this->gone()->among([$this->moved()]));
        self::assertSame([$this->moved() => true], $this->gone(libraries: [])->among([$this->moved()]), 'The folder alone says so of a path no library folder holds.');
    }

    /**
     * A drive or share that is not mounted often leaves its empty folder behind. The folder says
     * nothing whether Tabularr has files indexed there or never scanned it.
     */
    public function testAnEmptyOrMissingLibraryFolderSaysNothing(): void
    {
        self::assertSame([], $this->gone()->among([$this->moved(), $this->library . '/Film.mkv']), 'The library folder is there and empty.');
        rmdir($this->library);
        self::assertSame([], $this->gone()->among([$this->moved()]), 'The library folder is gone.');
    }

    /** Another program wrote into the bare folder of a share that is away, so the folder lists something. */
    public function testAShareThatIsNotMountedSaysNothingThoughItsFolderListsSomething(): void
    {
        mkdir($this->library . '/lost+found');

        self::assertSame([], $this->gone(new FixedAwayShares([$this->library]))->among([$this->moved()]));
    }

    /** A share that gives no answer says nothing of its files. */
    public function testAShareThatDoesNotAnswerSaysNothing(): void
    {
        $gone = new FilesGoneFromDisk(ProbeGuardFactory::silentShare('//nas/media'), self::registry(['//nas/media/Series']));

        self::assertSame([], $gone->among(['//nas/media/Series/Some Show/Season 01/Some Show - S01E01.mkv']));
    }

    /**
     * Every look at a share goes through the guard, the one for a folder this account may not open
     * included, so a share that stops answering between two looks says nothing and holds no page.
     */
    public function testNoLookAtAShareGoesPastTheGuard(): void
    {
        $moved = '//nas/media/Series/Some Show/Season 01/Some Show - S01E01.mkv';
        $other = '//nas/media/Series/Some Show/Season 01/Some Show - S01E02.mkv';
        $disk = new InProcessDiskQuestions();
        $disk->answers = [$moved => false, $other => false, '//nas/media/Series' => true];
        $guard = new UnreachableRootGuard(new SpyLogger(), new SettableMonotonicClock(), $disk, new MountTable(sys_get_temp_dir() . '/tabularr-no-such-mounts-file'));

        self::assertSame([$moved => true, $other => true], (new FilesGoneFromDisk($guard, self::registry(['//nas/media/Series'])))->among([$moved, $other]));
        self::assertSame(['//nas/media', '//nas/media'], $disk->asked);
    }

    /** A library folder inside another one answers for its own files, so the outer folder says nothing of a share that is away from the inner one. */
    public function testALibraryFolderInsideAnotherAnswersForItsOwnFiles(): void
    {
        mkdir($this->library . '/Another Show');
        mkdir($this->library . '/Kids');
        $file = $this->library . '/Kids/Some Show/Season 01/Some Show - S01E01.mkv';

        self::assertSame([], $this->gone(libraries: [$this->library, $this->library . '/Kids'])->among([$file]));
        self::assertSame([$file => true], $this->gone()->among([$file]), 'Without a library of its own the folder is a part of the outer one.');
    }

    /** The connection may lack a path mapping, so a path in no library folder whose folder is gone says nothing. */
    public function testAPathNoLibraryFolderHoldsSaysNothingWhereItsFolderIsGone(): void
    {
        mkdir($this->library . '/Another Show');

        self::assertSame([], $this->gone(libraries: [])->among([$this->moved()]));
    }

    /** A file the folder watcher has not added yet is there. */
    public function testAFileThatIsThereIsNotGone(): void
    {
        mkdir($this->library . '/Some Show/Season 01', recursive: true);
        file_put_contents($this->moved(), 'x');

        self::assertSame([], $this->gone()->among([$this->moved()]));
    }

    /** A folder this account may not open answers for its files as if they were not there. */
    #[RequiresOperatingSystemFamily('Linux')]
    public function testAFileBelowAFolderThisAccountMayNotOpenIsNotGone(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('Root opens every folder.');
        }
        mkdir($this->library . '/Some Show/Season 01', recursive: true);
        file_put_contents($this->moved(), 'x');
        chmod($this->library . '/Some Show', 0);
        try {
            self::assertSame([], $this->gone()->among([$this->moved()]));
        } finally {
            chmod($this->library . '/Some Show', 0o755);
        }
    }

    public function testNoPathCostsNoLook(): void
    {
        $disk = new InProcessDiskQuestions();

        self::assertSame([], (new FilesGoneFromDisk(ProbeGuardFactory::silentShare('//nas/media', $disk), self::registry([])))->among([]));
    }

    private function moved(): string
    {
        return $this->library . '/Some Show/Season 01/Some Show - S01E01.mkv';
    }

    /** @param list<string>|null $libraries the library folders, the test's own when null */
    private function gone(?AwayShares $away = null, ?array $libraries = null): FilesGoneFromDisk
    {
        $guard = new UnreachableRootGuard(new SpyLogger(), new SettableMonotonicClock(), new InProcessDiskQuestions(), new MountTable(sys_get_temp_dir() . '/tabularr-no-such-mounts-file'), away: $away);

        return new FilesGoneFromDisk($guard, self::registry($libraries ?? [$this->library]));
    }

    /** @param list<string> $paths */
    private static function registry(array $paths): FixedLibraryRegistry
    {
        return FixedLibraryRegistry::of(array_map(static fn(string $path): Library => new Library(md5($path), 'Series', '', [new LibraryPath($path, 'series', 1, null, false)]), $paths));
    }
}
