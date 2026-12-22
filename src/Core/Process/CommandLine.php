<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Core\Platform\HostPlatform;
use App\Core\ScriptTaskApi;

/**
 * A program plus its arguments, held as an argv list rather than a shell string.
 *
 * `escapeshellarg()` is lossy on Windows. It does not quote `%`, `!` and `"` there: it
 * replaces each with a space. That is a guard rather than a defect, because the string it
 * produces is destined for `cmd.exe`, where `%FOO%` is variable expansion and `!FOO!` is
 * delayed expansion and no quoting reliably suppresses either, so PHP destroys the
 * characters instead of risking an injection. Measured on a Windows host under PHP 8.5.7,
 * `escapeshellarg('C:\media\Airplane!.srt')` returns `"C:\media\Airplane .srt"` and
 * `escapeshellarg('Movie 100%.mkv')` returns `"Movie 100 .mkv"`.
 *
 * Both characters are legal in a Windows and a POSIX filename, and this library holds
 * plenty of them, so a command built by concatenating `escapeshellarg($file)` addresses a
 * path that does not exist, on Windows alone. The failure is quiet: the child reports the
 * file as not found, the batch loop logs it and moves to the next file, and the run reports
 * success with a few skipped items.
 *
 * `proc_open()` accepts an array for its command, and on Windows that form bypasses
 * `cmd.exe`. PHP hands the argument vector to `CreateProcess` after quoting each element by
 * the `CommandLineToArgvW` rules the child's CRT parses back, so there is no `%` expansion
 * to defend against and nothing is destroyed. Measured with the same two filenames, the
 * child received both byte for byte and `file_exists()` was true, where the concatenated
 * `escapeshellarg()` form was false. Passing `%PATH%`, `a&whoami`, `c^d`, `q"uote` and a
 * trailing backslash through the array form confirmed each arrives literal.
 *
 * A `.bat` or `.cmd` program still launches through the array form. `CreateProcess` refuses
 * a script directly, so dropping the shell looks like it would break a `tools.*_path`
 * pointing at a batch wrapper, which {@see ToolLocator} can resolve to because PATHEXT
 * includes them. Measured, it does not, and `Airplane!.srt` reaches the batch file intact.
 * Wrapping such a program in `cmd.exe /c` is worse, because cmd's quote-stripping rule eats
 * the closing quote of the last argument.
 *
 * This class therefore carries the argv list, {@see \App\Core\Process\CommandRunner} hands it
 * to `proc_open()` unrendered, and no quoting happens on the path that matters.
 *
 * Two callers still need a string, and neither can take an array: logging, and
 * {@see CommandRedactor} before it, where the string is for a person; and the background
 * launchers, which spawn through a POSIX shell, where `nohup ... &` and its `$!` are the
 * only way to learn the pid, or through `proc_open` with `bypass_shell` on Windows, which
 * takes a command line parsed by the child's CRT rather than by cmd.exe.
 *
 * {@see render()} serves both and quotes per platform: `escapeshellarg()` on POSIX, where it
 * is correct and where production runs, and the `CommandLineToArgvW` rules on Windows, which
 * is the algorithm `deploy/*.ps1` implements as `Format-CommandArgument`, against the same
 * parser.
 *
 * The Windows rendering is safe only where `cmd.exe` is out of the loop. It preserves `%`
 * and `!` because it assumes nothing will expand them. Handing `render()`'s output to
 * `exec()`, `shell_exec()`, `popen()` or a `proc_open()` without `bypass_shell` on Windows
 * sends it through `cmd.exe`, which is both an expansion hazard and an injection vector.
 * Use {@see argv()} there.
 */
#[ScriptTaskApi('The argv list CommandRunner takes.')]
final class CommandLine
{
    /**
     * @param non-empty-list<string> $argv The program first, then one element per argument.
     * @param ?ExternalTool $tool The tool the program was resolved for, when one was.
     */
    private function __construct(
        private readonly array $argv,
        private readonly ?ExternalTool $tool = null,
    ) {}

