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
 * worked on again, never lost.
 */
class StagingSkips
{
    public function __construct(
        private readonly StagedOutputRepository $stagedOutputs,
        private readonly DateFormatterFactory   $dateFormatters,
        private readonly ResultHandler          $resultHandler,
    ) {}

    public function forTask(string $taskKey): StagingSkipSet
    {
        $stagedResult = $this->stagedOutputs->stagedFileIdsForTask($taskKey)->log($this->resultHandler, __METHOD__);
        $rejectedResult = $this->stagedOutputs->rejectionsForTask($taskKey)->log($this->resultHandler, __METHOD__);

        $rejectedOn = [];
        if ($rejectedResult->isSuccess() && $rejectedResult->getValue() !== []) {
            $formatter = $this->dateFormatters->create();
            foreach ($rejectedResult->getValue() as $mediaFileId => $rejectedAt) {
                $rejectedOn[$mediaFileId] = $formatter->styled('date', DbClock::parse($rejectedAt) ?? 0);
            }
        }

        return new StagingSkipSet(
            $stagedResult->isSuccess() ? $stagedResult->getValue() : [],
            $rejectedOn,
        );
    }
}
