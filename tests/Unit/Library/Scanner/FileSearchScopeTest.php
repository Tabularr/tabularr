<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Config\Cli\RunOptions;
use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use App\Core\Models\LogLevel;
use App\Core\Utils\PathNormalizer;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Scanner\FileSearch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * How {@see FileSearch} decides what to walk and what counts as one file.
 *
 * `FileSearchTest` proves the walk finds the files that are there, survives an
 * unreadable directory, and ticks as it goes. It never asks the scope arithmetic in
 * front of the walk: which of `--file`, `--dir` and `--all` win, what a blank entry
 * does, and whether the same root named twice is walked twice. Mutation testing found
 * all of it open. The `array_filter()` that drops blank entries could be unwrapped, the
 * `array_unique()` that collapses a duplicated library path could be removed, `&&`
 * could become `||` in the run-all guard, and the duplicate-file guard's `true` could
 * be `false`, with the suite green.
 *
 * A scan's scope is what its counts describe. A root walked twice reports every file it
 * holds twice, and the reconcile phase sizes its slices off that number. A blank string
 * surviving into the directory list is `is_dir('')`, which is a warning line per run
 * and a scope one entry shorter than the operator configured.
 */
final class FileSearchScopeTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('filesearch-scope');
        $this->logger = new SpyLogger();
    }

    /** Creates `$name` under the scratch root and returns its forward-slash path. */
    private function file(string $name, string $contents = 'x'): string
    {
        $path = $this->root . '/' . $name;
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        file_put_contents($path, $contents);

        return str_replace('\\', '/', $path);
    }

    private function dir(string $name): string
    {
        $path = $this->root . '/' . $name;
        mkdir($path, 0777, true);

        return str_replace('\\', '/', $path);
    }

    private SpyLogger $logger;

    /**
     * Every message logged at the given level, in order.
     *
     * The logger is a spy rather than a stub throughout this file, because several of
     * the decisions here have no other visible effect: a blank entry that survives the
     * scope filter produces a "Not walking" notice and an otherwise identical
     * result, and a walk that found nothing says so. Reading those back is what tells a
     * filter that ran from one that did not.
     *
     * @return list<string>
     */
    private function logged(LogLevel $level): array
    {
        $out = [];
        foreach ($this->logger->entries as $entry) {
            if ($entry['level'] === $level && is_string($entry['message'])) {
                $out[] = $entry['message'];
            }
        }

        return $out;
    }

    /**
     * @param list<string> $files
     * @param list<string> $directories
     * @param list<Library> $libraries
     * @param list<string> $includePaths
     * @param list<string> $excludePaths
     */
    private function search(array $files, array $directories, bool $runAll, array $libraries = [], array $includePaths = [], array $excludePaths = []): FileSearch
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isSkipHidden')->willReturn(false);
        $runOptions->method('getIncludeExtensions')->willReturn([]);
        $runOptions->method('getExcludeExtensions')->willReturn([]);
        $runOptions->method('getIncludePaths')->willReturn($includePaths);
        $runOptions->method('getExcludePaths')->willReturn($excludePaths);
        $runOptions->method('getIncludeFilenames')->willReturn([]);
        $runOptions->method('getExcludeFilenames')->willReturn([]);
        $runOptions->method('getFiles')->willReturn($files);
        $runOptions->method('getDirectories')->willReturn($directories);
        $runOptions->method('isRunAll')->willReturn($runAll);

        $registry = FixedLibraryRegistry::of($libraries);

        return new FileSearch(
            $this->logger,
            $runOptions,
            $registry,
            self::createStub(ScanExclusionPolicyFactory::class),
        );
    }

    /** @param list<string> $paths */
    private function library(string $id, array $paths): Library
    {
        return new Library($id, $id, '', array_map(
            static fn(string $p): LibraryPath => new LibraryPath($p, 'unknown', 1, null, false),
            $paths,
        ));
    }

    //  resolveConfiguredScope(): what is walked, and only that

    /**
     *  A blank or whitespace-only entry is dropped from BOTH lists before anything is
     * probed. These arrive from a config array whose entries were edited to empty, or from
     * a CLI `--dir=` with nothing after it; left in, each becomes an `is_dir('')` and a
     * "Not walking" notice per run, and. Worse. Makes the list non-empty, so the
     * `--all` expansion below never fires and a run-all scan walks nothing at all.
     *
     * @param list<string> $supplied
     */
    #[DataProvider('blankEntryProvider')]
    public function testBlankAndWhitespaceOnlyEntriesAreDroppedFromBothHalvesOfTheScope(array $supplied): void
    {
        $real = $this->dir('real');

        [$directories, $files] = $this->search($supplied, $supplied, false)->resolveConfiguredScope();
        self::assertSame([], $directories, 'blank entries are not folders');
        self::assertSame([], $files, 'nor files');

        [$directories2] = $this->search([], array_merge($supplied, [$real]), false)->resolveConfiguredScope();
        self::assertSame([$real], $directories2, 'and the real entries beside them survive, re-indexed');
    }

    /** @return iterable<string, array{list<string>}> */
    public static function blankEntryProvider(): iterable
    {
        yield 'empty strings' => [['', '']];
        yield 'spaces'        => [['   ']];
        yield 'a tab'         => [["\t"]];
        yield 'a newline'     => [["\n"]];
        yield 'mixed blanks'  => [['', ' ', "\t\n"]];
    }

    /**
     * The surviving entries are re-indexed. `array_filter()` preserves keys, and the walk
     * hands this list on to callers that record it as the scope a run visited
     * ({@see \App\Library\Models\ScanStats::$walkedRoots}). A gapped array serializes
     * to a JSON object rather than an array, and the consumer reads a different shape.
     */
    public function testTheSurvivingScopeIsAPackedList(): void
    {
        $a = $this->dir('a');
        $b = $this->dir('b');

        [$directories] = $this->search([], ['', $a, '  ', $b], false)->resolveConfiguredScope();

        self::assertSame([$a, $b], $directories);
        self::assertSame([0, 1], array_keys($directories));
    }

    /**
     *  The run-all expansion needs both lists empty and the flag set. Any one of the
     * three alone must not trigger it: an operator who asked for one directory and also
     * left `--all` on gets that directory, not the whole library. The difference between
     * a one-minute targeted scan and an hour-long one.
     */
    #[DataProvider('runAllGateProvider')]
    public function testTheRunAllExpansionNeedsAnEmptyScopeAndTheFlag(
        bool $withFile,
        bool $withDirectory,
        bool $runAll,
        bool $expectExpansion,
    ): void {
        $libraryRoot = $this->dir('library');
        $explicitDir = $this->dir('explicit');
        $explicitFile = $this->file('one.mkv');

        [$directories] = $this->search(
            $withFile ? [$explicitFile] : [],
            $withDirectory ? [$explicitDir] : [],
            $runAll,
            [$this->library('lib', [$libraryRoot])],
        )->resolveConfiguredScope();

        self::assertSame(
            $expectExpansion,
            in_array($libraryRoot, $directories, true),
            'the configured library path is walked only when nothing else was asked for',
        );
    }

    /** @return iterable<string, array{bool, bool, bool, bool}> */
    public static function runAllGateProvider(): iterable
    {
        //                              file,  dir,   all,   expands
        yield 'nothing asked, all on'  => [false, false, true,  true];
        yield 'nothing asked, all off' => [false, false, false, false];
        yield 'a file named, all on'   => [true,  false, true,  false];
        yield 'a dir named, all on'    => [false, true,  true,  false];
        yield 'both named, all on'     => [true,  true,  true,  false];
    }

    /**
     *  The same path configured in two libraries is walked once. Duplicated roots are an
     * ordinary configuration. A "Movies" and an "All media" library over the same folder
     *. And without the collapse every file under it is counted twice, discovered twice,
     * and reported twice in a scan's totals.
     */
    public function testARootConfiguredInTwoLibrariesIsWalkedOnce(): void
    {
        $shared = $this->dir('shared');
        $other = $this->dir('other');

        [$directories] = $this->search([], [], true, [
            $this->library('movies', [$shared, $other]),
            $this->library('everything', [$shared]),
        ])->resolveConfiguredScope();

        self::assertSame([$shared, $other], $directories);
    }

    /** A library-wide run walks the libraries. A work folder is never part of one. */
    public function testTheRunAllExpansionLeavesWorkFoldersOut(): void
    {
        $films = $this->dir('films');
        $downloads = $this->dir('downloads');

        [$directories] = $this->search([], [], true, [
            $this->library('films', [$films]),
            new Library('downloads', 'Downloads', '', [new LibraryPath($downloads, 'unknown', 1, null, false)], LibraryKind::WorkFolder),
        ])->resolveConfiguredScope();

        self::assertSame([$films], $directories);
    }

    /** The de-duplicated list is packed too. `array_unique()` also preserves keys. */
    public function testTheDeduplicatedScopeIsAlsoAPackedList(): void
    {
        $shared = $this->dir('shared');
        $other = $this->dir('other');

        [$directories] = $this->search([], [], true, [
            $this->library('a', [$shared]),
            $this->library('b', [$shared]),
            $this->library('c', [$other]),
        ])->resolveConfiguredScope();

        self::assertSame([0, 1], array_keys($directories));
    }

    /** The directories-only accessor answers the same thing, and does not shift the tuple. */
    public function testTheDirectoriesOnlyAccessorAgreesWithTheTuple(): void
    {
        $dir = $this->dir('d');
        $file = $this->file('f.mkv');
        $search = $this->search([$file], [$dir], false);

        self::assertSame($search->resolveConfiguredScope()[0], $search->resolvedScopeDirectories());
        self::assertSame([$dir], $search->resolvedScopeDirectories());
    }

    /**
     * An empty scope is a no-op that says so, and leaves every counter at zero rather than
     * at whatever the previous walk on this long-lived instance left there.
     */
    public function testAnEmptyScopeWalksNothingAndResetsTheCounters(): void
    {
        $dir = $this->dir('library');
        $this->file('library/a.mkv');

        $search = $this->search([], [$dir], false);
        $search->search();
        self::assertSame(1, $search->getTotalFiles());

        $empty = $this->search([], [], false);
        $empty->search();
        self::assertSame([], $empty->getFiles());
        self::assertSame(0, $empty->getTotalFiles());
        self::assertSame(0, $empty->getScopeFileCount());
        self::assertSame([], $empty->getUnreadableDirectories());
    }

    //  The walk: one file is one file

    /**
     *  A file named explicitly and sitting under a named directory is emitted once
     * and counted once. This is the ordinary shape of a targeted re-scan. "this file,
     * and also its folder". And a duplicate is not cosmetic: the discovered list is what
     * the scan iterates, so the file is stat'd, hashed and written twice.
     */
    public function testAFileNamedTwiceOverIsFoundOnce(): void
    {
        $dir = $this->dir('library');
        $file = $this->file('library/a.mkv');
        $this->file('library/b.mkv');

        $search = $this->search([$file, $file], [$dir, $dir], false);
        $search->search();

        self::assertCount(2, $search->getFiles(), 'two distinct files, however many times they were named');
        self::assertSame(2, $search->getTotalFiles());
        self::assertSame(2, $search->getScopeFileCount(), 'the pre-filter count must not double either');
    }

    /**
     * A named file that is not on disk is one the walk could not see and one that is gone, so a
     * run on named files can list it as not found, while a named file inside a silent share is
     * only unseen, because nothing asked whether it is there.
     */
    public function testANamedFileThatIsNotOnDiskIsMissingAndUnseen(): void
    {
        $dir = $this->dir('library');
        $kept = $this->file('library/a.mkv');
        $gone = $this->root . '/library/gone.mkv';
        $share = $this->dir('library/share');
        $silent = $this->file('library/share/b.mkv');

        $search = $this->search([$kept, $gone, $silent], [], false);
        $search->skipSilentFolders([$share]);
        $search->search();

        self::assertSame([$gone], $search->getMissingFiles());
        self::assertEqualsCanonicalizing([$gone, $silent], $search->getUnseenFiles());

        $search->clear();
        self::assertSame([], $search->getMissingFiles());
        unset($dir);
    }

    /** The same holds for the path-list entry point, which has its own copy of the guard. */
    public function testSearchFromPathsAlsoCountsAFileOnce(): void
    {
        $file = $this->file('a.mkv');
        $other = $this->file('b.mkv');

        $search = $this->search([], [], false);
        $search->searchFromPaths([$file, $file, $other, $file]);

        self::assertSame([$file, $other], $search->getFiles());
        self::assertSame(2, $search->getScopeFileCount());
    }

    /**
     * `searchFromPaths()` skips a path that is blank or is not a file, without warning and
     * without counting it. It is fed from event queues and stored rows, where a deleted
     * file is an ordinary entry rather than a fault.
     */
    public function testSearchFromPathsSkipsBlanksAndPathsThatAreNotFiles(): void
    {
        $real = $this->file('real.mkv');
        $directory = $this->dir('a-directory');

        $search = $this->search([], [], false);
        $search->searchFromPaths(['', '   ', $directory, $this->root . '/gone.mkv', $real]);

        self::assertSame([$real], $search->getFiles());
        self::assertSame(1, $search->getScopeFileCount());
    }

    /**
     * A listed path the run's Required Paths refuse is dropped before the disk is read for it,
     * so a narrow Required Path over a whole library reads the disk only for the files it
     * keeps. The refused path still counts in the scope, and a gone one counts too, because
     * telling it apart would take the disk read.
     */
    public function testSearchFromPathsReadsNoDiskForAPathTheFilterRefuses(): void
    {
        $kept = $this->file('Show A/E01.mkv');
        $refused = $this->file('Show B/E01.mkv');

        $search = $this->search([], [], false, [], ['Show A']);
        $search->searchFromPaths([$refused, $kept, $refused, $this->root . '/Show B/gone.mkv', $this->root . '/Show A/gone.mkv']);

        self::assertSame([[$kept], 3], [$search->getFiles(), $search->getScopeFileCount()]);
    }

    /**
     * A library read keeps exactly the files a walk keeps, and counts the same scope, for every
     * kind of Required and Excluded Path: a delimited regex, one with a flag, plain text, and a
     * pattern with backslashes, written as a regex class or as a Windows path that is literal.
     *
     * @param list<string> $include
     * @param list<string> $exclude
     */
    #[DataProvider('pathPatterns')]
    public function testALibraryReadKeepsWhatAWalkKeepsForEveryPatternKind(array $include, array $exclude, int $kept): void
    {
        $all = [];
        foreach (['Show A/E01.mkv', 'Show A/E02.mkv', 'Show B/E01.mkv', 'Show C/E10.mkv', 'Show C/notes.txt'] as $name) {
            $all[] = $this->file($name);
        }
        $root = str_replace('\\', '/', $this->root);

        $walk = $this->search([], [$root], false, [], $include, $exclude);
        $walk->search();
        $read = $this->search([], [], false, [], $include, $exclude);
        $read->searchFromPaths($all);

        self::assertCount($kept, $walk->getFiles());
        self::assertSame([$walk->getFiles(), $walk->getScopeFileCount()], [$read->getFiles(), $read->getScopeFileCount()]);
        self::assertSame(5, $read->getScopeFileCount());
    }

    /** @return array<string, array{list<string>, list<string>, int}> */
    public static function pathPatterns(): array
    {
        return [
            'a regex' => [['/Show [AB]\//'], [], 3],
            'a regex with a flag' => [['/show b/i'], [], 1],
            'plain text' => [['Show A'], [], 2],
            'a backslash class in a regex' => [['#E0\d\.mkv#'], [], 3],
            'a Windows path, which is literal' => [['Show A\E01.mkv'], [], 0],
            'an excluded regex' => [[], ['/E0[12]/'], 2],
            'an excluded Windows path' => [[], ['\\Show B\\'], 5],
            'both' => [['Show'], ['#\.txt$#'], 4],
        ];
    }

    /**
     * A symbolic link named as a target keeps its own name, as the directory walk lists it,
     * so a task handed the link and its target acts on both. A dangling link names no file.
     */
    public function testALinkNamedAsATargetKeepsItsOwnName(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Creating a symbolic link needs a privilege the Windows development host does not hold.');
        }
        $target = $this->file('Season 01/E01.mkv');
        $link = $this->root . '/Season 01/E16.mkv';
        symlink('E01.mkv', $link);
        symlink('gone.mkv', $this->root . '/Season 01/E17.mkv');

        $explicit = $this->search([$target, $link, $this->root . '/Season 01/E17.mkv'], [], false);
        $explicit->search();
        $paths = $this->search([], [], false);
        $paths->searchFromPaths([$link, $target]);

        self::assertSame([$target, $link], $explicit->getFiles());
        self::assertSame([$target, $link], $paths->getFiles());
    }

    /** Results come back sorted, so a scan's ordering does not depend on directory order. */
    public function testResultsAreSorted(): void
    {
        $dir = $this->dir('library');
        foreach (['c.mkv', 'a.mkv', 'b.mkv'] as $name) {
            $this->file('library/' . $name);
        }

        $search = $this->search([], [$dir], false);
        $search->search();

        $files = $search->getFiles();
        $sorted = $files;
        sort($sorted);
        self::assertSame($sorted, $files);
    }

    /**
     * `clear()` empties everything a long-lived worker could otherwise read back from the
     * previous job. The list, both counters and the unreadable-directory ledger. Under
     * FrankenPHP this service outlives the request that used it.
     */
    public function testClearResetsEveryPieceOfPerWalkState(): void
    {
        $dir = $this->dir('library');
        $this->file('library/a.mkv');

        $search = $this->search([], [$dir], false);
        $search->search();
        self::assertSame(1, $search->getTotalFiles());

        $search->clear();

        self::assertSame([], $search->getFiles());
        self::assertSame(0, $search->getTotalFiles());
        self::assertSame(0, $search->getScopeFileCount());
        self::assertSame([], $search->getUnreadableDirectories());
    }

    /**
     * A silent share is listed in its parent and never opened, so nothing under it is found
     * and it is not unreadable. `clear()` drops it, so the next walk opens it again.
     */
    public function testASilentFolderIsNotOpenedUntilClear(): void
    {
        $dir = $this->dir('library');
        $this->file('library/a.mkv');
        $share = $this->dir('library/share');
        $this->file('library/share/b.mkv');
        $search = $this->search([], [$dir], false);

        $search->skipSilentFolders([$share]);
        $search->search();

        self::assertSame(1, $search->getTotalFiles());
        self::assertSame([], $search->getUnreadableDirectories());

        $search->clear();
        $search->search();

        self::assertSame(2, $search->getTotalFiles());
    }

    /**
     * A slice's root and an explicit file inside a silent share are passed by before anything
     * asks them, because a slice of a library can be a title folder on the share.
     */
    public function testASliceInsideASilentFolderIsNotAsked(): void
    {
        $dir = $this->dir('library');
        $share = $this->dir('library/share');
        $film = $this->dir('library/share/Film (2006)');
        $this->file('library/share/Film (2006)/a.mkv');
        $loose = $this->file('library/share/b.mkv');
        $local = $this->dir('library/Local (2001)');
        $this->file('library/Local (2001)/c.mkv');
        $search = $this->search([], [$dir], false);

        $search->skipSilentFolders([$share]);
        $search->searchScope([$film, $local], [$loose]);

        self::assertSame(1, $search->getTotalFiles());
        self::assertSame([], $search->getUnreadableDirectories());
    }

    //  The progress tick

    /**
     *  The tick lands on the interval, and the walk ends on the truth.
     *
     * 501 files against an interval of 500 is the smallest scope that tells the two apart:
     * the modulus fires once mid-walk, and the final tick then has to correct 500 to 501.
     * Without the closing tick a 12,499-file walk finishes reporting 12,000 and leaves that
     * figure on screen while the next phase runs, which is the "is it stuck?" the ticking
     * exists to answer in the first place.
     *
     * A modulus turned into a multiplication ticks on every file instead of every 500th,
     * which is a callback per `stat()` on a library-sized walk.
     */
    public function testTheWalkTicksOnTheIntervalAndClosesOnTheRealTotal(): void
    {
        $dir = $this->dir('library');
        for ($i = 0; $i < 501; $i++) {
            file_put_contents($dir . '/f' . str_pad((string) $i, 4, '0', STR_PAD_LEFT) . '.mkv', 'x');
        }

        /** @var list<int> $seen */
        $seen = [];
        $search = $this->search([], [$dir], false);
        $search->search(static function (int $count) use (&$seen): void {
            $seen[] = $count;
        });

        self::assertSame(501, $search->getScopeFileCount());
        self::assertSame([500, 501], $seen, 'one interval tick, then the closing correction');
    }

    /** No callback, no ticking. And no crash from calling one that was never given. */
    public function testAWalkWithoutACallbackSimplyDoesNotTick(): void
    {
        $dir = $this->dir('library');
        $this->file('library/a.mkv');

        $search = $this->search([], [$dir], false);
        $search->search();

        self::assertSame(1, $search->getTotalFiles());
    }

    /**
     * A walk that found nothing does not fire the closing tick: there is no figure to
     * correct, and a `0` arriving on the progress line reads as a reset rather than as an
     * answer.
     */
    public function testAWalkThatSeesNoFilesFiresNoClosingTick(): void
    {
        $dir = $this->dir('empty-library');

        /** @var list<int> $seen */
        $seen = [];
        $search = $this->search([], [$dir], false);
        $search->search(static function (int $count) use (&$seen): void {
            $seen[] = $count;
        });

        self::assertSame([], $seen);
        self::assertSame(0, $search->getScopeFileCount());
    }

    /**
     *  `searchScope()` drops blank roots the same way the configured scope does, and the
     * notice log is the proof: a blank that survives the filter is walked, fails
     * `is_dir()`, and writes "Not walking" with nothing after it. The result is
     * identical either way, so the log line is the only place the dropped entry is
     * visible. And one spurious line per slice, on a phase that runs a slice per
     * batch, is how a scan's log stops being readable.
     */
    public function testAnExplicitScopeDropsBlankEntriesWithoutWarningAboutThem(): void
    {
        $dir = $this->dir('library');
        $file = $this->file('library/a.mkv');

        $search = $this->search([], [], false);
        $search->searchScope(['', '  ', "\t", $dir], ['', '  ', $file]);

        self::assertSame([$file], $search->getFiles());
        self::assertSame(1, $search->getScopeFileCount(), 'named twice over, counted once');
        self::assertSame(
            [],
            $this->logged(LogLevel::Notice),
            'a blank entry is not an invalid folder — it is not a folder at all',
        );
    }

    /** The configured scope drops them the same way, and says nothing about them either. */
    public function testTheConfiguredScopeDropsBlankEntriesWithoutWarningAboutThem(): void
    {
        $dir = $this->dir('library');
        $this->file('library/a.mkv');

        $search = $this->search(['', '  '], ['', "\t", $dir], false);
        $search->search();

        self::assertSame(1, $search->getTotalFiles());
        self::assertSame([], $this->logged(LogLevel::Notice));
    }

    /**
     * A directory gone from disk is named at notice, which keeps it off the Events page. The
     * scope resolver reports an unopenable root, and a folder gone below one is what a delete
     * or a move left behind.
     */
    public function testADirectoryGoneFromDiskIsNamedAtNoticeAndNotWarnedAbout(): void
    {
        $missing = $this->root . '/no-such-directory';

        $search = $this->search([], [$missing], false);
        $search->search();

        self::assertSame(
            ['Not walking ' . PathNormalizer::forDisplay($missing) . ', because it is not a folder on disk.'],
            $this->logged(LogLevel::Notice),
        );
        self::assertSame([], $this->logged(LogLevel::Warning));
    }

    //  What the walk says when there is nothing to say

    /**
     *  "No files matched the criteria." is written when the walk found none, and not
     * when it found some. Both entry points have their own copy of that guard, and both
     * are one character from being inverted. A scan that says it found nothing while
     * handing back a list is the report that gets believed over the list.
     */
    public function testTheEmptyResultNoticeIsWrittenOnlyWhenThereReallyIsNothing(): void
    {
        $emptyDir = $this->dir('empty');
        $withFiles = $this->dir('full');
        $this->file('full/a.mkv');

        $this->search([], [$emptyDir], false)->search();
        self::assertSame(['No files matched the criteria.'], array_values(array_filter($this->logged(LogLevel::Debug), static fn(string $line): bool => $line === 'No files matched the criteria.')));
        self::assertSame([], $this->logged(LogLevel::Info));

        $this->logger->entries = [];
        $this->search([], [$withFiles], false)->search();
        self::assertSame([], array_values(array_filter($this->logged(LogLevel::Debug), static fn(string $line): bool => $line === 'No files matched the criteria.')), 'one file is not "no files"');
        self::assertSame([], $this->logged(LogLevel::Info));
    }

    /** …and `searchFromPaths()` holds the same rule through its own copy of the guard. */
    public function testSearchFromPathsWritesTheSameNoticeOnlyWhenEmpty(): void
    {
        $file = $this->file('a.mkv');

        $this->search([], [], false)->searchFromPaths([$this->root . '/gone.mkv']);
        self::assertSame(['No files matched the criteria.'], array_values(array_filter($this->logged(LogLevel::Debug), static fn(string $line): bool => $line === 'No files matched the criteria.')));
        self::assertSame([], $this->logged(LogLevel::Info));

        $this->logger->entries = [];
        $this->search([], [], false)->searchFromPaths([$file]);
        self::assertSame([], array_values(array_filter($this->logged(LogLevel::Debug), static fn(string $line): bool => $line === 'No files matched the criteria.')));
        self::assertSame([], $this->logged(LogLevel::Info));
    }

    /**
     *  An empty configured scope stops before the walk rather than walking nothing.
     * The two are not the same: falling through runs the walk's own empty-result path and
     * writes "No files matched the criteria." underneath the warning that already
     * explained why. Two lines for one fact, the second of which reads as a scan that
     * looked and found nothing rather than one that was never given a scope.
     */
    public function testAnEmptyScopeReturnsBeforeTheWalkRatherThanWalkingNothing(): void
    {
        $search = $this->search([], [], false);
        $search->search();

        self::assertSame(
            ['No explicit target files or folders were provided. Use --run-all=true to run across all libraries.'],
            $this->logged(LogLevel::Warning),
        );
        self::assertSame([], array_values(array_filter($this->logged(LogLevel::Debug), static fn(string $line): bool => $line === 'No files matched the criteria.')), 'and nothing about matching criteria');
        self::assertSame([], $this->logged(LogLevel::Info));
    }

    /**
     * A scope of files alone is a scope: the early return needs both lists empty, and
     * a `--file` run with no `--dir` must reach the walk rather than be turned away.
     */
    public function testAScopeOfFilesAloneStillReachesTheWalk(): void
    {
        $file = $this->file('a.mkv');

        $search = $this->search([$file], [], false);
        $search->search();

        self::assertSame([$file], $search->getFiles());
        self::assertSame([], $this->logged(LogLevel::Warning));
    }

    //  The explicit-files half of the walk

    /**
     *  A path named with `--file` that is not a file is skipped rather than counted.
     * A directory is the realistic mistake, and the guard's short-circuit is what stops it
     * entering the results: counted, it becomes a "file" the scan then tries to stat,
     * hash and store.
     */
    public function testADirectoryNamedAsAnExplicitFileIsSkippedRatherThanCounted(): void
    {
        $dir = $this->dir('a-directory');
        $real = $this->file('real.mkv');

        $search = $this->search([$dir, $real, $this->root . '/gone.mkv'], [], false);
        $search->search();

        self::assertSame([$real], $search->getFiles());
        self::assertSame(1, $search->getScopeFileCount());
    }

    /**
     *  And a skipped one does not end the loop. `--file` lists arrive from event queues
     * and stored rows where a deleted entry is ordinary, so a `break` in place of the
     * `continue` would silently drop every file after the first stale one. The more
     * files were asked for, the more are lost.
     */
    public function testASkippedExplicitFileDoesNotEndTheLoop(): void
    {
        $first = $this->file('first.mkv');
        $last = $this->file('last.mkv');

        $search = $this->search([$first, $this->root . '/gone.mkv', $last], [], false);
        $search->search();

        self::assertSame([$first, $last], $search->getFiles(), 'the entry after the stale one survives');
    }

    /** The explicit-files loop ticks progress too. It has its own call to the ticker. */
    public function testTheExplicitFilesLoopReportsItsProgress(): void
    {
        /** @var list<string> $files */
        $files = [];
        for ($i = 0; $i < 500; $i++) {
            $files[] = $this->file('bulk/f' . str_pad((string) $i, 4, '0', STR_PAD_LEFT) . '.mkv');
        }

        /** @var list<int> $seen */
        $seen = [];
        $search = $this->search($files, [], false);
        $search->search(static function (int $count) use (&$seen): void {
            $seen[] = $count;
        });

        self::assertSame(500, $search->getScopeFileCount());
        self::assertSame([500, 500], $seen, 'the interval tick, then the closing one on the same figure');
    }

    /** `searchFromPaths()` sorts its results too. It has its own `sort()`. */
    public function testSearchFromPathsSortsItsResults(): void
    {
        $c = $this->file('c.mkv');
        $a = $this->file('a.mkv');
        $b = $this->file('b.mkv');

        $search = $this->search([], [], false);
        $search->searchFromPaths([$c, $a, $b]);

        self::assertSame([$a, $b, $c], $search->getFiles());
    }

    /**
     * Recorded, not chased: `$seen[$path] = true` could be `false` at all three sites and
     * nothing would change, because the guard beside it is `isset()`, which answers true
     * for `false` and only false for `null`. The set is used as a set; its values are
     * never read. Three equivalent mutants.
     */
    public function testTheDuplicateGuardIsASetWhoseValuesAreNeverRead(): void
    {
        $file = $this->file('a.mkv');

        $search = $this->search([$file, $file, $file], [], false);
        $search->search();

        self::assertSame([$file], $search->getFiles());
        self::assertSame(1, $search->getScopeFileCount());
    }

    /** A named file that is not there is reported as it was given, and a later walk forgets it. */
    public function testANamedFileThatIsNotThereIsReported(): void
    {
        $there = $this->file('there.mkv');
        $gone = $this->root . '/gone.mkv';

        $search = $this->search([$there, $gone, $there, $gone], [], false);
        $search->search();

        self::assertSame([[$there], [$gone]], [$search->getFiles(), $search->getUnseenFiles()]);
        $search->searchFromPaths([]);
        self::assertSame([], $search->getUnseenFiles());
    }
}
