<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Core\Files\FolderListing;
use App\Core\Platform\HostPlatform;

/**
 * Whether a runnable program by a given name exists, and where. It is the filesystem
 * mechanics, with no opinion about which tool is being looked for or which locations count.
 *
 * It is split out of {@see ToolLocator} because a second caller needs it.
 * `bin/install-tool.php` runs during installation, before config.json or a container exists,
 * and asks a narrower version of the same question, whether this machine already provides
 * ffmpeg, so setup.exe's default-checked checkboxes do not download 68 MB of tools the user
 * has. It cannot construct a `ToolLocator`, which depends on {@see \App\Config\Config} through
 * {@see ToolPathResolver}.
 *
 * The alternative is a second PATH walk in the provisioning domain, and a second walk is a
 * second set of answers. PATHEXT handling, the execute bit on POSIX and the `%ProgramFiles%`
 * expansion are each easy to get differently, and nothing would report the disagreement. One
 * implementation serves two callers with different policies about which directories to
 * consult.
 *
 * It is dependency-free and uncached. A caller that asks repeatedly caches the verdict
 * itself, as {@see ToolAvailability} does under `CONFIG_GLOBAL`, and the installer asks three
 * times in its life and wants a live answer. A caller that looks for several programs at one
 * moment asks inside {@see inOnePass()}, which reads each folder once for all of them.
 */
final class ExecutableSearch
{
    /**
     * The directories a normal Windows install puts media tools in and does not add to the
     * machine `PATH`.
     *
     * MKVToolNix is why the list exists. Its installer writes to `%ProgramFiles%\MKVToolNix`
     * and adds nothing to `PATH`, so a user who installed it the ordinary way had to type
     * the path into Settings for a tool in the most predictable location on the system.
     *
     * The list is short and excludes winget's shim directory,
     * `%LOCALAPPDATA%\Microsoft\WinGet\Links`. That path is per-user, and the app normally
     * runs as a service under an account that is not the user who ran winget. Which user is
     * meant is not a question this process can answer, and guessing wrong probes a directory
     * belonging to somebody else.
     *
     * It lives here rather than on either caller, because both consult it and a second copy
     * would be a second list to keep current.
     *
     * @var list<string>
     */
    public const array WINDOWS_WELL_KNOWN_DIRS = [
        '%ProgramFiles%\\MKVToolNix',
        '%ProgramFiles%\\MediaInfo',
        '%ProgramFiles%\\ffmpeg\\bin',
        '%ProgramFiles%\\Tesseract-OCR',
        '%ProgramData%\\chocolatey\\bin',
    ];

    /**
     * The PE `Subsystem` value of a program that draws a window instead of attaching to a
     * console, which is `IMAGE_SUBSYSTEM_WINDOWS_GUI`. A command-line tool carries 3.
     *
     * It is the discriminator every search below applies, and MediaInfo is why it exists.
     * MediaArea ships two Windows builds under the same filename: the GUI installer writes
     * `%ProgramFiles%\MediaInfo\MediaInfo.exe`, and the CLI zip contains a `MediaInfo.exe`
     * too. Filename, extension, directory and PATHEXT all report the first one as found, so
     * a box with the ordinary desktop install has every mediainfo probe answer yes, and every
     * probe of a media file then opens a MediaInfo window on the server instead of returning
     * JSON, one window per file. Nothing about the name tells them apart, the executable
     * header does, and reading 158 bytes is cheaper than a `--Version` spawn, which would
     * itself open a window for the build being rejected.
     */
    private const int PE_SUBSYSTEM_GUI = 2;

    /**
     * What each searched folder holds, by the folder and in lower case, while {@see inOnePass()}
     * runs, and null at any other time. A folder that cannot be listed holds null.
     *
     * @var array<string, array<string, true>|null>|null
     */
    private ?array $listings = null;

    /**
     * Runs several searches as one, so each folder is read once rather than asked for each name.
     *
     * On Windows a bare name is a name for each `PATHEXT` suffix, and a file that is not there is
     * asked for on the disk each time, so ten tools along a long `PATH` were over ten thousand
     * questions and half a second in every process that started. What a folder holds is forgotten
     * at the end, because a later search has to find a program that was installed since.
     *
     * @template T
     * @param callable(): T $searches
     * @return T
     */
    public function inOnePass(callable $searches): mixed
    {
        // On POSIX a program has one name, and a pass inside a pass is a part of it.
        if ($this->listings !== null || HostPlatform::current()->isPosix()) {
            return $searches();
        }
        $this->listings = [];
        try {
            return $searches();
        } finally {
            $this->listings = null;
        }
    }

