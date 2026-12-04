<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Library\Files\LiveFileSnapshotRepository;
use App\Library\Scanner\ScanSlicePlanner;
use App\Library\ValueObjects\ScanSlice;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesDirectoryLinks;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Covers {@see ScanSlicePlanner}, and above all the one property the sliced reconcile
 * phase is only correct because of:
 *
 * the slices returned for a scope partition that scope. Every live database row under
 * a configured root, and every file on disk under it, lands in exactly one slice.
 *
 * Two tests here exist purely to pin the two halves of that union, because each half alone
 * is a silent data bug in the opposite direction: children taken only from disk lose whole
 * deleted folders (they would never be soft-deleted), and children taken only from the
 * database lose whole new folders (their files would never be discovered). Neither failure
 * shows up as an error. The scan reports success and quietly does less.
 *
 * The planner is driven through a mocked {@see LiveFileSnapshotRepository}, so "what the
 * database knows" is stated per test; the disk side is a real temp tree, since the planner
 * reads it with scandir().
 */
#[AllowMockObjectsWithoutExpectations]
final class ScanSlicePlannerTest extends TestCase
{
    use CreatesDirectoryLinks;
    use CreatesTemporaryDirectories;

    private LiveFileSnapshotRepository&MockObject $repository;
    private LoggerInterface&Stub $logger;

    /** Real temp directory, forward-slash normalized (the spelling stored paths use). */
    private string $root = '';

    protected function setUp(): void
    {
        $this->repository = $this->createMock(LiveFileSnapshotRepository::class);
        $this->logger = self::createStub(LoggerInterface::class);

        $base = $this->createTemporaryDirectory('scanslice');
        $this->root = str_replace('\\', '/', realpath($base) ?: $base);
    }

    // The degenerate case must stay byte-for-byte an unsliced scan

    public function testAnEmptyScopeIsOneWholeSliceAndProbesNothing(): void
    {
        $this->repository->expects(self::never())->method('countLiveFilesUnderDirectory');
        $this->repository->expects(self::never())->method('liveChildEntriesUnderDirectory');

        $slices = $this->planner()->plan([], []);

        self::assertCount(1, $slices);
        self::assertSame([], $slices[0]->directories);
        self::assertSame([], $slices[0]->files);
    }

    public function testARootUnderTheTargetStaysOneSlice(): void
    {
        $this->repository->method('countLiveFilesUnderDirectory')->willReturn(10);
        $this->repository->expects(self::never())->method('liveChildEntriesUnderDirectory');

        $slices = $this->planner()->plan([$this->root], []);

        self::assertCount(1, $slices);
        self::assertSame([$this->root], $this->normalizedDirs($slices[0]));
    }

    public function testAScopeTheDatabaseKnowsNothingAboutIsNotSliced(): void
    {
        // A first scan, or a rescan after a purge: splitting would bound only the walk list
        // while costing an honest progress denominator, so the planner declines.
        $this->makeDirectories('a', 'b', 'c');
        $this->repository->method('countLiveFilesUnderDirectory')->willReturn(0);

        $slices = $this->planner()->plan([$this->root . '/a', $this->root . '/b', $this->root . '/c'], []);

        self::assertCount(1, $slices);
        self::assertSame(
            [$this->root . '/a', $this->root . '/b', $this->root . '/c'],
            $this->normalizedDirs($slices[0]),
        );
    }

    // Splitting

    public function testAnOverTargetRootSplitsIntoItsChildren(): void
    {
        $this->makeDirectories('alpha', 'beta');
        $over = SettingsRegistry::SCAN_SLICE_TARGET_FILES + 1;

        $this->repository->method('countLiveFilesUnderDirectory')->willReturnCallback(
            fn(string $dir): int => $this->comparable($dir) === $this->root ? $over : 40000,
        );
        $this->repository->method('liveChildEntriesUnderDirectory')->willReturn([
            'directories' => [$this->root . '/alpha', $this->root . '/beta'],
            'files'       => [],
            'truncated'   => false,
        ]);

        $slices = $this->planner()->plan([$this->root], []);

        // 40k + 40k exceeds the 50k target, so they cannot share a slice.
        self::assertCount(2, $slices);
        self::assertSame([$this->root . '/alpha'], $this->normalizedDirs($slices[0]));
        self::assertSame([$this->root . '/beta'], $this->normalizedDirs($slices[1]));
    }

