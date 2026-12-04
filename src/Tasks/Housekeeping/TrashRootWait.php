<?php

declare(strict_types=1);

namespace App\Tasks\Housekeeping;

use App\Core\Files\PathAnswerWait;
use App\Core\Logging\LogCategory;
use App\Library\Cleanup\TrashLocations;

/**
 * Holds a housekeeping run until the folders its trash lives in answer, and puts the folder
 * it waits for on the run's line. {@see PathAnswerWait} does the waiting.
 *
 * Clean Up Tabularr Data and Measure Directories name no target, because they walk the app's own
 * folders, so the background runner has no folder to ask about while their worker waits.
 * They ask here before the trash steps instead. A trash on a share that stops answering
 * during the walk leaves the worker held in the walk, which the runner cannot name.
 */
final class TrashRootWait
{
    private const string LOG_CATEGORY = self::class;

    public function __construct(
        private readonly PathAnswerWait $wait,
        private readonly TrashLocations $trashLocations,
    ) {}

    /**
     * Returns once every folder holding a trash answers, and returns whether it had to wait.
     *
     * @param \Closure(string): void $onMessage Receives the waiting line each time it reads differently.
     */
    public function await(\Closure $onMessage): bool
    {
        $folders = $this->trashLocations->foldersHoldingTrash();
        if ($folders === []) {
            return false;
        }

        return $this->wait->await($folders, 'trash step', $onMessage, LogCategory::forClass(self::LOG_CATEGORY));
    }
}
