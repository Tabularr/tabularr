<?php

declare(strict_types=1);

namespace App\Core\Process;

/**
 * The singleton background processes that hold a leader lease.
 *
 * The backing values are the primary key of `process_leases` and a CHECK constraint there
 * validates them, so they are persisted vocabulary and renaming a case is a schema
 * migration.
 */
enum LeaseRole: string
{
    /**
     * The one always-on background process, {@see \App\Core\Background\BackgroundRunner}. It
     * enqueues due schedules and turns filesystem events into targeted scans, and exactly
     * one may run.
     *
     * It took over the `scheduler` and `watcher` roles in schema v67. A process still
     * holding one of those across the upgrade finds its role gone, so its next `claim()`
     * matches no row, reports the lease lost, and retires itself.
     */
    case Background = 'background';
}
