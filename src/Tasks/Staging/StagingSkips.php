<?php

declare(strict_types=1);

namespace App\Tasks\Staging;

use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;

/**
 * Reads a task's staging skips for one run.
 *
 * A read that fails leaves that half empty, so the run processes those files. The unique key
 * on `staged_outputs` still refuses a second staging of a file, and a rejected file is only
 * worked on again, never lost. A run that replaces staged outputs, {@see StagedReplacement}, names
 * them, and their files are let through, because that run is there to stage them again.
 */
class StagingSkips
{
    public function __construct(
        private readonly StagedOutputRepository $stagedOutputs,
        private readonly DateFormatterFactory   $dateFormatters,
        private readonly ResultHandler          $resultHandler,
    ) {}

    /** @param list<int> $replacedStagedIds the staged rows this run replaces */
    public function forTask(string $taskKey, array $replacedStagedIds = []): StagingSkipSet
    {
        $stagedResult = $this->stagedOutputs->stagedFileIdsForTask($taskKey)->log($this->resultHandler, __METHOD__);
        $staged = $stagedResult->isSuccess() ? $stagedResult->getValue() : [];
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

        return new StagingSkipSet($staged, $rejectedOn);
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