    /**
     * Resolves a program the way a shell would. A bare name is searched along `PATH`, and a
     * name containing a separator is treated as a path and still gets the PATHEXT walk.
     *
     * The second half matters, because typing `C:\tools\ffmpeg` runs `C:\tools\ffmpeg.exe` at
     * the shell, so reporting no file at that path would contradict the runtime.
     *
     * A GUI build is skipped rather than returned, and the walk continues past it. A machine
     * with the MediaInfo desktop app first on `PATH` and the CLI later on it has the tool,
     * and stopping at the first filename match would report otherwise.
     */
    public function locate(string $program): ?string
    {
        return $this->searchAlongPath($program, gui: false);
    }

    /**
     * The GUI build sitting where the command-line tool was looked for, or null.
     *
     * It is the mirror of {@see locate()}, and it exists for the message. With the rejection
     * above in place, an ordinary desktop MediaInfo install produces a report that MediaInfo
     * is not installed, on a machine whose owner is looking at MediaInfo in their Start menu.
     * A caller asks this after `locate()` has returned null, so it can name the file it
     * refused and say why.
     */
    public function locateGui(string $program): ?string
    {
        return $this->searchAlongPath($program, gui: true);
    }

    /**
     * The same search restricted to an explicit directory list, where a `%VAR%` placeholder
     * is allowed.
     *
     * It is Windows-only, because these locations are a Windows installer convention and on
     * POSIX the package manager puts everything on `PATH`.
     *
     * @param list<string> $directories
     */
    public function locateInDirectories(string $program, array $directories): ?string
    {
        return $this->searchDirectories($program, $directories, gui: false);
    }

    /**
     * {@see locateGui()} over an explicit directory list, which is the diagnosis counterpart
     * of {@see locateInDirectories()} and the one that answers the common case.
     * `%ProgramFiles%\MediaInfo` is on the well-known list because nothing puts it on `PATH`,
     * so that is where the desktop build is found.
     *
     * @param list<string> $directories
     */
    public function locateGuiInDirectories(string $program, array $directories): ?string
    {
        return $this->searchDirectories($program, $directories, gui: true);
    }

    /**
     * Why a POSIX exec of `$program` fails, in the operating system's words, or null when it
     * can run. A bare name is looked for along `PATH`, as exec does.
     */
    public function whyNotExecutable(string $program): ?string
    {
        if (!str_contains($program, '/')) {
            return $this->locate($program) === null ? 'No program of that name is on PATH.' : null;
        }
        if (!file_exists($program)) {
            return 'No such file or directory.';
        }
        if (is_dir($program)) {
            return 'Is a directory.';
        }

        return is_executable($program) ? null : 'Permission denied.';
    }

    /**
     * Whether a file exists, may be executed, and is a command-line program.
     *
     * The execute bit matters on POSIX, because a binary extracted without `+x` passes
     * `is_file()` and every later invocation fails with a permission error, which is the
     * delayed unattributed failure this area prevents. On Windows executability is a matter
     * of extension, which {@see candidateNames()} handles, and `is_executable()` is not a
     * reliable oracle there.
     *
     * The GUI exclusion belongs to this predicate rather than to the callers, because each
     * of them, the PATH walk, the well-known directories, a configured path and
     * {@see ToolLocator}'s check on the app's own managed copy, asks the same question:
     * whether handing this file to `proc_open()` produces output on a pipe. A GUI build
     * answers no by succeeding.
     */
    public function isRunnable(string $path): bool
    {
        return $this->isExecutableFile($path) && !$this->isGuiProgram($path);
    }

    /**
     * Whether this file is a Windows GUI executable.
     *
     * It is not gated on `DIRECTORY_SEPARATOR`, because the question is about the file's
     * format rather than the host's, so the answer is the same everywhere and a test need
     * not be skipped on the platform this app is deployed to. It costs one 64-byte read on
     * anything that is not a PE, which is every binary on Linux.
     */
    public function isGuiProgram(string $path): bool
    {
        return $this->isExecutableFile($path) && $this->peSubsystem($path) === self::PE_SUBSYSTEM_GUI;
    }

