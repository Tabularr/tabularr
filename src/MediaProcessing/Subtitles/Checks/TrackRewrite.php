<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

/** What happened to one subtitle track the page holds when its video was replaced. */
enum TrackRewrite: string
{
    /** The track is the same content in the new video, so its check carries over with it. */
    case Kept = 'kept';

    /**
     * A task changed the track's timing, whether a task run or a sync in Edit Subtitles asked
     * for it, so the track waits for a person to mark it as checked.
     */
    case TimingChanged = 'timing_changed';

    /** The task cut, split, or joined the video, so a checked track waits again. */
    case VideoCut = 'video_cut';

    /** The video came from outside Tabularr, so a checked track waits again. */
    case VideoChanged = 'video_changed';
}
