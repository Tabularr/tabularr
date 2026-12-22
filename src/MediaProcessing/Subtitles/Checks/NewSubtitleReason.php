<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

/**
 * Why a subtitle waits on the New Subtitles page, which `media_new_subtitles.reason_kind` stores.
 * The page says a sentence for each reason other than {@see self::New}. Every other reason is a
 * change from outside Tabularr, because Tabularr's own work puts no checked subtitle back.
 *
 * An install that ran 0.2.0-beta can hold rows with the stored reasons `video_cut` and
 * `timing_changed`, which a task gave a checked subtitle then. They read as {@see self::New}, so
 * such a row waits and says nothing about why.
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

    /** The subtitle file was replaced from outside Tabularr since it was checked, such as by Bazarr. */
    case SubtitleReplaced = 'subtitle_replaced';
}
