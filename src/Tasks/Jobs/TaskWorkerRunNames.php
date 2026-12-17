<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

use App\Core\Diagnostics\TaskWorkerRuns;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\TaskRegistry;

/**
 * Names the run each task worker process holds, from the run rows, for the memory panel's
 * worker rows. The task's name comes from the run's task key, so a retired task keeps the name
 * its key was issued to, a script switched off while its run goes on keeps its own, and a key no
 * task or script ever had leaves the run's number alone.
 */
final readonly class TaskWorkerRunNames implements TaskWorkerRuns
{
    public function __construct(
        private TaskJobRepository $taskJobRepository,
        private TaskRegistry $taskRegistry,
        private ResultHandler $resultHandler,
    ) {}

    #[\Override]
    public function describe(array $workers): array
    {
        if ($workers === []) {
            return [];
        }
        $runs = $this->taskJobRepository->liveRuns()->log($this->resultHandler, __METHOD__);
        if ($runs->isFailure()) {
            return [];
        }
        // A worker holds one such run at a time, and when two rows name one process ID the newer
        // run wins, because an older row's process ID can only be one the system has given out
        // again. A run whose row names no worker yet is held by the worker its command line names.
        $byWorker = [];
        $unrecorded = [];
        foreach ($runs->getValue() as $run) {
            if ($run['workerPid'] > 0) {
                $byWorker[$run['workerPid']] = $run;
            } else {
                $unrecorded[$run['id']] = $run;
            }
        }

        $descriptions = [];
        foreach ($workers as $pid => $commandLineRun) {
            $runRow = $byWorker[$pid] ?? $unrecorded[$commandLineRun] ?? null;
            if ($runRow === null) {
                $descriptions[$pid] = 'between runs';
                continue;
            }
            // A no-break space keeps "run #45934" on one line when the panel's narrow row wraps a
            // long task name.
            $number = "run\u{00A0}#" . $runRow['id'];
            $name = $this->nameOf($runRow['taskKey']);
            $descriptions[$pid] = $name === '' ? $number : $name . ' (' . $number . ')';
        }

        return $descriptions;
    }

    /**
     * The task's name, a retired task's marked as retired, or the name of a person's script that
     * was switched off or removed while its run goes on, as the task history names it, and an
     * empty string for a key that neither a task nor a script ever had.
     */
    private function nameOf(string $taskKey): string
    {
        $name = $this->taskRegistry->labelFor($taskKey);
        if ($name !== '') {
            return $name;
        }
        foreach ($this->taskRegistry->declaredScripts() as $definition) {
            if ($definition->getKey() === $taskKey) {
                return $definition->getLabel();
            }
        }

        return '';
    }
}
