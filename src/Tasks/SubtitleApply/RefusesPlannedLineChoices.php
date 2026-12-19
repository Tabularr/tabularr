<?php

declare(strict_types=1);

namespace App\Tasks\SubtitleApply;

use App\Core\Models\Result;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;

/**
 * The reason a subtitle file task gives for a plan entry that carries Keep or Remove choices.
 *
 * Only Clean Subtitle Files applies cue choices. Another task that takes a
 * {@see \App\Tasks\Plans\SubtitleFilePlan} uses this trait and refuses such an entry rather
 * than run without the choices, after {@see SubtitleFilePlanAdmission::carriesLineChoices()}.
 */
trait RefusesPlannedLineChoices
{
    #[SkipReason(when: 'The run comes from *Edit Subtitles* with *Keep* or *Remove* choices for the file\'s cues, which only *Clean Subtitle Files* applies.', blocked: true)]
    private const string PLAN_LINE_CHOICES = 'Cue choices are not accepted by this task';

    /**
     * The skipped result for a file whose plan entry carries cue choices.
     *
     * @return Result<ProcessOutcome>
     */
    private function lineChoiceSkip(string $realPath, string $category): Result
    {
        return ItemResult::skippedFile(TaskSkip::of(self::PLAN_LINE_CHOICES), $realPath)->withCategory($category);
    }
}
