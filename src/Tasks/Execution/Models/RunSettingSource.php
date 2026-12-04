<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Models;

/**
 * Where a run's option value came from, one case per tier of the option precedence chain
 * that a person can name.
 *
 * The worker records the two tiers that can change after a run, Settings and Task, in
 * `job_settings`. The job row itself holds the Preset and Run values, because both
 * are frozen into it at launch. A value the job holds that equals its recorded default is
 * shown as that default, because the Run Task panel sends every field.
 */
enum RunSettingSource: string
{
    /** Settings → Tasks, or the engine baseline under it. */
    case Settings = 'settings';
    /** The task's own `#[Task]` default. */
    case Task = 'task';
    case Preset = 'preset';
    case Run = 'run';

    /** How the task monitor's Run Info panel names the tier, in a value's tooltip and legend. */
    public function label(): string
    {
        return match ($this) {
            self::Settings => 'Default',
            self::Task => 'Task default',
            self::Preset => 'From the preset',
            self::Run => 'Changed for this run',
        };
    }

    /** Whether the value differs from the default the run would otherwise have used. */
    public function isChange(): bool
    {
        return $this === self::Preset || $this === self::Run;
    }
}
