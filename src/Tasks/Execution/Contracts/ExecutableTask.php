<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Contracts;

use App\Core\Models\Result;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Models\TaskRunSummary;
use App\Tasks\Execution\Support\TaskProgressReporter;

interface ExecutableTask
{
    /** @return Result<null> */
    public function validate(TaskExecutionContext $context): Result;

    /**
     * The payload is the run's {@see TaskOutcome}. A batch task returns the finalizer's
     * {@see TaskRunSummary}, and a system task returns a {@see SystemTaskOutcome} carrying
     * its closing sentence. TaskWorkerService reads both the terminal status and the message
     * the dashboard shows off it, and emits the run's one terminal progress event, so a task
     * must not emit that event itself.
     *
     * A payload-less Result still works, and the worker falls back to 'completed' with
     * generic wording, but it costs the user the one sentence that says what the run did.
     *
     * @return Result<TaskOutcome|null>
     */
    public function execute(TaskExecutionContext $context, TaskProgressReporter $reporter): Result;
}
