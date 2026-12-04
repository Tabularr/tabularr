<?php

declare(strict_types=1);

namespace App\Tasks\SubtitleApply;

use App\Core\Models\Result;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;

/**
 * The reasons a task gives for a file a plan admission refuses, declared on the task.
 *
 * A task that takes a plan from Edit Subtitles uses this trait, so its manual page lists the
 * three refusals every plan admission can give. The admission answers with a
 * {@see PlanRefusal}, and {@see planSkip()} turns it into the file's result.
 */
trait SkipsFilesOffThePlan
{
    #[SkipReason(when: 'The run comes from Edit Subtitles, and its plan does not name the file.')]
    private const string PLAN_NOT_NAMED = 'Not named by the plan';

    #[SkipReason(when: 'The run comes from Edit Subtitles, and the file could not be read to compare it with what the preview read.', blocked: true)]
    private const string PLAN_UNREADABLE = 'Could not be read to compare with its preview';

    #[SkipReason(when: 'The run comes from Edit Subtitles, and the file\'s size or modification time is no longer what the preview read.', blocked: true)]
    private const string PLAN_CHANGED = 'Changed after its preview';

    /**
     * The skipped result for a file the plan admission refused.
     *
     * @return Result<ProcessOutcome>
     */
    private function planSkip(PlanRefusal $refusal, string $realPath, string $category): Result
    {
        $skip = match ($refusal) {
            PlanRefusal::NotPlanned => TaskSkip::of(self::PLAN_NOT_NAMED),
            PlanRefusal::Unreadable => TaskSkip::of(self::PLAN_UNREADABLE),
            PlanRefusal::Changed    => TaskSkip::of(self::PLAN_CHANGED),
        };

        return ItemResult::skippedFile($skip, $realPath)->withCategory($category);
    }
}
