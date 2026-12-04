<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

/**
 * A SQLite connection that can report the size of the page cache it was configured with.
 *
 * It is a port declared in Core and implemented by the database layer. The memory breakdown
 * names the largest configurable allocation the app makes, and
 * {@see \App\Core\Diagnostics\MemoryCompositionProbe} does not reach into `App\Library` to
 * get it. The composition root binds the two.
 *
 * The number is per connection. Every FrankenPHP worker builds its own container and
 * therefore its own connection, so the process pays it once per worker.
 */
interface SqlitePageCacheReporter
{
    /**
     * The connection's configured page-cache ceiling in bytes, or null when it could not be
     * read. It is never a measurement of how full that cache is, because SQLite exposes no
     * such figure through PHP's driver.
     */
    public function pageCacheCeilingBytes(): ?int;

    /** A short identifier for the connection, such as the database filename. */
    public function pageCacheLabel(): string;
}
