<?php

declare(strict_types=1);

namespace App\Core\Background;

/**
 * A {@see BackgroundDuty} that can ask the background runner to recycle at the end of the pass,
 * through the same recycle the memory and uptime caps use, which starts the successor, hands it
 * the lease, and exits.
 *
 * A duty never ends the process itself, because its neighbors would go down with it mid-pass, so
 * it names its reason here and {@see BackgroundRunner} recycles once every duty of the pass has
 * run and the events are flushed. {@see \App\Scheduling\RunnerMemoryReleaseDuty} asks when the
 * runner is idle and holds noticeably more memory than when it started.
 */
interface DutyThatRecyclesTheRunner
{
    /** Why the runner should recycle after this pass, for its log line, or null to go on. */
    public function recycleReason(): ?string;
}
