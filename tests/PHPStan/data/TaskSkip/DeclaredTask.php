<?php

declare(strict_types=1);

namespace Tests\PHPStan\data\TaskSkip;

use App\Core\Models\Result;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;

class DeclaredTask extends AbstractBatchProcessor
{
    #[SkipReason(when: 'The file holds one track.')]
    private const string ONE_TRACK = 'The file holds one track';

    #[SkipReason(when: 'The track is in a language the run leaves alone.')]
    private const string LANGUAGE = 'Track {track} is {language}';

    public function processItem(TaskRunFile $taskRunFile): Result
    {
        if ($taskRunFile->getExtension() === 'a') {
            return ItemResult::unchanged(TaskSkip::of(self::ONE_TRACK));
        }
        $skip = TaskSkip::of(self::LANGUAGE, track: 3, language: 'French');
        if ($taskRunFile->getExtension() === 'b') {
            return ItemResult::skipped($skip);
        }
        if ($taskRunFile->getExtension() === 'c') {
            return Result::successWithObject(ProcessOutcome::skipped()->withReport($skip));
        }

        return $this->skippedItem(static::ONE_TRACK === '' ? $skip : TaskSkip::of(static::ONE_TRACK), 'Task');
    }
}
