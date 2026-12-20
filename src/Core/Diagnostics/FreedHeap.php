<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

/**
 * Gives the heap that one very large request freed back to the operating system.
 *
 * PHP keeps each 2 MB block it emptied for its next allocation and gives blocks back when a request
 * ends its script, which a FrankenPHP worker never does. The Undo of a move of 50,000 files left a
 * web worker with 142 MB of heap for the 29 MB in use, and the run's own task worker then
 * started beside it, which on a server with 1 GB of memory ran the server out of it.
 *
 * Only PHP's empty blocks go. SQLite's page cache, which makes the next visit to a folder fast, stays
 * until {@see MemoryReclaimer} is asked.
 */
final class FreedHeap
{
    /**
     * How much of the heap must be empty. Drawing a full page of the Task Dashboard leaves 20 MB, and
     * giving that back after each request would make the next one take it again.
     */
    public const int WORTH_GIVING_BACK_BYTES = 33_554_432;

    /** Gives the empty blocks back when they are worth it, and returns the bytes given back. */
    public static function giveBack(): int
    {
        if (memory_get_usage(true) - memory_get_usage() < self::WORTH_GIVING_BACK_BYTES) {
            return 0;
        }

        return gc_mem_caches();
    }
}
