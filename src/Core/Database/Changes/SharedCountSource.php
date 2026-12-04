<?php

declare(strict_types=1);

namespace App\Core\Database\Changes;

/**
 * A class whose counts every page shows through {@see SharedCounts}, and which can read them again
 * for {@see SharedCountRefresher}, so the process that wrote the tables a count reads counts it
 * again before it finishes, and no page has to.
 */
interface SharedCountSource
{
    /**
     * Reads each count this class keeps in {@see SharedCounts} the way a page reads it, so the
     * refresher, which runs this while {@see SharedCounts::refreshing()} holds, counts again each
     * value a write left stale and stores it.
     */
    public function refreshSharedCounts(): void;
}
