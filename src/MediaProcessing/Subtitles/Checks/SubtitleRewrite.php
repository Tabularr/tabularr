<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

/**
 * What a Tabularr task did to a subtitle file when it wrote a new version of it. A change of the
 * timing never checks the subtitle, even one a person started in Edit Subtitles, because only a
 * person marks a subtitle as checked, and a sync may be the first of several fixes it needs.
 */
enum SubtitleRewrite: string
{
    /** The new version keeps every cue's timing, such as a cleaning that only removes lines, so a check carries over. */
    case TimingKept = 'timing_kept';

    /**
     * The task changed the timing, such as Retime Subtitle Files or Sync to Audio in Edit
     * Subtitles, so the subtitle waits for a person to mark it as checked.
     */
    case TimingChanged = 'timing_changed';
}
