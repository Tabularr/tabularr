<?php

declare(strict_types=1);

namespace App\Tasks\Naming;

/**
 * What made a name Tabularr built from a task's label, stored in the `name_kind` column of
 * `task_presets`, `schedules`, and `triggers`. A name a person gave stores no kind.
 */
enum GeneratedNameKind: string
{
    /** `Default - <label>`, a preset that code from before 2026-07-11 saved for each task. */
    case Default = 'default';

    /** `Schedule - <label> - <stamp>`, a preset shape the earlier task renames followed. */
    case Schedule = 'schedule';

    /** `Preset - <label> - <stamp>`, a preset saved with no name in Run Task or the preset dialog. */
    case Preset = 'preset';

    /** `<label>`, a schedule the scheduler seeds for a system task. */
    case Task = 'task';

    /** `<source>: <label>`, numbered from 2, the name the trigger wizard offers. */
    case Trigger = 'trigger';

    /** The text before the label in a preset's name of this kind, or '' for the other kinds. */
    public function presetPrefix(): string
    {
        return match ($this) {
            self::Default  => 'Default - ',
            self::Schedule => 'Schedule - ',
            self::Preset   => 'Preset - ',
            self::Task, self::Trigger => '',
        };
    }
}
