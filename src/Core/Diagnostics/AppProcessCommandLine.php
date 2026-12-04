<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

/**
 * Reads a process's command line and answers whether it is this app's and which `bin/`
 * script it is running.
 *
 * It is string work with no operating-system access of its own, because two different
 * readers need the same answer: {@see ProcessMemoryReader} walking Linux `/proc`, and
 * {@see WindowsProcessTable} parsing a Win32 process table. Each obtains command lines its
 * own way, and neither owns a second idea of what makes a command line the app's.
 *
 * The needle is a path, so the path's own shape decides its spelling rather than the host.
 * On Windows the two sides disagree: `Config::getAppDir()` is `realpath()`'d, so it comes
 * back with backslashes and whatever case the filesystem reports, while the launchers build
 * their script path as `dirname(__DIR__, 2) . '/bin/scheduler.php'`, a backslashed root with
 * a forward-slashed tail. A byte-wise `str_contains()` between those two decides nothing
 * reliably, and it fails without an error: the process runs and the widget does not list it.
 *
 * A Windows-form `$binDir` is therefore matched case-insensitively with `\` and `/` treated
 * as one separator, and a POSIX one is matched byte for byte. The decision comes from the
 * path's shape rather than from `DIRECTORY_SEPARATOR`, because a backslash is a legal
 * character in a POSIX filename and folding case there would make `/srv/app/Bin` match
 * `/srv/app/bin`, which on Linux is a different directory.
 *
 * A spaced install path is quoted, and the quote is not part of the name. The Windows
 * installer's default is `C:\Program Files\Tabularr`, and the spawn quotes what it
 * must:
 *
 *     "...\frankenphp.exe" php-cli "C:\Program Files\Tabularr/bin/scheduler.php"
 *
 * Terminating the script name at whitespace alone yields `scheduler.php"`, which matches
 * nothing in {@see ProcessRole::fromScript()} and lands on its `default`, so on the machine
 * shape this code serves, the background runner and every task worker render as an unnamed
 * CLI row. It fails the way the spelling trap does, with the process listed and the reading
 * correct. The quote is an argument delimiter, so it terminates a name and never belongs to
 * one.
 *
 * Offsets are measured on length-preserving transforms only. {@see script()} slices the
 * command line at an offset the match found, so the match does not run over a string whose
 * byte length differs from the original. `str_replace('\\', '/')` and `stripos()` both
 * preserve it. `PathNormalizer::onDiskKey()` is not used here for that reason: its case-fold
 * is `mb_strtolower()`, which is not length-preserving, since `İ` grows and `ẞ` shrinks, and
 * its own docblock says prefix arithmetic is measured on the unfolded strings.
 */
final class AppProcessCommandLine
{
    /** Whether `$cmdline` runs a script out of the app's `bin/` directory. */
    public static function runsAppScript(string $cmdline, string $binDir): bool
    {
        return self::scriptOffset($cmdline, $binDir) !== null;
    }

    /**
     * The `bin/` script the command line is running, such as `task-worker.php`, or `''` when
     * it names none.
     */
    public static function script(string $cmdline, string $binDir): string
    {
        $offset = self::scriptOffset($cmdline, $binDir);
        if ($offset === null) {
            return '';
        }

        $tail = substr($cmdline, $offset);
        // The script name ends at the next argument separator, or at the closing quote of a
        // quoted path, as the class docblock describes for a spaced install path. The path
        // cannot contain either, having matched $binDir exactly, and no `bin/` script this
        // app ships has a quote in its name.
        return substr($tail, 0, strcspn($tail, " \t\""));
    }

    /**
     * The first argument after the `bin/` script, which qualifies a row, or `''` when the
     * process was invoked without one.
     *
     * It is quote-aware in both positions, because the script path and the argument may be
     * quoted independently: a spaced install path quotes the script, and a spaced media path
     * quotes the argument, as `library-scan.php "Z:\My Videos"` does. The quotes belong to
     * the shell's argument framing rather than to the value.
     */
    public static function firstArgument(string $cmdline, string $binDir): string
    {
        $offset = self::scriptOffset($cmdline, $binDir);
        if ($offset === null) {
            return '';
        }

        $script = self::script($cmdline, $binDir);
        $rest = substr($cmdline, $offset + strlen($script));

        // Exactly one, and only where it sits flush against the name, because that quote
        // closes the script path. Taken as an argument it reads as a bare quote, which is
        // how a task worker's job number went missing on a spaced install path.
        if (str_starts_with($rest, '"')) {
            $rest = substr($rest, 1);
        }

        $rest = ltrim($rest, " \t");
        if ($rest === '') {
            return '';
        }

        if (str_starts_with($rest, '"')) {
            $end = strpos($rest, '"', 1);

            return $end === false ? substr($rest, 1) : substr($rest, 1, $end - 1);
        }

        return substr($rest, 0, strcspn($rest, " \t"));
    }

    /**
     * Where the script name starts inside `$cmdline`, which is the byte just past the `bin/`
     * prefix, or null when this command line is not the app's.
     *
     * The offset is valid in the original string, because both transforms applied before
     * searching preserve byte length, as the class docblock says.
     */
    private static function scriptOffset(string $cmdline, string $binDir): ?int
    {
        $needle = rtrim($binDir, '/\\') . '/';
        if ($needle === '/') {
            // An empty bin directory would match every absolute path.
            return null;
        }

        if (self::isWindowsPath($binDir)) {
            $position = stripos(str_replace('\\', '/', $cmdline), str_replace('\\', '/', $needle));
        } else {
            $position = strpos($cmdline, $needle);
        }

        return $position === false ? null : $position + strlen($needle);
    }

    /**
     * Whether the path is spelled in Windows form, meaning a drive root or a UNC share.
     *
     * It asks about the value's shape rather than the host, which is the question
     * {@see \App\Core\Utils\PathNormalizer} asks when it picks a display separator, and it
     * keeps the matching rule identical whether the fixture is read on Windows or on Linux.
     */
    private static function isWindowsPath(string $path): bool
    {
        return preg_match('#^[A-Za-z]:[\\\\/]#', $path) === 1 || str_starts_with($path, '\\\\');
    }
}
