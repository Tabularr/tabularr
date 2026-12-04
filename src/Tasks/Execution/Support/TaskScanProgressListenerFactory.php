<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Support;

/**
 * Builds the per-job {@see TaskScanProgressListener}.
 *
 * The listener is bound to one running job's {@see TaskProgressReporter}, which exists only
 * for the duration of that job's `execute()`. It is therefore built per run here rather
 * than injected, which is what NoNewOfInjectableClassRule allows for.
 */
final class TaskScanProgressListenerFactory
{
    public function create(TaskProgressReporter $reporter, ?string $currentPath = null): TaskScanProgressListener
    {
        return new TaskScanProgressListener($reporter, $currentPath);
    }
}
