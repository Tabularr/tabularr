<?php

declare(strict_types=1);

namespace App\Core\Background;

use App\Core\Models\Result;

/**
 * One unit of always-on background work hosted by {@see BackgroundRunner}.
 *
 * The app hosts scheduling, connection monitoring and filesystem watching here. A paced
 * probe is the same shape of resident work as a schedule tick, and none of them justifies a
 * PHP process of its own.
 *
 * A duty owns its cadence and its resources. It does not own the process: no lease, no
 * recycle, no exit. Those belong to the host, which is what lets the duties share one
 * process without any of them being able to end it.
 */
interface BackgroundDuty
{
    /** A stable short name for log lines, such as 'scheduling'. */
    public function name(): string;

    /**
     * Runs one pass.
     *
     * A duty returns promptly, because the host is single-threaded and time spent here is
     * time another duty is not running. Blocking briefly paces the loop, as the watch duty
     * does by waiting about 1 s on its inotify pipe. Doing real work here does not, which is
     * why scheduling and watching enqueue rather than execute, and why connection monitoring
     * probes one service per pass.
     *
     * @return Result<null> A failure is reported and never fatal. The host logs it and
     *         keeps going, so one duty's failure does not stop another's.
     */
    public function tick(): Result;

    /**
     * How long the host may sleep before this duty wants its next tick.
     *
     * Zero means the duty already paced itself by blocking, and the host comes straight
     * back. The host sleeps the smallest answer across all duties, so a dormant duty can
     * name a long backoff without slowing the others.
     */
    public function secondsUntilNextTick(): int;

    /**
     * Releases anything the duty holds, before the process exits or recycles.
     *
     * Every planned exit path calls it. It is safe to call when the duty never started
     * anything, and safe to call twice.
     */
    public function shutdown(): void;
}
