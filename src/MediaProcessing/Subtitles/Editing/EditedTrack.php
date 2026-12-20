<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Editing;

use App\MediaProcessing\Subtitles\Cues\EditedCue;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\TrackRewrite;

/**
 * The cues a person left in the Edit step for one subtitle track of a video: the track's place among
 * the video's subtitle tracks, counted from 0, the format the step read it in, and the change of the
 * video that takes the written text.
 */
final readonly class EditedTrack
{
    /** @param list<EditedCue> $cues */
    public function __construct(
        public int          $ordinal,
        public string       $format,
        public array        $cues,
        public TrackRewrite $rewrite,
    ) {}
}
