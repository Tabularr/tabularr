<?php

declare(strict_types=1);

namespace Tests\PHPStan\data\TaskSkip;

use App\Core\Models\Result;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;

class BadConstructionTask extends AbstractBatchProcessor
{
    public const string UNDECLARED = 'No track';

    #[SkipReason(when: 'never')]
    private const string NO_PERIOD = 'The file holds {count}';

    #[SkipReason(when: 'The file is short.')]
    private const string LOWERCASE = 'the file is short.';

    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $text = $taskRunFile->getExtension();
        $skips = [
            TaskSkip::of($text),
            TaskSkip::of(DeclaredElsewhere::REASON),
            TaskSkip::of(self::UNDECLARED),
            TaskSkip::of(self::NO_PERIOD, count: 2),
            TaskSkip::of(self::LOWERCASE),
            TaskSkip::of(self::NO_PERIOD),
            TaskSkip::of(self::NO_PERIOD, count: 2, size: '1 GB'),
            TaskSkip::fromNotes(self::GENERAL, [new \App\Tasks\Batch\Results\SkipNote(TaskSkip::of(self::LOWERCASE), 'Track 1 is short.')]),
            TaskSkip::fromNotes(self::NOT_GENERAL, [new \App\Tasks\Batch\Results\SkipNote(TaskSkip::of(self::LOWERCASE), 'Track 1 is short.')]),
        ];

        return ItemResult::unchanged($skips[0]);
    }

    #[SkipReason(when: 'Every track was left, for different reasons.')]
    private const string GENERAL = '{count} tracks were left, for {reasons} different reasons';

    #[SkipReason(when: 'Every track was left.')]
    private const string NOT_GENERAL = 'No track can be converted';
}