    /**
     * Starts a command line from its program, which is a raw program rather than a shell
     * token.
     *
     * A media tool starts from {@see ToolPathResolver::commandLine()} instead, which says which
     * tool the program is. Started here it is known by its file name alone.
     */
    public static function create(string $program): self
    {
        return new self([$program]);
    }

    /**
     * Starts from the program a media tool resolved to, which {@see tool()} then answers whatever
     * the program's file is named.
     */
    public static function forTool(ExternalTool $tool, string $program): self
    {
        return new self([$program], $tool);
    }

    /**
     * Starts from a program that is several tokens, such as `frankenphp php-cli`.
     *
     * @param non-empty-list<string> $prefix
     * @see PhpCliCommand::prefix()
     */
    public static function fromPrefix(array $prefix): self
    {
        return new self(array_values($prefix));
    }

    /** This command line plus the given arguments, as a new instance. */
    public function with(string ...$args): self
    {
        return $args === [] ? $this : new self([...$this->argv, ...array_values($args)], $this->tool);
    }

    /**
     * {@see with()} for arguments that are already in a list.
     *
     * @param list<string> $args
     */
    public function withAll(array $args): self
    {
        return $args === [] ? $this : new self([...$this->argv, ...array_values($args)], $this->tool);
    }

    /** The same program and tool with no arguments, for a caller that places them anew. */
    public function withoutArguments(): self
    {
        return new self([$this->argv[0]], $this->tool);
    }

    /**
     * Appends the given arguments when `$when` holds.
     *
     * It keeps an optional flag an expression rather than a temporary with an `if` around
     * it. The builders here are long runs of conditional options, and each one reassigning
     * `$command` is how a token lands in the wrong place.
     */
    public function withWhen(bool $when, string ...$args): self
    {
        return $when ? $this->with(...$args) : $this;
    }

    /**
     * The argument vector, ready for `proc_open()`.
     *
     * @return non-empty-list<string>
     */
    public function argv(): array
    {
        return $this->argv;
    }

    /**
     * The argument vector as {@see CommandRunner} spawns it.
     *
     * ffmpeg and ffprobe are given the formats they may read a file as, which
     * {@see ToolInputFormats} lists, and ffmpeg and mkvmerge the format of each file they write under
     * a waiting name, which {@see ToolOutputFormats} states. For one of the {@see ExternalTool}s on Windows, each argument past MAX_PATH is given the
     * spelling {@see WindowsLongPath::forToolArgument()} makes, because a tool opens nothing
     * past it and succeeds, and mkvextract's `TID:path` has its path rewritten. Any other
     * program receives its arguments as given, because PHP opens no `\\?\UNC\` path.
     *
     * @return non-empty-list<string>
     */
    public function spawnArgv(?bool $isWindows = null): array
    {
        $isWindows ??= HostPlatform::current()->isWindows();
        $tool = $this->tool();
        if ($tool === null) {
            return $this->argv;
        }
        $limited = ToolOutputFormats::state($tool, ToolInputFormats::limit($tool, $this->argv));
        if (!$isWindows) {
            return $limited;
        }

        $argv = [$limited[0]];
        foreach (array_slice($limited, 1) as $argument) {
            $prefix = '';
            if ($tool === ExternalTool::MkvExtract && preg_match('/^(\d+:)(.+)$/s', $argument, $match) === 1) {
                [$prefix, $argument] = [$match[1], $match[2]];
            }
            // A path already in PHP's own long spelling goes back to the stored one first.
            $stored = WindowsLongPath::fromPhp($argument);
            $spelled = WindowsLongPath::forToolArgument($stored, true);
            $argv[] = $prefix . ($spelled === $stored ? $argument : $spelled);
        }

        return $argv;
    }

    /** The raw program, as it is started. */
    public function program(): string
    {
        return $this->argv[0];
    }

    /**
     * The media tool this command runs, or null when it runs none.
     *
     * A custom executable may be a wrapper script of any name, so the tool it was resolved for
     * answers first, and the file name only for a command built without one.
     */
    public function tool(): ?ExternalTool
    {
        return $this->tool ?? ExternalTool::fromProgram($this->program());
    }

