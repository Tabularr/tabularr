<?php

declare(strict_types=1);

namespace App\Tasks\Contracts;

/**
 * A task that is safe to run on a schedule under its defaults, but that one of its options
 * makes change the same files again on every run, as Replace Existing Output Files does for
 * Extract Subtitles.
 *
 * A schedule of such a task whose options set that option is refused when it is saved and
 * skipped when it comes due, so the task stays offered on the Schedules page with the option
 * a person would regret refused. Run Task never asks, because a person who runs the task once
 * chose that run, and a trigger asks its own {@see TriggerOptionGuard}, which refuses only the
 * options whose second run changes the video again. See docs/TASK_ENGINE.md "Scheduling a task".
 */
interface ScheduleOptionGuard
{
    /**
     * Why a schedule cannot run the task with these options, as a whole sentence that names the
     * task and the option, or null when it can.
     *
     * @param array<string, mixed> $options The task's defaults with the schedule's preset over them.
     */
    public static function scheduleOptionRefusal(array $options): ?string;
}
