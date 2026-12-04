<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Config\Config;
use App\Core\Files\NfoWriteGate;
use App\Tasks\Contracts\WritesNfoFiles;
use App\Tasks\Execution\Models\TaskDefinition;

/**
 * The refusal of a task that writes NFO files while Allow Tabularr to Write NFO Files is off, asked before
 * a job exists, as {@see TaskToolPreflight} is.
 *
 * Every launch door asks it: {@see TaskHandler::launch()} for Run Task, a schedule, a trigger, a retry,
 * and the API, and {@see \App\Tasks\Cli\CliTaskRunner} for `bin/run.php`. Run Task shows the same sentence
 * on the task's tile, so a person reads it before pressing Run. A job queued while the switch was on is
 * refused by the task itself when it starts, and each write by {@see NfoWriteGate}.
 */
final class TaskNfoPreflight
{
    /** The sentence that refuses this task, or null when it may run. */
    public static function refusal(TaskDefinition $definition, Config $config): ?string
    {
        if (!is_a($definition->getClassName(), WritesNfoFiles::class, true) || NfoWriteGate::isOpen($config)) {
            return null;
        }

        return NfoWriteGate::taskRefusal($definition->getLabel());
    }
}