    /** Whether a file exists and may be executed, with no opinion about what kind of program it is. */
    private function isExecutableFile(string $path): bool
    {
        return is_file($path) && (HostPlatform::current()->isWindows() || is_executable($path));
    }

    /**
     * The `Subsystem` field of a PE image, or null for anything that is not one, such as a
     * shell script, a `.bat`, an ELF binary or a truncated download.
     *
     * Null means no opinion rather than rejected. A file this cannot parse is left to the
     * rest of the checks, because guessing wrong here refuses to run a tool that works.
     */
    private function peSubsystem(string $path): ?int
    {
        $dosHeader = @file_get_contents($path, false, null, 0, 64);
        if (!is_string($dosHeader) || strlen($dosHeader) < 64 || !str_starts_with($dosHeader, 'MZ')) {
            return null;
        }

        $lfanew = $this->word($dosHeader, 60, 'V');
        if ($lfanew === null) {
            return null;
        }

        // The 4-byte signature, the 20-byte COFF header and 68 bytes into the optional
        // header reach `Subsystem`, which sits at the same offset in PE32 and PE32+. The two
        // magics differ only in whether `BaseOfData` precedes the fields this one follows.
        $peHeader = @file_get_contents($path, false, null, $lfanew, 94);
        if (!is_string($peHeader) || strlen($peHeader) < 94 || !str_starts_with($peHeader, "PE\0\0")) {
            return null;
        }

        $magic = $this->word($peHeader, 24, 'v');
        if ($magic !== 0x10B && $magic !== 0x20B) {
            return null;
        }

        return $this->word($peHeader, 92, 'v');
    }

    /**
     * One little-endian integer out of a header, or null when it is not there.
     *
     * `unpack()` is typed as returning `mixed` values, and a header field that comes back as
     * anything but an int means the buffer was not the structure it was read as, which is
     * the case {@see peSubsystem()} answers with no opinion rather than a guess.
     *
     * @param 'V'|'v' $format 32-bit or 16-bit.
     */
    private function word(string $buffer, int $offset, string $format): ?int
    {
        $bytes = $format === 'V' ? 4 : 2;
        if (strlen($buffer) < $offset + $bytes) {
            return null;
        }

        $unpacked = unpack($format, substr($buffer, $offset, $bytes));
        if ($unpacked === false || !is_int($unpacked[1] ?? null)) {
            return null;
        }

        return $unpacked[1];
    }