    public function testChildrenSmallEnoughToShareArePackedIntoOneSlice(): void
    {
        $this->makeDirectories('alpha', 'beta');
        $over = SettingsRegistry::SCAN_SLICE_TARGET_FILES + 1;

        $this->repository->method('countLiveFilesUnderDirectory')->willReturnCallback(
            fn(string $dir): int => $this->comparable($dir) === $this->root ? $over : 10,
        );
        $this->repository->method('liveChildEntriesUnderDirectory')->willReturn([
            'directories' => [$this->root . '/alpha', $this->root . '/beta'],
            'files'       => [],
            'truncated'   => false,
        ]);

        $slices = $this->planner()->plan([$this->root], []);

        self::assertCount(1, $slices);
        // One slice back means "unsliced" downstream, so the scope must be the ROOT, not the
        // two children. Otherwise a sibling added later would be walked by nobody.
        self::assertSame([$this->root], $this->normalizedDirs($slices[0]));
    }

    public function testADirectoryStillOverTargetIsSplitAgainOneLevelDown(): void
    {
        // The shape that broke the original single-level design: a real library root holds
        // genre directories, and the biggest genre is itself far over target.
        $this->makeDirectories('genre', 'genre/showA', 'genre/showB', 'other');
        $over = SettingsRegistry::SCAN_SLICE_TARGET_FILES + 1;

        $this->repository->method('countLiveFilesUnderDirectory')->willReturnCallback(
            function (string $dir) use ($over): int {
                return match ($this->comparable($dir)) {
                    $this->root, $this->root . '/genre' => $over,
                    default => 30000,
                };
            },
        );
        $this->repository->method('liveChildEntriesUnderDirectory')->willReturnCallback(
            fn(string $dir): array => match ($this->comparable($dir)) {
                $this->root => [
                    'directories' => [$this->root . '/genre', $this->root . '/other'],
                    'files' => [], 'truncated' => false,
                ],
                default => [
                    'directories' => [$this->root . '/genre/showA', $this->root . '/genre/showB'],
                    'files' => [], 'truncated' => false,
                ],
            },
        );

        $slices = $this->planner()->plan([$this->root], []);

        $scopes = array_map(fn(ScanSlice $s): array => $this->normalizedDirs($s), $slices);
        self::assertContains([$this->root . '/genre/showA'], $scopes);
        self::assertContains([$this->root . '/genre/showB'], $scopes);
        self::assertContains([$this->root . '/other'], $scopes);
    }

    // The partition property: neither enumeration alone is enough

    public function testACoveredChildDeletedFromDiskIsStillInASlice(): void
    {
        // The folder is gone from disk but its rows are still live. If no slice covered it,
        // those rows would never be seeded into a missing-path index and the files would
        // never be soft-deleted. A whole-folder deletion silently ignored.
        $this->makeDirectories('survivor');
        $over = SettingsRegistry::SCAN_SLICE_TARGET_FILES + 1;

        $this->repository->method('countLiveFilesUnderDirectory')->willReturnCallback(
            fn(string $dir): int => $this->comparable($dir) === $this->root ? $over : 40000,
        );
        $this->repository->method('liveChildEntriesUnderDirectory')->willReturn([
            'directories' => [$this->root . '/survivor', $this->root . '/deleted-from-disk'],
            'files'       => [],
            'truncated'   => false,
        ]);

        $slices = $this->planner()->plan([$this->root], []);

        self::assertContains($this->root . '/deleted-from-disk', $this->allScopedDirectories($slices));
    }

    public function testABrandNewFolderWithNoRowsIsStillInASlice(): void
    {
        // The mirror failure: a folder that exists on disk but has no rows yet. If no slice
        // covered it, its files would never be walked and the scan would discover nothing.
        $this->makeDirectories('known', 'brand-new');
        $over = SettingsRegistry::SCAN_SLICE_TARGET_FILES + 1;

        $this->repository->method('countLiveFilesUnderDirectory')->willReturnCallback(
            fn(string $dir): int => $this->comparable($dir) === $this->root ? $over : 40000,
        );
        $this->repository->method('liveChildEntriesUnderDirectory')->willReturn([
            'directories' => [$this->root . '/known'],   // the DB has never heard of brand-new
            'files'       => [],
            'truncated'   => false,
        ]);

        $slices = $this->planner()->plan([$this->root], []);

        self::assertContains($this->root . '/brand-new', $this->allScopedDirectories($slices));
    }

