<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\DesktopOpenAction;
use App\Core\Process\DesktopOpener;
use PHPUnit\Framework\TestCase;
use Tests\Support\Process\RecordingDesktopSpawner;

/**
 * What this app would ask the desktop to do. Read, never run.
 *
 *  NOTHING HERE SPAWNS ANYTHING, AND THAT IS THE POINT. Every verb this class has opens
 * something on somebody's screen: a video player, an "Open with" dialog, a file manager
 * window. Running one to see what happens is not a test, it is an interruption of whoever is
 * sitting at the machine. So `commandsFor()` is public and the argv it decides on is what
 * gets asserted.
 *
 * The argv is also where the mistakes actually live, and every one of them is silent:
 *
 *  - Reveal goes through the shell rather than naming `explorer.exe`, so the machine's own
 *    file manager answers it. `explorer.exe /select,<path>` is one argv element with a
 *    space in it, PHP quotes the whole element, and Explorer reads that as neither a switch
 *    nor a path and opens the user's Documents folder, reporting nothing.
 *  - The app stores paths with `/`. `ShellExecuteW` tolerates that and `explorer.exe` does
 *    not. Measured against a real library in 2026-08, where "Show in File
 *    Manager" opened Documents every single time.
 *  - `rundll32 url.dll,FileProtocolHandler` is the form usually reached for and it treats
 *    its argument as a URL, so `Movie 100%.mkv`. A real filename in this library. Arrives
 *    percent-decoded and names a file that does not exist.
 */
final class DesktopOpenerTest extends TestCase
{
    private const string WINDOWS_PATH = 'F:/Media/Films/Movie 100%.mkv';

    /** @return list<string> The argv of the FIRST command a verb would try. */
    private function firstArgv(DesktopOpener $opener, DesktopOpenAction $action, string $path): array
    {
        $commands = $opener->commandsFor($action, $path);
        self::assertNotSame([], $commands, 'A verb with no command at all does nothing, silently.');

        return $commands[0]->argv();
    }

    /** The base64 the reveal command would hand PowerShell's -EncodedCommand. */
    private function encodedRevealScript(DesktopOpener $opener, string $path): string
    {
        $argv = $this->firstArgv($opener, DesktopOpenAction::Reveal, $path);
        $flag = array_search('-EncodedCommand', $argv, true);
        self::assertIsInt($flag, 'The reveal command no longer passes a script to PowerShell.');

        return $argv[$flag + 1];
    }

    /** That base64 back as the PowerShell a person would read. */
    private function decodeRevealScript(string $encoded): string
    {
        return (string) iconv('UTF-16LE', 'UTF-8', (string) base64_decode($encoded, true));
    }

    public function testWindowsPlaysAFileWithTheProgramTheUserAlreadyOpensItWith(): void
    {
        $opener = new DesktopOpener(new RecordingDesktopSpawner(), onWindows: true);

        self::assertSame(
            ['explorer.exe', 'F:\\Media\\Films\\Movie 100%.mkv'],
            $this->firstArgv($opener, DesktopOpenAction::Open, self::WINDOWS_PATH),
            'Explorer takes the path literally; the rundll32/URL form would percent-decode it.',
        );
    }

    public function testWindowsShowsTheRealOpenWithChooser(): void
    {
        $opener = new DesktopOpener(new RecordingDesktopSpawner(), onWindows: true);

        self::assertSame(
            ['rundll32.exe', 'shell32.dll,OpenAs_RunDLL', 'F:\\Media\\Films\\Movie 100%.mkv'],
            $this->firstArgv($opener, DesktopOpenAction::OpenWith, self::WINDOWS_PATH),
        );
    }

    /**
     * Reveal asks the shell, not Explorer, so the machine's own file manager answers.
     *
     * `explorer.exe /select,` names a program, so a machine whose file manager is Directory
     * Opus got Windows Explorer. It also cannot survive argv quoting: `/select,<path>` is
     * one element with a space in it, PHP quotes the whole element, and Explorer, which
     * parses its own command line, reads that as neither a switch nor a path and opens the
     * user's Documents folder. Both measured on a Windows 10 host in 2026-09.
     */
    public function testWindowsRevealsThroughTheShellRatherThanByNamingExplorer(): void
    {
        $opener = new DesktopOpener(new RecordingDesktopSpawner(), onWindows: true);

        $argv = $this->firstArgv($opener, DesktopOpenAction::Reveal, self::WINDOWS_PATH);

        self::assertSame('powershell.exe', $argv[0]);
        self::assertContains('-NoProfile', $argv);
        // The shell APIs are apartment-threaded and PowerShell's -Command default is MTA.
        self::assertContains('-STA', $argv);
        self::assertNotContains('/select,F:\Media\Films\Movie 100%.mkv', $argv);
    }

