<?php

declare(strict_types=1);

namespace Tests\PHPStan\data\TaskSkip;

use App\Core\Models\Result;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;

class FreeTextTask extends AbstractBatchProcessor
{
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        if ($taskRunFile->getExtension() === 'a') {
            return ItemResult::unchanged('The file holds one track');
        }
        if ($taskRunFile->getExtension() === 'b') {
            return ItemResult::skippedFile('No track', $taskRunFile->getRealPath());
        }
        if ($taskRunFile->getExtension() === 'c') {
            return Result::successWithObject(ProcessOutcome::unchanged(FileReport::summary('All tracks kept')));
        }
        if ($taskRunFile->getExtension() === 'd') {
            return Result::successWithObject(ProcessOutcome::skipped()->withReport(FileReport::summary('Not an episode')));
        }

        return $this->skippedItem('MKV only', 'Task');
    }
}
