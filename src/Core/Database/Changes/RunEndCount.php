<?php

declare(strict_types=1);

namespace App\Core\Database\Changes;

/**
 * A count that pages read from a store of their own, such as the Folder view's count of its
 * default view, which a task run counts again as it ends, through
 * {@see SharedCountRefresher::refreshAfterRun()}, so the first page after a scan that added files
 * reads it rather than counting it. A web request never runs it, because a count such as this one
 * takes too long to add to a person's own action.
 */
interface RunEndCount
{
    /**
     * Counts the value again and stores it when a write left it stale, and costs a read of the
     * store alone when it is still current.
     */
    public function countAfterRun(): void;
}