    public function testLooseFilesInASplitDirectoryBecomeTheirOwnSlice(): void
    {
        // A path range covering "directly inside this directory" would swallow the child
        // subtrees again, so loose files travel as explicit file scopes instead.
        $this->makeDirectories('child');
        file_put_contents($this->root . '/loose.mkv', 'x');
        $over = SettingsRegistry::SCAN_SLICE_TARGET_FILES + 1;

        $this->repository->method('countLiveFilesUnderDirectory')->willReturnCallback(
            fn(string $dir): int => $this->comparable($dir) === $this->root ? $over : 40000,
        );
        $this->repository->method('liveChildEntriesUnderDirectory')->willReturn([
            'directories' => [$this->root . '/child'],
            'files'       => [$this->root . '/gone.mkv'],   // live row, already deleted on disk
            'truncated'   => false,
        ]);

        $slices = $this->planner()->plan([$this->root], []);

        $scopedFiles = [];
        foreach ($slices as $slice) {
            foreach ($slice->files as $file) {
                $scopedFiles[] = $this->comparable($file);
            }
        }
        self::assertContains($this->root . '/loose.mkv', $scopedFiles, 'on-disk loose file must be walked');
        self::assertContains($this->root . '/gone.mkv', $scopedFiles, 'live loose row must reach the missing pass');
    }

