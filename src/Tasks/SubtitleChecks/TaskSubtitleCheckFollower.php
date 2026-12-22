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
 * Follows the files a task's batch changed on the New Subtitles page, from the mutation facts
 * {@see \App\Tasks\Batch\Processors\OutputFileReconciler} recorded, so each rule is applied
 * where the task wrote the file, before a scan can find it.
 *
 * The page lists the subtitles that arrive from outside Tabularr, so nothing a task of Tabularr's
 * writes joins it, and a subtitle it holds keeps its state through the task's work: a new version,
 * a moved or renamed file, a part a split cut, and a subtitle a join joined each take the row of the
 * subtitle they were made from. Three kinds of files a task handles do come from outside and are
 * listed: a file a person uploaded or imported, a file a person's own script task brought, and a
 * file no scan had found before the run. A file another task made, which Accept Staged Output
 * installs, follows the task that made it. Every step is best effort, so a failure is logged and
 * never stops the task. A batch that changed a file the New Subtitles page
 * holds a subtitle of, or a file of the same media item, tells the open pages once, after its last
 * fact, because a file it trashed or rewrote can change what waits. See docs/SUBTITLE_MANAGER.md
 * "What New Subtitles is for".
 */
class TaskSubtitleCheckFollower
{
    /** The item value Accept Staged Output sets to the class of the task that made what it installs. */
    public const string MADE_BY_ITEM_KEY = '__subtitle_checks_made_by';

    /** The tasks whose added subtitles a person uploaded, or imported from a folder outside the library. */
    private const array UPLOADS = ['UploadSubtitles', 'UploadFiles', 'ImportFiles'];

    /** The tasks that rename a subtitle and add it as a new file when the library had no record of it. */
    private const array RENAMES = ['RenameSubtitles', 'SetLanguagesOfUndeterminedSubtitleFiles'];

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
            $class = $madeBy[$source ?? $fact->madeFromMediaFileId ?? 0] ?? $taskClass;
            $new = array_values($fact->newMediaFileIds);
            match ($fact->kind) {
                MediaMutationKind::ContentReplaced, MediaMutationKind::Renamed => $source === null || $new === [] ? null
                    : $this->checks->fileRewritten($source, $new[0], TaskSubtitleTiming::video($class), TaskSubtitleTiming::subtitle($class))
                        ->log($this->resultHandler, __METHOD__),
                MediaMutationKind::Moved => $this->followed($new, $source),
                MediaMutationKind::SidecarAdded => $this->added($new, $class, true),
                MediaMutationKind::IndependentAdded => $source === null
                    ? $this->added($new, $class, $fact->madeFromMediaFileId !== null)
                    : $this->madeFrom($source, $new),
                MediaMutationKind::SplitIntoIndependent => $source === null || $new === [] ? null
                    : $this->checks->fileSplit($source, $new, TaskSubtitleTiming::video($class))->log($this->resultHandler, __METHOD__),
                MediaMutationKind::Trashed, MediaMutationKind::AuxConsumed => null,
            };
        }
        foreach (JoinedVideo::among($taskClass, $facts, $madeBy) as $join) {
            if ($join->sidecarIds !== []) {
                $this->checks->subtitlesJoined($join->joinedId, [$join->firstPartId, ...$join->consumedIds], $join->sidecarIds)->log($this->resultHandler, __METHOD__);
            }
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
     * the Scan source, because the run found the file as a scan would have. The pages hear of it at
     * once, because the task may change nothing and record no fact, and a subtitle Bazarr downloaded
     * that waits raises the toast of the download.
     */
    public function inputRegistered(int $mediaFileId, string $triggerSource): void
    {
        $source = $triggerSource === Trigger::SOURCE_BAZARR ? NewSubtitleSource::Bazarr : NewSubtitleSource::Scan;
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
     * @param list<int> $mediaFileIds
     */
    private function madeFrom(int $fromId, array $mediaFileIds): null
    {
        foreach ($mediaFileIds as $id) {
            $this->checks->subtitleMadeFrom([$fromId], $id)->log($this->resultHandler, __METHOD__);
        }

        return null;
    }

    /**
     * Has the row of each file Tabularr moved follow it.
     *
     * @param list<int> $mediaFileIds
     */
    private function followed(array $mediaFileIds, ?int $fromId): null
    {
        foreach ($mediaFileIds as $id) {
            $this->checks->subtitleFollowed($id, $fromId)->log($this->resultHandler, __METHOD__);
        }

        return null;
    }

    /**
     * Reports the files a task added when they come from outside Tabularr, and lists none a task of
     * Tabularr's made. A file added with no file it was made from is one a move brought back into
     * the library, whose row follows it, or one a rename was the first to see, which arrives.
     *
     * @param list<int> $mediaFileIds
     */
    private function added(array $mediaFileIds, string $taskClass, bool $madeFromAFile): null
    {
        $short = TaskSubtitleTiming::shortName($taskClass);
        $source = match (true) {
            in_array($short, self::UPLOADS, true) => NewSubtitleSource::Upload,
            TaskSubtitleTiming::isScript($taskClass) => NewSubtitleSource::Script,
            !$madeFromAFile && in_array($short, self::RENAMES, true) => NewSubtitleSource::Scan,
            default => null,
        };
        if ($source === null) {
            return $madeFromAFile ? null : $this->followed($mediaFileIds, null);
        }
        foreach ($mediaFileIds as $id) {
            $this->checks->subtitleArrived($id, $source)->log($this->resultHandler, __METHOD__);
        }

        return null;
    }
}
