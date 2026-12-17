<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

/**
 * One process's memory reading, which is a row of {@see AppMemorySnapshot}.
 *
 * `$limitBytes` is known only for the measuring process. The app's child processes are
 * spawned without a `-d memory_limit` and set their ceiling at runtime, in
 * {@see \App\Tasks\Execution\WorkerMemoryLimit}, which leaves no trace an outside observer
 * can read. A null limit means the value is not knowable from here rather than unlimited.
 * `$arenaBytes` is the same, because a process's emalloc arena is readable only from inside
 * it.
 *
 * `memory_limit` and `$bytes` measure different things and are never divided by one another.
 * `$bytes` is what the operating system reports as resident: the PHP arena plus OPcache's
 * shared memory, SQLite's page cache, the FrankenPHP and Go runtime, and the mapped
 * executable and shared libraries. `memory_limit` bounds the first of those alone, which is
 * PHP's own per-thread allocator. Comparing them reported a healthy 256 MB install as 230%
 * of its limit.
 */
final readonly class ProcessMemory
{
    public function __construct(
        public int           $pid,
        public ProcessRole   $role,
        /** A qualifier shown after the role, such as the run a task worker holds. Empty when there is none. */
        public string        $detail,
        public int           $bytes,
        public MemoryMetric  $metric,
        public ?int          $limitBytes = null,
        /** This thread's emalloc arena, which is the quantity `memory_limit` bounds. */
        public ?int          $arenaBytes = null,
        /** The arena's high-water mark, which on a long-lived worker is the peak since it started. */
        public ?int          $arenaPeakBytes = null,
    ) {}

    /** The same reading with another qualifier after the role. */
    public function withDetail(string $detail): self
    {
        return new self($this->pid, $this->role, $detail, $this->bytes, $this->metric, $this->limitBytes, $this->arenaBytes, $this->arenaPeakBytes);
    }

    /**
     * How close this thread has come to its `memory_limit`, as a percentage.
     *
     * It reads the peak arena rather than the current one, because the limit is enforced at
     * the moment of allocation, so the high-water mark says whether a request came near
     * failing. Current usage on an idle worker says nothing.
     */
    public function arenaPeakPercentOfLimit(): ?float
    {
        if ($this->limitBytes === null || $this->limitBytes <= 0 || $this->arenaPeakBytes === null) {
            return null;
        }

        return round($this->arenaPeakBytes / $this->limitBytes * 100, 1);
    }
}
