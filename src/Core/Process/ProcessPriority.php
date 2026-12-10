<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Core\Platform\HostPlatform;

/**
 * How much of the machine a command started by {@see CommandRunner} may take from everything
 * else on it, such as a media server's playback.
 *
 * Low gives way to every other process, and it only ever lowers: a process that already runs
 * lower keeps its own priority. On Linux and macOS the shell that becomes the command reads its
 * own niceness and, when it is under 10, sets it to 10 with `renice` before it runs `exec`, so
 * the command keeps it. It sets the niceness by value, because `renice -n` adds to the niceness
 * on some systems and sets it on others, such as util-linux on Debian 13, where it would raise a
 * process at niceness 15 that runs as root to 10. On Linux it also asks `ionice` for best-effort
 * level 7 when the machine has `ionice`, so its reads wait behind every other process's, unless
 * the process is in the idle class already, which waits longer still and which best-effort would
 * raise. Each step that fails is skipped, because a command at normal priority is better than no
 * command. On Windows the runner starts the command with the below normal priority class, through
 * {@see WindowsPriority}.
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
        // The niceness from ps, or from /proc where ps is missing, as in a small container.
        $words = 'n=$( (ps -o ni= -p $$ || cut -d" " -f19 /proc/$$/stat) 2>/dev/null ); n=$(echo $n); case "$n" in ""|*[!0-9-]*) n=0;; esac; '
            . '[ "$n" -ge ' . self::NICENESS . ' ] || renice ' . self::NICENESS . ' -p $$ >/dev/null 2>&1; ';
        if ($platform === HostPlatform::Linux) {
            $words .= 'command -v ionice >/dev/null 2>&1 && case "$(ionice -p $$ 2>/dev/null)" in idle*) ;; *) ionice -c 2 -n ' . self::IO_LEVEL . ' -p $$ >/dev/null 2>&1;; esac; ';
        }

        return $words;
    }
}
