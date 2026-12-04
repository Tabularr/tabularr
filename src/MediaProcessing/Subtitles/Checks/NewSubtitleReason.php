<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

/**
 * Why a subtitle waits on the New Subtitles page, which `media_new_subtitles.reason_kind` stores.
 * The page says a sentence for each reason other than {@see self::New}.
 */
enum NewSubtitleReason: string
{
    /** The subtitle is new, and nobody checked its content on this video. */
    case New = 'new';

    /**
     * The video was replaced from outside Tabularr since the subtitle was checked, such as an
     * upgrade by Sonarr, so the page offers Still Fits the Video, because another release can have
     * another intro or frame rate at the same length.
     */
    case VideoChanged = 'video_changed';

    /** A Tabularr task cut, split, or joined the video since the subtitle was checked. */
    case VideoCut = 'video_cut';

    /** The subtitle file was replaced from outside Tabularr since it was checked, such as by Bazarr. */
    case SubtitleReplaced = 'subtitle_replaced';

    /** A Tabularr task changed the subtitle's timing since it was checked, such as Retime Subtitle Files. */
    case TimingChanged = 'timing_changed';
}
