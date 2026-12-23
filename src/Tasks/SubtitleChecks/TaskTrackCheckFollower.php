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
 * video, or is a person's script task, comes from {@see TaskSubtitleTiming}. A renamed or moved
 * video takes its rows along, and a joined video takes the rows of every part. Every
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
            $change = match (TaskSubtitleTiming::video($class)) {
                VideoRewrite::Cut => VideoChange::Cut,
                VideoRewrite::ByScript => VideoChange::Outside,
                VideoRewrite::TimingKept => VideoChange::KeptTiming,
            };
            $recorded = $trackFacts[$source] ?? new EmbeddedTrackFacts();
            $new = array_values($fact->newMediaFileIds);
            $results = match ($fact->kind) {
                MediaMutationKind::ContentReplaced => [$this->rewritten($source, $new[0], $change, $recorded)],
                // A video written again under another name, such as an MP4 file whose subtitles were
                // embedded into an MKV file, has its own tracks, which its kept tracks or what the
                // task recorded tell from a plain rename.
                MediaMutationKind::Renamed => [$change === VideoChange::KeptTiming && $recorded->sidecars === [] && $recorded->retimed === [] && $this->snapshotTracks($source) === null
                    ? $this->tracks->videoMoved($source, $new[0])
                    : $this->rewritten($source, $new[0], $change, $recorded)],
                MediaMutationKind::Moved => [$this->tracks->videoMoved($source, $new[0])],
                MediaMutationKind::SplitIntoIndependent => array_map(fn(int $part): ?Result => $this->rewritten($source, $part, $change, $recorded, true), $new),
                default => [],
            };
            foreach ($results as $result) {
                if ($result === null) {
                    continue;
                }
                $result->log($this->resultHandler, __METHOD__);
                $changed = $changed || ($result->isSuccess() && $result->getValue() > 0);
            }
            $changed = $this->listOwed($source, $new, $recorded) || $changed;
        }
        foreach (JoinedVideo::among($taskClass, $facts, $madeBy) as $join) {
            $after = $join->consumedIds === [] ? [] : $this->textTracks($join->joinedId);
            foreach ($join->consumedIds as $partId) {
                $changed = $this->listOwed($partId, [$join->joinedId], new EmbeddedTrackFacts()) || $changed;
            }
            foreach ($after === [] ? [] : $join->consumedIds as $partId) {
                $joined = $this->tracks->partJoined($partId, $join->joinedId, $after)->log($this->resultHandler, __METHOD__);
                $changed = $changed || ($joined->isSuccess() && $joined->getValue() > 0);
            }
        }
        if ($changed) {
            $this->notifier->changed();
        }
    }

    /**
     * Takes the listing a scan owed for a video whose MediaInfo it had not read to the videos the task
     * made from it, and lists the tracks that arrived with it once the batch has read each new video's
     * MediaInfo. A new video whose read failed stays owed, as the old one was. A video whose rows
     * {@see EmbeddedTrackChecks::videoMoved()} moved has its owed listing at the new video already.
     *
     * @param list<int> $new
     * @return bool Whether the page lists a track more.
     */
    private function listOwed(int $old, array $new, EmbeddedTrackFacts $recorded): bool
    {
        $this->tracks->owedListingFollows($old, $new, $recorded)->log($this->resultHandler, __METHOD__);
        $listed = false;
        foreach ($new as $newId) {
            $record = $this->mediaInfo->findRecordByMediaFileId($newId)->log($this->resultHandler, __METHOD__);
            $found = $record->isSuccess() ? $record->getValue() : null;
            if ($found === null) {
                continue;
            }
            $result = $this->tracks->listOwed($newId, $found->textTracks)->log($this->resultHandler, __METHOD__);
            $listed = $listed || ($result->isSuccess() && $result->getValue() > 0);
        }

        return $listed;
    }

    /**
     * Carries the track rows of one replaced video, or does nothing when neither version holds a
     * subtitle track.
     *
     * @return Result<int>|null
     */
    private function rewritten(int $oldId, int $newId, VideoChange $change, EmbeddedTrackFacts $recorded, bool $isPart = false): ?Result
    {
        $after = $this->textTracks($newId);
        $before = $this->snapshotTracks($oldId);
        if ($after === [] && ($before ?? []) === []) {
            return null;
        }

        return $this->tracks->videoRewritten($oldId, $newId, $change, $before, $after, $recorded, $isPart);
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
