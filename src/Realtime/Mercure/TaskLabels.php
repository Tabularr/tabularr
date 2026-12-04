<?php

declare(strict_types=1);

namespace App\Realtime\Mercure;

/**
 * The label and icon of a task, by key, which every task progress event carries for the browser.
 * {@see \App\Tasks\Execution\TaskRegistry} implements it, and the kernel binds it.
 */
interface TaskLabels
{
    /** The task's label, or an empty string when no task has the key. */
    public function labelFor(string $taskKey): string;

    /** The class of the task's solid Font Awesome icon, or an empty string when no task has the key. */
    public function iconFor(string $taskKey): string;
}
