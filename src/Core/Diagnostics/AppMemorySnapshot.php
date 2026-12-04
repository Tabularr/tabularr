<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

/**
 * What the whole app is using across every one of its processes.
 *
 * A single PHP process's `memory_get_usage()` is not the app's memory. In production the web
 * tier runs four FrankenPHP workers inside one OS process, while task workers and the
 * background runner are separate processes with their own ceilings, and the task workers are
 * the ones that use gigabytes. A per-process number reports whichever of those answered the
 * request, which is why {@see \App\Core\Diagnostics\AppMemoryProbe} builds this.
 *
 * `$metric` is the weakest reading that went into `$totalBytes`, so a caller can state how
 * the number was obtained rather than implying more precision than the operating system gave
 * up. See {@see MemoryMetric}.
 *
 * The external tools the app shells out to, such as ffmpeg, mkvmerge and mediainfo, are not
 * counted. They are real memory on the box and they are not the app's PHP heap, and folding a
 * transcode's working set into this total would bury the PHP growth the widget exposes.
 */
final readonly class AppMemorySnapshot
{
    /**
     * @param list<ProcessMemory> $processes Measured processes, web tier first, then
     *                                       descending by size.
     * @param int|null $ceilingBytes How much memory everything above is allowed to add up
     *        to, from {@see HostResources::effectiveMemoryBytes()}, which is the cgroup's cap
     *        where there is one and the host's RAM where there is not. It is null on a
     *        platform that cannot answer, such as Windows, and the widget then shows the
     *        total alone.
     *
     *        It belongs on the snapshot rather than being fetched beside it, because the
     *        total means little without it. 1.6 GB across 5 processes is unremarkable on a
     *        server and fatal in a 2 GB container, and the panel has no other way to tell the
     *        reader which they are looking at.
     */
    public function __construct(
        public int          $totalBytes,
        public array        $processes,
        public MemoryMetric $metric,
        public ?int         $ceilingBytes = null,
    ) {}

    /** The measuring process's own row, which is the one whose memory_limit is knowable. */
    public function web(): ?ProcessMemory
    {
        foreach ($this->processes as $process) {
            if ($process->role === ProcessRole::Web) {
                return $process;
            }
        }

        return null;
    }

    /** How many processes are behind the total, for the summary line. */
    public function processCount(): int
    {
        return count($this->processes);
    }
}
