<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

use App\Core\Diagnostics\TaskWorkerRuns;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\TaskRegistry;

/**
 * Names the run each task worker process holds, from the run rows, for the memory panel's
 * worker rows. The task's name comes from the run's task key, so a retired task keeps the name
 * its key was issued to, and a key no task ever had leaves the run's number alone.
 */
final readonly class TaskWorkerRunNames implements TaskWorkerRuns
{
    public function __construct(
        private TaskJobRepository $taskJobRepository,
        private TaskRegistry $taskRegistry,
        private ResultHandler $resultHandler,
    ) {}

    #[\Override]
    public function describe(array $pids): array
    {
        if ($pids === []) {
            return [];
        }
        $runs = $this->taskJobRepository->liveRunsByWorker()->log($this->resultHandler, __METHOD__);
        if ($runs->isFailure()) {
            return [];
        }
        $byWorker = $runs->getValue();

        $descriptions = [];
        foreach ($pids as $pid) {
            $run = $byWorker[$pid] ?? null;
            if ($run === null) {
                $descriptions[$pid] = 'between runs';
                continue;
            }
            $name = $this->taskRegistry->labelFor($run['taskKey']);
            $descriptions[$pid] = $name === '' ? 'run #' . $run['id'] : $name . ' (run #' . $run['id'] . ')';
        }

        return $descriptions;
    }
}
