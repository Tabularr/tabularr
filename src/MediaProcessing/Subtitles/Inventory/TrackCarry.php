<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

/**
 * What happens to the check of one subtitle track of a replaced video.
 *
 * A track that waited for a check before keeps waiting under every case but `FromSidecar`, and
 * only a video from outside puts a checked track back on the list. No case checks a track, because
 * only a person marks a subtitle as checked.
 */
enum TrackCarry
{
    /** The track's check, or its place on the list, moves to the new track as it was. */
    case Keep;

    /**
     * A task changed the track's timing, whether a task run or a sync in Edit Subtitles asked for
     * it, so the track keeps its state and its alerts are read again.
     */
    case TimingChanged;

    /** A task of Tabularr's cut, split, or joined the video, so the track keeps its state and its alerts are read again. */
    case VideoCut;

    /** The video came from outside Tabularr, so a checked track waits again. */
    case VideoChanged;

    /** The track is a subtitle file the task embedded, and that file's check on this video moves into it. */
    case FromSidecar;

    /** The track holds no track of the old video and no embedded file, so the page never held it. */
    case New;
}
