<?php

declare(strict_types=1);

namespace App\Tasks\Triggers;

use App\Tasks\Contracts\TriggerOptionGuard;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\TaskLaunchOptions;
use App\Tasks\Execution\TaskRegistry;

/**
 * Why a trigger stays off because its task can no longer be started by a trigger, which the
 * Triggers list shows on its row, a request to the trigger is ignored with, and turning the
 * trigger on is refused with.
 *
 * A trigger a person saved for such a task, as one of Retime Subtitle Files saved before that
 * task said it needs a person's judgment of each file, is never deleted, because a person made
 * it. It stays in the list turned off, and the person can change its task or delete it.
 *
 * A task a trigger may start can still refuse one of its options, as a {@see TriggerOptionGuard}
 * says, and {@see ofOptions()} gives that sentence. Such a trigger stays on, because the person
 * mends it by changing its preset, and each call to it starts nothing until then.
 * See docs/TASK_ENGINE.md "Starting a task from a trigger".
 */
final class TriggerTaskRefusal
{
    /** What the sentence of a trigger that stays off ends with. */
    private const string STAYS_OFF = ' The trigger stays off, and you can change its task or delete it.';

    /** What the sentence of a refused change of a trigger's task ends with, because nothing was stored. */
    private const string KEEPS_TASK = ' The trigger keeps its task.';

    /**
     * The sentence for a trigger of this task, or an empty string when a trigger may start it.
     * Only a task another app may start answers whether a trigger may start it, so a task that
     * no longer exists, or one no other app may start, gets no sentence here, because the list
     * and the launch refuse those on their own.
     */
    public static function turnedOffReason(?TaskDefinition $definition): string
    {
        $refusal = $definition !== null && $definition->startsFromAnotherApp() ? $definition->triggerRefusal() : null;
        if ($refusal === null) {
            return '';
        }

        return $refusal . self::STAYS_OFF;
    }

    /**
     * The sentence for a trigger of the task with this key: a task this version removed is no
     * longer a task, so the trigger stays off rather than failing at each request, and any
     * other task answers as {@see turnedOffReason()} does. A key no task ever had gets no
     * sentence, because the launch refuses it with its own.
     */
    public static function forTask(TaskRegistry $taskRegistry, string $taskKey): string
    {
        $refusal = self::refusal($taskRegistry, $taskKey);

        return $refusal === '' ? '' : $refusal . self::STAYS_OFF;
    }

    /**
     * The sentence for a refused change of a trigger that is on to the task with this key. The
     * change is not stored, so the sentence ends with the trigger keeping its task rather than
     * with the trigger staying off, which is the end of {@see forTask()}.
     */
    public static function forNewTask(TaskRegistry $taskRegistry, string $taskKey): string
    {
        $refusal = self::refusal($taskRegistry, $taskKey);

        return $refusal === '' ? '' : $refusal . self::KEEPS_TASK;
    }

    /** Why a trigger may not start the task with this key, without the sentence's end, or an empty string. */
    private static function refusal(TaskRegistry $taskRegistry, string $taskKey): string
    {
        if ($taskRegistry->isRetired($taskKey)) {
            return $taskRegistry->retiredRefusal($taskKey) ?? '';
        }
        $definition = $taskRegistry->get($taskKey);

        return $definition !== null && $definition->startsFromAnotherApp() ? ($definition->triggerRefusal() ?? '') : '';
    }

    /** Whether the task refuses one of its options on a trigger, so a caller reads the presets only then. */
    public static function guardsOptions(?TaskDefinition $definition): bool
    {
        return $definition !== null && is_subclass_of($definition->getClassName(), TriggerOptionGuard::class);
    }

    /**
     * The sentence for a trigger whose presets set an option its task refuses on a trigger, or
     * an empty string when the task refuses none of them. The options are the task's defaults
     * with the presets over them as {@see TaskLaunchOptions} resolves them for a launch: the
     * first preset for most tasks, and every recipe of the chain, as `track_recipes`, for Edit
     * Tracks.
     *
     * @param list<TaskPreset> $presets in the order they apply
     */
    public static function ofOptions(TaskDefinition $definition, array $presets): string
    {
        $class = $definition->getClassName();
        if (!is_subclass_of($class, TriggerOptionGuard::class)) {
            return '';
        }
        $options = [];
        foreach ($definition->getDefaultOptions() as $key => $value) {
            if (is_string($key)) {
                $options[$key] = $value;
            }
        }
        foreach (TaskLaunchOptions::resolve($definition, $presets)->options as $key => $value) {
            $options[$key] = $value;
        }

        return $class::triggerOptionRefusal($options) ?? '';
    }
}
