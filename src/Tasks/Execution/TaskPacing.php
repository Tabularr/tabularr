<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Tasks\Batch\Models\ProcessState;

/** Sleeps between started files, outside their clocks and within the run budget. */
class TaskPacing
{
    /** @param \Closure(float): void $sleep */
    public function __construct(
        private readonly ProcessState $state,
        private readonly TaskDeadline $deadline,
        private readonly \Closure $sleep,
    ) {}

    /** The first started item gets no delay, including across batch boundaries. */
    public function beforeItem(int $delaySeconds): void
    {
        if (!$this->state->hasStartedItem()) {
            $this->state->markItemStarted();
            return;
        }
        $seconds = min(max(0, $delaySeconds), $this->deadline->runSecondsLeft() ?? INF);
        if ($seconds > 0.0) {
            ($this->sleep)((float) $seconds);
        }
    }
}
