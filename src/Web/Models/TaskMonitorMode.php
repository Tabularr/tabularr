<?php

declare(strict_types=1);

namespace App\Web\Models;

/**
 * Which body the task monitor opens with for a given job.
 *
 * They answer two different questions rather than skinning one panel.
 *
 *  - Files answers "what happened to each of my files?" from per-file history rows, which
 *    exist only once the work has touched something, so the panel is a record of the past.
 *  - Stages answers "where is this up to, and is it still going?" from a checklist
 *    declared before the run starts, so every step is on screen from the first second,
 *    including the ones not yet reached.
 *
 * A library scan only ever prompts the second question.
 */
enum TaskMonitorMode: string
{
    case Files = 'files';
    case Stages = 'stages';

    /** Tooltip for the enabled Monitor button. */
    public function buttonTitle(): string
    {
        return match ($this) {
            self::Files  => 'Monitor per-file progress',
            self::Stages => 'Monitor this run\'s stages',
        };
    }
}
