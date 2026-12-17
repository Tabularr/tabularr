<?php

declare(strict_types=1);

namespace App\Tasks\SubtitleApply;

use App\MediaProcessing\Subtitles\Cues\CueHolds;
use App\MediaProcessing\Subtitles\Cues\EditedCue;
use App\MediaProcessing\Subtitles\Inventory\ExternalSubtitleReader;
use App\Tasks\Plans\SubtitleFileEntry;
use App\Tasks\Plans\SubtitleFilePlan;
use App\Tasks\Plans\TaskPlanRegistry;

/**
 * Decides whether an external-file task processes a file of the current job.
 *
 * A job without a {@see SubtitleFilePlan} admits every file, so a Task Picker run behaves as
 * it always has. A plan run admits only a file the plan names whose size and modification
 * time still equal the fingerprint the user approved. The task turns a refusal into its own
 * declared reason through {@see SkipsFilesOffThePlan}.
 */
final readonly class SubtitleFilePlanAdmission
{
    public function __construct(
        private TaskPlanRegistry       $registry,
        private ExternalSubtitleReader $reader,
    ) {}

    /** Whether the current job carries a subtitle file plan. */
    public function isPlanRun(): bool
    {
        return $this->registry->getPlan() instanceof SubtitleFilePlan;
    }

    /** Why the task may not process this file, or null when it may. */
    public function refusal(string $realPath): ?PlanRefusal
    {
        if (!$this->isPlanRun()) {
            return null;
        }

        $entry = $this->registry->entryForPath($realPath);
        if (!$entry instanceof SubtitleFileEntry) {
            return PlanRefusal::NotPlanned;
        }

        $live = $this->reader->fingerprint($realPath);
        if ($live->isFailure()) {
            return PlanRefusal::Unreadable;
        }

        return $live->getValue()->equals($entry->fingerprint()) ? null : PlanRefusal::Changed;
    }

    /**
     * Whether the plan carries Keep or Remove choices for this file. A task with no per-line
     * choice refuses such a file through {@see RefusesPlannedLineChoices} rather than apply
     * the plan without them.
     */
    public function carriesLineChoices(string $realPath): bool
    {
        return $this->lineOverrides($realPath) !== [];
    }

    /**
     * The Keep and Remove choices the plan carries for this file, empty outside a plan run.
     *
     * @return array<string, 'keep'|'remove'>
     */
    public function lineOverrides(string $realPath): array
    {
        $entry = $this->registry->entryForPath($realPath);

        return $this->isPlanRun() && $entry instanceof SubtitleFileEntry ? $entry->lineOverrides : [];
    }

    /** The cues of this file a person edited or kept out of a fix, empty outside a plan run. */
    public function holds(string $realPath): CueHolds
    {
        $entry = $this->registry->entryForPath($realPath);

        return $this->isPlanRun() && $entry instanceof SubtitleFileEntry ? $entry->holds() : new CueHolds();
    }

    /**
     * The whole cue list a person left in the Edit step for the subtitle, empty outside a plan run.
     *
     * @return list<EditedCue>
     */
    public function editedCues(string $realPath): array
    {
        $entry = $this->registry->entryForPath($realPath);

        return $this->isPlanRun() && $entry instanceof SubtitleFileEntry ? $entry->editedCues : [];
    }
}
