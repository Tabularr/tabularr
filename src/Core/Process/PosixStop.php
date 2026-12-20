<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Core\Utils\MonotonicClock;
use App\Core\Utils\SystemMonotonicClock;

/**
 * Ends a process on Linux and macOS, and waits only as long as the process takes to end.
 *
 * Every wait asks whether the process still runs after one millisecond, then after two, and so on
 * up to ten, so a process that ends at once costs about a millisecond. No wait passes
 * {@see self::GRACE_SECONDS}, because a request waits for it.
 */
final class PosixStop
{
    /** How long a process may take to end after a signal. */
    public const float GRACE_SECONDS = 0.2;

    private const int SIGTERM = 15;
    private const int SIGKILL = 9;

    private const int FIRST_PAUSE_MICROSECONDS = 1000;
    private const int LONGEST_PAUSE_MICROSECONDS = 10000;

    /**
     * Asks the process to end with SIGTERM, and ends it with SIGKILL, which no process can refuse,
     * when it still runs after the grace.
     *
     * @param \Closure(int): mixed $signal Sends the process this signal.
     * @param \Closure(): bool $isRunning Whether the process still runs. A process that has ended
     *        and waits for its parent to collect it, which `kill(pid, 0)` finds, runs no more.
     * @return bool Whether the process was seen to end.
     */
    public static function end(\Closure $signal, \Closure $isRunning, MonotonicClock $clock = new SystemMonotonicClock()): bool
    {
        $signal(self::SIGTERM);

        return self::endsInTime($isRunning, $clock) || self::kill($signal, $isRunning, $clock);
    }

    /**
     * Ends the process with SIGKILL at once, for a process whose output nobody wants any more.
     *
     * @param \Closure(int): mixed $signal
     * @param \Closure(): bool $isRunning
     * @return bool Whether the process was seen to end.
     */
    public static function kill(\Closure $signal, \Closure $isRunning, MonotonicClock $clock = new SystemMonotonicClock()): bool
    {
        $signal(self::SIGKILL);

        return self::endsInTime($isRunning, $clock);
    }

    /** @param \Closure(): bool $isRunning */
    private static function endsInTime(\Closure $isRunning, MonotonicClock $clock): bool
    {
        $deadline = $clock->now() + self::GRACE_SECONDS;
        $pause = self::FIRST_PAUSE_MICROSECONDS;
        while ($isRunning()) {
            if ($clock->now() >= $deadline) {
                return false;
            }
            usleep($pause);
            $pause = min($pause * 2, self::LONGEST_PAUSE_MICROSECONDS);
        }

        return true;
    }
}
