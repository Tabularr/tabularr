<?php

declare(strict_types=1);

namespace App\Core\Process;

/**
 * The one authority for what goes at the front of a command.
 *
 * Every `tools.*_path` key defaults to `''`, meaning the app finds the tool itself. Returning
 * the bare binary name for that case assumes the app finding a tool and the operating system
 * finding it are the same statement. They are not, and the gap between them breaks every
 * external tool on a fresh Windows install: {@see ToolLocator} searches the app's own managed
 * install directory first, where setup.exe puts MediaInfo, ffmpeg and MKVToolNix, and that
 * directory is on nobody's `PATH`. The settings page then says MediaInfo was found, the
 * pre-flight in {@see \App\Core\Process\CommandRunner} agrees and lets the command through, and
 * `proc_open()` fails with `CreateProcess failed: The system cannot find the file specified`,
 * because the command said `mediainfo` and only the app knew where that was.
 *
 * Resolution therefore goes through {@see ToolAvailability}, the cached answer the pre-flight
 * uses, so the two cannot disagree. A tool the app located is a tool the app can name.
 *
 * A tool found by walking `PATH` keeps its bare name, because that is the name the operating
 * system would resolve, and substituting the resolved file changes what runs wherever a
 * wrapper shim lives on `PATH`, as `/snap/bin/ffmpeg` does by linking to `snap`.
 * {@see ToolSource} carries that distinction.
 *
 * A configured path resolves to its canonical form when it exists, so `C:\tools\ffmpeg`
 * becomes `C:\tools\ffmpeg.exe`. A path that will not run is never handed back, because several
 * callers spawn with no pre-flight, and a path {@see ToolPathTrust} refused would then start.
 * The bare name is not handed back for it either, because the tool on `PATH` is not the file
 * the person chose, so such a tool resolves to {@see self::neverRuns()}, and the pre-flight
 * names what the user configured.
 *
 * The three accessors differ in a way that matters:
 *
 *  - {@see self::commandLine()} starts a {@see CommandLine} that knows which tool it runs.
 *    Almost every caller wants this, because commands in this app are argv lists, for the
 *    reasons {@see CommandLine} gives;
 *  - {@see self::path()} returns the raw program, for a caller that passes it on as a value;
 *  - {@see self::command()} returns a token to concatenate into a shell command string,
 *    quoted when it is a path, because `C:\Program Files\ffmpeg\bin\ffmpeg.exe` unquoted
 *    runs `C:\Program`. One caller is left,
 *    {@see \App\Library\FileUse\MediaCompletenessInspector}, whose decode pipeline is a
 *    shell command line.
 *
 * {@see ToolPathSettings} reads the configured value, and the locator reads it from there
 * too, so the key has one owner and there is no cycle between where a tool is configured and
 * where it is.
 */
final class ToolPathResolver
{
    public function __construct(
        private readonly ToolPathSettings $settings,
        private readonly ToolAvailability $availability,
    ) {}

    /**
     * The program token for a shell command string, quoted unless it is a bare name.
     *
     * A bare name is left unquoted, because it has no spaces to protect and quoting it would
     * change every command this app issues for no gain.
     */
    public function command(ExternalTool $tool): string
    {
        $program = $this->path($tool);

        return $program === $tool->value ? $program : escapeshellarg($program);
    }

    /** Whether the tool can run at all, for a caller whose command is a script around it. */
    public function canRun(ExternalTool $tool): bool
    {
        return $this->availability->isAvailable($tool);
    }

    /**
     * The raw program, for an argv array passed to `proc_open()`.
     *
     * It is not concatenated into a command string, for the reason the class docblock gives.
     */
    public function path(ExternalTool $tool): string
    {
        $location = $this->availability->location($tool);
        if ($location !== null) {
            return $location->program($tool);
        }

        // Nothing will run. A tool with no path configured is named by its bare name, so the
        // caller's pre-flight refuses it with the reason, and a caller with no pre-flight can
        // start only what the operating system finds on PATH. A tool whose configured path does
        // not run is named by a path that cannot exist, because the person chose that file and
        // no other, so a MediaInfo or ffprobe that happens to be on PATH must not start in its
        // place.
        return $this->settings->isConfigured($tool) ? self::neverRuns($tool) : $tool->value;
    }

    /**
     * A program path that no operating system can start, for a tool whose configured path will
     * not run.
     *
     * It names a child of this source file, and a regular file has no children on Windows or on
     * POSIX, so the path cannot come to exist later the way a missing configured path can, and
     * the spawn fails with "not found" rather than starting anything.
     */
    public static function neverRuns(ExternalTool $tool): string
    {
        return __FILE__ . DIRECTORY_SEPARATOR . $tool->value;
    }

    /**
     * The start of a command that runs this tool, which {@see CommandLine::tool()} then answers
     * whatever the program's file is named.
     */
    public function commandLine(ExternalTool $tool): CommandLine
    {
        return CommandLine::forTool($tool, $this->path($tool));
    }

    /** Whether an explicit path is configured for this tool, rather than a search. */
    public function isConfigured(ExternalTool $tool): bool
    {
        return $this->settings->isConfigured($tool);
    }
}
