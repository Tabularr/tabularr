<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

use App\Core\Database\Changes\RunningWriters;
use App\Core\Utils\ResultHandler;
use Override;

/**
 * Says whether a task run is running, for {@see \App\Core\Database\Changes\SharedCounts}, because
 * the worker of every task run counts the stored values again as its task ends, see
 * {@see \App\Tasks\Execution\TaskWorkerService}.
 */
final readonly class RunningTaskRuns implements RunningWriters
{
    public function __construct(
        private TaskJobRepository $jobs,
        private ResultHandler $resultHandler,
    ) {}

    #[Override]
    public function anyRunning(): bool
    {
        $running = $this->jobs->hasRunningRun()->log($this->resultHandler, __METHOD__);

        return $running->isFailure() || $running->getValue();
    }
}
