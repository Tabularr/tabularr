<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\ExternalTool;
use PHPUnit\Framework\TestCase;
use Tests\Support\ManagedTools;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;

/**
 * The two accessors and the difference between them.
 *
 * The quoting split is the part worth pinning: `command()` output is concatenated into a
 * shell string, so an unquoted `C:\Program Files\ffmpeg\bin\ffmpeg.exe` would run
 * `C:\Program`; `path()` output is handed to a process as a single argument, where the
 * quotes would become part of the filename instead.
 */
final class ToolPathResolverTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testUnconfiguredToolsResolveToTheBareNameForPathLookup(): void
    {
        $resolver = ToolPaths::offPath();

        foreach (ExternalTool::cases() as $tool) {
            self::assertSame($tool->value, $resolver->command($tool));
            self::assertSame($tool->value, $resolver->path($tool));
            self::assertFalse($resolver->isConfigured($tool));
        }
    }

    /**
     * The bare name is deliberately NOT quoted.
     *
     * Quoting it would change every command this app has ever issued. Including the
     * mediainfo forms whose POSIX text production depends on. To buy nothing: a bare
     * name has no spaces to protect.
     */
    public function testTheBareNameIsLeftUnquoted(): void
    {
        self::assertSame('ffmpeg', ToolPaths::offPath()->command(ExternalTool::Ffmpeg));
    }

    public function testAConfiguredPathIsQuotedForAShellCommandAndRawForAnArgument(): void
    {
        $path = $this->plantFile('ffmpeg');
        $resolver = ToolPaths::configured(['ffmpeg' => $path]);

        // escapeshellarg() rather than a literal quote style: it emits '…' on POSIX and
        // "…" on Windows, so hard-coding either would fail purely on which OS ran this.
        self::assertSame(escapeshellarg($path), $resolver->command(ExternalTool::Ffmpeg));
        self::assertSame($path, $resolver->path(ExternalTool::Ffmpeg));
        self::assertTrue($resolver->isConfigured(ExternalTool::Ffmpeg));
    }

    public function testConfiguringOneToolLeavesTheOthersOnPath(): void
    {
        $mediainfo = $this->plantFile('mediainfo');
        $resolver = ToolPaths::configured(['mediainfo' => $mediainfo]);

        self::assertSame(escapeshellarg($mediainfo), $resolver->command(ExternalTool::MediaInfo));
        self::assertSame('ffmpeg', $resolver->command(ExternalTool::Ffmpeg));
        self::assertSame('mkvmerge', $resolver->command(ExternalTool::MkvMerge));
    }

    /**
     * A value that is only whitespace counts as unconfigured.
     *
     * This is what a user clearing the field in a text input leaves behind, and treating
     * it as a path would produce a command starting with `''`, which fails with a shell
     * error naming nothing recognizable.
     */
    public function testAWhitespaceOnlyValueFallsBackToPath(): void
    {
        $resolver = ToolPaths::configured(['ffprobe' => '   ']);

        self::assertSame('ffprobe', $resolver->command(ExternalTool::Ffprobe));
        self::assertFalse($resolver->isConfigured(ExternalTool::Ffprobe));
    }

    /**
     * Explorer's "Copy as path" pastes `"C:\Program Files\…\ffmpeg.exe"`. Quotes
     * included. Kept verbatim they become part of the filename (`path()`) or get
     * wrapped a second time by escapeshellarg (`command()`); either way the tool
     * fails at a path the user can see is right.
     */
    public function testAValuePastedWithSurroundingQuotesIsUnwrapped(): void
    {
        $ffmpeg = $this->plantFile('ffmpeg');
        $resolver = ToolPaths::configured(['ffmpeg' => '"' . $ffmpeg . '"']);

        self::assertSame($ffmpeg, $resolver->path(ExternalTool::Ffmpeg));
        self::assertSame(escapeshellarg($ffmpeg), $resolver->command(ExternalTool::Ffmpeg));
        self::assertTrue($resolver->isConfigured(ExternalTool::Ffmpeg));
    }

    /** A quote pair around nothing is an empty value, not a two-character path. */
    public function testAQuotedEmptyValueFallsBackToPath(): void
    {
        $resolver = ToolPaths::configured(['ffprobe' => '""']);

        self::assertSame('ffprobe', $resolver->command(ExternalTool::Ffprobe));
        self::assertFalse($resolver->isConfigured(ExternalTool::Ffprobe));
    }

    //  The app's own installs: found by us, invisible to the OS

    /**
     *  The regression that broke every external tool on a fresh Windows install.
     *
     * setup.exe puts MediaInfo under `<data root>/tools/mediainfo/`, which is on nobody's
     * `PATH`. The locator finds it there, so the settings page said "Found" and the
     * pre-flight let the command through. And then the command said `mediainfo`, because
     * resolution was a settings read and the setting was empty. `proc_open()` answered
     * "The system cannot find the file specified", as a raw PHP warning in the middle of
     * the page.
     *
     * A tool the app located is a tool the app must be able to name.
     */
    public function testAToolTheAppInstalledItselfIsNamedByItsAbsolutePath(): void
    {
        $managed = $this->plant('mediainfo');
        $resolver = ToolPaths::withManagedTools([], ManagedTools::at(['mediainfo' => $managed]));

        self::assertSame($managed, $resolver->path(ExternalTool::MediaInfo));
        self::assertSame(escapeshellarg($managed), $resolver->command(ExternalTool::MediaInfo));
        // Still "unconfigured". Nothing was typed into the settings field. The path came
        // from the install, and that must not read back as a user-chosen override.
        self::assertFalse($resolver->isConfigured(ExternalTool::MediaInfo));
    }

    /**
     * A tool on `PATH` keeps its bare name.
     *
     * Not an optimization: the bare name is what the OS itself resolves, wrapper shims
     * included. `/snap/bin/ffmpeg` is a symlink to `snap`, which reads its own argv[0]
     * and does something else entirely when the link is resolved first. It also keeps
     * every command on the Linux deployment byte-identical to the ones that shipped.
     */
    public function testAToolOnPathKeepsItsBareName(): void
    {
        $this->plant('ffmpeg');
        $resolver = ToolPaths::configured([]);

        self::assertSame('ffmpeg', $resolver->path(ExternalTool::Ffmpeg));
        self::assertSame('ffmpeg', $resolver->command(ExternalTool::Ffmpeg));
    }

    /** A managed copy beats one on `PATH` here too. Same precedence as the locator's. */
    public function testAManagedCopyIsPreferredOverOneOnPath(): void
    {
        $onPath = $this->plant('mkvmerge');
        $managed = $this->plant('mkvmerge', 'managed');
        self::assertNotSame($onPath, $managed);

        $resolver = ToolPaths::withManagedTools([], ManagedTools::at(['mkvmerge' => $managed]));

        self::assertSame($managed, $resolver->path(ExternalTool::MkvMerge));
    }

    /**
     * A configured path resolves to the file it names. `C:\tools\ffmpeg` is
     * `ffmpeg.exe`. So the command names what will actually run.
     */
    public function testAConfiguredPathResolvesToTheFileItNames(): void
    {
        $planted = $this->plant('somewhere-else');
        $typed = DIRECTORY_SEPARATOR === '\\' ? substr($planted, 0, -4) : $planted;

        $resolver = ToolPaths::configured(['ffprobe' => $typed]);

        self::assertSame($planted, $resolver->path(ExternalTool::Ffprobe));
    }

    /**
     * A path that will not run is never handed back, because a caller with no pre-flight would
     * start whatever a later request put there. The pre-flight's message quotes the setting.
     */
    public function testAConfiguredPathThatNamesNothingIsNotHandedBack(): void
    {
        $missing = $this->binDir . DIRECTORY_SEPARATOR . 'not-here';
        $resolver = ToolPaths::configured(['ffprobe' => $missing]);

        self::assertNotSame($missing, $resolver->path(ExternalTool::Ffprobe));
    }

    /**
     * A configured path that names nothing never resolves to the tool on `PATH`, because the person
     * chose a file and no other, so a scan must start no tool rather than whichever one the
     * operating system finds. The program it resolves to cannot exist, then or later.
     */
    public function testAConfiguredPathThatNamesNothingNeverFallsBackToTheToolOnPath(): void
    {
        $this->plant('ffprobe');
        $this->plant('mediainfo');
        $missing = $this->binDir . DIRECTORY_SEPARATOR . 'not-here';
        $resolver = ToolPaths::configured(['ffprobe' => $missing, 'mediainfo' => $missing]);

        foreach ([ExternalTool::Ffprobe, ExternalTool::MediaInfo] as $tool) {
            $program = $resolver->path($tool);
            self::assertNotSame($tool->value, $program);
            self::assertNotSame($tool->value, $resolver->command($tool));
            self::assertSame($program, $resolver->commandLine($tool)->argv()[0]);
            self::assertFalse(file_exists($program), $program);
            self::assertTrue(is_file(dirname($program)), 'the parent of the program is a file, so nothing can be made at the path');
        }
        // A tool with nothing configured still keeps its bare name.
        self::assertSame('ffmpeg', $resolver->path(ExternalTool::Ffmpeg));
    }

    /** A program in a folder of its own, in its canonical spelling. */
    private function plantFile(string $name): string
    {
        $folder = $this->binDir . DIRECTORY_SEPARATOR . 'custom location';
        if (!is_dir($folder)) {
            mkdir($folder);
        }
        $path = $folder . DIRECTORY_SEPARATOR . $name . (DIRECTORY_SEPARATOR === '\\' ? '.exe' : '');
        // A program holds something, because Tabularr does not run a copy it installed that is empty.
        file_put_contents($path, "stand-in\n");
        chmod($path, 0o755);

        return (string) realpath($path);
    }

    //  Fixture plumbing

    private string $binDir = '';
    private ?string $originalPath = null;

    protected function setUp(): void
    {
        $this->binDir = $this->createTemporaryDirectory('tool-path-resolver') . '/tool-path-resolver';
        mkdir($this->binDir . DIRECTORY_SEPARATOR . 'managed', 0o777, true);

        $current = getenv('PATH');
        $this->originalPath = is_string($current) ? $current : '';
        // REPLACED, not prepended: the development host has real media tools installed, and a test
        // about "what is on PATH" must be about the fixture rather than about the box.
        putenv('PATH=' . $this->binDir);
    }

    protected function tearDown(): void
    {
        putenv('PATH=' . ($this->originalPath ?? ''));
        foreach (glob($this->binDir . '/*') ?: [] as $entry) {
            if (is_dir($entry)) {
                continue;
            }

        }
    }

    /** A runnable file named as the platform requires, on PATH or in the managed dir. */
    private function plant(string $name, string $subdirectory = ''): string
    {
        $dir = $subdirectory === '' ? $this->binDir : $this->binDir . DIRECTORY_SEPARATOR . $subdirectory;
        $path = $dir . DIRECTORY_SEPARATOR . $name . (DIRECTORY_SEPARATOR === '\\' ? '.exe' : '');
        // A program holds something, because Tabularr does not run a copy it installed that is empty.
        file_put_contents($path, "stand-in\n");
        chmod($path, 0o755);

        return (string) realpath($path);
    }
}
