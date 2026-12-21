<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

/**
 * What a memory reading counted. The four are not interchangeable, and a total is only as
 * trustworthy as its weakest member, which {@see AppMemorySnapshot::$metric} records.
 *
 * {@see rank()} orders them by accuracy, with Pss first, then Footprint, Rss, and PhpArena.
 */
enum MemoryMetric: string
{
    /**
     * The proportional set size, from `/proc/<pid>/smaps_rollup`.
     *
     * It is the correct metric for a sum across processes. A page shared with other
     * processes, such as the PHP binary, libc or a copy-on-write heap, is divided by the
     * number of sharers, so adding two processes' PSS counts the shared pages once between
     * them.
     */
    case Pss = 'pss';

    /**
     * The physical footprint on macOS, from {@see MacOsProcessFootprint}, which is the figure
     * Activity Monitor shows as Memory.
     *
     * It counts what a process holds of its own, compressed and swapped pages included, and no
     * page of a file it shares with another process, so footprints can be added up as PSS can. It
     * ranks below PSS because a page of memory that two processes share counts in each.
     */
    case Footprint = 'footprint';

    /**
     * The resident set size, from `/proc/<pid>/status` VmRSS on Linux, `Win32_Process`'s
     * WorkingSetSize on Windows, and `ps` on macOS for a process whose footprint it refuses.
     *
     * Every resident page counts in full, so summing across processes double-counts whatever
     * they share, typically by the tens of MB the PHP binary and libc occupy in each process.
     * It is used when smaps_rollup is unreadable, which needs PTRACE_MODE_READ so a process
     * owned by another user falls back here, and it is the best Windows offers, because
     * nothing there reports a proportional set size.
     */
    case Rss = 'rss';

    /**
     * PHP's own `memory_get_usage(true)`, which is the emalloc arena of one PHP thread.
     *
     * It is the weakest of the four and the reason this enum exists. It excludes opcache,
     * extension allocations including SQLite's page cache, and the host process, and it
     * never shrinks once grown. It is reported only when no operating-system interface could
     * be read, neither `/proc` nor the Win32 process table, and it is never the metric in
     * production.
     */
    case PhpArena = 'php_arena';

    /** Higher is more accurate, and a snapshot reports the lowest rank it had to use. */
    public function rank(): int
    {
        return match ($this) {
            self::Pss       => 4,
            self::Footprint => 3,
            self::Rss       => 2,
            self::PhpArena  => 1,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Pss       => 'PSS (shared pages counted once)',
            self::Footprint => 'physical footprint (the figure Activity Monitor shows)',
            self::Rss       => 'RSS (shared pages counted per process)',
            self::PhpArena  => 'PHP arena (this process only)',
        };
    }

    /**
     * Why this reading may not be complete, or '' when it is trustworthy.
     *
     * It renders next to the total, so the number is not read as more precise than the way
     * it was obtained. The memory panel shows it as a hover, so it stays inside
     * {@see \App\Web\Presenters\HelpIcon::MAX_HOVER_LENGTH}, which MemoryMetricCopyTest
     * enforces here rather than in the view, where the walk sees a PHP call and no words.
     */
    public function caveat(): string
    {
        return match ($this) {
            self::Pss, self::Footprint => '',
            self::Rss                  => 'This total may be high because shared memory is counted once per process.',
            self::PhpArena             => 'This process only. The host process table could not be read, so nothing else can be measured.',
        };
    }
}
