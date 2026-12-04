<?php

declare(strict_types=1);

namespace App\Core\Process;

/**
 * Says whether a program ended by a fault of its own, which the same input gives again.
 *
 * A program another hand ended, or that the machine could not go on running, is not one: a kill,
 * a logoff, memory the system ran out of, or a read error on a share that went away.
 */
final class ToolCrash
{
    /** SIGILL, SIGABRT, SIGBUS on Linux and on macOS, SIGFPE, and SIGSEGV. A tool out of its memory limit aborts. */
    private const array SIGNALS = [4, 6, 7, 8, 10, 11];

    /**
     * An access violation, an illegal instruction, a division by zero, a stack overflow, a heap
     * corruption, and a stack buffer overrun.
     */
    private const array WINDOWS_STATUSES = [0xC0000005, 0xC000001D, 0xC0000094, 0xC00000FD, 0xC0000374, 0xC0000409];

    private function __construct() {}

    public static function is(?int $signal, ?int $exitCode, bool $windows): bool
    {
        return $windows
            ? $exitCode !== null && in_array($exitCode & 0xFFFFFFFF, self::WINDOWS_STATUSES, true)
            : $signal !== null && in_array($signal, self::SIGNALS, true);
    }
}
