<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Contracts;

use App\Core\Models\Result;

/**
 * Optional hook for a plan-driven processor whose launch left the plan to the start of the run,
 * as a delayed Edit Tracks trigger does, so the run plans the files as they are once their wait
 * is over rather than as they were when the call arrived.
 *
 * The run asks it only when its job carries no plan. A no-op answer means the job asked for no
 * plan at the start, and the run goes on as one without a plan. A failure stops the run with its
 * message, which the task log and the Tasks page show, because nobody waits for the launch's
 * answer by then.
 */
interface PlansAtRunStartInterface
{
    /**
     * @param array<string, mixed> $options The run's options as the job holds them.
     * @param list<string> $targetPaths The paths the launch named.
     * @param bool $runsAgain Whether a schedule, a trigger, or an API call started the run, which runs
     *     again over the same files.
     * @return Result<array<string, mixed>|null> The plan, or a no-op with no value when the job asked for none.
     */
    public function planAtRunStart(array $options, array $targetPaths, bool $runsAgain): Result;
}
