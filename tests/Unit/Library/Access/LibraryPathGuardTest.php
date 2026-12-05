<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Access;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Access\LibraryPathGuard;
use App\Library\Libraries\LibraryRepository;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesDirectoryLinks;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class LibraryPathGuardTest extends TestCase
{
    use CreatesDirectoryLinks;
    use CreatesTemporaryDirectories;

    private string $root;
    private LibraryRepository&Stub $libraryRepository;
    private LibraryPathGuard $guard;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('lpg_test') . '/lpg_test';
        mkdir($this->root . '/Movies/Alpha', 0777, true);
        mkdir($this->root . '/Movies/.hidden', 0777, true);
        touch($this->root . '/Movies/not-a-dir.txt');

        $this->libraryRepository = self::createStub(LibraryRepository::class);
        $this->guard = new LibraryPathGuard(
            $this->libraryRepository,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
        );
    }

    // libraryRoots()

    public function testRootsDeduplicateAndReindexBothFilesystemAndConfiguredPaths(): void
    {
        $path = $this->root . '/Movies';
        $this->libraryRepository->method('listPathStrings')->willReturnCallback(
            static fn(?array $libraryIds = null, bool $includeWorkFolders = false): Result => Result::successWithArray(
                $includeWorkFolders ? [$path, $path, '/work'] : [$path, $path],
            ),
        );

        self::assertSame([realpath($path)], $this->guard->libraryRoots());
        self::assertSame([str_replace('\\', '/', $path)], $this->guard->configuredLibraryRoots());
        self::assertSame([str_replace('\\', '/', $path), '/work'], $this->guard->configuredLibraryRoots(true));
        $real = realpath($path);
        self::assertIsString($real);
        self::assertTrue($this->guard->isWithin($path, ['', $real]));
    }

    /**
     * A request's bounded guard answers as the plain one on a disk that answers, and reads a
     * silent share as absent at once, asking it from a child once.
     */
    public function testABoundedGuardAsksAShareFromAChildAndReadsASilentOneAsAbsent(): void
    {
        $path = $this->root . '/Movies';
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$path, '//nas/media/Shows']));
        $disk = new \Tests\Support\Files\InProcessDiskQuestions();
        $bounded = $this->guard->bounded(\Tests\Support\Files\ProbeGuardFactory::silentShare('//nas/media', $disk));

        self::assertSame([realpath($path)], $bounded->libraryRoots());
        self::assertSame(['Alpha'], array_column($bounded->listChildDirectories($path), 'name'));
        self::assertTrue($bounded->isWithin($path . '/Alpha', $bounded->libraryRoots()));
        self::assertFalse($bounded->isWithin('//nas/media/Shows/Show', ['//nas/media/Shows']));
        self::assertSame([], $bounded->listChildDirectories('//nas/media/Shows'));
        self::assertNull($bounded->rootContaining('//nas/media/Shows/Show'));
        self::assertSame(['//nas/media'], $disk->asked, 'The share is asked once, from a child, and then left alone.');
    }

    public function testChildDirectoriesSortNamesIgnoringCase(): void
    {
        mkdir($this->root . '/Movies/Zebra');
        mkdir($this->root . '/Movies/beta');
        self::assertSame(['Alpha', 'beta', 'Zebra'], array_column($this->guard->listChildDirectories($this->root . '/Movies'), 'name'));
        self::assertSame($this->root . '/Movies', LibraryPathGuard::preserveFilesystemRoot($this->root . '/Movies' . DIRECTORY_SEPARATOR));
        self::assertSame('prefixC:', LibraryPathGuard::preserveFilesystemRoot('prefixC:'));
    }

    public function testLibraryRootsResolvesRealpathAndDropsMissingPaths(): void
    {
        $this->libraryRepository->method('listPathStrings')->willReturn(
            Result::successWithArray([$this->root . '/Movies', $this->root . '/does-not-exist']),
        );

        $roots = $this->guard->libraryRoots();

        self::assertSame([realpath($this->root . '/Movies')], $roots);
    }

    /**
     * The roots an upload, an import and a copy may write into are libraries. A work folder
     * is never a destination, so the roots ask the repository for libraries alone.
     */
    public function testLibraryRootsLeaveWorkFoldersOut(): void
    {
        mkdir($this->root . '/Downloads', 0777, true);
        $this->libraryRepository->method('listPathStrings')->willReturnCallback(
            fn(?array $libraryIds = null, bool $includeWorkFolders = false): Result => Result::successWithArray(
                $includeWorkFolders ? [$this->root . '/Movies', $this->root . '/Downloads'] : [$this->root . '/Movies'],
            ),
        );

        self::assertSame([realpath($this->root . '/Movies')], $this->guard->libraryRoots());
        self::assertFalse($this->guard->isWithin($this->root . '/Downloads', $this->guard->libraryRoots()));
    }

    public function testLibraryRootsReturnsEmptyOnRepositoryFailure(): void
    {
        $this->libraryRepository->method('listPathStrings')->willReturn(
            Result::databaseFailure('boom'),
        );

        self::assertSame([], $this->guard->libraryRoots());
    }

    // librariesWithRoots()

    /**
     * Each library keeps its own resolved paths in the order the repository lists the
     * libraries, a missing path is left out, and a library with no reachable path is still named.
     */
    public function testLibrariesWithRootsResolveEachLibrarysOwnPathsInOrder(): void
    {
        mkdir($this->root . '/Shows', 0777, true);
        $this->libraryRepository->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['id' => 7, 'name' => 'Films', 'paths' => [['path' => $this->root . '/Movies'], ['path' => $this->root . '/gone']]],
            ['id' => 3, 'name' => 'Lost', 'paths' => [['path' => $this->root . '/also-gone']]],
            ['id' => 5, 'name' => 'Series', 'paths' => [['path' => $this->root . '/Shows']]],
        ]));

        self::assertSame([
            ['id' => 7, 'name' => 'Films', 'roots' => [realpath($this->root . '/Movies')]],
            ['id' => 3, 'name' => 'Lost', 'roots' => []],
            ['id' => 5, 'name' => 'Series', 'roots' => [realpath($this->root . '/Shows')]],
        ], $this->guard->librariesWithRoots());
    }

    public function testLibrariesWithRootsAreEmptyOnRepositoryFailure(): void
    {
        $this->libraryRepository->method('listLibrariesWithPaths')->willReturn(Result::databaseFailure('boom'));

        self::assertSame([], $this->guard->librariesWithRoots());
    }

    // rootContaining()

    public function testRootContainingNamesTheRootAFileSitsIn(): void
    {
        $this->libraryRepository->method('listPathStrings')->willReturn(
            Result::successWithArray([$this->root . '/Movies']),
        );

        self::assertSame(
            realpath($this->root . '/Movies'),
            $this->guard->rootContaining($this->root . '/Movies/Alpha'),
        );
    }

    /** A root is inside itself. The case a drop of a whole library folder lands on. */
    public function testRootContainingAcceptsTheRootItself(): void
    {
        $this->libraryRepository->method('listPathStrings')->willReturn(
            Result::successWithArray([$this->root . '/Movies']),
        );

        self::assertSame(
            realpath($this->root . '/Movies'),
            $this->guard->rootContaining($this->root . '/Movies'),
        );
    }

    /**
     * THE LONGEST MATCH, NOT THE FIRST, and this is the whole reason the method is not two
     * lines. Library roots genuinely nest in real configurations. One production config has
     * `…/Series/DRAMA` beside `…/Series/DRAMA-4K`, and a root beside its own parent is
     * ordinary. While `listPathStrings()` returns them in no particular order. Taking the
     * first hit would name a parent library in a refusal about a file in a child one, which
     * reads as the app being confused about where the file is.
     */
    public function testRootContainingPrefersTheMostSpecificRoot(): void
    {
        mkdir($this->root . '/Movies/Alpha/Deep', 0777, true);

        // Parent first, so "the first match" and "the longest match" disagree.
        $this->libraryRepository->method('listPathStrings')->willReturn(
            Result::successWithArray([$this->root . '/Movies', $this->root . '/Movies/Alpha']),
        );

        self::assertSame(
            realpath($this->root . '/Movies/Alpha'),
            $this->guard->rootContaining($this->root . '/Movies/Alpha/Deep'),
        );
    }

    /**
     * A sibling whose name merely STARTS WITH a root's name is not inside it. `Movies2` and
     * `Movies` share a prefix and share nothing else; a plain `str_starts_with` on the raw
     * strings would put a file from one inside the other.
     */
    public function testRootContainingIsNotFooledByASharedNamePrefix(): void
    {
        mkdir($this->root . '/Movies2/Beta', 0777, true);
        $this->libraryRepository->method('listPathStrings')->willReturn(
            Result::successWithArray([$this->root . '/Movies']),
        );

        self::assertNull($this->guard->rootContaining($this->root . '/Movies2/Beta'));
    }

    public function testRootContainingIsNullOutsideEveryRootAndForAMissingPath(): void
    {
        mkdir($this->root . '/Elsewhere');
        $this->libraryRepository->method('listPathStrings')->willReturn(
            Result::successWithArray([$this->root . '/Movies']),
        );

        self::assertNull($this->guard->rootContaining($this->root . '/Elsewhere'));
        self::assertNull($this->guard->rootContaining($this->root . '/never-existed'));
    }

    // isWithin()

    /** A junction to a volume name lands outside the library, which `realpath()` alone does not see. */
    public function testAFolderBehindAJunctionToAVolumeNameIsNotWithinTheLibrary(): void
    {
        mkdir($this->root . '/Outside/Inner', 0777, true);
        $this->createVolumeNameJunction($this->root . '/Outside', $this->root . '/Movies/extras');
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->root . '/Movies']));
        $root = (string) realpath($this->root . '/Movies');

        self::assertFalse($this->guard->isWithin($this->root . '/Movies/extras/Inner', [$root]));
        self::assertNull($this->guard->rootContaining($this->root . '/Movies/extras/Inner'));
        self::assertTrue($this->guard->isWithin($this->root . '/Movies/Alpha', [$root]), 'a plain folder stays inside');
    }

    /** A root configured as a link counts by where it lands, as the candidate does. */
    public function testIsWithinAcceptsAFolderUnderARootSpelledThroughALink(): void
    {
        $this->createDirectoryLink(PHP_OS_FAMILY === 'Windows' ? 'junction' : 'symlink', $this->root . '/Movies', $this->root . '/Movies-link');

        self::assertTrue($this->guard->isWithin($this->root . '/Movies/Alpha', [$this->root . '/Movies-link']));
    }

    /**
     * Windows names a share's server in the case it was asked in, so a root and a folder under it
     * may land in two cases. The loopback administrative share stands in for a NAS.
     */
    public function testIsWithinIgnoresTheCaseAShareIsAskedIn(): void
    {
        if (!HostPlatform::current()->isWindows()) {
            self::markTestSkipped('Shares and their server case are Windows.');
        }
        $local = (string) realpath($this->root . '/Movies');
        $share = '\\\\localhost\\' . strtolower($local[0]) . '$' . substr($local, 2);
        if (!is_dir($share)) {
            self::markTestSkipped('This account cannot open the administrative share.');
        }
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([strtoupper($share)]));

        self::assertTrue($this->guard->isWithin($share . '\\Alpha', [strtoupper($share)]));
        self::assertNotNull($this->guard->rootContaining($share . '\\Alpha'));
    }

    public function testIsWithinAcceptsRootItself(): void
    {
        $root = (string) realpath($this->root . '/Movies');
        self::assertTrue($this->guard->isWithin($root, [$root]));
    }

    public function testIsWithinAcceptsNestedDirectory(): void
    {
        $root = (string) realpath($this->root . '/Movies');
        self::assertTrue($this->guard->isWithin($this->root . '/Movies/Alpha', [$root]));
    }

    public function testIsWithinRejectsSiblingOutsideRoots(): void
    {
        $root = (string) realpath($this->root . '/Movies');
        mkdir($this->root . '/Shows');
        self::assertFalse($this->guard->isWithin($this->root . '/Shows', [$root]));
    }

    public function testIsWithinRejectsTraversalEscapingRoot(): void
    {
        $root = (string) realpath($this->root . '/Movies');
        mkdir($this->root . '/Shows');
        // "Movies/../Shows" resolves outside the Movies root via realpath().
        self::assertFalse($this->guard->isWithin($this->root . '/Movies/../Shows', [$root]));
    }

    public function testIsWithinRejectsNonExistentPath(): void
    {
        $root = (string) realpath($this->root . '/Movies');
        self::assertFalse($this->guard->isWithin($this->root . '/Movies/nope', [$root]));
    }

    public function testIsWithinRejectsWhenNoRootsConfigured(): void
    {
        self::assertFalse($this->guard->isWithin($this->root . '/Movies', []));
    }

    /**
     * A sibling whose name merely starts with a root's name is not inside it, and this is
     * the containment check a copy and an import destination go through, not only the
     * picker's. A plain prefix test on the raw strings puts a file from `Movies2` inside
     * `Movies`.
     */
    public function testIsWithinIsNotFooledByASharedNamePrefix(): void
    {
        $root = (string) realpath($this->root . '/Movies');
        mkdir($this->root . '/Movies2/Beta', 0777, true);

        self::assertFalse($this->guard->isWithin($this->root . '/Movies2/Beta', [$root]));
    }

    /**
     * THE FILESYSTEM ROOT MEANS EVERYTHING, AND IT MEANS IT DELIBERATELY. It is what
     * {@see \App\Web\Services\ServerFilesystemRoots::roots()} hands the picker's server
     * scope, which is `/` on a POSIX host and each existing drive on Windows, so a root
     * that matched nothing under it would leave that scope unable to open a folder.
     */
    public function testIsWithinAcceptsEveryPathUnderTheFilesystemRoot(): void
    {
        $filesystemRoot = $this->filesystemRoot();

        self::assertTrue($this->guard->isWithin($this->root . '/Movies/Alpha', [$filesystemRoot]));
        self::assertTrue($this->guard->isWithin($filesystemRoot, [$filesystemRoot]));
    }

    /**
     * AN EMPTY ROOT ACCEPTS NOTHING, which is the other half of the rule above and the
     * reason the two cannot be told apart by trimming. A root trimmed of its separators
     * down to the empty string carries the prefix of the filesystem root, so on a POSIX
     * host every directory on the machine answered "inside the library" here. This is a
     * write-destination check for `ImportPlanBuilder`, `CopyFiles` and `ImportFiles` as
     * well as the picker's boundary, so it fails closed on a root that names no directory.
     */
    public function testIsWithinRejectsAnEmptyRoot(): void
    {
        self::assertFalse($this->guard->isWithin($this->root . '/Movies', ['']));
        self::assertFalse($this->guard->isWithin($this->filesystemRoot(), ['']));
    }

    /** A root spelled with a trailing separator is the same root. */
    public function testIsWithinAcceptsARootSpelledWithATrailingSeparator(): void
    {
        $root = (string) realpath($this->root . '/Movies');

        self::assertTrue($this->guard->isWithin(
            $this->root . '/Movies/Alpha',
            [$root . DIRECTORY_SEPARATOR],
        ));
    }

    /**
     * The root of the filesystem this test's directory lives on: `/` on a POSIX host, and
     * the drive root such as `C:\` on Windows, where each drive is a root of its own.
     */
    private function filesystemRoot(): string
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            return '/';
        }

        return substr((string) realpath($this->root), 0, 3);
    }

    // listChildDirectories()

    public function testListChildDirectoriesReturnsOnlyVisibleDirsSortedCaseInsensitively(): void
    {
        mkdir($this->root . '/Movies/zeta');
        mkdir($this->root . '/Movies/Beta');

        $children = $this->guard->listChildDirectories($this->root . '/Movies');

        self::assertSame(['Alpha', 'Beta', 'zeta'], array_column($children, 'name'));
        foreach ($children as $child) {
            self::assertSame($this->root . '/Movies' . DIRECTORY_SEPARATOR . $child['name'], $child['path']);
        }
    }

    public function testListChildDirectoriesExcludesHiddenAndFiles(): void
    {
        $children = $this->guard->listChildDirectories($this->root . '/Movies');

        $names = array_column($children, 'name');
        self::assertNotContains('.hidden', $names);
        self::assertNotContains('not-a-dir.txt', $names);
    }

    public function testListChildDirectoriesReturnsEmptyForFileOrMissingPath(): void
    {
        self::assertSame([], $this->guard->listChildDirectories($this->root . '/Movies/not-a-dir.txt'));
        self::assertSame([], $this->guard->listChildDirectories($this->root . '/does-not-exist'));
    }

    // outsideLibraryRefusal()

    /** The browser, the API and the webhook refuse an outside target naming the path and the setting. */
    public function testTheOutsideLibraryRefusalNamesThePath(): void
    {
        self::assertSame(
            'This task only runs on files in your library, and /downloads/corpus is not in it. Allow Tasks Outside Libraries in ' . SettingsPath::General->value . ' to run it there as a work folder.',
            LibraryPathGuard::outsideLibraryRefusal('/downloads/corpus'),
        );
    }

    /** The CLI's refusal names the flag that allows the run. */
    public function testTheOutsideLibraryRefusalCanNameTheFlag(): void
    {
        self::assertSame(
            'This task only runs on files in your library, and /downloads/corpus is not in it. Add --outside-library to run it there as a work folder.',
            LibraryPathGuard::outsideLibraryRefusal('/downloads/corpus', '--outside-library'),
        );
    }

    // pathsOutsideLibrary()

    /** A work folder is inside only for a caller that says tasks outside libraries are allowed. */
    public function testAWorkFolderCountsAsInsideOnlyWhenAskedFor(): void
    {
        $repository = self::createStub(LibraryRepository::class);
        $repository->method('listPathStrings')->willReturnCallback(
            static fn(?array $libraryIds = null, bool $includeWorkFolders = false): Result => Result::successWithArray(
                $includeWorkFolders ? ['/media/Movies', '/downloads'] : ['/media/Movies'],
            ),
        );
        $guard = new LibraryPathGuard($repository, self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class));
        $targets = ['/media/Movies/Dune', '/downloads/Show/e01.srt', '/elsewhere'];

        self::assertSame(['/downloads/Show/e01.srt', '/elsewhere'], $guard->pathsOutsideLibrary($targets));
        self::assertSame(['/elsewhere'], $guard->pathsOutsideLibrary($targets, includeWorkFolders: true));
    }

    // spellsLibraryFolder() and reachesLibraryFolder(), the folders Upload and Download reach

    /** The spelling is read alone, so a share a row or a request names is never asked. */
    public function testALibraryFolderIsSpelledWithoutAskingTheDisk(): void
    {
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->root . '/Movies']));
        $disk = new \Tests\Support\Files\InProcessDiskQuestions();
        $bounded = $this->guard->bounded(\Tests\Support\Files\ProbeGuardFactory::silentShare('//attacker/share', $disk));

        self::assertTrue($bounded->spellsLibraryFolder($this->root . '/Movies/Alpha'));
        self::assertFalse($bounded->spellsLibraryFolder($this->root . '/Movies/../Other'));
        self::assertFalse($bounded->spellsLibraryFolder('//attacker/share/x'));
        self::assertSame([], $disk->asked);
    }

    /** A folder reaches a library where it lands, so a linked folder that leads out does not. */
    public function testALinkedFolderThatLeadsOutReachesNoLibrary(): void
    {
        mkdir($this->root . '/Outside');
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->root . '/Movies']));
        $this->createDirectoryLink('symlink', $this->root . '/Outside', $this->root . '/Movies/Out');

        self::assertTrue($this->guard->reachesLibraryFolder($this->root . '/Movies/Alpha'));
        self::assertTrue($this->guard->spellsLibraryFolder($this->root . '/Movies/Out'));
        self::assertFalse($this->guard->reachesLibraryFolder($this->root . '/Movies/Out'));
        self::assertFalse($this->guard->reachesLibraryFolder($this->root . '/Movies/not-a-dir.txt'));
    }
}
