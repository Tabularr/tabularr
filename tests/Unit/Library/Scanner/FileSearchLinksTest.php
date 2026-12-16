<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Config\Cli\RunOptions;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\PathNormalizer;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Files\LiveFileSnapshotRepository;
use App\Library\Scanner\FileSearch;
use App\Library\Scanner\ScanSlicePlanner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesDirectoryLinks;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Pins docs/LIBRARY_SCAN_CONTRACT.md "A linked folder is walked under one path": the walk
 * enters a linked folder only when its target is in no library, and a sliced walk finds what
 * an unsliced walk finds. Each case builds a real symbolic link or junction and removes the
 * link before the temporary directory is cleaned up, so the cleanup never reaches a target
 * through it.
 */
final class FileSearchLinksTest extends TestCase
{
    use CreatesDirectoryLinks;
    use CreatesTemporaryDirectories;

    private string $base = '';

    /** @var list<string> */
    private array $notices = [];

    /** @var list<string> */
    private array $warnings = [];

    protected function setUp(): void
    {
        $created = $this->createTemporaryDirectory('tabularr-walk-links');
        $this->base = PathNormalizer::normalize((string) realpath($created));
        mkdir($this->base . '/library/Real Show (2019)/Season 01', 0777, true);
        file_put_contents($this->base . '/library/Real Show (2019)/Season 01/Real.mkv', 'r');
        mkdir($this->base . '/outside/Show A/Season 01', 0777, true);
        file_put_contents($this->base . '/outside/Show A/Season 01/Episode One.mkv', 'x');
    }

    #[DataProvider('directoryLinkKinds')]
    public function testALinkedTitleFolderIsIndexedUnderTheLinkPath(string $kind): void
    {
        $link = $this->base . '/library/Show A (2020)';
        $this->createDirectoryLink($kind, $this->base . '/outside/Show A', $link);
        $search = $this->search([$this->base . '/library'], [$this->base . '/library']);

        $search->search();

        self::assertSame([
            $this->base . '/library/Real Show (2019)/Season 01/Real.mkv',
            $link . '/Season 01/Episode One.mkv',
        ], $search->getFiles());
        self::assertSame([$link => $this->base . '/outside/Show A'], $search->getFollowedLinks());
        self::assertSame([], $search->getUnreadableDirectories());
        self::assertSame([], $this->notices);
        self::assertSame([], $this->warnings);
    }

    #[DataProvider('directoryLinkKinds')]
    public function testALinkIntoAnotherLibraryIsPrunedAndIndexedUnderItsOwnPath(string $kind): void
    {
        mkdir($this->base . '/other/Other Show (2021)', 0777, true);
        file_put_contents($this->base . '/other/Other Show (2021)/Other.mkv', 'o');
        $this->createDirectoryLink($kind, $this->base . '/other/Other Show (2021)', $this->base . '/library/Other Show (2021)');
        $search = $this->search([$this->base . '/library', $this->base . '/other'], [$this->base . '/library']);

        $search->search();

        self::assertSame([$this->base . '/library/Real Show (2019)/Season 01/Real.mkv'], $search->getFiles());
        self::assertSame([], $search->getFollowedLinks());
        self::assertCount(1, $this->notices);
        self::assertStringContainsString('indexed under "' . PathNormalizer::forDisplay($this->base . '/other/Other Show (2021)') . '"', $this->notices[0]);
    }

    /** @return iterable<string, array{string, string}> */
    public static function loopTargets(): iterable
    {
        foreach (['symlink', 'junction'] as $kind) {
            yield $kind . ' to the root' => [$kind, '/library'];
            yield $kind . ' to an ancestor of the root' => [$kind, ''];
        }
    }

    #[DataProvider('loopTargets')]
    public function testALinkToTheRootOrAnAncestorEndsTheWalkWithOneNotice(string $kind, string $target): void
    {
        $this->createDirectoryLink($kind, $this->base . $target, $this->base . '/library/Real Show (2019)/Season 01/loop');
        $search = $this->search([$this->base . '/library'], [$this->base . '/library']);

        $search->search();

        self::assertSame([$this->base . '/library/Real Show (2019)/Season 01/Real.mkv'], $search->getFiles());
        self::assertSame([], $search->getFollowedLinks());
        self::assertCount(1, $this->notices);
        self::assertStringContainsString('a folder that holds it', $this->notices[0]);
        self::assertSame([], $this->warnings);
    }

    /** A folder that links back above itself from behind another link is a loop too. */
    public function testALinkBackToTheTargetOfAnEnteredLinkIsALoop(): void
    {
        $this->createDirectoryLink('symlink', $this->base . '/outside/Show A', $this->base . '/library/Show A (2020)');
        $this->createDirectoryLink('symlink', $this->base . '/outside/Show A', $this->base . '/outside/Show A/Season 01/back');
        $search = $this->search([$this->base . '/library'], [$this->base . '/library']);

        $search->search();

        self::assertCount(2, $search->getFiles());
        self::assertCount(1, $this->notices);
        self::assertStringContainsString('a folder that holds it', $this->notices[0]);
    }

