<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

/**
 * A SQLite connection that can be asked to hand its cached memory back.
 *
 * It is the companion to {@see SqlitePageCacheReporter}, which names the ceiling, and this
 * empties what has accumulated under it. It is its own port rather than a method on the
 * reporter because the two are opposites: reporting is free and happens on every widget
 * poll, and releasing throws away the work that makes folder queries fast and happens only
 * when something asks for it.
 *
 * It is declared in Core and implemented in the database layer for the reason the reporter
 * is: the memory tooling does not reach into `App\Library`.
 */
interface SqliteMemoryReleaser
{
    /**
     * Drops as much of this connection's cached memory as SQLite will let go, which is the
     * page cache above all, plus schema and statement scratch space.
     *
     * It returns false when the PRAGMA failed, and it does not report how much was freed.
     * SQLite reports nothing, and the only measurement available is the process's resident
     * set before and after, which is {@see MemoryReclaimer}'s job.
     */
    public function releaseCachedMemory(): bool;
}
