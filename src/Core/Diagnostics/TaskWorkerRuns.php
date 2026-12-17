<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

/**
 * What each task worker process is running, which the memory panel names in the worker's row.
 *
 * A worker drains the queue on one process, so the run its command line names is only the first
 * of the runs it takes, and the run it works on now is read from the run rows, whose
 * `worker_pid` names the process. The task engine answers it, because the diagnostics here know
 * processes and not runs.
 */
interface TaskWorkerRuns
{
    /**
     * The words after "Task worker:" for each of these task worker processes, by process ID:
     * "Library Scan (run #45934)" for a run whose task has a name, "run #45934" for one whose
     * task's name cannot be read, and "between runs" for a worker that holds no run that has not
     * ended, with a no-break space after "run" so a narrow row never splits the run's number from
     * it. A process the run rows could not be read for is left out, and its row names no run.
     *
     * A run's row names its worker once the worker has recorded itself, which on Windows happens
     * only after the worker has started, so until then a worker holds the run its command line
     * names, while that run has not ended and no other worker holds it.
     *
     * @param array<int, int> $workers The run each worker's command line names, by process ID, 0 for none.
     * @return array<int, string>
     */
    public function describe(array $workers): array;
}
