<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

/** What happened to one subtitle track the page holds when its video was replaced. */
enum TrackRewrite: string
{
    /** The track is the same content in the new video, so it keeps its key and its state. */
    case Kept = 'kept';

    /**
     * Tabularr changed the track or its video, as a sync, a cut, a split, or a join does, so the
     * track takes a new key, which has its alerts read again, and keeps its state.
     */
    case Changed = 'changed';

    /** The video came from outside Tabularr, so a checked track waits again. */
    case VideoChanged = 'video_changed';
}
