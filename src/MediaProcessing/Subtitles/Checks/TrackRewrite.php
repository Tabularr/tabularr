<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

/** What happened to one subtitle track the page holds when its video was replaced. */
enum TrackRewrite: string
{
    /** The track is the same content in the new video, so its check carries over with it. */
    case Kept = 'kept';

    /** A task changed the track's timing without a person watching it, so the track waits again. */
    case TimingChanged = 'timing_changed';

    /** A person saved the track's new timing in Edit Subtitles, so the new track is checked. */
    case TimingSaved = 'timing_saved';

    /** The task cut, split, or joined the video, so a checked track waits again. */
    case VideoCut = 'video_cut';

    /** The video came from outside Tabularr, so a checked track waits again. */
    case VideoChanged = 'video_changed';
}