    /**
     * A linked child folder is a slice root like any other, because the walk keeps the link's
     * spelling for a root and decides it as it decides a link inside a folder.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('directoryLinkKinds')]
    public function testALinkedChildDirectoryIsEnumeratedFromDisk(string $kind): void
    {
        $this->makeDirectories('known', 'elsewhere/target');
        $link = $this->root . '/linked';
        $this->createDirectoryLink($kind, $this->root . '/elsewhere/target', $link);
        // An lstat() leaves is_dir() answering false for a junction, which the planner must survive.
        self::assertNotFalse(@lstat($link));
        $over = SettingsRegistry::SCAN_SLICE_TARGET_FILES + 1;

        $this->repository->method('countLiveFilesUnderDirectory')->willReturnCallback(
            fn(string $dir): int => $this->comparable($dir) === $this->root ? $over : 40000,
        );
        $this->repository->method('liveChildEntriesUnderDirectory')->willReturn([
            'directories' => [$this->root . '/known'],
            'files'       => [],
            'truncated'   => false,
        ]);

        $slices = $this->planner()->plan([$this->root], []);

        $all = $this->allScopedDirectories($slices);
        self::assertContains($this->root . '/known', $all);
        self::assertContains($link, $all);
        self::assertContains($this->root . '/elsewhere', $all);
    }

    /**
     * A linked folder over target stays one slice rooted at the link. Below it no walk meets the
     * link, so none records it for the watcher or keeps its rows when the target is gone.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('directoryLinkKinds')]
    public function testALinkedFolderOverTargetIsNotSplitBelowTheLink(string $kind): void
    {
        $this->makeDirectories('known', 'elsewhere/target/Season 01', 'elsewhere/target/Season 02');
        $link = $this->root . '/linked';
        $this->createDirectoryLink($kind, $this->root . '/elsewhere/target', $link);
        self::assertNotFalse(@lstat($link));

        $slices = $this->planOverTargetLink($link);

        self::assertContains([$link], array_map(fn(ScanSlice $s): array => $this->normalizedDirs($s), $slices));
        foreach ($this->allScopedDirectories($slices) as $directory) {
            self::assertStringStartsNotWith($link . '/', $directory);
        }
    }

    public function testALinkWhoseTargetIsGoneIsNotSplitBelowTheLink(): void
    {
        // The target exists while the link is made, because Windows cannot make a directory
        // symlink to a missing path.
        $this->makeDirectories('known', 'elsewhere/target/Season 01');
        $link = $this->root . '/linked';
        $this->createDirectoryLink('symlink', $this->root . '/elsewhere/target', $link);
        rmdir($this->root . '/elsewhere/target/Season 01');
        rmdir($this->root . '/elsewhere/target');

        $slices = $this->planOverTargetLink($link);

        self::assertContains([$link], array_map(fn(ScanSlice $s): array => $this->normalizedDirs($s), $slices));
        self::assertNotContains($link . '/Season 01', $this->allScopedDirectories($slices));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('directoryLinkKinds')]
    public function testAConfiguredRootThatIsALinkStillSplits(string $kind): void
    {
        $this->makeDirectories('target/showA', 'target/showB');
        $link = $this->root . '/library';
        $this->createDirectoryLink($kind, $this->root . '/target', $link);
        $over = SettingsRegistry::SCAN_SLICE_TARGET_FILES + 1;

        $this->repository->method('countLiveFilesUnderDirectory')->willReturnCallback(
            fn(string $dir): int => $this->comparable($dir) === $link ? $over : 30000,
        );
        $this->repository->method('liveChildEntriesUnderDirectory')->willReturn([
            'directories' => [$link . '/showA', $link . '/showB'],
            'files'       => [],
            'truncated'   => false,
        ]);
        $registry = self::createStub(\App\Config\Registry\LibraryRegistry::class);
        $registry->method('getLibrariesAndWorkFolders')->willReturn([
            new \App\Config\Model\Library('tv', 'TV', '', [new \App\Config\Model\LibraryPath($link, 'series', 1, null, false)]),
        ]);

        $slices = (new ScanSlicePlanner($this->repository, $this->logger, $registry))->plan([$link], []);

        $all = $this->allScopedDirectories($slices);
        self::assertContains($link . '/showA', $all);
        self::assertContains($link . '/showB', $all);
        self::assertNotContains($link, $all);
    }

    // Safety valves

    public function testAnIncompleteChildProbeKeepsTheDirectoryWhole(): void
    {
        // truncated means "this child list is not the whole story". Splitting on a partial
        // list would leave rows uncovered, so the directory stays in one piece instead.
        $this->makeDirectories('alpha');
        $over = SettingsRegistry::SCAN_SLICE_TARGET_FILES + 1;

        $this->repository->method('countLiveFilesUnderDirectory')->willReturn($over);
        $this->repository->method('liveChildEntriesUnderDirectory')->willReturn([
            'directories' => [],
            'files'       => [],
            'truncated'   => true,
        ]);

        $slices = $this->planner()->plan([$this->root], []);

        self::assertCount(1, $slices);
        self::assertSame([$this->root], $this->normalizedDirs($slices[0]));
    }

    public function testARootNestedInsideAnotherRootIsDropped(): void
    {
        // Slices are walked independently, with no shared duplicate guard, so an overlapping
        // pair would walk the nested tree twice and process every file in it twice.
        $this->makeDirectories('outer', 'outer/inner', 'separate');
        $over = SettingsRegistry::SCAN_SLICE_TARGET_FILES + 1;

        $this->repository->method('countLiveFilesUnderDirectory')->willReturnCallback(
            fn(string $dir): int => $this->comparable($dir) === $this->root . '/outer' ? $over : 40000,
        );
        $this->repository->method('liveChildEntriesUnderDirectory')->willReturn([
            'directories' => [$this->root . '/outer/inner'],
            'files'       => [],
            'truncated'   => false,
        ]);

        $slices = $this->planner()->plan(
            [$this->root . '/outer', $this->root . '/outer/inner', $this->root . '/separate'],
            [],
        );

        $all = $this->allScopedDirectories($slices);
        self::assertSame(
            count($all),
            count(array_unique($all)),
            'no directory may appear in two slices',
        );
    }

    // helpers

    private function planner(): ScanSlicePlanner
    {
        return new ScanSlicePlanner($this->repository, $this->logger, self::createStub(\App\Config\Registry\LibraryRegistry::class));
    }

    /**
     * Plans the temp root with it and `$link` both over target, the database holding two season
     * folders below the link.
     *
     * @return list<ScanSlice>
     */
    private function planOverTargetLink(string $link): array
    {
        $over = SettingsRegistry::SCAN_SLICE_TARGET_FILES + 1;
        $this->repository->method('countLiveFilesUnderDirectory')->willReturnCallback(
            fn(string $dir): int => in_array($this->comparable($dir), [$this->root, $link], true) ? $over : 30000,
        );
        $this->repository->method('liveChildEntriesUnderDirectory')->willReturnCallback(
            fn(string $dir): array => match ($this->comparable($dir)) {
                $this->root => ['directories' => [$this->root . '/known', $link], 'files' => [], 'truncated' => false],
                default => ['directories' => [$link . '/Season 01', $link . '/Season 02'], 'files' => [], 'truncated' => false],
            },
        );

        return $this->planner()->plan([$this->root], []);
    }

    /** Separator-agnostic comparison. ScanScopeNormalizer emits DIRECTORY_SEPARATOR. */
    private function comparable(string $path): string
    {
        return \App\Core\Utils\PathNormalizer::normalize($path);
    }

    /** @return list<string> */
    private function normalizedDirs(ScanSlice $slice): array
    {
        return array_map(fn(string $d): string => $this->comparable($d), $slice->directories);
    }

    /**
     * @param list<ScanSlice> $slices
     * @return list<string>
     */
    private function allScopedDirectories(array $slices): array
    {
        $out = [];
        foreach ($slices as $slice) {
            foreach ($slice->directories as $directory) {
                $out[] = $this->comparable($directory);
            }
        }
        return $out;
    }

    private function makeDirectories(string ...$relative): void
    {
        foreach ($relative as $path) {
            $full = $this->root . '/' . $path;
            if (!is_dir($full)) {
                mkdir($full, 0777, true);
            }
        }
    }
}
