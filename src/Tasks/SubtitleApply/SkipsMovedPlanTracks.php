<?php

declare(strict_types=1);

namespace App\Tasks\SubtitleApply;

use App\Core\Models\Result;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;

/**
 * The reason a video subtitle task gives when a planned track moved after its preview.
 *
 * A task that takes a {@see \App\Tasks\Plans\VideoSubtitlePlan} uses this trait beside
 * {@see SkipsFilesOffThePlan}, and calls {@see trackMovedSkip()} when
 * {@see VideoSubtitlePlanAdmission::tracksMoved()} answers true.
 */
trait SkipsMovedPlanTracks
{
    #[SkipReason(when: 'The run comes from *Edit Subtitles*, and a track it planned is no longer at the position, or no longer carries the ID, its preview read.', blocked: true)]
    private const string PLAN_TRACK_MOVED = 'A planned track is no longer where its preview found it';

    /**
     * The skipped result for a video whose planned track moved.
     *
     * @return Result<ProcessOutcome>
     */
    private function trackMovedSkip(string $realPath, string $category): Result
    {
        return ItemResult::skippedFile(TaskSkip::of(self::PLAN_TRACK_MOVED), $realPath)->withCategory($category);
    }
}
