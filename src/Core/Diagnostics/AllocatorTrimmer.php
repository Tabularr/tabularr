<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

/**
 * Asks the process's C allocator to return freed but retained memory to the operating
 * system.
 *
 * `PRAGMA shrink_memory` hands SQLite's pages back to the allocator rather than to the
 * operating system. glibc keeps freed chunks inside its per-thread arenas until a whole
 * 64 MiB heap becomes free, which never happens in a live worker because cache pages
 * interleave with long-lived allocations. `malloc_trim(0)` walks every arena and gives the
 * free ranges inside them back to the kernel, fragmented or not.
 *
 * Measured on a Debian 13 lab guest with the reference library, 2026-11-12: after 40 distinct
 * table filters the web process held 143.7 MB anonymous, and one release with the trim
 * dropped it to 77.8 MB. Without the trim the same release freed 0 B.
 */
interface AllocatorTrimmer
{
    /**
     * Attempts the trim.
     *
     * @return bool|null True when the allocator reports memory was returned to the operating
     *   system, false when it reports there was nothing to return, and null when no trim
     *   could be attempted here. {@see gap()} says why.
     */
    public function trim(): ?bool;

    /** Why no trim can run in this process, or null when one can. */
    public function gap(): ?AllocatorTrimGap;
}
