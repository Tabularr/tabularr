<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\ExecutableSearch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Tests\Support\PortableExecutable;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The PATH walk every external tool on the box is found through.
 *
 * 408 lines and, until an Infection run, no test of its own. Infection refused it with "no
 * mirrored test file found", which is the tool working: a run pointed at code no test maps
 * to reports a clean sweep off zero covered mutants (trap 12's shape).
 *
 * Everything here is arranged on the real filesystem with `putenv()`, because that is the
 * only seam the class has: it reads `PATH` and `PATHEXT` through
 * {@see \App\Core\Process\ProcessEnvironment}, which resolves them out of the process
 * environment. `PortableExecutable` plants 182 bytes that the PE probe reads as a real
 * console or GUI build, so the GUI rejection is asserted on a header rather than on a name.
 */
final class ExecutableSearchTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root = '';

    /** @var array<string, string|false> */
    private array $environment = [];

    protected function setUp(): void
    {
        // One separator, not two. A root holding both satisfies a mutant that ANDs the two
        // `str_contains` checks as well as the real `||`, so that mutant survives the path
        // test below. The helper's path is forward slashes throughout.
        $root = $this->createTemporaryDirectory('executable-search');
        $this->root = $root;

        foreach (['PATH', 'PATHEXT', 'EXEC_SEARCH_FIXTURE'] as $name) {
            $this->environment[$name] = getenv($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            if ($value === false) {
                putenv($name);

                continue;
            }
            putenv($name . '=' . $value);
        }
        $this->environment = [];

        if ($this->root !== '') {
            self::removeTree($this->root);
            $this->root = '';
        }
    }

    //  The PATH walk

    public function testABareNameIsFoundOnThePath(): void
    {
        $dir = $this->directory('bin');
        $tool = PortableExecutable::plant($dir, 'ffmpeg', PortableExecutable::SUBSYSTEM_CONSOLE);
        putenv('PATH=' . $dir);

        self::assertSame($tool, (new ExecutableSearch())->locate('ffmpeg'));
    }

    /**
     * The order is the whole point: `PATH` is a preference list, and answering from the
     * second entry when the first has the tool would run a different binary than the shell
     * would.
     */
    public function testTheFirstDirectoryOnThePathWins(): void
    {
        $first = $this->directory('first');
        $second = $this->directory('second');
        $wanted = PortableExecutable::plant($first, 'ffmpeg', PortableExecutable::SUBSYSTEM_CONSOLE);
        PortableExecutable::plant($second, 'ffmpeg', PortableExecutable::SUBSYSTEM_CONSOLE);
        putenv('PATH=' . $first . PATH_SEPARATOR . $second);

        self::assertSame($wanted, (new ExecutableSearch())->locate('ffmpeg'));
    }

    /**
     *  The GUI build does not stop the walk.
     *
     * MediaArea ships a desktop `MediaInfo.exe` and a CLI `MediaInfo.exe` under the same
     * filename. A box with the desktop install first on `PATH` and the CLI later on it HAS
     * the tool, and stopping at the first filename match would report otherwise. While
     * handing the first one to `proc_open()` opens a window on the server, one per file,
     * and succeeds.
     */
    public function testAGuiBuildIsSkippedAndTheWalkContinuesPastIt(): void
    {
        $desktop = $this->directory('desktop');
        $cli = $this->directory('cli');
        PortableExecutable::plant($desktop, 'mediainfo', PortableExecutable::SUBSYSTEM_GUI);
        $console = PortableExecutable::plant($cli, 'mediainfo', PortableExecutable::SUBSYSTEM_CONSOLE);
        putenv('PATH=' . $desktop . PATH_SEPARATOR . $cli);

        $search = new ExecutableSearch();

        self::assertSame($console, $search->locate('mediainfo'), 'the CLI build behind it must still be found');
        self::assertSame(
            PortableExecutable::plant($desktop, 'mediainfo', PortableExecutable::SUBSYSTEM_GUI),
            $search->locateGui('mediainfo'),
            'and the desktop build is what the diagnosis message names',
        );
    }

    public function testOnlyAGuiBuildOnThePathIsNotFound(): void
    {
        $dir = $this->directory('desktop');
        PortableExecutable::plant($dir, 'mediainfo', PortableExecutable::SUBSYSTEM_GUI);
        putenv('PATH=' . $dir);

        self::assertNull((new ExecutableSearch())->locate('mediainfo'));
    }

    public function testAnEmptyProgramNameIsNotSearchedFor(): void
    {
        putenv('PATH=' . $this->directory('bin'));

        self::assertNull((new ExecutableSearch())->locate(''));
        self::assertNull((new ExecutableSearch())->locateGui(''));
    }

    public function testAnEmptyPathFindsNothing(): void
    {
        $dir = $this->directory('bin');
        PortableExecutable::plant($dir, 'ffmpeg', PortableExecutable::SUBSYSTEM_CONSOLE);
        putenv('PATH=');

        self::assertNull((new ExecutableSearch())->locate('ffmpeg'));
    }

    /** Blank entries are ordinary in a `PATH` that was edited by hand, and mean nothing. */
    public function testBlankPathEntriesAreSkippedRatherThanSearched(): void
    {
        $dir = $this->directory('bin');
        $tool = PortableExecutable::plant($dir, 'ffmpeg', PortableExecutable::SUBSYSTEM_CONSOLE);
        putenv('PATH=' . PATH_SEPARATOR . '  ' . PATH_SEPARATOR . $dir . PATH_SEPARATOR);

        self::assertSame($tool, (new ExecutableSearch())->locate('ffmpeg'));
    }

    //  A name that is already a path

    /**
     * Typing `C:\tools\ffmpeg` runs `C:\tools\ffmpeg.exe` at the shell, so reporting "no
     * file at that path" would contradict the runtime the user is comparing against.
     */
    public function testANameContainingASeparatorIsTreatedAsAPathAndStillGetsThePathextWalk(): void
    {
        $dir = $this->directory('tools');
        $tool = PortableExecutable::plant($dir, 'ffmpeg', PortableExecutable::SUBSYSTEM_CONSOLE);
        putenv('PATH=' . $this->directory('elsewhere'));

        self::assertSame($tool, (new ExecutableSearch())->locate($dir . DIRECTORY_SEPARATOR . 'ffmpeg'));
    }

    public function testAPathThatNamesNothingIsNotFound(): void
    {
        $dir = $this->directory('tools');

        self::assertNull((new ExecutableSearch())->locate($dir . DIRECTORY_SEPARATOR . 'absent'));
    }

    //  The explicit-directory search

    #[RequiresOperatingSystemFamily('Windows')]
    public function testAWellKnownDirectoryIsSearchedWithItsPlaceholderExpanded(): void
    {
        $dir = $this->directory('MKVToolNix');
        $tool = PortableExecutable::plant($dir, 'mkvmerge', PortableExecutable::SUBSYSTEM_CONSOLE);
        putenv('EXEC_SEARCH_FIXTURE=' . $this->root);

        self::assertSame(
            $tool,
            (new ExecutableSearch())->locateInDirectories('mkvmerge', ['%EXEC_SEARCH_FIXTURE%\\MKVToolNix']),
        );
    }

    /**
     * An unset variable has to skip the directory. Left literal, `%ProgramFiles%\…` is a
     * path that can never match, and the search would silently answer "not installed".
     */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testADirectoryWhosePlaceholderIsUnsetIsSkippedRatherThanSearchedLiterally(): void
    {
        $dir = $this->directory('MKVToolNix');
        $tool = PortableExecutable::plant($dir, 'mkvmerge', PortableExecutable::SUBSYSTEM_CONSOLE);
        putenv('EXEC_SEARCH_FIXTURE');

        $search = new ExecutableSearch();

        self::assertNull($search->locateInDirectories('mkvmerge', ['%EXEC_SEARCH_FIXTURE%\\MKVToolNix']));
        self::assertSame(
            $tool,
            $search->locateInDirectories('mkvmerge', ['%EXEC_SEARCH_FIXTURE%\\MKVToolNix', $dir]),
            'and the directories after it are still searched',
        );
    }

    #[RequiresOperatingSystemFamily('Windows')]
    public function testTheGuiCounterpartOfTheDirectorySearchFindsTheDesktopBuild(): void
    {
        $dir = $this->directory('MediaInfo');
        $gui = PortableExecutable::plant($dir, 'mediainfo', PortableExecutable::SUBSYSTEM_GUI);

        $search = new ExecutableSearch();

        self::assertNull($search->locateInDirectories('mediainfo', [$dir]));
        self::assertSame($gui, $search->locateGuiInDirectories('mediainfo', [$dir]));
    }

    /**
     * The well-known directories are a Windows installer convention. On POSIX the package
     * manager puts everything on `PATH`, and searching `%ProgramFiles%` there would be
     * looking for a directory that cannot exist.
     */
    #[RequiresOperatingSystemFamily('Linux')]
    public function testTheDirectorySearchIsWindowsOnly(): void
    {
        $dir = $this->directory('tools');
        PortableExecutable::plant($dir, 'mkvmerge', PortableExecutable::SUBSYSTEM_CONSOLE);

        $search = new ExecutableSearch();

        self::assertNull($search->locateInDirectories('mkvmerge', [$dir]));
        self::assertNull($search->locateGuiInDirectories('mkvmerge', [$dir]));
    }

    /** Why exec refuses a program, in the system's words, and nothing for one that runs. */
    #[RequiresOperatingSystemFamily('Linux')]
    public function testWhyNotExecutableNamesWhatExecWouldRefuse(): void
    {
        $dir = $this->directory('bin');
        file_put_contents($dir . '/runs', "#!/bin/sh\n");
        chmod($dir . '/runs', 0o755);
        file_put_contents($dir . '/plain', '');
        chmod($dir . '/plain', 0o644);
        putenv('PATH=' . $dir);
        $search = new ExecutableSearch();

        self::assertNull($search->whyNotExecutable($dir . '/runs'));
        self::assertNull($search->whyNotExecutable('runs'));
        self::assertSame('No such file or directory.', $search->whyNotExecutable($dir . '/gone'));
        self::assertSame('Is a directory.', $search->whyNotExecutable($dir));
        self::assertSame('Permission denied.', $search->whyNotExecutable($dir . '/plain'));
        self::assertSame('No program of that name is on PATH.', $search->whyNotExecutable('gone'));
    }

    //  Several searches in one pass

    /** A pass finds what searches of their own find, along the same folders in the same order. */
    public function testAPassAnswersAsSearchesOfTheirOwnDo(): void
    {
        $first = $this->directory('first');
        $second = $this->directory('second');
        $suffix = DIRECTORY_SEPARATOR === '\\' ? '.exe' : '';
        foreach ([$first . '/ffmpeg', $second . '/ffmpeg', $second . '/ffprobe'] as $program) {
            file_put_contents($program . $suffix, PortableExecutable::bytes(PortableExecutable::SUBSYSTEM_CONSOLE));
            chmod($program . $suffix, 0o755);
        }
        putenv('PATH=' . implode(PATH_SEPARATOR, [$first, $this->root . '/gone', $second]));
        putenv('PATHEXT=.COM;.EXE');
        $search = new ExecutableSearch();
        $ask = static fn(): array => array_map($search->locate(...), ['ffmpeg', 'FFPROBE', 'mkvmerge']);

        $alone = $ask();

        self::assertSame($alone, $search->inOnePass($ask));
        self::assertSame(realpath($first . '/ffmpeg' . $suffix), $alone[0]);
        self::assertNull($alone[2]);
    }

    /**
     * On Windows a pass reads what a folder holds once, because a name for each PATHEXT suffix in
     * each folder of a long PATH took half a second. The list ends with the pass, so a program
     * installed later is found.
     */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testAPassReadsAFolderOnceAndForgetsItAtItsEnd(): void
    {
        $dir = $this->directory('bin');
        putenv('PATH=' . $dir);
        putenv('PATHEXT=.EXE');
        $search = new ExecutableSearch();

        $during = $search->inOnePass(static function () use ($search, $dir): ?string {
            self::assertNull($search->locate('ffprobe'));
            file_put_contents($dir . '\\ffmpeg.exe', PortableExecutable::bytes(PortableExecutable::SUBSYSTEM_CONSOLE));

            return $search->locate('ffmpeg');
        });

        self::assertNull($during, 'the folder was read before the program came');
        self::assertSame((string) realpath($dir . '\\ffmpeg.exe'), $search->locate('ffmpeg'));
        self::assertSame((string) realpath($dir . '\\ffmpeg.exe'), $search->inOnePass(static fn(): ?string => $search->locate('ffmpeg')));
    }

    //  PATHEXT

    /**
     * `ffmpeg` on disk is `ffmpeg.exe`; probing the bare name alone reports every installed
     * tool as missing.
     */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testPathextSuppliesTheExtensionAWindowsToolActuallyHas(): void
    {
        $dir = $this->directory('bin');
        file_put_contents($dir . '\\ffmpeg.cmd', PortableExecutable::bytes(PortableExecutable::SUBSYSTEM_CONSOLE));
        putenv('PATH=' . $dir);
        putenv('PATHEXT=.COM;.CMD');

        self::assertSame(
            (string) realpath($dir . '\\ffmpeg.cmd'),
            (new ExecutableSearch())->locate('ffmpeg'),
        );
    }

    /**
     * An extension PATHEXT does not list is not a program, whatever its contents say. This
     * is the Windows shape of "the file is there but will not run"; the POSIX shape is the
     * execute bit, below.
     */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testAnExtensionOutsidePathextIsNotAcandidate(): void
    {
        $dir = $this->directory('bin');
        file_put_contents($dir . '\\ffmpeg.txt', PortableExecutable::bytes(PortableExecutable::SUBSYSTEM_CONSOLE));
        putenv('PATH=' . $dir);
        putenv('PATHEXT=.COM;.EXE;.BAT;.CMD');

        self::assertNull((new ExecutableSearch())->locate('ffmpeg'));
    }

    /**
     * A Windows box with no `PATHEXT` in its block is not a box with no executables. The
     * built-in four are the ones `cmd.exe` itself falls back to.
     */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testAnAbsentPathextFallsBackToTheBuiltInExtensions(): void
    {
        $dir = $this->directory('bin');
        file_put_contents($dir . '\\ffmpeg.BAT', PortableExecutable::bytes(PortableExecutable::SUBSYSTEM_CONSOLE));
        putenv('PATH=' . $dir);
        putenv('PATHEXT');

        self::assertSame(
            (string) realpath($dir . '\\ffmpeg.BAT'),
            (new ExecutableSearch())->locate('ffmpeg'),
        );
    }

    /** A `PATHEXT` of blanks and semicolons is edited by hand too. */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testBlankPathextEntriesAreSkipped(): void
    {
        $dir = $this->directory('bin');
        file_put_contents($dir . '\\ffmpeg.EXE', PortableExecutable::bytes(PortableExecutable::SUBSYSTEM_CONSOLE));
        putenv('PATH=' . $dir);
        putenv('PATHEXT=; ;.EXE;');

        self::assertSame(
            (string) realpath($dir . '\\ffmpeg.EXE'),
            (new ExecutableSearch())->locate('ffmpeg'),
        );
    }

    /**
     * On POSIX the name is the name. Appending a Windows extension there would look for a
     * file nothing creates.
     */
    #[RequiresOperatingSystemFamily('Linux')]
    public function testPathextIsNotAppliedOnPosix(): void
    {
        $dir = $this->directory('bin');
        file_put_contents($dir . '/ffmpeg.exe', PortableExecutable::bytes(PortableExecutable::SUBSYSTEM_CONSOLE));
        chmod($dir . '/ffmpeg.exe', 0o755);
        putenv('PATH=' . $dir);
        putenv('PATHEXT=.EXE');

        self::assertNull((new ExecutableSearch())->locate('ffmpeg'));
    }

    /**
     *  A binary extracted without `+x` passes `is_file()` and fails every later
     * invocation with a permission error. The delayed, unattributed failure this whole
     * area exists to prevent.
     */
    #[RequiresOperatingSystemFamily('Linux')]
    public function testACandidateThatExistsButCannotBeExecutedIsNotFound(): void
    {
        $dir = $this->directory('bin');
        $path = $dir . '/ffmpeg';
        file_put_contents($path, PortableExecutable::bytes(PortableExecutable::SUBSYSTEM_CONSOLE));
        chmod($path, 0o644);
        putenv('PATH=' . $dir);

        $search = new ExecutableSearch();

        self::assertNull($search->locate('ffmpeg'));
        self::assertFalse($search->isRunnable($path));
    }

    //  The predicates themselves

    public function testRunnableAndGuiAreMutuallyExclusive(): void
    {
        $dir = $this->directory('bin');
        $console = PortableExecutable::plant($dir, 'console', PortableExecutable::SUBSYSTEM_CONSOLE);
        $gui = PortableExecutable::plant($dir, 'window', PortableExecutable::SUBSYSTEM_GUI);

        $search = new ExecutableSearch();

        self::assertTrue($search->isRunnable($console));
        self::assertFalse($search->isGuiProgram($console));
        self::assertFalse($search->isRunnable($gui));
        self::assertTrue($search->isGuiProgram($gui));
    }

    public function testAMissingFileIsNeitherRunnableNorAGuiProgram(): void
    {
        $search = new ExecutableSearch();
        $absent = $this->root . DIRECTORY_SEPARATOR . 'absent';

        self::assertFalse($search->isRunnable($absent));
        self::assertFalse($search->isGuiProgram($absent));
    }

    public function testADirectoryIsNotAProgram(): void
    {
        $search = new ExecutableSearch();

        self::assertFalse($search->isRunnable($this->directory('somewhere')));
    }

    /**
     *  Null is "no opinion", never "rejected". A shell script, a `.bat` or an ELF binary
     * is not a PE image, and refusing to run a tool that works is the expensive mistake
     * here. So anything the probe cannot parse stays runnable.
     */
    public function testAFileThatIsNotAPortableExecutableIsStillRunnable(): void
    {
        $dir = $this->directory('bin');
        $path = $dir . DIRECTORY_SEPARATOR . 'script' . (DIRECTORY_SEPARATOR === '\\' ? '.cmd' : '');
        file_put_contents($path, "#!/bin/sh\necho hello\n");
        chmod($path, 0o755);

        $search = new ExecutableSearch();

        self::assertTrue($search->isRunnable($path));
        self::assertFalse($search->isGuiProgram($path));
    }

    /**
     * The same rule for a download that stopped early: it starts `MZ`, so a probe that
     * read the first two bytes and guessed would reject it.
     *
     * @param int $keep how many bytes of the header survive
     */
    #[DataProvider('truncations')]
    public function testATruncatedImageIsNoOpinionRatherThanRejected(int $keep): void
    {
        $dir = $this->directory('bin');
        $path = $dir . DIRECTORY_SEPARATOR . 'partial' . (DIRECTORY_SEPARATOR === '\\' ? '.exe' : '');
        file_put_contents($path, substr(PortableExecutable::bytes(PortableExecutable::SUBSYSTEM_GUI), 0, $keep));
        chmod($path, 0o755);

        $search = new ExecutableSearch();

        self::assertFalse($search->isGuiProgram($path), 'a header this short cannot say GUI');
        self::assertTrue($search->isRunnable($path));
    }

    /** @return iterable<string, array{0: int}> */
    public static function truncations(): iterable
    {
        yield 'two bytes — the MZ signature and nothing else' => [2];
        yield 'the DOS header alone' => [64];
        yield 'the PE signature but not the optional header' => [68];
        // The probe reads 94 bytes from `e_lfanew` (64), so 158 is the shortest file
        // that can carry a Subsystem. One byte less is the boundary.
        yield 'one byte short of the Subsystem field' => [157];
    }

    /**
     * `e_lfanew` pointing past the end of the file is what a corrupted image looks like,
     * and reading a `Subsystem` out of whatever happens to be there would be a guess.
     */
    public function testAnImageWhoseHeaderPointerLeavesTheFileIsNoOpinion(): void
    {
        $dir = $this->directory('bin');
        $path = $dir . DIRECTORY_SEPARATOR . 'corrupt' . (DIRECTORY_SEPARATOR === '\\' ? '.exe' : '');
        file_put_contents($path, 'MZ' . str_repeat("\0", 58) . pack('V', 4096) . str_repeat("\0", 128));
        chmod($path, 0o755);

        $search = new ExecutableSearch();

        self::assertFalse($search->isGuiProgram($path));
        self::assertTrue($search->isRunnable($path));
    }

    /**
     * A PE whose optional-header magic is neither PE32 nor PE32+ is not a shape this can
     * read the `Subsystem` out of. The field is at a different offset in anything else.
     */
    public function testAnUnknownOptionalHeaderMagicIsNoOpinion(): void
    {
        $dir = $this->directory('bin');
        $path = $dir . DIRECTORY_SEPARATOR . 'rom' . (DIRECTORY_SEPARATOR === '\\' ? '.exe' : '');
        $bytes = PortableExecutable::bytes(PortableExecutable::SUBSYSTEM_GUI);
        // The magic sits at offset 24 of the PE header, which starts at 64.
        $bytes = substr_replace($bytes, pack('v', 0x107), 64 + 24, 2);
        file_put_contents($path, $bytes);
        chmod($path, 0o755);

        self::assertFalse((new ExecutableSearch())->isGuiProgram($path));
    }

    //  canonical()

    /**
     * The extension comes from `PATHEXT`, which is conventionally upper-case, so an
     * ordinary `ffmpeg.exe` would be reported to the user as `ffmpeg.EXE`. Right about
     * the outcome and confusing about the file.
     */
    public function testCanonicalReportsThePathTheFilesystemSpells(): void
    {
        $dir = $this->directory('bin');
        $tool = PortableExecutable::plant($dir, 'ffmpeg', PortableExecutable::SUBSYSTEM_CONSOLE);

        self::assertSame(
            $tool,
            (new ExecutableSearch())->canonical(
                $dir . DIRECTORY_SEPARATOR . '.' . DIRECTORY_SEPARATOR . basename($tool),
            ),
        );
    }

    /** A path that resolves to nothing comes back unchanged, not as `false`. */
    public function testCanonicalLeavesAPathThatResolvesToNothingAlone(): void
    {
        $absent = $this->root . DIRECTORY_SEPARATOR . 'absent';

        self::assertSame($absent, (new ExecutableSearch())->canonical($absent));
    }


    //  Round two: one case per named surviving mutant

    /**
     *  Kills `LogicalOr` on the separator test (`searchAlongPath`).
     *
     * A forward-slash path with no backslash in it: swapping `||` for `&&` sends this
     * through the `PATH` walk instead of treating it as a path, and the tool is not on
     * `PATH`. The first version of this case used `DIRECTORY_SEPARATOR` inside a temp root
     * that already held a forward slash, so the name contained both and the mutant agreed
     * with the original.
     */
    public function testAForwardSlashPathIsAPathEvenOnWindows(): void
    {
        $dir = $this->directory('tools');
        $tool = PortableExecutable::plant($dir, 'ffmpeg', PortableExecutable::SUBSYSTEM_CONSOLE);
        putenv('PATH=' . $this->directory('elsewhere'));

        self::assertSame(
            $tool,
            (new ExecutableSearch())->locate(str_replace(chr(92), '/', $dir) . '/ffmpeg'),
        );
    }

    /**
     *  Kills `ReturnRemoval` on the empty-name guard.
     *
     * Without the guard an empty name becomes the directory itself plus each `PATHEXT`
     * suffix, so a file named exactly `.EXE`. Legal, and what an extension-only name looks
     * like on disk. Answers a search for nothing at all.
     */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testAnEmptyNameDoesNotResolveToAnExtensionOnlyFile(): void
    {
        $dir = $this->directory('bin');
        file_put_contents($dir . chr(92) . '.EXE', PortableExecutable::bytes(PortableExecutable::SUBSYSTEM_CONSOLE));
        putenv('PATH=' . $dir);
        putenv('PATHEXT=.EXE');

        self::assertNull((new ExecutableSearch())->locate(''));
    }

    /**
     *  Kills `UnwrapArrayMap` on the `PATH` split.
     *
     * A hand-edited `PATH` puts spaces around an entry, and the shell ignores them. Without
     * the trim the directory is searched under a name with the spaces still on it, which
     * matches nothing. So every tool in that entry reports missing.
     */
    public function testAPathEntryWithSurroundingSpacesIsStillSearched(): void
    {
        $dir = $this->directory('bin');
        $tool = PortableExecutable::plant($dir, 'ffmpeg', PortableExecutable::SUBSYSTEM_CONSOLE);
        putenv('PATH=  ' . $dir . '  ');

        self::assertSame($tool, (new ExecutableSearch())->locate('ffmpeg'));
    }

    /**
     *  Kills `UnwrapRtrim` in `inDirectory()`.
     *
     * A trailing separator on a `PATH` entry is ordinary, and doubling it has to not matter.
     */
    public function testAPathEntryWithATrailingSeparatorIsStillSearched(): void
    {
        $dir = $this->directory('bin');
        $tool = PortableExecutable::plant($dir, 'ffmpeg', PortableExecutable::SUBSYSTEM_CONSOLE);
        putenv('PATH=' . $dir . DIRECTORY_SEPARATOR);

        self::assertSame($tool, (new ExecutableSearch())->locate('ffmpeg'));
    }

    /**
     *  Kills `NotIdentical` and `LogicalAndAllSubExprNegation` on the `PATHEXT` read. And,
     * with them, the two mutants of the Windows short-circuit in `isExecutableFile()`.
     *
     * An extension that `PATHEXT` lists and PHP's own `is_executable()` does not know about
     * separates the three: the search has to believe `PATHEXT`, which is what the OS
     * believes, rather than the built-in fallback list or PHP's idea of executability.
     */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testAnExtensionOnlyPathextKnowsAboutIsStillFound(): void
    {
        $dir = $this->directory('bin');
        file_put_contents($dir . chr(92) . 'ffmpeg.PSX', PortableExecutable::bytes(PortableExecutable::SUBSYSTEM_CONSOLE));
        putenv('PATH=' . $dir);
        putenv('PATHEXT=.PSX');

        self::assertSame(
            (string) realpath($dir . chr(92) . 'ffmpeg.PSX'),
            (new ExecutableSearch())->locate('ffmpeg'),
        );
    }

    /**
     *  Kills `UnwrapTrim` on a `PATHEXT` entry.
     *
     * `PATHEXT` is semicolon-separated and hand-edited just as often as `PATH`.
     */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testAPathextEntryWithSurroundingSpacesIsStillUsed(): void
    {
        $dir = $this->directory('bin');
        file_put_contents($dir . chr(92) . 'ffmpeg.EXE', PortableExecutable::bytes(PortableExecutable::SUBSYSTEM_CONSOLE));
        putenv('PATH=' . $dir);
        putenv('PATHEXT= .EXE ');

        self::assertSame(
            (string) realpath($dir . chr(92) . 'ffmpeg.EXE'),
            (new ExecutableSearch())->locate('ffmpeg'),
        );
    }

    /**
     *  Kills `ArrayItemRemoval` on the built-in fallback list. One case per item, because
     * the mutator removes one at a time.
     *
     * The four are what `cmd.exe` itself falls back to. Dropping any of them makes a box
     * with no `PATHEXT` in its block report a tool that is installed as missing.
     */
    #[RequiresOperatingSystemFamily('Windows')]
    #[DataProvider('builtInExtensions')]
    public function testEveryBuiltInExtensionIsPartOfTheFallback(string $extension): void
    {
        $dir = $this->directory('bin');
        file_put_contents(
            $dir . chr(92) . 'ffmpeg' . $extension,
            PortableExecutable::bytes(PortableExecutable::SUBSYSTEM_CONSOLE),
        );
        putenv('PATH=' . $dir);
        putenv('PATHEXT');

        self::assertSame(
            (string) realpath($dir . chr(92) . 'ffmpeg' . $extension),
            (new ExecutableSearch())->locate('ffmpeg'),
        );
    }

    /** @return iterable<string, array{0: string}> */
    public static function builtInExtensions(): iterable
    {
        yield '.COM' => ['.COM'];
        yield '.EXE' => ['.EXE'];
        yield '.BAT' => ['.BAT'];
        yield '.CMD' => ['.CMD'];
    }

    /**
     *  Kills `ArrayItemRemoval` on the candidate list's first entry.
     *
     * The name itself is a candidate before any extension is tried. A Windows box can carry
     * an extensionless program. Anything unpacked from a POSIX archive. And `PATHEXT`
     * never produces that name.
     */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testAnExtensionlessFileIsStillACandidateOnWindows(): void
    {
        $dir = $this->directory('bin');
        file_put_contents($dir . chr(92) . 'ffmpeg', PortableExecutable::bytes(PortableExecutable::SUBSYSTEM_CONSOLE));
        putenv('PATH=' . $dir);
        putenv('PATHEXT=.EXE');

        self::assertSame(
            (string) realpath($dir . chr(92) . 'ffmpeg'),
            (new ExecutableSearch())->locate('ffmpeg'),
        );
    }

    /**
     *  Kills the `LogicalOr` and `ReturnRemoval` mutants of the DOS-signature guard.
     *
     * A file whose first two bytes are not `MZ` is not a PE image, and the check has to
     * stop there. This one carries a complete, valid PE structure BEHIND a wrong signature
     *. So a mutant that reads past the guard finds a GUI subsystem and refuses to run a
     * file that is perfectly runnable.
     */
    public function testASignatureThatIsNotMzStopsTheProbeBeforeThePeHeader(): void
    {
        $dir = $this->directory('bin');
        $path = $dir . DIRECTORY_SEPARATOR . 'notpe' . (DIRECTORY_SEPARATOR === chr(92) ? '.exe' : '');
        $bytes = PortableExecutable::bytes(PortableExecutable::SUBSYSTEM_GUI);
        file_put_contents($path, 'ZM' . substr($bytes, 2));
        chmod($path, 0o755);

        $search = new ExecutableSearch();

        self::assertFalse($search->isGuiProgram($path), 'not an MZ image, so there is no opinion to give');
        self::assertTrue($search->isRunnable($path));
    }

    /**
     *  The same for the PE signature itself: a DOS header that points at something which is
     * not `PE\0\0` is not a PE image either, however valid the bytes after it look.
     */
    public function testAHeaderThatIsNotPeStopsTheProbeBeforeTheOptionalHeader(): void
    {
        $dir = $this->directory('bin');
        $path = $dir . DIRECTORY_SEPARATOR . 'notpe2' . (DIRECTORY_SEPARATOR === chr(92) ? '.exe' : '');
        $bytes = PortableExecutable::bytes(PortableExecutable::SUBSYSTEM_GUI);
        file_put_contents($path, substr_replace($bytes, 'XX' . chr(0) . chr(0), 64, 4));
        chmod($path, 0o755);

        $search = new ExecutableSearch();

        self::assertFalse($search->isGuiProgram($path));
        self::assertTrue($search->isRunnable($path));
    }

    /**
     *  Kills the two integer mutants on the PE32 magic.
     *
     * `Subsystem` sits at the same offset in PE32 and PE32+, and both magics have to be
     * accepted. A 32-bit MediaInfo build is exactly the case this whole probe exists for,
     * and the fixture everywhere else in this file is PE32+.
     */
    public function testAPe32ImageIsReadAsWellAsAPe32PlusOne(): void
    {
        $dir = $this->directory('bin');
        $path = $dir . DIRECTORY_SEPARATOR . 'legacy' . (DIRECTORY_SEPARATOR === chr(92) ? '.exe' : '');
        $bytes = PortableExecutable::bytes(PortableExecutable::SUBSYSTEM_GUI);
        // The optional-header magic is at offset 24 of the PE header, which starts at 64.
        file_put_contents($path, substr_replace($bytes, pack('v', 0x10B), 64 + 24, 2));
        chmod($path, 0o755);

        self::assertTrue((new ExecutableSearch())->isGuiProgram($path));
    }

    //  helpers

    private function directory(string $name): string
    {
        $path = $this->root . DIRECTORY_SEPARATOR . $name;
        if (!is_dir($path)) {
            mkdir($path, 0777, true);
        }

        return $path;
    }

    private static function removeTree(string $path): void
    {
        foreach ((array) scandir($path) as $entry) {
            if (!is_string($entry) || $entry === '.' || $entry === '..') {
                continue;
            }
            $child = $path . DIRECTORY_SEPARATOR . $entry;
            is_dir($child) ? self::removeTree($child) : @unlink($child);
        }

        @rmdir($path);
    }
}
