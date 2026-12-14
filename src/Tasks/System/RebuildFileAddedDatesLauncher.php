<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Models\Result;
use App\Library\Statistics\FileAddedDatesOwed;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;

/**
 * Queues {@see RebuildFileAddedDatesSystemTask} when the files of a media server turned on or off,
 * or deleted, wait for their File Added date, and queues nothing otherwise.
 *
 * The save bracket of the settings pages, a restore, and a settings import call it before they
 * queue Rebuild Title Metadata over the waiting titles, so the dating stands first in the queue.
 * The queue folds a repeat into the run already waiting, so a second toggle before the run starts
 * queues nothing more. A person made the change, so the launch goes through
 * {@see TaskHandler::launchNow()}, which starts at once a run that {@see ConnectionUseOwedDuty} queued
 * for after the startup wait, rather than leave the files waiting until that wait ends.
 */
class RebuildFileAddedDatesLauncher
{
    public function __construct(
        private readonly FileAddedDatesOwed $fileDates,
        private readonly TaskHandler $taskHandler,
        private readonly TaskRegistry $taskRegistry,
    ) {}

    /**
     * Queues the run when any file waits for its date.
     *
     * @return Result<mixed> the launch's own result, or a no-op, which the caller logs
     */
    public function launchWhenOwed(): Result
    {
        $owed = $this->fileDates->anyOwed();
        if ($owed->isFailure()) {
            return $owed;
        }
        if (!$owed->getValue()) {
            return Result::noOp('No file is waiting for its File Added date.');
        }

        return $this->taskHandler->launchNow([
            'task_key'       => $this->taskRegistry->keyFor(RebuildFileAddedDatesSystemTask::class),
            'target_paths'   => [],
            'trigger_source' => 'auto',
        ]);
    }
}
