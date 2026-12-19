<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Conversion;

use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;

/**
 * The title of an SRT track a task adds beside the subtitle track it was made from, which says
 * it was converted and from which format, so a person choosing a track in a player tells the two
 * apart: "English (Converted from ASS)" beside a track titled English, and "Converted from PGS"
 * beside a track with no title.
 *
 * A task also reads it to find a track it added on an earlier run, which holds the same title
 * and language as the one it would add.
 */
final class AddedSrtTrackName
{
    /** @param string $format The source track's format as a person names it, such as ASS or PGS. */
    public static function of(string $sourceTitle, string $format): string
    {
        $converted = 'Converted from ' . $format;
        $title = trim($sourceTitle);

        return $title === '' ? $converted : $title . ' (' . $converted . ')';
    }

    /**
     * Whether `$tracks` holds the SRT track an earlier run added beside `$source`: a text track
     * that is written out as an SRT file, as an SRT track and MP4's timed text track are, with the
     * source's language and the title this run would give it. Another title or another language is
     * a track a person or another app made, so the source still gets its own.
     */
    public static function alreadyIn(SubtitleTrack $source, string $format, SubtitleTrackCollection $tracks): bool
    {
        $name = self::of($source->getTitle(), $format);
        foreach ($tracks as $track) {
            if (SubtitleFormat::fromExtension($track->getExtension())->sidecarExtension() === 'srt'
                && $track->getTitle() === $name
                && $track->getLanguage() === $source->getLanguage()) {
                return true;
            }
        }

        return false;
    }
}