    /**
     * This command line as a platform-native string, for logging and for the launchers.
     *
     * The class docblock's last paragraph governs where the Windows form may be sent. It is
     * correct for `CreateProcess` and unsafe for `cmd.exe`.
     */
    public function render(): string
    {
        return implode(' ', array_map(self::quote(...), $this->argv));
    }

    /**
     * One argument, quoted for this platform, and bare when it needs no quoting.
     *
     * A safe token is left bare because these strings are what an operator reads in
     * `app.log` and pastes into a terminal to reproduce a failure, and a line in which every
     * `-i` and `copy` is quoted is harder to scan. The bare sets below are chosen so
     * dropping the quotes cannot change how the string parses.
     */
    public static function quote(string $arg): string
    {
        return self::quoteFor($arg, HostPlatform::current()->isWindows());
    }

    /**
     * {@see quote()} for an explicitly chosen platform.
     *
     * `$windows` is a parameter rather than read from the environment, for the reason
     * {@see PhpCliCommand::forBinary()} takes its binary: it is the only way both answers
     * stay covered. Production is Linux and the development host is Windows, so a
     * platform-sniffing implementation leaves whichever half the suite is not running on
     * untested, and the untested half here is a quoting algorithm whose mistakes appear only
     * when a process on the far side of the boundary mis-parses an argument.
     */
    public static function quoteFor(string $arg, bool $windows): string
    {
        return $windows ? self::quoteWindows($arg) : self::quotePosix($arg);
    }

    /**
     * POSIX quoting: single quotes, with an embedded `'` closed, escaped and reopened.
     *
     * It is written out rather than delegated to `escapeshellarg()`, which would undo
     * {@see quoteFor()}'s point. `escapeshellarg()` quotes for the host, so on a Windows
     * development host it returns double quotes, in which a POSIX shell still expands `$`
     * and backticks. Every caller asking for POSIX quoting from Windows would get Windows
     * quoting, and every test of the POSIX branch written on Windows would assert it. This
     * matches PHP's own POSIX implementation, so the value on Linux is unchanged.
     *
     * A token is left bare only for the characters no POSIX shell gives meaning to. `%` is
     * in the set, because it is ordinary to `sh` and only `cmd.exe` reads it. `~` is not,
     * because a leading `~` expands, and neither is anything that could start a word or a
     * glob.
     */
    private static function quotePosix(string $arg): string
    {
        if (preg_match('#\A[A-Za-z0-9_@%+=:,./-]+\z#', $arg) === 1) {
            return $arg;
        }

        // NUL cannot survive an argv boundary, and escapeshellarg() drops it too.
        return "'" . str_replace(["\0", "'"], ['', "'\\''"], $arg) . "'";
    }

    /**
     * Windows quoting: the `CommandLineToArgvW` rules the child's CRT parses.
     *
     * A backslash is literal except immediately before a quote, where each is doubled. An
     * embedded `"` is escaped as `\"`. A run of backslashes at the end is doubled so it
     * escapes itself rather than the closing quote, and getting that wrong is how
     * `C:\Media\Season 1\` becomes an unterminated argument that swallows every option after
     * it.
     *
     * Nothing is quoted for `%` or `!`, which is the point. The class docblock says why that
     * is safe here and would not be under `cmd.exe`.
     */
    private static function quoteWindows(string $arg): string
    {
        if ($arg === '') {
            return '""';
        }
        if (preg_match('/[ \t"]/', $arg) !== 1) {
            return $arg;
        }

        $quoted = '"';
        $pendingBackslashes = 0;
        foreach (str_split($arg) as $char) {
            if ($char === '\\') {
                $pendingBackslashes++;
                continue;
            }
            if ($char === '"') {
                $quoted .= str_repeat('\\', $pendingBackslashes * 2 + 1) . '"';
                $pendingBackslashes = 0;
                continue;
            }
            if ($pendingBackslashes > 0) {
                $quoted .= str_repeat('\\', $pendingBackslashes);
                $pendingBackslashes = 0;
            }
            $quoted .= $char;
        }
        $quoted .= str_repeat('\\', $pendingBackslashes * 2);

        return $quoted . '"';
    }
}
