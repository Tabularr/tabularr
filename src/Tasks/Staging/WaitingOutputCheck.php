<?php

declare(strict_types=1);

namespace App\Tasks\Staging;

use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Restore\WaitingOutputs;
use App\Tasks\Execution\TaskRegistry;

/**
 * Says why a restore must leave an original alone while an output made from it waits in Staged
 * Files. The restored file would take the original's place as a new file with a new row, so the
 * waiting output would have no original to replace and Accept would refuse it. A run of a task
 * that changes files passes over such a file through {@see StagingSkips}, and this is the same
 * answer for the restores that change an original outside a task run.
 *
 * A read that fails lets the restore go ahead, as a failed read lets a task run's files through.
 */
class WaitingOutputCheck implements WaitingOutputs
{
    /** The refusal, with the name of the task whose output waits. */
    public const string REFUSAL = 'The output of %s is waiting in ' . NameMark::OPEN . 'Staged Files' . NameMark::CLOSE . ' for this file, so accept or reject it first. Nothing was restored.';

    public function __construct(
        private readonly StagedOutputRepository $stagedOutputs,
        private readonly TaskRegistry           $taskRegistry,
        private readonly ResultHandler          $resultHandler,
    ) {}

    /** Why the original at this path must stay as it is, or null when no output waits for it. */
    #[\Override]
    public function refusalFor(string $path): ?string
    {
        $read = $this->stagedOutputs->taskKeysWaitingAt($path)->log($this->resultHandler, __METHOD__);
        $taskKey = $read->isSuccess() ? ($read->getValue()[0] ?? null) : null;

        return $taskKey === null ? null : sprintf(self::REFUSAL, $this->taskRegistry->nameOf($taskKey));
    }
}
