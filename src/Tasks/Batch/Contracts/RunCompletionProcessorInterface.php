<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Contracts;

use App\Core\ScriptTaskApi;

/**
 * Optional lifecycle hook for a processor that performs one action after every batch of
 * the current run has been reconciled.
 */
#[ScriptTaskApi("A task that sums up its run does so once, after the run's last batch.")]
interface RunCompletionProcessorInterface
{
    public function afterRun(): void;
}
