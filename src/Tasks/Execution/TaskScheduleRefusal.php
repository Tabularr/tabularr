<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Tasks\Contracts\ScheduleOptionGuard;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskPreset;

/**
 * Why a person's own schedule cannot run a task with its presets, or null when it can.
 *
 * The task's own answer comes first, from {@see TaskDefinition::scheduleRefusal()}, and then
 * the options a {@see ScheduleOptionGuard} refuses, read from the task's defaults with the
 * schedule's presets over them as {@see TaskLaunchOptions} resolves them for a launch: the
 * first preset for most tasks, and every recipe of the chain, as `track_recipes`, for Edit
 * Tracks. The options a schedule holds itself, which a settings import writes, are read over
 * its presets, because the launch reads them over the presets too. The Schedules page asks it
 * before a save and the scheduler before a run, so a preset edited after the save is still
 * caught.
 */
final class TaskScheduleRefusal
{
    /**
     * @param list<TaskPreset> $presets
     * @param array<array-key, mixed> $scheduleOptions The options the schedule holds itself.
     */
    public static function of(TaskDefinition $definition, array $presets, array $scheduleOptions = []): ?string
    {
        $refusal = $definition->scheduleRefusal();
        if ($refusal !== null) {
            return $refusal;
        }

        return self::ofOptions($definition, $presets, $scheduleOptions);
    }

    /**
     * The refusal of the options alone, for a task whose own answer allows a schedule.
     *
     * @param list<TaskPreset> $presets
     * @param array<array-key, mixed> $scheduleOptions The options the schedule holds itself.
     */
    public static function ofOptions(TaskDefinition $definition, array $presets, array $scheduleOptions = []): ?string
    {
        $class = $definition->getClassName();
        if (!is_subclass_of($class, ScheduleOptionGuard::class)) {
            return null;
        }
        $options = [];
        foreach ($definition->getDefaultOptions() as $key => $value) {
            if (is_string($key)) {
                $options[$key] = $value;
            }
        }
        $own = [];
        foreach ($scheduleOptions as $key => $value) {
            if (is_string($key)) {
                $own[$key] = $value;
            }
        }
        foreach (TaskLaunchOptions::resolve($definition, $presets, $own)->options as $key => $value) {
            $options[$key] = $value;
        }

        return $class::scheduleOptionRefusal($options);
    }

    /**
     * The keys of the schedule's own options to leave out so its task runs on the schedule, or
     * an empty list when it runs with all of them or when its presets alone are refused. A settings
     * import leaves them out, because the Schedules page shows no option of a schedule itself, so a
     * person could neither see nor change one. A key is left out when leaving it out changes the
     * refusal, and the keys are tried in turn until the refusal goes, which it does at the latest
     * when no own option is left, because the presets alone run.
     *
     * @param list<TaskPreset> $presets
     * @param array<array-key, mixed> $scheduleOptions The options the schedule holds itself.
     * @return list<string>
     */
    public static function ownOptionsToLeaveOut(TaskDefinition $definition, array $presets, array $scheduleOptions): array
    {
        $refusal = self::ofOptions($definition, $presets, $scheduleOptions);
        if ($refusal === null || self::ofOptions($definition, $presets) !== null) {
            return [];
        }
        $kept = $scheduleOptions;
        $leftOut = [];
        while ($refusal !== null) {
            $cause = null;
            foreach (array_keys($kept) as $key) {
                $without = $kept;
                unset($without[$key]);
                if (self::ofOptions($definition, $presets, $without) !== $refusal) {
                    $cause = $key;
                    break;
                }
            }
            if ($cause === null) {
                // No single option changes the answer, so the refusal comes of several together,
                // and leaving out all that are left gives the presets alone, which run.
                return [...$leftOut, ...array_map(strval(...), array_keys($kept))];
            }
            $leftOut[] = (string) $cause;
            unset($kept[$cause]);
            $refusal = self::ofOptions($definition, $presets, $kept);
        }

        return $leftOut;
    }

    /** Whether the task refuses one of its options on a schedule, so a caller reads the presets only then. */
    public static function guardsOptions(TaskDefinition $definition): bool
    {
        return is_subclass_of($definition->getClassName(), ScheduleOptionGuard::class);
    }
}
