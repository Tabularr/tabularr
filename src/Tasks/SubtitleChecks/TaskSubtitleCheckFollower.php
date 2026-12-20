<?php

declare(strict_types=1);

namespace App\Tasks\SubtitleChecks;

use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Checks\NewSubtitlesNotifier;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSource;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use App\MediaProcessing\Subtitles\Checks\VideoRewrite;
use App\Tasks\Batch\Results\MediaMutationFact;
use App\Tasks\Batch\Results\MediaMutationKind;
use App\Tasks\Triggers\Trigger;

/**
 * Carries or drops the subtitle checks of the files a task's batch changed, from the mutation
 * facts {@see \App\Tasks\Batch\Processors\OutputFileReconciler} recorded, so each rule is applied
 * where the task wrote the file, before a scan can find it.
 *
 * A new version of a video or a subtitle file follows {@see TaskSubtitleTiming}. A file a task
 * moved or renamed keeps its row, a subtitle a task added joins the New Subtitles page, a
 * video split into parts puts its subtitles back on the list, and a part's subtitle cut from the
 * multi-episode subtitle takes that subtitle's row. A file another task made, which
 * Accept Staged Output installs, follows the task that made it. Every step is best effort, so a
 * failure is logged and never stops the task. A batch that changed a file the New Subtitles page
 * holds a subtitle of, or a file of the same media item, tells the open pages once, after its last
 * fact, because a file it trashed or rewrote can change what waits. See docs/SUBTITLE_MANAGER.md "Subtitle checks".
 */
class TaskSubtitleCheckFollower
{
    /** The item value Accept Staged Output sets to the class of the task that made what it installs. */
    public const string MADE_BY_ITEM_KEY = '__subtitle_checks_made_by';

    /** The tasks whose added subtitles came from a track inside the video. */
    private const array EXTRACTIONS = ['ExtractSubtitles'];

    /** The tasks whose added subtitles a person uploaded. */
    private const array UPLOADS = ['UploadSubtitles', 'UploadFiles', 'ImportFiles'];

    public function __construct(
        private readonly SubtitleChecks $checks,
        private readonly NewSubtitlesNotifier $notifier,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * @param list<MediaMutationFact> $facts the batch's facts
     * @param array<int, string> $madeBy the class of the task that made a file Accept Staged
     *                                   Output installed, by the id of the file it replaced
     */
    public function follow(string $taskClass, array $facts, array $madeBy = []): void
    {
        foreach ($facts as $fact) {
            $source = $fact->sourceMediaFileId;
            $class = $source !== null ? ($madeBy[$source] ?? $taskClass) : $taskClass;
            $new = $fact->newMediaFileIds;
            match ($fact->kind) {
                MediaMutationKind::ContentReplaced, MediaMutationKind::Renamed => $source === null || $new === [] ? null
                    : $this->checks->fileRewritten($source, $new[0], TaskSubtitleTiming::video($class), TaskSubtitleTiming::subtitle($class))
                        ->log($this->resultHandler, __METHOD__),
                MediaMutationKind::Moved => $this->arrived($new, $class, $source),
                MediaMutationKind::SidecarAdded => $this->arrived($new, $class),
                MediaMutationKind::IndependentAdded => $source === null ? $this->arrived($new, $class) : $this->cut($source, $new),
                MediaMutationKind::SplitIntoIndependent => $source === null || $new === [] ? null
                    : $this->checks->videoRewritten($source, $new[0], VideoRewrite::Cut)->log($this->resultHandler, __METHOD__),
                MediaMutationKind::Trashed, MediaMutationKind::AuxConsumed => null,
            };
        }
        if ($facts !== [] && $this->mayChangeThePages($facts)) {
            $this->notifier->changed();
        }
    }

    /**
     * Whether the New Subtitles page holds a subtitle of a file these facts name, or of its media
     * item. A run that moves or renames thousands of videos the page holds nothing of tells no
     * page, because each notice is a request to the hub that costs milliseconds per file, and
     * every open page answers it with a request of its own. A read that failed counts as yes, so
     * a page never misses a change.
     *
     * @param list<MediaMutationFact> $facts
     */
    private function mayChangeThePages(array $facts): bool
    {
        $files = [];
        foreach ($facts as $fact) {
            array_push($files, ...array_values($fact->newMediaFileIds));
            if ($fact->sourceMediaFileId !== null) {
                $files[] = $fact->sourceMediaFileId;
            }
        }
        $held = $this->checks->holdsAnyOf($files)->log($this->resultHandler, __METHOD__);

        return $held->isFailure() || $held->getValue();
    }

    /**
     * Reports a file a run registered because no scan had found it yet, which is new to
     * Tabularr, so a subtitle among them is listed whichever run registered it. Bazarr calls its
     * hook after writing a subtitle, so the file a Bazarr-triggered run registers is the subtitle
     * Bazarr downloaded, which arrives with the Bazarr source, and any other run's arrives with
     * the Task source. The pages hear of it at once, because the task may change nothing and
     * record no fact, and a subtitle Bazarr downloaded that waits raises the toast of the download.
     */
    public function inputRegistered(int $mediaFileId, string $triggerSource): void
    {
        $source = $triggerSource === Trigger::SOURCE_BAZARR ? NewSubtitleSource::Bazarr : NewSubtitleSource::Task;
        $arrival = $this->checks->subtitleArrived($mediaFileId, $source)->log($this->resultHandler, __METHOD__);
        if ($arrival->isFailure() || !$arrival->getValue()->raisesToast()) {
            return;
        }
        $this->notifier->changed();
        $row = $arrival->getValue()->newSubtitleId;
        if ($source === NewSubtitleSource::Bazarr && $row !== null) {
            $this->notifier->bazarrDownloaded($row);
        }
    }

    /**
     * Gives each subtitle a task cut from another the row of the one it was cut from.
     *
     * @param int[] $mediaFileIds
     */
    private function cut(int $fromId, array $mediaFileIds): null
    {
        foreach ($mediaFileIds as $id) {
            $this->checks->subtitleCut($fromId, $id)->log($this->resultHandler, __METHOD__);
        }

        return null;
    }

    /**
     * @param int[] $mediaFileIds
     * @param int|null $movedFromId the file a moved file was moved from, whose row follows it
     */
    private function arrived(array $mediaFileIds, string $taskClass, ?int $movedFromId = null): null
    {
        $short = TaskSubtitleTiming::shortName($taskClass);
        $source = match (true) {
            in_array($short, self::EXTRACTIONS, true) => NewSubtitleSource::Extraction,
            in_array($short, self::UPLOADS, true) => NewSubtitleSource::Upload,
            default => NewSubtitleSource::Task,
        };
        foreach ($mediaFileIds as $id) {
            $this->checks->subtitleArrived($id, $source, $movedFromId)->log($this->resultHandler, __METHOD__);
        }

        return null;
    }
}
