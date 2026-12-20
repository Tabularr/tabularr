<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

use App\Core\Utils\ResultHandler;
use App\Library\Files\LiveFileFinder;
use App\MediaInfo\History\MediaInfoHistory;
use App\MediaInfo\Models\MediaInfoText;

/**
 * Finds what an open page calls by the ID of a video that was replaced since: the video that took
 * its place, and in it the track that each track of the old one is now.
 *
 * {@see LiveFileFinder} names the files that replaced the video, one after the other. The tracks
 * of a replaced video are those MediaInfo History kept, and {@see EmbeddedTrackLineage} pairs them
 * with the next video's, from each video to the next one, because a track that one run renamed and
 * another one moved is like its first self in neither way anymore.
 */
class ReplacedVideos
{
    public function __construct(
        private readonly LiveFileFinder $liveFiles,
        private readonly MediaInfoHistory $history,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * The videos that took the place of `$videoId` one after the other, the live one last, or an
     * empty list when none did. A read the database did not answer is logged and answers none.
     *
     * @return list<int>
     */
    public function lineOf(int $videoId): array
    {
        $line = $this->liveFiles->currentOf($videoId)->log($this->resultHandler, __METHOD__);

        return $line->isSuccess() ? array_column($line->getValue(), 'id') : [];
    }

    /**
     * The track of the live video that each track of the replaced one is now, by the two keys
     * {@see SubtitleSource::trackKey()} gives a track. A track that is gone is left out, and
     * without a record of the old tracks only those with a UID the live video still holds are found.
     *
     * @param list<int> $line What {@see lineOf()} answers for the video.
     * @param list<MediaInfoText> $live The tracks of the live video, in stream order.
     * @return array<string, MediaInfoText>
     */
    public function tracks(int $videoId, array $line, array $live): array
    {
        $kept = $this->keptTracks($videoId);
        if ($kept === null) {
            $found = [];
            foreach ($live as $track) {
                if (SubtitleSource::uidOf($track) !== null) {
                    $found[SubtitleSource::trackKey($track)] = $track;
                }
            }

            return $found;
        }
        // Each track of the replaced video, as the index of the track it is in the version read last.
        $now = array_combine(array_keys($kept), array_keys($kept));
        $before = $kept;
        foreach ([...array_map($this->keptTracks(...), array_slice($line, 0, -1)), $live] as $after) {
            if ($after === null) {
                continue;
            }
            $pairs = EmbeddedTrackLineage::pair($before, $after);
            $now = array_filter(array_map(static fn(int $index): ?int => $pairs[$index] ?? null, $now), static fn(?int $index): bool => $index !== null);
            $before = $after;
        }
        $found = [];
        foreach ($now as $from => $to) {
            $found[SubtitleSource::trackKey($kept[$from])] = $live[$to];
        }

        return $found;
    }

    /** @return list<MediaInfoText>|null null for a video whose tracks nothing recorded */
    private function keptTracks(int $videoId): ?array
    {
        $snapshot = $this->history->find($videoId)->log($this->resultHandler, __METHOD__);

        return $snapshot->isSuccess() ? array_values($snapshot->getValue()->record->textTracks ?? []) ?: null : null;
    }
}