    /**
     * A junction is always a folder, so one whose target is gone is a folder the walk could not
     * read. It gets a notice, because the scan warns about the link once per state.
     */
    public function testAJunctionWhoseTargetIsGoneIsAnUnreadableDirectory(): void
    {
        mkdir($this->base . '/gone');
        $link = $this->base . '/library/Gone Show (2018)';
        $this->createDirectoryLink('junction', $this->base . '/gone', $link);
        rmdir($this->base . '/gone');
        $search = $this->search([$this->base . '/library'], [$this->base . '/library']);

        $search->search();

        self::assertCount(1, $search->getFiles());
        self::assertSame([$link], $search->getUnreadableDirectories());
        self::assertSame([], $search->getFollowedLinks());
        self::assertSame([], $this->warnings);
        self::assertSame(['Not walking ' . PathNormalizer::forDisplay($link) . ', because the folder it links to is gone or cannot be read.'], $this->notices);
    }

    /**
     * A symbolic link whose target is gone does not say whether it named a folder, so it is
     * handed on as a file, as before, and listed for the caller that keeps the rows below it.
     */
    public function testASymbolicLinkWhoseTargetIsGoneIsListedAsDangling(): void
    {
        mkdir($this->base . '/gone');
        $link = $this->base . '/library/Gone Show (2018)';
        $this->createDirectoryLink('symlink', $this->base . '/gone', $link);
        rmdir($this->base . '/gone');
        $search = $this->search([$this->base . '/library'], [$this->base . '/library']);

        $search->search();

        self::assertSame([$link], $search->getDanglingLinks());
        self::assertSame([], $search->getUnreadableDirectories());
        self::assertSame([], $search->getFollowedLinks());
    }

    /**
     * A slice root that is a symbolic link whose target is gone is listed as dangling, so the
     * rows below it are kept. Windows realpath() answers the gone target rather than false.
     */
    public function testASliceRootThatIsASymbolicLinkWhoseTargetIsGoneIsListedAsDangling(): void
    {
        mkdir($this->base . '/gone');
        $link = $this->base . '/library/Gone Show (2018)';
        $this->createDirectoryLink('symlink', $this->base . '/gone', $link);
        rmdir($this->base . '/gone');
        $search = $this->search([$this->base . '/library'], [$this->base . '/library']);

        $search->searchScope([$link], []);

        self::assertSame([$link], $search->getDanglingLinks());
        self::assertSame([], $search->getFiles());
        self::assertSame(['Not walking ' . PathNormalizer::forDisplay($link) . ', because the folder it links to is gone.'], $this->notices);
    }

    /** The first link the listing names is entered, and the order is the filesystem's, so either may win. */
    #[DataProvider('directoryLinkKinds')]
    public function testTwoLinksToOneFolderAreIndexedOnceWithAWarning(string $kind): void
    {
        $links = [$this->base . '/library/Show A (2020)', $this->base . '/library/Show A Again (2020)'];
        foreach ($links as $link) {
            $this->createDirectoryLink($kind, $this->base . '/outside/Show A', $link);
        }
        $search = $this->search([$this->base . '/library'], [$this->base . '/library']);

        $search->search();

        $entered = array_keys($search->getFollowedLinks());
        self::assertCount(1, $entered);
        self::assertContains($entered[0], $links);
        self::assertSame([
            $this->base . '/library/Real Show (2019)/Season 01/Real.mkv',
            $entered[0] . '/Season 01/Episode One.mkv',
        ], $search->getFiles());
        $skipped = $entered[0] === $links[0] ? $links[1] : $links[0];
        self::assertCount(1, $this->warnings);
        self::assertStringStartsWith('Not entering "' . PathNormalizer::forDisplay($skipped) . '"', $this->warnings[0]);
    }

    /** A configured root that is itself a link is walked under its configured path, and is not a followed link. */
    public function testAConfiguredRootThatIsALinkIsWalked(): void
    {
        $root = $this->base . '/linked-library';
        $this->createDirectoryLink('symlink', $this->base . '/library', $root);
        $search = $this->search([$root], [$root]);

        $search->search();

        self::assertSame([$root . '/Real Show (2019)/Season 01/Real.mkv'], $search->getFiles());
        self::assertSame([], $search->getFollowedLinks());
    }

    /** A library without links walks as before and records nothing. */
    public function testALibraryWithoutLinksRecordsNoLinks(): void
    {
        $search = $this->search([$this->base . '/library'], [$this->base . '/library']);

        $search->search();

        self::assertSame([$this->base . '/library/Real Show (2019)/Season 01/Real.mkv'], $search->getFiles());
        self::assertSame([], $search->getFollowedLinks());
        self::assertSame([], $search->getDanglingLinks());
        self::assertSame([], $this->notices);
    }

