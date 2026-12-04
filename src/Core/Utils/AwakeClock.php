<?php

declare(strict_types=1);

namespace App\Core\Utils;

use App\Core\Platform\HostPlatform;

/**
 * The seconds this machine has been awake since it started, which a run's time limits are measured
 * on: {@see \App\Tasks\Execution\TaskDeadline}, its backstop, the command timeouts, and the grace of
 * a starting worker.
 *
 * Every process of the machine reads the same clock, so one process may compare a reading another
 * stored. A clock set forward or back moves it not at all, and neither does the machine's sleep.
 * `hrtime()` stands still through a sleep on Linux and macOS. On Windows it counts the sleep, 121 s
 * over a hibernation of 120 s, so the unbiased interrupt time is read there instead. A reading is
 * never compared with one of `hrtime()` or of {@see SystemMonotonicClock}.
 */
final class AwakeClock implements MonotonicClock
{
    /** The kernel binding, false where it cannot be loaded, null before the first read. */
    private static \FFI|false|null $kernel = null;

    /** A reusable buffer for the reading. */
    private static ?\FFI\CData $ticks = null;

    public function now(): float
    {
        return self::read();
    }

    /** The reading, for a static utility. */
    public static function read(): float
    {
        return self::unbiasedSeconds() ?? hrtime(true) / 1_000_000_000;
    }

    /** Windows' time awake, or null on another host or where FFI cannot reach the call. */
    private static function unbiasedSeconds(): ?float
    {
        $kernel = self::kernel();
        if ($kernel === null || self::$ticks === null) {
            return null;
        }
        // @phpstan-ignore method.notFound (bound dynamically by the cdef in kernel())
        $kernel->QueryUnbiasedInterruptTimePrecise(\FFI::addr(self::$ticks));

        // @phpstan-ignore property.notFound (a scalar FFI\CData exposes its value as cdata)
        return Cast::toInt(self::$ticks->cdata) / 10_000_000;
    }

    /** The binding, made once per process, because FFI is a property of the process. */
    private static function kernel(): ?\FFI
    {
        if (self::$kernel !== null) {
            return self::$kernel === false ? null : self::$kernel;
        }

        self::$kernel = false;
        if (!HostPlatform::current()->isWindows() || !extension_loaded('ffi') || !class_exists(\FFI::class)) {
            return null;
        }

        try {
            $kernel = @\FFI::cdef('void QueryUnbiasedInterruptTimePrecise(unsigned long long *lpUnbiasedInterruptTimePrecise);', 'kernelbase.dll');
            self::$ticks = $kernel->new('unsigned long long');
            self::$kernel = $kernel;
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            // A process whose FFI cannot reach the call reads hrtime(), which only counts sleep.
            return null;
        }

        return self::$kernel;
    }
}
