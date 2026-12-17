<?php

declare(strict_types=1);

namespace App\Tasks\SubtitleApply;

use App\Core\Models\Result;
use App\Core\Utils\ListWords;
use App\Core\Utils\PathNormalizer;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;

/**
 * The reasons a task gives for a file a plan admission refuses, declared on the task.
 *
 * A task that takes a plan from Edit Subtitles uses this trait, so its manual page lists the
 * three refusals every plan admission can give. The admission answers with a
 * {@see PlanRefusal}, and {@see planSkip()} turns it into the file's result. A file that changed
 * since the dialog read it is named in its row, and a task that implements
 * {@see \App\Tasks\Batch\Contracts\ClosingNoteInterface} names it in the run's closing line too,
 * which the toast shows, with {@see changedFilesNote()}.
 */
trait SkipsFilesOffThePlan
{
    #[SkipReason(when: 'The run comes from Edit Subtitles, and its plan does not name the file.')]
    private const string PLAN_NOT_NAMED = 'Not named by the plan';

    #[SkipReason(when: 'The run comes from Edit Subtitles, and the file could not be read to compare it with what the preview read.', blocked: true)]
    private const string PLAN_UNREADABLE = 'Could not be read to compare with its preview';

    #[SkipReason(when: 'The run comes from Edit Subtitles, and the file\'s size or modification time is no longer what Edit Subtitles read.', blocked: true)]
    private const string PLAN_CHANGED = '{file} changed after Edit Subtitles read it, so it was left as it is. Open it in Edit Subtitles again';

    /** @var list<string> the file names of this run that changed after Edit Subtitles read them */
    private array $changedAfterTheRead = [];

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
            PlanRefusal::Changed    => TaskSkip::of(self::PLAN_CHANGED, file: PathNormalizer::baseName($realPath)),
        };
        if ($refusal === PlanRefusal::Changed) {
            $this->changedAfterTheRead[] = PathNormalizer::baseName($realPath);
        }

        return ItemResult::skippedFile($skip, $realPath)->withCategory($category);
    }

    /**
     * The skipped result for a file that changed after Edit Subtitles read it, asked again once
     * the task holds the file, or null while it is still what the dialog read. A task that leaves
     * the wait for a recently written file to this comparison asks it here too, because a program
     * may write the file between the first question and the claim.
     *
     * @return Result<ProcessOutcome>|null
     */
    private function changedOnceHeld(SubtitleFilePlanAdmission $admission, string $realPath, string $category): ?Result
    {
        $refusal = $admission->refusal($realPath);

        return $refusal === null ? null : $this->planSkip($refusal, $realPath, $category);
    }

    /** Forgets the changed files of the run before, because one worker runs a task for many jobs. */
    private function forgetChangedFiles(): void
    {
        $this->changedAfterTheRead = [];
    }

    /** The sentence of the run's closing line that names the files that changed, or '' for none. */
    private function changedFilesNote(): string
    {
        $names = $this->changedAfterTheRead;
        if ($names === []) {
            return '';
        }

        return count($names) === 1
            ? 'The file ' . $names[0] . ' changed after Edit Subtitles read it, so it was left as it is. Open it in Edit Subtitles again.'
            : 'The files ' . ListWords::bounded($names) . ' changed after Edit Subtitles read them, so they were left as they are. Open them in Edit Subtitles again.';
    }
}