    /**
     * The script is the thing that runs, so the assertion reads it rather than the flag.
     *
     * Every one of these is silent when wrong. A base64 of UTF-8 decodes to mojibake that
     * PowerShell refuses; a byte-order mark becomes a leading character it cannot parse;
     * the wrong API opens the folder without selecting anything; and an unescaped `'` in a
     * filename ends the string early and turns the rest of the path into PowerShell.
     */
    public function testWindowsRevealCarriesTheShellApiCallAsDecodableUtf16(): void
    {
        $opener = new DesktopOpener(new RecordingDesktopSpawner(), onWindows: true);

        $encoded = $this->encodedRevealScript($opener, self::WINDOWS_PATH);

        self::assertSame(
            1,
            preg_match('#\A[A-Za-z0-9+/]+={0,2}\z#', $encoded),
            'A token no quoting layer can damage.',
        );

        $script = $this->decodeRevealScript($encoded);

        self::assertStringStartsWith('$ErrorActionPreference', $script, 'A byte-order mark is a parse error.');
        self::assertStringContainsString('SHOpenFolderAndSelectItems', $script);
        self::assertStringContainsString("Show('F:\Media\Films\Movie 100%.mkv')", $script);
    }

    /** A single quote is legal in a Windows filename and ends a PowerShell string early. */
    public function testWindowsRevealEscapesAQuoteInTheFilename(): void
    {
        $opener = new DesktopOpener(new RecordingDesktopSpawner(), onWindows: true);

        $script = $this->decodeRevealScript(
            $this->encodedRevealScript($opener, "F:/Media/Films/Marge's Day.mkv"),
        );

        self::assertStringContainsString("Show('F:\Media\Films\Marge''s Day.mkv')", $script);
    }

    /** Without PowerShell nothing can reach the API, so the containing folder is the honest offer. */
    public function testWindowsRevealFallsBackToTheContainingFolder(): void
    {
        $opener = new DesktopOpener(new RecordingDesktopSpawner(), onWindows: true);

        $commands = $opener->commandsFor(DesktopOpenAction::Reveal, self::WINDOWS_PATH);

        self::assertCount(2, $commands);
        self::assertSame(['explorer.exe', 'F:\Media\Films'], $commands[1]->argv());

        $atTheRoot = $opener->commandsFor(DesktopOpenAction::Reveal, 'F:/Movie.mkv');
        self::assertSame(['explorer.exe', 'F:\\'], $atTheRoot[1]->argv(), 'a drive root keeps its backslash');
    }

    /**
     *  The separator belongs to whoever knows the OS.
     *
     * `PathNormalizer::forDisplay()` deliberately leaves `//host/share/…` alone, because it
     * is also a legal POSIX path and the path alone cannot say which it is. This class runs
     * on the machine that will open the file, so on Windows every `/` is a separator. The
     * same reasoning `native_separators()` states in desktop/src/commands.rs, and one production
     * library is spelled entirely `//RaiDrive-Administrator/media/…`.
     */
    public function testWindowsRewritesEverySlashIncludingTheOnesInAForwardSlashUncPath(): void
    {
        $opener = new DesktopOpener(new RecordingDesktopSpawner(), onWindows: true);

        self::assertSame(
            ['explorer.exe', '\\\\RaiDrive-Administrator\\media\\Videos\\film.mkv'],
            $this->firstArgv($opener, DesktopOpenAction::Open, '//RaiDrive-Administrator/media/Videos/film.mkv'),
        );

        // Idempotent: a path already spelled the native way is untouched.
        self::assertSame(
            ['explorer.exe', '\\\\nas\\media\\film.mkv'],
            $this->firstArgv($opener, DesktopOpenAction::Open, '\\\\nas\\media\\film.mkv'),
        );
    }

    /**
     *  AND THE REWRITE MUST NEVER RUN OFF WINDOWS, where `\` is a legal filename character
     * and this would name a file that does not exist rather than fix one that does.
     */
    public function testPosixLeavesBackslashesAloneBecauseTheyAreFilenameCharacters(): void
    {
        $opener = new DesktopOpener(new RecordingDesktopSpawner(), onWindows: false);

        self::assertSame(
            ['xdg-open', '/media/Films/AC\\DC - Live.mkv'],
            $this->firstArgv($opener, DesktopOpenAction::Open, '/media/Films/AC\\DC - Live.mkv'),
        );
    }

