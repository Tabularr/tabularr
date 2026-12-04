<?php

declare(strict_types=1);

namespace App\Tasks\SubtitleChecks;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\History\MediaInfoHistory;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaProcessing\Subtitles\Checks\EmbeddedTrackChecks;
use App\MediaProcessing\Subtitles\Checks\NewSubtitlesNotifier;
use App\MediaProcessing\Subtitles\Checks\VideoRewrite;
use App\MediaProcessing\Subtitles\Inventory\EmbeddedTrackFacts;
use App\MediaProcessing\Subtitles\Inventory\VideoChange;
use App\Tasks\Batch\Results\MediaMutationFact;
use App\Tasks\Batch\Results\MediaMutationKind;

/**
 * Carries the rows of the subtitle tracks inside the videos a task's batch replaced, once the
 * batch has read the new videos' MediaInfo, because a track is known only by what MediaInfo
 * reads in it. {@see TaskSubtitleCheckFollower} has already carried the checks of the subtitle
 * files where the task wrote them.
 *
 * The old video's tracks come from its MediaInfo History snapshot, because the batch purges the
 * old video's MediaInfo as it replaces it, and with no snapshot they are unknown. What the task
 * did to the tracks comes from the {@see EmbeddedTrackFacts} it recorded, and whether it cut the
 * video comes from {@see TaskSubtitleTiming}. A renamed or moved video takes its rows along. Every
 * step is best effort, so a failure is logged and never stops the task. See
 * docs/SUBTITLE_MANAGER.md "Checked subtitle tracks".
 */
class TaskTrackCheckFollower
{
    public function __construct(
        private readonly EmbeddedTrackChecks $tracks,
        private readonly MediaInfoHistory $history,
        private readonly MediaInfoRepository $mediaInfo,
        private readonly NewSubtitlesNotifier $notifier,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * @param list<MediaMutationFact> $facts the batch's facts
     * @param array<int, EmbeddedTrackFacts> $trackFacts what the task recorded, by the id of the file it replaced
     * @param array<int, string> $madeBy the class of the task that made a file Accept Staged
     *                                   Output installed, by the id of the file it replaced
     */
    public function follow(string $taskClass, array $facts, array $trackFacts = [], array $madeBy = []): void
    {
        $changed = false;
        foreach ($facts as $fact) {
            $source = $fact->sourceMediaFileId;
            if ($source === null || $fact->newMediaFileIds === []) {
                continue;
            }
            $class = $madeBy[$source] ?? $taskClass;
            $change = TaskSubtitleTiming::video($class) === VideoRewrite::Cut ? VideoChange::Cut : VideoChange::KeptTiming;
            $recorded = $trackFacts[$source] ?? new EmbeddedTrackFacts();
            $new = array_values($fact->newMediaFileIds);
            $results = match ($fact->kind) {
                MediaMutationKind::ContentReplaced => [$this->rewritten($source, $new[0], $change, $recorded)],
                MediaMutationKind::Renamed => [$change === VideoChange::Cut
                    ? $this->rewritten($source, $new[0], $change, $recorded)
                    : $this->tracks->videoMoved($source, $new[0])],
                MediaMutationKind::Moved => [$this->tracks->videoMoved($source, $new[0])],
                MediaMutationKind::SplitIntoIndependent => array_map(fn(int $part): ?Result => $this->rewritten($source, $part, VideoChange::Cut, $recorded), $new),
                default => [],
            };
            foreach ($results as $result) {
                if ($result === null) {
                    continue;
                }
                $result->log($this->resultHandler, __METHOD__);
                $changed = $changed || ($result->isSuccess() && $result->getValue() > 0);
            }
        }
        if ($changed) {
            $this->notifier->changed();
        }
    }

    /**
     * Carries the track rows of one replaced video, or does nothing when neither version holds a
     * subtitle track.
     *
     * @return Result<int>|null
     */
    private function rewritten(int $oldId, int $newId, VideoChange $change, EmbeddedTrackFacts $recorded): ?Result
    {
        $after = $this->textTracks($newId);
        $before = $this->snapshotTracks($oldId);
        if ($after === [] && ($before ?? []) === []) {
            return null;
        }

        return $this->tracks->videoRewritten($oldId, $newId, $change, $before, $after, $recorded);
    }

    /** @return list<MediaInfoText> */
    private function textTracks(int $mediaFileId): array
    {
        $record = $this->mediaInfo->findRecordByMediaFileId($mediaFileId)->log($this->resultHandler, __METHOD__);
        $found = $record->isSuccess() ? $record->getValue() : null;

        return $found === null ? [] : array_values($found->textTracks);
    }

    /** @return list<MediaInfoText>|null The old video's tracks, or null when no snapshot kept them. */
    private function snapshotTracks(int $mediaFileId): ?array
    {
        $snapshot = $this->history->find($mediaFileId)->log($this->resultHandler, __METHOD__);
        $found = $snapshot->isSuccess() ? $snapshot->getValue() : null;

        return $found === null ? null : array_values($found->record->textTracks);
    }
}
