<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\ExternalTool;
use App\Core\Process\ToolLocator;
use App\Core\Process\ToolSource;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Tests\Support\ManagedTools;
use Tests\Support\PortableExecutable;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;

/**
 * The "would this actually run?" probe behind the External tools settings fields.
 *
 * Every case here plants a real file on a real PATH, because the failure this class
 * exists to prevent is a *reported* answer that disagrees with what the OS will do.
 */
final class ToolLocatorTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $binDir = '';
    private ?string $originalPath = null;

    protected function setUp(): void
    {
        $this->binDir = $this->createTemporaryDirectory('tool-locator');

        $current = getenv('PATH');
        $this->originalPath = is_string($current) ? $current : '';
        // PATH is REPLACED, not prepended. Prepending leaves the machine's real PATH in
        // play, and the development host genuinely has ffprobe on it. So "reports nothing when the
        // tool is absent" passed or failed depending on what was installed, which is a
        // claim about the box rather than about the locator.
        putenv('PATH=' . $this->binDir);
    }

    protected function tearDown(): void
    {
        putenv('PATH=' . ($this->originalPath ?? ''));
        // Recursive: the managed/well-known cases plant into a subdirectory, and a plain
        // unlink sweep would leave it behind. After which rmdir() fails silently and the
        // temp directory accumulates one tree per run.
        foreach (glob($this->binDir . '/*') ?: [] as $entry) {
            if (is_dir($entry)) {
                continue;
            }

        }
    }

    /** Creates a file that would be found as $name, honoring the platform's extension rule. */
    private function plant(string $name): string
    {
        $path = $this->binDir . DIRECTORY_SEPARATOR . $name
            . (DIRECTORY_SEPARATOR === '\\' ? '.exe' : '');
        file_put_contents($path, '');
        // A real tool is executable; on POSIX the locator checks the bit.
        chmod($path, 0o755);

        // The locator reports what the filesystem says, so the expectation must too:
        // sys_get_temp_dir() can hand back a path whose separators and casing differ
        // from the canonical one, and comparing against the unresolved string would
        // fail on that difference alone.
        return (string) realpath($path);
    }

    public function testFindsAnUnconfiguredToolOnPath(): void
    {
        $planted = $this->plant('ffmpeg');

        $located = (new ToolLocator(ToolPaths::settings([]), ManagedTools::none(), []))->locate(ExternalTool::Ffmpeg);

        self::assertSame($planted, $located?->path);
        // The source is half the answer: it is what tells a command builder that the OS
        // will find this one on its own, so the bare name is still legal.
        self::assertSame(ToolSource::Path, $located->source);
    }

    /**
     * On Windows the file on disk is `ffmpeg.exe`, so probing the bare name alone would
     * report every correctly installed tool as missing.
     */
    public function testAppliesThePlatformExecutableExtensionWhenSearchingPath(): void
    {
        $planted = $this->plant('mkvmerge');

        $located = (new ToolLocator(ToolPaths::settings([]), ManagedTools::none(), []))->locate(ExternalTool::MkvMerge);

        // Not merely "found something": the reported name must be the file's own, not
        // the upper-case one PATHEXT would have produced.
        self::assertSame($planted, $located?->path);
        self::assertSame(basename($planted), basename($located->path));
    }

    public function testReportsNothingWhenTheToolIsNotOnPath(): void
    {
        self::assertNull((new ToolLocator(ToolPaths::settings([]), ManagedTools::none(), []))->locate(ExternalTool::Ffprobe));
    }

    public function testUsesAConfiguredPathVerbatim(): void
    {
        $planted = $this->plant('somewhere-else');
        $locator = new ToolLocator(ToolPaths::settings(['ffmpeg' => $planted]), ManagedTools::none(), []);

        self::assertSame($planted, $locator->locate(ExternalTool::Ffmpeg)?->path);
        self::assertSame(ToolSource::Configured, $locator->locate(ExternalTool::Ffmpeg)->source);
    }

    /**
     * A configured path that does not exist reports missing. It must NOT quietly fall
     * back to PATH.
     *
     * Falling back would be the worst of both: the settings page would say "found", and
     * the app would run a different binary than the one the user named.
     */
    public function testAConfiguredPathThatIsMissingDoesNotFallBackToPath(): void
    {
        $this->plant('ffmpeg');
        $locator = new ToolLocator(ToolPaths::settings(['ffmpeg' => $this->binDir . '/not-here']), ManagedTools::none(), []);

        self::assertNull($locator->locate(ExternalTool::Ffmpeg));
    }

    public function testACandidateIsProbedBeforeItIsSaved(): void
    {
        $planted = $this->plant('ffmpeg');
        $locator = new ToolLocator(ToolPaths::settings([]), ManagedTools::none(), []);

        self::assertSame($planted, $locator->locateCandidate(ExternalTool::Ffmpeg, $planted));
        self::assertNull($locator->locateCandidate(ExternalTool::Ffmpeg, $this->binDir . '/typo'));
    }

    /** An empty candidate means "off PATH", so it probes the bare name rather than failing. */
    public function testAnEmptyCandidateProbesThePathLookupItStandsFor(): void
    {
        $planted = $this->plant('mediainfo');

        self::assertSame($planted, (new ToolLocator(ToolPaths::settings([]), ManagedTools::none(), []))
            ->locateCandidate(ExternalTool::MediaInfo, '   '));
    }

    /**
     * Explorer's "Copy as path" pastes the path WITH quotes. That is what users
     * actually put in the field, so both the probe and the saved value must read it
     * as the path it names.
     */
    public function testAQuotedPastedPathResolvesInBothTheProbeAndTheSavedValue(): void
    {
        $planted = $this->plant('ffmpeg');

        $candidate = (new ToolLocator(ToolPaths::settings([]), ManagedTools::none(), []))
            ->locateCandidate(ExternalTool::Ffmpeg, '"' . $planted . '"');
        self::assertSame($planted, $candidate, 'the as-you-type probe must unwrap the quotes');

        $locator = new ToolLocator(ToolPaths::settings(['ffmpeg' => '"' . $planted . '"']), ManagedTools::none(), []);
        self::assertSame($planted, $locator->locate(ExternalTool::Ffmpeg)?->path, 'the saved value must unwrap them too');
    }

    /**
     * Windows resolves an extensionless explicit path (`C:\tools\ffmpeg` runs
     * `ffmpeg.exe`), so the probe must agree instead of reporting a working value
     * as missing.
     */
    public function testAnExplicitWindowsPathWithoutExtensionIsResolvedViaPathext(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            self::markTestSkipped('PATHEXT resolution is a Windows behavior');
        }

        $planted = $this->plant('ffmpeg'); // on disk as ffmpeg.exe

        $located = (new ToolLocator(ToolPaths::settings([]), ManagedTools::none(), []))
            ->locateCandidate(ExternalTool::Ffmpeg, $this->binDir . DIRECTORY_SEPARATOR . 'ffmpeg');

        self::assertSame($planted, $located);
    }

    /**
     * On POSIX a file without the execute bit will fail every invocation, so "Found"
     * would be a lie. The exact delayed failure the locator exists to prevent.
     */
    public function testANonExecutableFileIsNotReportedAsFoundOnPosix(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('the execute bit is a POSIX concept');
        }

        $path = $this->binDir . DIRECTORY_SEPARATOR . 'not-executable';
        file_put_contents($path, '');
        chmod($path, 0o644);

        self::assertNull((new ToolLocator(ToolPaths::settings([]), ManagedTools::none(), []))
            ->locateCandidate(ExternalTool::Ffmpeg, $path));
    }

    //  Discovery when nothing is configured: managed → PATH → well-known

    /** A copy the app installed itself is found with no configuration at all. */
    public function testFindsATooltheAppInstalledItself(): void
    {
        $managed = $this->plantIn($this->managedDir(), 'ffmpeg');

        $located = (new ToolLocator(
            ToolPaths::settings([]),
            ManagedTools::at(['ffmpeg' => $managed]),
            [],
        ))->locate(ExternalTool::Ffmpeg);

        self::assertSame($managed, $located?->path);
        // Reported as managed, not as a PATH hit: the app's own tools directory is on
        // nobody's PATH, and a caller that cannot tell the two apart builds a command
        // naming a bare `ffmpeg` that the OS then fails to find.
        self::assertSame(ToolSource::Managed, $located->source);
    }

    /**
     * The managed copy wins over one on `PATH`.
     *
     * The precedence that matters most in practice: on a box that already has an old or
     * broken build first on `PATH`, pressing Install must visibly change what runs.
     * Losing this ordering makes the button look like it does nothing.
     */
    public function testAManagedCopyBeatsOneOnPath(): void
    {
        $onPath = $this->plant('ffmpeg');
        $managed = $this->plantIn($this->managedDir(), 'ffmpeg');
        self::assertNotSame($onPath, $managed);

        $located = (new ToolLocator(
            ToolPaths::settings([]),
            ManagedTools::at(['ffmpeg' => $managed]),
            [],
        ))->locate(ExternalTool::Ffmpeg);

        self::assertSame($managed, $located?->path);
    }

    /**
     * The app's own copy that an antivirus emptied rather than removed cannot run, so it falls
     * through to the copy on `PATH` as a missing one does, and Install External Tools puts it back.
     */
    public function testAnEmptiedManagedCopyFallsThroughToPath(): void
    {
        $onPath = $this->plant('ffmpeg');
        $managed = $this->plantIn($this->managedDir(), 'ffmpeg');
        file_put_contents($managed, '');

        $located = (new ToolLocator(
            ToolPaths::settings([]),
            ManagedTools::at(['ffmpeg' => $managed]),
            [],
        ))->locate(ExternalTool::Ffmpeg);

        self::assertSame($onPath, $located?->path);
    }

    /** A managed path that has not actually been installed yet is ignored, not returned. */
    public function testAManagedPathThatDoesNotExistFallsThroughToPath(): void
    {
        $onPath = $this->plant('ffmpeg');

        $located = (new ToolLocator(
            ToolPaths::settings([]),
            ManagedTools::at(['ffmpeg' => $this->managedDir() . '/never-installed.exe']),
            [],
        ))->locate(ExternalTool::Ffmpeg);

        self::assertSame($onPath, $located?->path);
    }

    /**
     * A well-known install directory is searched when `PATH` has nothing.
     *
     * This is the MKVToolNix case: its installer never touches `PATH`, so before this the
     * app reported the tool missing while it sat in the most predictable directory on the
     * system. The directories are a Windows installer convention, and Linux and macOS search
     * none of them.
     */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testFindsAToolInAWellKnownDirectoryThatIsNotOnPath(): void
    {
        $wellKnown = $this->managedDir();
        $planted = $this->plantIn($wellKnown, 'mkvmerge');

        $located = (new ToolLocator(
            ToolPaths::settings([]),
            ManagedTools::none(),
            [$wellKnown],
        ))->locate(ExternalTool::MkvMerge);

        self::assertSame($planted, $located?->path);
        self::assertSame(ToolSource::WellKnown, $located->source);
    }

    /** `PATH` still wins over a well-known directory. A deliberate PATH entry is a choice. */
    public function testPathBeatsAWellKnownDirectory(): void
    {
        $onPath = $this->plant('mkvmerge');
        $wellKnown = $this->managedDir();
        $this->plantIn($wellKnown, 'mkvmerge');

        $located = (new ToolLocator(
            ToolPaths::settings([]),
            ManagedTools::none(),
            [$wellKnown],
        ))->locate(ExternalTool::MkvMerge);

        self::assertSame($onPath, $located?->path);
    }

    /**
     * A configured path is still absolute: none of the new fallbacks apply to it.
     *
     * The rule this class has always enforced. A named binary is used or nothing is.
     * must survive the extra search paths, or "found" starts meaning "found something".
     */
    public function testAConfiguredPathNeverFallsBackToManagedOrWellKnown(): void
    {
        $managed = $this->plantIn($this->managedDir(), 'ffmpeg');

        $locator = new ToolLocator(
            ToolPaths::settings(['ffmpeg' => $this->binDir . '/not-here']),
            ManagedTools::at(['ffmpeg' => $managed]),
            [$this->managedDir()],
        );

        self::assertNull($locator->locate(ExternalTool::Ffmpeg));
    }

    //  The GUI build wearing the CLI tool's filename

    /**
     * The bug this whole rule exists for, in the shape it shipped in.
     *
     * MediaArea's desktop installer writes `%ProgramFiles%\MediaInfo\MediaInfo.exe`. The
     * same filename the CLI zip carries. And that directory is on the well-known list.
     * Filename, extension and PATHEXT all said "found it", so a Windows install with the
     * ordinary desktop MediaInfo probed as healthy and then opened a MediaInfo *window*
     * per media file instead of returning JSON.
     */
    public function testAGuiBuildIsNotOfferedAsTheCommandLineTool(): void
    {
        PortableExecutable::plant($this->binDir, 'mediainfo', PortableExecutable::SUBSYSTEM_GUI);

        self::assertNull((new ToolLocator(ToolPaths::settings([]), ManagedTools::none(), []))
            ->locate(ExternalTool::MediaInfo));
    }

    /** The same file in a well-known directory. Where the desktop installer actually puts it. */
    public function testAGuiBuildInAWellKnownDirectoryIsNotOfferedEither(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            self::markTestSkipped('the well-known directories are a Windows installer convention');
        }

        $wellKnown = $this->managedDir();
        PortableExecutable::plant($wellKnown, 'mediainfo', PortableExecutable::SUBSYSTEM_GUI);

        self::assertNull((new ToolLocator(ToolPaths::settings([]), ManagedTools::none(), [$wellKnown]))
            ->locate(ExternalTool::MediaInfo));
    }

    /** A console build is still found. The rule rejects a subsystem, not a header. */
    public function testAConsoleBuildIsFoundNormally(): void
    {
        $planted = PortableExecutable::plant($this->binDir, 'mediainfo', PortableExecutable::SUBSYSTEM_CONSOLE);

        self::assertSame($planted, (new ToolLocator(ToolPaths::settings([]), ManagedTools::none(), []))
            ->locate(ExternalTool::MediaInfo)?->path);
    }

    /**
     * The search must walk *past* a GUI build rather than stop at it.
     *
     * A machine with the desktop app first on `PATH` and the CLI later on it has the tool,
     * and giving up at the first filename match would report otherwise. Trading one wrong
     * answer for another.
     */
    public function testTheSearchContinuesPastAGuiBuildToTheRealOne(): void
    {
        $guiDir = $this->binDir . DIRECTORY_SEPARATOR . 'gui';
        mkdir($guiDir, 0o777, true);
        PortableExecutable::plant($guiDir, 'mediainfo', PortableExecutable::SUBSYSTEM_GUI);
        $cli = PortableExecutable::plant($this->binDir, 'mediainfo', PortableExecutable::SUBSYSTEM_CONSOLE);
        putenv('PATH=' . $guiDir . PATH_SEPARATOR . $this->binDir);

        self::assertSame($cli, (new ToolLocator(ToolPaths::settings([]), ManagedTools::none(), []))
            ->locate(ExternalTool::MediaInfo)?->path);
    }

    /**
     * A configured path is refused too. And refusing it silently is the whole problem.
     *
     * With the rejection in place, the honest verdict for a perfectly ordinary desktop
     * install is "MediaInfo is not installed", written to somebody who can see MediaInfo
     * in their Start menu. `locateGuiCandidate()` is what lets the message name the file
     * it refused, so it must answer for the configured value and the blank one alike.
     */
    public function testTheRefusedGuiBuildIsNamedForTheMessage(): void
    {
        $gui = PortableExecutable::plant($this->binDir, 'mediainfo', PortableExecutable::SUBSYSTEM_GUI);
        $locator = new ToolLocator(ToolPaths::settings(['mediainfo' => $gui]), ManagedTools::none(), []);

        self::assertNull($locator->locate(ExternalTool::MediaInfo), 'the configured GUI build must not run');
        self::assertSame($gui, $locator->locateGuiCandidate(ExternalTool::MediaInfo, $gui));
        // The blank candidate stands for the PATH search, which finds the same file.
        self::assertSame($gui, $locator->locateGuiCandidate(ExternalTool::MediaInfo, ''));
    }

    /** Nothing to diagnose when the tool is simply absent. The message must not invent one. */
    public function testNoGuiBuildIsReportedWhenThereIsNoFileAtAll(): void
    {
        $locator = new ToolLocator(ToolPaths::settings([]), ManagedTools::none(), []);

        self::assertNull($locator->locateGuiCandidate(ExternalTool::MediaInfo, ''));
        self::assertNull($locator->locateGuiCandidate(ExternalTool::MediaInfo, $this->binDir . '/nothing'));
    }

    /**
     * A console build must never be reported as the GUI one, or the message would tell a
     * user with a working install to go and replace it.
     */
    public function testAConsoleBuildIsNeverReportedAsTheGuiOne(): void
    {
        $cli = PortableExecutable::plant($this->binDir, 'mediainfo', PortableExecutable::SUBSYSTEM_CONSOLE);

        self::assertNull((new ToolLocator(ToolPaths::settings([]), ManagedTools::none(), []))
            ->locateGuiCandidate(ExternalTool::MediaInfo, $cli));
    }

    /**
     * The empty files every other case in this class plants are not PE images at all, and
     * neither is a `.bat` shim. An unparseable header is "no opinion", never "rejected".
     * guessing the other way would refuse tools that work.
     */
    public function testAFileThatIsNotAPeImageIsStillRunnable(): void
    {
        $planted = $this->plant('ffmpeg');

        self::assertSame($planted, (new ToolLocator(ToolPaths::settings([]), ManagedTools::none(), []))
            ->locate(ExternalTool::Ffmpeg)?->path);
    }

    /** An unset `%VAR%` skips its directory rather than probing a literal placeholder. */
    public function testAnUnsetEnvironmentPlaceholderSkipsTheDirectory(): void
    {
        $located = (new ToolLocator(
            ToolPaths::settings([]),
            ManagedTools::none(),
            ['%TABULARR_NO_SUCH_VAR%\\bin'],
        ))->locate(ExternalTool::Ffmpeg);

        self::assertNull($located);
    }

    /** A second directory, standing in for a managed or well-known location. */
    private function managedDir(): string
    {
        $dir = $this->binDir . DIRECTORY_SEPARATOR . 'managed';
        if (!is_dir($dir)) {
            mkdir($dir, 0o777, true);
        }

        return $dir;
    }

    private function plantIn(string $directory, string $name): string
    {
        $path = $directory . DIRECTORY_SEPARATOR . $name
            . (DIRECTORY_SEPARATOR === '\\' ? '.exe' : '');
        // A program holds something, because the app's own copy is not one when it is empty.
        file_put_contents($path, 'program');
        chmod($path, 0o755);

        return (string) realpath($path);
    }
}