    /**
     * A slice hands each linked folder to the walk as a root, and the walk decides it as it does
     * inside a folder, so the two discover the same paths and enter the same links.
     */
    #[DataProvider('directoryLinkKinds')]
    public function testASlicedAndAnUnslicedWalkReturnTheSamePaths(string $kind): void
    {
        mkdir($this->base . '/other/Other Show (2021)', 0777, true);
        file_put_contents($this->base . '/other/Other Show (2021)/Other.mkv', 'o');
        file_put_contents($this->base . '/library/loose.mkv', 'l');
        $this->createDirectoryLink($kind, $this->base . '/outside/Show A', $this->base . '/library/Show A (2020)');
        $this->createDirectoryLink($kind, $this->base . '/other/Other Show (2021)', $this->base . '/library/Other Show (2021)');
        $this->createDirectoryLink($kind, $this->base . '/library', $this->base . '/library/Real Show (2019)/loop');
        $libraries = [$this->base . '/library', $this->base . '/other'];

        $unsliced = $this->search($libraries, [$this->base . '/library']);
        $unsliced->search();

        $sliced = $this->search($libraries, []);
        $files = [];
        $followed = [];
        $slices = $this->planner($libraries)->plan([$this->base . '/library'], []);
        self::assertGreaterThan(1, count($slices), 'The planner must split the library for this test to compare anything.');
        foreach ($slices as $slice) {
            $sliced->searchScope($slice->directories, $slice->files);
            $files = array_merge($files, $sliced->getFiles());
            $followed += $sliced->getFollowedLinks();
        }
        sort($files);

        self::assertSame($unsliced->getFiles(), $files);
        self::assertSame($unsliced->getFollowedLinks(), $followed);
        self::assertSame([$this->base . '/library/Show A (2020)'], array_keys($followed));
    }

    /**
     * Over an SMB share `realpath()` does not resolve a link, so the walk enters it and records
     * the link's own path as its target. The administrative share stands in for a NAS.
     */
    #[DataProvider('directoryLinkKinds')]
    public function testALinkOnAShareIsEnteredAndRecordedUnderItsOwnPath(string $kind): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('The administrative share is Windows behavior.');
        }
        $share = '//localhost/' . strtoupper($this->base[0]) . '$/' . substr($this->base, 3);
        if (!is_dir($share)) {
            self::markTestSkipped('This account cannot open the administrative share that stands in for a NAS.');
        }
        $this->createDirectoryLink($kind, $this->base . '/outside/Show A', $this->base . '/library/Show A (2020)');
        $search = $this->search([$share . '/library'], [$share . '/library']);

        $search->search();

        $link = $share . '/library/Show A (2020)';
        self::assertContains($link . '/Season 01/Episode One.mkv', $search->getFiles());
        self::assertSame([$link], array_keys($search->getFollowedLinks()));
        self::assertTrue(PathNormalizer::equalsOnDisk($link, $search->getFollowedLinks()[$link]));
    }

    /**
     * A walk of `$directories` with `$roots` configured as one library each.
     *
     * @param list<string> $roots
     * @param list<string> $directories
     */
    private function search(array $roots, array $directories): FileSearch
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isSkipHidden')->willReturn(false);
        foreach (['getIncludeExtensions', 'getExcludeExtensions', 'getIncludePaths', 'getExcludePaths', 'getIncludeFilenames', 'getExcludeFilenames', 'getFiles'] as $method) {
            $runOptions->method($method)->willReturn([]);
        }
        $runOptions->method('getDirectories')->willReturn($directories);
        $runOptions->method('isRunAll')->willReturn(false);

        $logger = self::createStub(LoggerInterface::class);
        $logger->method('notice')->willReturnCallback(function (string $message): void {
            $this->notices[] = $message;
        });
        $logger->method('warning')->willReturnCallback(function (string $message): void {
            $this->warnings[] = $message;
        });

        return new FileSearch($logger, $runOptions, $this->registry($roots), self::createStub(ScanExclusionPolicyFactory::class));
    }

    /**
     * A planner over a database that puts the library over the slice target and each child
     * near it, so every child becomes a slice of its own.
     *
     * @param list<string> $roots
     */
    private function planner(array $roots): ScanSlicePlanner
    {
        $repository = self::createStub(LiveFileSnapshotRepository::class);
        $library = $this->base . '/library';
        $repository->method('countLiveFilesUnderDirectory')->willReturnCallback(
            static fn(string $directory): int => PathNormalizer::normalize($directory) === $library
                ? SettingsRegistry::SCAN_SLICE_TARGET_FILES + 1
                : SettingsRegistry::SCAN_SLICE_TARGET_FILES,
        );
        $repository->method('liveChildEntriesUnderDirectory')->willReturn(['directories' => [], 'files' => [], 'truncated' => false]);

        return new ScanSlicePlanner($repository, self::createStub(LoggerInterface::class), $this->registry($roots));
    }

    /** @param list<string> $roots */
    private function registry(array $roots): LibraryRegistry
    {
        $libraries = [];
        foreach ($roots as $index => $root) {
            $libraries[] = new Library('lib' . $index, 'Library ' . $index, '', [new LibraryPath($root, 'tv', 1, null, false)]);
        }
        $registry = self::createStub(LibraryRegistry::class);
        $registry->method('getLibraries')->willReturn($libraries);
        $registry->method('getLibrariesAndWorkFolders')->willReturn($libraries);

        return $registry;
    }
}
