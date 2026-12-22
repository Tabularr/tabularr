<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

/** How a task made a new video from an earlier one. */
enum VideoRewrite: string
{
    /**
     * The new video keeps the old one's timing, such as Edit Tracks, a remux, or a conversion
     * that keeps the frame rate, so every check on the old video carries to the new one.
     */
    case TimingKept = 'timing_kept';

    /**
     * Tabularr cut the video, split it, or joined parts. Every subtitle of it keeps its state, and
     * its alerts are read again, because they were read against the video before the cut.
     */
    case Cut = 'cut';

    /** A person's script task made the video, which is a change from outside Tabularr, so its checked subtitles wait again. */
    case ByScript = 'by_script';
}
