<?php

declare(strict_types=1);

namespace App\Core\Database\Changes;

/**
 * Whether a process that counts the stored values again before it finishes is at work now, so
 * {@see SharedCounts} can tell a stale value that such a process will soon count again from one
 * that nobody will, such as one a run left when it was stopped partway.
 */
interface RunningWriters
{
    /** Whether a task run is running now, which is true also when the read failed, so a page shows the stored value. */
    public function anyRunning(): bool;
}
