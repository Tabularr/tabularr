<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Core\Platform\HostPlatform;

/**
 * How much of the machine a command started by {@see CommandRunner} may take from everything
 * else on it, such as a media server's playback.
 *
 * Low gives way to every other process. On Linux and macOS the shell that becomes the command
 * lowers its own priority with `renice` to a niceness of 10 before it runs `exec`, so the command
 * keeps it, and on Linux it also asks `ionice` for best-effort level 7 when the machine has
 * `ionice`, so its reads wait behind every other process's. Each step that fails is skipped,
 * because a command at normal priority is better than no command. On Windows the runner gives
 * the command the below normal priority class as soon as it starts, through {@see WindowsPriority}.
 */
enum ProcessPriority
{
    case Normal;
    case Low;

    /** The niceness of a low priority command on Linux and macOS. */
    public const int NICENESS = 10;

    /** The best-effort level `ionice` gives a low priority command on Linux, 7 being the lowest. */
    public const int IO_LEVEL = 7;

    /**
     * The shell words that give the shell this priority before it runs `exec`, ending in a
     * space, or '' for Normal and on Windows.
     */
    public function shellWords(HostPlatform $platform): string
    {
        if ($this === self::Normal || $platform->isWindows()) {
            return '';
        }
        $words = 'renice -n ' . self::NICENESS . ' -p $$ >/dev/null 2>&1; ';
        if ($platform === HostPlatform::Linux) {
            $words .= 'command -v ionice >/dev/null 2>&1 && ionice -c 2 -n ' . self::IO_LEVEL . ' -p $$ >/dev/null 2>&1; ';
        }

        return $words;
    }
}