    /**
     *  Linux has no single "open with" chooser, so the answer is a list: `mimeopen -a` when
     * it is installed, and the default handler when it is not. Degrading to "opened it" is
     * closer to what the user asked for than refusing.
     */
    public function testPosixOffersTheChooserAndThenFallsBackToOpeningTheFile(): void
    {
        $opener = new DesktopOpener(new RecordingDesktopSpawner(), onWindows: false);

        $commands = $opener->commandsFor(DesktopOpenAction::OpenWith, '/media/Films/film.mkv');

        self::assertSame(
            [
                ['mimeopen', '-a', '/media/Films/film.mkv'],
                ['xdg-open', '/media/Films/film.mkv'],
            ],
            array_map(static fn($command): array => $command->argv(), $commands),
        );
    }

    /**
     * The freedesktop file-manager interface selects the item; the fallback opens the folder
     * that holds it, which is most of what "show me this file" means.
     */
    public function testPosixRevealsThroughTheFileManagerInterfaceAndThenTheContainingFolder(): void
    {
        $opener = new DesktopOpener(new RecordingDesktopSpawner(), onWindows: false);

        $commands = $opener->commandsFor(DesktopOpenAction::Reveal, '/media/Films/film.mkv');
        $argvs = array_map(static fn($command): array => $command->argv(), $commands);

        self::assertSame('dbus-send', $argvs[0][0]);
        self::assertContains('org.freedesktop.FileManager1.ShowItems', $argvs[0]);
        self::assertContains('array:string:file:///media/Films/film.mkv', $argvs[0]);

        self::assertSame(['xdg-open', '/media/Films'], $argvs[1]);
    }

    /**
     * The interface is specified in URIs, and a file manager that takes it at its word
     * matches nothing against a raw path. It answers success and selects nothing, so the
     * caller never falls back and the window opens with the wrong item highlighted. One
     * space in a filename is enough, and this library is full of them.
     */
    public function testPosixPercentEncodesTheUriItHandsTheFileManager(): void
    {
        $opener = new DesktopOpener(new RecordingDesktopSpawner(), onWindows: false);

        $argv = $opener->commandsFor(DesktopOpenAction::Reveal, '/media/Films/Movie 100% (2020).mkv')[0]->argv();

        self::assertContains(
            'array:string:file:///media/Films/Movie%20100%25%20%282020%29.mkv',
            $argv,
        );
        // The separators stay separators; only the segments are encoded.
        self::assertNotContains('array:string:file:%2Fmedia%2FFilms', $argv);
    }

    /**
     *  A relative path is refused rather than resolved. Every path the page holds came out
     * of the database absolute; a relative one means a bug upstream, and resolving it against
     * the web server's working directory would open something unrelated instead of saying so.
     */
    /**
     * What a caller's test asserts: the path arrived, and nothing was started to show it.
     *
     * A caller can only be tested end to end through `run()`, and every verb it has opens
     * something on somebody's screen. The recording spawner is what makes that test
     * possible, and this is the shape it takes.
     */
    public function testRunHandsTheCommandToTheSpawnerAndStartsNothingItself(): void
    {
        $spawner = new RecordingDesktopSpawner();
        $opener = new DesktopOpener($spawner, onWindows: true);

        $result = $opener->run(DesktopOpenAction::Open, 'F:/Media/Films/Movie 100%.mkv');

        self::assertTrue($result->isSuccess());
        self::assertSame(
            [['explorer.exe', 'F:\Media\Films\Movie 100%.mkv']],
            $spawner->argvs(),
            'One verb is one command, and the opener decides its argv rather than running it.',
        );
    }

    /**
     * A verb that will not start falls through to the next one, and the last word is a
     * failure rather than a silent success.
     */
    public function testAVerbThatCannotStartFallsThroughToTheNextCommand(): void
    {
        $spawner = new RecordingDesktopSpawner(fails: true);
        $opener = new DesktopOpener($spawner, onWindows: true);

        $result = $opener->run(DesktopOpenAction::Reveal, 'F:/Media/Films/Movie 100%.mkv');

        self::assertTrue($result->isFailure());
        self::assertSame(
            ['powershell.exe', 'explorer.exe'],
            array_map(static fn(array $argv): string => $argv[0], $spawner->argvs()),
            'The reveal script is tried first, and the containing folder is the fallback.',
        );
    }

    public function testAPathThatCannotBeAFileIsRefusedBeforeAnythingIsStarted(): void
    {
        $opener = new DesktopOpener(new RecordingDesktopSpawner(), onWindows: true);

        self::assertTrue($opener->run(DesktopOpenAction::Open, '')->isFailure());
        self::assertTrue($opener->run(DesktopOpenAction::Open, '   ')->isFailure());

        $relative = $opener->run(DesktopOpenAction::Open, 'relative/film.mkv');
        self::assertTrue($relative->isFailure());
        self::assertStringContainsString('Not an absolute path', $relative->getMessage());
    }
}
