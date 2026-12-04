<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Facts;

/** What {@see SubtitleTimingFit} measured about a subtitle's cues against its video's length. */
enum SubtitleTimingKind: string
{
    /** The cues lie within the video, which says nothing about whether they are in sync. */
    case Fits = 'fits';
    /** The last cue ends well after the video does. */
    case EndsAfterVideo = 'ends_after';
    /** Every cue starts after the video ends. */
    case StartsAfterVideo = 'starts_after';
    /** The cues stop long before the video ends, for a subtitle that should run the whole video. */
    case EndsEarly = 'ends_early';
    /**
     * The cues stop long before the video ends, which a forced subtitle or a subtitle of signs
     * and songs does, because it shows only some of the lines.
     */
    case EndsEarlyBySubtitle = 'ends_early_by_subtitle';
    case NoCues = 'no_cues';
    case NoVideoLength = 'no_video_length';
    case Unreadable = 'unreadable';

    /** Whether the reading asks a person to look, because the cues do not fit the video. */
    public function isWarning(): bool
    {
        return match ($this) {
            self::Fits, self::EndsEarlyBySubtitle, self::NoVideoLength => false,
            default => true,
        };
    }
}
