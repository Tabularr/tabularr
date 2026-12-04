<?php

declare(strict_types=1);

namespace App\Scheduling;

use App\Scheduling\Models\Schedule;
use App\Tasks\Execution\TaskRegistry;

/**
 * Why a schedule never runs because its task is retired, or an empty sentence when it can.
 *
 * The scheduler passes over such a schedule without a launch, which would fail on every
 * occurrence, and the Schedules page shows the sentence on its row. The schedule stays, as a
 * thing a person made, until that person deletes it.
 */
final class RemovedTaskSchedules
{
    public function __construct(
        private readonly TaskRegistry $taskRegistry,
    ) {}

    public function reasonFor(Schedule $schedule): string
    {
        if (!$this->taskRegistry->isRetired($schedule->taskKey)) {
            return '';
        }

        return 'Will not run: ' . $this->taskRegistry->retiredName($schedule->taskKey) . ' is no longer a task.';
    }

    /**
     * @param list<Schedule> $schedules
     * @return array<int, string> Schedule id to its sentence, for the schedules that never run.
     */
    public function reasons(array $schedules): array
    {
        $reasons = [];
        foreach ($schedules as $schedule) {
            $reason = $this->reasonFor($schedule);
            if ($reason !== '') {
                $reasons[$schedule->id] = $reason;
            }
        }

        return $reasons;
    }
}
