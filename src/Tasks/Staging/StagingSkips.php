<?php

declare(strict_types=1);

namespace App\Tasks\Staging;

use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Manage\AcceptStagedOutput;

/**
 * Reads a task's staging skips for one run.
 *
 * A task that changes the files it is given also passes over a file whose output from another
 * task waits, because the changed original is a new file with a new row, so the waiting output
 * would be left with no original to replace, and its own rerun would stage a second output beside
 * it. Accept Staged Output is the one task that changes files and never passes over a waiting
 * output, because installing those outputs is its work.
 *
 * A read that fails leaves that half empty, so the run processes those files. The unique key
 * on `staged_outputs` still refuses a second staging of a file by one task, and a rejected file is only
 * worked on again, never lost. A run that replaces staged outputs, {@see StagedReplacement}, names
 * them, and their files are let through, because that run is there to stage them again.
 */
class StagingSkips
{
    public function __construct(
        private readonly StagedOutputRepository $stagedOutputs,
        private readonly DateFormatterFactory   $dateFormatters,
        private readonly ResultHandler          $resultHandler,
        private readonly TaskRegistry           $taskRegistry,
    ) {}

    /** @param list<int> $replacedStagedIds the staged rows this run replaces */
    public function forTask(string $taskKey, array $replacedStagedIds = []): StagingSkipSet
    {
        [$staged, $stagedByOtherTask] = $this->changesFiles($taskKey)
            ? $this->everyTasksOutput($taskKey)
            : [$this->ownOutput($taskKey), []];
        foreach ($this->replacedFileIds($taskKey, $replacedStagedIds) as $mediaFileId) {
            unset($staged[$mediaFileId]);
        }
        $rejectedResult = $this->stagedOutputs->rejectionsForTask($taskKey)->log($this->resultHandler, __METHOD__);

        $rejectedOn = [];
        if ($rejectedResult->isSuccess() && $rejectedResult->getValue() !== []) {
            $formatter = $this->dateFormatters->create();
            foreach ($rejectedResult->getValue() as $mediaFileId => $rejectedAt) {
                $rejectedOn[$mediaFileId] = $formatter->styled('date', DbClock::parse($rejectedAt) ?? 0);
            }
        }

        return new StagingSkipSet($staged, $rejectedOn, $stagedByOtherTask);
    }

    /**
     * Whether the task changes, renames, or moves the files it is given, as its `mutatesFiles`
     * declaration says, a script's included, and it is not the task that installs waiting outputs.
     */
    private function changesFiles(string $taskKey): bool
    {
        return $this->taskRegistry->get($taskKey)?->mutatesFiles() === true
            && $taskKey !== $this->taskRegistry->keyFor(AcceptStagedOutput::class);
    }

    /**
     * The files whose output from this task waits.
     *
     * @return array<int, true>
     */
    private function ownOutput(string $taskKey): array
    {
        $stagedResult = $this->stagedOutputs->stagedFileIdsForTask($taskKey)->log($this->resultHandler, __METHOD__);

        return $stagedResult->isSuccess() ? $stagedResult->getValue() : [];
    }

    /**
     * The files whose output from this task waits, and the name of the other task whose output
     * waits for each other file, read in one query. A file with both is this task's own, so its
     * rerun can still replace it.
     *
     * @return array{0: array<int, true>, 1: array<int, string>}
     */
    private function everyTasksOutput(string $taskKey): array
    {
        $read = $this->stagedOutputs->stagedTaskKeysByFile()->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return [[], []];
        }
        $own = [];
        $others = [];
        foreach ($read->getValue() as $mediaFileId => $taskKeys) {
            if (in_array($taskKey, $taskKeys, true)) {
                $own[$mediaFileId] = true;
                $other = array_values(array_diff($taskKeys, [$taskKey]))[0] ?? null;
                if ($other !== null) {
                    $others[$mediaFileId] = $this->taskRegistry->nameOf($other);
                }
                continue;
            }
            $others[$mediaFileId] = $this->taskRegistry->nameOf($taskKeys[0]);
        }

        return [$own, $others];
    }

    /**
     * The files of the replaced rows that belong to this task. A failed read lets none through,
     * so the run skips those files as staged and their outputs stay as they were.
     *
     * @param list<int> $replacedStagedIds
     * @return list<int>
     */
    private function replacedFileIds(string $taskKey, array $replacedStagedIds): array
    {
        if ($replacedStagedIds === []) {
            return [];
        }
        $rows = $this->stagedOutputs->findMany($replacedStagedIds)->log($this->resultHandler, __METHOD__);
        if ($rows->isFailure()) {
            return [];
        }
        $fileIds = [];
        foreach ($rows->getValue() as $row) {
            if ($row->taskKey === $taskKey) {
                $fileIds[] = $row->mediaFileId;
            }
        }

        return $fileIds;
    }
}
