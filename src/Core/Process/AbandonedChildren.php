<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Config\SettingsRegistry;
use App\Core\Platform\HostPlatform;

/**
 * Ends a child process without waiting on it, and reaps it later so it never stays a zombie.
 *
 * A child waiting in the kernel on a share that stopped answering may not end when it is
 * killed. `proc_close()` then waits for it with no limit, and dropping the handle while it
 * runs leaves a zombie once it does end, for as long as this process lives. A child that has
 * not ended within a short grace is held here instead, and each later {@see reap()} closes the
 * ones that have ended since. A child still held when this process exits passes to init.
 *
 * Windows keeps no zombie and its `proc_close()` waits for the child's handles, which a child
 * terminated inside an SMB call closes only once that call returns. A Windows child is
 * therefore released unwaited.
 *
 * The list is per process, because the children it holds are this process's own.
 */
final class AbandonedChildren
{
    /** How often the grace asks whether the child has ended, in microseconds. */
    private const int POLL_MICROSECONDS = 10_000;

    /** @var list<resource> Killed POSIX children not yet reaped. */
    private static array $held = [];

    /**
     * Kills `$process` and closes it if it ends within the grace, or holds it for a later
     * {@see reap()}. Returns whether it ended within the grace.
     *
     * A Windows child reads as exited as soon as it is terminated, and closes its handles a
     * moment later, or only once an SMB call it was inside returns. Its `$output` pipe reaching
     * its end is when its handles are closed, so a file it held can be deleted, and
     * `proc_close()` then returns at once. Without `$output` a Windows child is released at once.
     *
     * @param resource $process From `proc_open()`.
     * @param resource|null $output A non-blocking pipe the child writes to, read here until its end.
     */
    public static function end($process, int $signal = 9, $output = null): bool
    {
        @proc_terminate($process, $signal);
        $windows = HostPlatform::current() === HostPlatform::Windows;
        $deadline = hrtime(true) + (int) (SettingsRegistry::CHILD_END_GRACE_SECONDS * 1e9);
        while (true) {
            if (!self::running($process)) {
                if (!$windows) {
                    @proc_close($process);

                    return true;
                }
                if ($output === null) {
                    return true;
                }
                if (self::reachedEnd($output)) {
                    @proc_close($process);

                    return true;
                }
            }
            if (hrtime(true) >= $deadline) {
                break;
            }
            usleep(self::POLL_MICROSECONDS);
        }
        self::hold($process);

        return false;
    }

    /**
     * Whether a pipe has reached its end, reading and dropping what is left in it.
     *
     * @param resource $output
     */
    private static function reachedEnd($output): bool
    {
        if (!is_resource($output)) {
            return true;
        }
        $chunk = @fread($output, 65536);

        return $chunk === false || ($chunk === '' && feof($output));
    }

    /**
     * Holds a child that was already killed and has not ended, so a later {@see reap()} closes
     * it. A Windows child is released unwaited.
     *
     * @param resource $process From `proc_open()`.
     */
    public static function hold($process): void
    {
        if (HostPlatform::current() === HostPlatform::Windows) {
            return;
        }
        self::$held[] = $process;
    }

    /** Closes each held child that has ended, and returns how many are still running. */
    public static function reap(): int
    {
        $running = [];
        foreach (self::$held as $process) {
            if (self::running($process)) {
                $running[] = $process;
            } else {
                @proc_close($process);
            }
        }
        self::$held = $running;

        return count(self::$held);
    }

    /**
     * Whether the child still runs. `proc_get_status()` reaps a child that has ended, so a
     * later `proc_close()` returns at once.
     *
     * @param resource $process
     */
    private static function running($process): bool
    {
        if (!is_resource($process)) {
            return false;
        }
        $status = @proc_get_status($process);

        return $status['running'];
    }
}
