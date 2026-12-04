<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

/** What a Tabularr task did to a video when it made a new video from it. */
enum VideoRewrite: string
{
    /**
     * The new video keeps the old one's timing, such as Edit Tracks, a remux, or a conversion
     * that keeps the frame rate, so every check on the old video carries to the new one.
     */
    case TimingKept = 'timing_kept';

    /** The task cut the video, split it, or joined parts, so its subtitles wait for a check again. */
    case Cut = 'cut';
}
