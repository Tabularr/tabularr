<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

/**
 * Gives cached memory back to the operating system, on demand.
 *
 * Under FrankenPHP worker mode the process never dies, so every cache in it is permanent by
 * default. The SQLite page cache fills to the working set on the first heavy folder query
 * and stays there for the life of the deployment, which is the intended trade and what makes
 * the second visit to a folder fast. It leaves no way to hand the memory back short of
 * restarting the service.
 *
 * This is that way, and in a worker it is manual. There is no timer, because a worker runs PHP
 * only while it is serving a request, so an idle rule could fire only on the request that ends
 * the idle period, dropping the cache at the moment someone started browsing again. The
 * trigger comes from outside. The background runner, which does run between requests, calls
 * it itself once it has been idle, through {@see \App\Scheduling\RunnerMemoryReleaseDuty}. There is no automatic call after an expensive request either,
 * for the same reason in miniature: the request most likely to have filled the cache is the
 * one whose results the next request is most likely to reuse.
 *
 * It reaches one worker. Each FrankenPHP worker is an independent interpreter with its own
 * container and its own SQLite connection, and an HTTP request lands on whichever worker is
 * free, so releasing on a `worker num 2` deployment means calling this twice, and even then
 * the router may pick the same worker twice.
 */
final class MemoryReclaimer
{
    public function __construct(
        private readonly SqliteMemoryReleaser $sqliteMemoryReleaser,
        private readonly ProcessMemoryReader  $processMemoryReader,
        private readonly AllocatorTrimmer     $allocatorTrimmer,
    ) {}

    public function reclaim(): MemoryReclaimResult
    {
        $before = $this->processMemoryReader->readSelf();

        // The order is measured. SQLite's release hands pages to the C allocator, and
        // glibc keeps them inside fragmented worker arenas, so on a production server every
        // release reported 0 B until malloc_trim ran. Everything frees into the allocator
        // first, SQLite and then PHP's cycle collector, and only then does the allocator
        // give the accumulated free space back to the operating system, so one trim covers
        // everything above it.
        $sqliteReleased = $this->sqliteMemoryReleaser->releaseCachedMemory();
        $cycles = gc_collect_cycles();
        // PHP's allocator keeps each 2 MB block it emptied for its next allocation, and only
        // this call gives those back, which 64 MB of freed strings measured as 48 MB held
        // before it and 4 MB after it on PHP 8.5.
        gc_mem_caches();
        $trimmed = $this->allocatorTrimmer->trim();

        $after = $this->processMemoryReader->readSelf();

        return new MemoryReclaimResult(
            $before['bytes'] ?? null,
            $after['bytes'] ?? null,
            // Both readings come from the same source in the same process, so one metric
            // describes the pair. The later one is used, because it is the reading a caller
            // quotes.
            $after['metric'] ?? $before['metric'] ?? null,
            $sqliteReleased,
            $cycles,
            $trimmed,
            $trimmed === null ? $this->allocatorTrimmer->gap() : null,
        );
    }
}
