<?php

declare(strict_types=1);

namespace App\Tasks\SubtitleApply;

use App\MediaProcessing\Subtitles\Cues\EditedCue;
use App\MediaProcessing\Subtitles\Inventory\ExternalSubtitleReader;
use App\MediaProcessing\Subtitles\PlannedTracks;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\Plans\VideoSubtitleEntry;
use App\Tasks\Plans\VideoSubtitlePlan;

/**
 * Decides which embedded tracks a video task changes in the video of the current item.
 *
 * A job without a {@see VideoSubtitlePlan} changes the tracks its own options select, so a
 * Task Picker run behaves as it always has. A plan run admits only a video the plan names
 * whose size and modification time still equal the stored values the user saw, and only
 * while every planned track still sits at its stream order with its unique id. It then
 * changes the planned tracks and no other. The task turns a refusal into its own declared
 * reason through {@see SkipsFilesOffThePlan} and {@see SkipsMovedPlanTracks}.
 */
final readonly class VideoSubtitlePlanAdmission
{
    public function __construct(
        private TaskPlanRegistry       $registry,
        private ExternalSubtitleReader $reader,
    ) {}

    /** Whether the current job carries a video subtitle plan. */
    public function isPlanRun(): bool
    {
        return $this->registry->getPlan() instanceof VideoSubtitlePlan;
    }

    /**
     * Why the task may not change this video, or null when it may go on. A live stat is
     * compared with the fingerprint the plan carries before anything reads the video.
     */
    public function refusal(string $realPath): ?PlanRefusal
    {
        if (!$this->isPlanRun()) {
            return null;
        }

        $entry = $this->entry($realPath);
        if ($entry === null) {
            return PlanRefusal::NotPlanned;
        }

        clearstatcache(true, $realPath);
        $live = $this->reader->fingerprint($realPath);
        if ($live->isFailure()) {
            return PlanRefusal::Unreadable;
        }

        return $live->getValue()->equals($entry->fingerprint()) ? null : PlanRefusal::Changed;
    }

    /**
     * Whether a planned track is missing from the video's tracks or carries another unique
     * id. Outside a plan run, and while every planned track is where the plan says, it is not.
     */
    public function tracksMoved(string $realPath, SubtitleTrackCollection $tracks): bool
    {
        $entry = $this->isPlanRun() ? $this->entry($realPath) : null;
        if ($entry === null) {
            return false;
        }

        $byStreamOrder = [];
        foreach ($tracks as $track) {
            /** @var SubtitleTrack $track */
            $streamOrder = $track->getStreamOrder();
            if ($streamOrder !== null) {
                $byStreamOrder[$streamOrder] = $track;
            }
        }

        foreach ($entry->tracks as $planned) {
            $track = $byStreamOrder[$planned->streamOrder] ?? null;
            if ($track === null
                || $planned->uniqueId !== null && $track->getUid() !== '' && $track->getUid() !== $planned->uniqueId) {
                return true;
            }
        }

        return false;
    }

    /** The tracks the plan names in this video, or null outside a plan run. */
    public function plannedTracks(string $realPath): ?PlannedTracks
    {
        $entry = $this->isPlanRun() ? $this->entry($realPath) : null;
        if ($entry === null) {
            return null;
        }

        $overrides = [];
        $holds = [];
        foreach ($entry->tracks as $track) {
            $overrides[$track->streamOrder] = $track->lineOverrides;
            $holds[$track->streamOrder] = $track->holds();
        }

        return new PlannedTracks($overrides, $holds);
    }

    /**
     * The cue list a person left in the Edit step for each track of this video, by its stream order,
     * empty outside a plan run.
     *
     * @return array<int, list<EditedCue>>
     */
    public function editedCues(string $realPath): array
    {
        $cues = [];
        foreach (($this->isPlanRun() ? $this->entry($realPath) : null)->tracks ?? [] as $track) {
            if ($track->editedCues !== []) {
                $cues[$track->streamOrder] = $track->editedCues;
            }
        }

        return $cues;
    }

    private function entry(string $realPath): ?VideoSubtitleEntry
    {
        $entry = $this->registry->entryForPath($realPath);

        return $entry instanceof VideoSubtitleEntry ? $entry : null;
    }
}
