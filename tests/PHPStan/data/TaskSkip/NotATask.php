<?php

declare(strict_types=1);

namespace Tests\PHPStan\data\TaskSkip;

use App\Core\Models\Result;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;

final class NotATask
{
    #[SkipReason(when: 'Always.')]
    private const string REASON = 'Not a task';

    /** @return Result<ProcessOutcome> */
    public function reason(): Result
    {
        return ItemResult::unchanged(TaskSkip::of(self::REASON));
    }

    /** @return Result<ProcessOutcome> */
    public function helper(): Result
    {
        return ItemResult::skippedReason('a helper gave this');
    }
}
