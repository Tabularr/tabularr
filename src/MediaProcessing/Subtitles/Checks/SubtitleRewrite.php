<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

/** What a Tabularr task or dialog did to a subtitle file when it wrote a new version of it. */
enum SubtitleRewrite: string
{
    /**
     * A person saved a timing change in Edit Subtitles, which they made while watching the
     * subtitle on its video, so the new version is checked.
     */
    case TimingSaved = 'timing_saved';

    /** The new version keeps every cue's timing, such as a cleaning that only removes lines, so a check carries over. */
    case TimingKept = 'timing_kept';

    /** A task changed the timing without a person watching it, such as Retime Subtitle Files, so the subtitle waits again. */
    case TimingChanged = 'timing_changed';
}
