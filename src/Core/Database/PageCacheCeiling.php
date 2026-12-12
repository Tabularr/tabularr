<?php

declare(strict_types=1);

namespace App\Core\Database;

/**
 * A library connection whose page-cache ceiling a process can lower for the rest of its life.
 *
 * The ceiling a connection opens with is `library_cache_size_mb`, which is sized for the folder
 * view's working set. A process that never draws the folder view holds the cache it fills all the
 * same, because SQLite keeps every page it read until the ceiling is reached and gives none back
 * by itself. The background runner is such a process, so it lowers its own ceiling after the boot.
 */
interface PageCacheCeiling
{
    /**
     * Lowers this connection's page-cache ceiling to at most the given megabytes, frees the pages
     * cached above it, and keeps it across a reopen. A ceiling that is already lower stays as it is.
     *
     * It returns false when SQLite refused the change, and the connection then keeps the ceiling it had.
     */
    public function holdPageCacheTo(int $megabytes): bool;
}