    private function searchAlongPath(string $program, bool $gui): ?string
    {
        if ($program === '') {
            return null;
        }

        if (str_contains($program, '/') || str_contains($program, '\\')) {
            return $this->firstMatching([$program], $gui);
        }

        foreach ($this->searchPath() as $dir) {
            $found = $this->inDirectory($dir, $program, $gui);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /** @param list<string> $directories */
    private function searchDirectories(string $program, array $directories, bool $gui): ?string
    {
        if (HostPlatform::current()->isPosix()) {
            return null;
        }

        foreach ($directories as $template) {
            $dir = $this->expandEnvironmentPlaceholders($template);
            if ($dir === null) {
                continue;
            }

            $found = $this->inDirectory($dir, $program, $gui);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * The path as the filesystem spells it.
     *
     * It is worth the extra call because the string is shown to the user as what was found,
     * and the string reaching here was assembled by this class. On Windows the extension
     * comes from `PATHEXT`, which is conventionally upper case, so an ordinary `ffmpeg.exe`
     * would be reported as `ffmpeg.EXE`, right about the outcome and confusing about the
     * file.
     */
    public function canonical(string $path): string
    {
        $real = realpath($path);

        return $real === false ? $path : $real;
    }

    private function inDirectory(string $dir, string $program, bool $gui): ?string
    {
        $prefix = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR;
        if ($this->listings !== null && !$this->mayHold($prefix, $program)) {
            return null;
        }

        return $this->firstMatching(array_map(
            static fn(string $name): string => $prefix . $name,
            [$program],
        ), $gui);
    }

    /** Whether a folder holds a file under one of the program's names, by its list, or cannot be listed. */
    private function mayHold(string $folder, string $program): bool
    {
        if (!array_key_exists($folder, $this->listings ?? [])) {
            $names = @FolderListing::scan($folder, SCANDIR_SORT_NONE);
            $this->listings[$folder] = $names === false ? null : array_fill_keys(array_map(strtolower(...), $names), true);
        }
        $listed = $this->listings[$folder] ?? null;

        return $listed === null
            ? is_dir($folder)
            : array_any($this->candidateNames($program), static fn(string $name): bool => isset($listed[strtolower($name)]));
    }

    /**
     * Every folder a search for a bare name looks in, along `PATH` and then in the given ones.
     *
     * @param list<string> $directories Absolute directories, where a `%VAR%` placeholder is allowed.
     * @return list<string>
     */
    public function searchedFolders(array $directories): array
    {
        $expanded = array_map($this->expandEnvironmentPlaceholders(...), $directories);

        return array_values(array_unique([
            ...$this->searchPath(),
            ...array_filter($expanded, static fn(?string $directory): bool => $directory !== null && $directory !== ''),
        ]));
    }

    /**
     * The first of these candidates, each expanded across PATHEXT, that will run, or the
     * first that will draw a window when `$gui` is set.
     *
     * The two are mutually exclusive by construction, so the same walk answers both
     * questions and neither finds a file the other would have accepted.
     *
     * @param list<string> $candidates
     */
    private function firstMatching(array $candidates, bool $gui): ?string
    {
        foreach ($candidates as $candidate) {
            foreach ($this->candidateNames($candidate) as $name) {
                if ($gui ? $this->isGuiProgram($name) : $this->isRunnable($name)) {
                    return $this->canonical($name);
                }
            }
        }

        return null;
    }

    /**
     * Resolves `%NAME%` segments, and returns null when the variable is not set.
     *
     * It is done here rather than by hard-coding `C:\Program Files`, because that string is
     * not guaranteed on every install, and an unset variable skips the directory rather than
     * producing a literal `%ProgramFiles%\` that can never match.
     *
     * It reads through {@see ProcessEnvironment} for the reason the PATH read below does.
     * `ProgramFiles` and `ProgramData` are names the operating system supplies, so their
     * spelling in a service's environment block is not this app's to assume.
     */
    private function expandEnvironmentPlaceholders(string $template): ?string
    {
        $expanded = preg_replace_callback(
            '/%([A-Za-z_][A-Za-z0-9_()]*)%/',
            static function (array $match): string {
                $value = ProcessEnvironment::get($match[1]);

                return $value ?? "\0";
            },
            $template,
        );

        if (!is_string($expanded) || str_contains($expanded, "\0")) {
            return null;
        }

        return $expanded;
    }

    /**
     * The directories to walk, in order.
     *
     * They are read through {@see ProcessEnvironment} rather than `getenv('PATH')`, because
     * on a Windows service the variable arrives spelled `Path` and the worker SAPI matches
     * the name exactly. The plain call then answers `false` for a process that has a good
     * PATH, and every external tool reports missing while the CLI-side task workers find and
     * run them. That class carries the measurements.
     *
     * @return list<string>
     */
    private function searchPath(): array
    {
        $path = ProcessEnvironment::get('PATH');
        if ($path === null || $path === '') {
            return [];
        }

        return array_values(array_filter(
            array_map('trim', explode(PATH_SEPARATOR, $path)),
            static fn(string $dir): bool => $dir !== '',
        ));
    }

    /**
     * The filenames a bare program name can have on this platform.
     *
     * On POSIX it is the name. On Windows it is the name plus each `PATHEXT` suffix, because
     * `ffmpeg` on disk is `ffmpeg.exe` and probing the bare name reports every installed tool
     * as missing.
     *
     * `PATHEXT` goes through {@see ProcessEnvironment} for the casing reason `PATH` does,
     * because it reaches a service's block from the same registry key.
     *
     * @return list<string>
     */
    private function candidateNames(string $program): array
    {
        if (HostPlatform::current()->isPosix()) {
            return [$program];
        }

        $pathExt = ProcessEnvironment::get('PATHEXT');
        $extensions = $pathExt !== null && $pathExt !== ''
            ? explode(';', $pathExt)
            : ['.COM', '.EXE', '.BAT', '.CMD'];

        $names = [$program];
        foreach ($extensions as $extension) {
            $extension = trim($extension);
            if ($extension !== '') {
                $names[] = $program . $extension;
            }
        }

        return $names;
    }
}
