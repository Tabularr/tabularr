<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Config\Cli\RunOptions;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Core\Files\PathAnswerWait;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\PathNormalizer;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Scanner\FileSearch;
use App\Library\Scanner\ScanWalkRecord;
use App\Library\Scanner\WalkSilenceCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Files\HeldPathAnswerProbe;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class FileSearchTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempRoot;

    protected function setUp(): void
    {
        $this->tempRoot = $this->createTemporaryDirectory('filesearch');
    }

    /**
     *  The walk reports as it goes.
     *
     * This is one uninterrupted call and it is the FIRST thing a scan does, so on a large
     * library a perfectly healthy scan used to open with the longest frozen stretch it
     * would ever have. Minutes on a single "building file list…" line. The reporter's
     * liveness suffix could not cover it either: that suffix only re-renders when
     * something publishes, and nothing here published at all.
     *
     * The final tick is asserted separately because it is the one that makes the line end
     * on the truth: ticks land on multiples of the interval, so a walk that stops
     * counting at its last multiple leaves a stale figure on screen while the next step
     * runs.
     */
    public function testTheWalkReportsItsRunningCountAndEndsOnTheRealTotal(): void
    {
        $scanDir = $this->tempRoot . '/library';
        mkdir($scanDir, 0777, true);
        for ($i = 0; $i < 3; $i++) {
            file_put_contents($scanDir . '/file-' . $i . '.mkv', 'x');
        }

        $runOptions = $this->createConfigMock();
        $runOptions->method('getFiles')->willReturn([]);
        $runOptions->method('getDirectories')->willReturn([$scanDir]);
        $runOptions->method('isRunAll')->willReturn(false);
        $search = new FileSearch(self::createStub(LoggerInterface::class), $runOptions, $this->createLibraryRegistryMock([]), self::createStub(ScanExclusionPolicyFactory::class));

        /** @var list<int> $seen */
        $seen = [];
        $search->search(static function (int $count) use (&$seen): void {
            $seen[] = $count;
        });

        self::assertNotSame([], $seen, 'a walk that says nothing is indistinguishable from a hung one');
        self::assertSame(3, $seen[count($seen) - 1], 'the last tick carries the real total, not the last interval multiple');
    }

    // One directory the filesystem shows under two spellings

    /**
     * The collision itself, built on disk rather than described.
     *
     * A case-folding mount answers a readdir with both spellings and every later question with
     * whichever entry it finds, so the walk meets one directory twice. What that presents to
     * the code is two sibling entries whose names fold equal and whose listings are identical
     * and non-empty, and {@see foldedSiblingPair()} builds exactly that on any filesystem.
     */
    public function testTwoSpellingsWithTheSameListingAreOneDirectoryIndexedOnce(): void
    {
        $scanDir = $this->tempRoot . '/library';
        [$first, $second] = $this->foldedSiblingPair($scanDir);
        foreach ([$first, $second] as $directory) {
            file_put_contents($directory . '/S01E01.mkv', 'x');
            file_put_contents($directory . '/S01E02.mkv', 'x');
        }

        $runOptions = $this->createConfigMock();
        $runOptions->method('getFiles')->willReturn([]);
        $runOptions->method('getDirectories')->willReturn([$scanDir]);
        $runOptions->method('isRunAll')->willReturn(false);
        $search = new FileSearch(self::createStub(LoggerInterface::class), $runOptions, $this->createLibraryRegistryMock([]), self::createStub(ScanExclusionPolicyFactory::class));

        $search->search();

        $collided = $search->getCollidedDirectories();
        self::assertCount(1, $collided, 'one of the two spellings is the one that was skipped');
        // The assertCount above says there is one, and this is the key it is read by.
        $skipped = (string) array_key_first($collided);
        self::assertContains($skipped, [$first, $second]);
        self::assertSame($skipped === $first ? $second : $first, $collided[$skipped], 'and it names the one that was indexed');

        // Two files, not four, and every one of them under the spelling that was indexed.
        self::assertCount(2, $search->getFiles());
        foreach ($search->getFiles() as $file) {
            self::assertStringStartsNotWith($skipped . '/', $file);
        }

        // The scope was not fully seen, which is what the run has to close on.
        self::assertContains($skipped, $search->getUnreadableDirectories());
    }

    /**
     * Two real directories that merely fold equal are two directories.
     *
     * This is the case the check must not swallow, and it is the common one: a library that
     * genuinely holds `56 Days` and `56 days` on a case-sensitive mount, each with its own
     * episodes. Their listings differ, so neither is skipped and every file is indexed.
     */
    public function testTwoSpellingsWithDifferentListingsAreTwoDirectories(): void
    {
        $scanDir = $this->tempRoot . '/library';
        [$first, $second] = $this->foldedSiblingPair($scanDir);
        file_put_contents($first . '/S01E01.mkv', 'x');
        file_put_contents($second . '/S02E01.mkv', 'x');

        $runOptions = $this->createConfigMock();
        $runOptions->method('getFiles')->willReturn([]);
        $runOptions->method('getDirectories')->willReturn([$scanDir]);
        $runOptions->method('isRunAll')->willReturn(false);
        $search = new FileSearch(self::createStub(LoggerInterface::class), $runOptions, $this->createLibraryRegistryMock([]), self::createStub(ScanExclusionPolicyFactory::class));

        $search->search();

        self::assertSame([], $search->getCollidedDirectories());
        self::assertCount(2, $search->getFiles());
        self::assertSame([], $search->getUnreadableDirectories());
    }

    /**
     * Two empty folded siblings are left alone, because an empty listing is the one listing
     * two different directories legitimately share and there is nothing in either to lose.
     */
    public function testTwoEmptySpellingsAreNotACollision(): void
    {
        $scanDir = $this->tempRoot . '/library';
        [$first, $second] = $this->foldedSiblingPair($scanDir);

        $runOptions = $this->createConfigMock();
        $runOptions->method('getFiles')->willReturn([]);
        $runOptions->method('getDirectories')->willReturn([$scanDir]);
        $runOptions->method('isRunAll')->willReturn(false);
        $search = new FileSearch(self::createStub(LoggerInterface::class), $runOptions, $this->createLibraryRegistryMock([]), self::createStub(ScanExclusionPolicyFactory::class));

        $search->search();

        self::assertSame([], $search->getCollidedDirectories());
        self::assertSame([], $search->getUnreadableDirectories());
    }


    /**
     * Two real directories that agree at the top level and differ below it.
     *
     * This is the shape a television library has and the one the shallow question got wrong:
     * `56 Days/Season 1/…` beside `56 days/Season 1/…` lists a single `Season 1` on both sides,
     * so a comparison one level deep reads two shows as one. Measured in the lab on a
     * case-sensitive mount, it dropped ten of the eleven files. The descent separates them at
     * `Season 1`, which is the first component that differs.
     */
    public function testTwoSpellingsThatAgreeAtTheTopAndDifferBelowAreTwoDirectories(): void
    {
        $scanDir = $this->tempRoot . '/library';
        [$first, $second] = $this->foldedSiblingPair($scanDir);
        foreach ([$first, $second] as $directory) {
            mkdir($directory . '/Season 1');
        }
        file_put_contents($first . '/Season 1/S01E01.mkv', 'x');
        file_put_contents($first . '/Season 1/S01E02.mkv', 'x');
        file_put_contents($second . '/Season 1/S01E11.mkv', 'x');

        $runOptions = $this->createConfigMock();
        $runOptions->method('getFiles')->willReturn([]);
        $runOptions->method('getDirectories')->willReturn([$scanDir]);
        $runOptions->method('isRunAll')->willReturn(false);
        $search = new FileSearch(self::createStub(LoggerInterface::class), $runOptions, $this->createLibraryRegistryMock([]), self::createStub(ScanExclusionPolicyFactory::class));

        $search->search();

        self::assertSame([], $search->getCollidedDirectories());
        self::assertCount(3, $search->getFiles(), 'every file of both shows is indexed');
        self::assertSame([], $search->getUnreadableDirectories());
    }

    /**
     * Two spellings of one directory, several levels deep, are still one directory.
     *
     * The other half of the test above, and the half a folding mount actually presents: every
     * question about either spelling answers with the same tree, so the descent never finds a
     * difference and the subtree is indexed once.
     */
    public function testTwoSpellingsThatMatchAllTheWayDownAreOneDirectory(): void
    {
        $scanDir = $this->tempRoot . '/library';
        [$first, $second] = $this->foldedSiblingPair($scanDir);
        foreach ([$first, $second] as $directory) {
            mkdir($directory . '/Season 1');
            mkdir($directory . '/Season 1/Subs');
            file_put_contents($directory . '/Season 1/S01E01.mkv', 'x');
            file_put_contents($directory . '/Season 1/Subs/S01E01.srt', 'yy');
        }

        $runOptions = $this->createConfigMock();
        $runOptions->method('getFiles')->willReturn([]);
        $runOptions->method('getDirectories')->willReturn([$scanDir]);
        $runOptions->method('isRunAll')->willReturn(false);
        $search = new FileSearch(self::createStub(LoggerInterface::class), $runOptions, $this->createLibraryRegistryMock([]), self::createStub(ScanExclusionPolicyFactory::class));

        $search->search();

        self::assertCount(1, $search->getCollidedDirectories());
        $skipped = (string) array_key_first($search->getCollidedDirectories());
        self::assertCount(2, $search->getFiles(), 'the subtree is indexed once, under one spelling');
        foreach ($search->getFiles() as $file) {
            self::assertStringStartsNotWith($skipped . '/', $file);
        }
    }

    /**
     * A name shared by two files of different sizes is two files.
     *
     * The size is what a tree comparison gains over a name comparison at the same cost, and it
     * is the case that reaches the bottom of the descent without a name ever differing.
     */
    public function testTwoSpellingsWhoseFilesShareNamesButNotSizesAreTwoDirectories(): void
    {
        $scanDir = $this->tempRoot . '/library';
        [$first, $second] = $this->foldedSiblingPair($scanDir);
        file_put_contents($first . '/S01E01.mkv', 'x');
        file_put_contents($second . '/S01E01.mkv', 'a longer cut of the same episode');

        $runOptions = $this->createConfigMock();
        $runOptions->method('getFiles')->willReturn([]);
        $runOptions->method('getDirectories')->willReturn([$scanDir]);
        $runOptions->method('isRunAll')->willReturn(false);
        $search = new FileSearch(self::createStub(LoggerInterface::class), $runOptions, $this->createLibraryRegistryMock([]), self::createStub(ScanExclusionPolicyFactory::class));

        $search->search();

        self::assertSame([], $search->getCollidedDirectories());
        self::assertCount(2, $search->getFiles());
    }

    /**
     * Two sibling directories under $parent whose names fold to one key, created.
     *
     * The real case is ASCII, `56 Days` beside `56 days`, and that pair is used wherever the
     * filesystem can hold both. A case-folding filesystem cannot, and skipping there would
     * leave this logic untested on the machine most likely to run it, so the fallback is the
     * Kelvin sign U+212A against `k`: Unicode folds it to `k`, while NTFS and APFS treat it as
     * a different character and keep both entries.
     *
     * The code under test asks `mb_strtolower()` and reads two listings, and neither knows
     * which pair it was handed, so the path exercised is the same one either way.
     *
     * @return array{0: string, 1: string} the two directory paths, both created
     */
    private function foldedSiblingPair(string $parent): array
    {
        if (!is_dir($parent)) {
            mkdir($parent, 0777, true);
        }

        foreach ([['56 Days', '56 days'], ["\u{212A}elvin", 'kelvin']] as [$firstName, $secondName]) {
            $first = $parent . '/' . $firstName;
            $second = $parent . '/' . $secondName;
            if (!@mkdir($first)) {
                continue;
            }
            if (@mkdir($second) && realpath($first) !== realpath($second)) {
                self::assertSame(
                    mb_strtolower($firstName),
                    mb_strtolower($secondName),
                    'the pair has to fold to one key or it is not the case under test',
                );

                return [$first, $second];
            }
            // The filesystem folded them into one directory, so try the next pair.
            @rmdir($first);
        }

        self::fail('no pair of folded sibling names could be created under ' . $parent);
    }

    // A folder reached again through a link the share follows

    /**
     * An SMB share follows a symlink loop and presents each level as a real folder, so the
     * walk met `loop/Season 01/loop/...` and indexed a copy at each level. A test cannot make
     * a share do that, so the levels are real folders and the identity says they are one.
     */
    public function testALinkBackToAFolderAboveIsWalkedOnceAndIsNotUnreadable(): void
    {
        $scanDir = $this->tempRoot . '/library';
        $show = $scanDir . '/Loop Show (2020) {tvdb-900002}';
        $loop = $show . '/Season 01/loop';
        mkdir($loop . '/Season 01', 0777, true);
        file_put_contents($show . '/Season 01/S01E01.mkv', 'x');
        file_put_contents($loop . '/Season 01/S01E01.mkv', 'x');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('notice')->with(self::stringContains('is the same folder as'));
        $logger->expects(self::never())->method('warning');

        $search = $this->searchWithIdentity($scanDir, $logger, static fn(string $path): string => str_ends_with($path, '/loop') ? PathNormalizer::toUnix($show) : PathNormalizer::toUnix($path));
        $search->search();

        self::assertSame([PathNormalizer::toUnix($show . '/Season 01/S01E01.mkv')], array_map(PathNormalizer::toUnix(...), $search->getFiles()));
        self::assertSame([], $search->getUnreadableDirectories());
    }

    /**
     * A folder bind-mounted a second time inside a library is one folder under two paths. The walk
     * keeps the path the library already stores files under, whichever the listing names first,
     * and names the other as the same folder.
     */
    public function testAFolderUnderTwoPathsKeepsThePathTheLibraryHolds(): void
    {
        $scanDir = $this->tempRoot . '/library';
        foreach (['A Mirror (2011)', 'Show (2010)'] as $name) {
            mkdir($scanDir . '/' . $name . '/Season 01', 0777, true);
            file_put_contents($scanDir . '/' . $name . '/Season 01/S01E01.mkv', 'x');
        }
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('notice')->with(self::stringContains('"' . PathNormalizer::toUnix($scanDir . '/A Mirror (2011)') . '" is the same folder as "' . PathNormalizer::toUnix($scanDir . '/Show (2010)') . '" under another path'));
        $identity = static fn(string $path): string => str_replace('A Mirror (2011)', 'Show (2010)', PathNormalizer::toUnix($path));
        $holds = static fn(string $folder): bool => str_ends_with($folder, '/Show (2010)');

        $search = $this->searchWithIdentity($scanDir, $logger, $identity);
        $search->search(holdsIndexedFiles: $holds);

        self::assertSame([PathNormalizer::toUnix($scanDir . '/Show (2010)/Season 01/S01E01.mkv')], array_map(PathNormalizer::toUnix(...), $search->getFiles()));
        self::assertSame([], $search->getUnreadableDirectories());
    }

    /** A filesystem may repeat an inode number, so a folder with its own listing is still walked. */
    public function testTheSameIdentityWithADifferentListingIsTwoFolders(): void
    {
        $scanDir = $this->tempRoot . '/library';
        mkdir($scanDir . '/A', 0777, true);
        mkdir($scanDir . '/B', 0777, true);
        file_put_contents($scanDir . '/A/one.mkv', 'x');
        file_put_contents($scanDir . '/B/two.mkv', 'x');

        $search = $this->searchWithIdentity($scanDir, self::createStub(LoggerInterface::class), static fn(string $path): string => 'same');
        $search->search();

        self::assertCount(2, $search->getFiles());
    }

    /** A filesystem that reports no inode is walked as before. */
    public function testAFilesystemWithNoIdentityIsWalkedAsItIsListed(): void
    {
        $scanDir = $this->tempRoot . '/library';
        mkdir($scanDir . '/Show/Season 01/loop/Season 01', 0777, true);
        file_put_contents($scanDir . '/Show/Season 01/a.mkv', 'x');
        file_put_contents($scanDir . '/Show/Season 01/loop/Season 01/a.mkv', 'x');

        $search = $this->searchWithIdentity($scanDir, self::createStub(LoggerInterface::class), static fn(string $path): ?string => null);
        $search->search();

        self::assertCount(2, $search->getFiles());
    }

    /**
     * A share root on Windows is walked in the spelling PHP opens past MAX_PATH, and every file
     * comes back in the stored spelling. The administrative share stands in for a NAS.
     */
    #[Group('long-share-path')]
    public function testAShareRootOnWindowsIsWalkedPastMaxPathAndReportedInTheStoredSpelling(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('MAX_PATH and the device spelling are Windows behavior.');
        }
        $share = '//localhost/' . strtoupper($this->tempRoot[0]) . '$/' . substr(PathNormalizer::toUnix($this->tempRoot), 3);
        if (!is_dir($share)) {
            self::markTestSkipped('This account cannot open the administrative share that stands in for a NAS.');
        }
        $deep = $this->tempRoot . '/library/' . implode('/', array_fill(0, 4, str_repeat('d', 60)));
        mkdir($deep, 0777, true);
        file_put_contents($deep . '/episode.mkv', 'x');
        $expected = $share . '/library/' . implode('/', array_fill(0, 4, str_repeat('d', 60))) . '/episode.mkv';
        if (!is_file(WindowsLongPath::forPhp($expected))) {
            self::markTestSkipped('This PHP build opens no long device spelling. The bundled thread-safe runtime does; run this test under it.');
        }

        $search = $this->searchWithIdentity($share . '/library', self::createStub(LoggerInterface::class), null);
        $search->search();

        self::assertGreaterThan(259, strlen($expected));
        self::assertSame([$expected], $search->getFiles());
        self::assertSame([], $search->getUnreadableDirectories());
    }

    /** A single file asked for by its path on a share past MAX_PATH is collected, as a rename's rescan asks. */
    #[Group('long-share-path')]
    public function testAnExplicitShareFilePastMaxPathIsCollected(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('MAX_PATH and the device spelling are Windows behavior.');
        }
        $share = '//localhost/' . strtoupper($this->tempRoot[0]) . '$/' . substr(PathNormalizer::toUnix($this->tempRoot), 3);
        $relative = '/library/' . implode('/', array_fill(0, 4, str_repeat('d', 60))) . '/episode.mkv';
        mkdir(dirname($this->tempRoot . $relative), 0777, true);
        file_put_contents($this->tempRoot . $relative, 'x');
        if (!is_dir($share) || !is_file(WindowsLongPath::forPhp($share . $relative))) {
            self::markTestSkipped('This account cannot open the administrative share, or this PHP build opens no long device spelling.');
        }
        $runOptions = $this->createConfigMock();
        $runOptions->method('getFiles')->willReturn([$share . $relative]);
        $runOptions->method('getDirectories')->willReturn([]);
        $runOptions->method('isRunAll')->willReturn(false);

        $search = new FileSearch(self::createStub(LoggerInterface::class), $runOptions, $this->createLibraryRegistryMock([]), self::createStub(ScanExclusionPolicyFactory::class));
        $search->search();

        self::assertSame([$share . $relative], $search->getFiles());
    }

    /** @param (\Closure(string): ?string)|null $identity */
    private function searchWithIdentity(string $scanDir, LoggerInterface $logger, ?\Closure $identity): FileSearch
    {
        $runOptions = $this->createConfigMock();
        $runOptions->method('getFiles')->willReturn([]);
        $runOptions->method('getDirectories')->willReturn([$scanDir]);
        $runOptions->method('isRunAll')->willReturn(false);

        return new FileSearch($logger, $runOptions, $this->createLibraryRegistryMock([]), self::createStub(ScanExclusionPolicyFactory::class), $identity);
    }

    /**
     *  One unreadable directory must not cost the whole walk.
     *
     * A NAS holds shares owned by different users by definition, so a service account
     * that cannot read one of them is the normal state, not an emergency. Before this,
     * RecursiveIteratorIterator threw UnexpectedValueException out of the foreach the
     * moment it tried to descend into such a directory, and the scan of every share the
     * account COULD read died with it. Measured on OpenMediaVault, where a single
     * `chmod o-rwx` on one folder ended a 1,830-file scan on a TrueNAS install.
     *
     * Surviving is only half of it: a walk that quietly stepped over a share and still
     * reported a tidy count would be the worse bug. So the skipped directory is recorded
     * and the caller reports it.
     */
    public function testAnUnreadableDirectoryIsSkippedAndReportedRatherThanEndingTheWalk(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('POSIX mode bits do not gate directory reads on Windows');
        }
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root bypasses the permission bits this test depends on');
        }

        $scanDir = $this->tempRoot . '/library';
        $readable = $scanDir . '/readable';
        $forbidden = $scanDir . '/forbidden';
        mkdir($readable, 0777, true);
        mkdir($forbidden, 0777, true);
        file_put_contents($readable . '/keeper.mkv', 'x');
        file_put_contents($forbidden . '/hidden.mkv', 'x');
        chmod($forbidden, 0000);

        try {
            $runOptions = $this->createConfigMock();
            $runOptions->method('getFiles')->willReturn([]);
            $runOptions->method('getDirectories')->willReturn([$scanDir]);
            $runOptions->method('isRunAll')->willReturn(false);
            $logger = new \Tests\Support\Logging\SpyLogger();
            $search = new FileSearch(
                $logger,
                $runOptions,
                $this->createLibraryRegistryMock([]),
                self::createStub(ScanExclusionPolicyFactory::class),
            );

            // A caller that reports unreadable folders itself gets no warning from the walk.
            $search->search(callerReportsUnreadable: true);
            self::assertSame([$forbidden], $search->getUnreadableDirectories());
            self::assertSame([], $logger->messagesAt(\App\Core\Models\LogLevel::Warning));
            $search->clear();

            $search->search();
            self::assertSame(
                ['Cannot read folder, skipping its contents: ' . $forbidden],
                $logger->messagesAt(\App\Core\Models\LogLevel::Warning),
            );

            $found = $search->getFiles();
            self::assertCount(
                1,
                $found,
                'the readable half of the library must still be scanned',
            );
            self::assertStringEndsWith('keeper.mkv', $found[0]);
            self::assertSame(
                [$forbidden],
                $search->getUnreadableDirectories(),
                'the skipped directory has to be reported, or the scan claims a scope it never saw',
            );
        } finally {
            // Restore before tearDown, or the recursive delete cannot remove it either.
            chmod($forbidden, 0777);
        }
    }

    /**
     * A folder that opens is walked whatever a readability check says about it.
     *
     * Without "read extended attributes", `is_readable()` answers false on Windows while the
     * folder lists, which is the shape of a Samba symlink loop under a Windows service.
     */
    public function testAFolderThatOpensIsWalkedEvenWhenItsReadabilityAnswersFalse(): void
    {
        [$scanDir, $folder] = $this->libraryWithOneDeniedFolder('REA');

        try {
            self::assertFalse(is_readable($folder), 'The ACL no longer makes the readability check answer false.');
            $search = $this->searchWithIdentity($scanDir, self::createStub(LoggerInterface::class), null);
            $search->search();

            self::assertCount(2, $search->getFiles());
            self::assertSame([], $search->getUnreadableDirectories());
        } finally {
            $this->icacls($folder, '/remove:d', (string) getenv('USERNAME'));
        }
    }

    /**
     * A folder the account cannot list is skipped and reported, as on POSIX.
     *
     * A process holding an enabled SeBackupPrivilege opens the folder through the deny, and
     * Git Bash enables it for everything it starts, so the test needs a process without it.
     */
    public function testAFolderThatDoesNotOpenIsReportedOnWindows(): void
    {
        [$scanDir, $folder] = $this->libraryWithOneDeniedFolder('RD');

        try {
            if (@scandir($folder) !== false) {
                self::markTestSkipped('This process lists a folder its ACL denies, so it holds an enabled SeBackupPrivilege.');
            }
            $search = $this->searchWithIdentity($scanDir, self::createStub(LoggerInterface::class), null);
            $search->search();

            self::assertCount(1, $search->getFiles());
            self::assertStringEndsWith('keeper.mkv', $search->getFiles()[0]);
            self::assertSame([$folder], $search->getUnreadableDirectories());
        } finally {
            $this->icacls($folder, '/remove:d', (string) getenv('USERNAME'));
        }
    }

    /**
     * A library of a readable folder and one denied `$right` for this account.
     *
     * @return array{string, string} The library and the denied folder.
     */
    private function libraryWithOneDeniedFolder(string $right): array
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            self::markTestSkipped('The folder is denied through a Windows ACL.');
        }

        $scanDir = $this->tempRoot . '/library';
        $folder = $scanDir . '/denied';
        mkdir($scanDir . '/readable', 0777, true);
        mkdir($folder);
        file_put_contents($scanDir . '/readable/keeper.mkv', 'x');
        file_put_contents($folder . '/inside.mkv', 'x');
        $this->icacls($folder, '/deny', getenv('USERNAME') . ':(' . $right . ')');

        return [$scanDir, $folder];
    }

    private function icacls(string $path, string $verb, string $argument): void
    {
        $process = proc_open(['icacls', str_replace('/', '\\', $path), $verb, $argument], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), 'icacls ' . $verb . ' failed: ' . $output);
    }

    public function testSearchProcessesExplicitFilesAndDirectoriesTogether(): void
    {
        $targetFile = $this->tempRoot . '/single-target.mkv';
        $scanDir = $this->tempRoot . '/library';
        $scanDirFile = $scanDir . '/other-file.mkv';

        mkdir($scanDir, 0777, true);
        file_put_contents($targetFile, 'target');
        file_put_contents($scanDirFile, 'other');

        $runOptions = $this->createConfigMock();
        $runOptions->method('getFiles')->willReturn([$targetFile]);
        $runOptions->method('getDirectories')->willReturn([$scanDir]);
        $runOptions->method('isRunAll')->willReturn(false);
        $search = new FileSearch(self::createStub(LoggerInterface::class), $runOptions, $this->createLibraryRegistryMock([]), self::createStub(ScanExclusionPolicyFactory::class));

        $search->search();

        $actual = array_map([$this, 'normalizePath'], $search->getFiles());
        $expected = [
            $this->normalizePath((string) realpath($targetFile)),
            $this->normalizePath((string) realpath($scanDirFile)),
        ];
        sort($expected);

        $this->assertSame($expected, $actual);
    }

    public function testSearchUsesDirectoriesWhenNoExplicitFilesAreProvided(): void
    {
        $scanDir = $this->tempRoot . '/library';
        $scanDirFile = $scanDir . '/other-file.mkv';

        mkdir($scanDir, 0777, true);
        file_put_contents($scanDirFile, 'other');

        $runOptions = $this->createConfigMock();
        $runOptions->method('getFiles')->willReturn([]);
        $runOptions->method('getDirectories')->willReturn([$scanDir]);
        $runOptions->method('isRunAll')->willReturn(false);
        $search = new FileSearch(self::createStub(LoggerInterface::class), $runOptions, $this->createLibraryRegistryMock([]), self::createStub(ScanExclusionPolicyFactory::class));

        $search->search();

        $this->assertSame(
            [$this->normalizePath((string) realpath($scanDirFile))],
            array_map([$this, 'normalizePath'], $search->getFiles()),
        );
    }

    public function testSearchReturnsNoFilesWhenTargetsAreEmptyAndRunAllIsDisabled(): void
    {
        $runOptions = $this->createConfigMock();
        $runOptions->method('getFiles')->willReturn([]);
        $runOptions->method('getDirectories')->willReturn([]);
        $runOptions->method('isRunAll')->willReturn(false);
        $search = new FileSearch(self::createStub(LoggerInterface::class), $runOptions, $this->createLibraryRegistryMock([]), self::createStub(ScanExclusionPolicyFactory::class));

        $search->search();

        $this->assertSame([], $search->getFiles());
    }

    public function testSearchUsesConfiguredLibrariesWhenRunAllIsEnabled(): void
    {
        $scanDir = $this->tempRoot . '/library';
        $scanDirFile = $scanDir . '/other-file.mkv';

        mkdir($scanDir, 0777, true);
        file_put_contents($scanDirFile, 'other');

        $libraries = [
            new Library('lib', 'Lib', '', [
                new LibraryPath(str_replace('\\', '/', $scanDir), 'unknown', 1, null, false),
            ]),
        ];

        $runOptions = $this->createConfigMock();
        $runOptions->method('getFiles')->willReturn([]);
        $runOptions->method('getDirectories')->willReturn([]);
        $runOptions->method('isRunAll')->willReturn(true);
        $search = new FileSearch(self::createStub(LoggerInterface::class), $runOptions, $this->createLibraryRegistryMock($libraries), self::createStub(ScanExclusionPolicyFactory::class));

        $search->search();

        $this->assertSame(
            [$this->normalizePath((string) realpath($scanDirFile))],
            array_map([$this, 'normalizePath'], $search->getFiles()),
        );
    }

    /**
     *  The walk root's spelling is inherited by every path the walk emits, so the
     * walk must not re-spell it.
     *
     * `realpath()` on Windows returns the casing the filesystem holds rather than the
     * one it was handed: a library configured as '//Vboxsvr/z_drive/Videos/Anime'
     * produced '\\VBOXSVR\Z_DRIVE\Videos\Anime'. Every file discovered under that root
     * then belonged to no configured library. On the 2026-08-16 VM install, 942 files
     * walked and 0 indexed, with the run still reporting success and /media still
     * showing "Scan not started.".
     *
     * Asserted as an exact string, deliberately: the usual normalizePath() helper used
     * by the tests around this one would hide the very difference at issue.
     */
    public function testTheWalkRootKeepsTheCasingItWasConfiguredWith(): void
    {
        $scanDir = $this->tempRoot . '/library';
        mkdir($scanDir, 0777, true);
        file_put_contents($scanDir . '/episode.mkv', 'x');

        // A configured spelling that differs in case from what realpath() hands back
        // for the system temp directory, which is the whole point. On Linux the two
        // spellings would be two different directories, so the case stays as-is there.
        $configured = PathNormalizer::normalize((string) realpath($scanDir));
        if (DIRECTORY_SEPARATOR === '\\') {
            $configured = strtoupper($configured);
        }

        $runOptions = $this->createConfigMock();
        $runOptions->method('getFiles')->willReturn([]);
        $runOptions->method('getDirectories')->willReturn([$configured]);
        $runOptions->method('isRunAll')->willReturn(false);
        $search = new FileSearch(self::createStub(LoggerInterface::class), $runOptions, $this->createLibraryRegistryMock([]), self::createStub(ScanExclusionPolicyFactory::class));

        $search->search();

        // The walk emits '/' below the root (FilesystemIterator::UNIX_PATHS), and the root
        // arrives in the same convention, so the whole path is one spelling in the configured
        // casing. A walk root with a native separator in it would put a backslash in the
        // middle of every row the scan stores.
        $this->assertSame([$configured . '/episode.mkv'], $search->getFiles());
    }

    /**
     *  The pin for the whole storage convention: whatever separators the configured root
     * arrives in, every path the walk emits carries exactly one. Because these strings are
     * stored verbatim as `media_files.file_path` and matched by byte ranges built with
     * {@see PathNormalizer::prefixRange()}.
     *
     * A root handed in with native separators used to survive into the join, so a walk of
     * `…\Anime` wrote `…\Anime/Show/ep.mkv` while a walk of `…\Anime\Show` wrote
     * `…\Anime\Show/ep.mkv`: one file, two strings, a duplicate row per scan depth, and
     * neither reachable from a `/`-spelled scope range. See
     * docs/PATHS.md "The stored form".
     */
    public function testEveryWalkedPathCarriesOneSeparatorWhateverTheRootWasSpelledWith(): void
    {
        $scanDir = $this->tempRoot . '/library/Show';
        mkdir($scanDir, 0777, true);
        file_put_contents($scanDir . '/episode.mkv', 'x');

        // The root as Explorer, the API or --dir would hand it over on Windows.
        $native = str_replace('/', DIRECTORY_SEPARATOR, PathNormalizer::normalize($this->tempRoot . '/library'));

        $runOptions = $this->createConfigMock();
        $runOptions->method('getFiles')->willReturn([]);
        $runOptions->method('getDirectories')->willReturn([$native]);
        $runOptions->method('isRunAll')->willReturn(false);
        $search = new FileSearch(self::createStub(LoggerInterface::class), $runOptions, $this->createLibraryRegistryMock([]), self::createStub(ScanExclusionPolicyFactory::class));

        $search->search();

        $files = $search->getFiles();
        $this->assertCount(1, $files);
        $this->assertStringNotContainsString('\\', $files[0]);
        $this->assertSame(
            PathNormalizer::normalize($this->tempRoot . '/library/Show/episode.mkv'),
            $files[0],
        );
    }

    public function testScopeCountIncludesFilesRejectedByInputRules(): void
    {
        $scanDir = $this->tempRoot . '/library';
        mkdir($scanDir, 0777, true);
        file_put_contents($scanDir . '/eligible.mp4', 'mp4');
        file_put_contents($scanDir . '/not-eligible.mkv', 'mkv');

        $runOptions = $this->createConfigMock(['mp4']);
        $search = new FileSearch(self::createStub(LoggerInterface::class), $runOptions, $this->createLibraryRegistryMock([]), self::createStub(ScanExclusionPolicyFactory::class));

        $search->searchFromPaths([$scanDir . '/eligible.mp4', $scanDir . '/not-eligible.mkv']);

        $this->assertSame(2, $search->getScopeFileCount());
        $this->assertSame(1, $search->getTotalFiles());
        $this->assertStringEndsWith('eligible.mp4', $search->getFiles()[0]);

        $search->clear();
        $this->assertSame(0, $search->getScopeFileCount());
    }

    /**
     * The title `.hack SIGN` and a library kept under a dot folder are indexed, and a dot
     * folder inside a title is not, because the hidden-files toggle judges the path below
     * the library root.
     */
    public function testHiddenNamesAreJudgedBelowTheLibraryRoot(): void
    {
        $root = PathNormalizer::normalize($this->tempRoot . '/.media/TV');
        $this->writeFiles($root, [
            '.hack SIGN/Season 01/ep.mkv',
            'Show/Season 01/ep.mkv',
            'Show/.actors/actor.jpg',
            'Show/.ep.mkv',
            '.DS_Store',
        ]);

        $search = $this->searchOfLibrary($root, skipHidden: true);
        $search->search();

        $this->assertSame(
            [$root . '/.hack SIGN/Season 01/ep.mkv', $root . '/Show/Season 01/ep.mkv'],
            $search->getFiles(),
        );
        // The dot folder is refused at the descent, so its file is never even seen.
        $this->assertSame(4, $search->getScopeFileCount());
    }

    /**
     * A NAS recycle bin or snapshot is pruned before the descent, whatever the hidden-files
     * toggle says. The scope count proves no file below one was ever read.
     */
    public function testASystemFolderIsNeverWalked(): void
    {
        $root = PathNormalizer::normalize($this->tempRoot . '/share');
        $this->writeFiles($root, [
            'Show/Season 01/ep.mkv',
            '#recycle/Show/ep.mkv',
            '#snapshot/GMT+00_2026-10-28/Show/ep.mkv',
            '@Recycle/ep.mkv',
            '@eaDir/ep.mkv/SYNOPHOTO_THUMB_M.jpg',
            '$RECYCLE.BIN/S-1-5-21/ep.mkv',
            'System Volume Information/tracking.log',
            'lost+found/#1234',
            '.Trash-1000/files/ep.mkv',
            '.snapshot/hourly.0/Show/ep.mkv',
            '.snapshots/1/snapshot/ep.mkv',
            '.zfs/snapshot/daily/ep.mkv',
            '.stversions/ep~20261028.mkv',
            '.@__thumb/s100ep.mkv',
            '.AppleDouble/ep.mkv',
            'Show/@eaDir/ep.mkv/SYNOVIDEO_VIDEO_SCREENSHOT.jpg',
        ]);

        $search = $this->searchOfLibrary($root, skipHidden: false);
        $search->search();

        $this->assertSame([$root . '/Show/Season 01/ep.mkv'], $search->getFiles());
        $this->assertSame(1, $search->getScopeFileCount());
        $this->assertSame([], $search->getUnreadableDirectories());
    }

    #[DataProvider('backslashNames')]
    public function testANameHoldingABackslashIsOneOnlyWhereTheSeparatorIsASlash(string $name, string $separator, bool $holds): void
    {
        $this->assertSame($holds, FileSearch::holdsABackslashName($name, $separator));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function backslashNames(): iterable
    {
        yield 'a backslash on Linux' => ['a\\b.mkv', '/', true];
        yield 'a folder name on Linux' => ['Odd\\Folder', '/', true];
        yield 'a plain name on Linux' => ['a b.mkv', '/', false];
        yield 'any name on Windows' => ['a\\b.mkv', '\\', false];
    }

    /** A name holding a backslash is passed by and reported, and a file of the same spelling with a slash is kept. */
    public function testTheWalkPassesByANameHoldingABackslash(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('A Windows name cannot hold a backslash.');
        }
        $root = PathNormalizer::normalize($this->tempRoot . '/share');
        $this->writeFiles($root, ['Slash Film (2004)/a\\b.mkv', 'Slash Film (2004)/a/b.mkv', 'Odd\\Folder/ep.mkv', 'Show/ep.mkv']);
        $logger = new SpyLogger();

        $search = $this->searchOfLibrary($root, skipHidden: false, logger: $logger);
        $search->search();

        $this->assertSame([$root . '/Show/ep.mkv', $root . '/Slash Film (2004)/a/b.mkv'], $search->getFiles());
        $warnings = implode("\n", $logger->messagesAt(LogLevel::Warning));
        $this->assertStringContainsString('Skipped ' . $root . '/Slash Film (2004)/a\\b.mkv, because its name holds a backslash', $warnings);
        $this->assertStringContainsString('Skipped ' . $root . '/Odd\\Folder, because its name holds a backslash', $warnings);
    }

    /** @param list<string> $relativePaths */
    private function writeFiles(string $root, array $relativePaths): void
    {
        foreach ($relativePaths as $relative) {
            $path = $root . '/' . $relative;
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }
            file_put_contents($path, 'x');
        }
    }

    /** A walk of one configured library root, which the hidden-files rule judges below. */
    private function searchOfLibrary(string $root, bool $skipHidden, ?LoggerInterface $logger = null): FileSearch
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isSkipHidden')->willReturn($skipHidden);
        $runOptions->method('getIncludeExtensions')->willReturn([]);
        $runOptions->method('getExcludeExtensions')->willReturn([]);
        $runOptions->method('getIncludePaths')->willReturn([]);
        $runOptions->method('getExcludePaths')->willReturn([]);
        $runOptions->method('getIncludeFilenames')->willReturn([]);
        $runOptions->method('getExcludeFilenames')->willReturn([]);
        $runOptions->method('getFiles')->willReturn([]);
        $runOptions->method('getDirectories')->willReturn([$root]);
        $runOptions->method('isRunAll')->willReturn(false);
        $libraries = [new Library('lib', 'Lib', '', [new LibraryPath($root, 'tv', 1, null, false)])];
        $registry = self::createStub(LibraryRegistry::class);
        $registry->method('getLibraries')->willReturn($libraries);
        $registry->method('getLibrariesAndWorkFolders')->willReturn($libraries);

        return new FileSearch($logger ?? self::createStub(LoggerInterface::class), $runOptions, $registry, self::createStub(ScanExclusionPolicyFactory::class));
    }
    /**
     * A pause in the walk as long as a share's cut is counted as a wait for the library path the
     * walk is in, and that path is in the walk's record while the walk waits, so the background
     * runner can name it. The record is gone once the walk ends.
     */
    public function testAPauseInTheWalkCountsAsAWaitForItsLibraryPathAndIsNamedWhileItLasts(): void
    {
        $scanDir = $this->tempRoot . '/library';
        mkdir($scanDir, 0777, true);
        for ($i = 0; $i < 3; $i++) {
            file_put_contents($scanDir . '/file-' . $i . '.mkv', 'x');
        }
        $walks = new ScanWalkRecord($this->tempRoot . '/runtime/' . ScanWalkRecord::DIRECTORY);
        $pid = getmypid();
        self::assertIsInt($pid);
        $recorded = [];
        $readings = 0;
        $clock = new class (static function () use (&$readings, &$recorded, $walks, $pid): float {
            $readings++;
            $recorded[] = $walks->libraryPathOf($pid, '');

            // The third reading comes after the second entry, which the cut held for 254 s.
            return 1_000.0 + ($readings >= 3 ? 254.0 : 0.0);
        }) implements MonotonicClock {
            /** @param \Closure(): float $reading */
            public function __construct(private readonly \Closure $reading) {}

            public function now(): float
            {
                return ($this->reading)();
            }
        };
        $logger = new SpyLogger();
        $search = new FileSearch($logger, $this->runOptionsFor($scanDir), $this->createLibraryRegistryMock([]), self::createStub(ScanExclusionPolicyFactory::class), walkRecord: $walks, clock: $clock);

        $search->search();

        self::assertSame([$scanDir => 254.0], $search->takeWaits());
        self::assertSame([], $search->takeWaits(), 'the waits are read once');
        self::assertContains($scanDir, $recorded, 'the record names the library path while the walk is in it');
        self::assertNull($walks->libraryPathOf($pid, ''), 'the record is gone once the walk ends');
        self::assertContains('The walk waited 4 minutes 14 seconds for ' . $scanDir . ' to answer, and went on once it did.', $logger->messagesAt(LogLevel::Notice));
    }

    /**
     * A folder that fails to open after a long pause is the wait of a client that gave up on a
     * silent server, as a Linux SMB client does after 82 s, so the walk asks whether the library
     * path's server answers. A path still silent at the limit is given up on: the walk passes the
     * rest of it by and reports none of its folders as unreadable, so the scan keeps its rows.
     */
    public function testAFolderThatFailsAfterALongPauseGivesUpASilentLibraryPath(): void
    {
        [$scanDir, $show] = $this->libraryWithAShowAndAFile();
        $check = $this->silenceCheck(true);
        $search = $this->searchThatLosesTheShow($scanDir, $show, $check);

        $search->search(callerReportsUnreadable: true);

        self::assertSame([[$scanDir, 90.0]], $check->asked, 'the path is asked with the silence so far');
        self::assertSame([], $search->getFiles(), 'the rest of the path is passed by');
        self::assertSame([], $search->getUnreadableDirectories(), 'no folder of the path reads as unreadable');
        self::assertSame([], $search->takeWaits(), 'a path given up on is no wait that ended');
        self::assertSame([$scanDir], $search->takeGivenUpRoots());
        self::assertSame([], $search->takeGivenUpRoots(), 'the scan reads them once');
    }

    /**
     * A long pause that ends in an answer is asked about too, because a Linux SMB client held the
     * walk's first call 252 s on a silent server and then answered it from its cache, and the
     * folders after it would each wait again. A path silent at the limit is left out at once, and
     * the walk logs no later wait in it.
     */
    public function testALongPauseThatEndsInAnAnswerStillAsksAndLeavesOutASilentPath(): void
    {
        [$scanDir, $show] = $this->libraryWithAShowAndAFile();
        $check = $this->silenceCheck(true);
        $logger = new SpyLogger();
        $search = $this->searchThatLosesTheShow($scanDir, $show, $check, $logger, lose: false, pauses: [3 => 90.0, 4 => 180.0]);

        $search->search(callerReportsUnreadable: true);

        self::assertSame([[$scanDir, 90.0]], $check->asked, 'the path is asked once, after the first long pause');
        self::assertSame([$scanDir], $search->takeGivenUpRoots());
        self::assertSame([], $search->takeWaits());
        self::assertSame([], $logger->messagesAt(LogLevel::Notice), 'a path left out logs no wait');
    }

    /**
     * A server that answered ends its silence, so the next long pause in the path is asked with
     * its own seconds rather than with every pause before it, and slow answers never add up to
     * leaving a path out.
     */
    public function testEachLongPauseIsAskedWithItsOwnSilence(): void
    {
        [$scanDir, $show] = $this->libraryWithAShowAndAFile();
        $check = $this->silenceCheck(false);
        // The walk reads the clock again after each check, so the second pause starts there.
        $search = $this->searchThatLosesTheShow($scanDir, $show, $check, lose: false, pauses: [3 => 90.0, 5 => 180.0]);

        $search->search(callerReportsUnreadable: true);

        self::assertSame([[$scanDir, 90.0], [$scanDir, 90.0]], $check->asked, 'the second pause is asked with its own 90 s');
        self::assertSame([], $search->takeGivenUpRoots());
    }

    /** A path whose server answers again within the limit has the folder that failed opened again. */
    public function testAFolderThatFailedWhileItsLibraryPathWasSilentIsOpenedAgainOnceItAnswers(): void
    {
        [$scanDir, $show] = $this->libraryWithAShowAndAFile();
        $check = $this->silenceCheck(false, static function () use ($show): void {
            mkdir($show);
            file_put_contents($show . '/Show - S01E01.mkv', 'x');
        });
        $logger = new SpyLogger();
        $search = $this->searchThatLosesTheShow($scanDir, $show, $check, $logger);

        $search->search(callerReportsUnreadable: true);

        self::assertSame([$show . '/Show - S01E01.mkv', $scanDir . '/z.mkv'], $search->getFiles());
        self::assertSame([], $search->getUnreadableDirectories());
        self::assertSame([], $search->takeGivenUpRoots());
        self::assertSame([$scanDir => 96.0], $search->takeWaits(), 'the check\'s own silence is part of the wait');
        self::assertContains('The walk waited 1 minute 36 seconds for ' . $scanDir . ' to answer, and went on once it did.', $logger->messagesAt(LogLevel::Notice));
    }

    /**
     * A library path whose listing gives its show folder before its loose file `z.mkv`, which
     * these tests need because the walk visits entries in the order the filesystem lists them.
     * NTFS lists by name, tmpfs lists the newest entry first, and ext4 lists by a hash of the
     * name, so the two are made in each order until the listing puts the show first.
     *
     * @return array{string, string} The library path and its show folder.
     */
    private function libraryWithAShowAndAFile(): array
    {
        $scanDir = $this->tempRoot . '/library';
        $show = $scanDir . '/a-show';
        mkdir($scanDir, 0777, true);
        foreach ([true, false] as $showFirst) {
            if ($showFirst) {
                $this->makeShowFolder($show);
                file_put_contents($scanDir . '/z.mkv', 'x');
            } else {
                file_put_contents($scanDir . '/z.mkv', 'x');
                $this->makeShowFolder($show);
            }
            $listed = array_values(array_diff((array) scandir($scanDir, SCANDIR_SORT_NONE), ['.', '..']));
            if ($listed === ['a-show', 'z.mkv']) {
                return [$scanDir, $show];
            }
            unlink($show . '/Show - S01E01.mkv');
            rmdir($show);
            unlink($scanDir . '/z.mkv');
        }
        self::markTestSkipped('This filesystem lists the loose file before the show folder in either order of making them.');
    }

    private function makeShowFolder(string $show): void
    {
        mkdir($show);
        file_put_contents($show . '/Show - S01E01.mkv', 'x');
    }

    /**
     * A walk whose clock removes the show folder while the walk is on its entry, so its open
     * fails, unless `$lose` is false, and moves on by the seconds `$pauses` gives from each
     * reading on, 90 s from the third by default, as a client that gave up on a silent server
     * does.
     *
     * @param array<int, float> $pauses The seconds the clock has moved on from each reading on.
     */
    private function searchThatLosesTheShow(string $scanDir, string $show, WalkSilenceCheck $check, ?SpyLogger $logger = null, bool $lose = true, array $pauses = [3 => 90.0]): FileSearch
    {
        $readings = 0;
        $clock = new class (static function () use (&$readings, $show, $lose, $pauses): float {
            $readings++;
            if ($lose && $readings === 2) {
                unlink($show . '/Show - S01E01.mkv');
                rmdir($show);
            }
            $moved = 0.0;
            foreach ($pauses as $from => $seconds) {
                if ($readings >= $from) {
                    $moved = $seconds;
                }
            }

            return 1_000.0 + $moved;
        }) implements MonotonicClock {
            /** @param \Closure(): float $reading */
            public function __construct(private readonly \Closure $reading) {}

            public function now(): float
            {
                return ($this->reading)();
            }
        };

        return new FileSearch($logger ?? new SpyLogger(), $this->runOptionsFor($scanDir), $this->createLibraryRegistryMock([]), self::createStub(ScanExclusionPolicyFactory::class), clock: $clock, silenceCheck: $check);
    }

    /**
     * A check that answers whether the path was given up on, says it was silent 6 seconds, records
     * what it was asked, and runs `$whileAsking` first, as a server that comes back would.
     *
     * @return WalkSilenceCheck&object{asked: list<array{string, float}>}
     */
    private function silenceCheck(bool $givenUp, ?\Closure $whileAsking = null): WalkSilenceCheck
    {
        $wait = new PathAnswerWait(new HeldPathAnswerProbe(), new SpyLogger());

        return new class ($wait, $givenUp, $whileAsking) extends WalkSilenceCheck {
            /** @var list<array{string, float}> */
            public array $asked = [];

            public function __construct(PathAnswerWait $wait, private readonly bool $givenUp, private readonly ?\Closure $whileAsking)
            {
                parent::__construct($wait);
            }

            #[\Override]
            public function ask(string $libraryPath, float $alreadySilentSeconds, \Closure $onMessage): array
            {
                $this->asked[] = [$libraryPath, $alreadySilentSeconds];
                if ($this->whileAsking !== null) {
                    ($this->whileAsking)();
                }

                return ['givenUp' => $this->givenUp, 'silentSeconds' => 6.0];
            }
        };
    }

    /** A share that answers slowly pauses the walk a few seconds at a time, which is no wait. */
    public function testShortPausesInTheWalkAreNoWait(): void
    {
        $scanDir = $this->tempRoot . '/library';
        mkdir($scanDir, 0777, true);
        for ($i = 0; $i < 3; $i++) {
            file_put_contents($scanDir . '/file-' . $i . '.mkv', 'x');
        }
        $clock = new SettableMonotonicClock();
        $search = new FileSearch(self::createStub(LoggerInterface::class), $this->runOptionsFor($scanDir), $this->createLibraryRegistryMock([]), self::createStub(ScanExclusionPolicyFactory::class), clock: new class ($clock) implements MonotonicClock {
            public function __construct(private readonly SettableMonotonicClock $clock) {}

            public function now(): float
            {
                $this->clock->advance(FileSearch::WAIT_SECONDS - 1.0);

                return $this->clock->now();
            }
        });

        $search->search();

        self::assertSame([], $search->takeWaits());
    }

    private function runOptionsFor(string $scanDir): RunOptions
    {
        $runOptions = $this->createConfigMock();
        $runOptions->method('getFiles')->willReturn([]);
        $runOptions->method('getDirectories')->willReturn([$scanDir]);
        $runOptions->method('isRunAll')->willReturn(false);

        return $runOptions;
    }


    /**
     * @param list<string> $includeExtensions
     * @return RunOptions&Stub
     */
    private function createConfigMock(array $includeExtensions = []): RunOptions
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isSkipHidden')->willReturn(false);
        $runOptions->method('getIncludeExtensions')->willReturn($includeExtensions);
        $runOptions->method('getExcludeExtensions')->willReturn([]);
        $runOptions->method('getIncludePaths')->willReturn([]);
        $runOptions->method('getExcludePaths')->willReturn([]);
        $runOptions->method('getIncludeFilenames')->willReturn([]);
        $runOptions->method('getExcludeFilenames')->willReturn([]);

        return $runOptions;
    }

    /**
     * @param list<Library> $libraries
     */
    private function createLibraryRegistryMock(array $libraries): LibraryRegistry
    {
        $registry = self::createStub(LibraryRegistry::class);
        $registry->method('getLibraries')->willReturn($libraries);

        return $registry;
    }

    private function normalizePath(string $path): string
    {
        return str_replace('\\', '/', $path);
    }

    /**
     * A folder the walk listed and then could not open is not a file. On a dropped Windows share
     * its `stat()` fails, so it reached the file list beside the real files.
     */
    public function testAFolderTheWalkCouldNotOpenIsNotHandedOnAsAFile(): void
    {
        $files = ['//nas/Films/A (2001)/a.mkv', '//nas/Films/B (2002)', '//nas/Films/C (2003)/c.mkv'];

        self::assertSame(
            ['//nas/Films/A (2001)/a.mkv', '//nas/Films/C (2003)/c.mkv'],
            FileSearch::withoutUnopenedFolders($files, ['//nas/Films/B (2002)']),
        );
        self::assertSame($files, FileSearch::withoutUnopenedFolders($files, []));
    }

    /** A size that cannot be read is no size of 0, so an empty file does not make two folders the same one. */
    public function testAnUnreadableSizeIsNoEmptyFile(): void
    {
        $base = $this->createTemporaryDirectory('tree-sizes');
        mkdir($base . '/first');
        mkdir($base . '/second');
        file_put_contents($base . '/first/a.mkv', '');
        if (!@symlink($base . '/gone.mkv', $base . '/second/a.mkv')) {
            self::markTestSkipped('This account makes no links.');
        }
        $match = new \ReflectionMethod(FileSearch::class, 'treesMatch');

        self::assertFalse($match->invoke(null, $base . '/first', $base . '/second'));
        self::assertTrue($match->invoke(null, $base . '/second', $base . '/second'));
    }
}
