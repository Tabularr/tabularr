<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Core\AppVersion;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\PathNormalizer;
use Closure;

/**
 * Hands one file to this machine's desktop: its default program, its "Open with" chooser, or
 * its file manager.
 *
 * The server normally must not do this, because the server and the browser are usually
 * different computers and starting a video player on the server in answer to a click
 * somewhere else is an action nobody can see.
 * {@see \App\Web\Security\LoopbackRelay::isOnThisComputer()} is the condition that makes it
 * sensible, because that browser sits at this machine's desktop and opening a file in the user's
 * player means what it means inside TabularrShell.exe. The controller re-asks that
 * question on every request, and nothing here assumes it.
 *
 * Nothing here takes a program to run from the caller. It is the rule
 * `desktop/src/commands.rs` states for the shell: three fixed verbs, each handing the path
 * to the operating system and letting it decide what runs. There is no way to run a named
 * command, because the page is authenticated app UI and a server that could be talked into
 * executing an arbitrary path would turn a future XSS into remote code execution on the box
 * that holds the library.
 *
 * This class decides which program to hand the path to, and {@see DesktopSpawner} is what
 * starts it. The spawn is fire and forget, and {@see ProcessDesktopSpawner} says why
 * neither existing runner fits. The split is a seam for tests: every verb here opens
 * something on somebody's screen, so a caller can only be tested end to end by handing the
 * opener a spawner that records, and without one the test that proves a request reached
 * this class opens a file manager on the machine running the suite.
 *
 * The separator belongs to whoever knows the operating system. The app builds and stores
 * paths with `/`, so what arrives here is the app's spelling rather than Windows'.
 * `PathNormalizer::forDisplay()` cannot fix that in general and does not try, because it
 * rewrites only a drive-rooted or `\\`-spelled path and `//nas/media/x` is also a legal
 * POSIX path that the path alone cannot classify. This class can, because it runs on the
 * machine that will open the file, so on Windows every `/` is a separator. It is the rule
 * `native_separators()` applies in `desktop/src/commands.rs`, for the same measured reason:
 * `explorer.exe` parses its own command line and opens the user's Documents folder when
 * handed forward slashes.
 *
 * On Linux outside a desktop session, as for the Server under systemd, no verb can show
 * anything, so each answers {@see NO_SESSION} and starts nothing, and the page offers none of
 * them ({@see canShow()}). Inside one, Open and "Open with" first ask {@see DesktopTypeLookup}
 * and refuse a type {@see DesktopFileTypes} does not list. `xdg-open` picks the program by that
 * type, and the desktop types a file by its content when no glob covers its extension, so a
 * `.sup` holding a web page would otherwise open in a browser. A file the desktop does not
 * recognize gets the "Open with" chooser alone. That chooser, `mimeopen`, asks in a terminal
 * {@see ProcessDesktopSpawner} gives no program, so where it would be the one to run, the
 * answer is {@see NO_TERMINAL}.
 */
final class DesktopOpener
{
    /** What the page is told when the opener refuses a kind of file. */
    public const string REFUSAL = AppVersion::NAME . " can't open this kind of file. Show it in the file manager instead.";

    /** What the page is told on Linux where no desktop session runs. */
    public const string NO_SESSION = AppVersion::NAME . " runs outside this computer's desktop, so a browser here can't open or show files. The desktop app can.";

    /** What the page is told when the chooser on this computer would ask in a terminal. */
    public const string NO_TERMINAL = "This computer's app chooser, mimeopen, asks in a terminal, and " . AppVersion::NAME . ' has none to show it in. The desktop app has a chooser of its own.';

    /** The "Open with" chooser, which lists programs on its standard output and reads the choice from its standard input. */
    private const string CHOOSER = 'mimeopen';

    private readonly bool $onWindows;

    private readonly bool $onMac;

