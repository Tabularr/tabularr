<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

use App\MediaProcessing\Subtitles\Cues\CueHolds;
use App\MediaProcessing\Subtitles\Cues\EditedCue;

/**
 * One embedded text track a {@see VideoSubtitleEntry} changes, named by its stream order and,
 * when the container has one, its unique id, with the person's choices for its cues. A task
 * refuses a track whose unique id no longer sits at that stream order.
 */
final readonly class VideoSubtitleTrack
{
    /**
     * @param array<string, 'keep'|'remove'> $lineOverrides keyed by `CleanCueIdentity`
     * @param array<string, string> $cueEdits the text a person wrote for each cue, keyed by `CleanCueIdentity`
     * @param list<list<string>> $undoneChanges the changes of a fix a person left out, by the identities of their cues
     * @param list<EditedCue> $editedCues the whole cue list a person left in the Edit step
     */
    public function __construct(
        public int     $streamOrder,
        public ?string $uniqueId,
        public array   $lineOverrides,
        public array   $cueEdits = [],
        public array   $undoneChanges = [],
        public array   $editedCues = [],
    ) {}

    /** The cues the person settled by hand, which a run leaves as the person left them. */
    public function holds(): CueHolds
    {
        return new CueHolds($this->cueEdits, $this->undoneChanges);
    }
}
