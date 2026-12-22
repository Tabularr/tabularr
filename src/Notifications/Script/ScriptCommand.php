<?php

declare(strict_types=1);

namespace App\Notifications\Script;

use App\Core\Files\FileExtension;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandLine;

/**
 * The argv list that runs one script file on this platform, with no arguments.
 *
 * POSIX runs the file itself, so it needs the executable bit and either a `#!` line naming
 * its interpreter or a compiled program's ELF header. PHP spawns through `posix_spawn()`,
 * which refuses a text file with no `#!` line as "Exec format error" rather than handing it
 * to `/bin/sh`, measured on Debian 13 with PHP 8.4. Windows runs an `.exe` itself and a `.cmd` or `.bat` through the `cmd.exe`
 * that `CreateProcess` starts for it, and a `.ps1` through `powershell.exe -File`. An explicit
 * `cmd.exe /c` is never built, because PHP's quoting of the array form then hands cmd.exe a
 * stray quote and the file is not found, measured on PHP 8.5.7. That cmd.exe still expands
 * `%` in the path it runs, so a `.cmd` or `.bat` whose path holds one is refused.
 */
final class ScriptCommand
{
    /** The extensions Windows runs, in the order a refusal names them. */
    public const array WINDOWS_EXTENSIONS = ['exe', 'cmd', 'bat', 'ps1'];

    /** The extensions Windows runs through cmd.exe. */
    private const array BATCH_EXTENSIONS = ['cmd', 'bat'];

    /** The first four bytes of a Linux program, which runs with no `#!` line. */
    private const string ELF_MAGIC = "\x7fELF";

    private function __construct() {}

    /**
     * The command for the resolved file `$path`, named `$name`, or a refusal a person can act
     * on.
     *
     * @return Result<CommandLine>
     */
    public static function forFile(string $name, string $path, HostPlatform $platform): Result
    {
        if (!$platform->isWindows()) {
            // One sentence names both fixes, so a user who fixes one is not refused again for the other.
            $head = (string) @file_get_contents($path, false, null, 0, 4);
            if (!is_executable($path) || (!str_starts_with($head, '#!') && $head !== self::ELF_MAGIC)) {
                return self::refused($name . ' cannot run. A script needs the executable bit, set with chmod +x, and a first line naming its interpreter, such as #!/bin/sh.');
            }

            return self::command(CommandLine::create($path));
        }

        $extension = strtolower(FileExtension::of($name));
        if (!in_array($extension, self::WINDOWS_EXTENSIONS, true)) {
            return self::refused($name . ' cannot run on Windows, which runs .exe, .cmd, .bat, and .ps1 files.');
        }
        if (in_array($extension, self::BATCH_EXTENSIONS, true) && str_contains($path, '%')) {
            return self::refused($name . ' cannot run, because cmd.exe reads the % in its path as a variable. Rename it without one.');
        }
        if ($extension === 'ps1') {
            return self::command(CommandLine::create('powershell.exe')->with('-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $path));
        }

        return self::command(CommandLine::create($path));
    }

    /** @return Result<CommandLine> */
    private static function command(CommandLine $command): Result
    {
        return Result::successWithObject($command, 'Script command built.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<never> */
    private static function refused(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
    }
}
