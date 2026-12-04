<?php

declare(strict_types=1);

namespace Tests\PHPStan\data\TaskSkip;

use App\Core\Models\Result;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;

trait DeclaresSharedSkips
{
    #[SkipReason(when: 'A service shared by many tasks refused the file.')]
    private const string SHARED = 'Refused by the shared service';

    #[SkipReason(when: 'A service shared by many tasks counted the file.')]
    private const string SHARED_COUNT = 'Counted {count} times';

    /** @return Result<ProcessOutcome> */
    private function sharedSkip(bool $counted): Result
    {
        return $counted
            ? ItemResult::unchanged(TaskSkip::of(self::SHARED_COUNT))
            : ItemResult::unchanged(TaskSkip::of(self::SHARED));
    }
}