    /**
     * The spawner comes first and carries no default, so constructing an opener that can
     * start a program is a choice somebody writes down rather than what happens by not
     * saying anything. With no type lookup, every file Linux would open is refused. Whether a
     * desktop session runs is read from this process's environment, and which programs are
     * installed from its PATH, unless a test passes them.
     *
     * @param (Closure(string): bool)|null $hasProgram Whether a program is installed, by its name.
     */
    public function __construct(
        private readonly DesktopSpawner $spawner,
        ?bool $onWindows = null,
        ?HostPlatform $platform = null,
        private readonly ?DesktopTypeLookup $types = null,
        private readonly ?bool $inDesktopSession = null,
        private readonly ?Closure $hasProgram = null,
    ) {
        $platform ??= HostPlatform::current();
        $this->onWindows = $onWindows ?? $platform->isWindows();
        $this->onMac = !$this->onWindows && $platform === HostPlatform::MacOs;
    }

    /**
     * Whether a verb can show anything on this computer's screen, which the page reads before it
     * offers one. Windows and macOS always can. Linux can only where a desktop session runs.
     */
    public function canShow(): bool
    {
        return $this->onWindows || $this->onMac || $this->inSession();
    }

    /**
     * Asks the desktop to do one of the three things with one file.
     *
     * The path is not stat'ed. A dead UNC mount or an unplugged drive takes tens of seconds
     * to answer, and the report that the file is gone comes from the program that tried to
     * open it, in the user's own words. This rejects only the shape that cannot be a file at
     * all, which is the bargain `validated()` makes in the shell. A type the desktop gives that
     * the opener does not open is an invalid file extension failure, whose page message is
     * {@see REFUSAL}. So is a file the desktop does not recognize on a computer with no chooser.
     * Every verb where no session runs is a command failure whose message is {@see NO_SESSION},
     * and a chooser with no terminal to ask in is one whose message is {@see NO_TERMINAL}.
     *
     * @return Result<null>
     */
    public function run(DesktopOpenAction $action, string $path): Result
    {
        $trimmed = trim($path);
        if ($trimmed === '') {
            return Result::invalidArgumentFailure('No path was given.');
        }
        if (!PathNormalizer::isAbsolute($trimmed)) {
            // Every path the page holds came out of the database as an absolute one, so a
            // relative path here is a defect upstream, and resolving it against the web
            // server's working directory would open something unrelated rather than report
            // it.
            return Result::invalidArgumentFailure('Not an absolute path: ' . $trimmed);
        }
        if (!$this->canShow()) {
            return self::cannotShow(self::NO_SESSION);
        }
        $unrecognized = false;
        if ($action !== DesktopOpenAction::Reveal && !$this->onWindows && !$this->onMac) {
            $type = $this->types?->typeOf($trimmed);
            $unrecognized = DesktopFileTypes::unrecognized($type);
            if ($unrecognized && !$this->canRun(self::chooser($trimmed)->program())) {
                return Result::invalidFileExtensionFailure(
                    'The desktop does not recognize ' . $trimmed . ', and this computer has no "Open with" chooser for it.',
                    LogLevel::Warning,
                )->withCategory(LogCategory::forClass(self::class));
            }
            if (!$unrecognized && !DesktopFileTypes::opens($type)) {
                return Result::invalidFileExtensionFailure(
                    'The desktop types ' . $trimmed . ' as ' . ($type ?? 'nothing') . ', which ' . AppVersion::NAME . ' does not open.',
                    LogLevel::Warning,
                )->withCategory(LogCategory::forClass(self::class));
            }
        }

        foreach ($this->commandsFor($action, $trimmed, $unrecognized) as $command) {
            if (!$this->canRun($command->program())) {
                continue;
            }
            if ($command->program() === self::CHOOSER) {
                return self::cannotShow(self::NO_TERMINAL);
            }

            $spawned = $this->spawner->spawn($command);
            if (!$spawned->isFailure()) {
                return $spawned;
            }
        }

        return Result::commandFailure(
            'This computer has no program to ' . $action->value . ' that file with.',
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The failure of a verb nothing on this computer's screen would answer.
     *
     * @return Result<null>
     */
    private static function cannotShow(string $message): Result
    {
        return Result::commandFailure($message, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }

    private function inSession(): bool
    {
        return $this->inDesktopSession ?? XdgMimeTypeLookup::isDesktopSession(getenv());
    }

    /**
     * The commands that would be tried, in order, where the first that starts wins.
     * {@see run()} stops at the chooser rather than start it.
     *
     * It is a list rather than one command, because neither platform has a single answer
     * for every verb and one answer would leave the menu item doing nothing on an ordinary
     * desktop.
     *
     * It is public so it can be read without being run. Every verb here opens something on
     * somebody's screen, so the automated check is of the argv this decides on, and running
     * one to see what happens is an interruption rather than a test. It is also where the
     * mistakes live: the encoded reveal script, the separator rewrite and the choice of
     * `explorer.exe` over the rundll32 form each produce a wrong answer rather than an
     * error.
     *
     * A file the Linux desktop does not recognize gets the "Open with" chooser alone for Open
     * and "Open with", because `xdg-open` would hand it to whatever the desktop's own reader
     * makes of it.
     *
     * @return list<CommandLine>
     */
    public function commandsFor(DesktopOpenAction $action, string $path, bool $unrecognized = false): array
    {
        $native = $this->nativeSeparators(trim($path));

        return match (true) {
            $this->onWindows => $this->windowsCommands($action, $native),
            $this->onMac => $this->macCommands($action, $native),
            $unrecognized && $action !== DesktopOpenAction::Reveal => [self::chooser($native)],
            default => $this->posixCommands($action, $native),
        };
    }

    /**
     * macOS answers every verb through `open`, which hands the path to Launch Services.
     *
     * macOS has no "Open with" chooser a command can show, so that verb opens the file in
     * its default app, the bargain the Linux branch makes when `mimeopen` is missing.
     * `open -R` selects the item in Finder, or in the file manager the user made the default.
     *
     * @return list<CommandLine>
     */
    private function macCommands(DesktopOpenAction $action, string $path): array
    {
        return match ($action) {
            DesktopOpenAction::Open, DesktopOpenAction::OpenWith => [CommandLine::create('open')->with($path)],
            DesktopOpenAction::Reveal => [CommandLine::create('open')->with('-R')->with($path)],
        };
    }

    /** @return list<CommandLine> */
    private function windowsCommands(DesktopOpenAction $action, string $path): array
    {
        return match ($action) {
            // `explorer.exe <file>` rather than
            // `rundll32 url.dll,FileProtocolHandler <file>`. The rundll32 form is the one
            // usually reached for, and it treats its argument as a URL, so
            // `Movie 100%.mkv`, a real filename in this library, arrives percent-decoded and
            // addresses a file that does not exist. Explorer takes the path literally and
            // opens it with the default association double-clicking would use.
            DesktopOpenAction::Open => [CommandLine::create('explorer.exe')->with($path)],

            // The "Open with" dialog Explorer shows.
            DesktopOpenAction::OpenWith => [
                CommandLine::create('rundll32.exe')
                    ->with('shell32.dll,OpenAs_RunDLL')
                    ->with($path),
            ],

            // Not `explorer.exe /select,`, for two measured reasons.
            //
            // It names a program rather than asking the desktop, so a machine whose file
            // manager is Directory Opus, Total Commander or XYplorer gets Windows Explorer
            // instead of the one its owner chose. `SHOpenFolderAndSelectItems` is the
            // shell's own reveal, and an Explorer replacement takes it over: measured on a
            // Windows 10 host with Directory Opus 13 holding the default `Folder` verb, the
            // API opened Opus at the folder with the file selected, while
            // `explorer.exe /select,` opened Explorer.
            //
            // And `/select,<path>` is one argv element containing a space, so PHP quotes
            // the whole thing as `"/select,C:\dir with space\file.mkv"`. Explorer
            // parses its own command line, reads that as neither a switch nor a path, and
            // opens the user's Documents folder with nothing selected. Measured on the same
            // host: `/select,"<path>"` works and the whole-token form does not, and an
            // argv list cannot produce the first shape.
            //
            // PowerShell is the only way a PHP process reaches a Win32 API. The script is
            // passed as `-EncodedCommand`, which is base64 of UTF-16LE and therefore a
            // single token of `[A-Za-z0-9+/=]` that no quoting layer can damage. It costs
            // about 1.1 s to start, which this spawn does not wait for.
            DesktopOpenAction::Reveal => [
                CommandLine::create('powershell.exe')
                    ->with('-NoProfile')
                    ->with('-NonInteractive')
                    // The shell APIs are apartment-threaded, and PowerShell's default for
                    // -Command is MTA.
                    ->with('-STA')
                    ->with('-EncodedCommand')
                    ->with(self::encodedRevealScript($path)),

                // Without PowerShell there is no way to call the API, so this opens the
                // containing folder in Explorer and says nothing about selecting, which is
                // the bargain the POSIX branch's own fallback makes.
                CommandLine::create('explorer.exe')->with($this->parentOf($path)),
            ],
        };
    }

    /** @return list<CommandLine> */
    private function posixCommands(DesktopOpenAction $action, string $path): array
    {
        $open = CommandLine::create('xdg-open')->with($path);

        return match ($action) {
            DesktopOpenAction::Open => [$open],

            // There is no single "open with" chooser API. `mimeopen -a` is the closest, and
            // where it is absent this falls back to the default handler rather than failing,
            // because the user asked to open the file.
            DesktopOpenAction::OpenWith => [self::chooser($path), $open],

            // Nautilus, Dolphin, Nemo and Thunar all honor org.freedesktop.FileManager1,
            // and the one that answers is whichever the desktop session started, so this
            // reveals in the user's own file manager rather than naming a program. The
            // fallback opens the containing directory without selecting the item.
            DesktopOpenAction::Reveal => [
                CommandLine::create('dbus-send')
                    ->with('--session')
                    ->with('--dest=org.freedesktop.FileManager1')
                    ->with('--type=method_call')
                    ->with('/org/freedesktop/FileManager1')
                    ->with('org.freedesktop.FileManager1.ShowItems')
                    ->with('array:string:' . self::fileUri($path))
                    ->with('string:'),
                CommandLine::create('xdg-open')->with($this->parentOf($path)),
            ],
        };
    }

    /** `mimeopen -a`, which lists every program for the file's type and asks which to run. */
    private static function chooser(string $path): CommandLine
    {
        return CommandLine::create(self::CHOOSER)->with('-a')->with($path);
    }

    /**
     * The PowerShell that reveals one path through `SHOpenFolderAndSelectItems`, base64 of
     * UTF-16LE as `-EncodedCommand` wants it.
     *
     * The API takes an item id list rather than a string, so there is no command-line tool
     * that calls it and the C# has to be compiled on the spot. `Add-Type` is what costs the
     * second of startup.
     *
     * Passing zero items with the file's own id list is the documented way to say "select
     * this one thing in its parent", and it is why nothing here computes a parent
     * directory.
     *
     * The path is the only value interpolated. It goes into a PowerShell single-quoted
     * string, where the one metacharacter is `'` itself, doubled below. A Windows path
     * cannot contain `"`, `|`, `<`, `>` or a newline, and a single quote is legal in one
     * and common in this library.
     */
    private static function encodedRevealScript(string $path): string
    {
        $script = <<<'POWERSHELL'
            $ErrorActionPreference = 'Stop'
            Add-Type -TypeDefinition @'
            using System;
            using System.Runtime.InteropServices;

            public static class TabularrReveal
            {
                [DllImport("shell32.dll", CharSet = CharSet.Unicode)]
                private static extern int SHParseDisplayName(
                    string name, IntPtr bindContext, out IntPtr pidl, uint wanted, out uint got);

                [DllImport("shell32.dll")]
                private static extern int SHOpenFolderAndSelectItems(
                    IntPtr folder, uint count, IntPtr[] items, uint flags);

                [DllImport("ole32.dll")]
                private static extern int CoInitialize(IntPtr reserved);

                public static int Show(string path)
                {
                    CoInitialize(IntPtr.Zero);
                    IntPtr pidl;
                    uint got;
                    int hr = SHParseDisplayName(path, IntPtr.Zero, out pidl, 0, out got);
                    if (hr != 0)
                    {
                        return hr;
                    }

                    return SHOpenFolderAndSelectItems(pidl, 0, null, 0);
                }
            }
            '@
            exit [TabularrReveal]::Show('__PATH__')
            POWERSHELL;

        $script = str_replace('__PATH__', PowerShellLiteral::escape($path), $script);

        // UTF-16LE with no byte-order mark is the encoding -EncodedCommand decodes, and a
        // mark would land in the script as a leading character PowerShell cannot parse.
        // `UTF-16` rather than `UTF-16LE` writes one. mbstring is a declared requirement in
        // composer.json and iconv is not, which is the only reason this is not iconv.
        return base64_encode(mb_convert_encoding($script, 'UTF-16LE', 'UTF-8'));
    }

    /**
     * Whether this machine has that program, asked before spawning.
     *
     * Without it the POSIX fallback chain never falls back. `proc_open()` forks first and
     * execs in the child, so on Linux the parent gets a good process handle for a program
     * that does not exist and the failure happens after the call returned success.
     * `mimeopen` is absent on most desktops, so "Open with" would report that it opened the
     * chooser and do nothing, every time, with the fallback sitting underneath it. Windows
     * needs no lookup, because `bypass_shell` means CreateProcess, which fails in the caller.
     *
     * A bare program name is searched along PATH the way the exec would search it, and an
     * absolute one is asked about directly. Nothing here builds an absolute one today.
     */
    private function canRun(string $program): bool
    {
        if ($this->onWindows) {
            return true;
        }
        if ($this->hasProgram !== null) {
            return ($this->hasProgram)($program);
        }

        if (str_contains($program, '/')) {
            return is_executable($program);
        }

        // Through ProcessEnvironment rather than a raw getenv(), because on a Windows
        // service the block spells it `Path` and the worker SAPI answers `false` to
        // `getenv('PATH')`. It does not arise on the POSIX branch this runs on, and it is
        // gated either way.
        $path = ProcessEnvironment::get('PATH') ?? '';
        foreach (explode(':', $path) as $directory) {
            if ($directory !== '' && is_executable($directory . '/' . $program)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A POSIX path as the `file://` URI org.freedesktop.FileManager1 asks for.
     *
     * The interface is specified in terms of URIs, and a file manager that takes it at its
     * word does not match a raw path against the file it holds. It then reports success
     * over D-Bus while selecting nothing, and the caller has no reason to fall back, so the
     * window opens on the right folder with the wrong thing highlighted or nothing at all.
     * `Series/S01E01 (1080p).mkv` is enough to hit it, because a space is not a URI
     * character.
     *
     * `rawurlencode()` escapes the separators too, so the segments are encoded one at a
     * time and joined back. It is RFC 3986, which leaves `-`, `.`, `_` and `~` alone, while
     * `urlencode()` would write a space as `+`.
     */
    private static function fileUri(string $path): string
    {
        $segments = array_map(rawurlencode(...), explode('/', $path));

        return 'file://' . implode('/', $segments);
    }

    /**
     * The `<dir>` of a `<dir>/<file>`, or the path itself when it has no parent to name.
     *
     * On Windows the last `\` splits it, by hand, because dirname() splits on `\` only when
     * the host running it is Windows, as {@see nativeSeparators()} says of the separator.
     */
    private function parentOf(string $path): string
    {
        if ($this->onWindows) {
            $cut = strrpos($path, '\\');
            if ($cut === false || $cut === 0) {
                return $path;
            }

            // A drive's root keeps its backslash, because `F:` alone names the drive's current folder.
            return substr($path, 0, $cut === 2 && $path[1] === ':' ? 3 : $cut);
        }
        $parent = dirname($path);

        return ($parent === '' || $parent === '.') ? $path : $parent;
    }

    /**
     * On Windows, every `/` becomes the separator it is. It is a no-op everywhere else, where
     * `\` is a legal filename character and rewriting would corrupt real names.
     *
     * It uses the literal rather than `DIRECTORY_SEPARATOR`. `$onWindows` is a parameter so
     * the other platform's answer can be asked for, and reading the constant would make the
     * answer depend on the host running the code rather than on the flag passed, so the
     * Windows assertions would fail on a Linux CI box and pass here for a reason unrelated to
     * the case under test.
     */
    private function nativeSeparators(string $path): string
    {
        return $this->onWindows ? str_replace('/', '\\', $path) : $path;
    }
}
