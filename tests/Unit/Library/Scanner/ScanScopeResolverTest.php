<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Config\Cli\RunOptions;
use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Core\Files\BindMounts;
use App\Core\Files\ConfiguredMounts;
use App\Core\Files\MountTable;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\PathReachability;
use App\Core\Utils\SettingsPath;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Scanner\ScanScopeResolver;
use App\Library\Scanner\ScanWalkRecord;
use App\Library\Scanner\ShareMountPoints;
use App\Library\ValueObjects\LostRootReason;
use App\Library\ValueObjects\UnreachableDirectory;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Files\InMemoryMountPointRecord;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The scan's scope pre-flight.
 *
 * The case that makes this class exist is an imported `config.json`: a user opened a
 * Linux configuration on Windows, so every library path named a directory that does not
 * exist on that machine. A scan pointed at one of those paths walked nothing, reported
 * `Scanned=0` and finished as a success, while the reconcile phase had already loaded
 * every live row under the same path and queued it for soft-delete. The resolver's job is
 * to keep those directories out of the scope entirely, and to make "nothing here exists"
 * a distinguishable answer rather than an empty one.
 */
final class ScanScopeResolverTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempRoot = '';

    public function testCliAllCoversEveryLibrary(): void
    {
        $root = $this->realDirectory();

        self::assertTrue($this->resolver([], runAll: true, libraryPaths: [$root])->resolve()->coversEveryLibrary);
    }

    public function testTargetPathsCoveringEveryLibraryUseBulkLookup(): void
    {
        $root = $this->realDirectory();
        $movies = $this->createTemporaryDirectory('scope-movies');

        self::assertTrue($this->resolver([$root, $movies], libraryPaths: [$root, $movies])->resolve()->coversEveryLibrary);
    }

    public function testAnAncestorPathCoversEveryLibraryBelowIt(): void
    {
        $root = $this->realDirectory();
        mkdir($root . '/Series');
        mkdir($root . '/Movies');

        self::assertTrue($this->resolver([$root], libraryPaths: [$root . '/Series', $root . '/Movies'])->resolve()->coversEveryLibrary);
    }

    public function testAFolderSubsetStaysTargetedEvenWithRunAll(): void
    {
        $root = $this->realDirectory();
        mkdir($root . '/Show');

        self::assertFalse($this->resolver([$root . '/Show'], runAll: true, libraryPaths: [$root])->resolve()->coversEveryLibrary);
    }

    public function testAFileScopeWithRunAllStaysTargeted(): void
    {
        $root = $this->realDirectory();

        self::assertFalse($this->resolver([], [$root . '/movie.mkv'], true, [$root])->resolve()->coversEveryLibrary);
    }

    public function testADroppedLibraryRootLeavesAPartialScan(): void
    {
        $root = $this->realDirectory();

        self::assertFalse($this->resolver([], runAll: true, libraryPaths: [$root, $root . '-offline'])->resolve()->coversEveryLibrary);
    }

    public function testWorkFoldersAreNotRequiredForEveryLibraryCoverage(): void
    {
        $root = $this->realDirectory();

        self::assertTrue($this->resolver([$root], libraryPaths: [$root], workFolderPaths: [$root . '/work'])->resolve()->coversEveryLibrary);
    }

    public function testAnEmptyLibraryConfigurationDoesNotMeanEveryLibrary(): void
    {
        self::assertFalse($this->resolver([], runAll: true)->resolve()->coversEveryLibrary);
    }

    /**
     * Folders a running scan takes in are checked as the run's own are, and walked as named,
     * because the walk that re-reads the configured scope would walk the whole run again.
     */
    public function testFoldersARunningScanTakesInAreWalkedAsNamedWhateverTheRunAsked(): void
    {
        $root = $this->realDirectory();
        $changed = $root . '/Changed';
        mkdir($changed);
        $resolver = $this->resolver([], runAll: true, libraryPaths: [$root]);

        $scope = $resolver->resolveFolders([$changed, $root . '/Gone Meanwhile']);

        // A folder deleted meanwhile stays in the scope, so the walk marks its rows missing.
        self::assertSame(
            [PathNormalizer::normalize($changed), PathNormalizer::normalize($root . '/Gone Meanwhile')],
            array_values($scope->directories),
        );
        self::assertFalse($scope->coversEveryLibrary);
        self::assertTrue($scope->walkAsNamed);
        self::assertTrue($scope->isNarrowed());
        self::assertFalse($resolver->resolve()->walkAsNamed, 'the run itself keeps its configured walk');
    }

    /**
     * A directory that really exists, so `is_dir()` says yes. Spelled the way the resolver
     * answers, which is the way it is stored ({@see PathNormalizer::normalize()}). A scope
     * entry becomes a byte range through `prefixRange()`, so a native separator in one would
     * be a range no stored row falls inside.
     */
    private function realDirectory(): string
    {
        if ($this->tempRoot === '') {
            $base = $this->createTemporaryDirectory('scanscope');
            $this->tempRoot = PathNormalizer::normalize(realpath($base) ?: $base);
        }

        return $this->tempRoot;
    }

    /**
     * @param list<string> $directories
     * @param list<string> $files
     * @param list<string> $libraryPaths
     * @param list<string> $workFolderPaths one work folder per path
     * @param list<string> $liveFiles the paths stored as live files
     * @param list<string> $closedFiles the paths stored only as rows a move or a deletion closed
     */
    private function resolver(
        array $directories,
        array $files = [],
        bool $runAll = false,
        array $libraryPaths = [],
        bool $ledgerHasFiles = false,
        array $workFolderPaths = [],
        array $liveFiles = [],
        ?ConfiguredMounts $mounts = null,
        ?ShareMountPoints $shares = null,
        array $closedFiles = [],
    ): ScanScopeResolver {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDirectories')->willReturn($directories);
        $runOptions->method('getFiles')->willReturn($files);
        $runOptions->method('isRunAll')->willReturn($runAll);

        $configured = [
            new Library('lib', 'Lib', '', array_map(
                static fn(string $path): LibraryPath => new LibraryPath($path, 'movie', 1, null, false),
                $libraryPaths,
            )),
        ];
        foreach ($workFolderPaths as $index => $path) {
            $configured[] = new Library('work' . $index, 'Work ' . $index, '', [new LibraryPath($path, 'unknown', 1, null, false)], LibraryKind::WorkFolder);
        }
        $registry = FixedLibraryRegistry::of($configured);

        $repository = self::mediaFileRepositoryReporting($ledgerHasFiles, $liveFiles, $closedFiles);

        return new ScanScopeResolver(
            $runOptions,
            $registry,
            self::createStub(LoggerInterface::class),
            $repository,
            $shares ?? new ShareMountPoints(
                new InMemoryMountPointRecord(),
                $repository,
                self::createStub(LoggerInterface::class),
                $mounts ?? new ConfiguredMounts('/nonexistent/fstab', '/nonexistent/mounts'),
                new MountTable('/nonexistent/mounts'),
            ),
        );
    }

    /**
     * Mounts as an fstab naming `$point` and a mount table that lists it only when
     * `$mounted` says so.
     */
    private function fstabMounting(string $point, bool $mounted): ConfiguredMounts
    {
        $escaped = str_replace(' ', '\040', $point);
        $fstab = $this->createTemporaryFile('fstab', 'fstab');
        file_put_contents($fstab, "UUID=1 / ext4 defaults 0 1\n//nas/share2 {$escaped} cifs soft,nofail 0 0\n");
        $table = $this->createTemporaryFile('mounts', 'mounts');
        file_put_contents($table, "/dev/sda1 / ext4 rw 0 0\n" . ($mounted ? "//nas/share2 {$escaped} cifs rw 0 0\n" : ''));

        return new ConfiguredMounts($fstab, $table);
    }

    /**
     * A scan of a folder a bind mount shows a second time inside a library reads the path the
     * library stores its files under, so it indexes no second title. A bind whose own path holds the
     * files keeps its own path.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('heldSpellings')]
    public function testAScanOfABindMountedFolderReadsThePathTheLibraryHolds(bool $mirrorHoldsFiles, string $expected): void
    {
        $library = PathNormalizer::toUnix($this->realDirectory());
        mkdir($library . '/Show (2010)/Season 01', 0777, true);
        mkdir($library . '/Mirror (2011)/Season 01', 0777, true);
        $mountInfo = $this->createTemporaryFile('mountinfo', 'mountinfo');
        file_put_contents($mountInfo, "22 1 8:1 / / rw - ext4 /dev/sda1 rw\n30 22 8:1 "
            . str_replace(' ', '\040', $library . '/Show (2010)') . ' ' . str_replace(' ', '\040', $library . '/Mirror (2011)') . " rw - ext4 /dev/sda1 rw\n");
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDirectories')->willReturn([$library . '/Mirror (2011)']);
        $runOptions->method('getFiles')->willReturn([]);
        $repository = self::createStub(MediaFileScopeRepository::class);
        $repository->method('hasLiveFilesUnderPath')->willReturnCallback(static fn(string $path): Result => Result::successWithBool(
            str_contains($path, $mirrorHoldsFiles ? 'Mirror' : 'Show (2010)'),
            'stub',
        ));
        $resolver = new ScanScopeResolver(
            $runOptions,
            FixedLibraryRegistry::of([new Library('lib', 'Lib', '', [new LibraryPath($library, 'series', 1, null, false)])]),
            self::createStub(LoggerInterface::class),
            $repository,
            new ShareMountPoints(new InMemoryMountPointRecord(), $repository, self::createStub(LoggerInterface::class), new ConfiguredMounts('/nonexistent/fstab', '/nonexistent/mounts'), new MountTable('/nonexistent/mounts')),
            bindMounts: new BindMounts($mountInfo),
        );

        $scope = $resolver->resolve();

        self::assertSame([$library . '/' . $expected], array_map(PathNormalizer::toUnix(...), $scope->directories));
        self::assertSame(!$mirrorHoldsFiles, $scope->isNarrowed(), 'A respelled directory is walked as resolved, not as the run named it.');
    }

    /** @return iterable<string, array{bool, string}> */
    public static function heldSpellings(): iterable
    {
        yield 'the library holds the original path' => [false, 'Show (2010)'];
        yield 'the library holds the bind' => [true, 'Mirror (2011)'];
    }

    /**
     * A share fstab mounts, unmounted, leaves its mount point, and a program writing into it
     * meanwhile gives the library folder entries. Measured on Debian 13 on 2026-11-11: a scan
     * then marked all 1,000 files of that share missing. The configuration says nothing is
     * mounted there, so the library and a folder gone beneath it are refused instead.
     */
    public function testALibraryUnderAnUnmountedFstabShareIsRefusedThoughItListsEntries(): void
    {
        $point = $this->realDirectory() . '/share2';
        $library = $point . '/Shows';
        mkdir($library . '/New Show (2026)', 0777, true);
        $gone = $library . '/Gone Show';

        $scope = $this->resolver([$library, $gone], libraryPaths: [$library], mounts: $this->fstabMounting($point, false))->resolve();

        self::assertSame([], $scope->directories);
        self::assertSame([], $scope->vanishedDirectories);
        self::assertSame([$library, $gone], UnreachableDirectory::paths($scope->unavailableDirectories));
        self::assertStringContainsString('Nothing is mounted at ' . $point, $scope->unavailableDirectories[0]->reason);
    }

    /**
     * A scan of a folder where an earlier scan saw a share mounted, now empty with nothing
     * mounted, is refused with that named, and a folder beside it is scanned.
     */
    public function testAnEmptyFolderWhereAScanSawAMountIsRefused(): void
    {
        $library = $this->realDirectory() . '/Films';
        $point = $library . '/Hand Film (2000)';
        mkdir($point, 0777, true);
        mkdir($library . '/Local Film (2001)');
        $table = $this->createTemporaryFile('mounts', 'mounts');
        file_put_contents($table, "/dev/sda1 / ext4 rw 0 0\n");
        $indexed = self::createStub(MediaFileScopeRepository::class);
        $indexed->method('spreadLiveFilePathsUnderPath')->willReturn(Result::successWithArray([$point . '/Hand Film (2000).mkv']));
        $shares = new ShareMountPoints(
            new InMemoryMountPointRecord([$point]),
            $indexed,
            self::createStub(LoggerInterface::class),
            new ConfiguredMounts('/nonexistent/fstab', '/nonexistent/mounts'),
            new MountTable($table),
        );

        $scope = $this->resolver([$point, $library . '/Local Film (2001)'], libraryPaths: [$library], ledgerHasFiles: true, shares: $shares)->resolve();

        self::assertSame([$library . '/Local Film (2001)'], $scope->directories);
        self::assertSame([$point], UnreachableDirectory::paths($scope->unavailableDirectories));
        self::assertSame(
            'Nothing is mounted at ' . $point . ', where an earlier scan saw a drive or network share mounted, so nothing'
            . ' indexed there was treated as deleted. Scan again once it is mounted. If the share at ' . $point
            . ' is gone for good, delete that folder, and the next scan marks its files missing.',
            $scope->unavailableDirectories[0]->reason,
        );
    }

    /**
     * A library-wide scan of a library that holds a recorded mount point with nothing mounted on
     * it walks the library and names that point as one the walk leaves out, with why, so a file
     * written into its bare folder is not indexed. A file a watcher names inside it is refused as
     * the folder would be.
     */
    public function testAnAwayShareInsideALibraryIsLeftOutOfTheWalkAndAFileInsideItIsRefused(): void
    {
        $library = $this->realDirectory() . '/Films';
        $point = $library . '/Lift to Hell (2013)';
        mkdir($point . '/Extras', 0777, true);
        $stray = $point . '/Extras/Stray Clip.mkv';
        file_put_contents($stray, 'x');
        mkdir($library . '/Local Film (2001)');
        $table = $this->createTemporaryFile('mounts', 'mounts');
        file_put_contents($table, "/dev/sda1 / ext4 rw 0 0\n");
        $indexed = self::createStub(MediaFileScopeRepository::class);
        $indexed->method('spreadLiveFilePathsUnderPath')->willReturn(Result::successWithArray([$point . '/Lift to Hell (2013).mkv']));
        $shares = new ShareMountPoints(
            new InMemoryMountPointRecord([$point]),
            $indexed,
            self::createStub(LoggerInterface::class),
            new ConfiguredMounts('/nonexistent/fstab', '/nonexistent/mounts'),
            new MountTable($table),
        );

        $scope = $this->resolver([], runAll: true, libraryPaths: [$library], ledgerHasFiles: true, shares: $shares)->resolve();
        $watched = $this->resolver([], [$stray], libraryPaths: [$library], ledgerHasFiles: true, shares: $shares)->resolve();

        self::assertSame([], $scope->unavailableDirectories);
        self::assertSame([$point => LostRootReason::RecordedUnmounted], $scope->awayShares);
        self::assertSame([$point], $scope->unopenedFolders());
        self::assertSame([], $watched->files);
        self::assertSame([$stray], UnreachableDirectory::paths($watched->unavailableDirectories));
        self::assertStringStartsWith('Nothing is mounted at ' . $point . ', where an earlier scan saw', $watched->unavailableDirectories[0]->reason);
    }

    /**
     * A share an earlier scan saw mounted on the library path itself is retired in the settings,
     * because deleting its folder would delete the library folder, which the scan then refuses.
     */
    public function testAnEmptyLibraryPathWhereAScanSawAMountSaysToRemoveThePath(): void
    {
        $library = $this->realDirectory() . '/Hand Films';
        mkdir($library . '/Stray Film (2002)', 0777, true);
        $table = $this->createTemporaryFile('mounts', 'mounts');
        file_put_contents($table, "/dev/sda1 / ext4 rw 0 0\n");
        $indexed = self::createStub(MediaFileScopeRepository::class);
        $indexed->method('spreadLiveFilePathsUnderPath')->willReturn(Result::successWithArray([$library . '/Hand Film (2000)/Hand Film (2000).mkv']));
        $shares = new ShareMountPoints(
            new InMemoryMountPointRecord([$library]),
            $indexed,
            self::createStub(LoggerInterface::class),
            new ConfiguredMounts('/nonexistent/fstab', '/nonexistent/mounts'),
            new MountTable($table),
        );

        $scope = $this->resolver([$library], libraryPaths: [$library], ledgerHasFiles: true, shares: $shares)->resolve();

        self::assertSame([$library], UnreachableDirectory::paths($scope->unavailableDirectories));
        $reason = $scope->unavailableDirectories[0]->reason;
        self::assertStringNotContainsString('delete that', $reason);
        self::assertStringEndsWith(
            'If the share at ' . $library . ' is gone for good, remove that path from its library in '
            . NameMark::fromStars("*Settings\u{00A0}→\u{00A0}Libraries*") . ' rather than delete the folder, because the folder is the library path itself.',
            $reason,
        );
    }

    /**
     * A stale or `noauto` fstab line over a folder that holds its indexed files is not a share
     * away. Measured on Debian 13 on 2026-11-11: such a library was refused on every scan, so a
     * new file was never indexed and a deletion never caught. It is walked.
     */
    public function testAnUnmountedFstabPointHoldingItsIndexedFilesIsWalked(): void
    {
        $point = $this->realDirectory() . '/local';
        $library = $point . '/Films';
        mkdir($library . '/Kept Film (1999)', 0777, true);
        $kept = $library . '/Kept Film (1999)/Kept Film (1999).mkv';
        $extras = [$library . '/Kept Film (1999)/Kept Film (1999) extra.mkv', $library . '/Kept Film (1999)/Kept Film (1999) trailer.mkv'];
        file_put_contents($kept, 'x');
        foreach ($extras as $extra) {
            file_put_contents($extra, 'x');
        }
        $gone = $library . '/Gone Film (1998)';

        $scope = $this->resolver(
            [$library, $gone],
            libraryPaths: [$library],
            liveFiles: [$kept, ...$extras, $gone . '/Gone Film (1998).mkv'],
            mounts: $this->fstabMounting($point, false),
        )->resolve();

        self::assertSame([$library, $gone], $scope->directories);
        self::assertSame([$gone], $scope->vanishedDirectories);
        self::assertSame([], $scope->unavailableDirectories);
    }

    /**
     * A program can write a share's file back under its old name while the share is away. One
     * indexed file of three on disk is not the share, so the library is still refused.
     */
    public function testAnUnmountedFstabPointHoldingFewOfItsIndexedFilesIsRefused(): void
    {
        $point = $this->realDirectory() . '/share2';
        $library = $point . '/Shows';
        mkdir($library . '/Show/Season 01', 0777, true);
        $rewritten = $library . '/Show/Season 01/Show - S01E01.mkv';
        file_put_contents($rewritten, 'x');

        $scope = $this->resolver(
            [$library],
            libraryPaths: [$library],
            liveFiles: [$rewritten, $library . '/Show/Season 01/Show - S01E02.mkv', $library . '/Show/Season 01/Show - S01E03.mkv'],
            mounts: $this->fstabMounting($point, false),
        )->resolve();

        self::assertSame([], $scope->directories);
        self::assertSame([$library], UnreachableDirectory::paths($scope->unavailableDirectories));
        self::assertStringContainsString('remove that line from /etc/fstab', $scope->unavailableDirectories[0]->reason);
    }

    /**
     * A run counts as named below its libraries only when every path lies strictly inside a
     * library path. One that names a library path, or a path outside them all, does not.
     */
    public function testOnlyPathsStrictlyInsideALibraryAreNamedBelowItsRoots(): void
    {
        $library = $this->realDirectory() . '/Films';
        mkdir($library . '/Film (2020)', 0777, true);
        $film = $library . '/Film (2020)';
        $outside = $this->realDirectory() . '/Elsewhere';

        self::assertTrue($this->resolver([$film], libraryPaths: [$library])->resolve()->namedOnlyBelowLibraryRoots);
        self::assertTrue($this->resolver([], [$film . '/Film (2020).mkv'], libraryPaths: [$library])->resolve()->namedOnlyBelowLibraryRoots);
        self::assertFalse($this->resolver([$library], libraryPaths: [$library])->resolve()->namedOnlyBelowLibraryRoots);
        self::assertFalse($this->resolver([$film, $library], libraryPaths: [$library])->resolve()->namedOnlyBelowLibraryRoots);
        self::assertFalse($this->resolver([$outside], libraryPaths: [$library])->resolve()->namedOnlyBelowLibraryRoots);
        self::assertFalse($this->resolver([], runAll: true, libraryPaths: [$library])->resolve()->namedOnlyBelowLibraryRoots);
    }

    /** Mounts as a mount table holding systemd's automount line at `$point`, with a share on it when `$mounted`. */
    private function automountAt(string $point, bool $mounted): ShareMountPoints
    {
        $table = $this->createTemporaryFile('mounts', 'mounts');
        file_put_contents($table, "/dev/sda1 / ext4 rw 0 0\nsystemd-1 {$point} autofs rw,relatime,fd=60,direct 0 0\n"
            . ($mounted ? "//nas/share1 {$point} cifs rw 0 0\n" : ''));

        return new ShareMountPoints(
            new InMemoryMountPointRecord(),
            self::mediaFileRepositoryReporting(false, []),
            self::createStub(LoggerInterface::class),
            new ConfiguredMounts('/nonexistent/fstab', $table),
            new MountTable($table),
        );
    }

    /**
     * An automount still idle after the root wait asked its folder is a share that failed to
     * mount. Each further question asks systemd for a mount, and on Debian 13 on 2026-11-11 the
     * checks here asked six times in one second, which stopped the automount for good. The
     * folders and files beneath it are refused without a question, whatever the disk holds.
     */
    public function testEverythingUnderAnIdleAutomountIsRefusedUnasked(): void
    {
        $point = $this->realDirectory() . '/auto';
        $library = $point . '/Films';
        mkdir($library . '/Film (2020)', 0777, true);
        $file = $library . '/Film (2020)/Film (2020).mkv';
        file_put_contents($file, 'x');

        $scope = $this->resolver([$library, $library . '/Gone (1999)'], [$file], libraryPaths: [$library], shares: $this->automountAt($point, false))->resolve();

        self::assertSame([], $scope->directories);
        self::assertSame([], $scope->files);
        self::assertSame([], $scope->vanishedDirectories);
        self::assertSame([$file, $library, $library . '/Gone (1999)'], UnreachableDirectory::paths($scope->unavailableDirectories));
        foreach ($scope->unavailableDirectories as $refused) {
            self::assertStringStartsWith('The share mounted on demand at ' . PathNormalizer::forDisplay($point) . ' did not mount', $refused->reason);
        }
    }

    /** Once the share is mounted on the automount point, the library is walked as usual. */
    public function testALibraryUnderAMountedAutomountIsWalked(): void
    {
        $point = $this->realDirectory() . '/auto';
        $library = $point . '/Films';
        mkdir($library . '/Film (2020)', 0777, true);

        $scope = $this->resolver([], runAll: true, libraryPaths: [$library], shares: $this->automountAt($point, true))->resolve();

        self::assertSame([], $scope->unavailableDirectories);
        self::assertTrue($scope->coversEveryLibrary);
    }

    /** Mounted, the same share is walked and a folder gone from it is a deletion. */
    public function testALibraryUnderAMountedFstabShareIsWalked(): void
    {
        $point = $this->realDirectory() . '/share2';
        $library = $point . '/Shows';
        mkdir($library . '/Kept Show', 0777, true);
        $gone = $library . '/Gone Show';

        $scope = $this->resolver([$library, $gone], libraryPaths: [$library], mounts: $this->fstabMounting($point, true))->resolve();

        self::assertSame([$library, $gone], $scope->directories);
        self::assertSame([$gone], $scope->vanishedDirectories);
        self::assertSame([], $scope->unavailableDirectories);
    }

    /**
     * A repository whose only answer is whether the ledger holds live rows under a path.
     *
     * The empty-root rule needs both halves. An empty directory AND rows indexed under
     * it. So every test that is not about that rule passes false and gets the behavior
     * the resolver had before it existed. A path in $liveFiles is stored as a live file,
     * and one in $closedFiles only as a row a move or a deletion closed.
     *
     * @param list<string> $liveFiles
     * @param list<string> $closedFiles
     */
    private static function mediaFileRepositoryReporting(bool $ledgerHasFiles, array $liveFiles = [], array $closedFiles = []): MediaFileScopeRepository
    {
        $repository = self::createStub(MediaFileScopeRepository::class);
        $repository->method('hasLiveFilesUnderPath')->willReturn(
            Result::successWithBool($ledgerHasFiles, 'stub'),
        );
        $repository->method('isStoredFile')->willReturnCallback(
            static fn(string $path): Result => Result::successWithBool(in_array($path, [...$liveFiles, ...$closedFiles], true), 'stub'),
        );
        $repository->method('spreadLiveFilePathsUnderPath')->willReturnCallback(
            static fn(string $path): Result => Result::successWithArray(array_values(array_filter(
                $liveFiles,
                static fn(string $file): bool => str_starts_with($file, $path . '/'),
            )), 'stub'),
        );

        return $repository;
    }

    /**
     * A resolver whose ledger read fails, with a logger that must hear about it.
     *
     * @param list<string> $directories
     */
    private function resolverWithUnreadableLedger(array $directories, LoggerInterface $logger): ScanScopeResolver
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDirectories')->willReturn($directories);
        $runOptions->method('getFiles')->willReturn([]);
        $runOptions->method('isRunAll')->willReturn(false);

        $registry = self::createStub(LibraryRegistry::class);
        $configured = [new Library('lib', 'Lib', '', [])];
        $registry->method('getLibraries')->willReturn($configured);
        $registry->method('getLibrariesAndWorkFolders')->willReturn($configured);

        $repository = self::createStub(MediaFileScopeRepository::class);
        $repository->method('hasLiveFilesUnderPath')
            ->willReturn(Result::databaseFailure('media_files unreadable'));
        $repository->method('isStoredFile')->willReturn(Result::successWithBool(false, 'stub'));

        return new ScanScopeResolver($runOptions, $registry, $logger, $repository, InMemoryMountPointRecord::noShares($repository));
    }

    /** The database keeps the folders of a library whose path names no folder, and a scan leaves them alone. */
    public function testAFolderNoPathHoldsIsNotScannedWhileAPathNamesNoFolder(): void
    {
        $root = $this->createTemporaryDirectory('refused-path');
        foreach (['kept', 'stored'] as $folder) {
            mkdir($root . '/' . $folder);
            touch($root . '/' . $folder . '/a.mkv');
        }
        $kept = PathNormalizer::normalize($root . '/kept');
        $stored = PathNormalizer::normalize($root . '/stored');
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDirectories')->willReturn([$kept, $stored]);
        $runOptions->method('getFiles')->willReturn([$stored . '/a.mkv']);
        $repository = self::mediaFileRepositoryReporting(true, []);

        foreach ([[['path' => ' /']], []] as $refused) {
            $registry = FixedLibraryRegistry::of([
                new Library('kept', 'Kept', '', [new LibraryPath($kept, 'movie', 1, null, false)]),
                new Library('films', 'Films', '', [], refusedPaths: $refused),
            ]);
            $scope = new ScanScopeResolver($runOptions, $registry, self::createStub(LoggerInterface::class), $repository, InMemoryMountPointRecord::noShares($repository))->resolve();
            $skipped = array_map(static fn(\App\Library\ValueObjects\UnreachableDirectory $directory): string => $directory->path, $scope->unavailableDirectories);

            self::assertSame($refused === [] ? [] : [$stored . '/a.mkv', $stored], $skipped);
            self::assertContains($kept, $scope->directories);
            self::assertSame($refused === [], in_array($stored, $scope->directories, true));
        }
    }

    /**
     * An empty root whose ledger cannot be read is refused, not walked.
     *
     * Walking it hands the reconcile every row indexed beneath it, and a database that
     * will not answer is not evidence that the user emptied the folder on purpose.
     */
    public function testAnEmptyRootWhoseLedgerCannotBeReadIsUnavailable(): void
    {
        $library = $this->realDirectory();

        $scope = $this->resolverWithUnreadableLedger([$library], self::createStub(LoggerInterface::class))->resolve();

        self::assertSame([], $scope->directories, 'a root the guard could not clear must not be reconciled');
        self::assertSame([$library], UnreachableDirectory::paths($scope->unavailableDirectories));
        self::assertStringContainsString('could not be asked', $scope->unavailableDirectories[0]->reason);
    }

    /** The refusal is logged at error level, or it is a scan that skips a root in silence. */
    public function testAnUnreadableLedgerIsLoggedAsAnError(): void
    {
        $library = $this->realDirectory();

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('error')
            ->with(self::stringContains('Could not check indexed files under'), 'ScanScopeResolver');

        $this->resolverWithUnreadableLedger([$library], $logger)->resolve();
    }

    /** A root that holds files never asks the ledger, so a read failure cannot reach it. */
    public function testAPopulatedRootIsScannedEvenWhenTheLedgerCannotBeRead(): void
    {
        $library = $this->populatedDirectory();

        $scope = $this->resolverWithUnreadableLedger([$library], self::createStub(LoggerInterface::class))->resolve();

        self::assertSame([$library], $scope->directories);
        self::assertSame([], UnreachableDirectory::paths($scope->unavailableDirectories));
    }

    public function testAnExistingDirectoryScopeIsPassedThroughUntouched(): void
    {
        $directory = $this->realDirectory();

        $scope = $this->resolver([$directory])->resolve();

        self::assertSame([$directory], $scope->directories);
        self::assertSame([], UnreachableDirectory::paths($scope->unavailableDirectories));
        self::assertFalse($scope->isNarrowed());
        self::assertFalse($scope->isFullyUnavailable());
    }

    /**
     * The reported bug, reduced: every configured path belongs to another machine.
     * The caller has to be able to tell this apart from "scan the whole library", and
     * {@see \App\Library\ValueObjects\ScanScope::isFullyUnavailable()} is how.
     */
    public function testAScopeWhoseDirectoriesAllMissLeavesNothingToScan(): void
    {
        $scope = $this->resolver(['/mnt/user/media/Movies', '/mnt/user/media/Series'])->resolve();

        self::assertSame([], $scope->directories);
        self::assertSame(['/mnt/user/media/Movies', '/mnt/user/media/Series'], UnreachableDirectory::paths($scope->unavailableDirectories));
        self::assertTrue($scope->isFullyUnavailable());
    }

    /**
     *  A dropped directory carries WHY it was dropped, decided here.
     *
     * The path used to travel alone, so every report of this situation could only say
     * *this machine cannot open it*. True, and the reader's next question every single
     * time. The reason is worked out at the moment of the refusal rather than looked up
     * downstream: by the time the outcome sentence is written the mount may be back, and
     * a re-probe would either contradict the run's own decision or pay another network
     * timeout to agree with it.
     *
     * The wording belongs to {@see \App\Core\Utils\PathReachability} and is pinned in
     * that class's test. What is asserted here is that a reason arrives at all, and that
     * it is the app's single authority for the question rather than a second opinion
     * invented on this route.
     */
    public function testADroppedDirectoryCarriesTheReasonItCouldNotBeOpened(): void
    {
        $scope = $this->resolver(['/mnt/user/media/Movies'])->resolve();

        $dropped = $scope->unavailableDirectories[0];
        self::assertSame('/mnt/user/media/Movies', $dropped->path);
        self::assertTrue($dropped->hasReason(), 'a missing directory always has something to say');
        self::assertSame(
            PathReachability::explain('/mnt/user/media/Movies'),
            $dropped->reason,
            'the reason is PathReachability\'s answer, not a second opinion',
        );
        self::assertStringContainsString('/mnt/user/media/Movies: ', $dropped->describe());
    }

    public function testAMissingDirectoryIsDroppedWhileTheRestOfTheScopeSurvives(): void
    {
        $directory = $this->realDirectory();

        $scope = $this->resolver([$directory, '/mnt/user/media/Movies'])->resolve();

        self::assertSame([$directory], $scope->directories);
        self::assertSame(['/mnt/user/media/Movies'], UnreachableDirectory::paths($scope->unavailableDirectories));
        self::assertTrue($scope->isNarrowed());
        self::assertFalse($scope->isFullyUnavailable());
    }

    // The scope is SPELLED, not only checked

    // Everything downstream compares the scope against STORED paths. The live-file
    // snapshot, the start-of-scan dedupe, the cleanup scope, the slice ranges, and those
    // comparisons are byte-wise (PathNormalizer::prefixRange() is case-sensitive by
    // construction). A scope entry cased the way the USER typed it rather than the way
    // config spells the library therefore matches none of the rows it is about to
    // reconcile: the snapshot comes back empty, every already-indexed file classifies as
    // New, and the library is inserted a second time underneath itself.

    public function testATypedScopeIsRespelledOntoTheConfiguredLibraryRoot(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            self::markTestSkipped('Only a case-insensitive filesystem resolves a miscased scope entry.');
        }

        $configured = $this->realDirectory();
        // What a path pasted out of Explorer looks like next to a config that disagrees.
        // Shouted, and in the native separators Explorer hands out.
        $typed = strtoupper(str_replace('/', DIRECTORY_SEPARATOR, $configured));

        $scope = $this->resolver([$typed], libraryPaths: [$configured])->resolve();

        self::assertSame([$configured], $scope->directories);
        self::assertSame([], UnreachableDirectory::paths($scope->unavailableDirectories));
    }

    /**
     * The unavailable list is read by a human checking their config against their mounts,
     * so it keeps the spelling they wrote. Resolving a path that does not exist is not
     * possible anyway, and echoing a rewritten one back would only obscure the typo.
     */
    public function testAnUnavailableDirectoryIsReportedAsTheUserSpelledIt(): void
    {
        $scope = $this->resolver(['/mnt/user/media/Movies'])->resolve();

        self::assertSame(['/mnt/user/media/Movies'], UnreachableDirectory::paths($scope->unavailableDirectories));
    }

    /**
     * A `--file` entry is allowed to be gone: handing the scan a vanished path is how a
     * single row gets soft-deleted, so files must never be treated as an unavailable scope.
     */
    public function testAMissingFileIsNotAnUnavailableScope(): void
    {
        $scope = $this->resolver([], ['/mnt/user/media/Movies/gone.mkv'])->resolve();

        self::assertSame(['/mnt/user/media/Movies/gone.mkv'], $scope->files);
        self::assertSame([], UnreachableDirectory::paths($scope->unavailableDirectories));
        self::assertFalse($scope->isFullyUnavailable());
    }

    /**
     *  A healthy library-wide run stays UNSCOPED. Naming the library paths would look
     * equivalent and is not: an unscoped snapshot also covers live rows that sit outside
     * every configured library path, and those rows would silently stop being reconciled.
     */
    public function testAHealthyRunAllStaysUnscoped(): void
    {
        $scope = $this->resolver([], [], runAll: true, libraryPaths: [$this->realDirectory()])->resolve();

        self::assertSame([], $scope->directories);
        self::assertSame([], UnreachableDirectory::paths($scope->unavailableDirectories));
        self::assertFalse($scope->isNarrowed());
    }

    /**
     * With one library path offline the run cannot stay unscoped: an unscoped snapshot
     * would pull in that library's rows, none of which the walk can produce, and every one
     * of them would read as vanished.
     */
    public function testRunAllNarrowsToTheLibraryPathsThatExist(): void
    {
        $directory = $this->realDirectory();

        $scope = $this->resolver(
            [],
            [],
            runAll: true,
            libraryPaths: [$directory, '/mnt/user/media/Movies'],
        )->resolve();

        self::assertSame([$directory], $scope->directories);
        self::assertSame(['/mnt/user/media/Movies'], UnreachableDirectory::paths($scope->unavailableDirectories));
        self::assertTrue($scope->isNarrowed());
    }

    /** A library-wide run names library paths alone. A work folder is never part of one. */
    public function testRunAllNeverNarrowsOntoAWorkFolder(): void
    {
        $library = $this->realDirectory() . '/library';
        $workFolder = $this->realDirectory() . '/downloads';
        mkdir($library . '/Film', 0777, true);
        mkdir($workFolder . '/Release', 0777, true);

        $scope = $this->resolver(
            [],
            [],
            runAll: true,
            libraryPaths: [$library, '/mnt/user/media/Movies'],
            workFolderPaths: [$workFolder],
        )->resolve();

        self::assertSame([$library], $scope->directories);
    }

    /**
     * A targeted scan of a work folder reconciles it like a library. A folder gone from inside
     * a work folder that is still on disk is a deletion, which only the work folder can vouch for.
     */
    public function testAFolderMissingFromInsideAWorkFolderIsADeletion(): void
    {
        $workFolder = $this->realDirectory() . '/downloads';
        mkdir($workFolder . '/Other', 0777, true);
        $gone = $workFolder . '/Release';

        $scope = $this->resolver([$gone], workFolderPaths: [$workFolder])->resolve();

        self::assertSame([$gone], $scope->vanishedDirectories);
    }

    public function testRunAllWithEveryLibraryPathOfflineLeavesNothingToScan(): void
    {
        $scope = $this->resolver([], [], runAll: true, libraryPaths: ['/mnt/user/media/Movies'])->resolve();

        self::assertTrue($scope->isFullyUnavailable());
    }

    /**
     * No scope and no run-all is not a failure. It is the CLI's "you gave me nothing"
     * no-op, which {@see \App\Library\Scanner\FileSearch::search()} already reports. Expanding
     * the library paths here would turn it into a whole-library pre-flight that the run
     * was never going to perform.
     */
    public function testAnEmptyScopeWithoutRunAllIsNotInspected(): void
    {
        $scope = $this->resolver([], [], runAll: false, libraryPaths: ['/mnt/user/media/Movies'])->resolve();

        self::assertSame([], $scope->directories);
        self::assertSame([], UnreachableDirectory::paths($scope->unavailableDirectories));
        self::assertFalse($scope->isFullyUnavailable());
    }

    public function testBlankAndDuplicateEntriesAreCleanedOutOfTheScope(): void
    {
        $directory = $this->realDirectory();

        $scope = $this->resolver([$directory, '  ', $directory])->resolve();

        self::assertSame([$directory], $scope->directories);
    }

    // A missing directory is two situations

    // "Not on disk" used to mean one thing, drop it, and that refusal was built for
    // the case above: an imported config naming another machine's mounts. The commonest
    // way to hand a scan a directory that is not there is far more ordinary, and means
    // the opposite: the user deleted a folder, and something (a watcher, the scan box)
    // pointed a scan at it. The question that separates them is whether the configured
    // library path owning the entry is itself on disk. See ScanScope for why that is
    // evidence, and why acting on it is not a license a library-wide scan lacked.

    /**
     * The deletion case. The library is mounted and readable; one folder inside it is
     * gone. It stays in the scope, so the snapshot loads its rows and reconcile marks
     * them missing, and it is reported separately, because a run over a folder that no
     * longer exists walks nothing and its counters cannot say what it did.
     */
    public function testAFolderMissingFromInsideALiveLibraryIsADeletionAndStaysInScope(): void
    {
        $library = $this->liveLibrary();
        $gone = $library . '/Second Time is a Charm (2019)';

        $scope = $this->resolver([$gone], libraryPaths: [$library])->resolve();

        self::assertSame([$gone], $scope->directories, 'reconcile only reaches what is in scope');
        self::assertSame([$gone], $scope->vanishedDirectories);
        self::assertTrue($scope->hasVanishedDirectories());
        self::assertSame([], UnreachableDirectory::paths($scope->unavailableDirectories));
        self::assertFalse(
            $scope->isFullyUnavailable(),
            'a scope of nothing but a deleted folder still has work to do — refusing it is the bug',
        );
    }

    /**
     *  The dead mount, which must keep the old refusal. The library path is the thing
     * that vouches for the storage, so it cannot vouch for itself: believing a missing
     * library root soft-deletes the entire index of a library that is merely unplugged.
     *
     * `LibraryPathMatcher::match()` matches an equal path as well as a descendant, so
     * this only stays refused because the resolver excludes the equal case explicitly.
     */
    public function testAMissingLibraryPathIsNeverTreatedAsADeletion(): void
    {
        $scope = $this->resolver(
            ['/mnt/user/media/Movies'],
            libraryPaths: ['/mnt/user/media/Movies'],
        )->resolve();

        self::assertSame([], $scope->vanishedDirectories);
        self::assertSame(['/mnt/user/media/Movies'], UnreachableDirectory::paths($scope->unavailableDirectories));
        self::assertTrue($scope->isFullyUnavailable());
    }

    /**
     * The same dead mount, reached from a folder inside it. The shape a watcher event
     * or a scheduled scoped scan actually arrives in. Nothing about the storage is
     * observable, so nothing about the folder is concluded.
     */
    public function testAFolderUnderAMissingLibraryPathIsUnreachableStorageNotADeletion(): void
    {
        $scope = $this->resolver(
            ['/mnt/user/media/Movies/Gone (2019)'],
            libraryPaths: ['/mnt/user/media/Movies'],
        )->resolve();

        self::assertSame([], $scope->vanishedDirectories);
        self::assertSame(['/mnt/user/media/Movies/Gone (2019)'], UnreachableDirectory::paths($scope->unavailableDirectories));
        self::assertTrue($scope->isFullyUnavailable());
    }

    /**
     * A scope entry that names a file on disk, such as a loose film from the watcher or a
     * file path given to `--dir`, is scanned as that one file. The folder holding a loose
     * film is the library root, which would otherwise be walked whole for one film.
     */
    public function testADirectoryScopeThatNamesAFileIsScannedAsThatFile(): void
    {
        $library = $this->realDirectory();
        $file = $library . '/loose.mkv';
        file_put_contents($file, 'x');

        $scope = $this->resolver([$file], libraryPaths: [$library])->resolve();

        self::assertSame([], $scope->directories);
        self::assertSame([], $scope->vanishedDirectories);
        self::assertSame([], $scope->unavailableDirectories);
        self::assertSame([$file], $scope->files);
        // The walk takes this scope rather than the run's options, which still name a folder.
        // Measured on Windows on 2026-11-11, without it a --dir naming a loose film walked
        // nothing and scanned 0 files.
        self::assertTrue($scope->isNarrowed());
    }

    /**
     * A folder the root wait gave up on is refused before anything opens it, and so is every
     * entry inside it, whether a folder or a file. A folder it did not give up on is resolved
     * as usual.
     */
    public function testEntriesInsideAFolderGivenUpOnAreRefusedUnopened(): void
    {
        $live = $this->liveLibrary();
        $silent = '//nas-silent/media/Films';

        $scope = $this->resolver(
            [$silent . '/Film (2010)', $live],
            files: [$silent . '/Loose (2011).mkv'],
            libraryPaths: [$silent, $live],
        )->resolve([$silent]);

        self::assertSame([$live], $scope->directories);
        self::assertSame([], $scope->files);
        self::assertSame(
            [$silent . '/Loose (2011).mkv', $silent . '/Film (2010)'],
            UnreachableDirectory::paths($scope->unavailableDirectories),
        );
        self::assertStringContainsString('did not answer within the 2 minutes the scan waits for silent folders', $scope->unavailableDirectories[0]->reason);
    }

    /**
     * A folder refused at once because its share was already marked says so and that Tabularr
     * scans it once the share answers, rather than naming a wait the scan never made.
     */
    public function testAFolderOnAMarkedShareSaysItIsScannedOnceItAnswers(): void
    {
        $live = $this->liveLibrary();
        $silent = '//nas-silent/media/Films';

        $scope = $this->resolver([$silent . '/Film (2010)', $live], libraryPaths: [$silent, $live])->resolve([$silent], [$silent]);

        self::assertSame([$silent . '/Film (2010)'], UnreachableDirectory::paths($scope->unavailableDirectories));
        self::assertSame(\App\Library\Scanner\LibraryRootWait::MARKED_REASON, $scope->unavailableDirectories[0]->reason);
        self::assertStringContainsString('Tabularr scans it once the share answers again.', $scope->unavailableDirectories[0]->reason);
    }

    /** A library-wide run with one library given up on scans the others and keeps that one's rows. */
    public function testALibraryWideRunGoesOnWithoutALibraryGivenUpOn(): void
    {
        $live = $this->liveLibrary();
        $silent = '//nas-silent/media/Films';

        $scope = $this->resolver([], runAll: true, libraryPaths: [$silent, $live])->resolve([$silent]);

        self::assertSame([$live], $scope->directories);
        self::assertSame([$silent], UnreachableDirectory::paths($scope->unavailableDirectories));
        self::assertFalse($scope->isFullyUnavailable());
    }

    /**
     * A silent folder strictly inside a root is a share the walk leaves unopened while the
     * library around it is scanned. A silent root is refused whole and is not one.
     */
    public function testASilentFolderInsideALibraryIsNamedAsASilentShare(): void
    {
        $live = $this->liveLibrary();
        $nested = $live . '/share';
        $silentRoot = '//nas-silent/media/Films';

        $scope = $this->resolver([], runAll: true, libraryPaths: [$silentRoot, $live])->resolve([$nested, $silentRoot]);

        self::assertSame([$live], $scope->directories);
        self::assertSame([$nested], $scope->silentShares);
        self::assertSame([$silentRoot], UnreachableDirectory::paths($scope->unavailableDirectories));
    }

    /**
     * No configured library owns it, so there is no root to check and no evidence of
     * anything. A `--dir` for another machine, or a path typed wrong.
     */
    public function testAMissingFolderNoLibraryOwnsIsUnreachableStorage(): void
    {
        $scope = $this->resolver(
            ['/somewhere/else/Gone (2019)'],
            libraryPaths: [$this->realDirectory()],
        )->resolve();

        self::assertSame([], $scope->vanishedDirectories);
        self::assertSame(['/somewhere/else/Gone (2019)'], UnreachableDirectory::paths($scope->unavailableDirectories));
    }

    /** A deletion narrows nothing away: the live half of the scope is walked as usual. */
    public function testADeletionAlongsideALiveDirectoryLeavesBothInScope(): void
    {
        $library = $this->liveLibrary();
        $gone = $library . '/Gone (2019)';

        $scope = $this->resolver([$library, $gone], libraryPaths: [$library])->resolve();

        self::assertSame([$library, $gone], $scope->directories);
        self::assertSame([$gone], $scope->vanishedDirectories);
        self::assertSame([], UnreachableDirectory::paths($scope->unavailableDirectories));
    }

    /**
     *  The spelling trap, and the one failure of this feature that would be completely
     * silent. A vanished entry cannot go through `canonicalize()`, that resolves through
     * the filesystem and answers `false` for a path that is not there. So it is
     * `respell()`ed instead. Skip that and the entry keeps the caller's casing, matches
     * none of the rows it was added to reconcile, and the deletion does nothing at all
     * while the run reports a clean success.
     */
    public function testAVanishedFolderIsNormalizedEvenWhenTheCasingAlreadyAgrees(): void
    {
        $library = $this->liveLibrary();

        // A trailing slash is the version of the trap that needs no case-insensitive
        // filesystem to demonstrate, and it is not hypothetical: paths arrive here typed
        // into the scan box and pasted out of shells. Left alone it becomes the prefix
        // range `…/Gone (2019)//`, which no stored row falls inside. An empty snapshot,
        // and a deletion that silently reconciles nothing.
        $scope = $this->resolver([$library . '/Gone (2019)/'], libraryPaths: [$library])->resolve();

        self::assertSame([$library . '/Gone (2019)'], $scope->vanishedDirectories);
    }

    /**
     * A loose film gone from a library root reaches the scan as the film's own path. Stored as a
     * live file, it is a scope file, so its one row is soft-deleted and the run does not report
     * a folder that is no longer on disk.
     */
    public function testAVanishedPathStoredAsAFileIsAScopeFileRatherThanAVanishedFolder(): void
    {
        $library = $this->liveLibrary();
        $film = $library . '/Gone (2011).mkv';

        $scope = $this->resolver([$film, $library . '/Gone (2019)'], libraryPaths: [$library], liveFiles: [$film])->resolve();

        self::assertSame([$film], $scope->files);
        self::assertSame([$library . '/Gone (2019)'], $scope->directories);
        self::assertSame([$library . '/Gone (2019)'], $scope->vanishedDirectories);
        self::assertTrue($scope->isNarrowed());
    }

    /**
     * A loose film a task renamed leaves only a closed row at its old name, and the watcher then
     * names that name. It is still a scope file, which closes nothing, so the run does not report
     * a folder that is no longer on disk and says nothing was marked missing.
     */
    public function testAVanishedPathStoredOnlyAsAClosedFileIsAScopeFile(): void
    {
        $library = $this->liveLibrary();
        $film = $library . '/Heat.1995.1080p.mkv';

        $scope = $this->resolver([$film], libraryPaths: [$library], closedFiles: [$film])->resolve();

        self::assertSame([$film], $scope->files);
        self::assertSame([], $scope->directories);
        self::assertSame([], $scope->vanishedDirectories);
    }

    /**
     * An unmounted share leaves its mount point as an empty directory, which vouches for
     * nothing. A loose film named there by a watch scan, and a folder beside it, keep their
     * rows rather than reading as deleted.
     */
    public function testAnEmptyLibraryPathVouchesForNothingGoneBeneathIt(): void
    {
        $library = $this->realDirectory();
        $film = $library . '/Gone (2011).mkv';
        $folder = $library . '/Gone (2019)';

        $scope = $this->resolver([$film, $folder], libraryPaths: [$library], liveFiles: [$film])->resolve();

        self::assertSame([], $scope->files);
        self::assertSame([], $scope->directories);
        self::assertSame([], $scope->vanishedDirectories);
        self::assertSame([$film, $folder], UnreachableDirectory::paths($scope->unavailableDirectories));
        self::assertStringContainsString('is there but empty', $scope->unavailableDirectories[0]->reason);
        self::assertStringNotContainsString('misspelled', $scope->unavailableDirectories[0]->reason);
    }

    /**
     * A Linux SMB mount whose server stopped answering opens and then lists nothing, with no
     * error, as a soft CIFS mount did on Debian 13 in the lab on 2026-11-27. The share is
     * mounted, so the reason says it lists nothing rather than that nothing is mounted.
     */
    public function testAnEmptyLibraryPathOnAMountedShareSaysTheShareListsNothing(): void
    {
        $library = $this->realDirectory();
        $table = $this->createTemporaryFile('mounts', 'mounts');
        file_put_contents($table, "/dev/sda1 / ext4 rw 0 0\n//nas/media " . str_replace(' ', '\040', $library) . " cifs rw,soft 0 0\n");
        $repository = self::mediaFileRepositoryReporting(true, []);
        $shares = new ShareMountPoints(
            new InMemoryMountPointRecord(),
            $repository,
            self::createStub(LoggerInterface::class),
            new ConfiguredMounts('/nonexistent/fstab', $table),
            new MountTable($table),
        );

        $title = $library . '/Show (2010)';
        $scope = $this->resolver([$library, $title], libraryPaths: [$library], ledgerHasFiles: true, shares: $shares)->resolve();

        self::assertSame([], $scope->directories);
        self::assertSame([$library, $title], UnreachableDirectory::paths($scope->unavailableDirectories));
        self::assertSame(
            'Its library folder ' . $library . ' is on a network share that is mounted, but the share lists nothing, which is'
            . ' what a share looks like when its server stops answering, so nothing indexed there was treated as deleted.'
            . ' Scan again once the share answers. If you really did empty it, remove the path in ' . NameMark::of(SettingsPath::Libraries->value) . ' or'
            . ' purge its scanned data there.',
            $scope->unavailableDirectories[1]->reason,
            'a title folder beneath it says the same',
        );
        self::assertSame(
            'The folder is on a network share that is mounted, but the share lists nothing, and this library has files indexed'
            . ' under it. That is what a share looks like when its server stops answering, so nothing indexed there was treated'
            . ' as deleted. Scan again once the share answers. If you really did empty it, remove the path in ' . NameMark::of(SettingsPath::Libraries->value)
            . ' or purge its scanned data there.',
            $scope->unavailableDirectories[0]->reason,
        );
    }

    /**
     * A share's mount point that the mount table lists does not open when its server stops
     * answering, and a soft SMB mount on Debian 13 then failed its stat with an error that is not
     * one of a failed share's. The folder is no misspelling, because a share is mounted there.
     */
    public function testAMountedSharesFolderThatDoesNotOpenIsASilentShare(): void
    {
        $point = $this->realDirectory() . '/smb';
        $table = $this->createTemporaryFile('mounts', 'mounts');
        file_put_contents($table, "/dev/sda1 / ext4 rw 0 0\n//nas/media " . $point . " cifs rw,soft 0 0\n");
        $repository = self::mediaFileRepositoryReporting(true, []);
        $shares = new ShareMountPoints(
            new InMemoryMountPointRecord(),
            $repository,
            self::createStub(LoggerInterface::class),
            new ConfiguredMounts('/nonexistent/fstab', $table),
            new MountTable($table),
        );

        $scope = $this->resolver([$point], libraryPaths: [$point], ledgerHasFiles: true, shares: $shares)->resolve();

        self::assertSame([$point], UnreachableDirectory::paths($scope->unavailableDirectories));
        self::assertSame(
            'Its share did not answer, so the folder could not be opened. The folder may still be there. Check that the share'
            . ' is mounted here and that its server is up.',
            $scope->unavailableDirectories[0]->reason,
        );
    }

    /**
     * A share mounted inside a library leaves an ordinary folder when it unmounts, empty or
     * gone, while the library around it still lists its titles. A targeted scan of it, or of a
     * title inside it, is refused with the mount point named, rather than read as an emptied
     * folder or a deletion.
     */
    public function testAnEntryInsideAnUnmountedNestedShareIsRefused(): void
    {
        $library = $this->liveLibrary();
        $mount = $library . '/nas';
        mkdir($mount);
        $title = $mount . '/Gone (2019)';

        $scope = $this->resolver([$mount, $title], libraryPaths: [$library], ledgerHasFiles: true, mounts: $this->fstabMounting($mount, false))->resolve();

        self::assertSame([], $scope->directories);
        self::assertSame([], $scope->vanishedDirectories);
        self::assertSame([$mount, $title], UnreachableDirectory::paths($scope->unavailableDirectories));
        self::assertStringContainsString('Nothing is mounted at ' . $mount . ', where /etc/fstab mounts', $scope->unavailableDirectories[0]->reason);
        self::assertSame($scope->unavailableDirectories[0]->reason, $scope->unavailableDirectories[1]->reason);
    }

    /** Without the fstab line the same empty folder is one the user emptied, as before. */
    public function testWithoutAConfiguredShareAnEmptiedFolderIsStillReconciled(): void
    {
        $library = $this->liveLibrary();
        $folder = $library . '/nas';
        mkdir($folder);

        $scope = $this->resolver([$folder], libraryPaths: [$library], ledgerHasFiles: true)->resolve();

        self::assertSame([$folder], $scope->directories);
        self::assertSame([], $scope->unavailableDirectories);
    }

    public function testAVanishedFolderIsRespelledOntoTheConfiguredLibraryRoot(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            self::markTestSkipped('Only a case-insensitive filesystem resolves a miscased scope entry.');
        }

        $library = $this->liveLibrary();
        $typed = strtoupper(str_replace('/', DIRECTORY_SEPARATOR, $library)) . '\\GONE (2019)';

        $scope = $this->resolver([$typed], libraryPaths: [$library])->resolve();

        self::assertSame([$library . '/GONE (2019)'], $scope->vanishedDirectories);
        self::assertSame([$library . '/GONE (2019)'], $scope->directories);
    }

    // The three shapes a library root fails in

    // Measured on a Debian 13 guest against a 12-file library, one shape at a time:

    // root absent      live=12 missing=0   the scan refuses outright
    // root unreadable  live=12 missing=0   the walk keeps what it cannot see
    // root EMPTY       live=0  missing=12  every row reconciled away, silently

    // Only the third had no rule, and it is the one a NAS produces: a mount point whose
    // mount is gone is an ordinary empty directory. The two tests below are that shape
    // and its legitimate twin, which must stay apart. The difference is not on disk at
    // all, it is whether this database has rows underneath.

    public function testAnEmptyRootWithIndexedFilesBeneathItIsUnavailable(): void
    {
        $library = $this->realDirectory();

        $scope = $this->resolver([$library], ledgerHasFiles: true)->resolve();

        self::assertSame([], $scope->directories, 'an empty root must not be walked as if it were the library');
        self::assertSame([$library], UnreachableDirectory::paths($scope->unavailableDirectories));
        self::assertStringContainsString(
            'empty',
            $scope->unavailableDirectories[0]->reason,
            'the reason has to name what is wrong, or the user cannot tell it from a missing folder',
        );
    }

    public function testAnEmptyRootWithNothingIndexedBeneathItIsScannedNormally(): void
    {
        $library = $this->realDirectory();

        $scope = $this->resolver([$library], ledgerHasFiles: false)->resolve();

        self::assertSame([$library], $scope->directories, 'a library nobody has filled yet is not a broken mount');
        self::assertSame([], UnreachableDirectory::paths($scope->unavailableDirectories));
    }

    /**
     * A title folder emptied by the user inside a library that is still mounted, as a right
     * drag's Move here leaves it. It is walked, so reconcile marks its rows missing, and it is
     * not a vanished folder, because it is still on disk.
     */
    public function testAnEmptiedFolderInsideALiveLibraryIsScanned(): void
    {
        $library = $this->realDirectory();
        mkdir($library . '/Kept (2001)');
        file_put_contents($library . '/Kept (2001)/Kept (2001).mkv', 'x');
        $emptied = $library . "/O'Brien & Sons #1 (2004)";
        mkdir($emptied);

        $scope = $this->resolver([$emptied], libraryPaths: [$library], ledgerHasFiles: true)->resolve();

        self::assertSame([$emptied], $scope->directories, 'reconcile only reaches what is in scope');
        self::assertSame([], UnreachableDirectory::paths($scope->unavailableDirectories));
        self::assertSame([], $scope->vanishedDirectories, 'the folder is on disk, so it did not vanish');
    }

    /** The root holding only the emptied folder is not empty, so the folder still counts as emptied. */
    public function testAnEmptiedFolderIsScannedWhenItIsAllItsLibraryHolds(): void
    {
        $library = $this->realDirectory();
        $emptied = $library . '/Only Title (2004)';
        mkdir($emptied);

        $scope = $this->resolver([$emptied], libraryPaths: [$library], ledgerHasFiles: true)->resolve();

        self::assertSame([$emptied], $scope->directories);
    }

    /** A library root never vouches for itself, so an empty configured root keeps the refusal. */
    public function testAnEmptyLibraryPathWithIndexedFilesIsStillUnavailable(): void
    {
        $library = $this->realDirectory();

        $scope = $this->resolver([$library], libraryPaths: [$library], ledgerHasFiles: true)->resolve();

        self::assertSame([], $scope->directories, 'an empty root is what an unmounted share looks like');
        self::assertSame([$library], UnreachableDirectory::paths($scope->unavailableDirectories));
    }

    /** No configured library owns the folder, so nothing vouches for the storage under it. */
    public function testAnEmptyFolderNoLibraryOwnsIsStillUnavailable(): void
    {
        $base = $this->realDirectory();
        mkdir($base . '/library');
        file_put_contents($base . '/library/a.mkv', 'x');
        $elsewhere = $base . '/elsewhere';
        mkdir($elsewhere);

        $scope = $this->resolver([$elsewhere], libraryPaths: [$base . '/library'], ledgerHasFiles: true)->resolve();

        self::assertSame([], $scope->directories);
        self::assertSame([$elsewhere], UnreachableDirectory::paths($scope->unavailableDirectories));
    }

    public function testARootHoldingFilesIsScannedEvenWhenTheLedgerHasRowsUnderIt(): void
    {
        $library = $this->populatedDirectory();

        $scope = $this->resolver([$library], ledgerHasFiles: true)->resolve();

        self::assertSame([$library], $scope->directories, 'the healthy case must be untouched by the rule');
        self::assertSame([], UnreachableDirectory::paths($scope->unavailableDirectories));
    }

    /**
     * The rule needs BOTH halves, and this is the half that is not about the filesystem.
     * A root holding only the hidden `.tmp/` scratch reads as non-empty and is waved
     * through. The conservative direction, because a false positive here stops a scan
     * reconciling real deletions.
     */
    public function testARootHoldingOnlyTheHiddenTempDirectoryIsNotTreatedAsEmpty(): void
    {
        $library = $this->realDirectory();
        mkdir($library . '/.tmp');

        $scope = $this->resolver([$library], ledgerHasFiles: true)->resolve();

        self::assertSame([$library], $scope->directories);
        self::assertSame([], UnreachableDirectory::paths($scope->unavailableDirectories));
    }

    public function testAnAbsentRootIsUnavailableAndItsRowsAreNeverScoped(): void
    {
        $absent = $this->realDirectory() . '/not-mounted';

        $scope = $this->resolver([$absent], ledgerHasFiles: true)->resolve();

        self::assertSame([], $scope->directories);
        self::assertSame([$absent], UnreachableDirectory::paths($scope->unavailableDirectories));
        self::assertTrue($scope->isFullyUnavailable(), 'a scan with no reachable root must refuse, not run empty');
    }

    /** A directory that exists and holds a file, so the emptiness half answers false. */
    /** The temporary root holding one film, which is what a mounted library looks like. */
    private function liveLibrary(): string
    {
        $library = $this->realDirectory();
        file_put_contents($library . '/Kept (2001).mkv', 'x');

        return $library;
    }

    private function populatedDirectory(): string
    {
        $base = $this->createTemporaryDirectory('scanscopefull');
        file_put_contents($base . '/Show - S01E01.mkv', 'x');

        return PathNormalizer::normalize(realpath($base) ?: $base);
    }
    /**
     * The roots a scan asks before it opens anything, worked out from the run alone. None of
     * these paths exists, which is the point: reading them touches no filesystem.
     */
    public function testTheRootsAreTheScopeDirectoriesAndTheFoldersOfTheScopeFiles(): void
    {
        $resolver = $this->resolver(
            ['/silent/Series/TV-MAIN-SD', ' ', '/silent/Series/TV-MAIN-SD'],
            ['/silent/Videos/Movies/Drive (2011)/Drive (2011).mkv', '/silent/Videos/Movies/Drive (2011)/Drive (2011).en.srt'],
        );

        self::assertSame(['/silent/Series/TV-MAIN-SD', '/silent/Videos/Movies/Drive (2011)'], $resolver->roots());
    }

    public function testALibraryWideRunsRootsAreTheLibraryPaths(): void
    {
        $resolver = $this->resolver([], [], true, ['/silent/Traps/Music', '/silent/Traps/Series']);

        self::assertSame(['/silent/Traps/Music', '/silent/Traps/Series'], $resolver->roots());
    }

    public function testALibraryWideRunWithAScopeKeepsItsScope(): void
    {
        $resolver = $this->resolver(['/silent/Traps/Music'], [], true, ['/silent/Traps/Music', '/silent/Traps/Series']);

        self::assertSame(['/silent/Traps/Music'], $resolver->roots());
    }

    public function testARunWithNoScopeHasNoRoots(): void
    {
        self::assertSame([], $this->resolver([], [], false, ['/silent/Traps/Music'])->roots());
    }

    /**
     * The resolver opens each library path in the scan's own process after the start check's
     * probe has answered. On a lab guest an NFS share that went silent in between held the scan
     * there for 73 s with no walk record, so the background runner named nothing and the scan
     * closed with a bare "Completed.". The resolver now names the library path it opens where the
     * runner reads it, and hands a wait of its own to the closing line.
     */
    public function testAPauseWhileOpeningALibraryPathIsNamedWhileItLastsAndCountsAsAWait(): void
    {
        $library = $this->realDirectory() . '/opened-library';
        mkdir($library . '/Show (2010)', 0777, true);
        file_put_contents($library . '/Show (2010)/Show - S01E01.mkv', 'x');
        $walks = new ScanWalkRecord($this->realDirectory() . '/runtime/' . ScanWalkRecord::DIRECTORY);
        $pid = getmypid();
        self::assertIsInt($pid);
        $recorded = [];
        $readings = 0;
        $clock = new class (static function () use (&$readings, &$recorded, $walks, $pid): float {
            $readings++;
            $recorded[] = $walks->libraryPathOf($pid, '');

            // The second reading comes after the library path was opened, which the cut held for 73 s.
            return 1_000.0 + ($readings >= 2 ? 73.0 : 0.0);
        }) implements MonotonicClock {
            /** @param \Closure(): float $reading */
            public function __construct(private readonly \Closure $reading) {}

            public function now(): float
            {
                return ($this->reading)();
            }
        };
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDirectories')->willReturn([$library]);
        $runOptions->method('getFiles')->willReturn([]);
        $runOptions->method('isRunAll')->willReturn(false);
        $repository = self::mediaFileRepositoryReporting(true);
        $logger = new SpyLogger();
        $resolver = new ScanScopeResolver(
            $runOptions,
            FixedLibraryRegistry::of([new Library('lib', 'Lib', '', [new LibraryPath($library, 'series', 1, null, false)])]),
            $logger,
            $repository,
            InMemoryMountPointRecord::noShares($repository),
            walkRecord: $walks,
            clock: $clock,
        );

        $scope = $resolver->resolve();

        self::assertSame([$library], $scope->directories);
        self::assertSame([$library => 73.0], $scope->openWaits);
        self::assertContains($library, $recorded, 'the record names the library path while the resolver opens it');
        self::assertNull($walks->libraryPathOf($pid, ''), 'the record is gone once the resolver is done');
        self::assertContains('The scan waited 1 minute 13 seconds for ' . PathNormalizer::forDisplay($library) . ' to answer before it walked it, and went on once it did.', $logger->messagesAt(LogLevel::Notice));
    }

    /** A library path that opens at once is no wait, and the resolver leaves no record behind. */
    public function testALibraryPathThatOpensAtOnceIsNoWait(): void
    {
        $library = $this->realDirectory() . '/opened-library';
        mkdir($library, 0777, true);
        file_put_contents($library . '/Film (2001).mkv', 'x');
        $walks = new ScanWalkRecord($this->realDirectory() . '/runtime/' . ScanWalkRecord::DIRECTORY);
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDirectories')->willReturn([$library]);
        $runOptions->method('getFiles')->willReturn([]);
        $runOptions->method('isRunAll')->willReturn(false);
        $repository = self::mediaFileRepositoryReporting(true);
        $resolver = new ScanScopeResolver(
            $runOptions,
            FixedLibraryRegistry::of([new Library('lib', 'Lib', '', [new LibraryPath($library, 'movie', 1, null, false)])]),
            self::createStub(LoggerInterface::class),
            $repository,
            InMemoryMountPointRecord::noShares($repository),
            walkRecord: $walks,
        );

        self::assertSame([], $resolver->resolve()->openWaits);
        $pid = getmypid();
        self::assertIsInt($pid);
        self::assertNull($walks->libraryPathOf($pid, ''));
    }
}
