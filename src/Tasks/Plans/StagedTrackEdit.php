<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

use App\MediaProcessing\Subtitles\Cues\EditedCue;

/**
 * One track a {@see StagedTrackEditEntry} writes: its place among the copy's subtitle tracks,
 * counted from 0, the format its text was read in, and the whole cue list a person left in the Edit
 * step.
 */
final readonly class StagedTrackEdit
{
    /** @param list<EditedCue> $cues */
    public function __construct(
        public int    $track,
        public string $format,
        public array  $cues,
    ) {}
}
