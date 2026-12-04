<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Contracts;

/**
 * Optional lifecycle hook for a processor that performs one action after every batch of
 * the current run has been reconciled.
 */
interface RunCompletionProcessorInterface
{
    public function afterRun(): void;
}
