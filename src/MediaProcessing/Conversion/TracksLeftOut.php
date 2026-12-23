<?php

declare(strict_types=1);

namespace App\MediaProcessing\Conversion;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;

/** Finds the tracks mkvmerge left out of an MKV, because it says nothing of a track it cannot read. */
final class TracksLeftOut
{
    /**
     * What the output holds fewer of than the source, as "mkvmerge left out 1 subtitle track.", or
     * '' when it holds as many. Captions inside the video have no stream of their own and are
     * copied with it, while a QuickTime caption track has one. The tracks the run itself removed are
     * not left out, so they are counted off the source.
     */
    public static function between(MediaInfoRecord $source, MediaInfoRecord $output, int $removedAudio = 0, int $removedSubtitles = 0): string
    {
        $missing = [];
        $video = count($source->videoTracks) - count($output->videoTracks);
        if ($video > 0) {
            $missing[] = CountFormatter::withNoun($video, 'video track', 'video tracks');
        }
        $audio = count($source->audioTracks) - $removedAudio - count($output->audioTracks);
        if ($audio > 0) {
            $missing[] = CountFormatter::withNoun($audio, 'audio track', 'audio tracks');
        }
        $text = self::subtitleTracks($source) - $removedSubtitles - self::subtitleTracks($output);
        if ($text > 0) {
            $missing[] = CountFormatter::withNoun($text, 'subtitle track', 'subtitle tracks');
        }

        return $missing === [] ? '' : 'mkvmerge left out ' . ListWords::joined($missing) . '.';
    }

    /** How many subtitle tracks the file holds, without the captions inside its video, which have no stream of their own. */
    public static function subtitleTracks(MediaInfoRecord $record): int
    {
        return count(array_filter(
            $record->textTracks,
            static fn(MediaInfoText $track): bool => $track->streamOrder !== null || !str_starts_with(strtoupper($track->format ?? ''), 'EIA-'),
        ));
    }
}
