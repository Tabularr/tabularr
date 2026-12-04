<?php

declare(strict_types=1);

namespace App\Core\Process;

/**
 * How a tool was found, which decides whether a command may name it plainly.
 *
 * {@see ToolLocator} searches four places, and only one of them is a place the operating
 * system also searches when it is handed a bare `mediainfo`. Discarding that distinction is
 * what lets the app report a tool as present on the settings page and then fail to spawn it,
 * because it found MediaInfo in its own managed install directory, which is on nobody's
 * `PATH`.
 */
enum ToolSource: string
{
    /** An absolute path the user typed into Settings, Media Tools, Custom Executable Paths. */
    case Configured = 'configured';

    /** A copy the app downloaded and installed itself, under `<data root>/tools/`. */
    case Managed = 'managed';

    /** Found by walking `PATH`, as the operating system would. */
    case Path = 'path';

    /** A standard Windows install location that the installer never adds to `PATH`. */
    case WellKnown = 'well-known';

    /**
     * Whether a command may name this tool by its bare name and let the operating system
     * find it.
     *
     * It is true for one source. A command built from the bare name is resolved a second
     * time, by `CreateProcess` or `execvp` against `PATH`, so it is correct only when `PATH`
     * is where the file was found. Every other source is named by its absolute path or it
     * does not spawn.
     *
     * The bare name is preferred where it is available, because it is what the operating
     * system would run, symlink farms and wrapper shims included. `/snap/bin/ffmpeg` is a
     * link to `snap`, which works when executed under that name and does something else when
     * the link is resolved first.
     */
    public function isFoundByTheOperatingSystem(): bool
    {
        return $this === self::Path;
    }
}
